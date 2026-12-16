<?php

namespace App\Support\GoogleMerchant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Klien tipis Google Merchant API (products v1) dengan autentikasi service account.
 * Token akses dibuat dari JWT RS256 yang ditandatangani OpenSSL, tanpa library Google.
 */
class MerchantApiClient
{
    private const BASE_URL = 'https://merchantapi.googleapis.com/products/v1';

    private const SCOPE = 'https://www.googleapis.com/auth/content';

    private const TOKEN_CACHE_KEY = 'google-merchant:access-token';

    /**
     * Sinkron boleh berjalan: kredensial lengkap dan saklar utama dinyalakan.
     */
    public static function isEnabled(): bool
    {
        return MerchantConfig::enabled() && self::isConfigured();
    }

    /**
     * Merchant ID, Data source ID, dan kunci service account yang bisa dibuka sudah tersedia
     * (dari menu Integrasi & kunci API atau .env).
     */
    public static function isConfigured(): bool
    {
        return filled(MerchantConfig::accountId())
            && filled(MerchantConfig::dataSourceId())
            && MerchantConfig::credentials() !== null;
    }

    /**
     * Buang token akses tersimpan, misalnya setelah kunci service account diganti atau dihapus.
     */
    public static function forgetAccessToken(): void
    {
        Cache::forget(self::TOKEN_CACHE_KEY);
    }

    /**
     * Cek kunci dan izin tanpa mengubah apa pun di Google: baca sumber data yang dipakai sinkron.
     *
     * @return string nama sumber data di Merchant Center
     */
    public function testConnection(): string
    {
        return (string) Http::withToken($this->accessToken())
            ->acceptJson()
            ->get('https://merchantapi.googleapis.com/datasources/v1/accounts/'.MerchantConfig::accountId().'/dataSources/'.MerchantConfig::dataSourceId())
            ->throw()
            ->json('displayName', MerchantConfig::dataSourceId());
    }

    /**
     * Kirim (atau timpa) satu product input ke sumber data API.
     *
     * @param  array<string, mixed>  $productInput
     */
    public function insert(array $productInput): void
    {
        Http::withToken($this->accessToken())
            ->acceptJson()
            ->post($this->accountUrl('productInputs:insert').'?'.$this->dataSourceQuery(), $productInput)
            ->throw();
    }

    /**
     * Hapus product input berdasarkan offer ID; produk yang sudah tidak ada di Google dianggap berhasil.
     */
    public function delete(string $offerId): void
    {
        $name = $this->base64UrlEncode(MerchantConfig::contentLanguage().'~'.MerchantConfig::feedLabel().'~'.$offerId);

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->delete($this->accountUrl('productInputs/'.$name).'?'.$this->dataSourceQuery());

        if ($response->status() !== 404) {
            $response->throw();
        }
    }

    /**
     * Registrasi developer sekali jalan: menautkan project Google Cloud milik service account ke akun
     * Merchant Center. Tanpa ini Merchant API menolak semua panggilan dengan 401.
     *
     * @return array<int, string> ID project Google Cloud yang sudah tertaut
     */
    public function registerDeveloper(?string $developerEmail = null): array
    {
        // Email kontak opsional; Google tetap menautkan project tanpa email
        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->post(
                'https://merchantapi.googleapis.com/accounts/v1/accounts/'.MerchantConfig::accountId().'/developerRegistration:registerGcp',
                (object) array_filter(['developerEmail' => $developerEmail]),
            )
            ->throw()
            ->json('gcpIds', []);
    }

    private function accountUrl(string $path): string
    {
        return self::BASE_URL.'/accounts/'.MerchantConfig::accountId().'/'.$path;
    }

    private function dataSourceQuery(): string
    {
        return http_build_query(['dataSource' => 'accounts/'.MerchantConfig::accountId().'/dataSources/'.MerchantConfig::dataSourceId()]);
    }

    private function accessToken(): string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY, now()->addMinutes(50), function (): string {
            $credentials = $this->credentials();

            return Http::asForm()
                ->post($credentials['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $this->signedAssertion($credentials),
                ])
                ->throw()
                ->json('access_token');
        });
    }

    /**
     * @return array{client_email: string, private_key: string, token_uri: string}
     */
    private function credentials(): array
    {
        return MerchantConfig::credentials()
            ?? throw new RuntimeException('Kunci service account Google Merchant belum ada atau tidak bisa dibuka. Unggah ulang di menu Integrasi & kunci API.');
    }

    /**
     * @param  array{client_email: string, private_key: string, token_uri: string}  $credentials
     */
    private function signedAssertion(array $credentials): string
    {
        $now = time();
        $segments = [
            $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64UrlEncode(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $credentials['token_uri'],
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        if (! openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Gagal menandatangani token Google Merchant dengan kunci service account.');
        }

        $segments[] = $this->base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
