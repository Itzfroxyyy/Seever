<?php

namespace DriveBackups\Support;

use DriveBackups\Models\DriveAccount;
use Throwable;

/**
 * DriftX keeps ONE Google Drive account for the whole panel, entered by an administrator in
 * Administration -> DriftUI -> Google Drive backup. Nobody links their own account, so there is
 * no per-user connect button anywhere and no OAuth popup: the settings hold the account e-mail
 * and a refresh token, and the row below is kept in sync with them.
 */
final class DriveAccounts
{
    /** user_id of the shared row. 0 is never a real Panel user id. */
    public const SHARED_ID = 0;

    private static ?DriveAccount $cache = null;

    private static bool $loaded = false;

    public static function shared(): ?DriveAccount
    {
        if (self::$loaded) {
            return self::$cache;
        }
        self::$loaded = true;

        $settings = Settings::make();
        $token = $settings->accountRefreshToken();
        $email = $settings->accountEmail();

        try {
            $row = DriveAccount::query()->where('user_id', self::SHARED_ID)->first();

            if ($token === '') {
                return self::$cache = $row;
            }

            if ($row === null) {
                $row = new DriveAccount();
                $row->forceFill([
                    'user_id' => self::SHARED_ID,
                    'google_email' => $email !== '' ? $email : 'Google Drive',
                    'refresh_token' => $token,
                ])->save();
            } elseif ($row->refresh_token !== $token || ($email !== '' && $row->google_email !== $email)) {
                $row->forceFill([
                    'google_email' => $email !== '' ? $email : ($row->google_email ?: 'Google Drive'),
                    'refresh_token' => $token,
                ])->save();
            }

            return self::$cache = $row;
        } catch (Throwable) {
            // Table missing (migration not run yet): behave as "not connected".
            return self::$cache = null;
        }
    }

    public static function forget(): void
    {
        self::$loaded = false;
        self::$cache = null;
    }

    public static function connected(): bool
    {
        return self::shared() !== null;
    }

    public static function email(): ?string
    {
        return self::shared()?->google_email;
    }
}
