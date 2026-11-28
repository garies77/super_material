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
     * Ubah berkas di disk publik menjadi WebP di folder yang sama (nama sama, ekstensi .webp), hapus berkas asli,
     * lalu kembalikan path baru. Berkas yang tidak bisa diubah dikembalikan apa adanya.
     */
    public static function convert(string $path, int $maxSide = self::MAX_SIDE): string
    {
        $disk = Storage::disk(Media::DISK);
        $absolute = $disk->path($path);
        $info = @getimagesize($absolute);

        if (! $info || ! in_array($info['mime'] ?? '', self::CONVERTIBLE, true) || ! function_exists('imagewebp')
            || ! MarketplaceExport::ensureMemoryFor($info[0] * $info[1])) {
            return $path;
        }

        $source = @imagecreatefromstring((string) $disk->get($path));
        if (! $source instanceof GdImage) {
            return $path;
        }

        $scale = min(1, $maxSide / max($info[0], $info[1]));
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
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
            return $path;
        }

        $directory = dirname($path) === '.' ? '' : dirname($path).'/';
        $newPath = $directory.pathinfo($path, PATHINFO_FILENAME).'.webp';
        if ($newPath !== $path && $disk->exists($newPath)) {
            $newPath = $directory.pathinfo($path, PATHINFO_FILENAME).'-'.substr(md5($webp), 0, 6).'.webp';
        }

        $disk->put($newPath, $webp);
        if ($newPath !== $path) {
            $disk->delete($path);
        }

        return $newPath;
    }
}
