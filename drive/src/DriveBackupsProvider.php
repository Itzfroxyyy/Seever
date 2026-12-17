<?php

namespace DriveBackups;

use DriftXAddons\Backups\Services\AutoBackupRunner;
use DriftXAddons\Backups\Settings\BackupSettings;
use DriftXAddons\Config\Settings\ConfigSettings;
use DriveBackups\Http\Controllers\AccountController;
use DriveBackups\Http\Controllers\LicenseController;
use DriveBackups\Support\License;
use DriveBackups\Services\DriveBackupService;
use DriveBackups\Support\Retention;
use DriveBackups\Support\PanelPresence;
use DriftXAddons\Plugins\Settings\AddonStore;
use DriftXAddons\Plugins\Settings\PluginSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Extensions\ExtensionProvider;

class DriveBackupsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        // routes/server.php => /api/client/servers/{server}/extensions/drive-backups
        // routes/client.php => /api/client/extensions/drive-backups
        // Add-ons (Plugin installer): settings live in dx_addon_settings, edited in DriftX settings -> Addons.
        $this->app->singleton(PluginSettings::class, fn () => new PluginSettings(new AddonStore('plugins')));

        $this->app->singleton(BackupSettings::class, fn () => new BackupSettings(new AddonStore('backups')));

        $this->app->singleton(ConfigSettings::class, fn () => new ConfigSettings(new AddonStore('config')));

        $this->registerApiRoutes();
        $this->loadExtensionMigrations();

        // Google redirects the browser here after sign-in, so it runs on the Panel session (a plain
        // page navigation): GET /api/client/extensions/drive-backups/callback
        Route::middleware(['web'])
            ->prefix('api/client/extensions/driftx')
            ->group(function () {
                Route::get('/callback', [AccountController::class, 'callback']);
                // Public: whether DriftX Premium is on (the login page shows the watermark too). Never returns the key.
                Route::get('/license/status', [LicenseController::class, 'status']);
            });

        // Token-scoped map assets do not use the panel session: the sandboxed webapp has an opaque origin.
        Route::get('/driftx/maps/{serverUuid}/{token}/{path}', [\DriftXAddons\Config\Http\Controllers\BlueMapGatewayController::class, 'asset'])
            ->where(['serverUuid' => '[0-9a-f-]{36}', 'token' => '[a-f0-9]{64}', 'path' => '.+']);

        // Scheduled backups: the Panel's own scheduler (the `schedule:run` cron every minute) ticks this.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => app(DriveBackupService::class)->runDueSchedules())
                ->name('drive-backups:schedules')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            // Backups add-on: automatic Panel backups that are due (per-server schedule, interval and retention).
            $schedule->call(fn () => app(AutoBackupRunner::class)->runDue())
                ->name('driftx:auto-backups')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            $schedule->call(fn () => app(PanelPresence::class)->sendHeartbeat())
                ->name('driftx:panel-presence')
                ->everyMinute()
                ->withoutOverlapping();

            // Premium: re-check the license key every hour, so a revoked or expired key switches Premium off.
            $schedule->call(fn () => License::refresh(true))
                ->name('driftx:license')
                ->hourly()
                ->withoutOverlapping();

            // Fetch vanilla textures once per panel, outside web requests. On failure retry hourly.
            $schedule->call(function () {
                $destination = storage_path('app/driftx/minecraft-textures/26.2');
                if (is_file($destination . '/index.json')) {
                    return;
                }
                if (!\Illuminate\Support\Facades\Cache::add('driftx:vanilla-textures-26.2-attempt', true, 3600)) {
                    return;
                }
                try {
                    $process = new \Symfony\Component\Process\Process(['python3', __DIR__ . '/Support/minecraft-textures.py', $destination]);
                    $process->setTimeout(300);
                    $process->mustRun();
                } catch (\Throwable $error) {
                    \Illuminate\Support\Facades\Log::warning('DriftX vanilla texture cache could not be installed: ' . $error->getMessage());
                }
            })->name('driftx:vanilla-textures-26.2')->everyFiveMinutes()->withoutOverlapping(10);

            // Log and history housekeeping, per the retention settings on the admin page.
            $schedule->call(fn () => app(Retention::class)->run())
                ->name('drive-backups:retention')
                ->dailyAt('04:15')
                ->withoutOverlapping();
        });
    }
}
