<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Cron;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use VenPosTPV\Service\Fiscal\Journal\FiscalJournalGuardCache;

/**
 * The single scheduled task (tpv:cron, every minute): launches the jobs due now.
 * Minute jobs run every time. A nightly job runs when its last success is older
 * than the latest occurrence of its hour (so a missed hour runs at the next
 * minute); after a failure it is tried again no sooner than 30 minutes later, at
 * most 3 times a night. That accounting is kept both in the database and in a
 * local marker (CronAttemptMarker), and a nightly job runs only when both say it
 * is due, so a database that refuses writes cannot relaunch it every minute. A
 * state that cannot be read counts as no information. A job still running from an earlier run is skipped, and
 * so is a nightly job while another nightly job runs. A state that cannot be
 * saved never stops the run.
 *
 * While the database is behind the fiscal journal (FiscalJournalGuardCache), a job
 * not in RUNS_WHILE_JOURNAL_BLOCKED waits: it is not launched, its state shows
 * BLOCKED_BY_FISCAL_JOURNAL, no attempt is counted, and it runs at the first minute
 * after the documents are recovered. Deny by default, as the API: a job added later
 * waits unless it is listed.
 *
 * A minute job that fails for a transient reason (isTransientFailure(): the database
 * or the shop briefly unreachable) is not reported (not in the report's failures, so
 * tpv:cron writes nothing to STDERR and the panel mails nothing) until it has been
 * failing that way for TRANSIENT_GRACE_SECONDS since the first failure of the streak;
 * from then on it is reported every run. Its state (last_error) is saved as for any
 * failure, so the status page shows it. A success or a failure that is not transient
 * ends the streak, and the latter is reported at once. The streak lives in a local
 * file (CronTransientStreak), not in the database, which is what may be down; when it
 * cannot be saved the failure is reported. Nightly jobs are always reported: they
 * only get MAX_ATTEMPTS_PER_NIGHT attempts.
 *
 * While maintenance mode is on (run(maintenance: true)), only the jobs in
 * RUNS_DURING_MAINTENANCE are considered; the others are left alone as if they were
 * not due (no state, no attempt, not in the report), so the nightly ones missed
 * meanwhile run at the first minute after maintenance ends.
 */
class CronRunner
{
    private const RETRY_AFTER_SECONDS = 1800;
    private const MAX_ATTEMPTS_PER_NIGHT = 3;
    private const RUNNING_WITHIN_SECONDS = 300;
    private const ERROR_MAX_LENGTH = 300;
    private const NIGHTLY_LOCK = 'cron-nightly';
    private const TRANSIENT_GRACE_SECONDS = 300;

    /**
     * Errors that mean the database or the shop was briefly unreachable (matched
     * case-insensitively anywhere in the error text): see isTransientFailure().
     */
    private const TRANSIENT_FAILURE_PATTERNS = [
        '/SQLSTATE\[HY000\] \[2002\]/i',              // cannot connect to MySQL
        '/\[2006\]|MySQL server has gone away/i',
        '/\[2013\]|Lost connection to MySQL/i',
        '/\[1040\]|Too many connections/i',
        '/SQLSTATE\[08/i',                              // connection exception class
        '/PrestaShop API network error/i',
        '/PrestaShop API HTTP error 5\d\d/i',
        '/PrestaShop API rate limit exceeded/i',
    ];

    /**
     * The jobs that insert no row whose id the recovery (tpv:fiscal:replay) needs, so
     * they keep running while the database is behind the fiscal journal:
     * - journal: completes and checks the journal, and keeps the shop copy going;
     * - outbox: only updates existing rows (outbox, order_meta, movement, customer);
     * - stock, catalog: the product cache tables, never journaled.
     * Left out: customers, which inserts `customer` rows (a sale and its upload row
     * recovered from the journal point at their customer by local id); and backup:
     * each blocked night would add a dump of the restored database, which is behind,
     * and the rotation would end up deleting every good dump taken before.
     */
    public const RUNS_WHILE_JOURNAL_BLOCKED = ['journal', 'outbox', 'stock', 'catalog'];

