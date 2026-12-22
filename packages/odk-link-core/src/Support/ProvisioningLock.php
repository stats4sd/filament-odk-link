<?php

namespace Stats4sd\OdkLink\Core\Support;

use Closure;
use Illuminate\Database\Connection;
use Stats4sd\OdkLink\Core\Central\CentralTimeouts;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\Project;

/**
 * Serialises provisioning on ODK Central per owner; the platform is owner key 0.
 *
 * It is a MySQL named lock, not a transaction and not a row lock, so requests to another server are allowed
 * while it is held. MySQL frees it when the connection ends, so a killed worker leaves nothing behind, and it
 * can be taken again on the connection that holds it.
 *
 * It spares the common case a wasted request. The guarantee is the unique keys of `odk_projects` and
 * `odk_app_users` with the guarded updates of the provisioners, which hold even when this lock is lost.
 */
class ProvisioningLock
{
    private const int SecondsBeyondARequest = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws ProvisioningRefused `provisioning_busy` when another caller holds it for longer than a request may take
     */
    public function hold(int $ownerKey, Closure $work): mixed
    {
        $connection = (new Project)->getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $work();
        }

        $name = $this->name($connection, $ownerKey);
        $held = $connection->selectOne('select GET_LOCK(?, ?) as held', [$name, $this->waitSeconds()], useReadPdo: false);

        if ((int) ($held->held ?? 0) !== 1) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProvisioningBusy);
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('select RELEASE_LOCK(?) as released', [$name], useReadPdo: false);
        }
    }

    /** The name is per database, so two installations on one MySQL server do not wait for each other. */
    public function name(Connection $connection, int $ownerKey): string
    {
        return 'odk-link:' . sha1("{$connection->getDatabaseName()}|provision|{$ownerKey}");
    }

    protected function waitSeconds(): int
    {
        return CentralTimeouts::fromConfig()->request + self::SecondsBeyondARequest;
    }
}
