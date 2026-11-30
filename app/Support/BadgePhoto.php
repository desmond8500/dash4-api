<?php

namespace App\Support;

use App\Models\BadgeHolder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Photo d'identité d'un porteur de badge : redressée (EXIF), recadrée au centre au format 3:4 et réduite
 * à 600 × 800 px, en JPEG. Sans GD sur l'hébergement, le fichier est gardé tel quel.
 */
final class BadgePhoto
{
    public const WIDTH = 600;

    public const HEIGHT = 800;

    public static function store(BadgeHolder $holder, UploadedFile $file): void
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $cropped = self::crop($bytes);
        $path = 'badges/photos/'.$holder->id.'-'.bin2hex(random_bytes(6)).($cropped ? '.jpg' : '.'.($file->extension() ?: 'jpg'));
        Storage::disk('public')->put($path, $cropped ?? $bytes);
        $old = $holder->photo_path;
        $holder->forceFill(['photo_path' => $path])->save();
        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
    }

    /** JPEG 3:4 recadré au centre, ou null si l'image ne se lit pas. */
    public static function crop(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        $image = PdfImage::orient($image, PdfImage::orientation($bytes));
        $w = imagesx($image);
        $h = imagesy($image);
        // Le plus grand rectangle 3:4 au centre
        if ($w * 4 > $h * 3) {
            $cw = (int) round($h * 3 / 4);
            $ch = $h;
        } else {
            $cw = $w;
            $ch = (int) round($w * 4 / 3);
        }
        $out = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, (int) (($w - $cw) / 2), (int) (($h - $ch) / 2), self::WIDTH, self::HEIGHT, $cw, $ch);
        imagedestroy($image);
        ob_start();
        imagejpeg($out, null, 88);
        imagedestroy($out);

        return ob_get_clean() ?: null;
    }
}
