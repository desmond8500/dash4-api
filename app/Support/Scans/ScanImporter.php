<?php

namespace App\Support\Scans;

use App\Models\Document;
use App\Models\Printer;
use App\Models\Scan;
use App\Support\Inbox\ImapMailbox;
use App\Support\Inbox\MailboxSource;
use App\Support\Inbox\MimeParser;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Arrivée des documents scannés. L'API tourne sur un hébergement mutualisé et ne voit pas le réseau local :
 * c'est l'imprimante qui envoie ses scans, par e-mail (« Scan vers e-mail ») sur une adresse relevée en IMAP,
 * ou par FTP dans un dossier du serveur (« Scan vers FTP »). Les deux sont relevés toutes les 5 minutes.
 * Chaque fichier n'est importé qu'une fois (empreinte SHA-256).
 */
final class ScanImporter
{
    /** Un fichier modifié il y a moins de 60 s est peut-être encore en cours d'envoi : relevé la fois suivante. */
    public const FOLDER_SETTLE_SECONDS = 60;

    /** Boîte mail des scans configurée (SCANS_USERNAME…) ? */
    public static function mailboxConfigured(): bool
    {
        return filled(config('dash4.scans.host')) && filled(config('dash4.scans.username'));
    }

    /** Dossier de dépôt configuré (SCANS_DROP_PATH) ? */
    public static function folderConfigured(): bool
    {
        return filled(config('dash4.scans.drop_path'));
    }

    /**
     * Relève toutes les sources configurées. `$mailbox` : boîte à utiliser (tests), sinon IMAP du .env.
     *
     * @return array{imported: int, skipped: int, failed: int, errors: list<string>}
     */
    public static function run(?MailboxSource $mailbox = null): array
    {
        $total = ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
        $add = function (array $r) use (&$total) {
            foreach (['imported', 'skipped', 'failed'] as $k) {
                $total[$k] += $r[$k];
            }
        };
        if ($mailbox || self::mailboxConfigured()) {
            try {
                $add(self::fromMailbox($mailbox ?? self::configuredMailbox()));
            } catch (\RuntimeException $e) {
                $total['errors'][] = $e->getMessage();
            }
        }
        if (self::folderConfigured()) {
            try {
                $add(self::fromFolder((string) config('dash4.scans.drop_path')));
            } catch (\RuntimeException $e) {
                $total['errors'][] = $e->getMessage();
            }
        }

        return $total;
    }

    public static function configuredMailbox(): ImapMailbox
    {
        $c = config('dash4.scans');

        return new ImapMailbox((string) $c['host'], (int) $c['port'], (string) $c['encryption'], (string) $c['username'], (string) $c['password'], (string) $c['folder']);
    }

    /** @return array{imported: int, skipped: int, failed: int} */
    public static function fromMailbox(MailboxSource $mailbox, int $limit = 50): array
    {
        $count = ['imported' => 0, 'skipped' => 0, 'failed' => 0];
        try {
            foreach ($mailbox->unread($limit) as $id => $raw) {
                try {
                    $mail = MimeParser::parse($raw);
                    $printer = self::printerForSender($mail['from_email']);
                    foreach ($mail['attachments'] as $a) {
                        if ((! Scan::allowedName($a['name']) && ! self::isScanMime($a['mime'])) || strlen($a['content']) > Scan::MAX_BYTES) {
                            continue;
                        }
                        $scan = self::store($a['content'], self::nameFor($a['name'], $a['mime']), $a['mime'], 'email', [
                            'printer_id' => $printer?->id,
                            'sender' => $mail['from_email'],
                            'subject' => $mail['subject'] !== '' ? mb_substr($mail['subject'], 0, 255) : null,
                            'received_at' => $mail['date'] ?? now(),
                        ]);
                        $scan ? $count['imported']++ : $count['skipped']++;
                    }
                    $mailbox->markSeen($id);
                } catch (\Throwable $e) {
                    $count['failed']++;
                    Log::warning('Scans : e-mail illisible, laissé non lu dans la boîte', ['mailbox_id' => $id, 'error' => $e->getMessage()]);
                }
            }
        } finally {
            $mailbox->close();
        }

        return $count;
    }

