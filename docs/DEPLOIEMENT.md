# Déploiement de l'API sur alwaysdata

Cible : `https://api.dash4.yonkou.info`, hébergement mutualisé alwaysdata.
Mise à jour **manuelle** en SSH (voir section 5) ; les étapes 1 à 4 ne se font qu'une seule fois.

---

## 1. Préparer le compte alwaysdata

1. **PHP** : *Environnement > PHP* → version **8.5** (ou 8.4).
2. **Base de données** : *Bases de données > MySQL* → créer une base (ex. `<compte>_dash4`) et un utilisateur. alwaysdata fournit MariaDB, compatible.
3. **SSH** : *Accès distant > SSH* → activer l'accès SSH de l'utilisateur.

## 2. Récupérer le code sur le serveur

Se connecter en SSH (`ssh <compte>@ssh-<compte>.alwaysdata.net`), puis :

```bash
cd ~
git clone https://github.com/desmond8500/dash4-api.git
cd dash4-api
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Modifier `.env` (`nano .env`) :

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.dash4.yonkou.info
LOG_LEVEL=warning

DB_CONNECTION=mariadb
DB_HOST=mysql-<compte>.alwaysdata.net
DB_DATABASE=<compte>_dash4
DB_USERNAME=<compte>
DB_PASSWORD=...

FRONTEND_URLS=https://dash4.yonkou.info,https://mobile.dash4.yonkou.info

ADMIN_EMAIL=votre@email
ADMIN_PASSWORD=un-mot-de-passe-solide
```

Puis :

```bash
php artisan migrate --force --seed   # crée les tables, les 7 profils et l'administrateur
php artisan storage:link
php artisan optimize
```

Une fois connecté une première fois, **vider `ADMIN_PASSWORD`** dans `.env`.

> Si le dépôt passe en privé, ajouter une clé de déploiement (*Deploy key*) sur GitHub pour que le serveur puisse faire `git fetch`.

## 3. Déclarer le site

*Web > Sites > Ajouter un site* :
- **Adresses** : `api.dash4.yonkou.info`
- **Type** : PHP
- **Répertoire racine** : `/dash4-api/public`
- **HTTPS** : certificat Let's Encrypt automatique

Côté DNS de `yonkou.info` : faire pointer `api.dash4` vers alwaysdata (enregistrements indiqués dans *Domaines*, ou domaine géré directement par alwaysdata).

Vérifier : `https://api.dash4.yonkou.info/api/v1/health` doit répondre `{"status":"ok",…}`.

## 4. Tâches de fond

- **Tâche planifiée** (*Avancé > Tâches planifiées*), toutes les minutes :
  `cd /home/smi/www/projets/dash4-api && php artisan schedule:run`
- **File d'attente** (PDF, e-mails) — au choix :
  - *Avancé > Services* : commande `php /home/smi/www/projets/dash4-api/artisan queue:work --sleep=3 --tries=3 --max-time=3600` (relancée automatiquement par alwaysdata) ;
  - ou une tâche planifiée toutes les minutes : `cd /home/smi/www/projets/dash4-api && php artisan queue:work --stop-when-empty`.

- **TYTO Brand Hub** (envoi des maquettes) : réglages `BRAND_HUB_*` du `.env`, limites PHP d'envoi et jetons
  (`php artisan brand-hub:token create "Nom"`) — voir `docs/BRAND_HUB_UPLOAD_API.md`, § 9. La reprise des envois
  passe par la tâche planifiée ci-dessus (`brand-hub:process` chaque minute).

## 5. Mettre à jour l'API (à chaque nouvelle version)

En SSH sur alwaysdata :

```bash
cd /home/smi/www/projets/dash4-api
git pull
composer install --no-dev --optimize-autoloader
php artisan optimize:clear      # oublie l'ancienne liste des routes et la config en cache
php artisan migrate --force
php artisan db:seed --class=RolesAndPermissionsSeeder --force
php artisan storage:link        # une seule fois suffit (logos des clients)
php artisan optimize
```

**Si `composer install` répond « Required package … is not present in the lock file »** : un nouveau paquet a été ajouté à `composer.json` (par exemple `barryvdh/laravel-dompdf` pour les PDF des devis, le 18/11). Le `composer.lock` du serveur n'est pas suivi par git : on y ajoute seulement ce paquet, sans toucher aux autres :

```bash
composer update nom/du-paquet --with-all-dependencies --no-dev --optimize-autoloader
```

