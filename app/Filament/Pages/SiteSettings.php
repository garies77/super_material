<?php

namespace App\Filament\Pages;

use App\Filament\Support\StrictFileUpload;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Rules\OpenGraphImage;
use App\Support\AiGuides;
use App\Support\GoogleMerchant\MerchantConfig;
use App\Support\SudoMode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;

class SiteSettings extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected string $view = 'filament.pages.site-settings';

    protected static ?string $title = 'Pengaturan situs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|\UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 1;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        // Kunci rahasia integrasi tidak ikut dikirim ke browser lewat state form ini
        $settings = Arr::except(Setting::all_(), [MerchantConfig::CREDENTIALS_KEY]);
        $settings['site_brand_name'] ??= Setting::get('site_brand_name', 'Supermaterial');
        $settings['site_brand_accent'] ??= Setting::get('site_brand_accent', 'material');
        $settings['org_show_in_header'] = Setting::getBool('org_show_in_header', true);
        foreach (Setting::THEME_DEFAULTS as $key => $default) {
            $settings[$key] = Setting::themeColor($key);
        }
        $this->form->fill($settings);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Hero & Banner Kampanye Beranda')
                ->description('Teks hero, banner kampanye, urutan seksi, produk, dan artikel beranda kini diatur di satu tempat: Kustomisasi Beranda. Data banner lama tetap terpakai.')
                ->afterHeader([
                    Action::make('openHomepage')->label('Buka Kustomisasi Beranda')->icon('heroicon-o-home')
                        ->url(fn () => ManageHomepage::getUrl()),
                ]),
            Section::make('Umum')->columns(2)->schema([
                TextInput::make('site_tagline')->label('Tagline')->columnSpanFull(),
                Textarea::make('site_description')->label('Deskripsi situs (beranda)')->rows(3)->columnSpanFull(),
                TextInput::make('whatsapp_number')->label('Nomor WhatsApp default')->helperText('Format 08xx atau 628xx.'),
                Textarea::make('whatsapp_shipping_note')->label('Catatan ongkir pembelian lewat WhatsApp')->rows(2)->maxLength(300)
                    ->placeholder(Setting::WHATSAPP_SHIPPING_NOTE_DEFAULT)
                    ->helperText('Tampil di bawah judul "Bandingkan harga" di halaman produk (atau di bawah tombol beli bila produk tanpa perbandingan). Kosongkan untuk memakai teks bawaan yang tampil samar di kotak.')
                    ->columnSpanFull(),
                TextInput::make('contact_email')->label('Email kontak')->email(),
                TextInput::make('contact_address')->label('Alamat')->columnSpanFull(),
            ]),
            Section::make('Identitas usaha')
                ->description('Tampil di footer, halaman kontak, dan data untuk Google. Tulis persis sama dengan Google Business Profile dan dokumen usaha (NIB) supaya Google bisa memastikan toko ini asli.')
                ->columns(2)
                ->schema([
                    TextInput::make('org_name')
                        ->label('Nama usaha pemilik')
                        ->placeholder('Contoh: Jaya Intero')
                        ->helperText('Nama usaha/badan hukum yang memiliki situs ini. Di footer tampil "{nama brand} adalah bagian dari {nama usaha}". Kosongkan bila tidak perlu.'),
                    TextInput::make('org_url')
                        ->label('Situs usaha pemilik')
                        ->url()
                        ->placeholder('https://jayaintero.com')
                        ->helperText('Opsional. Nama usaha di footer dan navbar jadi tautan ke alamat ini.'),
                    Toggle::make('org_show_in_header')
                        ->label('Tampilkan "bagian dari …" di bawah logo')
                        ->helperText('Label kecil di bawah nama brand pada navbar. Hanya tampil bila nama usaha pemilik diisi.')
                        ->default(true)
                        ->columnSpanFull(),
                    TextInput::make('business_registration_number')->label('NIB')->placeholder('13 digit')->maxLength(30),
                    TextInput::make('contact_phone')->label('Telepon toko')->placeholder('Contoh: 0823-7476-6465')
                        ->helperText('Ditampilkan sebagai teks di footer. Kosongkan untuk memakai nomor WhatsApp.'),
                    TextInput::make('business_hours')->label('Jam buka')->placeholder('Contoh: Senin–Sabtu 08.00–17.00 WIB'),
                ]),
            Section::make('Logo & Identitas Brand')
                ->description('Atur nama brand yang tampil di header/footer dan unggah logo situs. Anda bebas mengubah nama brand kapan saja.')
                ->columns(2)
                ->schema([
                    TextInput::make('site_brand_name')
                        ->label('Nama Brand / Situs')
                        ->placeholder('Contoh: Supermaterial atau Mitra Bangunan')
                        ->helperText('Teks nama brand yang tampil di header dan footer. Bebas diubah kapan saja.')
                        ->required(),
                    TextInput::make('site_brand_accent')
                        ->label('Kata Aksen Brand (Warna Oranye)')
                        ->placeholder('Contoh: material')
                        ->helperText('Kata di dalam nama brand yang diberi warna oranye (misal: "material" pada Supermaterial). Kosongkan jika brand satu warna.'),
                    FileUpload::make('site_logo')
                        ->label('Unggah logo')
                        ->image()
                        ->disk('public')
                        ->directory('logos')
                        ->visibility('public')
                        ->imagePreviewHeight('80')
                        ->helperText('PNG, JPG, SVG, atau WebP. Logo dimuat di setiap halaman, jadi usahakan di bawah 50 KB: PNG/WebP tinggi ±96 px, atau SVG vektor murni. SVG hasil ekspor Figma yang berisi gambar bitmap biasanya ratusan KB. Favicon (ikon di tab browser) otomatis mengikuti logo ini.')
                        ->columnSpanFull(),
                    TextInput::make('org_logo_url')
                        ->label('Atau URL Logo Eksternal')
                        ->url()
                        ->placeholder('https://domain.com/logo.png')
                        ->helperText('Alternatif jika logo di-host di CDN eksternal (diabaikan jika file logo di atas sudah diunggah).'),
                    StrictFileUpload::make('site_og_image')
                        ->label('Gambar Default Berbagi / SERP Thumbnail (Open Graph)')
                        ->image()
                        ->imagePreset('og')
                        ->disk('public')
                        ->directory('seo')
                        ->visibility('public')
                        ->imagePreviewHeight('100')
                        ->acceptedFileTypes(OpenGraphImage::MIME_TYPES)
                        ->rule(new OpenGraphImage)
                        ->storedFileRule(new OpenGraphImage)
                        ->helperText('Wajib rasio 1.91:1, JPG/PNG/WebP, minimal 600×315 px (rekomendasi 1200 x 630 px). Digunakan sebagai thumbnail default Google SERP dan preview sosial (WhatsApp, FB, X) untuk Beranda, Katalog, dan halaman yang belum memiliki gambar khusus.')
                        ->columnSpanFull(),
                ]),
            Section::make('Warna Tema Situs')
                ->description('Ubah warna situs publik tanpa coding. Perubahan langsung terlihat di seluruh halaman setelah disimpan.')
                ->columns(3)
                ->schema([
                    ColorPicker::make('theme_primary')
                        ->label('Warna Utama (Primary)')
                        ->helperText('Tombol utama, tautan, harga, dan penanda aktif.')
                        ->required(),
                    ColorPicker::make('theme_secondary')
                        ->label('Warna Kedua (Secondary)')
                        ->helperText('Warna gelap: teks judul, tombol gelap, hero, dan footer.')
                        ->required(),
                    ColorPicker::make('theme_accent')
                        ->label('Warna Aksen (Accent)')
                        ->helperText('Highlight, hover tombol, gradasi, dan teks aksen di area gelap.')
                        ->required(),
                ]),
            Section::make('Pelacakan & Google Merchant')
                ->description('Google Analytics 4, Meta Pixel, dan kunci Google Merchant kini diatur di menu Integrasi & kunci API.')
                ->afterHeader([
                    Action::make('openIntegrations')->label('Buka Integrasi')->icon(Heroicon::OutlinedPuzzlePiece)
                        ->url(fn () => Integrations::getUrl()),
                ]),
            // Situs white label: alamat sitemap selalu mengikuti domain situs ini, jadi mudah ditemukan untuk Google Search Console
            Section::make('Sitemap & Google')
                ->description(fn () => 'Alamat sitemap: '.url('/sitemap.xml').'. Daftarkan alamat ini di Google Search Console (menu Sitemap) agar halaman, produk, dan artikel cepat terindeks.')
                ->afterHeader([
                    Action::make('openSitemap')->label('Buka sitemap')->icon(Heroicon::OutlinedMap)
                        ->url(fn () => url('/sitemap.xml'), shouldOpenInNewTab: true),
                ]),
            // Dibaca asisten AI lewat MCP (resource supermaterial://pedoman/*), jadi aturan tidak diulang di tiap percakapan
            Section::make('Pedoman asisten AI')
                ->description('Aturan yang dibaca asisten AI (Claude lewat MCP) sebelum menulis artikel atau merapikan produk. Kosongkan untuk memakai pedoman bawaan yang tampil samar di kotak.')
                ->collapsed()
                ->schema([
                    Textarea::make(AiGuides::WRITING_KEY)->label('Gaya tulis')->rows(10)
                        ->placeholder(fn () => AiGuides::defaultWriting())
                        ->helperText('Siapa pembacanya, nada bahasa, istilah yang dipakai, dan hal yang harus dihindari. Boleh pakai daftar berpoin.'),
                    Textarea::make(AiGuides::SEO_KEY)->label('Aturan SEO')->rows(10)
                        ->placeholder(fn () => AiGuides::defaultSeo())
                        ->helperText('Panjang judul dan meta, struktur subjudul, jumlah kata, jumlah tautan produk, FAQ, dan sejenisnya.'),
                ]),
            Section::make('Konfirmasi')->schema([
                TextInput::make('confirm_password')->label('Password Anda')->password()->revealable()->dehydrated(false)
                    ->helperText('Wajib diisi bila nama website, nama singkat, atau palet warna diubah (PRD Keamanan 2.2).'),
            ]),
        ]);
    }

    /** Kunci branding yang perubahannya memerlukan konfirmasi password. */
    public const SENSITIVE_KEYS = ['site_brand_name', 'site_brand_accent', 'theme_primary', 'theme_secondary', 'theme_accent'];

    public function save(): void
    {
        $state = $this->form->getState();
        $changes = collect(self::SENSITIVE_KEYS)
            ->filter(fn ($key) => array_key_exists($key, $state) && (string) $state[$key] !== (string) Setting::get($key))
            ->mapWithKeys(fn ($key) => [$key => ['from' => Setting::get($key), 'to' => $state[$key]]])
            ->all();

        if ($changes) {
            SudoMode::confirm($this->data['confirm_password'] ?? null, 'branding.update', 'data.confirm_password');
        }

        foreach ($state as $key => $value) {
            Setting::put($key, $value);
        }

        if ($changes) {
            AuditLog::record(request(), 'branding.update', null, $changes);
        }
        $this->data['confirm_password'] = null;

        Notification::make()->title('Pengaturan disimpan')->success()->send();
    }
}