    /**
     * The jobs that only touch the TPV itself, so they keep running in maintenance mode
     * (administrators may test sales then, and the fiscal journal guard would block the
     * till if the journal fell behind): journal (the journal folders and the alert
     * e-mail) and backup (a dump of the TPV database). Left out: every job that talks
     * to the shop (outbox, stock, catalog, customers). Deny by default: a job added
     * later waits for the end of maintenance unless it is listed.
     */
    public const RUNS_DURING_MAINTENANCE = ['journal', 'backup'];

    public const BLOCKED_BY_FISCAL_JOURNAL = 'Esperando: la base de datos está por detrás del diario fiscal. Se ejecutará cuando un administrador recupere los documentos (Ajustes → VERI*FACTU → Diario fiscal).';

    private readonly \DateTimeZone $timezone;
    private readonly CronAttemptMarker $marker;
    private readonly CronTransientStreak $streak;

    public function __construct(
        private readonly CronStateStore $store,
        private readonly CronLock $lock,
        #[Autowire('%env(PS_SHOP_TIMEZONE)%')] string $timezone = 'Europe/Madrid',
        ?CronAttemptMarker $marker = null,
        private readonly ?FiscalJournalGuardCache $journalGuard = null,
        ?CronTransientStreak $streak = null,
    ) {
        $this->marker = $marker ?? new CronAttemptMarker($lock->directory());
        $this->streak = $streak ?? new CronTransientStreak($lock->directory());
        try {
            $this->timezone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $this->timezone = new \DateTimeZone('Europe/Madrid');
        }
    }

    /** @return list<CronJob> */
    public static function jobs(): array
    {
        return [
            // First, so the upload that follows finds the journal lines (fiscal-journal D9).
            new CronJob('journal', 'Diario fiscal', 'tpv:fiscal:journal'),
            new CronJob('outbox','Subida de ventas', 'tpv:sync:outbox'),
            new CronJob('stock', 'Stock', 'tpv:catalog:sync', ['--stock-only' => true]),
            new CronJob('catalog', 'Catálogo completo', 'tpv:catalog:sync', ['--full' => true], '03:00'),
            new CronJob('customers', 'Clientes', 'tpv:customers:sync', [], '03:30'),
            new CronJob('backup', 'Copia de seguridad', 'tpv:backup:database', [], '04:00'),
        ];
    }

    /**
     * @param callable(CronJob): CronJobOutcome $launch      runs the job's command
     * @param bool                              $maintenance only the RUNS_DURING_MAINTENANCE jobs are considered
     */
    public function run(callable $launch, ?\DateTimeImmutable $now = null, bool $maintenance = false): CronReport
    {
        $clock = fn (): \DateTimeImmutable => ($now ?? new \DateTimeImmutable())->setTimezone($this->timezone);
        $this->save(fn () => $this->store->recordRun($clock()));

        $launched = $failures = $skipped = $errors = $tolerated = [];
        $journalBlocked = null;
        foreach (self::jobs() as $job) {
            if ($maintenance && !\in_array($job->id, self::RUNS_DURING_MAINTENANCE, true)) {
                continue;
            }
            $at = $clock();
            $state = $this->readState($job);
            if (!$this->isDue($job, $state, $at) || ($job->dailyAt !== null && !$this->isDue($job, $this->marker->state($job->id), $at))) {
                continue;
            }
            if (!\in_array($job->id, self::RUNS_WHILE_JOURNAL_BLOCKED, true) && ($journalBlocked ??= $this->journalBlocked())) {
                $skipped[] = $job->id;
                if (($state['last_error'] ?? null) !== self::BLOCKED_BY_FISCAL_JOURNAL) {
                    $state['last_error'] = self::BLOCKED_BY_FISCAL_JOURNAL;
                    $this->save(function () use ($job, $state): void {
                        $this->store->refreshConnection();
                        $this->store->saveJob($job->id, $state);
                    });
                }
                continue;
            }
            // A nightly job also takes the nightly lock, so two nightly jobs never
            // run at the same time (a backup taken during the catalog write).
            $locks = $job->dailyAt !== null ? [self::NIGHTLY_LOCK, 'cron-' . $job->id] : ['cron-' . $job->id];
            try {
                $held = $this->acquireAll($locks);
            } catch (\Throwable $e) {
                $launched[] = $failures[] = $job->id;
                $errors[$job->id] = $this->record($job, $state, $at, $e->getMessage());
                continue;
            }
            if (!$held) {
                $skipped[] = $job->id;
                continue;
            }

            $launched[] = $job->id;
            try {
                if ($job->dailyAt !== null) {
                    $this->marker->begin($job->id, $this->latestOccurrence($job->dailyAt, $at), $at);
                }
                $this->store->refreshConnection();
                try {
                    $outcome = $launch($job);
                    $error = $outcome->exitCode === 0 ? null : self::lastLine($outcome->output, $outcome->exitCode);
                } catch (\Throwable $e) {
                    $error = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
                }
                if ($job->dailyAt !== null) {
                    $this->marker->finish($job->id, $error === null);
                }
                $recorded = $this->record($job, $state, $at, $error);
                if ($error === null || $recorded === null) {
                    $this->endStreak($job);
                } else {
                    $errors[$job->id] = $recorded;
                    if ($this->tolerates($job, $error, $at)) {
                        $tolerated[] = $job->id;
                    } else {
                        $failures[] = $job->id;
                    }
                }
            } finally {
                // Saved before the lock is freed: another process must not start
                // a nightly job that has just finished.
                foreach (array_reverse($locks) as $lockName) {
                    $this->lock->release($lockName);
                }
            }
        }

        return new CronReport($launched, $failures, $skipped, $errors, $tolerated);
    }