Vérifier : `git log -1 --oneline` montre le dernier commit de `main`, et `php artisan route:list --path=api/v1` liste les routes attendues.

Le déploiement automatique par SSH n'est pas utilisé (choix du 18/11/2026).

## 6. Envoi des e-mails (devis)

L'envoi d'un devis par e-mail part tout de suite (pas de file d'attente). Dans le `.env` du serveur, avec une adresse créée dans l'interface alwaysdata (E-mails → Adresses) :

```
MAIL_MAILER=smtp
MAIL_HOST=smtp-smi.alwaysdata.net
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=devis@yonkou.info
MAIL_PASSWORD=(mot de passe de cette adresse)
MAIL_FROM_ADDRESS=devis@yonkou.info
MAIL_FROM_NAME="${APP_NAME}"
```

Puis `php artisan optimize`. Les réponses du client arrivent à l'utilisateur qui a envoyé le devis (adresse de réponse).

## 7. Boîte mail des demandes (réception)

Dash4 relève une adresse dédiée (par exemple `demandes@yonkou.info`) toutes les 5 minutes, par la tâche planifiée
`schedule:run` déjà en place. Créer l'adresse dans l'administration alwaysdata (Adresses e-mail), puis dans le `.env` :

```
INBOX_HOST=imap.alwaysdata.com
INBOX_PORT=993
INBOX_ENCRYPTION=ssl
INBOX_USERNAME=demandes@yonkou.info
INBOX_PASSWORD=le mot de passe de cette adresse
INBOX_ADDRESS=demandes@yonkou.info
```

Puis `php artisan optimize:clear && php artisan optimize`, et un essai : `php artisan inbox:fetch`.
Les messages relevés sont marqués « lus » sur le serveur de mail ; ils restent dans la boîte.

## 8. Mot de passe oublié, sauvegardes, relances

- **Mot de passe oublié** : l'e-mail part avec les réglages `MAIL_…` (§ 6). Le lien mène au front web : `WEB_URL=https://dash4web.netlify.app` (ou le domaine du web) dans le `.env`.
- **Sauvegardes** : `php artisan backup:run` chaque nuit à 2 h 30 (base), le dimanche avec les fichiers, par la tâche planifiée `schedule:run` (§ 4). Rangées dans `storage/app/private/backups`, gardées `BACKUP_KEEP_DAYS` jours (14 par défaut). Les télécharger régulièrement depuis la page **Sauvegardes** du web et les garder ailleurs.
  Restauration de la base : `gunzip < dash4-base-AAAAMMJJ-HHMMSS.sql.gz | mysql -h HOTE -u UTILISATEUR -p BASE`.
- **Relances de paiement** : `php artisan invoices:remind` chaque matin à 8 h 30. Paliers et envoi automatique au client dans **Entreprise et paramètres** (désactivé par défaut).
- **Visites de maintenance** : créées chaque matin par `contracts:check` (7 h), un mois avant la date prévue.
- Après une mise à jour qui ajoute une permission (ici `backups.manage`), relancer `php artisan db:seed --class=RolesAndPermissionsSeeder --force`.

## 9. Imprimantes réseau : scans et impressions

L'API tourne sur l'hébergement mutualisé et ne voit pas le réseau local du bureau. C'est donc l'imprimante qui
**envoie** ses scans au serveur, et le serveur lui **envoie** les impressions par e-mail. Les imprimantes se
déclarent dans le web : **Administration → Imprimantes** (permission `printing.manage`).

### Scans : au choix, par e-mail ou par FTP (ou les deux)

Relevés toutes les 5 minutes par `schedule:run` (`php artisan scans:fetch`), ou tout de suite avec le bouton
« Relever maintenant » de la page **Scans**. Chaque fichier n'est importé qu'une fois.

**Scan vers e-mail** (toutes les multifonctions savent le faire) : créer une adresse dédiée dans alwaysdata
(par exemple `scans@yonkou.info`), la donner comme destinataire dans la page de réglage de l'imprimante
(carnet d'adresses / « Numériser vers e-mail »), puis dans le `.env` :

```
SCANS_HOST=imap.alwaysdata.com
SCANS_PORT=993
SCANS_ENCRYPTION=ssl
SCANS_USERNAME=scans@yonkou.info
SCANS_PASSWORD=le mot de passe de cette adresse
SCANS_ADDRESS=scans@yonkou.info
```

Dans la fiche de l'imprimante, renseigner **l'adresse d'expédition des scans** (celle que l'imprimante met en
« De : ») : Dash4 reconnaît alors l'imprimante qui a scanné.

**Scan vers FTP** : dans alwaysdata, *Accès distant → FTP*, créer un compte FTP pour l'imprimante avec pour
racine un dossier hors du site, par exemple `/home/COMPTE/scans`. Le renseigner dans l'imprimante
(« Numériser vers FTP » : serveur `ftp-COMPTE.alwaysdata.net`, identifiant et mot de passe du compte FTP), puis :

```
SCANS_DROP_PATH=/home/COMPTE/scans
```

Plusieurs imprimantes : chacune dépose dans son sous-dossier (`/home/COMPTE/scans/accueil`…) et on indique ce
sous-dossier (`accueil`) dans sa fiche. Formats acceptés : PDF, JPEG, PNG, TIFF, WebP, HEIC, 20 Mo au plus.
Les fichiers importés sont retirés du dossier.

Puis `php artisan optimize:clear && php artisan optimize`, et un essai : `php artisan scans:fetch`.
Les scans arrivent dans la page **Scans** du web, où on les rattache à un projet, un journal d'intervention,
un devis… (ils deviennent des documents de la fiche) ; on peut aussi les prendre depuis l'onglet Documents d'une fiche.

### Impression

- **Depuis le poste** (toujours possible) : le bouton « Imprimer » ouvre la fenêtre d'impression du navigateur,
  qui propose les imprimantes installées sur l'ordinateur, réseau comprises. Rien à régler sur le serveur.
- **Par e-mail** (impression à distance, sans pilote) : activer le service d'impression par e-mail du fabricant
  (HP ePrint, Epson Connect, Brother, Canon…) et reporter l'adresse de l'imprimante (ex. `xxxx@hpeprint.com`)
  dans sa fiche. Il faut les réglages `MAIL_…` (§ 6), et autoriser l'adresse d'expédition `MAIL_FROM_ADDRESS`
  dans le service du fabricant s'il filtre les expéditeurs. Le bouton « Page d'essai » de la fiche vérifie l'envoi.

Après la mise à jour, relancer `php artisan migrate --force` et
`php artisan db:seed --class=RolesAndPermissionsSeeder --force` (permissions `printing.print`, `printing.scan`, `printing.manage`).

## 10. Serveur local de secours (Dash4 Desktop)

L'application de bureau **Dash4 Desktop** (dépôt `dash4-desktop`, Windows et Linux) garde au bureau une copie de Dash4
et la fait tourner pendant une coupure d'internet (niveau 1 : consultation seule).

- Elle se connecte avec un compte **administrateur** (permission `backups.manage`) et copie régulièrement :
  - la base : `GET /api/v1/local-server/database` (SQL compressé, créé à la demande, jamais gardé sur le serveur) ;
  - les fichiers : `GET /api/v1/local-server/files` (liste avec taille et date) puis `GET /api/v1/local-server/files/{disk}/{chemin}`
    pour ce qui a changé (les sauvegardes ne sont pas copiées).
- Sur le poste du bureau, l'API tourne avec `DASH4_READ_ONLY=true` : les lectures, la connexion et la déconnexion passent,
  toute modification répond 503 « Mode local — consultation seule » et chaque réponse porte l'en-tête `X-Dash4-Mode: local`.
  `GET /api/v1/health` renvoie `mode: local` ou `online`.
- Pour lire les informations bancaires chiffrées, le poste doit connaître la même `APP_KEY` que le serveur principal
  (à saisir dans les réglages de Dash4 Desktop ; elle y est stockée chiffrée).
- Rien à configurer sur alwaysdata : ne jamais mettre `DASH4_READ_ONLY` sur le serveur principal.

## DashCAD (éditeur de plans)

`public/dashcad/` contient DashCAD et son pont Dash4, copiés depuis `dash4-shared` (`npm run dashcad:copy -- ../dash4-api/public/dashcad`).
Ils sont servis tels quels par Apache, avec les en-têtes de `public/dashcad/.htaccess` : DashCAD a besoin de scripts dans la
page, et seul le site web (`https://dash4.yonkou.info`, `https://dash4web.netlify.app`) peut l'afficher dans une iframe (`frame-ancestors`). Une autre adresse
du site web (essai, nouveau domaine) : l'ajouter à `frame-ancestors`. Vérifier après déploiement :
`curl -sI https://api.dash4.yonkou.info/dashcad/index.html | grep -i content-security` (mod_headers actif).
