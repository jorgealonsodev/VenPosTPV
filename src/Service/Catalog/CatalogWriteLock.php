<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Catalog;

use Doctrine\DBAL\Connection;

/**
 * The one mutex of every write to the synced catalog tables: the full sync, the
 * stock sync and the import of missing products. Row locks cannot order them: on
 * an empty catalog (a fresh install's first load) InnoDB only takes gap locks,
 * which never conflict, and the writers deadlocked each other. A MySQL named lock
 * works with empty tables, needs no table of its own and is freed by MySQL if the
 * session dies. Named after the database, so two installs on one server do not
 * wait for each other. Taken after the remote reads: it is held only while writing.
 */
final class CatalogWriteLock
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** Waits up to $seconds for the lock; false when another writer still holds it. */
    public function acquire(int $seconds): bool
    {
        return (int) $this->connection->fetchOne("SELECT GET_LOCK(CONCAT('tpv_catalog_write_', MD5(DATABASE())), ?)", [$seconds]) === 1;
    }

    public function release(): void
    {
        try {
            $this->connection->fetchOne("SELECT RELEASE_LOCK(CONCAT('tpv_catalog_write_', MD5(DATABASE())))");
        } catch (\Throwable) {
            // A lost session already freed it.
        }
    }
}
