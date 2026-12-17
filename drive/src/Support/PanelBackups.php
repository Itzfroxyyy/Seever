<?php

namespace DriveBackups\Support;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/**
 * Every call this extension makes into the Panel's own backup code lives here, so a Panel
 * release that renames or reshapes one of those services is a change to this file only.
 *
 * Panel 2.0 exposes backups through contracts, which are what the Panel's own backup controller
 * resolves from the container:
 *   Pterodactyl\Contracts\Backups\InitiatesBackups             create a backup (limits are enforced there)
 *   Pterodactyl\Contracts\Backups\DeletesBackups               delete a backup
 *   Pterodactyl\Contracts\Backups\GeneratesBackupDownloadLinks signed, short-lived download link
 *                                                              (Wings, or a presigned S3 URL)
 *
 * Panel 1.x has no contracts, so the older services are used when the contracts are missing:
 *   Pterodactyl\Services\Backups\InitiateBackupService, DeleteBackupService,
 *   Pterodactyl\Services\Nodes\NodeJWTService, Pterodactyl\Extensions\Backups\BackupManager
 */
class PanelBackups
{
    private const INITIATES = 'Pterodactyl\\Contracts\\Backups\\InitiatesBackups';
    private const DELETES = 'Pterodactyl\\Contracts\\Backups\\DeletesBackups';
    private const DOWNLOAD_LINKS = 'Pterodactyl\\Contracts\\Backups\\GeneratesBackupDownloadLinks';

    /**
     * Starts a Panel backup. Wings finishes it in the background; poll find() for completed_at.
     *
     * @param  list<string> $ignored files and folders left out of the archive
     * @param  bool         $locked  a locked backup cannot be deleted by users or automated processes
     */
    public function create(Server $server, string $name, array $ignored = [], bool $locked = false): Backup
    {
        if (interface_exists(self::INITIATES)) {
            return app(self::INITIATES)->setIgnoredFiles($ignored)->setIsLocked($locked)->initiate($server, $name, false);
        }

        $class = 'Pterodactyl\\Services\\Backups\\InitiateBackupService';
        $this->require($class, self::INITIATES);

        return app($class)->setIgnoredFiles($ignored)->setIsLocked($locked)->handle($server, $name, false);
    }

    public function find(int $id): ?Backup
    {
        return Backup::query()->find($id);
    }

    public function delete(Backup $backup): void
    {
        if (interface_exists(self::DELETES)) {
            app(self::DELETES)->delete($backup);

            return;
        }

        $class = 'Pterodactyl\\Services\\Backups\\DeleteBackupService';
        $this->require($class, self::DELETES);

        app($class)->handle($backup);
    }

    /** A URL the Panel itself could hand to a browser to download the backup (valid a few minutes). */
    public function downloadUrl(Backup $backup, Server $server, User $user): string
    {
        if (interface_exists(self::DOWNLOAD_LINKS)) {
            return app(self::DOWNLOAD_LINKS)->generate($backup, $user);
        }

        if ($backup->disk === 's3') {
            return $this->s3Url($backup, $server);
        }

        $class = 'Pterodactyl\\Services\\Nodes\\NodeJWTService';
        $this->require($class, self::DOWNLOAD_LINKS);

        $token = app($class)
            ->setExpiresAt(CarbonImmutable::now()->addMinutes(15))
            ->setUser($user)
            ->setClaims([
                'backup_uuid' => $backup->uuid,
                'server_uuid' => $server->uuid,
            ])
            ->handle($server->node, $user->id . $server->uuid);

        return sprintf('%s/download/backup?token=%s', $server->node->getConnectionAddress(), $token->toString());
    }

    private function s3Url(Backup $backup, Server $server): string
    {
        $class = 'Pterodactyl\\Extensions\\Backups\\BackupManager';
        $this->require($class);

        try {
            $adapter = app($class)->adapter('s3');
            $client = $adapter->getClient();
            $request = $client->createPresignedRequest(
                $client->getCommand('GetObject', [
                    'Bucket' => $adapter->getBucket(),
                    'Key' => sprintf('%s/%s.tar.gz', $server->uuid, $backup->uuid),
                    'ContentType' => 'application/x-gzip',
                ]),
                CarbonImmutable::now()->addMinutes(15)
            );

            return (string) $request->getUri();
        } catch (Throwable $exception) {
            report($exception);

            throw new DriveBackupException('The S3 download link for this backup could not be created.');
        }
    }

    private function require(string $class, ?string $instead = null): void
    {
        if (!class_exists($class)) {
            throw new DriveBackupException(
                "This Panel version provides neither {$instead} nor {$class}. Update src/Support/PanelBackups.php for it.",
                500
            );
        }
    }
}
