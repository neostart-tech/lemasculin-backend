# LeMasculin — Backend API

> API REST pour la gestion d'un studio de beauté masculine.  
> Construit avec **Laravel 11** · **Laravel Sanctum** · **MySQL**

---

## 📋 Table des matières

1. [Présentation](#présentation)
2. [Prérequis & Installation](#prérequis--installation)
3. [Authentification](#authentification)
4. [Endpoints API](#endpoints-api)
   - [Auth](#1--auth)
   - [Clients](#2--clients)
   - [Catégories Clients](#3--catégories-clients)
   - [Services](#4--services)
   - [Réservations](#5--réservations)
   - [Plans d'Abonnement](#6--plans-dabonnement)
   - [Abonnements](#7--abonnements)
   - [Paiements](#8--paiements)
   - [Caisse Journalière](#9--caisse-journalière)
   - [Employés](#10--employés)
   - [Permissions](#11--permissions)
   - [Rapports](#12--rapports)
   - [Statistiques Dashboard](#13--statistiques-dashboard)
   - [Alertes](#14--alertes)
   - [Notifications](#15--notifications)
   - [Stock (Inventaire)](#16--stock-inventaire)
   - [Parrainages](#17--parrainages)
   - [Paramètres du Site](#18--paramètres-du-site)
5. [Tableau des accès](#tableau-des-accès)

---

## Présentation

**LeMasculin Backend** est une API JSON qui centralise toute la logique métier d'un studio de soin masculin :
gestion des clients, réservations, abonnements, paiements, stock, parrainages, statistiques et paramétrage du site.

---

## Prérequis & Installation

```bash
# 1. Cloner le dépôt
git clone https://github.com/votre-org/lemasculin-backend.git
cd lemasculin-backend

# 2. Installer les dépendances
composer install

# 3. Configurer l'environnement
cp .env.example .env
php artisan key:generate

# 4. Configurer la base de données dans .env
# DB_DATABASE=lemasculin
# DB_USERNAME=root
# DB_PASSWORD=...

# 5. Migrer et seeder
php artisan migrate --seed

# 6. Lancer le serveur
php artisan serve
```

---

## Authentification

L'API utilise **Laravel Sanctum** (token Bearer).

Toutes les routes protégées nécessitent le header :
```
Authorization: Bearer {votre_token}
```

Les rôles disponibles sont :
| Rôle | Accès |
|------|-------|
| `admin` | Accès total |
| `manager` | Accès total sauf certaines actions système |
| `employee` | Accès opérationnel (réservations, clients, stock…) |

---

## Endpoints API

> **Base URL** : `http://localhost:8000/api`

---

### 1 · Auth

#### `POST /auth/login`
Authentifie un utilisateur et retourne un token Sanctum.

> 🌐 **Public** — Aucun token requis

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `email` | string | ✅ | Email de connexion |
| `password` | string | ✅ | Mot de passe |
| `device_name` | string | ✅ | Nom de l'appareil (ex : `web-chrome`) |

**Réponse `200` :**
```json
{
  "token": "1|abc123...",
  "user": { "id": 1, "name": "Admin", "email": "admin@lemasculin.com" }
}
```

---

#### `GET /auth/me`
Retourne le profil de l'utilisateur connecté avec ses données d'employé.

> 🔒 **Authentifié**

**Réponse `200` :**
```json
{
  "id": 1,
  "name": "Admin",
  "email": "admin@lemasculin.com",
  "employee": { ... }
}
```

---

#### `POST /auth/logout`
Révoque le token actuel.

> 🔒 **Authentifié**

**Réponse `200` :**
```json
{ "message": "Token deleted successfully." }
```

---

### 2 · Clients

> 🔒 Authentifié · Tous les rôles

#### `GET /clients`
Liste paginée des clients avec leur catégorie.

**Paramètres (query string) :**
| Paramètre | Type | Description |
|-----------|------|-------------|
| `search` | string | Recherche sur prénom, nom ou téléphone |
| `per_page` | integer | Résultats par page (défaut : 15) |

---

#### `POST /clients`
Crée un nouveau client.

**Réponse `201` :** Objet client créé.

---

#### `GET /clients/{id}`
Détail d'un client avec ses réservations, abonnements et parrainages.

**Réponse `200` :**
```json
{
  "id": 1,
  "first_name": "Jean",
  "last_name": "Dupont",
  "phone": "+22890000000",
  "category": { ... },
  "reservations": [ ... ],
  "subscriptions": [ ... ],
  "referrals": [ ... ]
}
```

---

#### `PUT /clients/{id}`
Met à jour un client. **Réponse `200` :** Objet client mis à jour.

#### `DELETE /clients/{id}`
Supprime un client. **Réponse `204 No Content`.**

---

### 3 · Catégories Clients

> 🔒 Authentifié · Tous les rôles

| Méthode | URL | Description |
|---------|-----|-------------|
| `GET` | `/client-categories` | Liste toutes les catégories |
| `POST` | `/client-categories` | Crée une nouvelle catégorie |
| `GET` | `/client-categories/{id}` | Détail d'une catégorie |
| `PUT` | `/client-categories/{id}` | Met à jour une catégorie |
| `DELETE` | `/client-categories/{id}` | Supprime une catégorie |

---

### 4 · Services

> 🔒 Authentifié · Tous les rôles

#### `GET /services`
Liste les services actifs (`is_active = true`).

#### `POST /services`
Crée un nouveau service.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `name` | string | ✅ | Nom du service |
| `price` | numeric | ✅ | Prix (≥ 0) |
| `duration_minutes` | integer | ✅ | Durée en minutes (≥ 1) |

**Réponse `201` :** Objet service créé.

#### `PUT /services/{id}`
Met à jour un service. **Réponse `200`.**

#### `DELETE /services/{id}`
Supprime un service. **Réponse `204 No Content`.**

---

### 5 · Réservations

> 🔒 Authentifié · Tous les rôles

#### `GET /reservations`
Liste paginée triée par date planifiée, avec client, service et employé.

**Paramètres (query string) :**
| Paramètre | Type | Description |
|-----------|------|-------------|
| `date` | date | Filtre par date (ex : `2025-03-25`) |
| `status` | string | `pending` · `confirmed` · `done` · `cancelled` |
| `per_page` | integer | Résultats par page (défaut : 15) |

#### `POST /reservations`
Crée une réservation. Le `total_price` est calculé automatiquement depuis le service.

**Réponse `201` :** Objet réservation créé.

#### `GET /reservations/{id}`
Détail avec client, service, employé et paiement.

#### `PATCH /reservations/{id}/status`
Met à jour uniquement le statut d'une réservation.

**Corps :** Voir `UpdateStatusRequest`.  
**Réponse `200` :** Objet réservation mis à jour.

#### `DELETE /reservations/{id}`
Supprime/annule une réservation. **Réponse `204 No Content`.**

---

### 6 · Plans d'Abonnement

> 🔒 Authentifié · Tous les rôles

#### `GET /subscription-plans`
Liste les plans actifs (`is_active = true`).

#### `POST /subscription-plans`
Crée un nouveau plan.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `name` | string | ✅ | Nom du plan (max : 100 car.) |
| `price` | numeric | ✅ | Prix (≥ 0) |
| `duration_days` | integer | ✅ | Durée en jours (≥ 1) |

**Réponse `201` :** Objet plan créé.

#### `PUT /subscription-plans/{id}`
Met à jour un plan. **Réponse `200`.**

---

### 7 · Abonnements

> 🔒 Authentifié · Tous les rôles

#### `GET /subscriptions`
Liste paginée des abonnements avec client et plan.

**Paramètres (query string) :**
| Paramètre | Type | Description |
|-----------|------|-------------|
| `status` | string | `active` · `expired` · `cancelled` |

#### `POST /subscriptions`
Assigne un plan à un client. La `end_date` et les `remaining_uses` sont calculés automatiquement.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `client_id` | integer | ✅ | ID du client |
| `subscription_plan_id` | integer | ✅ | ID du plan |
| `start_date` | date | ✅ | Date de début |

**Réponse `201` :** Objet abonnement créé.

#### `POST /subscriptions/{id}/cancel`
Résilie un abonnement (statut → `cancelled`). **Réponse `200`.**

---

### 8 · Paiements

> 🔒 Authentifié · Tous les rôles

#### `GET /payments`
Liste paginée des transactions récentes avec le client.

#### `POST /payments`
Enregistre un paiement (traitement via `PaymentService`).

**Corps :** Voir `StorePaymentRequest`.  
**Réponse `201` :** Objet paiement créé.

#### `GET /payments/{id}`
Détail d'une transaction avec client et réservation associés.

---

### 9 · Caisse Journalière

#### `POST /daily-accounts`
Ouvre ou retrouve le registre de caisse du jour.

> 🔒 Authentifié · Tous les rôles

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `opening_balance` | numeric | ❌ | Solde d'ouverture (défaut : 0) |

**Réponse `201` :** Objet compte journalier (ouvert ou existant).

---

#### `GET /daily-accounts`
Historique paginé des clôtures journalières.

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

---

#### `POST /daily-accounts/close/{id}`
Clôture le registre et calcule les écarts.

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `actual_cash` | numeric | ✅ | Montant réel en caisse (≥ 0) |
| `notes` | string | ❌ | Notes de clôture |

**Réponse `200` :** Objet clôturé avec `total_income`, `expected_cash`, `difference`.

---

### 10 · Employés

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

| Méthode | URL | Description |
|---------|-----|-------------|
| `GET` | `/employees` | Liste le personnel avec compte utilisateur |
| `POST` | `/employees` | Ajoute un nouveau membre du personnel |
| `GET` | `/employees/{id}` | Profil avec permissions et logs d'accès |
| `PUT` | `/employees/{id}` | Met à jour les données d'un employé |

---

### 11 · Permissions

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

#### `POST /permissions`
Assigne une permission à un employé.

---

### 12 · Rapports

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

#### `GET /reports`
Historique paginé des rapports générés, avec l'auteur.

#### `POST /reports/generate`
Génère un rapport de revenus pour une période donnée.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `start_date` | date | ✅ | Date de début |
| `end_date` | date | ✅ | Date de fin (≥ start_date) |

**Réponse `201` :** Objet rapport généré.

#### `GET /reports/{id}`
Détail d'un rapport spécifique.

---

### 13 · Statistiques Dashboard

> 🔒 Authentifié · 🛡️ **Admin / Manager uniquement**

#### `GET /stats/dashboard`
Retourne les métriques clés de performance pour le tableau de bord (via `StatService`).

**Réponse `200` :** Objet JSON avec les indicateurs agrégés (revenus, réservations, clients actifs, etc.).

---

### 14 · Alertes

> 🔒 Authentifié · Tous les rôles

#### `GET /alerts`
Liste paginée des alertes système (20 par page).

**Paramètres (query string) :**
| Paramètre | Type | Description |
|-----------|------|-------------|
| `unread` | any | Si présent, ne retourne que les alertes non lues |

#### `POST /alerts/{id}/read`
Marque une alerte comme lue (remplit `read_at`). **Réponse `200`.**

#### `POST /alerts/read-all`
Marque toutes les alertes non lues comme lues.

**Réponse `200` :**
```json
{ "message": "All alerts marked as read." }
```

---

### 15 · Notifications

> 🔒 Authentifié · Tous les rôles

#### `GET /notifications`
Liste paginée des notifications de l'utilisateur connecté.

#### `POST /notifications/{id}/read`
Marque une notification comme lue.

**Réponse `200` :**
```json
{ "message": "Notification marked as read." }
```

---

### 16 · Stock (Inventaire)

> 🔒 Authentifié · Tous les rôles

#### `GET /stock`
Liste tous les articles de l'inventaire, triés par nom.

#### `POST /stock`
Crée un nouvel article dans l'inventaire.

**Corps :** Voir `StoreStockRequest`.  
**Réponse `201` :** Objet article créé.

#### `GET /stock/{id}`
Article avec son historique de mouvements et les employés associés.

#### `POST /stock/move`
Enregistre un mouvement d'entrée ou de sortie.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `stock_item_id` | integer | ✅ | ID de l'article |
| `quantity` | numeric | ✅ | Quantité déplacée |
| `type` | string | ✅ | `in` (entrée) ou `out` (sortie) |
| `reason` | string | ❌ | Raison du mouvement |
| `employee_id` | integer | ❌ | Employé responsable |
| `reservation_id` | integer | ❌ | Réservation associée |
| `notes` | string | ❌ | Notes complémentaires |

**Réponse `201` :** Objet mouvement enregistré.

---

### 17 · Parrainages

> 🔒 Authentifié · Tous les rôles

#### `GET /referrals`
Liste paginée des parrainages avec parrain et filleul.

#### `POST /referrals`
Crée un nouveau parrainage.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `referrer_id` | integer | ✅ | ID du client parrain |
| `referree_id` | integer | ❌ | ID du client filleul |
| `code` | string | ✅ | Code unique de parrainage |
| `points_awarded` | integer | ❌ | Points attribués (≥ 0) |

**Réponse `201` :** Objet parrainage créé.

#### `POST /referrals/{id}/convert`
Finalise un parrainage (via `ReferralService::convertReferral`).

**Réponse `200` :** Objet parrainage converti.

---

### 18 · Paramètres du Site

> 🔒 Authentifié · Tous les rôles

#### `GET /site/settings/{group?}`
Retourne les paramètres d'un groupe donné (défaut : `general`).

**Exemple :** `GET /site/settings/contact`

#### `POST /site/settings`
Crée ou met à jour un paramètre du site.

**Corps :**
| Champ | Type | Requis | Description |
|-------|------|:------:|-------------|
| `key` | string | ✅ | Clé du paramètre |
| `value` | mixed | ✅ | Valeur du paramètre |
| `type` | string | ❌ | Type de donnée (défaut : `string`) |
| `group` | string | ❌ | Groupe (défaut : `general`) |

**Réponse `200` :** Objet paramètre créé ou mis à jour.

#### `GET /site/pages`
Retourne toutes les pages statiques du site.

---

## Tableau des accès

| Groupe | Route(s) | Accès |
|--------|----------|-------|
| Login | `POST /auth/login` | 🌐 Public |
| Me · Logout | `GET /auth/me` · `POST /auth/logout` | 🔒 Connecté |
| Clients · Catégories · Services | `/clients/*` · `/client-categories/*` · `/services/*` | 🔒 Connecté |
| Réservations | `/reservations/*` | 🔒 Connecté |
| Abonnements · Plans | `/subscriptions/*` · `/subscription-plans/*` | 🔒 Connecté |
| Paiements | `/payments/*` | 🔒 Connecté |
| Caisse — ouverture | `POST /daily-accounts` | 🔒 Connecté |
| Alertes · Notifications | `/alerts/*` · `/notifications/*` | 🔒 Connecté |
| Stock · Parrainages · Site | `/stock/*` · `/referrals/*` · `/site/*` | 🔒 Connecté |
| Caisse — historique & clôture | `GET /daily-accounts` · `POST /daily-accounts/close/{id}` | 🛡️ Admin / Manager |
| Employés · Permissions | `/employees/*` · `POST /permissions` | 🛡️ Admin / Manager |
| Rapports · Statistiques | `/reports/*` · `GET /stats/dashboard` | 🛡️ Admin / Manager |

---

> 📅 Documentation mise à jour le **25 mars 2026**
