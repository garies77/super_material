<?php

namespace App\Support\GoogleMerchant;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * Konfigurasi Google Merchant untuk situs white label: isian di admin (menu Integrasi & kunci API)
 * diutamakan, nilai .env / file kredensial di server menjadi cadangan.
 *
 * Kunci service account disimpan terenkripsi dengan APP_KEY dan tidak pernah dikirim balik ke browser.
 */
class MerchantConfig
{
    public const ENABLED_KEY = 'google_merchant_enabled';

    public const ACCOUNT_ID_KEY = 'google_merchant_account_id';

    public const DATA_SOURCE_ID_KEY = 'google_merchant_data_source_id';

    public const CREDENTIALS_KEY = 'google_merchant_credentials';

    public static function enabled(): bool
    {
        return Setting::get(self::ENABLED_KEY) !== null
            ? Setting::getBool(self::ENABLED_KEY)
            : (bool) config('services.google_merchant.enabled');
    }

    public static function accountId(): ?string
    {
        return self::stringValue(Setting::get(self::ACCOUNT_ID_KEY) ?? config('services.google_merchant.account_id'));
    }

    public static function dataSourceId(): ?string
    {
        return self::stringValue(Setting::get(self::DATA_SOURCE_ID_KEY) ?? config('services.google_merchant.data_source_id'));
    }

    public static function contentLanguage(): string
    {
        return (string) config('services.google_merchant.content_language', 'id');
    }

    public static function feedLabel(): string
    {
        return (string) config('services.google_merchant.feed_label', 'ID');
    }

    /**
     * Dari mana kunci service account dibaca: 'admin' (diunggah di panel), 'server' (file .env), atau null.
     */
    public static function credentialsSource(): ?string
    {
        if (filled(Setting::get(self::CREDENTIALS_KEY))) {
            return 'admin';
        }

        return is_file((string) config('services.google_merchant.credentials')) ? 'server' : null;
    }

    /**
     * Kunci service account yang siap dipakai, atau null bila belum ada / tidak bisa dibuka.
     *
     * @return array{client_email: string, private_key: string, token_uri: string}|null
     */
    public static function credentials(): ?array
    {
        try {
            return match (self::credentialsSource()) {
                'admin' => self::parseCredentials(Crypt::decryptString((string) Setting::get(self::CREDENTIALS_KEY))),
                'server' => self::parseCredentials((string) file_get_contents((string) config('services.google_merchant.credentials'))),
                default => null,
            };
        } catch (DecryptException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Kunci tersimpan di admin tetapi tidak bisa dibuka, biasanya karena APP_KEY server berganti.
     */
    public static function storedCredentialsUnreadable(): bool
    {
        return self::credentialsSource() === 'admin' && self::credentials() === null;
    }

    /**
     * Validasi isi file JSON service account dan ambil bagian yang dibutuhkan saja.
     *
     * @return array{client_email: string, private_key: string, token_uri: string}
     *
     * @throws InvalidArgumentException
     */
    public static function parseCredentials(string $json): array
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ($data['type'] ?? null) !== 'service_account'
            || ! filter_var($data['client_email'] ?? null, FILTER_VALIDATE_EMAIL)
            || ! str_contains((string) ($data['private_key'] ?? ''), 'PRIVATE KEY')) {
            throw new InvalidArgumentException('Berkas ini bukan kunci service account Google. Unduh ulang dari Google Cloud › IAM › Service accounts › Keys › Add key › JSON.');
        }

        $tokenUri = (string) ($data['token_uri'] ?? 'https://oauth2.googleapis.com/token');
        if (! str_starts_with($tokenUri, 'https://oauth2.googleapis.com/')) {
            throw new InvalidArgumentException('Alamat token di kunci ini bukan milik Google.');
        }

        return [
            'client_email' => $data['client_email'],
            'private_key' => $data['private_key'],
            'token_uri' => $tokenUri,
        ];
    }

    /**
     * Simpan kunci baru (terenkripsi). Hanya field yang dibutuhkan yang disimpan, bukan seluruh file.
     *
     * @return string email service account, untuk ditampilkan dan dicatat di riwayat audit
     *
     * @throws InvalidArgumentException
     */
    public static function storeCredentials(string $json): string
    {
        $credentials = self::parseCredentials($json);
        Setting::put(self::CREDENTIALS_KEY, Crypt::encryptString(json_encode(['type' => 'service_account'] + $credentials)));
        MerchantApiClient::forgetAccessToken();

        return $credentials['client_email'];
    }

    public static function forgetCredentials(): void
    {
        Setting::put(self::CREDENTIALS_KEY, null);
        MerchantApiClient::forgetAccessToken();
    }

    private static function stringValue(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
