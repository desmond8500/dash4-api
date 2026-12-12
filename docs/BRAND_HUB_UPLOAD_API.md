# TYTO Brand Hub — Upload API v1 (implémentation dash4-api)

Mise en œuvre du contrat « TYTO Brand Hub — Upload API v1 » : réception des maquettes Web et Mobile de Dash4,
une à une ou en ZIP, contrôle, puis publication dans le dépôt GitHub `desmond8500/tytobrandhub` (branche `main`),
déployé par Netlify sur `https://tytobrand.netlify.app/`.

**Statut : codé et testé hors ligne (contrôles des fichiers, archives et plan de publication) ; tests Pest écrits
(`tests/Feature/BrandHubTest.php`) mais pas encore exécutés ; non déployé.**

## 1. Adresse et authentification

| | |
|---|---|
| URL de base | `https://api.dash4.yonkou.info/api/v1/brand-hub` |
| Authentification | `Authorization: Bearer <jeton d'envoi>` (jeton propre au Brand Hub, sans lien avec les comptes Dash4) |
| Idempotence | `Idempotency-Key` obligatoire sur les POST (1 à 128 caractères imprimables) |
| Réponses | JSON UTF-8 ; erreurs `{"error":{"code","message","details"}}` |

Accès libre pendant le développement : `BRAND_HUB_ACCESS` dans le `.env` — `required` (défaut : jeton partout),
`read` (lectures sans jeton, envois et annotations avec jeton), `open` (tout sans jeton ; n'importe qui peut alors publier
sur le site public et annoter). Un jeton faux reste refusé ; les requêtes sans jeton partagent le jeton interne
« Accès libre (développement) » (mêmes travaux visibles par tous, même limite de 10 envois/min). `/health` indique le mode.
Remettre `required` avant la mise en service.

Clé partagée : `BRAND_HUB_SHARED_KEY` dans le `.env` (24 caractères au moins, par exemple
`php -r "echo bin2hex(random_bytes(24));"`), envoyée comme un jeton : `Authorization: Bearer <clé>`. Pratique à partager ;
pour la changer, modifier le `.env` puis `php artisan config:cache`. Tous ses utilisateurs partagent les mêmes travaux.
`/health` indique si elle est active (jamais sa valeur).

Jetons : créés sur le serveur avec `php artisan brand-hub:token create "Nom"` (affiché une seule fois, stocké haché en SHA-256),
listés avec `brand-hub:token list`, révoqués avec `brand-hub:token revoke <numéro>`. Option `--dry-run-only` : le jeton peut
contrôler un envoi mais pas publier (403 sinon). Un jeton ne voit que ses propres travaux.

## 2. Routes

| Méthode | Route | Rôle | Limite |
|---|---|---|---|
| GET | `/health` | Disponibilité, version, formats, limites effectives, sans secret | — |
| POST | `/assets` | Une maquette (multipart `file` + `metadata`, ou JSON `content_base64`) | 10/min par jeton |
| POST | `/batches` | Une archive ZIP (`file`, `format`, `dry_run`, dry run par défaut) | 10/min par jeton |
| GET | `/jobs/{job_id}` | État et résultat | 60/min par jeton |
| GET | `/assets` | Maquettes publiées (filtres `studio`, `platform`, `theme`, `status`, `module`, `q`), URL, nombre d'annotations ouvertes | 60/min |
| GET | `/assets/{id}` | Une maquette, ses versions précédentes et ses annotations | 60/min |
| GET | `/annotations` | Annotations (filtres `asset_id`, `kind`, `status`, `studio`, `platform`) | 60/min |
| POST | `/annotations` | Ajoute une annotation (commit sur `public/annotations.json`) | 10/min |
| PATCH | `/annotations/{id}` | `status`, `resolution`, `resolved_in_version` | 10/min |

Les POST répondent `202` avec `Location: /api/v1/brand-hub/jobs/<job_id>` et `{"job_id","status","status_url"}`.
Même clé et même contenu : même travail ; même clé et autre contenu : `409 IDEMPOTENCY_CONFLICT`.