    /** True when the error text says the database or the shop was briefly unreachable. */
    public static function isTransientFailure(string $error): bool
    {
        foreach (self::TRANSIENT_FAILURE_PATTERNS as $pattern) {
            if (preg_match($pattern, $error) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a failed job is left unreported for now: a minute job failing for a
     * transient reason for less than TRANSIENT_GRACE_SECONDS. Any doubt reports it.
     */
    private function tolerates(CronJob $job, string $error, \DateTimeImmutable $at): bool
    {
        if ($job->dailyAt !== null) {
            return false;
        }
        if (!self::isTransientFailure($error)) {
            $this->endStreak($job);

            return false;
        }
        try {
            // A start later than now (a clock that was ahead) counts as no streak.
            $since = self::notAfter($this->streak->since($job->id), $at);
            if ($since === null) {
                return $this->streak->start($job->id, $at);
            }

            return $at->getTimestamp() - $since->getTimestamp() < self::TRANSIENT_GRACE_SECONDS;
        } catch (\Throwable) {
            return false;
        }
    }

    private function endStreak(CronJob $job): void
    {
        if ($job->dailyAt !== null) {
            return;
        }
        try {
            $this->streak->end($job->id);
        } catch (\Throwable) {
        }
    }

    /** A guard that cannot answer never holds a job back (the guard itself logs why). */
    private function journalBlocked(): bool
    {
        if ($this->journalGuard === null) {
            return false;
        }
        try {
            $this->store->refreshConnection();

            return $this->journalGuard->blocks();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The job's stored state; empty (no information) when it cannot be read.
     *
     * @return array<string, mixed>
     */
    private function readState(CronJob $job): array
    {
        try {
            return $this->store->job($job->id);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Takes every lock or none: false (holding nothing) when another process holds one.
     *
     * @param list<string> $names
     */
    private function acquireAll(array $names): bool
    {
        $acquired = [];
        try {
            foreach ($names as $name) {
                if (!$this->lock->acquire($name)) {
                    break;
                }
                $acquired[] = $name;
            }
        } catch (\Throwable $e) {
            foreach (array_reverse($acquired) as $name) {
                $this->lock->release($name);
            }
            throw $e;
        }
        if (\count($acquired) === \count($names)) {
            return true;
        }
        foreach (array_reverse($acquired) as $name) {
            $this->lock->release($name);
        }

        return false;
    }

    /**
     * @return array{last_run_at: ?string, running: bool, jobs: list<array{id: string, label: string, daily_at: ?string, last_attempt_at: ?string, last_success_at: ?string, last_error: ?string}>}
     */
    public function status(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $lastRun = $this->store->lastRun();
        $jobs = [];
        foreach (self::jobs() as $job) {
            $state = $this->store->job($job->id);
            $jobs[] = [
                'id' => $job->id,
                'label' => $job->label,
                'daily_at' => $job->dailyAt,
                'last_attempt_at' => $this->format(self::date($state['last_attempt_at'] ?? null)),
                'last_success_at' => $this->format(self::date($state['last_success_at'] ?? null)),
                'last_error' => \is_string($state['last_error'] ?? null) ? $state['last_error'] : null,
            ];
        }

        return [
            'last_run_at' => $this->format($lastRun),
            'running' => self::notAfter($lastRun, $now) !== null && $now->getTimestamp() - $lastRun->getTimestamp() <= self::RUNNING_WITHIN_SECONDS,
            'jobs' => $jobs,
        ];
    }

    /** @param array<string, mixed> $state */
    private function isDue(CronJob $job, array $state, \DateTimeImmutable $now): bool
    {
        if ($job->dailyAt === null) {
            return true;
        }
        $occurrence = $this->latestOccurrence($job->dailyAt, $now);
        // A date later than now (a clock that was ahead) counts as not set.
        $success = self::notAfter(self::date($state['last_success_at'] ?? null), $now);
        if ($success !== null && $success >= $occurrence) {
            return false;
        }
        if (($state['failed_for'] ?? null) !== $occurrence->format(\DATE_ATOM)) {
            return true;
        }
        if ((int) ($state['failed_attempts'] ?? 0) >= self::MAX_ATTEMPTS_PER_NIGHT) {
            return false;
        }
        $attempt = self::notAfter(self::date($state['last_attempt_at'] ?? null), $now);

        return $attempt === null || $now->getTimestamp() - $attempt->getTimestamp() >= self::RETRY_AFTER_SECONDS;
    }

    /** The most recent moment (at or before $now) the clock showed $dailyAt in the shop timezone. */
    private function latestOccurrence(string $dailyAt, \DateTimeImmutable $now): \DateTimeImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $dailyAt));
        $local = $now->setTimezone($this->timezone);
        $today = $local->setTime($hour, $minute);

        return $today > $local ? $today->modify('-1 day')->setTime($hour, $minute) : $today;
    }

    /**
     * Saves the job's result and returns its stored error (null on success).
     *
     * @param array<string, mixed> $state
     */
    private function record(CronJob $job, array $state, \DateTimeImmutable $at, ?string $error): ?string
    {
        $state['last_attempt_at'] = $at->format(\DATE_ATOM);
        if ($error === null) {
            $state['last_success_at'] = $at->format(\DATE_ATOM);
            $state['last_error'] = null;
            unset($state['failed_for'], $state['failed_attempts']);
        } else {
            $state['last_error'] = mb_substr($error, 0, self::ERROR_MAX_LENGTH);
            if ($job->dailyAt !== null) {
                $occurrence = $this->latestOccurrence($job->dailyAt, $at)->format(\DATE_ATOM);
                $sameNight = ($state['failed_for'] ?? null) === $occurrence;
                $state['failed_for'] = $occurrence;
                $state['failed_attempts'] = ($sameNight ? (int) ($state['failed_attempts'] ?? 0) : 0) + 1;
            }
        }
        $this->save(function () use ($job, $state): void {
            $this->store->refreshConnection();
            $this->store->saveJob($job->id, $state);
        });

        return $error === null ? null : $state['last_error'];
    }

    /** A state write that fails is lost (the stored state stays as it was); the run goes on. */
    private function save(callable $write): void
    {
        try {
            $write();
        } catch (\Throwable) {
        }
    }

    private static function notAfter(?\DateTimeImmutable $at, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return $at !== null && $at <= $now ? $at : null;
    }

    private static function lastLine(string $output, int $exitCode): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: []), static fn (string $l): bool => $l !== ''));

        return $lines !== [] ? $lines[\count($lines) - 1] : "Terminó con el código {$exitCode}.";
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function format(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone($this->timezone)->format(\DATE_ATOM);
    }
}
