<?php

namespace App\Filament\Resources\Media\Pages;

use App\Filament\Resources\Media\MediaResource;
use App\Filament\Support\DescriptiveFileName;
use App\Filament\Support\LibraryFileUpload;
use App\Models\Media;
use App\Support\MediaLibrary;
use App\Support\MediaUsage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ManageMedia extends ManageRecords
{
    protected static string $resource = MediaResource::class;

    /** Mode pilih (untuk dioptimalkan ke WebP atau dihapus): klik kartu menandai gambar (bingkai merah) alih-alih membuka detail. */
    public bool $isSelectingMedia = false;

    /**
     * Diisi di browser (entangle tunda) saat kartu diklik; baru terkirim ke server bersama permintaan "Hapus terpilih".
     *
     * @var array<int, int|string>
     */
    public array $selectedMediaIds = [];

    /**
     * Tambahkan semua gambar yang tidak dipakai konten (seluruh pustaka, bukan hanya halaman ini) ke pilihan.
     * Grid tidak di-render ulang; hanya daftar ID yang dikirim balik ke browser.
     */
    public function selectAllUnusedMedia(): void
    {
        if (! $this->isSelectingMedia || ! MediaResource::canSelectMediaToDelete()) {
            return;
        }

        // Kontributor/Penulis: hanya unggahannya sendiri
        $unused = Media::whereNotIn('id', MediaUsage::usedIds())
            ->unless(MediaResource::canDeleteMedia(), fn ($query) => $query->where('uploaded_by', auth()->id()))
            ->pluck('id')->all();
        $this->selectedMediaIds = array_values(array_unique([...array_map('intval', $this->selectedMediaIds), ...$unused]));

        Notification::make()->title(count($unused).' gambar yang belum dipakai ditambahkan ke pilihan')->success()->send();
        $this->skipRender();
    }

    /** Skrip & bilah penghitung mode pilih; tanpa request ke server per klik kartu. */
    public function getFooter(): ?View
    {
        return view('filament.media.select-mode');
    }

    /** Batas gambar per sekali jalan agar tidak melewati batas waktu server; sisanya bisa dijalankan lagi. */
    private const WEBP_BATCH = 40;

    protected function getHeaderActions(): array
    {
        return [
            // Optimasi massal opsional; unggahan baru tidak diubah otomatis
            Action::make('optimizeAllWebp')
                ->label('Optimalkan ke WebP')->icon(Heroicon::OutlinedSparkles)->color('gray')
                // Disembunyikan dalam mode pilih agar tidak tertukar dengan "Optimalkan terpilih"
                ->visible(fn () => ! $this->isSelectingMedia && MediaResource::canDeleteMedia() && MediaLibrary::webpCandidates()->exists())
                ->requiresConfirmation()->modalIcon(Heroicon::OutlinedSparkles)
                ->modalHeading('Optimalkan gambar ke WebP?')
                ->modalDescription(function (): string {
                    $count = MediaLibrary::webpCandidates()->count();
                    $megabytes = number_format(MediaLibrary::webpCandidates()->sum('size') / 1048576, 1, ',', '.');

                    return "{$count} gambar (JPG/PNG atau WebP yang masih berat, total {$megabytes} MB) bisa diubah ke WebP maks. 1200 px, ±60–120 KB. "
                        .'Semua konten yang memakainya ikut diperbarui; alamat lama gambar-gambar itu tidak berlaku lagi. '
                        .'Maksimal '.self::WEBP_BATCH.' gambar per sekali jalan.';
                })
                ->modalSubmitActionLabel('Optimalkan sekarang')
                ->action(function (): void {
                    @set_time_limit(300);
                    [$done, $before, $after] = [0, 0, 0];

                    foreach (MediaLibrary::webpCandidates()->orderByDesc('size')->limit(self::WEBP_BATCH)->get() as $media) {
                        $size = (int) $media->size;
                        if ($result = MediaLibrary::optimizeToWebp($media)) {
                            [$done, $before, $after] = [$done + 1, $before + $size, $after + (int) $result->size];
                        }
                    }

                    $left = MediaLibrary::webpCandidates()->count();
                    Notification::make()->success()->title("{$done} gambar dioptimalkan ke WebP")
                        ->body('Hemat '.number_format(($before - $after) / 1048576, 1, ',', '.').' MB.'.($left ? " {$left} gambar belum bisa/tersisa; jalankan lagi bila masih ada." : ''))
                        ->send();
                }),
            Action::make('deleteSelected')
                ->label('Hapus terpilih')
                ->icon(Heroicon::OutlinedTrash)->color('danger')
                ->visible(fn () => $this->isSelectingMedia && MediaResource::canSelectMediaToDelete())
                ->requiresConfirmation()
                ->modalHeading(fn () => 'Hapus '.count($this->selectedMediaIds).' gambar terpilih?')
                ->modalDescription('Berkas dihapus permanen dari server. Gambar yang masih dipakai konten otomatis dilewati.')
                ->action(function (): void {
                    $ids = array_values(array_filter(array_map('intval', $this->selectedMediaIds)));

                    if ($ids === []) {
                        Notification::make()->title('Belum ada gambar yang dipilih')->body('Klik gambar yang ingin dihapus dulu.')->warning()->send();

                        return;
                    }

                    $result = MediaResource::deleteUnused(Media::whereKey($ids)->get());

                    Notification::make()->title($result['deleted'].' gambar dihapus')
                        ->body(collect([
                            $result['kept'] ? $result['kept'].' gambar dilewati karena masih dipakai konten.' : null,
                            $result['notOwned'] ? $result['notOwned'].' gambar dilewati karena bukan unggahan Anda.' : null,
                        ])->filter()->implode(' ') ?: null)
                        ->success()->send();

                    $this->isSelectingMedia = false;
                    $this->selectedMediaIds = [];
                }),

            // Gambar terpilih: hanya yang masih berat (webpCandidates) dan boleh diubah pengguna ini; sisa di atas batas tetap terpilih
            Action::make('optimizeSelected')
                ->label('Optimalkan terpilih')
                ->icon(Heroicon::OutlinedSparkles)->color('gray')
                ->visible(fn () => $this->isSelectingMedia && MediaResource::canSelectMediaToDelete())
                ->requiresConfirmation()->modalIcon(Heroicon::OutlinedSparkles)
                ->modalHeading(fn () => 'Optimalkan '.count($this->selectedMediaIds).' gambar terpilih ke WebP?')
                ->modalDescription('Diubah ke WebP maks. 1200 px, ±60–120 KB; konten yang memakainya ikut diperbarui dan alamat lamanya tidak berlaku lagi. '
                    .'Gambar yang sudah ringan, SVG, atau bukan unggahan Anda dilewati. Maksimal '.self::WEBP_BATCH.' gambar per sekali jalan.')
                ->modalSubmitActionLabel('Optimalkan sekarang')
                ->action(function (): void {
                    $ids = array_values(array_filter(array_map('intval', $this->selectedMediaIds)));

                    if ($ids === []) {
                        Notification::make()->title('Belum ada gambar yang dipilih')->body('Klik gambar yang ingin dioptimalkan dulu.')->warning()->send();

                        return;
                    }

                    @set_time_limit(300);
                    $candidates = MediaLibrary::webpCandidates()->whereKey($ids)->orderByDesc('size')->get()
                        ->filter(fn (Media $media) => MediaResource::canEditMedia($media))->values();
                    $batch = $candidates->take(self::WEBP_BATCH);
                    $remaining = $candidates->slice(self::WEBP_BATCH)->values();
                    [$done, $before, $after] = [0, 0, 0];

                    foreach ($batch as $media) {
                        $size = (int) $media->size;
                        if ($result = MediaLibrary::optimizeToWebp($media)) {
                            [$done, $before, $after] = [$done + 1, $before + $size, $after + (int) $result->size];
                        }
                    }

                    $skipped = count($ids) - $candidates->count();
                    $failed = $batch->count() - $done;
                    Notification::make()->success()->title("{$done} gambar dioptimalkan ke WebP")
                        ->body(collect([
                            $done ? 'Hemat '.number_format(($before - $after) / 1048576, 1, ',', '.').' MB.' : null,
                            $skipped ? "{$skipped} gambar dilewati karena sudah ringan, SVG, atau bukan unggahan Anda." : null,
                            $failed ? "{$failed} gambar tidak bisa diproses server." : null,
                            $remaining->isNotEmpty() ? $remaining->count().' gambar terpilih belum diproses; klik "Optimalkan terpilih" lagi.' : null,
                        ])->filter()->implode(' ') ?: null)
                        ->send();

                    $this->selectedMediaIds = $remaining->modelKeys();
                    $this->isSelectingMedia = $remaining->isNotEmpty();
                }),

            Action::make('select')
                ->label(fn () => $this->isSelectingMedia ? 'Batal' : 'Pilih gambar')
                ->icon(fn () => $this->isSelectingMedia ? Heroicon::OutlinedXMark : Heroicon::OutlinedCursorArrowRipple)
                ->color('gray')
                ->visible(fn () => MediaResource::canSelectMediaToDelete())
                ->action(function (): void {
                    $this->isSelectingMedia = ! $this->isSelectingMedia;
                    $this->selectedMediaIds = [];
                }),

            // Berkas disimpan & didaftarkan oleh penyimpan global FileUpload (MediaLibrary::storeFileUpload)
            Action::make('upload')->label('Unggah gambar')->icon(Heroicon::OutlinedArrowUpTray)
                ->visible(fn () => ! $this->isSelectingMedia)
                ->modalHeading('Unggah ke Pustaka Media')
                ->modalSubmitActionLabel('Simpan ke pustaka')
                ->schema([
                    LibraryFileUpload::make('files')->label('Gambar')->multiple()->required()
                        ->image()->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'])->maxSize(4096)->maxFiles(50)
                        ->disk('public')->directory('media')->visibility('public')
                        ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file) => DescriptiveFileName::for(
                            $file, pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 'media'
                        ))
                        ->helperText('JPG, PNG, WebP, atau SVG, maks. 4 MB per berkas. Beri nama berkas yang deskriptif (mis. semen-gresik-40kg.jpg) agar mudah dicari. Gambar yang isinya sama persis dengan gambar di pustaka tidak disimpan dua kali.'),
                ])
                ->action(function (array $data): void {
                    Notification::make()->title(count($data['files'] ?? []).' gambar tersedia di pustaka')->success()->send();
                }),
        ];
    }

    public function getSubheading(): ?string
    {
        return $this->isSelectingMedia
            ? 'Mode pilih: klik gambar (bingkai merah), lalu klik "Optimalkan terpilih" untuk mengubahnya ke WebP atau "Hapus terpilih". Gambar yang masih dipakai konten tidak akan terhapus.'
            : null;
    }
}
