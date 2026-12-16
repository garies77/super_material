<?php

namespace App\Support\GoogleMerchant;

use App\Models\Product;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menyinkronkan produk ke Google Merchant Center.
 * Perubahan selama satu request dikumpulkan lalu dikirim sekali setelah respons terkirim,
 * sehingga admin tidak menunggu Google dan produk + varian yang disimpan bersamaan cukup dikirim sekali.
 */
class ProductSync
{
    /** Offer yang isinya tidak berubah tetap dikirim ulang setelah sekian hari supaya tidak kedaluwarsa di Google. */
    private const REFRESH_AFTER_DAYS = 7;

    /** @var array<int, true> */
    private array $pendingProductIds = [];

    /** @var array<string, true> */
    private array $pendingRemovals = [];

    /** @var array<int, array{name: string, status: string, message: ?string}> */
    private array $results = [];

    private bool $flushRegistered = false;

    public function __construct(
        private MerchantApiClient $client,
        private ProductInputMapper $mapper,
    ) {}

    public function queue(int $productId): void
    {
        if (! MerchantApiClient::isEnabled()) {
            return;
        }

        $this->pendingProductIds[$productId] = true;
        $this->registerFlush();
    }

    /**
     * @param  array<int, string>  $offerIds
     */
    public function queueRemoval(array $offerIds): void
    {
        if (! MerchantApiClient::isEnabled() || $offerIds === []) {
            return;
        }

        foreach ($offerIds as $offerId) {
            $this->pendingRemovals[$offerId] = true;
        }
        $this->registerFlush();
    }

    /**
     * Kirim semua yang mengantre sekarang. Hasil per produk dikembalikan supaya admin bisa diberi tahu.
     *
     * @return array<int, array{name: string, status: string, message: ?string}>
     */
    public function flush(): array
    {
        $productIds = array_keys($this->pendingProductIds);
        $removals = array_keys($this->pendingRemovals);
        $this->pendingProductIds = [];
        $this->pendingRemovals = [];
        $this->results = [];

        foreach ($removals as $offerId) {
            try {
                $this->client->delete($offerId);
            } catch (Throwable $e) {
                report($e);
            }
        }

        Product::with(['variants', 'brand', 'category', 'media'])
            ->whereKey($productIds)
            ->get()
            ->each(fn (Product $product) => $this->sync($product));

        return $this->results;
    }

    /**
     * Hasil sync terakhir per produk: sent (terkirim), unchanged (sudah sama di Google), removed (ditarik),
     * skipped (belum memenuhi syarat), failed (ditolak/gagal, message berisi alasan).
     *
     * @return array<int, array{name: string, status: string, message: ?string}>
     */
    public function results(): array
    {
        return $this->results;
    }

    /**
     * Kirim offer yang layak dan hapus offer lama yang sudah tidak ada (varian dihapus, produk disembunyikan).
     * Data yang sama persis dengan kiriman terakhir tidak dikirim ulang, kecuali sudah lewat masa segar
     * agar offer tidak kedaluwarsa di Google (30 hari).
     */
    public function sync(Product $product): bool
    {
        $inputs = $this->mapper->map($product);
        $previousOfferIds = (array) ($product->google_merchant_offer_ids ?? []);
        $payloadHash = $inputs === [] ? null : hash('sha256', json_encode($inputs));

        if ($this->isUnchanged($product, $payloadHash)) {
            if ($payloadHash === null) {
                $reasons = $product->google_merchant_enabled ? $this->mapper->ineligibilityReasons($product) : [];
                $this->record($product, 'skipped', $reasons === [] ? null : implode(' · ', $reasons));

                return true;
            }

            // Tanpa menyentuh updated_at: pengecekan rutin tidak boleh mengubah tanggal "Diperbarui" / lastmod sitemap
            $checkedAt = now();
            Product::whereKey($product->getKey())->toBase()->update(['google_merchant_checked_at' => $checkedAt]);
            $product->forceFill(['google_merchant_checked_at' => $checkedAt])->syncOriginalAttribute('google_merchant_checked_at');
            $this->record($product, 'unchanged');

            return true;
        }

        try {
            foreach ($inputs as $input) {
                $this->client->insert($input);
            }

            foreach (array_diff($previousOfferIds, array_keys($inputs)) as $staleOfferId) {
                $this->client->delete($staleOfferId);
            }
        } catch (Throwable $e) {
            report($e);
            $message = Str::limit($this->errorMessage($e), 1000);
            $product->updateQuietly(['google_merchant_error' => $message]);
            $this->record($product, 'failed', $message);

            return false;
        }

        $product->updateQuietly([
            'google_merchant_offer_ids' => array_keys($inputs) ?: null,
            'google_merchant_synced_at' => now(),
            'google_merchant_checked_at' => now(),
            'google_merchant_payload_hash' => $payloadHash,
            'google_merchant_error' => null,
        ]);
        $this->record($product, $inputs === [] ? 'removed' : 'sent');

        return true;
    }

    private function record(Product $product, string $status, ?string $message = null): void
    {
        $this->results[$product->getKey()] = ['name' => $product->name, 'status' => $status, 'message' => $message];
    }

    /**
     * Pesan dari Google (error.message) lebih mudah dibaca admin daripada seluruh isi respons HTTP.
     */
    private function errorMessage(Throwable $e): string
    {
        if ($e instanceof RequestException && filled($googleMessage = $e->response->json('error.message'))) {
            return 'Google: '.$googleMessage;
        }

        return $e->getMessage();
    }

    private function isUnchanged(Product $product, ?string $payloadHash): bool
    {
        if ($payloadHash === null) {
            return blank($product->google_merchant_offer_ids);
        }

        return $product->google_merchant_payload_hash === $payloadHash
            && blank($product->google_merchant_error)
            && $product->google_merchant_synced_at?->gt(now()->subDays(self::REFRESH_AFTER_DAYS));
    }

    private function registerFlush(): void
    {
        if ($this->flushRegistered) {
            return;
        }

        $this->flushRegistered = true;
        app()->terminating(function (): void {
            $this->flushRegistered = false;
            $this->flush();
        });
    }
}