Les contrôles du fichier ou de l'archive sont faits **pendant la requête** : une erreur 4xx revient tout de suite et aucun
travail n'est créé. La comparaison avec le catalogue publié et l'écriture GitHub se font juste après la réponse ;
le client interroge `/jobs/{job_id}` toutes les 3 à 5 secondes (en-tête `Retry-After: 5` tant que ce n'est pas terminé).

## 3. Métadonnées (POST /assets, manifest-v1)

`id` (chaîne, zéros conservés), `studio` et `screen` (slugs), `platform` (`web`, `mobile`, `shared`),
`theme` (`mineral-light`, `paper-light`, `dark`, `multi`, `none`), `title` (1–160), `status`
(`reference`, `draft`, `validated`, `archived` — jamais déduit), `version` (entier ≥ 1), `sha256` facultatif (vérifié),
`module` facultatif (libellé affiché par le catalogue ; à défaut le studio : `stock-inventory` → `Stock Inventory`).
Tout autre champ est refusé (`422 INVALID_METADATA`, un détail par champ).

Envoi JSON : `{"metadata": {…}, "filename": "032.webp", "mime_type": "image/webp", "content_base64": "…"}`
(Base64 standard, sans préfixe `data:`), mêmes contrôles et limites après décodage. Champ facultatif `dry_run`.

## 4. Archives

- `tyto-public-v1` : `public/catalogue.json` + `public/assets/*` (un dossier racine enveloppant est accepté).
  Chaque entrée doit avoir `id`, `title` et `path` (`assets/…`) et pointer vers un fichier présent ; tous ses champs sont
  conservés ; chemin historique `public/assets/<fichier>` gardé. Fichier non référencé ou autre fichier → lot refusé.
- `manifest-v1` : `manifest.json` (`schema_version: 1`, liste `assets` de `{path, metadata}`) + `assets/*`.
  Chemins publiés `public/assets/<studio>/<platform>/<theme>/<id>-v<version>.<ext>`.

Refusés : plus de 200 entrées, plus de 300 Mio décompressés, fichier de plus de 20 Mio, taux de compression anormal,
chemin absolu, `..`, barre oblique inverse, lien symbolique, entrée chiffrée, doublon (même à la casse près),
archive imbriquée, type autre que PNG/JPEG/WebP/SVG/PDF. Les fichiers `__MACOSX`, `._*`, `.DS_Store` sont ignorés.
Une seule erreur → rien n'est publié (`422 INVALID_BATCH` ou `UNSAFE_ARCHIVE`, détail par entrée).

## 5. Contrôles des fichiers

Type réel lu dans le contenu (pas l'extension) ; type annoncé ou extension incohérents → `415 MIME_MISMATCH`.
Images : dimensions lues, 20 000 px au plus par côté. SVG refusés s'ils contiennent script, `foreignObject`,
gestionnaire d'événement, référence externe (`href` hors `#…` et images `data:`), entité XML, `@import` ou `url()` externe.
PDF refusés s'ils contiennent `/JavaScript`, `/JS`, `/Launch`, `/EmbeddedFile`, `/RichMedia`, `/XFA`, `/AA`,
`/SubmitForm`, `/ImportData`, `/GoToE` (limite : un PDF dont les objets sont compressés en flux n'est pas décompressé).
Les originaux ne sont jamais modifiés ni recompressés : les octets publiés sont ceux reçus (vérifié par l'empreinte Git).

## 6. Publication GitHub

1. Lecture de la tête de `main`, de l'arbre complet et de `public/catalogue.json` (liste d'entrées `id, module, theme, title, source, path, status`, lue par `src/App.vue`).
2. Plan : même `id` + même version + même contenu → `unchanged` (aucun doublon) ; même version, contenu différent → conflit ;
   version supérieure → nouveau fichier, ancien conservé, entrée active remplacée (champs existants gardés, `previous_versions` ajouté) ;
   version inférieure ou chemin occupé par un autre fichier → conflit. Les autres entrées et leurs champs ne sont pas touchés.
3. Blobs binaires (empreinte vérifiée), arbre basé sur l'arbre courant, **un seul commit** ressources + catalogue,
   avance **non forcée** de la branche. Si la branche a bougé : relecture et nouveau plan (3 essais), sinon `409 CONCURRENT_UPDATE`.
4. Vérification de la branche et des empreintes de chaque chemin après publication.

Les entrées ajoutées portent aussi `studio`, `screen`, `platform`, `version`, `sha256`, `mime`, `width`, `height` (ignorés par `App.vue`).

## 7. États d'un travail

`queued` → `validating` → `publishing` → `published` | `dry_run_complete` | `failed`.
`published` = commit GitHub vérifié. `deployment.status` : `pending` → `ready` quand **chaque fichier publié est servi par
le site avec la bonne empreinte SHA-256** (et, si `BRAND_HUB_NETLIFY_TOKEN` est réglé, quand Netlify indique le déploiement du commit
`ready`) ; `failed` si Netlify signale une erreur ; `unknown` après 30 minutes sans confirmation.
Dry run : plan (`assets[].action` : `create`, `new_version`, `unchanged`), `valid` et conflits dans `errors`, sans aucune écriture.

Exemple :

```json
{
  "job_id": "job_01k…",
  "status": "published",
  "kind": "asset",
  "dry_run": false,
  "assets": [{"id": "032", "version": 1, "action": "create", "path": "public/assets/dashboard/web/mineral-light/032-v1.webp",
              "sha256": "…", "size": 482113, "url": "https://tytobrand.netlify.app/assets/dashboard/web/mineral-light/032-v1.webp"}],
  "github": {"repository": "desmond8500/tytobrandhub", "branch": "main", "base_commit": "…", "commit_sha": "…"},
  "deployment": {"status": "pending"},
  "errors": []
}
```

## 8. Codes d'erreur

400 `MALFORMED_REQUEST` · 401 `UNAUTHENTICATED` · 403 `FORBIDDEN` · 404 `JOB_NOT_FOUND` ·
409 `IDEMPOTENCY_CONFLICT`, `COLLISION` (dans le travail), `CONCURRENT_UPDATE`, `CATALOGUE_INVALID` ·
413 `PAYLOAD_TOO_LARGE` · 415 `UNSUPPORTED_TYPE`, `MIME_MISMATCH`, `ACTIVE_SVG`, `ACTIVE_PDF`, `CORRUPT_*` ·
422 `INVALID_METADATA`, `CHECKSUM_MISMATCH`, `INVALID_BATCH`, `UNSAFE_ARCHIVE`, `INVALID_FORMAT` · 429 `RATE_LIMITED` ·
502 `GITHUB_*` (dans le travail) · 503 `PUBLISHING_NOT_CONFIGURED`.

## 9. Installation sur alwaysdata

1. `.env` du serveur (jamais dans le dépôt) :
   ```
   BRAND_HUB_GITHUB_TOKEN=          # jeton GitHub « fine-grained » : dépôt tytobrandhub seul, Contents: Read and write
   BRAND_HUB_REPOSITORY=desmond8500/tytobrandhub
   BRAND_HUB_BRANCH=main
   BRAND_HUB_PUBLIC_URL=https://tytobrand.netlify.app
   BRAND_HUB_NETLIFY_TOKEN=         # facultatif : suivi du déploiement par l'API Netlify
   BRAND_HUB_NETLIFY_SITE_ID=       # facultatif
   ```
2. `php artisan migrate --force` (tables `brand_hub_tokens`, `brand_hub_jobs`), puis `php artisan config:cache`.
3. Limites PHP du site (alwaysdata → Sites → Configuration PHP) : `upload_max_filesize = 100M`, `post_max_size = 140M`
   (le JSON Base64 grossit d'un tiers), `max_execution_time = 300`, `memory_limit = 512M`. `/health` affiche les limites
   réellement appliquées.
4. La tâche planifiée `schedule:run` (déjà en place) lance chaque minute `brand-hub:process` : reprise d'un travail resté
   en attente, échec des travaux bloqués plus de 30 minutes, nettoyage de `storage/app/brand-hub`.
5. Netlify doit être relié au dépôt GitHub (déploiement à chaque commit sur `main`).

## 10. Annotations des maquettes

Retour de l'intégration Dash4 vers la conception, pour que les maquettes restent à jour. Fichier public
`public/annotations.json` du Brand Hub (jamais de données clients), affiché sur le site à côté de chaque maquette.

```json
{
  "id": "ann-0001",
  "asset_id": "040",
  "scope": {"studio": "mobile-terrain", "platform": "mobile", "screen": "home"},
  "kind": "deviation",
  "status": "open",
  "title": "Bouton « + » central doré",
  "body": "Dash4 garde le « + » doré validé ; la maquette le montre vert.",
  "dash4": {"repo": "dash4-mobile", "version": "0.17.0", "commit": "f8de0ea", "page": "/accueil"},
  "author": "Claude (Dash4)",
  "created_at": "2026-12-12T22:40:00+00:00"
}
```

- `kind` : `implemented` (intégré tel quel), `deviation` (Dash4 diffère : mettre la maquette à jour ou contester),
  `missing-data` (la maquette montre une donnée que Dash4 n'a pas), `request` (maquette à créer ou à modifier).
- `status` : `open`, `resolved`, `wont-fix` ; à la résolution : `resolution` (texte) et `resolved_in_version`
  (version de la maquette qui la règle).
- `asset_id` vise une maquette ; sans maquette, `scope` (studio, platform, screen, theme) vise un ensemble.
- Côté Dash4, Claude écrit aussi les annotations directement dans le dépôt du Brand Hub (même format).

## 11. Serveur MCP (ChatGPT, Claude…)

Point d'entrée MCP, transport « Streamable HTTP » sans état (POST JSON-RPC, réponse JSON, pas de flux SSE) :
`https://api.dash4.yonkou.info/api/v1/brand-hub/mcp`.

Outils : `list_mockups`, `get_mockup` (image jointe avec `include_image`), `list_annotations` (lecture) ;
`add_annotation`, `update_annotation`, `upload_mockup` (dry run par défaut ; fichier en `content_base64` ou `file_url`),
`get_publication` (suivi). Les outils passent par les mêmes contrôles que l'API (types, SVG/PDF actifs, idempotence, 10 écritures/min).

Connexion :
- **Adresse secrète** (ChatGPT, qui n'accepte qu'OAuth ou « sans authentification ») :
  `BRAND_HUB_MCP_KEY` dans le `.env` (32 caractères au moins, ex. `php -r "echo bin2hex(random_bytes(24));"`),
  puis dans ChatGPT l'adresse `https://api.dash4.yonkou.info/api/v1/brand-hub/mcp/<clé>` en mode « No authentication ».
  La clé fait partie de l'adresse : la traiter comme un mot de passe (elle peut apparaître dans les journaux du serveur web) ;
  pour la changer, modifier le `.env` et refaire `php artisan config:cache`.
- **Jeton Bearer** (jeton d'envoi ou clé partagée) sur `/mcp`, pour les clients qui envoient un en-tête.
- **Accès libre** : `BRAND_HUB_ACCESS=open` (tout) ou `read` (outils de lecture seulement).

`file_url` n'accepte que des adresses HTTPS des hôtes de `BRAND_HUB_FETCH_HOSTS`
(défaut `oaiusercontent.com,openai.com`), sans redirection, 20 Mio au plus.

Dans ChatGPT : Réglages → Applications/Connecteurs → Avancé → Mode développeur, puis créer une application avec l'adresse
secrète. Selon l'offre ChatGPT, un connecteur personnel peut être limité à la lecture ; les écritures (envoi, annotations)
demandent une offre qui autorise les actions d'écriture.

## 12. Informations à transmettre à ChatGPT

- URL : `https://api.dash4.yonkou.info/api/v1/brand-hub` (une fois déployé ; vérifier `GET /health`).
- Authentification : `Authorization: Bearer <jeton d'envoi>`. Le jeton est remis hors du chat (gestionnaire de mots de passe,
  réglage secret d'une action personnalisée). Ne jamais demander ni coller de jeton GitHub dans un chat.
- Formats : PNG, JPEG, WebP, SVG passif, PDF sans contenu actif ; archives `tyto-public-v1` et `manifest-v1`.
- Limites : celles de `/health`.
- Envoi direct depuis ChatGPT : l'action doit pouvoir transmettre les octets (multipart, ou JSON `content_base64`).
  L'API ne télécharge pas de fichier depuis une URL ; un environnement qui ne sait pas joindre les octets d'un fichier
  ne pourra pas publier par cette API seule.
