<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Fiscal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use VenPosTPV\Service\Fiscal\Journal\FiscalJournalBehindException;
use VenPosTPV\Service\Fiscal\Journal\FiscalJournalGuard;
use VenPosTPV\Service\Fiscal\Journal\FiscalJournalIntents;
use VenPosTPV\Service\Refund\FreeItemRefundVat;

/**
 * Writes the fiscal record of every issued ticket (F2, simplified invoice), credit
 * note (R5, its rectifying invoice) and full invoice (F3, in exchange for a ticket),
 * chained to the previous record by the AEAT fingerprint (FiscalHash).
 *
 * It must run inside the transaction that issues the number: the chain head is
 * locked until commit, so concurrent sales are chained one after another, and a
 * rollback removes the sale together with its record. Records are only ever
 * inserted; nothing here updates or deletes them.
 */
class FiscalRecorder
{
    public const SALE = 'F2';
    public const CREDIT_NOTE = 'R5';
    /** Full invoice issued in exchange for a ticket (HAC/1177/2024 list L2; factura-completa.md F7). */
    public const INVOICE_REPLACING_TICKET = 'F3';

    /**
     * The issue date and the record time are Spanish time whatever the server's
     * time zone is (a host on UTC would date a sale at 00:30 on the previous day).
     * Peninsular time; a shop in the Canary Islands would pass Atlantic/Canary.
     */
    public const TIME_ZONE = 'Europe/Madrid';