    /**
     * Fichiers déposés dans le dossier de l'imprimante (et ses sous-dossiers d'un niveau, un par imprimante).
     * Un fichier importé est retiré du dossier ; un format non accepté est laissé.
     *
     * @return array{imported: int, skipped: int, failed: int}
     */
    public static function fromFolder(string $root, int $limit = 100): array
    {
        $count = ['imported' => 0, 'skipped' => 0, 'failed' => 0];
        $root = rtrim($root, '/');
        if (! is_dir($root) || ! is_readable($root)) {
            throw new \RuntimeException("Dossier des scans introuvable ou illisible : {$root}");
        }

        $files = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry[0] === '.') {
                continue;
            }
            $path = "{$root}/{$entry}";
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                foreach (scandir($path) ?: [] as $sub) {
                    if ($sub[0] !== '.' && is_file("{$path}/{$sub}") && ! is_link("{$path}/{$sub}")) {
                        $files[] = ["{$path}/{$sub}", $entry];
                    }
                }
            } elseif (is_file($path)) {
                $files[] = [$path, null];
            }
        }

        foreach (array_slice($files, 0, $limit) as [$path, $folder]) {
            $name = basename($path);
            if (! Scan::allowedName($name) || filemtime($path) > time() - self::FOLDER_SETTLE_SECONDS) {
                continue;
            }
            try {
                if (filesize($path) > Scan::MAX_BYTES) {
                    throw new \RuntimeException('Fichier de plus de 20 Mo.');
                }
                $content = (string) file_get_contents($path);
                $scan = self::store($content, $name, self::mimeFor($name), 'folder', [
                    'printer_id' => $folder !== null ? Printer::query()->where('scan_folder', $folder)->value('id') : null,
                    'received_at' => now()->setTimestamp((int) filemtime($path)),
                ]);
                $scan ? $count['imported']++ : $count['skipped']++;
                @unlink($path);
            } catch (\Throwable $e) {
                $count['failed']++;
                Log::warning('Scans : fichier du dossier non importé', ['file' => $path, 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /**
     * Enregistre le fichier dans le disque privé. Null si ce fichier a déjà été reçu (même empreinte) :
     * les scans supprimés comptent aussi, pour qu'un scan effacé ne revienne pas à la relève suivante.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function store(string $content, string $name, ?string $mime, string $source, array $attributes = [], bool $includeTrashed = true): ?Scan
    {
        abort_if(strlen($content) > Scan::MAX_BYTES, 422, 'Le fichier dépasse 20 Mo.');
        $hash = hash('sha256', $content);
        $existing = Scan::query()->when($includeTrashed, fn ($q) => $q->withTrashed())->where('hash', $hash)->exists();
        if ($existing) {
            return null;
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'pdf';
        $path = 'scans/'.now()->format('Y/m').'/'.Str::random(8).'-'.(Str::slug(pathinfo($name, PATHINFO_FILENAME)) ?: 'scan').'.'.$extension;
        Storage::disk(Document::DISK)->put($path, $content);

        return Scan::create([
            'name' => mb_substr($name, 0, 255),
            'path' => $path,
            'mime_type' => $mime ?: self::mimeFor($name),
            'size' => strlen($content),
            'hash' => $hash,
            'source' => $source,
            'status' => 'new',
            'received_at' => now(),
            ...$attributes,
        ]);
    }

    public static function printerForSender(?string $address): ?Printer
    {
        return $address ? Printer::query()->whereRaw('LOWER(scan_sender) = ?', [strtolower($address)])->first() : null;
    }

    public static function mimeFor(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'tif', 'tiff' => 'image/tiff',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            default => 'application/octet-stream',
        };
    }

    private static function isScanMime(string $mime): bool
    {
        return in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/tiff', 'image/webp', 'image/heic'], true);
    }

    /** Pièce jointe sans extension (« piece-jointe ») : extension tirée du type. */
    private static function nameFor(string $name, string $mime): string
    {
        if (Scan::allowedName($name)) {
            return $name;
        }
        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/tiff' => 'tif', 'image/webp' => 'webp', 'image/heic' => 'heic'][$mime] ?? 'pdf';

        return ($name !== '' && $name !== 'piece-jointe' ? $name : 'scan-'.now()->format('Ymd-His')).'.'.$ext;
    }
}
