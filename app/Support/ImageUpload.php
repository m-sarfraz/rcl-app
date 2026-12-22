<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores uploaded pictures safely: the file is decoded and re-drawn with GD,
 * so whatever was hidden in it (scripts, polyglots, EXIF location data) is
 * dropped, then saved as WebP under a random name. Huge photos from phones
 * are scaled down on the way.
 */
final class ImageUpload
{
    public const MAX_KB = 6144;           // 6 MB — phone photos
    public const MAX_PIXELS = 40_000_000; // refuses decompression bombs before decoding

    /** Validation rules for an optional picture field. */
    public static function rules(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_KB];
    }

    public static function store(UploadedFile $file, string $dir, int $maxSide = 1600, string $field = 'image'): string
    {
        $info = @getimagesize($file->getRealPath());

        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages([$field => __('api.image_invalid')]);
        }

        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file->getRealPath()),
            IMAGETYPE_PNG  => @imagecreatefrompng($file->getRealPath()),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file->getRealPath()),
        };

        if (! $src) {
            throw ValidationException::withMessages([$field => __('api.image_invalid')]);
        }

        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1, $maxSide / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];

        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagewebp($out, null, 82);
        $bytes = ob_get_clean();

        imagedestroy($src);
        imagedestroy($out);

        $path = trim($dir, '/').'/'.Str::random(32).'.webp';
        Storage::disk('public')->put($path, $bytes);

        return $path;
    }

    public static function delete(?string $path): void
    {
        if ($path && ! Str::startsWith($path, ['http://', 'https://'])) {
            Storage::disk('public')->delete($path);
        }
    }
}
