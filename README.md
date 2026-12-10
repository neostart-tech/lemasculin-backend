# Le Masculin — API (Laravel 12)

Backend réécrit pour répondre à **toutes** les routes du front Nuxt (commit 045e816) : `/auth`, `/public`, `/me`, `/admin`, `/orders`, `/stock` (115 routes).
Paiement des commandes : **faux prestataire** (aucun vrai agrégateur choisi), remplaçable.

## Installation
```
cp .env.example .env        # puis régler DB_*, APP_URL, FRONTEND_URL, SEED_ADMIN_*
php artisan key:generate
php artisan migrate:fresh --seed   # ATTENTION : efface la base (le schéma est entièrement nouveau)
php artisan storage:link           # images envoyées (soins, produits, galerie, articles)
php artisan serve
php artisan test                   # 70 tests (SQLite en mémoire)
```
Le compte gérant vient de `SEED_ADMIN_EMAIL` / `SEED_ADMIN_PASSWORD` (.env) : changez le mot de passe. `SEED_DEMO_DATA=true` ajoute soins, produits, zones et un employé de démo (mot de passe affiché une fois en console) — jamais en production.
Front : `NUXT_PUBLIC_ADMIN_MOCK=false`, `NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8000/api` (+ les `*_FROM_API=true` pour lire le catalogue public depuis l'API).

## Rôles
`admin` (gérant), `employee` (équipe), `client` (compte en ligne). Le serveur applique les droits : l'employé ne voit aucun montant, seulement les rendez-vous/passages du jour et les commandes qui lui sont attribuées ; utilisateurs, rapports, factures, forfaits (écriture), suppressions et réglages = gérant. `POST /auth/login` refuse un compte qui passe par la mauvaise page (`audience`), avec le même message qu'un mauvais mot de passe.

## Paiement simulé
- `PAYMENT_DRIVER=fake`, `FAKE_PAYMENT_MODE=manual|success|failure` (`success`/`failure` : résultat immédiat ; `manual` : page de simulation `GET /api/dev/payments/{reference}` avec boutons Payer/Échec).
- L'état d'une commande ne change que par le webhook signé (HMAC `FAKE_PAYMENT_SECRET`), jamais par le navigateur ; idempotent ; stock restitué en cas d'échec/annulation.
- Sans navigateur : `php artisan payments:fake {reference} {success|failure}`.
- Le front n'accepte que `/paiement/…`, `/mon-espace/…` ou `https://…` comme `payment_url`. En dev (URL http) il renvoie vers la fiche de la commande. Pour suivre la page de simulation, patcher `app/utils/orders.ts` (`paymentTarget`) :
  `if (url && (/^https:\/\/[^\s]+$/i.test(url) || (import.meta.dev && /^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?\/api\/dev\/payments\/[\w-]+$/.test(url)))) return { external: true, url }`
- Brancher un vrai agrégateur plus tard : une classe `App\Payments\PaymentProvider` (initiate + verifyWebhook) inscrite dans `config/payments.php`.

## Points à savoir
- Téléphones normalisés (sans espaces ni +228) à l'enregistrement et à la recherche.
- Les avis envoyés par le site sont créés « en attente » (le front n'a pas d'écran de modération : `PATCH /api/admin/reviews/{id}` {status} existe).
- Une commande payée ne crée pas de facture automatiquement (le gérant la crée via /admin/invoices avec order_id).
- Pas de `test_link` ni de jeton dans les réponses de mot de passe oublié ; lien valable 60 min envoyé par e-mail (configurer MAIL_* en production).
- Non testé sur MySQL ici (tests en SQLite) : lancer `migrate:fresh --seed` sur MySQL avant de commencer.
