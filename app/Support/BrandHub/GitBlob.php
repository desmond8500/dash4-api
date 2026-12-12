<?php

namespace App\Support\BrandHub;

/** Empreinte Git d'un fichier (« blob ») : permet de comparer un envoi au fichier déjà publié sans le télécharger. */
final class GitBlob
{
    public static function sha(string $content): string
    {
        return sha1('blob '.strlen($content)."\0".$content);
    }

    public static function shaOfFile(string $path): string
    {
        $ctx = hash_init('sha1');
        hash_update($ctx, 'blob '.filesize($path)."\0");
        hash_update_file($ctx, $path);

        return hash_final($ctx);
    }
}
