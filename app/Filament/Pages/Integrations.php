<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Support\GoogleMerchant\MerchantApiClient;
use App\Support\GoogleMerchant\MerchantConfig;
use App\Support\SudoMode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Client\RequestException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Kunci dan ID layanan luar yang dipakai situs (Google Merchant, GA4, Meta Pixel), diatur dari admin
 * supaya situs white label tidak perlu SSH. Kunci rahasia disimpan terenkripsi dan tidak pernah
 * ditampilkan lagi; perubahan Google Merchant wajib konfirmasi password dan tercatat di riwayat audit.
 */
class Integrations extends Page implements HasSchemas
{
    use InteractsWithSchemas;
    use RestrictsFileUploadsToSchemaComponents;

    protected string $view = 'filament.pages.integrations';

    protected static ?string $title = 'Integrasi & kunci API';

    protected static ?string $slug = 'integrasi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|\UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 3;

    /** Isian Google Merchant yang perubahannya memerlukan konfirmasi password. */
    private const MERCHANT_KEYS = [MerchantConfig::ENABLED_KEY, MerchantConfig::ACCOUNT_ID_KEY, MerchantConfig::DATA_SOURCE_ID_KEY];

    private const TRACKING_KEYS = ['ga4_id', 'meta_pixel_id'];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        // Nilai efektif (termasuk cadangan .env) supaya situs lama bisa pindah ke admin cukup dengan menekan Simpan
        $this->form->fill([
            MerchantConfig::ENABLED_KEY => MerchantConfig::enabled(),
            MerchantConfig::ACCOUNT_ID_KEY => MerchantConfig::accountId(),
            MerchantConfig::DATA_SOURCE_ID_KEY => MerchantConfig::dataSourceId(),
            'ga4_id' => Setting::get('ga4_id'),
            'meta_pixel_id' => Setting::get('meta_pixel_id'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Google Merchant Center')->key('merchant')
                ->description('Kirim produk otomatis ke Google Shopping lewat Merchant API.')
                ->icon(Heroicon::OutlinedShoppingBag)
                ->columns(2)
                ->schema([
                    Callout::make(fn () => $this->credentialsStatus()['heading'])
                        ->description(fn () => $this->credentialsStatus()['description'])
                        ->status(fn () => $this->credentialsStatus()['status'])
                        ->columnSpanFull(),
                    // Aksi di dalam section (bukan di header) supaya deskripsi tidak terjepit di layar HP
                    Actions::make([
                        Action::make('testMerchant')->label('Tes koneksi')->icon(Heroicon::OutlinedSignal)->color('gray')
                            ->disabled(fn () => ! MerchantApiClient::isConfigured())
                            ->tooltip(fn () => MerchantApiClient::isConfigured() ? 'Memakai data yang sudah disimpan' : 'Simpan ID dan kunci dulu')
                            ->action(fn () => $this->testMerchantConnection()),
                        Action::make('registerMerchant')->label('Daftarkan project')->icon(Heroicon::OutlinedLink)->color('gray')
                            ->disabled(fn () => ! MerchantApiClient::isConfigured())
                            ->modalHeading('Daftarkan project Google Cloud ke Merchant Center')
                            ->modalDescription('Langkah sekali jalan untuk kunci baru. Tanpa ini Google menolak semua panggilan dengan kode 401. Sekitar 5 menit setelah berhasil, sinkron bisa dipakai.')
                            ->schema([
                                TextInput::make('email')->label('Email kontak teknis')->email()->required()
                                    ->helperText('Email Google Anda (bukan email service account).'),
                            ])
                            ->modalSubmitActionLabel('Daftarkan')
                            ->action(fn (array $data) => $this->registerMerchantDeveloper($data['email'])),
                        Action::make('removeMerchantKey')->label('Hapus kunci')->icon(Heroicon::OutlinedTrash)->color('danger')
                            ->visible(fn () => MerchantConfig::credentialsSource() === 'admin')
                            ->requiresConfirmation()
                            ->modalHeading('Hapus kunci service account?')
                            ->modalDescription('Sinkron ke Google berhenti sampai kunci baru diunggah. Produk yang sudah ada di Google tidak dihapus.')
                            ->schema([
                                TextInput::make('password')->label('Password Anda')->password()->revealable()->required(),
                            ])
                            ->modalSubmitActionLabel('Hapus kunci')
                            ->action(fn (array $data) => $this->removeMerchantKey($data['password'] ?? null)),
                    ])->key('merchantActions')->columnSpanFull(),
                    Toggle::make(MerchantConfig::ENABLED_KEY)->label('Kirim produk ke Google')
                        ->helperText('Saklar utama. Selama mati, tidak ada produk yang dikirim atau dihapus di Google. Produk tetap harus ditandai "Kirim ke Google" satu per satu.')
                        ->columnSpanFull(),
                    TextInput::make(MerchantConfig::ACCOUNT_ID_KEY)->label('Merchant ID')
                        ->placeholder('Contoh: 5902937861')->regex('/^\d{5,20}$/')
                        ->validationMessages(['regex' => 'Merchant ID hanya angka, lihat di pojok kanan atas Merchant Center.'])
                        ->helperText('Angka di pojok kanan atas Merchant Center.'),
                    TextInput::make(MerchantConfig::DATA_SOURCE_ID_KEY)->label('Data source ID')
                        ->placeholder('Contoh: 10793704472')->regex('/^\d{1,20}$/')
                        ->validationMessages(['regex' => 'Data source ID hanya angka.'])
                        ->helperText('Merchant Center › Pengaturan › Sumber data › sumber jenis "Merchant API" › angka di URL.'),
                    FileUpload::make('credentials_file')
                        ->label(fn () => MerchantConfig::credentialsSource() === 'admin' ? 'Ganti kunci service account (JSON)' : 'Kunci service account (JSON)')
                        // Disk privat: tidak ada tombol "Pilih dari Media" dan berkas tidak pernah bisa jatuh ke disk publik
                        ->disk('local')
                        ->storeFiles(false)
                        ->acceptedFileTypes(['application/json', 'text/plain'])
                        ->maxSize(16)
                        ->helperText('Google Cloud › IAM › Service accounts › Keys › Add key › JSON. Isinya disimpan terenkripsi di database, tidak bisa diunduh atau dilihat lagi dari admin. Hapus berkas JSON dari komputer Anda setelah diunggah.')
                        ->columnSpanFull(),
                ]),
            Section::make('Pelacakan pengunjung')
                ->description('ID ini tampil di kode halaman publik, jadi bukan rahasia. Kosongkan untuk mematikan.')
                ->icon(Heroicon::OutlinedChartBar)
                ->columns(2)
                ->schema([
                    TextInput::make('ga4_id')->label('Google Analytics 4 ID')->placeholder('G-XXXXXXXXXX')
                        ->regex('/^G-[A-Z0-9]{4,20}$/')
                        ->validationMessages(['regex' => 'Format GA4 diawali "G-", contoh G-AB12CD34EF.']),
                    TextInput::make('meta_pixel_id')->label('Meta Pixel ID')->placeholder('Contoh: 123456789012345')
                        ->regex('/^\d{5,20}$/')
                        ->validationMessages(['regex' => 'Meta Pixel ID hanya angka.']),
                ]),
            Section::make('Konfirmasi')->schema([
                TextInput::make('confirm_password')->label('Password Anda')->password()->revealable()->dehydrated(false)
                    ->helperText('Wajib diisi bila pengaturan atau kunci Google Merchant diubah.'),
            ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $files = $state['credentials_file'] ?? null;
        $upload = collect(is_array($files) ? $files : [$files])->first(fn ($file) => $file instanceof TemporaryUploadedFile);

        try {
            $json = $upload?->get();
            if ($json !== null) {
                try {
                    MerchantConfig::parseCredentials($json);
                } catch (InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['data.credentials_file' => $e->getMessage()]);
                }
            }

            $changes = collect(self::MERCHANT_KEYS)
                ->mapWithKeys(fn (string $key) => [$key => $key === MerchantConfig::ENABLED_KEY ? (bool) $state[$key] : ($state[$key] ?: null)])
                ->filter(fn ($value, string $key) => (string) $value !== (string) Setting::get($key))
                ->map(fn ($value, string $key) => ['from' => Setting::get($key), 'to' => $value])
                ->all();

            if ($changes || $json !== null) {
                SudoMode::confirm($this->data['confirm_password'] ?? null, 'integrations.update', 'data.confirm_password');
            }

            foreach ([...self::MERCHANT_KEYS, ...self::TRACKING_KEYS] as $key) {
                Setting::put($key, $key === MerchantConfig::ENABLED_KEY ? (bool) $state[$key] : ($state[$key] ?: null));
            }

            if ($json !== null) {
                // Riwayat audit hanya mencatat email service account, tidak pernah isi kuncinya
                $changes['credentials'] = ['to' => MerchantConfig::storeCredentials($json)];
            }
        } finally {
            $upload?->delete();
        }

        if ($changes) {
            MerchantApiClient::forgetAccessToken();
            AuditLog::record(request(), 'integrations.update', null, $changes);
        }

        $this->data['credentials_file'] = null;
        $this->data['confirm_password'] = null;

        Notification::make()->title('Integrasi disimpan')->success()->send();
    }

    /**
     * @return array{heading: string, description: string, status: string}
     */
    private function credentialsStatus(): array
    {
        if (MerchantConfig::storedCredentialsUnreadable()) {
            return ['heading' => 'Kunci tersimpan tidak bisa dibuka', 'status' => 'danger',
                'description' => 'Biasanya karena APP_KEY server berganti. Unggah ulang berkas JSON kunci service account.'];
        }

        return match (MerchantConfig::credentialsSource()) {
            'admin' => ['heading' => 'Kunci aktif: '.MerchantConfig::credentials()['client_email'], 'status' => 'success',
                'description' => 'Disimpan terenkripsi di database. Unggah berkas baru di bawah untuk menggantinya.'],
            'server' => ['heading' => 'Memakai berkas kunci di server', 'status' => 'info',
                'description' => 'Diatur lewat .env oleh pengembang. Unggah berkas JSON di bawah untuk memindahkannya ke admin.'],
            default => ['heading' => 'Belum ada kunci service account', 'status' => 'warning',
                'description' => 'Sinkron ke Google belum bisa berjalan sampai Merchant ID, Data source ID, dan kunci diisi.'],
        };
    }

    private function testMerchantConnection(): void
    {
        try {
            $name = app(MerchantApiClient::class)->testConnection();
            Notification::make()->title('Terhubung ke Google Merchant')->body('Sumber data: '.$name)->success()->send();
        } catch (RequestException $e) {
            Notification::make()->title('Google menolak koneksi')
                ->body(($e->response->json('error.message') ?? 'Kode '.$e->response->status()).' Periksa Merchant ID, Data source ID, akses service account di Merchant Center, dan apakah project sudah didaftarkan.')
                ->danger()->persistent()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Gagal menghubungi Google')->body('Periksa kunci service account lalu coba lagi.')->danger()->send();
        }
    }

    private function registerMerchantDeveloper(string $email): void
    {
        try {
            $projectIds = app(MerchantApiClient::class)->registerDeveloper($email);
            AuditLog::record(request(), 'integrations.merchant_registered', null, ['email' => $email, 'gcp_ids' => $projectIds]);
            Notification::make()->title('Project terdaftar')->body('Project Google Cloud: '.implode(', ', $projectIds).'. Coba Tes koneksi sekitar 5 menit lagi.')->success()->send();
        } catch (RequestException $e) {
            Notification::make()->title('Pendaftaran ditolak Google')->body($e->response->json('error.message') ?? 'Kode '.$e->response->status())->danger()->persistent()->send();
        }
    }

    private function removeMerchantKey(?string $password): void
    {
        SudoMode::confirm($password, 'integrations.credentials_removed', 'mountedActions.0.data.password');

        $email = MerchantConfig::credentials()['client_email'] ?? null;
        MerchantConfig::forgetCredentials();
        AuditLog::record(request(), 'integrations.credentials_removed', null, ['credentials' => ['from' => $email]]);

        Notification::make()->title('Kunci service account dihapus')->success()->send();
    }
}
