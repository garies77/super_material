<?php

namespace App\Filament\Resources\Products;

use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Support\ArchiveActions;
use App\Filament\Support\CustomCodeFields;
use App\Filament\Support\DescriptiveFileName;
use App\Filament\Support\GoogleMerchantStatus;
use App\Filament\Support\MediaPicker;
use App\Filament\Support\QuickEdit;
use App\Filament\Support\ReviewWorkflow;
use App\Filament\Support\SeoFields;
use App\Filament\Support\SeoScorePanel;
use App\Filament\Support\SlugInput;
use App\Filament\Support\VideoFields;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Rules\MinImagePixels;
use App\Support\Catalog\MarketplaceExport;
use App\Support\Catalog\ProductDuplicator;
use App\Support\Catalog\ProductRules;
use App\Support\GoogleMerchant\MerchantApiClient;
use App\Support\GoogleMerchant\ProductInputMapper;
use App\Support\SeoScore;
use App\Support\YouTube;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $modelLabel = 'Produk';

    protected static ?string $pluralModelLabel = 'Produk';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|\UnitEnum|null $navigationGroup = 'Katalog';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * Skor SEO dari isi form yang belum disimpan: salinan produk diisi nilai form, foto & varian dari state
     * (tidak ada yang disimpan ke database).
     *
     * @return array{score: int, checks: array<string, bool>, pending: bool}
     */
    public static function seoPreview(Get $get, ?Product $record): array
    {
        $product = $record ? clone $record : new Product;
        $fields = ['name', 'sku', 'brand_id', 'availability', 'price_display', 'price_min', 'price_max', 'price_valid_until', 'meta_title', 'meta_description', 'summary'];
        $product->forceFill(collect($fields)->mapWithKeys(fn (string $field) => [$field => $get($field)])->all());
        $product->og_image = SeoScorePanel::storedPaths($get('og_image'))[0] ?? null;

        // Teks alternatif foto baru diisi otomatis saat simpan (ProductPhotos), jadi dinilai terisi bila nama ada
        $product->setRelation('media', new Collection(collect(SeoScorePanel::storedPaths($get('photos')))
            ->map(fn (string $path, int $order) => new ProductMedia(['type' => 'image', 'provider' => 'upload', 'path' => $path, 'alt_text' => $product->name, 'sort_order' => $order]))
            ->all()));
        $product->setRelation('variants', new Collection(collect((array) $get('variants'))
            ->map(fn (array $variant) => (new ProductVariant)->forceFill(Arr::only($variant, ['price', 'compare_at_price', 'discount_starts_at', 'discount_ends_at', 'is_active'])))
            ->all()));

        return SeoScore::forProduct($product) + ['pending' => SeoScorePanel::hasPendingUpload($get('photos'))];
    }

    /** Unduh semua foto satu produk dalam format marketplace (ZIP JPG 1024×1024). */
    public static function downloadPhotosAction(): Action
    {
        return Action::make('downloadPhotos')->label('Unduh foto marketplace (ZIP)')->icon(Heroicon::OutlinedPhoto)
            ->action(fn (Product $record) => self::downloadPhotos(new Collection([$record])));
    }

    /**
     * ZIP foto marketplace untuk satu atau beberapa produk. Dibatasi per unduhan karena setiap foto diproses ulang.
     *
     * @param  Collection<int, Product>  $products
     */
    public static function downloadPhotos(Collection $products): mixed
    {
        if ($products->count() > MarketplaceExport::MAX_PRODUCTS) {
            Notification::make()->warning()->title('Terlalu banyak produk')
                ->body('Pilih maksimal '.MarketplaceExport::MAX_PRODUCTS.' produk per unduhan foto.')->send();

            return null;
        }

        @set_time_limit(300);
        $zip = MarketplaceExport::photosZip($products->load('media'));

        if ($zip === null) {
            Notification::make()->warning()->title('Tidak ada foto untuk diunduh')
                ->body('Produk ini belum punya foto, atau berkas fotonya tidak ditemukan.')->send();

            return null;
        }

        $name = $products->count() === 1 ? $products->first()->slug.'-foto-marketplace.zip' : 'foto-marketplace-'.now()->format('Ymd-His').'.zip';

        return response()->download($zip, $name)->deleteFileAfterSend();
    }

    /** Salin produk sebagai draf lalu buka halaman edit salinannya (dipakai di daftar & halaman edit). */
    public static function duplicateAction(): Action
    {
        return Action::make('duplicate')->label('Duplikat')->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Duplikat produk ini?')
            ->modalDescription('Salinan berisi spesifikasi, foto & video, varian, tautan kanal, dan FAQ, disimpan sebagai draf (belum terbit). SKU dan MPN dikosongkan karena harus unik.')
            ->modalSubmitActionLabel('Buat salinan')
            ->action(function (Product $record, Action $action): void {
                $copy = ProductDuplicator::duplicate($record);
                AuditLog::record(request(), 'product.duplicated', $copy, ['from_product_id' => $record->id]);

                Notification::make()->title('Salinan dibuat sebagai draf')->body('Ganti nama, harga, dan detail yang berbeda, lalu terbitkan.')->success()->send();
                $action->redirect(self::getUrl('edit', ['record' => $copy]));
            });
    }

    /** Baris video di product_media: tautan YouTube = embed, selain itu berkas video unggahan (API). */
    private static function videoData(array $data): array
    {
        return [...$data, 'type' => 'video', 'provider' => YouTube::isYouTubeUrl($data['path'] ?? null) ? 'youtube' : 'upload'];
    }

    public static function canAccess(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'editor', 'contributor'], true);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) (ReviewWorkflow::navigationBadge(Product::class)['count'] ?? '') ?: null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return ReviewWorkflow::navigationBadge(Product::class)['color'] ?? null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return ReviewWorkflow::navigationBadge(Product::class)['tooltip'] ?? null;
    }

    /** Kontributor hanya mengubah draf miliknya (HasReviewWorkflow menegakkan hal yang sama di model). */
    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && $record->isEditableBy(auth()->user());
    }

    public static function canDelete(Model $record): bool
    {
        return ! ReviewWorkflow::isContributor() && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return ! ReviewWorkflow::isContributor() && parent::canDeleteAny();
    }

    public static function form(Schema $schema): Schema
    {
        // Dua kolom utama: 7:5 di desktop menengah (xl), 8:4 di layar lebar (2xl); satu kolom di bawah 1280 px. Kiri: info, media & varian di kiri, publikasi, harga & kanal di kolom pendamping
        // Panel skor SEO di kolom kanan; field pemicu hanya me-render ulang panel ini
        $seoPanel = SeoScorePanel::make(fn (Get $get, ?Product $record) => self::seoPreview($get, $record), SeoScorePanel::PRODUCT_MISSIONS);
        $refreshSeo = SeoScorePanel::refresh();

        return $schema->columns(['default' => 1, 'lg' => 1, 'xl' => 12])->components([
            Group::make()->columnSpan(['xl' => 7, '2xl' => 8])->schema([
                Section::make('Informasi produk')->columns(2)->schema([
                    TextInput::make('name')->label('Nama')->required()->maxLength(255)->live(onBlur: true)
                        ->afterStateUpdated(fn (Set $set, ?string $state, string $operation) => $operation === 'create' ? $set('slug', Str::slug($state)) : null),
                    SlugInput::rules(TextInput::make('slug')->required()->unique(ignoreRecord: true))
                        ->helperText('Mengubah slug otomatis membuat redirect 301 dari URL lama.'),
                    // Kategori dan merek baru bisa dibuat langsung dari sini (tombol +) tanpa pindah halaman
                    Select::make('category_id')->label('Kategori')->relationship('category', 'name')->searchable()->preload()
                        ->createOptionForm([
                            TextInput::make('name')->label('Nama kategori')->required()->maxLength(255)->live(onBlur: true)
                                ->afterStateUpdated(fn (Set $set, ?string $state) => $set('slug', Str::slug((string) $state))),
                            SlugInput::rules(TextInput::make('slug')->required()->unique('categories', 'slug')),
                            Select::make('parent_id')->label('Kategori induk')->searchable()
                                ->options(fn () => CategoryResource::parentOptions())
                                ->placeholder('— Kategori utama —'),
                        ])
                        ->createOptionModalHeading('Buat kategori baru'),
                    Select::make('brand_id')->label('Merek')->relationship('brand', 'name')->searchable()->preload()->live()->afterStateUpdated($refreshSeo)
                        ->createOptionForm([
                            TextInput::make('name')->label('Nama merek')->required()->maxLength(255)->live(onBlur: true)
                                ->afterStateUpdated(fn (Set $set, ?string $state) => $set('slug', Str::slug((string) $state))),
                            SlugInput::rules(TextInput::make('slug')->required()->unique('brands', 'slug')),
                        ])
                        ->createOptionModalHeading('Buat merek baru'),
                    TextInput::make('sku')->label('Kode produk (SKU)')->helperText('Kode unik produk Anda; Google memakainya untuk mengelompokkan varian.')->placeholder('cth: STR-50')->maxLength(100)->live(onBlur: true)->afterStateUpdated($refreshSeo),
                    TextInput::make('badge')->label('Label promo')->placeholder('Misal: Resmi, Best Seller, SNI'),
                    TextInput::make('unit')->label('Satuan jual')->placeholder('sak, batang, m², dus'),
                    Textarea::make('summary')->label('Ringkasan')->rows(2)->columnSpanFull()->live(onBlur: true)->afterStateUpdated($refreshSeo),
                    RichEditor::make('description')->label('Deskripsi')
                        ->helperText('Tulis deskripsi unik; jangan salin dari marketplace.')->columnSpanFull(),
                    KeyValue::make('specifications')->label('Spesifikasi')->keyLabel('Atribut')->valueLabel('Nilai')->columnSpanFull(),
                ]),

                // Satu galeri foto (ProductPhotos menyimpannya ke product_media); video YouTube terpisah
                Section::make('Foto & video produk')
                    ->description('Seret beberapa foto sekaligus atau pilih dari Media. Foto pertama menjadi foto utama; geser untuk mengubah urutan.')
                    ->schema([
                        FileUpload::make('photos')->label('Foto produk')->image()->imagePreset('product')
                            ->multiple()->reorderable()->appendFiles()->panelLayout('grid')
                            ->disk('public')->directory('products')->visibility('public')
                            ->getUploadedFileNameForStorageUsing(DescriptiveFileName::from('name', 'products'))
                            ->rule(new MinImagePixels(50000))
                            ->helperText('Otomatis dipotong 1:1 dan diperkecil ke 1200×1200 px (minimal 50.000 piksel). Teks alternatif diisi dari Pustaka Media atau nama produk.')
                            ->live()->afterStateUpdated($refreshSeo),
                        Repeater::make('videos')->label('Video (opsional)')
                            ->relationship('media', fn (Builder $query) => $query->where('type', 'video'))
                            ->defaultItems(0)->columns(2)->addActionLabel('Tambah video')->collapsible()
                            ->itemLabel(fn (array $state) => ($state['alt_text'] ?? null) ?: null)
                            ->schema(VideoFields::make(urlField: 'path', titleField: 'alt_text', thumbnailField: 'poster_path', titleRequired: false))
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => self::videoData($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data) => self::videoData($data)),
                    ]),

                Section::make('Varian produk')->description('Dapat berupa pilihan ukuran, ketebalan, warna, dsb. dengan harga & diskon masing-masing.')->schema([
                    Repeater::make('variants')->relationship()->label('')->columns(4)->defaultItems(0)->orderColumn('sort_order')->schema([
                        TextInput::make('option_group')->label('Grup')->default('Varian')->placeholder('cth: Ukuran / Warna')->required(),
                        TextInput::make('name')->label('Nama varian')->placeholder('cth: 40 kg, Putih 60x60')->required()->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set, ?string $state, string $operation) => $operation === 'create' ? $set('slug', Str::slug($state)) : null),
                        SlugInput::rules(TextInput::make('slug')->label('Alamat varian (slug)')->required()),
                        TextInput::make('sku')->label('SKU'),
                        TextInput::make('price')->label('Harga jual')->numeric()->minValue(ProductRules::MIN_PRICE)->prefix('Rp')->required(),
                        TextInput::make('compare_at_price')->label('Harga sebelum diskon')->numeric()->prefix('Rp'),
                        DateTimePicker::make('discount_starts_at')->label('Diskon mulai')
                            ->requiredWith('compare_at_price')
                            ->helperText('Wajib diisi bila ada harga sebelum diskon.'),
                        DateTimePicker::make('discount_ends_at')->label('Diskon berakhir')
                            ->requiredWith('compare_at_price')
                            ->afterOrEqual('discount_starts_at')
                            ->helperText('Tidak boleh sebelum tanggal mulai.'),
                        TextInput::make('image_path')->label('Gambar varian')->columnSpan(3)
                            ->hintAction(MediaPicker::action('products', 50000, 'product')),
                        Toggle::make('is_active')->label('Aktif')->default(true),
                        self::channelPriceFieldset('../../links'),
                    ]),
                ]),

                CustomCodeFields::make(),

                SeoFields::make(),
            ]),

            // Kolom pendamping
            Group::make()->columnSpan(['xl' => 5, '2xl' => 4])->schema([
                Section::make('Misi kelengkapan')->icon(Heroicon::OutlinedTrophy)->schema([$seoPanel]),

                Section::make('Publikasi')->columns(2)->schema([
                    // Kontributor tidak menerbitkan sendiri: Editor/Admin menyetujui lewat "Setujui & terbitkan"
                    Toggle::make('is_published')->label('Terbit')
                        ->disabled(! ReviewWorkflow::canPublish())->dehydrated(ReviewWorkflow::canPublish())
                        ->helperText(ReviewWorkflow::canPublish() ? null : 'Diterbitkan oleh Editor/Admin setelah Anda klik "Ajukan untuk ditinjau".'),
                    Toggle::make('is_featured')->label('Tampilkan di beranda')
                        ->disabled(! ReviewWorkflow::canPublish())->dehydrated(ReviewWorkflow::canPublish()),
                ]),

                Section::make('Harga & info pembelian')->columns(2)->schema([
                    Select::make('price_display')->label('Tampilan harga')->live()->afterStateUpdated($refreshSeo)
                        ->options([
                            'show' => 'Tampilkan Harga (Acuan/Varian)',
                            'hidden' => 'Sembunyikan ("Hubungi kami untuk harga")',
                        ])->default('show')->required(),
                    TextInput::make('price_min')->label('Harga terendah')->numeric()->minValue(ProductRules::MIN_PRICE)->prefix('Rp')->live(onBlur: true)->afterStateUpdated($refreshSeo),
                    TextInput::make('price_max')->label('Harga tertinggi')->numeric()->minValue(ProductRules::MIN_PRICE)->prefix('Rp'),
                    // Produk bervarian mengisi harga platform di tiap varian
                    self::channelPriceFieldset('links')->visible(fn (Get $get) => blank($get('variants'))),
                    Select::make('availability')->label('Status stok')->live()->afterStateUpdated($refreshSeo)
                        ->options([
                            'InStock' => 'Tersedia (InStock)',
                            'LimitedAvailability' => 'Stok Terbatas (LimitedAvailability)',
                            'PreOrder' => 'Pre-order (PreOrder)',
                            'OutOfStock' => 'Habis (OutOfStock)',
                        ])
                        ->placeholder('Pilih ketersediaan (opsional)')
                        ->helperText('Ditampilkan ke Google bila diisi.'),
                    DatePicker::make('price_valid_until')->label('Harga berlaku sampai')->live()->afterStateUpdated($refreshSeo)
                        ->helperText('Opsional. Kosongkan bila harga tidak punya batas waktu; bila diisi, setelah tanggal ini harga ditandai perlu ditinjau.'),
                    TextInput::make('shipping_note')->label('Catatan pengiriman')->placeholder('Pengiriman dari Medan · Ongkir terjangkau'),
                    TextInput::make('guarantee_note')->label('Catatan jaminan')->placeholder('Produk baru, sesuai foto dan deskripsi'),
                    Toggle::make('show_quantity')->label('Tampilkan pilihan jumlah')->default(true),
                ]),

                Section::make('Google Merchant')->icon(Heroicon::OutlinedShoppingBag)
                    ->description('Produk hanya dikirim ke Google Shopping setelah ditandai siap. Tandai setelah judul, foto, harga, dan stok sudah rapi.')
                    ->schema([
                        Toggle::make('google_merchant_enabled')->label('Kirim ke Google')
                            ->disabled(! ReviewWorkflow::canPublish())->dehydrated(ReviewWorkflow::canPublish()),
                        Callout::make(fn (?Product $record) => self::merchantStatus($record)['heading'])
                            ->description(fn (?Product $record) => self::merchantStatus($record)['description'])
                            ->status(fn (?Product $record) => self::merchantStatus($record)['status'])
                            ->visible(fn (?Product $record) => $record !== null),
                    ]),

                Section::make('Lanjutan: data untuk Google')->description('Opsional. Jarang perlu diubah.')->columns(2)->collapsed()->schema([
                    TextInput::make('mpn')->label('Kode pabrik (MPN)')->placeholder('cth: MPN-9988')->maxLength(100)->helperText('Opsional: nomor part dari produsen.'),
                    TextInput::make('rating_value')->label('Nilai rating (1–5)')->numeric()->step(0.1)->minValue(1)->maxValue(5),
                    TextInput::make('rating_count')->label('Jumlah ulasan')->numeric()->integer()->minValue(0),
                    DatePicker::make('rating_updated_at')->label('Rating diperbarui'),
                ]),

                // Tombol WhatsApp selalu tampil otomatis dengan nomor dari Pengaturan situs (Product::buyChannels), jadi
                // repeater ini hanya untuk tautan marketplace. Tautan WhatsApp lama disaring dari query agar tidak ikut terhapus.
                Section::make('Tombol beli')->description('Tautan produk di marketplace. Marketplace tanpa tautan tidak ditampilkan. Tombol WhatsApp tampil otomatis dengan nomor di Pengaturan situs.')->schema([
                    // live(): kolom "Harga di marketplace" di varian langsung mengikuti tautan yang ditambah/dihapus
                    Repeater::make('links')->label('Tautan marketplace')->hiddenLabel()->defaultItems(0)->addActionLabel('Tambah tautan marketplace')->live()
                        ->relationship(modifyQueryUsing: fn (Builder $query) => $query->whereHas('channel', fn (Builder $channel) => $channel->where('type', '!=', 'whatsapp')))
                        ->schema([
                            Select::make('sales_channel_id')->label('Marketplace')
                                ->options(fn () => SalesChannel::where('type', '!=', 'whatsapp')->orderBy('sort_order')->pluck('name', 'id'))
                                ->required()->distinct()->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            TextInput::make('url')->label('URL produk di marketplace')->required()->maxLength(1000)
                                ->placeholder('https://shopee.co.id/...'),
                            Toggle::make('is_active')->label('Aktif')->default(true),
                        ]),
                ]),

                Section::make('FAQ')->collapsed()->schema([
                    Repeater::make('faqs')->relationship()->label('')->defaultItems(0)->orderColumn('sort_order')->schema([
                        TextInput::make('question')->label('Pertanyaan')->required(),
                        Textarea::make('answer')->label('Jawaban')->required()->rows(2),
                    ]),
                ]),
            ]),
        ]);
    }

    /** Produk arsip ikut dimuat agar filter Arsip, Pulihkan, dan halaman edit produk arsip berfungsi. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->emptyStateIcon('heroicon-o-cube')
            ->emptyStateHeading('Belum ada produk')
            ->emptyStateDescription('Tambah produk pertama, atau impor banyak sekaligus dari Excel lewat tombol Impor CSV.')
            // Kolom Skor SEO butuh foto & harga varian tiap baris: dimuat sekaligus agar tidak satu query per produk
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['media', 'variants', 'category:id,name']))
            ->columns([
                // Foto utama dari galeri (product_media), termasuk produk dari API yang kolom image-nya kosong
                ImageColumn::make('image')->label('')->square()->size(40)->state(fn (Product $record) => $record->imageUrl()),
                // Kategori tampil kecil di bawah nama (seperti slug di tabel Halaman), sehingga nama boleh turun baris tanpa terjepit
                TextColumn::make('name')->label('Nama')->searchable()->sortable()->limit(90)->wrap()
                    ->description(fn (Product $r) => $r->category?->name)
                    // Lebar minimum: bila admin memunculkan lagi kolom pelengkap, nama tidak terjepit jadi satu kata per baris
                    ->extraCellAttributes(['class' => 'sm-col-title']),
                // Kolom pelengkap disembunyikan secara default agar tabel (dan aksi Edit cepat/Ubah) muat di layar laptop; bisa dimunculkan lewat ikon kolom
                TextColumn::make('badge')->label('Badge')->badge()->color('warning')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('category.name')->label('Kategori')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('brand.name')->label('Merek')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('links_count')->counts('links')->label('Kanal')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('seo_score')->label('Skor SEO')->badge()
                    ->state(fn (Product $r) => SeoScore::forProduct($r)['score'].'%')
                    ->color(fn (string $state) => (int) $state >= 80 ? 'success' : ((int) $state >= 50 ? 'warning' : 'danger'))
                    ->tooltip(fn (Product $r) => collect(SeoScore::forProduct($r)['checks'])->reject()->keys()->map(fn ($c) => '✗ '.$c)->implode("\n") ?: 'Semua pemeriksaan terpenuhi'),
                IconColumn::make('price_review_needed')->label('Harga kedaluwarsa')->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')->trueColor('danger')
                    ->falseIcon('heroicon-o-check-circle')->falseColor('gray')->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_published')->label('Terbit')->boolean(),
                // Status Google Merchant selalu tampil: Terkirim / Perlu update / Ditolak / Belum layak / Tidak dikirim
                GoogleMerchantStatus::column()->toggleable(),
                ReviewWorkflow::statusColumn(),
                // Disembunyikan bawaan agar tabel muat di laptop 1366px setelah kolom status Google ditambahkan
                TextColumn::make('updated_at')->label('Diperbarui')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category_id')->label('Kategori')->relationship('category', 'name'),
                SelectFilter::make('brand_id')->label('Merek')->relationship('brand', 'name'),
                ReviewWorkflow::statusFilter(),
                TernaryFilter::make('is_published')->label('Terbit'),
                TernaryFilter::make('price_review_needed')->label('Perlu tinjau harga'),
                TernaryFilter::make('google_merchant_enabled')->label('Kirim ke Google'),
                Filter::make('google_merchant_error')->label('Ditolak Google')
                    ->query(fn (Builder $query) => $query->whereNotNull('google_merchant_error')),
                ArchiveActions::filter(),
                Filter::make('price_expiring')->label('Masa harga habis ≤ 7 hari')
                    ->query(fn (Builder $query) => $query->whereBetween('price_valid_until', [now(), now()->addDays(7)])),
            ])
            ->recordActions([
                // Kontributor tetap lewat halaman edit + "Ajukan untuk ditinjau", tidak menyimpan langsung dari tabel
                QuickEdit::make(
                    fn () => [
                        TextInput::make('name')->label('Nama')->required()->maxLength(255),
                        SlugInput::rules(TextInput::make('slug')->required()->maxLength(255)->unique(Product::class, 'slug', ignoreRecord: true))
                            ->helperText('Mengubah slug membuat redirect 301 dari URL lama.'),
                        Select::make('category_id')->label('Kategori')->searchable()->preload()
                            ->options(fn () => Category::orderBy('name')->pluck('name', 'id')),
                        Select::make('brand_id')->label('Merek')->searchable()->preload()
                            ->options(fn () => Brand::orderBy('name')->pluck('name', 'id')),
                        TextInput::make('badge')->label('Label promo')->maxLength(255)->placeholder('Misal: Resmi, Best Seller, SNI'),
                        Toggle::make('is_published')->label('Terbit'),
                        Toggle::make('is_featured')->label('Tampilkan di beranda'),
                    ],
                    fn (Product $r) => $r->only(['name', 'slug', 'category_id', 'brand_id', 'badge', 'is_published', 'is_featured']),
                )->visible(ReviewWorkflow::canPublish()),
                EditAction::make(),
                ArchiveActions::restore(),
                // Aksi sekunder di menu ⋮ agar tabel tetap muat di layar laptop
                ActionGroup::make([
                    self::downloadPhotosAction(),
                    self::duplicateAction(),
                    ArchiveActions::forceDelete(),
                ])->tooltip('Aksi lain'),
            ])
            ->toolbarActions([BulkActionGroup::make([
                // Bahan unggah ke marketplace untuk produk yang dicentang (bisa dibagikan ke tim)
                BulkAction::make('downloadPhotos')->label('Unduh foto marketplace (ZIP)')->icon(Heroicon::OutlinedPhoto)
                    ->action(fn (Collection $records) => self::downloadPhotos($records))->deselectRecordsAfterCompletion(),
                BulkAction::make('downloadSpreadsheet')->label('Unduh Excel marketplace')->icon(Heroicon::OutlinedTableCells)
                    ->action(fn (Collection $records) => response()->download(
                        MarketplaceExport::spreadsheet($records->load(['category', 'brand', 'variants', 'media', 'links.channel'])),
                        'produk-marketplace-'.now()->format('Ymd-His').'.xlsx',
                    )->deleteFileAfterSend())->deselectRecordsAfterCompletion(),
                BulkAction::make('publish')->label('Terbitkan')->visible(ReviewWorkflow::canPublish())
                    ->action(fn (Collection $records) => $records->each->update(['is_published' => true]))->deselectRecordsAfterCompletion(),
                BulkAction::make('unpublish')->label('Sembunyikan')->visible(ReviewWorkflow::canPublish())
                    ->action(fn (Collection $records) => $records->each->update(['is_published' => false]))->deselectRecordsAfterCompletion(),
                BulkAction::make('enableGoogleMerchant')->label('Kirim ke Google')->icon(Heroicon::OutlinedShoppingBag)
                    ->visible(ReviewWorkflow::canPublish())
                    ->requiresConfirmation()
                    ->modalDescription('Produk terpilih dikirim ke Google Merchant bila lolos pemeriksaan (terbit, harga, stok, merek, foto, tombol beli). Hindari menambah banyak produk sekaligus saat akun sedang ditinjau Google.')
                    ->action(function (Collection $records): void {
                        $records->each->update(['google_merchant_enabled' => true]);
                        GoogleMerchantStatus::syncNowAndNotify();
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('disableGoogleMerchant')->label('Jangan kirim ke Google')->icon(Heroicon::OutlinedNoSymbol)
                    ->visible(ReviewWorkflow::canPublish())
                    ->requiresConfirmation()
                    ->modalDescription('Produk terpilih ditarik dari Google Merchant.')
                    ->action(function (Collection $records): void {
                        $records->each->update(['google_merchant_enabled' => false]);
                        GoogleMerchantStatus::syncNowAndNotify();
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('extendPriceValidity')->label('Perpanjang masa harga')->icon(Heroicon::OutlinedClock)
                    ->visible(ReviewWorkflow::canPublish())
                    ->modalHeading('Perpanjang masa berlaku harga')
                    ->modalDescription('Pastikan harga produk terpilih masih benar. Penanda "harga kedaluwarsa" ikut dibersihkan.')
                    ->schema([
                        DatePicker::make('price_valid_until')->label('Berlaku sampai')->required()->native(false)
                            ->minDate(now()->addDay())->default(now()->addMonths(3)),
                    ])
                    ->action(fn (Collection $records, array $data) => self::bulkUpdate($records, ['price_valid_until' => Carbon::parse($data['price_valid_until'])->endOfDay()], 'masa harga diperpanjang'))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('setCategory')->label('Ubah kategori')->icon(Heroicon::OutlinedSquares2x2)
                    ->visible(ReviewWorkflow::canPublish())
                    ->schema([Select::make('category_id')->label('Kategori baru')->options(fn () => Category::orderBy('name')->pluck('name', 'id'))->searchable()->required()])
                    ->action(fn (Collection $records, array $data) => self::bulkUpdate($records, ['category_id' => $data['category_id']], 'kategori diubah'))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('setBrand')->label('Ubah merek')->icon(Heroicon::OutlinedTag)
                    ->visible(ReviewWorkflow::canPublish())
                    ->schema([Select::make('brand_id')->label('Merek baru')->options(fn () => Brand::orderBy('name')->pluck('name', 'id'))->searchable()->required()])
                    ->action(fn (Collection $records, array $data) => self::bulkUpdate($records, ['brand_id' => $data['brand_id']], 'merek diubah'))
                    ->deselectRecordsAfterCompletion(),
                ...ArchiveActions::bulk(),
                ArchiveActions::archiveBulk()
                    ->before(fn (Collection $records) => AuditLog::record(request(), 'product.bulk_deleted', null, ['ids' => $records->modelKeys(), 'names' => $records->pluck('name')->all()])),
            ])]);
    }

    /**
     * Ubah banyak produk sekaligus lewat model (event saving tetap berjalan), dicatat di audit log.
     *
     * @param  Collection<int, Product>  $records
     * @param  array<string, mixed>  $attributes
     */
    private static function bulkUpdate(Collection $records, array $attributes, string $summary): void
    {
        $records->each->update($attributes);
        AuditLog::record(request(), 'product.bulk_updated', null, ['ids' => $records->modelKeys(), 'fields' => array_keys($attributes)]);

        Notification::make()->title($records->count().' produk: '.$summary)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }

    /**
     * Ringkasan status Google Merchant untuk form produk.
     *
     * @return array{heading: string, description: string, status: string}
     */
    /**
     * Isian harga per marketplace untuk perbandingan harga. Hanya marketplace yang tautannya ada (dan aktif)
     * di bagian "Tombol beli" yang tampil; yang termurah otomatis jadi harga utama di situs dan Google.
     */
    private static function channelPriceFieldset(string $linksPath): Fieldset
    {
        $linkedChannelIds = fn (Get $get): array => collect((array) $get($linksPath))
            ->filter(fn (array $link) => ($link['is_active'] ?? true) && filled($link['sales_channel_id'] ?? null))
            ->pluck('sales_channel_id')->map(fn ($id) => (int) $id)->all();

        $fields = SalesChannel::where('type', '!=', 'whatsapp')->orderBy('sort_order')->get()
            ->map(fn (SalesChannel $channel) => TextInput::make("channel_prices.{$channel->id}")->label($channel->name)
                ->numeric()->minValue(ProductRules::MIN_PRICE)->prefix('Rp')
                ->visible(fn (Get $get) => in_array($channel->id, $linkedChannelIds($get), true)))
            ->all();

        return Fieldset::make('Harga di marketplace (perbandingan)')
            ->columns(['default' => 2, 'lg' => 3])
            ->columnSpanFull()
            ->visible(fn (Get $get) => $linkedChannelIds($get) !== [])
            ->schema([
                ...$fields,
                Text::make('Isi harga produk ini di tiap marketplace. Harga termurah (termasuk Harga jual toko) otomatis jadi harga utama di situs dan Google Merchant. Kosongkan bila tidak ingin dibandingkan.')
                    ->color('gray')->columnSpanFull(),
            ]);
    }

    private static function merchantStatus(?Product $record): array
    {
        if (! $record) {
            return ['heading' => '', 'description' => '', 'status' => 'info'];
        }

        if (filled($record->google_merchant_error)) {
            return ['heading' => 'Ditolak Google', 'description' => (string) $record->google_merchant_error, 'status' => 'danger'];
        }

        $reasons = app(ProductInputMapper::class)->ineligibilityReasons($record);
        if ($reasons !== []) {
            return ['heading' => 'Belum dikirim ke Google', 'description' => implode(' · ', $reasons), 'status' => 'warning'];
        }

        if (! MerchantApiClient::isEnabled()) {
            return ['heading' => 'Siap dikirim', 'description' => 'Produk lolos pemeriksaan, tetapi sinkron Google Merchant sedang dimatikan di server.', 'status' => 'info'];
        }

        if ($record->google_merchant_synced_at && filled($record->google_merchant_offer_ids)) {
            return ['heading' => 'Terkirim ke Google', 'description' => 'Terakhir dikirim '.$record->google_merchant_synced_at->diffForHumans().'.', 'status' => 'success'];
        }

        return ['heading' => 'Menunggu dikirim', 'description' => 'Produk akan dikirim ke Google setelah disimpan.', 'status' => 'info'];
    }
}
