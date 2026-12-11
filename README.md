# EventFlow : billetterie associative

Application complète de billetterie développée dans le cadre du module
**Développement intégré** (BUT 3). Elle combine une API Symfony, une interface
Angular et plusieurs intégrations afin de gérer le parcours d'inscription,
paiement, émission et contrôle des billets.

## Fonctionnalités livrées

| Domaine | Fonctionnalités |
|---|---|
| Inscriptions | Jauge concurrentielle, places restantes, doublons interdits, annulation |
| Paiements | Stripe Checkout en mode test, webhook signé et idempotent, expiration des paiements abandonnés |
| Billets | Ticket unique, PDF, QR code, téléchargement sécurisé, envoi par mail |
| Asynchrone | RabbitMQ, worker Messenger, reprises SMTP et file des messages en échec |
| Contrôle | PWA Angular, scan QR avec la caméra, gestion des droits scanner/admin |
| Authentification | JWT local et SSO OpenID Connect via Keycloak |
| Qualité | Tests PHPUnit et Vitest, Playwright, smoke test Docker, CI GitHub Actions |
| Production | Images Docker dédiées, GHCR, compose de production et déploiement sur VM |

Les détails des exercices réalisés sont disponibles dans les
[fiches tickets](docs/tickets/).

| Brique | Techno | URL en local |
|---|---|---|
| Front | Angular 22 | http://localhost:4200 |
| API + doc OpenAPI | Symfony 7.4 LTS + API Platform 5 | http://localhost:8000/api/docs |
| Base de données | PostgreSQL 16 (branche `sqlite` : SQLite) | `localhost:5432` (eventflow / eventflow) |
| File de messages | RabbitMQ 4 | http://localhost:15672 (guest / guest) |
| Boîte mail de dev | Mailpit | http://localhost:8025 |

Comptes de démo : `user@eventflow.test` et `admin@eventflow.test`, mot de passe `password`.
Compte bénévole de contrôle : `scanner@eventflow.test`, mot de passe `password`. Connectez-vous puis ouvrez **Contrôle** pour scanner un billet (caméra disponible sur `localhost` ou en HTTPS).
La base de démonstration comprend aussi des réservations fictives sur quelques événements ; les places restantes les prennent en compte.

---

## Démarrage

Prérequis : **Git** et **Docker Desktop** (ou Docker Engine + Compose v2). Rien d'autre : ni PHP, ni Node, ni Postgres sur votre machine.

```bash
git clone <url-du-depot> eventflow
cd eventflow
docker compose up
```

Le premier lancement prend 3 à 5 minutes (téléchargement des images, `composer install`, `npm ci`).
C'est prêt quand http://localhost:4200 affiche la page de connexion.

Le conteneur `api` prépare tout seul, à chaque démarrage :
dépendances, clés JWT, attente de la base, migrations, files RabbitMQ, données de démo.

### Windows

- Activez le backend **WSL 2** dans Docker Desktop.
- Pour de meilleures performances, clonez le dépôt **dans WSL** (`\\wsl$\Ubuntu\home\...`) plutôt que dans `C:\`.
- Fins de ligne et droits d'exécution : l'image Docker répare elle-même `docker-entrypoint.sh`, et `.gitattributes` force les fins de ligne LF. Récupérez quand même le projet avec **`git clone`** plutôt qu'en ZIP : un ZIP ne permet pas de récupérer les mises à jour (`git pull`) ni de pousser votre travail.

### macOS : base de données capricieuse ? Branche `sqlite`

Si PostgreSQL pose problème (conteneur qui redémarre en boucle, volume corrompu, puce Apple Silicon...), utilisez la branche `sqlite` :

```bash
git checkout sqlite
docker compose down -v      # repart de zéro
docker compose up
```

Sur cette branche, la base est un simple fichier SQLite géré par l'API : il n'y a plus de service `database`. Tout le reste est identique (RabbitMQ, Mailpit, front, CI).
⚠️ **Choisissez une branche et restez-y** : les migrations Doctrine ne sont pas compatibles entre PostgreSQL et SQLite. Pour changer de branche, repartez de zéro avec `docker compose down -v`.

### Ports déjà utilisés ?

Copiez `.env.example` en `.env` (à la racine) et changez les ports concernés.

---

## Architecture

```mermaid
flowchart LR
    B[Navigateur] -->|:4200| F[front<br/>Angular dev server]
    F -->|proxy /api| A[api<br/>Symfony + API Platform<br/>FrankenPHP]
    A --> DB[(database<br/>PostgreSQL)]
    A -->|dépose des messages| Q[[rabbitmq]]
    Q --> W[worker<br/>messenger:consume]
    A --> E[registrations-expirer<br/>nettoyage chaque minute]
    W -->|SMTP| M[mailpit]
    W --> DB
    S[Stripe] -.->|webhook, via stripe CLI<br/>profil "stripe"| A
