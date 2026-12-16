<?php

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\Setting;
use App\Models\User;
use App\Support\GoogleMerchant\ProductInputMapper;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

/**
 * Produk seeder dengan tautan Shopee, Tokopedia, Lazada, dan TikTok Shop; varian 40 kg harga toko Rp52.000.
 */
function cementWithChannelPrices(array $pricesBySlug): Product
{
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $ids = SalesChannel::pluck('id', 'slug');
    $variant = $product->variants()->where('slug', 'sak-40-kg')->first();
    $variant->update(['channel_prices' => collect($pricesBySlug)->mapWithKeys(fn ($price, $slug) => [$ids[$slug] => $price])->all()]);

    return $product->fresh();
}

it('uses the cheapest platform price as the main price and shows the comparison on the product page', function () {
    $product = cementWithChannelPrices(['shopee' => 58000, 'tokopedia' => 49500]);
    $variant = $product->variants->firstWhere('slug', 'sak-40-kg');

    expect($variant->storePrice())->toBe(52000)
        ->and($variant->effectivePrice())->toBe(49500)
        ->and($variant->lowestChannel()->slug)->toBe('tokopedia')
        // Diskon toko tidak dipakai saat harga termurah datang dari marketplace lain
        ->and($variant->effectiveCompareAtPrice())->toBeNull();

    $this->get($product->url().'?varian=sak-40-kg')->assertOk()
        ->assertSee('Rp49.500')
        ->assertSeeInOrder(['Bandingkan harga', Setting::WHATSAPP_SHIPPING_NOTE_DEFAULT, 'Tokopedia'])
        ->assertSeeText('Harga termurah di Tokopedia')
        ->assertSeeText('Bandingkan harga')
        ->assertSeeInOrder(['Tokopedia', 'Rp49.500', 'WhatsApp', 'Rp52.000', 'Shopee', 'Rp58.000'])
        ->assertSeeText('Hemat Rp8.500 dibanding Shopee');
});

it('ignores prices of marketplaces whose link is inactive', function () {
    $product = cementWithChannelPrices(['tokopedia' => 40000]);
    $product->links()->whereHas('channel', fn ($q) => $q->where('slug', 'tokopedia'))->update(['is_active' => false]);

    $variant = $product->fresh()->variants->firstWhere('slug', 'sak-40-kg');

    expect($variant->effectivePrice())->toBe(52000)
        ->and($variant->lowestChannel())->toBeNull();
});

it('keeps the store price and its discount when no platform is cheaper', function () {
    $product = cementWithChannelPrices(['shopee' => 60000]);
    $variant = $product->variants->firstWhere('slug', 'sak-40-kg');

    expect($variant->effectivePrice())->toBe(52000)
        ->and($variant->lowestChannel())->toBeNull();

    $this->get($product->url().'?varian=sak-40-kg')->assertOk()
        ->assertSee('id="price-lowest-source" class="hidden mt-1', false)
        ->assertSeeText('Bandingkan harga');
});

it('drops empty or invalid platform prices and records when prices were checked', function () {
    $product = cementWithChannelPrices(['shopee' => '', 'tokopedia' => 'abc', 'lazada' => '49.000']);

    expect($product->variants->firstWhere('slug', 'sak-40-kg')->channel_prices)
        ->toBe([SalesChannel::where('slug', 'lazada')->value('id') => 49000])
        ->and($product->channel_prices_checked_at?->isToday())->toBeTrue();
});

it('sends the cheapest price to Google Merchant without a sale price from the store discount', function () {
    $product = cementWithChannelPrices(['tokopedia' => 49500]);
    $product->updateQuietly(['google_merchant_enabled' => true, 'availability' => 'InStock']);

    $inputs = app(ProductInputMapper::class)->map($product->fresh(['variants', 'brand', 'category', 'media']));
    $offer = collect($inputs)->first(fn (array $input) => str_contains(json_encode($input), 'sak-40-kg'));

    expect($offer['productAttributes']['price']['amountMicros'])->toBe((string) (49500 * 1_000_000))
        ->and($offer['productAttributes'])->not->toHaveKey('salePrice');
});

it('saves platform prices typed in the variant form', function () {
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $product->variants()->update(['compare_at_price' => null]); // form menolak harga coret tanpa tanggal diskon
    $variant = $product->variants()->where('slug', 'sak-40-kg')->first();
    $tiktok = SalesChannel::where('slug', 'tiktok-shop')->value('id');

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->set("data.variants.record-{$variant->id}.channel_prices.{$tiktok}", '47000')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($variant->fresh()->channel_prices)->toBe([$tiktok => 47000])
        ->and($variant->fresh()->lowestChannel()->slug)->toBe('tiktok-shop');
});
