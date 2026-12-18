<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Backup\Backups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serveur local de secours (application Dash4 Desktop) : copie de la base et des fichiers.
 * Réservé aux comptes qui gèrent les sauvegardes (backups.manage) : c'est une copie complète des données.
 * La copie de la base est créée à la demande et n'est pas gardée sur le serveur (pas de sauvegarde en plus).
 */
class LocalServerController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $this->allow($request);

        return response()->json(['data' => [
            'time' => now()->toIso8601String(),
            'read_only' => (bool) config('dash4.read_only'),
        ]]);
    }

    /** GET — la base en SQL compressé (gzip), rejouable avec `mysql`. */
    public function database(Request $request): BinaryFileResponse
    {
        $this->allow($request);
        @set_time_limit(600);
        $path = tempnam(sys_get_temp_dir(), 'dash4-local-');
        Backups::dumpDatabaseTo($path, 'dash4-base-local.sql.gz');

        return response()->download($path, 'dash4-base-local.sql.gz', ['Content-Type' => 'application/gzip'])
            ->deleteFileAfterSend(true);
    }

    /** GET — la liste des fichiers (disque, chemin, taille, date) pour ne télécharger que ce qui a changé. */
    public function files(Request $request): JsonResponse
    {
        $this->allow($request);

        return response()->json(['data' => Backups::fileManifest()]);
    }

    /** GET — un fichier de la liste ci-dessus. */
    public function file(Request $request, string $disk, string $path): StreamedResponse
    {
        $this->allow($request);
        abort_unless(Backups::isSyncableFile($disk, $path) && Storage::disk($disk)->exists($path), 404, 'Fichier introuvable.');

        return Storage::disk($disk)->download($path, basename($path));
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('backups.manage'), 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
