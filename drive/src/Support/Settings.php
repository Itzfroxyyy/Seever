<?php

namespace DriveBackups\Support;

use DriveBackups\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The extension's settings, stored in its own table and edited on the Drive Backups admin page.
 * The Google client secret is stored encrypted and is never sent to the browser. The client ID
 * and secret can also come from DRIVE_BACKUPS_CLIENT_ID / DRIVE_BACKUPS_CLIENT_SECRET in the
 * process environment when nothing is saved.
 */
final class Settings
{
    /** Page layouts users can be offered. The admin picks the default and which ones users may switch to. */
    public const LAYOUTS = ['stacked', 'columns', 'tabs', 'compact'];

    public const DEFAULTS = [
        'client_id' => '',
        'allow_schedules' => true,
        'max_retention' => 30,
        'layout' => 'stacked',
        'user_layout' => true,
        'log_retention_days' => 90,
        'history_retention_days' => 0,
        'account_email' => '',
    ];

    /** @var array<string, string|null>|null */
    private ?array $rows = null;

    public static function make(): self
    {
        return new self();
    }

    public function clientId(): string
    {
        return trim((string) ($this->raw('client_id') ?: env('DRIVE_BACKUPS_CLIENT_ID', '')));
    }

    public function clientSecret(): string
    {
        $stored = $this->raw('client_secret');
        if ($stored !== null && $stored !== '') {
            try {
                return trim(Crypt::decryptString($stored));
            } catch (Throwable) {
                // Panel APP_KEY changed: the saved secret is unreadable and must be entered again.
            }
        }

        return trim((string) env('DRIVE_BACKUPS_CLIENT_SECRET', ''));
    }

    /** The Google account the whole panel backs up to. Shown in DriftUI. */
    public function accountEmail(): string
    {
        return trim((string) ($this->raw('account_email') ?: ''));
    }

    /** The refresh token of that account, stored encrypted. Never sent to the browser. */
    public function accountRefreshToken(): string
    {
        $stored = $this->raw('account_refresh_token');
        if ($stored !== null && $stored !== '') {
            try {
                return trim(Crypt::decryptString($stored));
            } catch (Throwable) {
                // Panel APP_KEY changed: the saved token is unreadable and must be entered again.
            }
        }

        return '';
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function allowSchedules(): bool
    {
        $value = $this->raw('allow_schedules');

        return $value === null ? self::DEFAULTS['allow_schedules'] : $value === '1';
    }

    public function maxRetention(): int
    {
        $value = $this->raw('max_retention');

        return $value === null ? self::DEFAULTS['max_retention'] : max(1, min(500, (int) $value));
    }

    public function layout(): string
    {
        $value = (string) $this->raw('layout');

        return in_array($value, self::LAYOUTS, true) ? $value : self::DEFAULTS['layout'];
    }

    /** @return list<string> Always contains the default layout; every layout when nothing is saved. */
    public function allowedLayouts(): array
    {
        $saved = $this->raw('layouts');
        $list = $saved === null ? self::LAYOUTS : array_values(array_intersect(self::LAYOUTS, explode(',', $saved)));

        return array_values(array_intersect(self::LAYOUTS, array_merge($list, [$this->layout()])));
    }

    public function allowUserLayout(): bool
    {
        $value = $this->raw('user_layout');

        return $value === null ? self::DEFAULTS['user_layout'] : $value === '1';
    }

    /** How long activity log lines are kept, in days. 0 keeps them forever. */
    public function logRetentionDays(): int
    {
        $value = $this->raw('log_retention_days');

        return $value === null ? self::DEFAULTS['log_retention_days'] : max(0, min(3650, (int) $value));
    }

    /** How long removed backups stay in the history, in days. 0 keeps them forever. */
    public function historyRetentionDays(): int
    {
        $value = $this->raw('history_retention_days');

        return $value === null ? self::DEFAULTS['history_retention_days'] : max(0, min(3650, (int) $value));
    }

    /** What the admin page shows. The secret itself is never included. */
    public function forAdmin(): array
    {
        return [
            'client_id' => $this->clientId(),
            'has_secret' => $this->clientSecret() !== '',
            'allow_schedules' => $this->allowSchedules(),
            'max_retention' => $this->maxRetention(),
            'layout' => $this->layout(),
            'layouts' => $this->allowedLayouts(),
            'user_layout' => $this->allowUserLayout(),
            'log_retention_days' => $this->logRetentionDays(),
            'history_retention_days' => $this->historyRetentionDays(),
            'account_email' => $this->accountEmail(),
            'has_refresh_token' => $this->accountRefreshToken() !== '',
            'connected' => DriveAccounts::connected(),
            'connected_email' => DriveAccounts::email(),
            'redirect_uri' => \DriveBackups\Google\GoogleOAuth::redirectUri(),
        ];
    }

    /**
     * @param  array{client_id: string, client_secret?: string|null, allow_schedules: bool, max_retention: int, layout?: string, layouts?: list<string>, user_layout?: bool, log_retention_days?: int|null, history_retention_days?: int|null}  $values
     *                                                                                                              An empty or missing client_secret keeps the saved one.
     */
    public static function save(array $values): void
    {
        $rows = [
            'client_id' => trim($values['client_id']),
            'allow_schedules' => $values['allow_schedules'] ? '1' : '0',
            'max_retention' => (string) max(1, min(500, (int) $values['max_retention'])),
        ];

        if (isset($values['layout']) && in_array($values['layout'], self::LAYOUTS, true)) {
            $default = $values['layout'];
            $allowed = array_values(array_intersect(self::LAYOUTS, array_merge($values['layouts'] ?? self::LAYOUTS, [$default])));
            $rows['layout'] = $default;
            $rows['layouts'] = implode(',', $allowed);
        }
        if (isset($values['user_layout'])) {
            $rows['user_layout'] = $values['user_layout'] ? '1' : '0';
        }

        $rows['account_email'] = trim((string) ($values['account_email'] ?? ''));

        $token = trim((string) ($values['account_refresh_token'] ?? ''));
        if ($token !== '') {
            $rows['account_refresh_token'] = Crypt::encryptString($token);
        }

        foreach (['log_retention_days', 'history_retention_days'] as $key) {
            if (isset($values[$key])) {
                $rows[$key] = (string) max(0, min(3650, (int) $values[$key]));
            }
        }

        $secret = trim((string) ($values['client_secret'] ?? ''));
        if ($secret !== '') {
            $rows['client_secret'] = Crypt::encryptString($secret);
        }

        foreach ($rows as $name => $value) {
            Setting::query()->updateOrCreate(['name' => $name], ['value' => $value]);
        }

        DriveAccounts::forget();
    }

    private function raw(string $name): ?string
    {
        if ($this->rows === null) {
            $this->rows = [];
            try {
                $this->rows = Setting::query()->pluck('value', 'name')->all();
            } catch (Throwable) {
                // Table missing (migration not run yet): use the defaults.
            }
        }

        return $this->rows[$name] ?? null;
    }
}
