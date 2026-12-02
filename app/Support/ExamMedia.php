<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

class ExamMedia
{
    public static function optimizedPath(string $path): string
    {
        return 'optimized/v2/'.sha1($path).'.webp';
    }

    public static function displayPath(?string $path): ?string
    {
        if (! $path || ! preg_match('~\A[a-zA-Z0-9_/-]+\.(png|jpe?g)\z~i', $path)) return $path;
        $disk = Storage::disk('public');
        $optimized = self::optimizedPath($path);
        return $disk->exists($optimized) ? $optimized : $path;
    }

    public static function optimize(string $path, bool $force = false): bool
    {
        if (! function_exists('imagewebp') || ! preg_match('~\A[a-zA-Z0-9_/-]+\.(png|jpe?g)\z~i', $path)) return false;
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) return false;
        $optimized = self::optimizedPath($path);
        if (! $force && $disk->exists($optimized)) return true;
        $source = $disk->get($path);
        $size = @getimagesizefromstring($source);
        if (! $size || $size[0] * $size[1] > 16000000) return false;
        $image = @imagecreatefromstring($source);
        if (! $image) return false;
        try {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            if (function_exists('imagecropauto')) {
                $trimmed = imagecropauto($image, IMG_CROP_WHITE);
                if ($trimmed !== false) { imagedestroy($image); $image = $trimmed; }
            }
            ob_start();
            try { imagewebp($image, null, 90); $bytes = ob_get_contents(); }
            finally { ob_end_clean(); }
            if (! $bytes || strlen($bytes) >= strlen($source)) return false;
            return $disk->put($optimized, $bytes);
        } finally { imagedestroy($image); }
    }
}
