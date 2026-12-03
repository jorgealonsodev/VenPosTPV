<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Cron;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Since when a minute job has been failing for a transient reason (the database
 * or the shop briefly down), kept in a local file next to the locks
 * (<directory>/cron-<id>.transient, JSON {"since": ATOM}): the database is what
 * may be down, so it cannot hold it. A missing, unreadable or corrupt file means
 * no streak; a file that cannot be written is ignored (start() says so).
 */
class CronTransientStreak
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var')] private readonly string $directory,
    ) {
    }

    /** When the job's current streak of transient failures began; null when there is none. */
    public function since(string $id): ?\DateTimeImmutable
    {
        $json = @file_get_contents($this->path($id));
        $data = \is_string($json) ? json_decode($json, true) : null;
        if (!\is_array($data) || !\is_string($data['since'] ?? null)) {
            return null;
        }
        $since = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $data['since']);

        return $since !== false ? $since : null;
    }

    /**
     * Starts a streak at $at. Written to a temporary file and renamed, so a reader
     * never sees half a file.
     *
     * @return bool false when it could not be saved
     */
    public function start(string $id, \DateTimeImmutable $at): bool
    {
        $temporary = null;
        try {
            if (!is_dir($this->directory)) {
                @mkdir($this->directory, 0775, true);
            }
            $temporary = $this->path($id) . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temporary, json_encode(['since' => $at->format(\DATE_ATOM)], \JSON_THROW_ON_ERROR)) !== false
                && @rename($temporary, $this->path($id))) {
                return true;
            }
            @unlink($temporary);
        } catch (\Throwable) {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }

        return false;
    }

    /** Ends the job's streak (a success, or a failure that is not transient). */
    public function end(string $id): void
    {
        if (is_file($this->path($id))) {
            @unlink($this->path($id));
        }
    }

    private function path(string $id): string
    {
        return $this->directory . '/cron-' . $id . '.transient';
    }
}
