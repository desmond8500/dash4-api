<?php

/*
| TYTO Brand Hub — API d'envoi des maquettes (contrat « Upload API v1 », docs/BRAND_HUB_UPLOAD_API.md).
| Les maquettes reçues sont publiées dans le dépôt GitHub du Brand Hub (site Netlify).
| Les secrets (jeton GitHub, jeton Netlify) restent dans le .env du serveur : jamais dans le dépôt ni dans une réponse.
*/

return [
    'version' => '1.0.0',

    /*
    | Accès sans jeton, pour le développement :
    |  - required : jeton d'envoi obligatoire partout (par défaut, production) ;
    |  - read     : lectures (maquettes, annotations, travaux) sans jeton, écritures avec jeton ;
    |  - open     : tout sans jeton (envois, publications, annotations) — n'importe qui peut alors publier sur le site public.
    | Un jeton valide reste accepté dans tous les modes.
    */
    'access' => env('BRAND_HUB_ACCESS', 'required'),

    // Clé partagée (24 caractères au moins), acceptée comme jeton : Authorization: Bearer <clé>. Vide = désactivée.
    'shared_key' => env('BRAND_HUB_SHARED_KEY'),

    // Serveur MCP : adresse secrète …/brand-hub/mcp/<clé> pour les clients sans en-tête d'authentification (ChatGPT).
    // 32 caractères au moins ; vide = adresse secrète désactivée (le jeton Bearer et BRAND_HUB_ACCESS restent possibles).
    'mcp_path_key' => env('BRAND_HUB_MCP_KEY'),

    // Hôtes autorisés pour upload_mockup avec file_url (HTTPS, sans redirection), séparés par des virgules
    'fetch_hosts' => env('BRAND_HUB_FETCH_HOSTS', 'oaiusercontent.com,openai.com'),

    'github' => [
        // Jeton « fine-grained » limité au dépôt du Brand Hub, droit Contents: Read and write
        'token' => env('BRAND_HUB_GITHUB_TOKEN'),
        'repository' => env('BRAND_HUB_REPOSITORY', 'desmond8500/tytobrandhub'),
        'branch' => env('BRAND_HUB_BRANCH', 'main'),
        'api_url' => env('BRAND_HUB_GITHUB_API', 'https://api.github.com'),
        'committer_name' => env('BRAND_HUB_COMMITTER_NAME', 'TYTO Brand Hub'),
        'committer_email' => env('BRAND_HUB_COMMITTER_EMAIL', 'brandhub@yonkou.info'),
    ],

    // Site public, pour les URL renvoyées et la vérification du déploiement
    'public_url' => rtrim((string) env('BRAND_HUB_PUBLIC_URL', 'https://tytobrand.netlify.app'), '/'),

    // Facultatif : suivi du déploiement par l'API Netlify (sinon : contrôle des fichiers publiés)
    'netlify' => [
        'token' => env('BRAND_HUB_NETLIFY_TOKEN'),
        'site_id' => env('BRAND_HUB_NETLIFY_SITE_ID'),
    ],

    // Limites du contrat ; /health renvoie les limites effectives (bornées par la configuration PHP)
    'limits' => [
        'image_bytes' => 20 * 1024 * 1024,
        'zip_bytes' => 100 * 1024 * 1024,
        'unzipped_bytes' => 300 * 1024 * 1024,
        'zip_entries' => 200,
        'requests_per_minute' => 10,
    ],

    // Dossier de travail temporaire (supprimé après traitement)
    'work_dir' => storage_path('app/brand-hub'),
];
