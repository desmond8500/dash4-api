<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Images pour les PDF : DomPDF ignore l'orientation EXIF des photos de téléphone (photo couchée).
 * On applique la rotation dans les pixels et on réduit les très grandes images (PDF plus léger et plus rapide).
 * Le résultat est gardé en cache sur le disque (`cached`) : une photo n'est préparée qu'une fois, à l'envoi
 * ou au premier PDF, au lieu de l'être à chaque génération.
 * Sans GD ou EXIF sur l'hébergement, ou si l'image ne se lit pas, l'original est gardé.
 */
class PdfImage
{
    /** Côté le plus long, en pixels : largement assez pour une photo de 60 mm imprimée. */
    public const MAX_SIDE = 1600;

    /** Plans (images et aperçus de l'éditeur) : 300 dpi sur une page A4 entière. */
    public const PLAN_SIDE = 3500;

    /** Disque et dossier du cache des images préparées (un dossier par image d'origine). */
    public const CACHE_DISK = 'local';

    public const CACHE_DIR = 'pdf-images';

    /**
     * Image prête pour le PDF, depuis le cache si possible : [contenu, type MIME], ou null si le fichier manque.
     * La clé tient compte de la taille et de la date du fichier : une image remplacée est préparée de nouveau.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function cached(string $disk, string $path, int $maxSide = self::MAX_SIDE, bool $flatten = false): ?array
    {
        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            return null;
        }
        $mime = $storage->mimeType($path) ?: 'image/png';
        $cache = Storage::disk(self::CACHE_DISK);
        $variant = $maxSide.($flatten ? 'f' : '');
        $base = self::cacheFolder($disk, $path).'/'.$variant.'-'.$storage->size($path).'-'.$storage->lastModified($path);
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $ext => $type) {
            if ($cache->exists("$base.$ext")) {
                return [$cache->get("$base.$ext"), $type];
            }
        }
        if ($cache->exists("$base.same")) {
            return [$storage->get($path), $mime];
        }
        $bytes = $storage->get($path);
        $ready = self::prepare($bytes, $mime, $maxSide, $flatten);
        try {
            // Anciennes versions de cette image (fichier remplacé, autre taille) : effacées
            $cache->delete(array_filter($cache->files(self::cacheFolder($disk, $path)), fn ($f) => str_starts_with(basename($f), "$variant-")));
            $ready
                ? $cache->put($base.($ready[1] === 'image/png' ? '.png' : '.jpg'), $ready[0])
                : $cache->put("$base.same", '');
        } catch (\Throwable) {
            // Cache impossible (disque plein, droits) : l'image reste utilisable
        }

        return $ready ?? [$bytes, $mime];
    }

    /** Prépare l'image en avance (à l'envoi d'une photo) ; une erreur ne bloque jamais l'envoi. */
    public static function warm(string $disk, ?string $path, ?string $mime, int $maxSide = self::MAX_SIDE, bool $flatten = false): void
    {
        if (! $path || ! in_array($mime, ['image/jpeg', 'image/png'], true)) {
            return;
        }
        try {
            self::cached($disk, $path, $maxSide, $flatten);
        } catch (\Throwable) {
        }
    }

    /** Efface les versions préparées d'une image (fichier supprimé). */
    public static function forget(string $disk, ?string $path): void
    {
        if ($path) {
            Storage::disk(self::CACHE_DISK)->deleteDirectory(self::cacheFolder($disk, $path));
        }
    }

    private static function cacheFolder(string $disk, string $path): string
    {
        return self::CACHE_DIR.'/'.sha1("$disk:$path");
    }

    /**
     * Version pour le PDF : JPEG redressé et réduit, PNG réduit (transparence gardée) ; null si rien à changer.
     * `$flatten` (plans) : PNG posé sur fond blanc et enregistré en JPEG de bonne qualité, que DomPDF intègre
     * sans le décoder (un grand PNG lui coûte plusieurs secondes, surtout avec de la transparence).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function prepare(string $bytes, string $mime, int $maxSide = self::MAX_SIDE, bool $flatten = false): ?array
    {
        if ($mime === 'image/png' && $flatten) {
            $jpeg = self::flattenToJpeg($bytes, $maxSide);

            return $jpeg ? [$jpeg, 'image/jpeg'] : null;
        }
        if ($mime === 'image/png') {
            $png = self::shrinkPng($bytes, $maxSide);

            return $png ? [$png, 'image/png'] : null;
        }
        $jpeg = self::normalize($bytes, $mime, $maxSide);

        return $jpeg ? [$jpeg, 'image/jpeg'] : null;
    }

    /** PNG sur fond blanc, réduit à `$maxSide` au plus, en JPEG (qualité 90) ; null s'il est illisible. */
    public static function flattenToJpeg(string $bytes, int $maxSide = self::PLAN_SIDE): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        $image = $size ? @imagecreatefromstring($bytes) : false;
        if (! $image) {
            return null;
        }
        $ratio = min(1, $maxSide / max($size[0], $size[1]));
        $w = max(1, (int) round($size[0] * $ratio));
        $h = max(1, (int) round($size[1] * $ratio));
        $flat = imagecreatetruecolor($w, $h);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagealphablending($flat, true);
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        imagedestroy($image);
        ob_start();
        imagejpeg($flat, null, 90);
        imagedestroy($flat);

        return ob_get_clean() ?: null;
    }

    /** PNG trop grand réduit à `$maxSide` (plans scannés) ; null s'il est assez petit ou illisible. */
    public static function shrinkPng(string $bytes, int $maxSide = self::PLAN_SIDE): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        if (! $size || max($size[0], $size[1]) <= $maxSide) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        $ratio = $maxSide / max($size[0], $size[1]);
        $w = max(1, (int) round($size[0] * $ratio));
        $h = max(1, (int) round($size[1] * $ratio));
        $scaled = imagecreatetruecolor($w, $h);
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        imagedestroy($image);
        ob_start();
        imagepng($scaled, null, 6);
        imagedestroy($scaled);

        return ob_get_clean() ?: null;
    }

    /** Contenu prêt pour le PDF : redressé et réduit si besoin ; `null` si rien n'a changé. */
    public static function normalize(string $bytes, string $mime, int $maxSide = self::MAX_SIDE): ?string
    {
        if ($mime !== 'image/jpeg' || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $orientation = self::orientation($bytes);
        $size = @getimagesizefromstring($bytes);
        if (! $size) {
            return null;
        }
        $tooBig = max($size[0], $size[1]) > $maxSide;
        if ($orientation <= 1 && ! $tooBig) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        if ($tooBig) {
            $ratio = $maxSide / max($size[0], $size[1]);
            $scaled = imagescale($image, max(1, (int) round($size[0] * $ratio)), max(1, (int) round($size[1] * $ratio)));
            if ($scaled) {
                imagedestroy($image);
                $image = $scaled;
            }
        }
        $image = self::orient($image, $orientation);
        ob_start();
        imagejpeg($image, null, 85);
        imagedestroy($image);

        return ob_get_clean() ?: null;
    }

    /** Valeur EXIF « Orientation » (1 à 8), 1 si absente ou illisible. */
    public static function orientation(string $bytes): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $value = (int) ($exif['Orientation'] ?? 1);

        return $value >= 1 && $value <= 8 ? $value : 1;
    }

    /** Applique l'orientation EXIF (rotations et miroirs). */
    public static function orient(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        // imagerotate tourne dans le sens inverse des aiguilles d'une montre
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($angle) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated) {
                imagedestroy($image);

                return $rotated;
            }
        }

        return $image;
    }
}
