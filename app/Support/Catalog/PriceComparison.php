<?php

namespace App\Support\Catalog;

use App\Models\Product;
use App\Models\SalesChannel;
use Illuminate\Support\Collection;

/**
 * Perbandingan harga antar-platform. Harga toko (isian "Harga jual") dibandingkan dengan harga yang diisi admin
 * untuk tiap marketplace yang tautannya aktif; yang termurah menjadi harga utama di situs dan di Google Merchant,
 * supaya pembeli tahu platform mana yang paling hemat.
 */
class PriceComparison
{
    /**
     * Bersihkan isian admin menjadi {sales_channel_id: rupiah}; harga kosong atau di bawah batas minimum dibuang.
     *
     * @return array<int, int>|null
     */
    public static function clean(mixed $prices): ?array
    {
        if (is_string($prices)) {
            $prices = json_decode($prices, true);
        }

        $clean = collect(is_array($prices) ? $prices : [])
            ->mapWithKeys(fn (mixed $price, mixed $channelId) => [(int) $channelId => (int) preg_replace('/\D/', '', (string) $price)])
            ->filter(fn (int $price, int $channelId) => $channelId > 0 && $price >= ProductRules::MIN_PRICE)
            ->sortKeys()
            ->all();

        return $clean === [] ? null : $clean;
    }

    /**
     * Harga marketplace yang sedang berlaku (tautan aktif + harga diisi), urut dari termurah.
     *
     * @param  array<int, int>|null  $prices
     * @return Collection<int, array{channel: SalesChannel, price: int}>
     */
    public static function channelOffers(Product $product, ?array $prices): Collection
    {
        $channels = $product->activeMarketplaceChannels();

        return collect($prices ?? [])
            ->filter(fn (int $price, int $channelId) => $channels->has($channelId))
            ->map(fn (int $price, int $channelId) => ['channel' => $channels[$channelId], 'price' => $price])
            ->sortBy('price')
            ->values();
    }

    /**
     * Harga termurah dan sumbernya (channel null = harga toko). Bila sama, harga toko yang dipakai.
     *
     * @param  array<int, int>|null  $prices
     * @return array{price: int, channel: ?SalesChannel}|null
     */
    public static function lowest(?int $storePrice, ?Product $product, ?array $prices): ?array
    {
        // Varian sementara tanpa produk induk (mis. pratinjau form admin): hanya harga toko yang diketahui
        $cheapestChannel = $product ? self::channelOffers($product, $prices)->first() : null;

        if ($cheapestChannel && (! $storePrice || $cheapestChannel['price'] < $storePrice)) {
            return $cheapestChannel;
        }

        return $storePrice ? ['price' => $storePrice, 'channel' => null] : null;
    }

    /**
     * Baris tabel perbandingan untuk halaman produk, urut termurah. Kosong bila tidak ada harga marketplace
     * (tanpa pembanding, tabel tidak perlu tampil).
     *
     * @param  array<int, int>|null  $prices
     * @return array<int, array{slug: string, name: string, price: int, cheapest: bool, saving: int, url: ?string}>
     */
    public static function rows(Product $product, ?int $storePrice, ?array $prices, ?SalesChannel $whatsapp): array
    {
        $offers = self::channelOffers($product, $prices);
        if ($offers->isEmpty()) {
            return [];
        }

        $rows = $offers->map(fn (array $offer) => [
            'slug' => $offer['channel']->slug,
            'name' => $offer['channel']->name,
            'price' => $offer['price'],
            'url' => route('go', ['product' => $product->slug, 'channel' => $offer['channel']->slug]),
        ]);

        // Harga toko dibeli lewat WhatsApp; tanpa WhatsApp tidak ada cara membeli di harga itu
        if ($storePrice && $whatsapp) {
            $rows->push(['slug' => $whatsapp->slug, 'name' => 'WhatsApp', 'price' => $storePrice, 'url' => null]);
        }

        $rows = $rows->sortBy('price')->values();
        $min = $rows->min('price');
        $max = $rows->max('price');

        return $rows->map(fn (array $row) => $row + [
            'cheapest' => $row['price'] === $min && $min < $max,
            'saving' => $max - $row['price'],
        ])->all();
    }
}
