<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Support\GoogleMerchant\MerchantApiClient;
use App\Support\GoogleMerchant\ProductInputMapper;
use App\Support\GoogleMerchant\ProductSync;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;

/**
 * Status Google Merchant di tabel produk dan notifikasi hasil kiriman, supaya admin tahu
 * produk mana yang sudah tayang di Google, mana yang perlu update, dan apakah kiriman terakhir berhasil.
 */
class GoogleMerchantStatus
{
    public static function column(): TextColumn
    {
        return TextColumn::make('google_merchant_status')->label('Google')
            ->state(fn (Product $record) => self::forProduct($record)['label'])
            ->badge()
            ->color(fn (Product $record) => self::forProduct($record)['color'])
            ->tooltip(fn (Product $record) => self::forProduct($record)['tooltip']);
    }

    /**
     * @return array{label: string, color: string, tooltip: string}
     */
    public static function forProduct(Product $product): array
    {
        $hasOffers = filled($product->google_merchant_offer_ids);

        if (filled($product->google_merchant_error)) {
            return ['label' => 'Ditolak', 'color' => 'danger', 'tooltip' => (string) $product->google_merchant_error];
        }

        if (! $product->google_merchant_enabled) {
            return $hasOffers
                ? ['label' => 'Akan ditarik', 'color' => 'warning', 'tooltip' => 'Tanda "Kirim ke Google" dimatikan. Produk ditarik dari Google pada sinkron berikutnya.']
                : ['label' => 'Tidak dikirim', 'color' => 'gray', 'tooltip' => 'Belum ditandai "Kirim ke Google".'];
        }

        if (! self::syncEnabled()) {
            return ['label' => 'Sinkron mati', 'color' => 'gray', 'tooltip' => 'Saklar "Kirim produk ke Google" di Pengaturan › Integrasi & kunci API sedang mati.'];
        }

        if (! $hasOffers) {
            $reasons = app(ProductInputMapper::class)->ineligibilityReasons($product);

            return $reasons !== []
                ? ['label' => 'Belum layak', 'color' => 'warning', 'tooltip' => implode("\n", $reasons)]
                : ['label' => 'Menunggu', 'color' => 'info', 'tooltip' => 'Dikirim saat produk disimpan atau pada sinkron harian 02.30 WIB.'];
        }

        $checkedAt = $product->google_merchant_checked_at ?? $product->google_merchant_synced_at;
        $sentAt = $product->google_merchant_synced_at?->diffForHumans() ?? '-';

        if ($checkedAt && $product->updated_at?->gt($checkedAt->copy()->addMinute())) {
            return ['label' => 'Perlu update', 'color' => 'warning',
                'tooltip' => 'Produk diubah setelah dicek terakhir ('.$checkedAt->diffForHumans().'). Simpan ulang produk atau tunggu sinkron harian 02.30 WIB.'];
        }

        return ['label' => 'Terkirim', 'color' => 'success',
            'tooltip' => 'Data di Google sudah sesuai. Terakhir dikirim '.$sentAt.($checkedAt ? ', dicek '.$checkedAt->diffForHumans() : '').'.'];
    }

    /**
     * Kirim antrean sinkron sekarang (bukan setelah respons) lalu beri tahu admin hasilnya.
     */
    public static function syncNowAndNotify(): void
    {
        if (! self::syncEnabled()) {
            return;
        }

        self::notify(app(ProductSync::class)->flush());
    }

    /**
     * Beri tahu admin bila produk yang ditandai "Kirim ke Google" disimpan saat sinkron dimatikan.
     */
    public static function warnIfSyncOff(Product $product): void
    {
        if ($product->google_merchant_enabled && ! self::syncEnabled()) {
            Notification::make()->title('Belum dikirim ke Google')
                ->body('Saklar "Kirim produk ke Google" di Pengaturan › Integrasi & kunci API sedang mati.')
                ->warning()->send();
        }
    }

    /**
     * @param  array<int, array{name: string, status: string, message: ?string}>  $results
     */
    public static function notify(array $results): void
    {
        // Produk yang memang tidak ditandai "Kirim ke Google" tidak perlu dikabarkan
        $results = array_filter($results, fn (array $r) => $r['status'] !== 'skipped' || filled($r['message']));
        if ($results === []) {
            return;
        }

        if (count($results) === 1) {
            $result = reset($results);
            [$title, $type, $body] = match ($result['status']) {
                'sent' => ['Terkirim ke Google Merchant', 'success', 'Data terbaru sudah diterima Google. Peninjauan Google bisa memakan beberapa menit sampai beberapa jam.'],
                'unchanged' => ['Sudah sesuai di Google Merchant', 'success', 'Data di Google sama dengan produk ini, jadi tidak perlu dikirim ulang.'],
                'removed' => ['Ditarik dari Google Merchant', 'info', 'Produk ini tidak lagi tampil di Google.'],
                'skipped' => ['Belum dikirim ke Google', 'warning', 'Yang perlu dilengkapi: '.$result['message']],
                default => ['Gagal dikirim ke Google Merchant', 'danger', (string) $result['message']],
            };

            self::send($title, $result['name'].': '.$body, $type);

            return;
        }

        $counts = collect($results)->countBy('status');
        $labels = ['sent' => 'terkirim', 'unchanged' => 'sudah sesuai', 'removed' => 'ditarik', 'skipped' => 'belum layak', 'failed' => 'gagal'];
        $summary = collect($labels)->filter(fn ($label, $status) => $counts->has($status))
            ->map(fn ($label, $status) => $counts[$status].' '.$label)->implode(', ');
        $problems = collect($results)->filter(fn (array $r) => in_array($r['status'], ['failed', 'skipped'], true))
            ->take(5)->map(fn (array $r) => $r['name'].': '.$r['message'])->implode("\n");

        self::send('Google Merchant: '.$summary, $problems, match (true) {
            $counts->has('failed') => 'danger',
            $counts->has('skipped') => 'warning',
            default => 'success',
        });
    }

    private static function send(string $title, string $body, string $type): void
    {
        $notification = Notification::make()->title($title)->body($body)->status($type);

        // Kegagalan tetap tampil sampai ditutup supaya alasannya sempat dibaca
        if ($type === 'danger') {
            $notification->persistent();
        }

        $notification->send();
    }

    private static function syncEnabled(): bool
    {
        // Dibaca sekali per request: tabel memanggil status untuk setiap baris
        return once(fn () => MerchantApiClient::isEnabled());
    }
}
