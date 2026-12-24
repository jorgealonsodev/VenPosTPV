<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Checkout;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use VenPosTPV\Service\Checkout\Exception\CheckoutException;
use VenPosTPV\Service\Sale\VatRate;

/**
 * Sets up the upload of free items (docs/prd/articulo-libre.md, A5.2): the module
 * creates or checks one hidden generic product per VAT rate offered at the till,
 * with FreeItemLine::MAX_SLOTS_PER_RATE slot combinations, and its ids are stored
 * in app_setting (free_item.ps_products). OutboxSync reads them when it uploads a
 * sale, so sales waiting for the setup go up on the next run. Running it again
 * returns the same ids. The «free-item-products» provisioning step
 * (docs/provisioning.md) runs it on its own while isComplete() is false: before the
 * first setup and after Ajustes adds a VAT rate. The ids of a removed rate are kept.
 */
class FreeItemSetupService
{
    public function __construct(
        private readonly PsOrderClient $client,
        private readonly FreeItemSettingsStore $store,
    ) {
    }

    /**
     * True when free_item.ps_products has, with all its slots, the generic product of
     * every configured VAT rate and of every rate a sale still to be uploaded was sold
     * at: nothing for run() to do.
     *
     * @param bool $onlyWaitingSales the configured rates do not count (free item switched off)
     */
    public function isComplete(bool $onlyWaitingSales = false): bool
    {
        return ($onlyWaitingSales || $this->pendingRates() === []) && $this->withoutProduct($this->store->ratesWaitingForUpload()) === [];
    }

    /** @return list<float> configured VAT rates whose generic product is not set up yet */
    public function pendingRates(): array
    {
        return $this->withoutProduct($this->store->load()->vatRates);
    }

    /**
     * Sets up the configured rates and the ones only needed by sales still to be
     * uploaded. A rate PrestaShop cannot set up does not hold the others: their products
     * are stored, and the error names the rates that failed.
     *
     * @param bool $onlyWaitingSales leaves out the configured rates (free item switched off)
     *
     * @return array<string, array{id_product: int, slots: array<int, int>}> keyed by rate ("21.00")
     *
     * @throws \RuntimeException when PrestaShop does not answer, refuses a rate or answers without every rate and slot
     */
    public function run(bool $onlyWaitingSales = false): array
    {
        $configured = $onlyWaitingSales ? [] : $this->store->load()->vatRates;
        $waiting = array_values(array_diff($this->withoutProduct($this->store->ratesWaitingForUpload()), $configured));
        $needed = array_merge($configured, $waiting);

        $map = $refused = [];
        foreach (array_filter([$configured, $waiting]) as $rates) {
            try {
                $map = array_replace($map, $this->setUp($rates, $needed));
                continue;
            } catch (CheckoutException $e) {
                self::rethrowWhenUnreachable($e);
                if (\count($rates) === 1) {
                    $refused[(string) $rates[0]] = $e;
                    continue;
                }
            }
            // The module refuses the whole request for one bad rate: ask for each on its own.
            foreach ($rates as $rate) {
                try {
                    $map = array_replace($map, $this->setUp([$rate], $needed));
                } catch (CheckoutException $e) {
                    self::rethrowWhenUnreachable($e);
                    $refused[(string) $rate] = $e;
                }
            }
        }
        if ($refused !== []) {
            throw self::refusal($refused);
        }

        return $map;
    }

    /** A shop that does not answer would not answer the next rate either, after another timeout. */
    private static function rethrowWhenUnreachable(CheckoutException $e): void
    {
        if ($e->getPrevious() instanceof TransportExceptionInterface) {
            throw $e;
        }
    }

    /**
     * One error for the refused rates, each reason once: «IVA 4 %: …».
     *
     * @param non-empty-array<int|string, CheckoutException> $refused keyed by rate
     */
    private static function refusal(array $refused): CheckoutException
    {
        $rates = [];
        foreach ($refused as $rate => $e) {
            $rates[$e->getMessage()][] = $rate . ' %';
        }
        $reasons = [];
        foreach ($rates as $reason => $names) {
            $reasons[] = 'IVA ' . implode(' y ', $names) . ': ' . $reason;
        }
        $last = end($refused);

        return new CheckoutException(implode('; ', $reasons), $last->getCode(), $last);
    }

    /**
     * The module answers every product it has created, also those of rates not asked
     * for: they are stored too, so a removed rate gets its ids back after
     * forgetPsProducts(). Not the $needed ones, which are asked for in their own
     * request: the module only checks that a product still exists when it is asked for
     * its rate.
     *
     * @param list<float> $rates
     * @param list<float> $needed
     *
     * @return array<string, array{id_product: int, slots: array<int, int>}>
     */
    private function setUp(array $rates, array $needed): array
    {
        $answer = $this->client->setupFreeItemProducts(array_map(
            static fn (float $rate): int|float => floor($rate) === $rate ? (int) $rate : $rate,
            $rates
        ));
        $products = \is_array($answer['products'] ?? null) ? $answer['products'] : [];

        $map = [];
        foreach ($rates as $rate) {
            $key = FreeItemSettingsStore::rateKey($rate);
            $map[$key] = self::entry($products[$key] ?? null)
                ?? throw new \RuntimeException(sprintf('PrestaShop did not return the generic product and its %d slots for VAT %s %%', FreeItemLine::MAX_SLOTS_PER_RATE, $key));
        }
        foreach (array_diff(VatRate::KNOWN, $needed) as $rate) {
            $key = FreeItemSettingsStore::rateKey($rate);
            $entry = self::entry($products[$key] ?? null);
            if ($entry !== null) {
                $map[$key] = $entry;
            }
        }
        $this->store->savePsProducts($map);

        return $map;
    }

    /** @return array{id_product: int, slots: array<int, int>}|null null without its product or any slot */
    private static function entry(mixed $answer): ?array
    {
        $idProduct = \is_array($answer) ? (int) ($answer['id_product'] ?? 0) : 0;
        $slots = [];
        for ($slot = 1; $slot <= FreeItemLine::MAX_SLOTS_PER_RATE; ++$slot) {
            $slots[$slot] = (int) ($answer['slots'][$slot] ?? 0);
        }

        return $idProduct < 1 || min($slots) < 1 ? null : ['id_product' => $idProduct, 'slots' => $slots];
    }

    /**
     * @param list<float> $rates
     *
     * @return list<float>
     */
    private function withoutProduct(array $rates): array
    {
        $stored = $this->store->loadPsProducts();

        return array_values(array_filter($rates, static fn (float $rate): bool => self::entry($stored[FreeItemSettingsStore::rateKey($rate)] ?? null) === null));
    }
}
