# Le Masculin — API

API du site du salon de beauté pour hommes **Le Masculin** (Laravel 12, PHP 8.2 ou plus, MySQL).
Elle répond à toutes les routes du front Nuxt (`lemasculin-frontend`) : site public, espace client, administration, boutique et commandes.

> Le paiement des commandes est **simulé** (faux prestataire) tant que l'agrégateur de paiement n'est pas choisi. Rien n'est réellement encaissé. Voir « Paiement ».

## 1. Installer en local

Prérequis : PHP 8.2+, Composer, MySQL démarré.

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Ouvrez `.env` et réglez :

| Variable | Rôle |
|---|---|
| `DB_*` | connexion MySQL (créez la base `lemasculindb`) |
| `APP_URL` | adresse de l'API, ex. `http://127.0.0.1:8000` |
| `FRONTEND_URL` | adresse du front, ex. `http://localhost:3000` (liens des e-mails) |
| `SEED_ADMIN_EMAIL`, `SEED_ADMIN_PASSWORD` | compte du gérant créé au premier lancement (**mot de passe solide obligatoire**) |
| `SEED_DEMO_DATA` | `true` = soins, produits et zones d'exemple + un employé de démo (jamais en production) |
| `MAIL_MAILER` | `log` en local : le lien « mot de passe oublié » est écrit dans `storage/logs/laravel.log` |

Puis :

```bash
php artisan migrate:fresh --seed   # crée toutes les tables (ATTENTION : efface la base)
php artisan storage:link           # rend visibles les images envoyées
php artisan serve                  # API sur http://127.0.0.1:8000
php artisan test                   # 70 tests, base SQLite en mémoire (n'utilise pas votre MySQL)
```

Avec `SEED_DEMO_DATA=true`, le mot de passe de l'employé de démo (`employe.demo@lemasculin.tg`) est affiché **une seule fois** à la fin du seed.

## 2. Brancher le front

Dans le `.env` du front :

```
NUXT_PUBLIC_ADMIN_MOCK=false
NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8000/api
NUXT_PUBLIC_SERVICES_FROM_API=true      # idem pour OPENING_HOURS, SITE, GALLERY, PACKAGES,
                                        # CLUB, ARTICLES, REVIEWS, MESSAGES
```

Relancez `npm run dev` après avoir changé le `.env`.

## 3. Comptes et droits

| Rôle | Qui | Ce qu'il peut faire |
|---|---|---|
| `admin` | gérant | tout |
| `employee` | équipe | rendez-vous et passages **du jour**, ses commandes attribuées, clients ; **aucun montant** ; ni suppression, ni réglages, ni rapports |
| `client` | compte en ligne | son espace, ses commandes, ses adresses |

- Les droits sont appliqués **côté serveur** : le front n'est jamais la seule protection.
- Connexion par e-mail ou téléphone. Un compte d'équipe ne peut pas se connecter par la page des clients, ni l'inverse (même message d'erreur qu'un mauvais mot de passe).
- Les numéros de téléphone sont normalisés (sans espaces ni `+228`).
- Mot de passe oublié : le lien est envoyé par e-mail (valable 60 minutes) et n'est jamais renvoyé dans la réponse de l'API.

## 4. Où se trouve quoi

```
routes/api.php            routes d'authentification + chargement des modules
routes/modules/           catalogue, contenu, personnes/facturation, boutique, espace client
app/Http/Controllers/     Admin/  Public/  Me/  Payments/  Auth/
app/Services/             règles métier (créneaux, parrainage, abonnements, factures, commandes…)
app/Payments/             prestataires de paiement (fake pour l'instant)
app/Support/              outils communs (pagination, images, téléphones)
database/migrations/      schéma complet de la base
database/seeders/         gérant, horaires par défaut, données de démo
tests/Feature/            un fichier de tests par domaine
config/                   booking.php (créneaux), payments.php, reviews.php
```

Format des réponses : erreurs de validation `422 { message, errors: { champ: [messages] } }` ; listes `{ data: [...], meta: { current_page, last_page, per_page, total } }`.

## 5. Paiement des commandes (simulé)

Réglages dans `.env` :

| Variable | Valeurs |
|---|---|
| `PAYMENT_DRIVER` | `fake` (seul prestataire pour l'instant) |
| `FAKE_PAYMENT_MODE` | `manual` (par défaut) : le paiement attend ; `success` / `failure` : résultat immédiat |
| `FAKE_PAYMENT_SECRET` | secret de signature du webhook (long et aléatoire) |
| `FAKE_PAYMENT_PAGES` | `true` en local seulement : active la page de simulation |

Fonctionnement :
- L'état d'une commande ne change **que** par le webhook signé du prestataire, jamais par le navigateur. Le traitement est idempotent (un même événement reçu deux fois ne compte qu'une fois) et le stock est rendu en cas d'échec ou d'annulation.
- En mode `manual`, la page `GET /api/dev/payments/{reference}` propose « Payer » / « Échec ».
- Sans navigateur : `php artisan payments:fake {reference} {success|failure}`.
- Le front n'ouvre que les adresses de paiement en `https://…`, `/paiement/…` ou `/mon-espace/…`. En local (`http://`), il renvoie vers la fiche de la commande : utilisez `FAKE_PAYMENT_MODE=success`, la commande artisan ci-dessus, ou adaptez `paymentTarget` dans `app/utils/orders.ts` du front pour accepter l'adresse de simulation en développement.

**Brancher le vrai agrégateur plus tard :** créer une classe qui implémente `App\Payments\PaymentProvider` (`initiate` pour créer le paiement, `verifyWebhook` pour vérifier la notification), l'inscrire dans `config/payments.php`, puis régler `PAYMENT_DRIVER`. Le reste (commandes, stock, webhook) ne change pas.

## 6. Mise en production — liste de contrôle

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` et `FRONTEND_URL` aux vraies adresses.
- [ ] `SEED_DEMO_DATA=false`, `FAKE_PAYMENT_PAGES=false`, `FAKE_PAYMENT_SECRET` long et aléatoire.
- [ ] `SEED_ADMIN_EMAIL` / `SEED_ADMIN_PASSWORD` définis (mot de passe solide), à changer après la première connexion.
- [ ] `MAIL_*` configuré (sinon aucun lien de réinitialisation n'est envoyé).
- [ ] `composer install --no-dev --optimize-autoloader`, puis `php artisan migrate --seed --force` et `php artisan storage:link`.
- [ ] Le serveur web pointe sur le dossier `public/`.
- [ ] **Le schéma de base de données est entièrement nouveau** : décider quoi faire des données de l'ancienne base avant de migrer (`migrate:fresh` efface tout).
- [ ] **Ne pas encaisser de vrais clients tant que le paiement est simulé.**

## 7. Points à savoir

- Les avis déposés sur le site sont publiés tout de suite ; le gérant les supprime depuis l'admin si besoin. `REVIEWS_AUTO_PUBLISH=false` les met en attente (`PATCH /api/admin/reviews/{id}` avec `{ "status": "published" }` pour les publier).
- Une commande payée ne crée pas de facture automatiquement : le gérant la crée dans l'admin (`/admin/invoices`, avec `order_id`).
- Les images envoyées sont stockées dans `storage/app/public` (d'où `storage:link`) et réduites automatiquement (480 px, 960 px).
- Tests : `php artisan test`. Ils tournent sur SQLite ; lancez aussi `migrate:fresh --seed` sur MySQL après chaque changement de schéma.