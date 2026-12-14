<?php

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\Articles\ArticleResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Article;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('lets an admin open every admin screen', function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());

    foreach ([
        '/admin', '/admin/products', '/admin/products/create', '/admin/products/1/edit',
        '/admin/categories', '/admin/categories/create', '/admin/categories/1/edit',
        '/admin/articles', '/admin/articles/create', '/admin/articles/1/edit',
        '/admin/brands', '/admin/sales-channels', '/admin/pages', '/admin/users',
        '/admin/redirects', '/admin/click-events', '/admin/site-settings',
    ] as $url) {
        $this->get($url)->assertOk();
    }
});

it('keeps authors out of admin-only areas', function () {
    $this->seed(DatabaseSeeder::class);
    $author = User::factory()->create(['role' => 'author']);
    $this->actingAs($author);

    $this->get('/admin/users')->assertForbidden();
    $this->get('/admin/site-settings')->assertForbidden();
    $this->get('/admin/products')->assertForbidden();
    $this->get('/admin/articles')->assertOk();
});

it('allows editors to manage content but protects settings and users', function () {
    $this->seed(DatabaseSeeder::class);
    $editor = User::factory()->create(['role' => 'editor']);
    $this->actingAs($editor);

    $this->get('/admin/products')->assertOk();
    $this->get('/admin/categories')->assertOk();
    $this->get('/admin/articles')->assertOk();
    $this->get('/admin/users')->assertForbidden();
    $this->get('/admin/site-settings')->assertForbidden();
});

it('orders the sidebar by operational priority and supports the collapsed icon rail', function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());

    $html = $this->get('/admin')->assertOk()->getContent();
    // Tiap item punya tooltip saat sidebar diciutkan; urutan tooltip = urutan menu
    preg_match_all("/sidebar\.isOpen \? null : '([^']+)'/", $html, $m);

    expect($m[1])->toBe([
        'Dasbor',
        'Profil saya',
        'Produk', 'Kategori', 'Merek', 'Kanal beli', 'Sinonim pencarian',
        'Artikel', 'Halaman', 'Media', 'Penulis',
        'Kampanye', 'Formulir', 'Link Bio', 'Jawaban formulir',
        'Pusat laporan', 'Kinerja tim', 'Kesehatan katalog', 'Laporan klik', 'Laporan kampanye', 'Laporan Link Bio', 'Riwayat XP',
        'Beranda', 'Menu navigasi', 'Footer situs',
        'Pengaturan situs', 'Pengguna', 'Integrasi \u0026 kunci API', 'Token API', 'Pengalihan URL', 'Webhook',
    ])->and($html)->not->toContain('Penggunas');
});

it('badges products and articles awaiting review for editors and changes requested for contributors', function () {
    $contributor = User::factory()->create(['role' => 'contributor', 'is_active' => true]);
    $editor = User::factory()->create(['role' => 'editor', 'is_active' => true]);
    foreach (['a', 'b'] as $slug) {
        Product::create(['name' => "Kiriman {$slug}", 'slug' => $slug, 'review_status' => 'pending', 'created_by' => $contributor->id]);
    }
    Article::create(['title' => 'Perlu revisi', 'slug' => 'revisi', 'content' => '<p>x</p>', 'review_status' => 'changes_requested', 'created_by' => $contributor->id]);

    $this->actingAs($editor);
    expect(ProductResource::getNavigationBadge())->toBe('2')
        ->and(ProductResource::getNavigationBadgeColor())->toBe('warning')
        ->and(ArticleResource::getNavigationBadge())->toBeNull();

    $this->actingAs($contributor);
    expect(ArticleResource::getNavigationBadge())->toBe('1')
        ->and(ArticleResource::getNavigationBadgeTooltip())->toBe('Diminta perbaikan')
        ->and(ProductResource::getNavigationBadge())->toBeNull();
});

