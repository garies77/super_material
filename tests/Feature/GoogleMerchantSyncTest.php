<?php

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Support\GoogleMerchantStatus;
use App\Models\Product;
use App\Models\User;
use App\Support\GoogleMerchant\ProductSync;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/**
 * @param  array<string, mixed>  $merchantBody
 */
function fakeGoogle(int $merchantStatus = 200, array $merchantBody = []): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
        'merchantapi.googleapis.com/*' => Http::response($merchantBody, $merchantStatus),
    ]);
}

/**
 * Aktifkan sinkron dengan kunci service account sementara (dibuat saat tes, tidak pernah disimpan di repo).
 */
function configureGoogleMerchant(): void
{
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $windowsConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (is_file($windowsConfig)) {
        $options['config'] = $windowsConfig;
    }

    openssl_pkey_export(openssl_pkey_new($options), $privateKey, null, $options);

    $path = tempnam(sys_get_temp_dir(), 'gmc');
    file_put_contents($path, json_encode([
        'type' => 'service_account',
        'client_email' => 'sync@supermaterial.iam.gserviceaccount.com',
        'private_key' => $privateKey,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));

    config()->set('services.google_merchant', [
        'enabled' => true,
        'account_id' => '5902937861',
        'data_source_id' => '10793704472',
        'credentials' => $path,
        'content_language' => 'id',
        'feed_label' => 'ID',
    ]);
}

/**
 * Tandai produk seeder siap dikirim ke Google tanpa memicu sinkron.
 */
function markReadyForGoogle(string $slug): Product
{
    $product = Product::where('slug', $slug)->first();
    $product->updateQuietly(['google_merchant_enabled' => true, 'availability' => 'InStock']);

    return $product->fresh();
}

/**
 * @return array<int, Request>
 */
function merchantRequests(string $method): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'merchantapi.googleapis.com')
        && $request->method() === $method)->map(fn ($pair) => $pair[0])->all();
}

it('sends every active variant of a published product as a grouped offer with its sale price', function () {
    configureGoogleMerchant();
    fakeGoogle();
    markReadyForGoogle('semen-tiga-roda-50-kg');

    $this->artisan('merchant:sync', ['--product' => 'semen-tiga-roda-50-kg'])->assertSuccessful();

    $inserts = collect(merchantRequests('POST'));
    expect($inserts)->toHaveCount(2)
        ->and($inserts->first()->url())->toContain('/accounts/5902937861/productInputs:insert')
        ->toContain('dataSource=accounts%2F5902937861%2FdataSources%2F10793704472')
        ->and($inserts->first()->header('Authorization')[0])->toBe('Bearer test-token');

    $offer = $inserts->firstWhere(fn (Request $request) => $request['offerId'] === 'STR-40');
    expect($offer['contentLanguage'])->toBe('id')
        ->and($offer['feedLabel'])->toBe('ID')
        ->and($offer['productAttributes'])->toMatchArray([
            'title' => 'Semen Tiga Roda 50 kg - Sak 40 kg',
            'itemGroupId' => Product::where('slug', 'semen-tiga-roda-50-kg')->value('sku') ?: 'semen-tiga-roda-50-kg',
            'price' => ['amountMicros' => '58000000000', 'currencyCode' => 'IDR'],
            'salePrice' => ['amountMicros' => '52000000000', 'currencyCode' => 'IDR'],
            'condition' => 'NEW',
            'brand' => 'Tiga Roda',
        ])
        ->and($offer['productAttributes']['link'])->toEndWith('/produk/semen-tiga-roda-50-kg?varian=sak-40-kg');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com')
        && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
        && substr_count($request['assertion'], '.') === 2);

    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();
    expect($product->google_merchant_offer_ids)->toEqualCanonicalizing(['STR-40', 'STR-50'])
        ->and($product->google_merchant_synced_at)->not->toBeNull()
        ->and($product->google_merchant_error)->toBeNull();
});

