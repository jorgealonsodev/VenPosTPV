<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Catalog\Exception;

use RuntimeException;

/** Another catalog write (the full or the stock sync, another click) still holds CatalogWriteLock. */
final class CatalogWriteBusyException extends RuntimeException
{
    public static function after(int $seconds): self
    {
        return new self(sprintf('Another catalog write is still running after waiting %d s', $seconds));
    }
}
