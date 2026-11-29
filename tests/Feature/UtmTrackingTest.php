<?php

use App\Filament\Reports\Widgets\UtmCampaignsTable;
use App\Models\ClickEvent;
use App\Models\Product;
use App\Models\User;
use App\Models\UtmVisit;
use App\Support\Reports\ReportMetrics;
use App\Support\Reports\ReportPeriod;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

const EMAIL_UTM = ['utm_source' => 'nopa', 'utm_medium' => 'email', 'utm_campaign' => 'tender-2026-11-29', 'utm_content' => 'atas-nopa'];

/** URL /go/ seperti ditulis Blade @json di skrip halaman produk. */
function jsonGoUrl(Product $product, string $channel, array $utm = []): string
{
    return json_encode(route('go', ['product' => $product->slug, 'channel' => $channel] + $utm));
}

it('passes the landing UTM to the WhatsApp and marketplace buy links on the product page', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();

    $response = $this->get($product->url().'?'.http_build_query(EMAIL_UTM));

    $response->assertOk()
        ->assertSee('waGoUrl: '.jsonGoUrl($product, 'whatsapp', EMAIL_UTM), false)
        ->assertSee('href="'.e(route('go', ['product' => $product->slug, 'channel' => 'shopee'] + EMAIL_UTM)).'"', false)
        ->assertSee('data-base-href="'.e(route('go', ['product' => $product->slug, 'channel' => 'shopee'] + EMAIL_UTM)).'"', false);
});

it('keeps buy links free of UTM for visitors who did not arrive with one', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();

    $response = $this->get($product->url());

    $response->assertOk()
        ->assertSee('waGoUrl: '.jsonGoUrl($product, 'whatsapp'), false)
        ->assertDontSee('utm_source', false);
    expect(UtmVisit::count())->toBe(0);
});

it('remembers the UTM for the session so a click on another product still carries the campaign', function () {
    $landing = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();
    $other = Product::published()->where('id', '!=', $landing->id)->firstOrFail();
    $this->get($landing->url().'?'.http_build_query(EMAIL_UTM))->assertOk();

    $response = $this->get($other->url());
    $this->get("/go/{$other->slug}/shopee")->assertRedirect();

    $response->assertOk()->assertSee('waGoUrl: '.jsonGoUrl($other, 'whatsapp', EMAIL_UTM), false);
    expect(ClickEvent::sole())
        ->product_id->toBe($other->id)
        ->utm_source->toBe('nopa')
        ->utm_medium->toBe('email')
        ->utm_campaign->toBe('tender-2026-11-29')
        ->utm_content->toBe('atas-nopa');
});

it('replaces the remembered UTM as a whole when the visitor arrives from a newer campaign', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();
    $this->get($product->url().'?'.http_build_query(EMAIL_UTM));
    $this->get('/?utm_source=instagram&utm_campaign=promo-desember');

    $this->get("/go/{$product->slug}/shopee")->assertRedirect();

    expect(ClickEvent::sole())
        ->utm_source->toBe('instagram')
        ->utm_medium->toBeNull()
        ->utm_campaign->toBe('promo-desember')
        ->utm_content->toBeNull();
});

it('stores utm_content from the /go/ link on the click', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();

    $this->get("/go/{$product->slug}/whatsapp?".http_build_query(EMAIL_UTM))->assertRedirectContains('https://wa.me/');

    expect(ClickEvent::sole())->utm_campaign->toBe('tender-2026-11-29')->utm_content->toBe('atas-nopa');
});

it('records a UTM visit once per session, including reloads, with the page and product', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();
    $url = $product->url().'?'.http_build_query(EMAIL_UTM);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();

    expect(UtmVisit::sole())
        ->utm_source->toBe('nopa')
        ->utm_medium->toBe('email')
        ->utm_campaign->toBe('tender-2026-11-29')
        ->utm_content->toBe('atas-nopa')
        ->page_path->toBe('/produk/'.$product->slug)
        ->product_id->toBe($product->id);
});

it('does not record visits from bots', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();

    $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
        ->get($product->url().'?'.http_build_query(EMAIL_UTM))->assertOk();

    expect(UtmVisit::count())->toBe(0);
});

