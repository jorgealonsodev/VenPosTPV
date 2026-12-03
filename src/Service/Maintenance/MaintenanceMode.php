<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Maintenance;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Maintenance mode (tpv:maintenance, Ajustes → Acerca de): while it is on only
 * administrators use the TPV; cashiers and print agents get 503 (MaintenanceListener)
 * and tpv:cron skips its jobs. The switch is a file, var/maintenance.json
 * ({"since": ISO time, "by": who}), so it works without the database: absent = off,
 * present (whatever it holds) = on.
 */
class MaintenanceMode
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/maintenance.json')] private readonly string $file,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    public function isOn(): bool
    {
        return is_file($this->file);
    }

    /** When it was turned on (ISO 8601), null when off or unknown. */
    public function since(): ?string
    {
        return $this->field('since');
    }

    /** Who turned it on, null when off or unknown. */
    public function by(): ?string
    {
        return $this->field('by');
    }

    /**
     * Turns it on; true when it was off. When already on it keeps the original time.
     *
     * @throws \RuntimeException when the file cannot be written
     */
    public function enable(?string $by): bool
    {
        if ($this->isOn()) {
            return false;
        }
        $content = json_encode(['since' => ($this->clock)()->format(\DateTimeInterface::ATOM), 'by' => $by], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $temporary = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $content) === false || !@rename($temporary, $this->file)) {
            @unlink($temporary);

            throw new \RuntimeException("Cannot write the maintenance file {$this->file}.");
        }

        return true;
    }

    /**
     * Turns it off; true when it was on.
     *
     * @throws \RuntimeException when the file cannot be removed
     */
    public function disable(): bool
    {
        if (!$this->isOn()) {
            return false;
        }
        if (!@unlink($this->file) && is_file($this->file)) {
            throw new \RuntimeException("Cannot remove the maintenance file {$this->file}.");
        }

        return true;
    }

    private function field(string $name): ?string
    {
        $raw = @file_get_contents($this->file);
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        $value = \is_array($data) ? ($data[$name] ?? null) : null;

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