```

- **front** : en dev, le serveur Angular relaie `/api/*` vers l'API ([proxy.conf.js](front/proxy.conf.js)), donc pas de souci de CORS.
- **api** : FrankenPHP = serveur web + PHP dans un seul conteneur. Le code est monté depuis `./api`, et les modifications sont prises en compte sans redémarrage.
- **worker** : même image que l'API. Il traite les messages asynchrones (mails, génération des billets PDF...) et redémarre automatiquement s'il plante.
- **registrations-expirer** : libère chaque minute les places des paiements abandonnés depuis plus de 30 minutes. Stripe expire aussi la session Checkout après ce délai.
- **Authentification** : `POST /api/login` renvoie un JWT. Le front le stocke et l'[intercepteur](front/src/app/core/auth.interceptor.ts) l'ajoute à chaque appel `/api`. En cas de 401, retour à la page de connexion.

### Où est quoi

```
api/
  src/Entity/                     événements, utilisateurs, inscriptions et accusés Stripe
  src/Service/                    inscriptions, paiements, billets PDF et QR codes
  src/Message/                    message Messenger de génération des billets
  src/MessageHandler/             traitement asynchrone des billets
  src/Controller/                 santé, inscriptions et webhook Stripe
  src/Command/SeedCommand.php     données de démo (app:seed)
  src/Command/MailTestCommand.php test de la chaîne mail asynchrone
  src/Controller/HealthController.php   /health : à enrichir (robustesse)
  config/packages/security.yaml   firewalls JWT
  config/packages/messenger.yaml  files async / failed, routage des messages
  migrations/                     migrations Doctrine
  tests/Api/                      tests d'API (exemple à imiter)
front/
  src/app/core/                   AuthService, intercepteur JWT, guard
  src/app/events/                 liste des événements
  src/app/login/                  page de connexion
docs/tickets/                     ce que vous devez construire
.github/workflows/ci.yml          pipeline CI
compose.yaml                      tous les services
```

---

## Raccourcis `make`

Un [Makefile](Makefile) regroupe les commandes courantes. Tapez `make` pour la liste complète.

```bash
make up                                  # démarre tout et affiche les URL
make down                                # arrête (les données sont conservées)
make reset                               # ⚠ repart de zéro (base comprise)
make logs s=worker                       # logs d'un service
make entity n=Registration               # crée / modifie une entité
make migration && make migrate           # génère puis applique une migration
make component n=events/event-detail     # crée un composant Angular
make require p=stripe/stripe-php         # ajoute une dépendance PHP
make test                                # tous les tests
make ci                                  # lint + tests, comme la CI
```

**`make` sous Windows** : il n'est pas installé par défaut. Deux options :
- travailler dans **WSL** (recommandé, voir plus haut) : `sudo apt install make` ;
- ou l'installer pour Git Bash : `winget install ezwinports.make`, puis lancer les commandes depuis **Git Bash** (pas PowerShell).

Sans `make`, toutes les commandes restent utilisables telles quelles (section suivante).

## Commandes utiles

Toutes les commandes PHP s'exécutent **dans le conteneur** :

```bash
docker compose exec api php bin/console              # liste des commandes Symfony
docker compose exec api php bin/console make:entity  # créer / modifier une entité
docker compose exec api php bin/console make:migration
docker compose exec api php bin/console doctrine:migrations:migrate
docker compose exec api composer require stripe/stripe-php
docker compose exec api php bin/phpunit              # tests API
docker compose exec api vendor/bin/php-cs-fixer fix  # corrige le style PHP

docker compose exec front npm test -- --watch=false  # tests front
docker compose exec front npm run lint               # lint front
docker compose exec front npm install <paquet>       # ajouter une dépendance front

docker compose exec api php bin/console app:mail:test moi@test.fr   # mail via RabbitMQ -> Mailpit
docker compose exec api php bin/console app:registrations:expire-pending # libère les paiements abandonnés
docker compose exec api php bin/console messenger:failed:show       # messages en échec
docker compose exec api tail -f var/log/dev.log                     # logs Symfony

docker compose logs -f worker      # suivre le worker
docker compose stop rabbitmq       # simuler une panne... puis observer !
docker compose down -v             # tout supprimer, base comprise (repartir de zéro)
```

**Autocomplétion dans l'IDE** : `vendor/` vit dans un volume Docker (bien plus rapide). Pour que VS Code / PhpStorm voient les classes Symfony, faites une copie locale : `docker compose cp api:/app/vendor ./api/`. Le dossier est ignoré par Git, refaites la copie après un `composer require`.

### Tester l'API à la main

Swagger UI : http://localhost:8000/api/docs. Appelez `POST /api/login`, copiez le `token`, puis cliquez sur **Authorize**.

```bash
TOKEN=$(curl -s -X POST localhost:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"user@eventflow.test","password":"password"}' | jq -r .token)
curl -s localhost:8000/api/events -H "Authorization: Bearer $TOKEN"
```

---

## Tests et CI

| | Outil | Base utilisée |
|---|---|---|
| API | PHPUnit + `ApiTestCase` d'API Platform | SQLite jetable (`var/test.db`), recréée à chaque test |
| Front | Vitest (via `ng test`) | appels HTTP simulés |

La CI ([.github/workflows/ci.yml](.github/workflows/ci.yml)) lance trois jobs à chaque push :

1. **api** : style PHP, validation de la config Symfony et du mapping Doctrine, tests.
2. **front** : ESLint + Prettier, tests, build de production.
3. **smoke** : `docker compose up` sur une machine vierge, puis login, liste des événements, front et envoi d'un mail via RabbitMQ. **C'est exactement la démo finale.** Si ce job est vert, votre projet démarre depuis un clone propre.

---

## Dépannage

| Symptôme | Piste |
|---|---|
| `api` reste « starting » longtemps | Premier `composer install` en cours : `docker compose logs -f api` |
| `exec docker-entrypoint: no such file` | Image construite avant la correction des fins de ligne : `docker compose build --no-cache api`, puis `docker compose up` |
| `\r: command not found` dans un script lancé à la main | Fichier converti en CRLF par l'éditeur ou par Git : `git config --global core.autocrlf input`, puis re-cloner |
| `Permission denied` sur `./bin/console` | Utilisez `php bin/console ...` (c'est ce que font le Makefile et Docker) |
| La page Angular ne se recharge pas | La détection de changements par polling peut prendre 2 s. Sinon, `docker compose restart front` |
| Les mails n'arrivent pas | `docker compose logs worker` et http://localhost:15672 (file `messages`) |
| Postgres redémarre en boucle (Mac) | Branche `sqlite`, voir plus haut |

---

## Déploiement de production (ticket 4D)

Les images de production sont séparées des images de développement :
`api/Dockerfile.prod` installe les dépendances Composer sans `require-dev`, et
`front/Dockerfile.prod` compile Angular puis sert les fichiers statiques avec Caddy.
Le Caddy du front relaie aussi `/api/*` vers l'API sur le réseau Docker.

1. Copiez `.env.prod.example` vers `.env.prod` et remplacez **tous** les secrets
   et URL d'exemple. Utilisez des mots de passe URL-safe pour PostgreSQL et RabbitMQ,
   ou encodez-les dans `DATABASE_URL` et `MESSENGER_TRANSPORT_DSN`.
2. Configurez un fournisseur SMTP réel dans `MAILER_DSN`. Ne mettez jamais les
   secrets dans le dépôt ou dans une image.
3. La première commande valide la configuration sans démarrer de service :

   ```bash
   docker compose --env-file .env.prod -f compose.prod.yaml config
   ```

4. Pour construire localement et lancer la stack :

   ```bash
   docker compose --env-file .env.prod -f compose.prod.yaml up -d --build --wait
   ```

   L'API applique les migrations et crée sa paire de clés JWT dans un volume
   Docker persistant ; aucun compte de démonstration n'est créé en production.
   Sauvegardez le volume `jwt_prod_keys` avec la base : les tokens dépendent de
   sa clé privée.
5. Pour déployer depuis GHCR, publiez les paquets `eventflow-api` et
   `eventflow-front` (le workflow CI les construit après le smoke test sur `main`
   et les tags `v*`). Rendez-les publics ou connectez le serveur à `ghcr.io`
   avec un jeton `read:packages`, puis lancez :

   ```bash
   docker compose --env-file .env.prod -f compose.prod.yaml pull
   docker compose --env-file .env.prod -f compose.prod.yaml up -d --wait
   ```

Le front est exposé en HTTP sur `FRONT_PORT` (8080 par défaut) : placez-le derrière
un proxy HTTPS ou un load balancer TLS avant de l'exposer sur Internet. Stripe
reste en mode test dans cette application ; configurez uniquement des clés
`sk_test_...` et `whsec_...`. Le profil Stripe de développement n'est pas inclus
dans la stack de production : configurez l'URL publique du webhook dans Stripe.

### Déploiement réel sur une VM

Le workflow [deploy.yml](.github/workflows/deploy.yml) peut déployer automatiquement
la version publiée sur une VM Linux possédant Docker Engine, Docker Compose v2,
Git et SSH. Dans GitHub, créez l'environnement `production` puis les secrets
suivants :

| Secret | Contenu |
|---|---|
| `DEPLOY_HOST` | Nom DNS ou adresse IP publique de la VM |
| `DEPLOY_PORT` | Port SSH (22 par défaut) |
| `DEPLOY_USER` | Utilisateur SSH propriétaire de la VM |
| `DEPLOY_SSH_KEY` | Clé privée SSH dédiée au déploiement |
| `DEPLOY_KNOWN_HOSTS` | Sortie de `ssh-keyscan` pour la VM |
| `DEPLOY_PATH` | Répertoire du dépôt sur la VM, par exemple `/opt/eventflow` |
| `PROD_ENV` | Contenu complet de `.env.prod` |

Après avoir installé le dépôt et ouvert le port du front (`8080/tcp`), déclenchez
**Deploy production** dans l'onglet Actions avec `workflow_dispatch`, ou poussez un
tag `vX.Y.Z`. Le workflow récupère exactement le commit, téléverse le compose et
les secrets, tire les images GHCR puis vérifie `/health`.

Placez un reverse proxy HTTPS devant `FRONT_PORT` (Caddy, Nginx ou un load balancer).
Dans Stripe, configurez l'endpoint public exact :

```text
https://events.example.com/api/webhooks/stripe
```

Sélectionnez l'événement `checkout.session.completed`, puis copiez le secret
`whsec_...` dans `STRIPE_WEBHOOK_SECRET` de `PROD_ENV`. Un envoi de test Stripe
doit répondre `200` et apparaître dans les logs de l'API. Gardez l'utilisateur
déployeur sans accès interactif et sauvegardez les volumes `database_prod_data`
et `jwt_prod_keys` avant toute migration ou restauration.

## État des bonus

| Bonus | État |
|---|---|
| PWA de contrôle avec scan QR | Livré |
| Synchronisation hors-ligne des scans | Non implémenté |
| Parcours Playwright Stripe + mail | Livré |
| SSO Keycloak | Livré |
| Images de production et publication GHCR | Livré |
| Déploiement automatisé sur VM | Livré |

### SSO avec Keycloak (ticket 4C)

Keycloak démarre dans un profil Docker séparé afin de ne pas ralentir la stack
locale habituelle :

```bash
docker compose --profile keycloak up -d --wait
```

Le realm `eventflow` est importé automatiquement depuis
`keycloak/eventflow-realm.json`. Les comptes disponibles sont :

| Compte | Mot de passe | Rôles |
|---|---|---|
| `user@eventflow.test` | `password` | `ROLE_USER` |
| `scanner@eventflow.test` | `password` | `ROLE_SCANNER` |
| `admin@eventflow.test` | `password` | `ROLE_ADMIN`, `ROLE_SCANNER` |

Ouvrez http://localhost:4200/login puis choisissez **Se connecter avec
Keycloak**. Le navigateur est redirigé vers
http://localhost:8180/realms/eventflow avec PKCE. Après retour sur `/callback`,
le jeton `access_token` est envoyé à l'API Symfony, qui vérifie la signature
RS256 sur les JWKS Keycloak et convertit les rôles realm en rôles Symfony.

Pour simuler une panne :

```bash
docker compose stop keycloak
```

Une nouvelle connexion affiche un message explicite sur l'écran de connexion.
Une redirection ou un callback Keycloak échoue côté navigateur avec le même
message; les appels API utilisant un token déjà émis renvoient `503` si les clés
JWKS ne sont plus disponibles.

### Tests E2E Playwright

Le scénario [checkout-and-mail.spec.ts](front/e2e/checkout-and-mail.spec.ts) couvre :

- une connexion valide ;
- un échec d'authentification ;
- une inscription gratuite, sa persistance dans l'API puis son annulation ;
- une inscription payante, Stripe Checkout en mode test et la réception du billet dans Mailpit.

Avec la stack Docker démarrée :

```bash
docker compose up -d --wait
docker compose --profile stripe up -d stripe

cd front
npm ci
npx playwright install chromium
npm run test:e2e
```

Configurez `STRIPE_API_KEY=sk_test_...` dans `.env` à la racine et les clés
Stripe dans `api/.env.local` pour rejouer localement le paiement. Le job `e2e`
de la CI démarre la même stack, attend Mailpit et publie les rapports Playwright
en cas d'échec.