it('drops UTM values that look like an email address or phone number', function (string $value) {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();

    $this->get($product->url().'?'.http_build_query(['utm_source' => 'nopa', 'utm_content' => $value]))->assertOk();

    expect(UtmVisit::sole()->utm_content)->toBeNull();
})->with([
    'email' => 'budi.santoso@example.com',
    'nomor HP' => '0812 3456 7890',
    'nomor HP +62' => '+6281234567890',
]);

it('reports visits, clicks and CTR per campaign with a utm_content breakdown', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();
    UtmVisit::factory()->count(3)->campaign('nopa', 'email', 'tender-2026-11-29', 'atas-nopa')->create();
    UtmVisit::factory()->campaign('nopa', 'email', 'tender-2026-11-29', 'bawah-nopa')->create();
    UtmVisit::factory()->count(2)->campaign('instagram', 'social', 'promo-desember')->create();
    ClickEvent::create(['product_id' => $product->id, 'utm_source' => 'nopa', 'utm_medium' => 'email', 'utm_campaign' => 'tender-2026-11-29', 'utm_content' => 'atas-nopa', 'is_bot' => false, 'created_at' => now()]);
    ClickEvent::create(['product_id' => $product->id, 'utm_source' => 'nopa', 'utm_medium' => 'email', 'utm_campaign' => 'tender-2026-11-29', 'utm_content' => 'atas-nopa', 'is_bot' => true, 'created_at' => now()]);

    $rows = ReportMetrics::utmCampaigns(ReportPeriod::fromFilters(['period' => '7d']))->values()->all();

    expect($rows)->toBe([
        [
            'source' => 'nopa', 'medium' => 'email', 'campaign' => 'tender-2026-11-29', 'visits' => 4, 'clicks' => 1, 'ctr' => 25.0,
            'contents' => [
                ['content' => 'atas-nopa', 'visits' => 3, 'clicks' => 1, 'ctr' => 33.3],
                ['content' => 'bawah-nopa', 'visits' => 1, 'clicks' => 0, 'ctr' => 0.0],
            ],
        ],
        [
            'source' => 'instagram', 'medium' => 'social', 'campaign' => 'promo-desember', 'visits' => 2, 'clicks' => 0, 'ctr' => 0.0,
            'contents' => [['content' => '—', 'visits' => 2, 'clicks' => 0, 'ctr' => 0.0]],
        ],
    ]);
});

it('shows visits, clicks and CTR in the UTM campaigns report widget', function () {
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->firstOrFail();
    UtmVisit::factory()->campaign('nopa', 'email', 'tender-2026-11-29', 'atas-nopa')->create();
    ClickEvent::create(['product_id' => $product->id, 'utm_source' => 'nopa', 'utm_medium' => 'email', 'utm_campaign' => 'tender-2026-11-29', 'utm_content' => 'atas-nopa', 'is_bot' => false, 'created_at' => now()]);
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));

    $component = Livewire::test(UtmCampaignsTable::class, ['pageFilters' => ['period' => '7d']]);

    $component->assertSee('Kunjungan')->assertSee('tender-2026-11-29')->assertSee('100,0%')->assertSee('atas-nopa: 1 kunjungan · 1 klik · 100,0%');
});

it('returns the same UTM campaign numbers from the admin traffic API', function () {
    UtmVisit::factory()->count(2)->campaign('nopa', 'email', 'tender-2026-11-29')->create();
    $token = User::factory()->create(['role' => 'admin'])->createToken('test', ['reports:read'], now()->addDay())->plainTextToken;

    $response = $this->withToken($token)->getJson('/api/v1/admin/reports/traffic');

    $response->assertOk()->assertJsonPath('data.utm_campaigns.0', [
        'source' => 'nopa', 'medium' => 'email', 'campaign' => 'tender-2026-11-29', 'visits' => 2, 'clicks' => 0, 'ctr' => 0,
        'contents' => [['content' => '—', 'visits' => 2, 'clicks' => 0, 'ctr' => 0]],
    ]);
});
