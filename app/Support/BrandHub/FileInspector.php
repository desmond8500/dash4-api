<?php

namespace App\Support\BrandHub;

use DOMDocument;
use finfo;

/**
 * Contrôle d'un fichier de maquette : type réel (pas l'extension), taille, dimensions, empreinte,
 * contenu actif des SVG et PDF. Les originaux ne sont jamais modifiés : un fichier douteux est refusé.
 */
final class FileInspector
{
    /** Type MIME réel → extension */
    public const TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
    ];

    private const EXT_ALIASES = ['jpeg' => 'jpg'];

    /**
     * @param  string|null  $declaredMime  type annoncé par le client (en-tête de la partie ou mime_type)
     * @return array{mime: string, ext: string, size: int, sha256: string, git_sha: string, width: ?int, height: ?int}
     */
    public static function inspect(string $path, ?string $filename, ?string $declaredMime, int $maxBytes): array
    {
        $size = (int) filesize($path);
        if ($size === 0) {
            throw BrandHubException::invalid('EMPTY_FILE', 'Le fichier est vide.', [$filename]);
        }
        if ($size > $maxBytes) {
            throw BrandHubException::tooLarge(sprintf('Fichier trop volumineux (%s ; maximum %s).', self::human($size), self::human($maxBytes)), [$filename]);
        }

        $mime = self::detect($path);
        if (! isset(self::TYPES[$mime])) {
            throw BrandHubException::unsupported('UNSUPPORTED_TYPE', 'Format refusé : PNG, JPEG, WebP, SVG ou PDF uniquement.', [['file' => $filename, 'detected' => $mime]]);
        }

        $declared = $declaredMime ? strtolower(trim(explode(';', $declaredMime)[0])) : null;
        if ($declared === 'image/jpg') {
            $declared = 'image/jpeg';
        }
        if ($declared && ! in_array($declared, ['application/octet-stream', 'binary/octet-stream'], true) && $declared !== $mime) {
            throw BrandHubException::unsupported('MIME_MISMATCH', 'Le type annoncé ne correspond pas au contenu du fichier.', [['file' => $filename, 'declared' => $declared, 'detected' => $mime]]);
        }

        if ($filename !== null && str_contains($filename, '.')) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $ext = self::EXT_ALIASES[$ext] ?? $ext;
            if ($ext !== self::TYPES[$mime]) {
                throw BrandHubException::unsupported('MIME_MISMATCH', "L'extension du fichier ne correspond pas à son contenu.", [['file' => $filename, 'detected' => $mime]]);
            }
        }

        [$width, $height] = [null, null];
        if ($mime === 'image/svg+xml') {
            self::assertSafeSvg($path, $filename);
        } elseif ($mime === 'application/pdf') {
            self::assertSafePdf($path, $filename);
        } else {
            $info = @getimagesize($path);
            if (! $info || $info[0] < 1 || $info[1] < 1) {
                throw BrandHubException::unsupported('CORRUPT_IMAGE', 'Image illisible ou corrompue.', [$filename]);
            }
            [$width, $height] = [$info[0], $info[1]];
            if ($width > 20000 || $height > 20000) {
                throw BrandHubException::invalid('IMAGE_DIMENSIONS', 'Dimensions excessives (20 000 px au plus par côté).', [['file' => $filename, 'width' => $width, 'height' => $height]]);
            }
        }

        return [
            'mime' => $mime,
            'ext' => self::TYPES[$mime],
            'size' => $size,
            'sha256' => hash_file('sha256', $path),
            'git_sha' => GitBlob::shaOfFile($path),
            'width' => $width,
            'height' => $height,
        ];
    }

    public static function detect(string $path): string
    {
        $head = (string) file_get_contents($path, false, null, 0, 16);
        if (str_starts_with($head, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (str_starts_with($head, '%PDF-')) {
            return 'application/pdf';
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (in_array($mime, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain', 'text/html'], true) && self::looksLikeSvg($path)) {
            return 'image/svg+xml';
        }

        return $mime;
    }

    private static function looksLikeSvg(string $path): bool
    {
        $start = (string) file_get_contents($path, false, null, 0, 4096);

        return (bool) preg_match('/^\xEF?\xBB?\xBF?\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/is', $start);
    }

    /** SVG passif uniquement : ni script, ni gestionnaire d'événement, ni référence externe, ni entité. */
    public static function assertSafeSvg(string $path, ?string $filename): void
    {
        $xml = (string) file_get_contents($path);
        $problems = [];
        if (preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $xml)) {
            $problems[] = 'déclaration d\'entité';
        }

        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok || ! $doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            throw BrandHubException::unsupported('CORRUPT_SVG', 'SVG illisible.', [$filename]);
        }

        $forbidden = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'audio', 'video', 'handler', 'listener'];
        foreach ($doc->getElementsByTagName('*') as $el) {
            $name = strtolower($el->localName);
            if (in_array($name, $forbidden, true)) {
                $problems[] = "élément <$name>";
            }
            if ($name === 'style' && preg_match('/@import|url\(\s*[\'"]?\s*(?!#|data:image\/)/i', $el->textContent)) {
                $problems[] = 'feuille de style avec ressource externe';
            }
            foreach ($el->attributes ?? [] as $attr) {
                $an = strtolower($attr->localName);
                $value = trim($attr->value);
                if (str_starts_with($an, 'on')) {
                    $problems[] = "attribut $an";
                } elseif ($an === 'href' || $an === 'src') {
                    if ($value !== '' && ! str_starts_with($value, '#') && ! preg_match('#^data:image/(png|jpeg|webp|gif);base64,#i', $value)) {
                        $problems[] = 'référence externe';
                    }
                } elseif ($an === 'style' && preg_match('/url\(\s*[\'"]?\s*(?!#|data:image\/)/i', $value)) {
                    $problems[] = 'style avec ressource externe';
                } elseif (preg_match('/^\s*(javascript|vbscript):/i', $value)) {
                    $problems[] = "attribut $an exécutable";
                }
            }
        }

        if ($problems) {
            throw BrandHubException::unsupported('ACTIVE_SVG', 'SVG refusé : contenu actif ou externe.', [['file' => $filename, 'problems' => array_values(array_unique($problems))]]);
        }
    }

    /** PDF sans action automatique, script, lancement, formulaire actif ni fichier joint. */
    public static function assertSafePdf(string $path, ?string $filename): void
    {
        $found = [];
        $handle = fopen($path, 'rb');
        $carry = '';
        $patterns = ['/JavaScript', '/JS', '/Launch', '/EmbeddedFile', '/RichMedia', '/XFA', '/AA', '/OpenAction', '/SubmitForm', '/ImportData', '/GoToE'];
        while (! feof($handle)) {
            $chunk = $carry.fread($handle, 1 << 20);
            foreach ($patterns as $p) {
                if (preg_match('#'.preg_quote($p, '#').'(?![A-Za-z])#', $chunk)) {
                    $found[$p] = true;
                }
            }
            $carry = substr($chunk, -32);
        }
        fclose($handle);
        // /OpenAction seul (ouverture à une page) est courant : refusé seulement s'il accompagne un script ou un lancement
        if (isset($found['/OpenAction']) && ! array_intersect_key($found, array_flip(['/JavaScript', '/JS', '/Launch']))) {
            unset($found['/OpenAction']);
        }
        if ($found) {
            throw BrandHubException::unsupported('ACTIVE_PDF', 'PDF refusé : contenu actif ou fichier joint.', [['file' => $filename, 'problems' => array_keys($found)]]);
        }
    }

    public static function human(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' Mio' : max(1, (int) round($bytes / 1024)).' Kio';
    }
}
