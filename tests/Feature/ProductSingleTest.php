<?php

use App\Models\ClickEvent;
use App\Models\Product;
use App\Models\Setting;
use App\Support\Reports\ReportMetrics;
use App\Support\Reports\ReportPeriod;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

it('renders single product page with Shopee-style layout and components', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();

    $response = $this->get('/produk/'.$product->slug);

    $response->assertOk()
        ->assertSee($product->name)
        ->assertSee('Resmi') // Badge
        ->assertSee('4.9') // Rating value
        ->assertSee('Penilaian') // Rating count text
        ->assertSee('Pengiriman:')
        ->assertSee('Jaminan:')
        ->assertSee('Spesifikasi Produk')
        ->assertSee('Deskripsi Produk')
        ->assertSee('Pertanyaan Umum (FAQ)')
        ->assertSee('Produk Terkait')
        ->assertSee('Chat WhatsApp')
        ->assertSee('Beli Sekarang')
        ->assertSee('Sak 40 kg') // Variant 1
        ->assertSee('Sak 50 kg') // Variant 2
        ->assertSee('application/ld+json', false)
        ->assertSee('"@type":"Product"', false)
        ->assertSee('"@type":"AggregateRating"', false)
        ->assertSee('"@type":"VideoObject"', false);
});

it('shows a single WhatsApp button when the product has no marketplace channel', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $product->links()->update(['is_active' => false]);

    $html = $this->get('/produk/'.$product->slug)->assertOk()
        ->assertSee('id="btn-action-buy-consult"', false)
        ->assertDontSee('id="btn-action-whatsapp"', false)
        ->assertDontSee('id="mobile-sticky-wa"', false)
        ->assertDontSee('Beli Sekarang')
        ->getContent();

    // Satu tombol di area beli desktop + satu di bar beli HP, keduanya "Pesan via WhatsApp"
    expect(substr_count($html, 'Pesan via WhatsApp'))->toBe(2);
});

it('supports variant query parameter in single product URL', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $variant = $product->variants->firstWhere('slug', 'sak-40-kg');

    $response = $this->get('/produk/'.$product->slug.'?varian='.$variant->slug);

    $response->assertOk()
        ->assertSee('Sak 40 kg')
        ->assertSee('initialVariantId: '.$variant->id, false);
});

it('records variant and redirects with quantity via /go route', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $variant = $product->variants->first();

    $response = $this->get("/go/{$product->slug}/shopee?variant={$variant->id}&qty=5");

    $response->assertRedirect()->assertStatus(302);

    expect(ClickEvent::count())->toBe(1);
    $event = ClickEvent::first();
    expect($event->product_id)->toBe($product->id)
        ->and($event->product_variant_id)->toBe($variant->id);
});

it('sends product page WhatsApp buttons through the tracked /go/ route so clicks reach the statistics', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();

    $this->get($product->url())->assertOk()
        ->assertSee('waGoUrl: '.json_encode(route('go', ['product' => $product->slug, 'channel' => 'whatsapp'])), false);

    $this->get("/go/{$product->slug}/whatsapp?qty=2", ['referer' => $product->url()])->assertRedirectContains('https://wa.me/');

    $click = ClickEvent::sole();
    expect($click->channel->slug)->toBe('whatsapp')
        ->and($click->page_url)->toBe($product->url())
        ->and(ReportMetrics::channelShares(ReportPeriod::fromFilters(['period' => '7d']))->pluck('clicks', 'name')->all())
        ->toMatchArray(['WhatsApp' => 1]);
});

it('includes variant and quantity in WhatsApp redirection message', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $variant = $product->variants->first();

    $response = $this->get("/go/{$product->slug}/whatsapp?variant={$variant->id}&qty=10");

    $response->assertStatus(302);
    $location = urldecode($response->headers->get('Location'));
    expect($location)->toContain('Varian: '.$variant->name)
        ->and($location)->toContain('Jumlah: 10 sak');
});

it('renders the selected variant price in the server HTML so it does not depend on JavaScript', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $variant = $product->variants->firstWhere('slug', 'sak-40-kg');
    $price = 'Rp'.number_format($variant->effectivePrice(), 0, ',', '.');

    $this->get('/produk/'.$product->slug.'?varian='.$variant->slug)->assertOk()
        ->assertSeeInOrder(['id="price-main"', $price, 'id="mobile-sticky-price"', $price], false);
});

it('does not send variant prices to the browser when the product price is hidden', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    $product->update(['price_display' => 'hidden']);
    $variant = $product->variants->first();

    $this->get('/produk/'.$product->slug)->assertOk()
        ->assertSee('Hubungi kami untuk harga')
        ->assertDontSee('"formattedPrice":"Rp', false)
        ->assertDontSee('"price":'.$variant->effectivePrice(), false);
});

it('tells buyers that WhatsApp prices exclude shipping, with a default the admin can override', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();

    $this->get('/produk/'.$product->slug)->assertOk()
        ->assertSee('data-whatsapp-shipping-note', false)
        ->assertSeeText(Setting::WHATSAPP_SHIPPING_NOTE_DEFAULT);

    Setting::put('whatsapp_shipping_note', 'Gratis ongkir untuk Medan Johor dan sekitarnya.');

    $this->get('/produk/'.$product->slug)->assertOk()
        ->assertSeeText('Gratis ongkir untuk Medan Johor dan sekitarnya.')
        ->assertDontSeeText(Setting::WHATSAPP_SHIPPING_NOTE_DEFAULT);
});
