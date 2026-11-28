<?php

namespace App\Filament\Resources\Media;

use App\Filament\Resources\Media\Pages\ManageMedia;
use App\Filament\Support\FocalPointPicker;
use App\Filament\Support\ImagePreset;
use App\Filament\Support\LibraryFileUpload;
use App\Models\AuditLog;
use App\Models\Media;
use App\Support\ImageDerivatives;
use App\Support\MediaLibrary;
use App\Support\MediaUsage;
use App\Support\WebpOptimizer;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Pustaka Media: semua gambar di disk publik yang bisa dipakai ulang lewat tombol "Pilih dari Media".
 * Hapus hanya untuk Admin/Editor dan ditolak bila berkas masih dipakai konten (MediaUsage).
 */
class MediaResource extends Resource
{
    protected static ?string $model = Media::class;

    protected static ?string $modelLabel = 'Media';

    protected static ?string $pluralModelLabel = 'Pustaka Media';

    protected static ?string $navigationLabel = 'Media';

    protected static ?string $slug = 'media';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|\UnitEnum|null $navigationGroup = 'Konten';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_active;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            // Nama berkas sebenarnya di server (bagus untuk SEO gambar); diganti lewat MediaLibrary::rename saat disimpan
            TextInput::make('file_name')->label('Nama berkas')->required()->maxLength(80)
                ->suffix(fn (?Media $record) => $record ? '.'.pathinfo($record->path, PATHINFO_EXTENSION) : null)
                ->helperText('Contoh: semen-tiga-roda-50-kg. Huruf kecil dan tanda hubung dipakai otomatis. Semua konten yang memakai gambar ini ikut diperbarui; tautan lama ke gambar ini tidak berlaku lagi.'),
            TextInput::make('alt_text')->label('Teks alternatif')->maxLength(255)
                ->helperText('Deskripsi isi gambar untuk pembaca layar & SEO. Juga bisa dicari di pustaka.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Mode pilih untuk Kontributor/Penulis: hanya gambar unggahannya sendiri yang tampil, jadi semua kartu boleh dipilih
            ->modifyQueryUsing(fn (Builder $query, HasTable $livewire) => self::isSelecting($livewire) && ! self::canDeleteMedia()
                ? $query->where('uploaded_by', auth()->id())
                : $query)
            ->columns([
                Stack::make([
                    // data-media-id dibaca skrip mode pilih (filament/media/select-mode) untuk menandai kartu di browser
                    ImageColumn::make('thumbnail')->state(fn (Media $record) => $record->thumbnailUrl())
                        ->extraAttributes(fn (Media $record) => ['data-media-id' => $record->getKey()])
                        ->imageHeight(150)->extraImgAttributes(['loading' => 'lazy', 'class' => 'sm-media-thumb']),
                    TextColumn::make('name')->label('Nama')->weight('medium')->limit(40)
                        ->searchable(['name', 'path', 'alt_text']),
                    TextColumn::make('folder')->badge()->color('gray')->formatStateUsing(fn (Media $record) => $record->folderLabel()),
                    TextColumn::make('details')->color('gray')->size('xs')
                        ->state(fn (Media $record) => collect([$record->ratioLabel(), $record->dimensionsLabel(), $record->sizeLabel()])->filter()->implode(' · ')),
                ])->space(2),
            ])
            ->contentGrid(['md' => 2, 'lg' => 3, 'xl' => 4])
            ->emptyStateIcon('heroicon-o-photo')
            ->emptyStateHeading('Pustaka media masih kosong')
            ->emptyStateDescription('Unggah gambar lewat tombol Unggah gambar, atau daftarkan gambar lama dengan perintah php artisan media:sync.')
            ->defaultSort('id', 'desc')
            ->paginated([24, 48, 96])
            ->filters([
                SelectFilter::make('folder')->label('Folder')
                    ->options(fn () => Media::query()->distinct()->orderBy('folder')->pluck('folder')
                        ->mapWithKeys(fn (string $folder) => [$folder => Media::FOLDERS[$folder] ?? $folder])),
                SelectFilter::make('usage')->label('Pemakaian')
                    ->options(['unused' => 'Belum dipakai', 'used' => 'Dipakai konten'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'unused' => $query->whereNotIn('id', MediaUsage::usedIds()),
                        'used' => $query->whereIn('id', MediaUsage::usedIds()),
                        default => $query,
                    }),
                SelectFilter::make('ratio')->label('Rasio')
                    ->options(array_combine(array_keys(Media::RATIOS), array_keys(Media::RATIOS)))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) && isset(Media::RATIOS[$data['value']])
                        ? $query->withRatio(Media::RATIOS[$data['value']])
                        : $query),
            ])
            // Klik kartu = Detail. Dalam mode pilih (ManageMedia) klik kartu ditangani di browser tanpa request ke server,
            // jadi kartu tidak memanggil aksi apa pun
            ->recordAction(fn (HasTable $livewire) => self::isSelecting($livewire) ? null : 'detail')
            // sm-media-card: tombol ⋮ di pojok kanan atas kartu (theme.css), bukan baris sendiri di bawah
            ->recordClasses(fn (HasTable $livewire) => ['sm-media-card', 'sm-media-card-selectable' => self::isSelecting($livewire)])
            ->recordActions([
                // Aksi lain di menu ⋮ agar kartu sempit tidak penuh tombol
                ActionGroup::make([
                    Action::make('detail')->label('Detail')->icon(Heroicon::OutlinedEye)
                        ->modalHeading(fn (Media $record) => $record->name)
                        ->modalWidth(Width::ThreeExtraLarge)
                        ->modalContent(fn (Media $record) => view('filament.media.detail', [
                            'media' => $record,
                            'usages' => MediaUsage::for($record),
                        ]))
                        ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                    EditAction::make()->label('Ganti nama & teks alt')->visible(fn (Media $record) => self::canEditMedia($record))
                        ->modalHeading('Ganti nama & teks alt')
                        ->mutateRecordDataUsing(fn (array $data, Media $record): array => [
                            ...$data,
                            'file_name' => preg_replace('/-\d+$/', '', pathinfo($record->path, PATHINFO_FILENAME)),
                        ])
                        ->using(function (Media $record, array $data): Media {
                            $record->update(['alt_text' => $data['alt_text'] ?? null]);

                            return MediaLibrary::rename($record, (string) $data['file_name']);
                        }),
                    Action::make('focus')->label('Titik fokus')->icon(Heroicon::OutlinedViewfinderCircle)
                        ->visible(fn (Media $record) => $record->isCroppable() && self::canEditMedia($record))
                        ->modalHeading('Tandai bagian penting gambar')
                        ->modalDescription('Klik bagian yang harus selalu terlihat (mis. produknya). Potongan otomatis ke rasio section akan berpusat di titik ini. Potongan yang sudah dipakai konten tidak berubah.')
                        ->modalWidth(Width::ThreeExtraLarge)
                        ->modalSubmitActionLabel('Simpan titik fokus')
                        ->fillForm(fn (Media $record) => ['focal' => ['x' => $record->focal_x, 'y' => $record->focal_y]])
                        ->schema([
                            FocalPointPicker::make('focal')->hiddenLabel()
                                ->image(fn (Media $record) => ImageDerivatives::resized($record->url(), 900)),
                        ])
                        ->action(function (Media $record, array $data): void {
                            $point = fn (string $axis) => max(0, min(100, (int) ($data['focal'][$axis] ?? 50)));
                            $record->update(['focal_x' => $point('x'), 'focal_y' => $point('y')]);

                            Notification::make()->title('Titik fokus disimpan')->success()->send();
                        }),
                    // Potong manual dengan editor gambar Filament (Cropper.js): pengguna melihat & menggeser area potong sendiri.
                    // Hasil editor diunggah sebagai berkas baru dan didaftarkan sebagai media baru; gambar asli tidak berubah.
                    Action::make('crop')->label('Potong')->icon(Heroicon::OutlinedScissors)
                        ->visible(fn (Media $record) => $record->isCroppable())
                        ->modalHeading('Potong gambar')
                        ->modalDescription('Klik ikon pensil pada gambar untuk membuka editor. Pilih rasio section, geser dan perbesar area potong, lalu klik Simpan di editor dan "Simpan potongan" di bawah. Hasilnya disimpan sebagai gambar baru; gambar asli tidak berubah.')
                        ->modalWidth(Width::FourExtraLarge)
                        ->modalSubmitActionLabel('Simpan potongan')
                        ->fillForm(fn (Media $record) => ['image' => $record->path])
                        ->schema(fn (Media $record) => [
                            LibraryFileUpload::make('image')->hiddenLabel()->required()
                                ->image()->disk(Media::DISK)->directory(MediaLibrary::folderFor($record->path))->visibility('public')
                                ->imageEditor()->imageEditorMode(1)->imageEditorAspectRatioOptions(self::cropRatios())
                                ->imageEditorEmptyFillColor('#ffffff')
                                // Jangan deletable(false): editor menyimpan dengan menghapus gambar lama dari field lalu menambah hasil potong.
                                // Gambar asli di disk tidak ikut terhapus (tidak ada deleteUploadedFileUsing).
                                ->maxFiles(1)
                                ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file) => self::croppedFileName($record, $file))
                                ->helperText(self::cropRatioHelp()),
                        ])
                        ->action(function (Media $record, array $data): void {
                            $path = is_array($data['image']) ? Arr::first($data['image']) : $data['image'];

                            if (! is_string($path) || $path === $record->path) {
                                Notification::make()->title('Gambar belum dipotong')
                                    ->body('Klik ikon pensil pada gambar, atur area potong, lalu klik Simpan di editor sebelum menyimpan potongan.')
                                    ->warning()->send();

                                return;
                            }

                            $crop = MediaLibrary::register($path, basename($path));
                            $crop?->update(['alt_text' => $record->alt_text]);
                            AuditLog::record(request(), 'media.cropped', $record, ['from' => $record->path, 'to' => $path]);

                            Notification::make()->title($crop ? "Potongan disimpan: {$crop->name}" : 'Potongan gagal disimpan')
                                ->body($crop ? $crop->dimensionsLabel().' · siap dipilih dari Pustaka Media.' : null)
                                ->{$crop ? 'success' : 'danger'}()->send();
                        }),
                    // Opsional per gambar: unggahan tidak diubah otomatis (lihat MediaLibrary::optimizeToWebp)
                    Action::make('optimizeWebp')->label('Optimalkan ke WebP')->icon(Heroicon::OutlinedSparkles)
                        ->visible(fn (Media $record) => self::canEditMedia($record)
                            && WebpOptimizer::isRecommended((string) $record->mime_type, (int) $record->size, [(int) $record->width, (int) $record->height]))
                        ->requiresConfirmation()->modalIcon(Heroicon::OutlinedSparkles)->modalHeading('Optimalkan ke WebP?')
                        ->modalDescription(fn (Media $record) => 'Sekarang '.$record->dimensionsLabel().' · '.number_format($record->size / 1024, 0, ',', '.')
                            .' KB. Diubah ke WebP maks. 1200 px, ±60–120 KB, foto tidak diperbesar. Dipakai di '.count(MediaUsage::for($record))
                            .' tempat; semuanya ikut diperbarui. Alamat lama gambar ini tidak berlaku lagi.')
                        ->modalSubmitActionLabel('Optimalkan')
                        ->action(function (Media $record): void {
                            $before = (int) $record->size;
                            $result = MediaLibrary::optimizeToWebp($record);

                            $result
                                ? Notification::make()->success()->title('Gambar dioptimalkan ke WebP')
                                    ->body($result->dimensionsLabel().' · '.number_format($result->size / 1024, 0, ',', '.').' KB (sebelumnya '.number_format($before / 1024, 0, ',', '.').' KB)')->send()
                                : Notification::make()->warning()->title('Gambar ini tidak bisa dioptimalkan')
                                    ->body('Formatnya tidak didukung (mis. WebP animasi) atau terlalu besar untuk diproses server.')->send();
                        }),
                    Action::make('replace')->label('Ganti di semua tempat')->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn () => self::canDeleteMedia())
                        ->modalHeading('Ganti gambar ini di semua konten')
                        ->modalDescription(fn (Media $record) => 'Dipakai di '.count(MediaUsage::for($record)).' tempat. Semua tempat itu akan memakai gambar pengganti; gambar ini tetap ada di pustaka.')
                        ->modalSubmitActionLabel('Ganti sekarang')
                        ->schema(fn (Media $record) => [
                            Select::make('replacement')->label('Gambar pengganti')->required()->searchable()
                                ->getSearchResultsUsing(fn (string $search) => Media::query()->whereKeyNot($record->getKey())
                                    ->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('path', 'like', "%{$search}%"))
                                    ->latest('id')->limit(30)->get()->mapWithKeys(fn (Media $media) => [$media->getKey() => self::optionLabel($media)]))
                                ->getOptionLabelUsing(fn ($value) => ($media = Media::find($value)) ? self::optionLabel($media) : null)
                                ->helperText('Ketik nama berkas. Unggah dulu lewat "Unggah gambar" bila belum ada di pustaka.'),
                            Toggle::make('match_ratio')->label('Potong pengganti ke rasio gambar ini ('.($record->ratioLabel() ?? $record->dimensionsLabel()).')')
                                ->default(true)->visible($record->isCroppable())
                                ->helperText('Disarankan: tata letak konten tidak berubah. Potongan berpusat di titik fokus gambar pengganti.'),
                        ])
                        ->action(function (Media $record, array $data): void {
                            $replacement = Media::findOrFail($data['replacement']);
                            if (($data['match_ratio'] ?? false) && $record->isCroppable() && ! $replacement->matchesRatio($record->width / $record->height)) {
                                $replacement = MediaLibrary::cropToRatio($replacement, $record->width / $record->height);
                            }

                            $count = MediaUsage::replace($record, $replacement);
                            AuditLog::record(request(), 'media.replaced', $record, ['from' => $record->path, 'to' => $replacement->path, 'updated' => $count]);

                            Notification::make()->title($count ? "Gambar diganti di {$count} konten" : 'Gambar ini tidak dipakai konten mana pun')
                                ->body($count ? 'Gambar lama tidak lagi dipakai dan bisa dihapus lewat filter "Belum dipakai".' : null)
                                ->success()->send();
                        }),
                    // Hapus aman: ditolak bila gambar masih dipakai, dengan daftar lokasinya
                    Action::make('delete')->label('Hapus')->icon(Heroicon::OutlinedTrash)->color('danger')
                        ->visible(fn (Media $record) => self::canDeleteMediaRecord($record))
                        ->requiresConfirmation()
                        ->modalHeading('Hapus gambar dari pustaka?')
                        ->modalDescription('Berkas dihapus permanen dari server. Gambar yang masih dipakai konten tidak bisa dihapus.')
                        ->action(function (Media $record): void {
                            abort_unless(self::canDeleteMediaRecord($record), 403);

                            if ($usages = MediaUsage::for($record)) {
                                Notification::make()->title('Gambar masih dipakai, tidak dihapus')->danger()->persistent()
                                    ->body('Dipakai di: '.collect($usages)->map(fn (array $usage) => "{$usage['type']} \"{$usage['title']}\"")->take(5)->implode(', ')
                                        .(count($usages) > 5 ? ', dan '.(count($usages) - 5).' lainnya' : '').'. Ganti gambarnya di konten tersebut dulu.')
                                    ->send();

                                return;
                            }

                            MediaLibrary::delete($record);
                            Notification::make()->title('Gambar dihapus')->success()->send();
                        }),
                ])->tooltip('Aksi')->iconButton()
                    ->visible(fn (HasTable $livewire) => ! self::isSelecting($livewire)),
            ]);
    }

    /**
     * Rasio pilihan di editor potong: bebas + setiap rasio tetap dari preset section (config/media.php).
     *
     * @return array<int, string|null>
     */
    private static function cropRatios(): array
    {
        return collect(config('media.presets'))
            ->filter(fn (array $preset) => ImagePreset::singleRatio($preset) !== null)
            ->pluck('ratio')->unique()->prepend(null)->values()->all();
    }

    /** Rasio di editor tampil sebagai angka (mis. 16:9); teks ini memetakannya ke section. */
    private static function cropRatioHelp(): string
    {
        return 'Rasio section: '.collect(config('media.presets'))
            ->filter(fn (array $preset) => ImagePreset::singleRatio($preset) !== null)
            ->groupBy('ratio')
            ->map(fn ($presets, string $ratio) => $ratio.' = '.$presets->pluck('label')->implode(', '))
            ->implode(' · ').'.';
    }

    /** Nama berkas potongan: nama asli + "-potong-" + ukuran hasil, tidak menimpa berkas lain. */
    private static function croppedFileName(Media $record, TemporaryUploadedFile $file): string
    {
        [$width, $height] = @getimagesize($file->getRealPath()) ?: [0, 0];
        $extension = strtolower($file->guessExtension() ?: pathinfo($record->path, PATHINFO_EXTENSION) ?: 'jpg');
        $base = Str::limit(Str::slug(pathinfo($record->path, PATHINFO_FILENAME)), 80, '').'-potong-'.$width.'x'.$height;
        $folder = MediaLibrary::folderFor($record->path);
        $disk = Storage::disk(Media::DISK);

        $name = "{$base}.{$extension}";
        for ($n = 2; $disk->exists("{$folder}/{$name}"); $n++) {
            $name = "{$base}-{$n}.{$extension}";
        }

        return $name;
    }

    private static function optionLabel(Media $media): string
    {
        return collect([$media->name, $media->ratioLabel(), $media->dimensionsLabel()])->filter()->implode(' · ');
    }

    private static function isSelecting(HasTable $livewire): bool
    {
        return $livewire instanceof ManageMedia && $livewire->isSelectingMedia;
    }

    /**
     * Hapus gambar yang tidak dipakai konten mana pun dan boleh dihapus pengguna ini;
     * yang masih dipakai, atau milik pengguna lain (bagi Kontributor/Penulis), dilewati.
     *
     * @param  Collection<int, Media>  $media
     * @return array{deleted: int, kept: int, notOwned: int}
     */
    public static function deleteUnused(Collection $media): array
    {
        [$allowed, $notOwned] = $media->partition(fn (Media $item) => self::canDeleteMediaRecord($item));
        $used = MediaUsage::usedIds();
        [$kept, $deletable] = $allowed->partition(fn (Media $item) => $used->contains($item->id));
        $deletable->each(fn (Media $item) => MediaLibrary::delete($item));

        return ['deleted' => $deletable->count(), 'kept' => $kept->count(), 'notOwned' => $notOwned->count()];
    }

    /** Hapus gambar siapa pun (permanen, berdampak ke seluruh situs): hanya Admin & Editor. */
    public static function canDeleteMedia(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'editor'], true);
    }

    /**
     * Admin/Editor: semua gambar. Kontributor/Penulis: hanya gambar unggahannya sendiri, mis. untuk membereskan
     * salah unggah tanpa menunggu Admin. Gambar yang masih dipakai konten tetap ditolak saat dihapus.
     */
    public static function canDeleteMediaRecord(Media $media): bool
    {
        return self::canDeleteMedia() || ($media->uploaded_by !== null && (int) $media->uploaded_by === auth()->id());
    }

    /** Tombol mode pilih: tampil bila pengguna bisa menghapus gambar siapa pun, atau punya unggahan sendiri. */
    public static function canSelectMediaToDelete(): bool
    {
        return self::canDeleteMedia() || Media::where('uploaded_by', auth()->id())->exists();
    }

    /** Info & titik fokus: Admin/Editor semua gambar, Kontributor/Penulis hanya gambar unggahannya sendiri. */
    public static function canEditMedia(Media $media): bool
    {
        return self::canDeleteMedia() || (int) $media->uploaded_by === auth()->id();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canEditMedia($record);
    }

    public static function getPages(): array
    {
        return ['index' => ManageMedia::route('/')];
    }
}
