<?php

namespace App\Support\Reports;

use App\Models\UtmVisit;
use App\Support\BotDetector;
use Illuminate\Http\Request;

/**
 * Parameter UTM pengunjung: dibaca dari query halaman, diingat di sesi (UTM baru menimpa yang lama), dan diteruskan
 * ke tautan beli /go/ agar klik tercatat dengan kampanye asalnya walau pengunjung sudah pindah halaman.
 * Nilai yang tampak seperti email atau nomor HP dibuang supaya data pribadi dari URL tidak tersimpan.
 */
class UtmTracker
{
    /** @var list<string> */
    public const KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'];

    private const SESSION_KEY = 'utm';

    private const VISITED_KEY = 'utm_visited';

    /** @return array<string, string> UTM dari query string; kosong bila tidak ada utm_source yang sah */
    public static function fromQuery(Request $request): array
    {
        $utm = [];
        foreach (self::KEYS as $key) {
            $value = self::clean($request->query($key));
            if ($value !== null) {
                $utm[$key] = $value;
            }
        }

        return isset($utm['utm_source']) ? $utm : [];
    }

    /** Simpan UTM halaman ini ke sesi, menggantikan seluruh UTM sebelumnya. */
    public static function remember(Request $request): void
    {
        $utm = self::fromQuery($request);
        if ($utm !== [] && $request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $utm);
        }
    }

    /** @return array<string, string> UTM untuk tautan beli: dari query halaman, bila tidak ada dari sesi */
    public static function current(?Request $request = null): array
    {
        $request ??= request();
        $utm = self::fromQuery($request);
        if ($utm !== [] || ! $request->hasSession()) {
            return $utm;
        }

        return array_filter((array) $request->session()->get(self::SESSION_KEY, []), 'is_string');
    }

    /** Catat kunjungan ber-UTM sekali per halaman + UTM per sesi (muat ulang tidak dihitung lagi). Bot dilewati. */
    public static function recordVisit(Request $request, ?int $productId = null): void
    {
        $utm = self::fromQuery($request);
        if ($utm === [] || ! $request->hasSession() || BotDetector::isBot($request->userAgent())) {
            return;
        }

        $path = $request->getPathInfo();
        $fingerprint = sha1($path.'|'.implode('|', $utm));
        $visited = (array) $request->session()->get(self::VISITED_KEY, []);
        if (in_array($fingerprint, $visited, true)) {
            return;
        }
        $request->session()->put(self::VISITED_KEY, array_slice([...$visited, $fingerprint], -50));

        UtmVisit::create([
            'utm_source' => $utm['utm_source'],
            'utm_medium' => $utm['utm_medium'] ?? null,
            'utm_campaign' => $utm['utm_campaign'] ?? null,
            'utm_content' => $utm['utm_content'] ?? null,
            'page_path' => mb_substr($path, 0, 2000),
            'product_id' => $productId,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 120),
            'created_at' => now(),
        ]);
    }

    /** Nilai UTM yang aman disimpan: dipangkas 255 karakter; kosong, email, atau nomor HP menjadi null. */
    public static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(mb_substr($value, 0, 255));
        if ($value === '' || self::looksPersonal($value)) {
            return null;
        }

        return $value;
    }

    private static function looksPersonal(string $value): bool
    {
        if (preg_match('/[^\s@]+@[^\s@]+\.[a-z]{2,}/i', $value) === 1) {
            return true;
        }

        // Nomor HP Indonesia (08…, 628…, +628…) atau deret angka panjang; spasi diabaikan
        return preg_match('/(?:\+?62|0)8\d{7,11}|\d{11,}/', preg_replace('/\s+/', '', $value)) === 1;
    }
}