it('removes offers from Google once the product price is hidden', function () {
    configureGoogleMerchant();
    fakeGoogle();
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    $product->updateQuietly(['google_merchant_offer_ids' => ['STR-40', 'STR-50']]);

    $product->update(['price_display' => 'hidden']);
    app(ProductSync::class)->flush();

    expect(merchantRequests('POST'))->toBeEmpty()
        ->and(collect(merchantRequests('DELETE'))->map->url()->implode(' '))
        ->toContain('/productInputs/'.rtrim(strtr(base64_encode('id~ID~STR-40'), '+/', '-_'), '='))
        ->toContain('/productInputs/'.rtrim(strtr(base64_encode('id~ID~STR-50'), '+/', '-_'), '='))
        ->and($product->fresh()->google_merchant_offer_ids)->toBeNull();
});

it('records the Merchant API error on the product when Google rejects it', function () {
    configureGoogleMerchant();
    fakeGoogle(400, ['error' => ['message' => 'Invalid data source']]);
    markReadyForGoogle('semen-tiga-roda-50-kg');

    $this->artisan('merchant:sync', ['--product' => 'semen-tiga-roda-50-kg'])->assertFailed();

    expect(Product::where('slug', 'semen-tiga-roda-50-kg')->value('google_merchant_error'))->toContain('Invalid data source');
});

it('registers the Google Cloud project with the Merchant Center account', function () {
    configureGoogleMerchant();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
        'merchantapi.googleapis.com/*' => Http::response(['gcpIds' => ['supermaterial-merchant']]),
    ]);

    $this->artisan('merchant:register', ['email' => 'dev@supermaterial.id'])
        ->expectsOutputToContain('supermaterial-merchant')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/accounts/v1/accounts/5902937861/developerRegistration:registerGcp')
        && $request['developerEmail'] === 'dev@supermaterial.id');
});

it('does not contact Google while the integration is not configured or switched off', function (string $key, mixed $value) {
    configureGoogleMerchant();
    fakeGoogle();
    markReadyForGoogle('semen-tiga-roda-50-kg');
    config()->set("services.google_merchant.{$key}", $value);

    Product::where('slug', 'semen-tiga-roda-50-kg')->first()->update(['name' => 'Semen Tiga Roda 50 kg Baru']);
    app(ProductSync::class)->flush();

    Http::assertNothingSent();
})->with([
    'not configured' => ['account_id', null],
    'switched off' => ['enabled', false],
]);

it('keeps products away from Google until they are marked ready and pass the trust checks', function (array $attributes) {
    configureGoogleMerchant();
    fakeGoogle();
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    $product->updateQuietly(['google_merchant_offer_ids' => ['STR-40', 'STR-50']]);

    $product->update($attributes);
    app(ProductSync::class)->flush();

    expect(merchantRequests('POST'))->toBeEmpty()
        ->and(merchantRequests('DELETE'))->toHaveCount(2)
        ->and($product->fresh()->google_merchant_offer_ids)->toBeNull();
})->with([
    'not marked for Google' => [['google_merchant_enabled' => false]],
    'stock status empty' => [['availability' => null]],
    'price needs review' => [['price_review_needed' => true]],
    'hidden from search' => [['noindex' => true]],
]);

it('does not send a product without variants whose page shows a price range', function () {
    configureGoogleMerchant();
    fakeGoogle();
    $product = Product::whereDoesntHave('variants')->where('price_display', 'show')->whereNotNull('price_min')->firstOrFail();
    $product->updateQuietly(['google_merchant_enabled' => true, 'availability' => 'InStock', 'price_max' => $product->price_min + 5000]);

    $this->artisan('merchant:sync', ['--product' => $product->slug])->assertSuccessful();

    expect(merchantRequests('POST'))->toBeEmpty();
});