it('uses the panel-layout toggle icon and the slim sidebar scrollbar', function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());

    $html = $this->get('/admin')->assertOk()->getContent();

    // Tombol ciut & buka sidebar sama-sama memakai ikon panel, bukan chevron
    expect(substr_count($html, '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M9.5 4v16"/>'))->toBeGreaterThanOrEqual(2);

    // Gaya custom kini di tema Vite (resources/css/filament/admin/theme.css), dimuat sebagai stylesheet panel
    $theme = file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($html)->toContain(Vite::asset('resources/css/filament/admin/theme.css'))
        ->and($theme)->toContain('.fi-sidebar-nav::-webkit-scrollbar-button')->toContain('.sm-sudo-callout')->toContain('.dark .fi-sidebar-nav');
});

it('asks for the admin password only when granting higher privileges', function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@supermaterial.test')->first());
    $author = User::factory()->create(['role' => 'author']);

    Livewire::test(ManageUsers::class)
        ->mountTableAction('edit', $author)
        ->assertTableActionDataSet(['role' => 'author'])
        ->assertFormFieldIsHidden('sudo_password', 'mountedActionSchema0')
        ->setTableActionData(['can_manage_custom_html' => true])
        ->assertFormFieldIsVisible('sudo_password', 'mountedActionSchema0')
        ->setTableActionData(['can_manage_custom_html' => false, 'name' => 'Nama Baru'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($author->fresh()->name)->toBe('Nama Baru');
});

it('shows a branded login page and the brand favicon on admin and public pages', function () {
    $this->seed(DatabaseSeeder::class);

    $this->get('/admin/login')->assertOk()
        ->assertSee('Selamat datang kembali')
        ->assertSee('Masuk untuk mengelola katalog, artikel, dan kampanye Supermaterial.')
        ->assertSee(asset('favicon.svg'), false);

    $this->get('/')->assertOk()->assertSee('<link rel="icon" href="'.asset('favicon.svg').'" type="image/svg+xml">', false);
});

it('brands the login page with the name, accent word and logo from site settings', function () {
    Storage::fake('public');
    $image = imagecreatetruecolor(300, 300);
    ob_start();
    imagepng($image);
    Storage::disk('public')->put('logos/jaya.png', (string) ob_get_clean());
    Setting::put('site_logo', 'logos/jaya.png');
    Setting::put('site_brand_name', 'Jaya Intero');
    Setting::put('site_brand_accent', 'Intero');

    $html = $this->get('/admin/login')->assertOk()
        ->assertSee('Masuk untuk mengelola katalog, artikel, dan kampanye Jaya Intero.')
        ->assertSee('Jaya <span class="sm-auth-brand-accent">Intero</span>', false)
        ->assertSee('&copy; '.now()->year.' Jaya Intero', false)
        ->assertDontSee(asset('favicon.svg'), false)
        ->getContent();

    expect($html)->toMatch('#<title>\s*[^<]*-\s*Jaya Intero\s*</title>#')
        ->toContain('/storage/favicons/')
        ->not->toContain('Supermaterial');
});

it('colors the admin panel and the printable report with the primary color from site settings', function () {
    Setting::put('theme_primary', '#342df5');

    $blue = Color::hex('#342df5')[500];
    $orange = Color::hex('#f59309')[500];

    $this->get('/admin/login')->assertOk()
        ->assertSee('--primary-500:'.$blue, false)
        ->assertDontSee($orange, false);

    $this->actingAs(User::factory()->create(['role' => 'editor', 'is_active' => true]))
        ->get(route('reports.print'))->assertOk()
        ->assertSee('border-bottom: 3px solid #342df5', false)
        ->assertSee('background: #342df5; color: #ffffff', false)
        ->assertDontSee('#f59309', false);
});

it('links to the sitemap of this site from site settings', function () {
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));

    Livewire::test(SiteSettings::class)
        ->assertSee('Buka sitemap')
        ->assertSeeHtml('href="'.url('/sitemap.xml').'"');
});