    /** Used when the original sale's VAT is unknown (refunds without a ticket, online orders). */
    private const ASSUMED_TAX_RATE = 0.21;

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly string $timeZone = self::TIME_ZONE,
        private readonly ?FiscalJournalIntents $journal = null,
        private readonly ?FiscalJournalGuard $guard = null,
    ) {
    }

    public function recordSale(int $orderId, int $terminalId, string $reference, float $total, float $tax, \DateTimeImmutable $issuedAt): void
    {
        $this->append([
            'invoice_type' => self::SALE,
            'number' => $reference,
            'tax_total' => FiscalHash::amount($tax),
            'total' => FiscalHash::amount($total),
            'rectified_number' => null,
            'order_id' => $orderId,
            'refund_id' => null,
            'terminal_id' => $terminalId,
        ], $issuedAt);
    }

    /** Reads the refund (already numbered) and records its credit note as negative amounts. */
    public function recordCreditNote(int $refundId, \DateTimeImmutable $issuedAt): void
    {
        $refund = $this->connection->fetchAssociative(
            'SELECT credit_note_number, total, terminal_id, order_id, source_reference FROM refund WHERE id = ?',
            [$refundId]
        );
        if ($refund === false || $refund['credit_note_number'] === null) {
            throw new \LogicException(sprintf('Refund %d has no credit-note number to record', $refundId));
        }

        $total = round((float) $refund['total'], 2);
        $rectified = $refund['source_reference'] !== null ? (string) $refund['source_reference'] : null;
        $taxRate = null;
        $tax = null;
        if ($refund['order_id'] !== null) {
            $sale = $this->connection->fetchAssociative('SELECT reference, payment_breakdown FROM order_meta WHERE id = ?', [(int) $refund['order_id']]);
            if ($sale !== false) {
                $breakdown = json_decode((string) $sale['payment_breakdown'], true);
                $rectified = $sale['reference'] !== null ? (string) $sale['reference'] : (\is_array($breakdown) ? (string) ($breakdown['reference'] ?? '') : null);
                $saleTotal = \is_array($breakdown) ? (float) ($breakdown['total'] ?? 0) : 0.0;
                $saleTax = \is_array($breakdown) ? (float) ($breakdown['tax'] ?? 0) : 0.0;
                if ($saleTotal > 0 && $saleTax >= 0) {
                    $taxRate = $saleTax / $saleTotal;
                }
                if (\is_array($breakdown) && \is_array($breakdown['lines'] ?? null)) {
                    $tax = FreeItemRefundVat::of($this->connection, $refundId, (int) $refund['order_id'], array_values($breakdown['lines']));
                }
            }
        }
        $tax ??= $taxRate !== null ? $total * $taxRate : $total * self::ASSUMED_TAX_RATE / (1 + self::ASSUMED_TAX_RATE);

        $this->append([
            'invoice_type' => self::CREDIT_NOTE,
            'number' => (string) $refund['credit_note_number'],
            'tax_total' => FiscalHash::amount(-$tax),
            'total' => FiscalHash::amount(-$total),
            'rectified_number' => $rectified !== '' ? $rectified : null,
            'order_id' => null,
            'refund_id' => $refundId,
            'terminal_id' => (int) $refund['terminal_id'],
        ], $issuedAt);
    }

    /**
     * The record of a full invoice. It is keyed by invoice_id, not order_id: the sale
     * keeps the F2 of its ticket, which the invoice replaces without cancelling it.
     * Unlike a ticket, an invoice is never issued without the issuer NIF (the issuer
     * checks it first), so a missing fiscal_record table is an error here.
     */
    public function recordInvoice(int $invoiceId, string $invoiceType, string $number, int $terminalId, float $total, float $tax, \DateTimeImmutable $issuedAt): void
    {
        if ($invoiceType !== self::INVOICE_REPLACING_TICKET) {
            throw new \InvalidArgumentException(sprintf('Unsupported invoice type %s', $invoiceType));
        }
        $this->append([
            'invoice_type' => $invoiceType,
            'number' => $number,
            'tax_total' => FiscalHash::amount($tax),
            'total' => FiscalHash::amount($total),
            'rectified_number' => null,
            'order_id' => null,
            'refund_id' => null,
            'invoice_id' => $invoiceId,
            'terminal_id' => $terminalId,
        ], $issuedAt, true);
    }

    /**
     * @param array<string, mixed> $record
     *
     * @throws FiscalJournalBehindException when the database is behind the fiscal journal
     */
    private function append(array $record, \DateTimeImmutable $issuedAt, bool $required = false): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Fiscal records must be written inside the transaction that issues the number');
        }

        try {
            $head = $this->connection->fetchAssociative('SELECT last_hash FROM fiscal_chain WHERE id = 1 FOR UPDATE');
        } catch (TableNotFoundException $e) {
            if ($required) {
                throw $e;
            }
            // Version00000042 not applied yet: selling must go on; the gap shows in the logs.
            $this->logger->error('fiscal_record missing: {number} was issued without a fiscal record', ['number' => $record['number'], 'exception' => $e]);

            return;
        }
        if ($head === false) {
            $this->connection->executeStatement('INSERT IGNORE INTO fiscal_chain (id, last_record_id, last_hash) VALUES (1, NULL, NULL)');
            $head = $this->connection->fetchAssociative('SELECT last_hash FROM fiscal_chain WHERE id = 1 FOR UPDATE');
        }
        $previousHash = \is_array($head) && ($head['last_hash'] ?? null) !== null ? (string) $head['last_hash'] : '';
        // fiscal-journal D5: with the chain locked, a database behind the fiscal journal
        // (a restore) refuses the issue before any hash, intent or record; the exception
        // rolls the issuing transaction back (the number with it) and is answered 423.
        $this->guard?->assertCanIssue();

        $issuerNif = strtoupper(trim((string) $this->connection->fetchOne('SELECT tax_id FROM terminal WHERE id = ?', [$record['terminal_id']])));
        if ($issuerNif === '') {
            // Still recorded (the ticket was issued), but without a NIF the record and
            // its QR cannot be checked: the shop has to fill it in Ajustes.
            $this->logger->warning('fiscal_record {number} has no issuer NIF: fill in the NIF in Ajustes → Tienda', ['number' => $record['number']]);
        }
        $zone = new \DateTimeZone($this->timeZone);
        $issueDate = FiscalHash::date($issuedAt->setTimezone($zone));
        $generatedAt = FiscalHash::timestamp(new \DateTimeImmutable('now', $zone));
        $hash = FiscalHash::alta($issuerNif, $record['number'], $issueDate, $record['invoice_type'], $record['tax_total'], $record['total'], $previousHash, $generatedAt);

        $row = $record + [
            'record_type' => 'alta',
            'issuer_nif' => $issuerNif,
            'issue_date' => $issueDate,
            'previous_hash' => $previousHash !== '' ? $previousHash : null,
            'hash' => $hash,
            'generated_at' => $generatedAt,
            'created_at' => $issuedAt->format('Y-m-d H:i:s'),
        ];
        // The fiscal journal's intent (fiscal-journal D3.1), with the document's rows as
        // issued (read in this transaction); it never stops the issue.
        try {
            $this->journal?->prepared($row, $this->connection);
        } catch (\Throwable $e) {
            $this->logger->warning('Fiscal journal intent of {number} failed: {message}', ['number' => $record['number'], 'message' => $e->getMessage()]);
        }
        $this->connection->insert('fiscal_record', $row);
        $this->connection->update('fiscal_chain', [
            'last_record_id' => (int) $this->connection->lastInsertId(),
            'last_hash' => $hash,
        ], ['id' => 1]);
    }
}
