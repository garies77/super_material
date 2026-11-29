<?php

namespace App\Support;

use App\Models\Media;
use App\Support\Catalog\MarketplaceExport;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Ubah gambar unggahan menjadi WebP ringan untuk situs: sisi terpanjang maksimal 1200 px (atau lebar preset
 * section bila lebih besar), tidak pernah diperbesar, transparansi dipertahankan, dan kualitas diturunkan
 * bertahap sampai ±120 KB tanpa melewati batas bawah agar foto tidak pecah.
 */
class WebpOptimizer
{
    /** Sisi terpanjang yang disarankan untuk foto situs (800–1200 px). */
    public const MAX_SIDE = 1200;

    /** Target ukuran berkas (60–120 KB). */
    public const TARGET_BYTES = 120 * 1024;

    /** Kualitas yang dicoba berurutan; berhenti di kualitas pertama yang ≤ target. */
    private const QUALITIES = [82, 76, 70, 64, 58];

    /** Jenis yang diubah; SVG, GIF (bisa animasi), dan lainnya dibiarkan. */
    public const CONVERTIBLE = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Apakah gambar ini sebaiknya dioptimalkan: bukan WebP, lebih lebar dari batas, atau lebih besar dari target.
     *
     * @param  array{0: int, 1: int}|null  $dimensions
     */
    public static function isRecommended(string $mime, int $bytes, ?array $dimensions, int $maxSide = self::MAX_SIDE): bool
    {
        if (! in_array($mime, self::CONVERTIBLE, true)) {
            return false;
        }

        return $mime !== 'image/webp' || $bytes > self::TARGET_BYTES || max($dimensions ?? [0, 0]) > $maxSide;
    }

    /**
     * Tulis salinan WebP dari berkas di disk publik ke folder yang sama dan kembalikan path barunya. Berkas asli TIDAK
     * dihapus: pemanggil yang menghapusnya setelah semua konten berhasil memakai path baru. Null bila berkas tidak
     * bisa diubah (bukan JPG/PNG/WebP, WebP animasi, atau terlalu besar untuk memori server).
     */
    public static function convert(string $path, int $maxSide = self::MAX_SIDE): ?string
    {
        $disk = Storage::disk(Media::DISK);
        $absolute = $disk->path($path);
        $info = @getimagesize($absolute);

        // ×2: memutar foto (EXIF) membuat salinan sementara seukuran foto asli
        if (! $info || ! in_array($info['mime'] ?? '', self::CONVERTIBLE, true) || ! function_exists('imagewebp')
            || ! MarketplaceExport::ensureMemoryFor($info[0] * $info[1] * 2)) {
            return null;
        }

        $source = @imagecreatefromstring((string) $disk->get($path));
        if (! $source instanceof GdImage) {
            return null;
        }

        if ($info['mime'] === 'image/jpeg') {
            $source = self::applyExifOrientation($source, $absolute);
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, $maxSide / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        unset($source);

        $webp = '';
        foreach (self::QUALITIES as $quality) {
            ob_start();
            imagewebp($canvas, null, $quality);
            $webp = (string) ob_get_clean();

            if (strlen($webp) <= self::TARGET_BYTES) {
                break;
            }
        }

        if ($webp === '') {
            return null;
        }

        // Nama sama berekstensi .webp; bila sudah terpakai (termasuk berkas WebP asal), beri akhiran unik
        $directory = dirname($path) === '.' ? '' : dirname($path).'/';
        $newPath = $directory.pathinfo($path, PATHINFO_FILENAME).'.webp';
        if ($disk->exists($newPath)) {
            $newPath = $directory.pathinfo($path, PATHINFO_FILENAME).'-'.substr(md5($webp), 0, 6).'.webp';
        }

        $disk->put($newPath, $webp);

        return $newPath;
    }

    /**
     * Foto HP disimpan miring dengan penanda EXIF "putar"; browser membacanya, GD tidak, dan WebP hasil tidak
     * membawa penanda itu. Putar/balik piksel sesuai penanda agar foto tetap tegak.
     */
    private static function applyExifOrientation(GdImage $image, string $absolutePath): GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($absolutePath)['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif (in_array($orientation, [4, 5], true)) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 6, 7 => -90,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
