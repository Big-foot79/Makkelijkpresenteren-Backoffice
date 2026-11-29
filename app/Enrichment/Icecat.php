<?php

namespace App\Enrichment;

use App\Models\IcecatSheet;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

/**
 * Open Icecat Live API: one product sheet per EAN, in Dutch, with the shop name of the Open Icecat
 * account (Systeem -> Instellingen). Every answer is stored, also "not found", so the backoffice
 * does not ask again on every screen.
 */
class Icecat
{
    public const URL = 'https://live.icecat.biz/api';

    /** A sheet younger than this is used as is. */
    public const REFRESH_AFTER_DAYS = 30;

    public function sheet(string $ean, bool $refresh = false): IcecatSheet
    {
        $sheet = IcecatSheet::query()->where('ean', $ean)->first();

        if ($sheet && ! $refresh && $sheet->fetched_at->gt(now()->subDays(self::REFRESH_AFTER_DAYS))) {
            return $sheet;
        }

        return $this->fetch($ean);
    }

    public function fetch(string $ean): IcecatSheet
    {
        $response = Http::timeout(30)->acceptJson()->get(self::URL, [
            'lang' => Setting::read('icecat.language', 'NL'),
            'shopname' => Setting::read('icecat.username', 'provisionav'),
            'GTIN' => $ean,
            'content' => '',
        ]);

        $json = $response->json() ?? [];
        $ok = $response->successful() && ($json['msg'] ?? null) === 'OK' && isset($json['data']);
        $data = $ok ? new IcecatData($json['data']) : null;

        return IcecatSheet::query()->updateOrCreate(['ean' => $ean], [
            'source' => 'live',
            'status' => $ok ? 'ok' : ($response->status() === 404 || str_contains((string) ($json['Message'] ?? $json['message'] ?? ''), 'not') ? 'not_found' : 'error'),
            'message' => $ok ? null : str((string) ($json['Message'] ?? $json['message'] ?? $json['msg'] ?? "HTTP {$response->status()}"))->limit(250)->toString(),
            'title' => $data?->title(),
            'brand' => $data?->brand(),
            'category' => $data?->category(),
            'data' => $ok ? $json['data'] : null,
            'fetched_at' => now(),
        ]);
    }
}
