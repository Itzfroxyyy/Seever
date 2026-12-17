<?php

namespace DriveBackups\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

final class PanelPresence
{
    public function sendHeartbeat(): void
    {
        $panelUrl = trim((string) config('app.url'));
        $address = parse_url($panelUrl);

        if ($address === false || strlen($panelUrl) > 512
            || ! in_array(strtolower($address['scheme'] ?? ''), ['http', 'https'], true)
            || empty($address['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($address))) {
            return;
        }

        try {
            Http::acceptJson()->connectTimeout(2)->timeout(4)->withoutRedirecting()
                ->post('https://x.driftdev.site/api/panels', ['panelUrl' => $panelUrl]);
        } catch (Throwable) {
            // If the site is unavailable, retry at the next scheduled minute.
        }
    }
}