it('skips resending a product whose data has not changed since the last sync', function () {
    configureGoogleMerchant();
    fakeGoogle();
    markReadyForGoogle('semen-tiga-roda-50-kg');

    $this->artisan('merchant:sync', ['--product' => 'semen-tiga-roda-50-kg'])->assertSuccessful();
    $this->artisan('merchant:sync', ['--product' => 'semen-tiga-roda-50-kg'])->assertSuccessful();

    expect(merchantRequests('POST'))->toHaveCount(2);

    $this->travel(8)->days();
    $this->artisan('merchant:sync', ['--product' => 'semen-tiga-roda-50-kg'])->assertSuccessful();

    expect(merchantRequests('POST'))->toHaveCount(4);
});

it('withdraws offers from Google when the daily job flags an expired price', function () {
    configureGoogleMerchant();
    fakeGoogle();
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    $product->updateQuietly(['google_merchant_offer_ids' => ['STR-40', 'STR-50'], 'price_valid_until' => now()->subDay(), 'price_review_needed' => false]);

    $this->artisan('seo:flag-expired-prices')->assertSuccessful();
    app(ProductSync::class)->flush();

    expect(merchantRequests('DELETE'))->toHaveCount(2)
        ->and($product->fresh()->google_merchant_offer_ids)->toBeNull();
});

it('tells the admin right after saving whether Google accepted the product', function () {
    configureGoogleMerchant();
    fakeGoogle();
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    $product->variants()->update(['compare_at_price' => null]); // form menolak harga coret tanpa tanggal diskon
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['name' => 'Semen Tiga Roda 50 kg Baru'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Terkirim ke Google Merchant');

    expect(merchantRequests('POST'))->not->toBeEmpty()
        ->and(GoogleMerchantStatus::forProduct($product->fresh())['label'])->toBe('Terkirim');
});

it('shows the Google reason when the product is rejected', function () {
    configureGoogleMerchant();
    fakeGoogle(400, ['error' => ['message' => 'Harga tidak valid']]);
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    $product->variants()->update(['compare_at_price' => null]); // form menolak harga coret tanpa tanggal diskon
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->call('save')
        ->assertNotified('Gagal dikirim ke Google Merchant');

    $product->refresh();
    expect($product->google_merchant_error)->toBe('Google: Harga tidak valid')
        ->and(GoogleMerchantStatus::forProduct($product))->toMatchArray(['label' => 'Ditolak', 'tooltip' => 'Google: Harga tidak valid']);
});

it('marks a sent product as needing an update after it changes, without touching updated_at on unchanged checks', function () {
    configureGoogleMerchant();
    fakeGoogle();
    $product = markReadyForGoogle('semen-tiga-roda-50-kg');
    app(ProductSync::class)->sync($product);
    $sentAt = $product->fresh()->updated_at;

    $this->travel(2)->hours();
    app(ProductSync::class)->sync($product->fresh());
    expect($product->fresh()->updated_at->equalTo($sentAt))->toBeTrue()
        ->and(GoogleMerchantStatus::forProduct($product->fresh())['label'])->toBe('Terkirim');

    $this->travel(1)->hours();
    config()->set('services.google_merchant.enabled', false);
    $product->fresh()->update(['name' => 'Semen Tiga Roda 50 kg Edisi Baru']);
    config()->set('services.google_merchant.enabled', true);

    expect(GoogleMerchantStatus::forProduct($product->fresh())['label'])->toBe('Perlu update');
});

it('labels products that are not sent or not yet eligible', function () {
    configureGoogleMerchant();
    $product = Product::where('slug', 'semen-tiga-roda-50-kg')->first();

    expect(GoogleMerchantStatus::forProduct($product)['label'])->toBe('Tidak dikirim');

    $product->updateQuietly(['google_merchant_enabled' => true, 'availability' => null]);
    expect(GoogleMerchantStatus::forProduct($product->fresh()))->toMatchArray(['label' => 'Belum layak'])
        ->and(GoogleMerchantStatus::forProduct($product->fresh())['tooltip'])->toContain('Status stok belum diisi');
});
