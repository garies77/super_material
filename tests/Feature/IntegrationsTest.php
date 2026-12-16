<?php

use App\Filament\Pages\Integrations;
use App\Filament\Pages\SiteSettings;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\GoogleMerchant\MerchantApiClient;
use App\Support\GoogleMerchant\MerchantConfig;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    config()->set('services.google_merchant', [
        'enabled' => false, 'account_id' => null, 'data_source_id' => null,
        'credentials' => storage_path('app/private/tidak-ada.json'), 'content_language' => 'id', 'feed_label' => 'ID',
    ]);
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());
});

/**
 * Kunci service account sementara yang dibuat saat tes, tidak pernah disimpan di repo.
 */
function serviceAccountKey(): UploadedFile
{
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $windowsConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (is_file($windowsConfig)) {
        $options['config'] = $windowsConfig;
    }
    openssl_pkey_export(openssl_pkey_new($options), $privateKey, null, $options);

    return UploadedFile::fake()->createWithContent('kunci.json', json_encode([
        'type' => 'service_account',
        'project_id' => 'contoh',
        'private_key' => $privateKey,
        'client_email' => 'sync@contoh.iam.gserviceaccount.com',
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));
}

function fillMerchant(): Testable
{
    return Livewire::test(Integrations::class)
        ->set('data.google_merchant_enabled', true)
        ->set('data.google_merchant_account_id', '5902937861')
        ->set('data.google_merchant_data_source_id', '10793704472')
        ->set('data.credentials_file', serviceAccountKey());
}

it('stores the uploaded service account key encrypted and uses it for Google calls', function () {
    fillMerchant()->call('save')->assertHasNoErrors();

    $stored = (string) Setting::get(MerchantConfig::CREDENTIALS_KEY);
    expect($stored)->not->toContain('PRIVATE KEY')->not->toContain('sync@contoh')
        ->and(MerchantConfig::credentials()['client_email'])->toBe('sync@contoh.iam.gserviceaccount.com')
        ->and(MerchantApiClient::isEnabled())->toBeTrue();

    $audit = AuditLog::where('action', 'integrations.update')->sole();
    expect(json_encode($audit->changes))->not->toContain('PRIVATE KEY')
        ->and($audit->changes['credentials']['to'])->toBe('sync@contoh.iam.gserviceaccount.com');

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tes', 'expires_in' => 3600]),
        'merchantapi.googleapis.com/*' => Http::response(['displayName' => 'Supermaterial API']),
    ]);
    expect(app(MerchantApiClient::class)->testConnection())->toBe('Supermaterial API');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/accounts/5902937861/dataSources/10793704472'));
});

it('does not let an old open tab overwrite newer Merchant IDs with stale values', function () {
    $staleTab = Livewire::test(Integrations::class);

    Livewire::test(Integrations::class)
        ->set('data.google_merchant_account_id', '5932582816')
        ->set('data.google_merchant_data_source_id', '10804774649')
        ->call('save')->assertHasNoErrors();

    // Tab lama hanya mengunggah kunci; ID yang tidak disentuh di tab itu tidak boleh kembali ke angka lama
    $staleTab->set('data.credentials_file', serviceAccountKey())->call('save')->assertHasNoErrors();

    expect(MerchantConfig::accountId())->toBe('5932582816')
        ->and(MerchantConfig::dataSourceId())->toBe('10804774649')
        ->and(MerchantConfig::credentialsSource())->toBe('admin');
});

it('saves only the fields that were changed on the page', function () {
    Setting::put(MerchantConfig::ACCOUNT_ID_KEY, '5932582816');

    Livewire::test(Integrations::class)->set('data.ga4_id', 'G-AB12CD34EF')->call('save')->assertHasNoErrors();

    expect(Setting::get(MerchantConfig::DATA_SOURCE_ID_KEY))->toBeNull()
        ->and(Setting::get(MerchantConfig::ENABLED_KEY))->toBeNull()
        ->and(AuditLog::where('action', 'integrations.update')->exists())->toBeFalse();
});

it('rejects a file that is not a Google service account key', function () {
    Livewire::test(Integrations::class)
        ->set('data.credentials_file', UploadedFile::fake()->createWithContent('kunci.json', '{"type":"authorized_user"}'))
        ->call('save')
        ->assertHasErrors(['data.credentials_file']);

    expect(Setting::get(MerchantConfig::CREDENTIALS_KEY))->toBeNull();
});

it('never sends the stored key back to the browser', function () {
    fillMerchant()->call('save');
    $ciphertext = (string) Setting::get(MerchantConfig::CREDENTIALS_KEY);

    foreach ([Integrations::class, SiteSettings::class] as $page) {
        $html = Livewire::test($page)->html();
        expect($html)->not->toContain('PRIVATE KEY')->not->toContain(substr($ciphertext, 0, 40));
    }

    $this->get(Integrations::getUrl())->assertOk()->assertSee('Kunci aktif: sync@contoh.iam.gserviceaccount.com')->assertDontSee('Pilih dari Media');
});

it('removes the stored key after confirmation and logs it', function () {
    fillMerchant()->call('save');

    Livewire::test(Integrations::class)->callAction(TestAction::make('removeMerchantKey')->schemaComponent('merchant.merchantActions'))
        ->assertHasNoActionErrors();

    expect(MerchantConfig::credentialsSource())->toBeNull()
        ->and(MerchantApiClient::isConfigured())->toBeFalse()
        ->and(AuditLog::where('action', 'integrations.credentials_removed')->sole()->changes['credentials']['from'])
        ->toBe('sync@contoh.iam.gserviceaccount.com');
});

it('saves GA4 and Meta Pixel without a password and validates their format', function () {
    Livewire::test(Integrations::class)->set('data.ga4_id', '<script>')->call('save')->assertHasErrors(['data.ga4_id']);

    Livewire::test(Integrations::class)->set('data.ga4_id', 'G-AB12CD34EF')->set('data.meta_pixel_id', '123456789012345')
        ->call('save')->assertHasNoErrors();

    $this->get('/')->assertOk()->assertSee('gtag/js?id=G-AB12CD34EF', false)->assertSee("fbq('init','123456789012345')", false);

    // Menyimpan Pengaturan situs tidak lagi menghapus ID pelacakan yang dipindah ke menu ini
    Livewire::test(SiteSettings::class)->set('data.site_tagline', 'Tagline baru')->set('data.confirm_password', 'password')->call('save')->assertHasNoErrors();
    expect(Setting::get('ga4_id'))->toBe('G-AB12CD34EF');
});

it('is only open to admins', function () {
    $this->actingAs(User::factory()->create(['role' => 'editor']));

    $this->get(Integrations::getUrl())->assertForbidden();
});
