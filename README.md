# Marinduqueño's Litson Manok – Business Intelligence and Decision Support System

A Laravel 12 + PostgreSQL web application for a commissary-based, multi-branch Litson Manok business.
Calauan Plaza is the commissary: the supplier brings fresh chicken and marinade there, it marinates them, grills its own,
and delivers marinated chicken to Dayap Palengke and San Pablo City.

Capstone of Group 13, Polytechnic University of the Philippines – Calauan Campus.

The system runs locally (`php artisan serve`) with PostgreSQL on the same computer. It is not hosted online.

## What it does

| Area | Who | What |
|---|---|---|
| Dashboard | everyone | Today's grilled / sold / marinated chicken per branch; staff see only their branch |
| Branch page | staff, owner | Production, inventory (add for verification, use with a reason), receiving deliveries, end-of-day sales count and cash count |
| Summary (BI) | owner | KPIs for a chosen period, Holt-Winters forecast with backtest, inventory health with branch filter and branch comparison, branch performance and estimated profit, cash differences, recommended actions, CSV export |
| Verify | owner | Approve or reject staff stock entries; see stock used by staff, missing reports, delivery differences |
| Deliveries | owner | Supplier delivery days for the commissary (Calauan Plaza) and marinated-chicken delivery schedules for the other branches; how many fresh chickens to buy and marinate; how many marinated chickens to send; dispatch and cancel |
| Commissary | owner | Calauan Plaza's stock = the commissary stock: supplier purchases and costs, marinated batches, stock corrections |
| Pricing | owner | Whole and half prices with history |
| Staff | owner | Create staff accounts (the only way to get one), reset passwords, switch off or delete accounts, manage branches; **Access log** tab: logins, logouts, failed attempts and account changes; mark as reviewed, export to Excel, print, clear |

Every page shows a live clock (Philippine time) in the yellow strip under the menu, and a sun/moon switch for light and dark mode.

There is **no public sign-up**. The owner creates each staff account on the Staff page and gives the
person their username and first password; they change it on "My password".

## Tech stack

| Layer | Technology |
|---|---|
| Framework | Laravel 12 (PHP 8.2+) |
| Database | PostgreSQL (`capstone_db`) |
| Frontend | Blade, Bootstrap 5, Chart.js (served locally from `public/vendor`), fonts in `public/fonts` |

## Setup

1. `composer install`
2. `copy .env.example .env` and `php artisan key:generate`
3. Create an empty database `capstone_db` in PostgreSQL and set `DB_USERNAME` and `DB_PASSWORD` in `.env`
   (`.env` holds the real password and is never committed)
4. `php artisan migrate` then `php artisan db:seed` (branches + first owner/staff accounts)
5. In pgAdmin, run `capstone_extras.sql` (audit trigger, low-stock function, roles and privileges)
6. `php artisan serve` and open http://127.0.0.1:8000
7. Log in with the first owner account created by the seeder and **change the password right away** (My password)

Demo data for the defense (8 weeks, all branches; **deletes operational data**, use a copy of the database):

```bash
php artisan db:seed --class=DemoDataSeeder
```
Demo logins (**local demo only** – never use these passwords on a real or online system):
`owner/owner123`, `staff/staff123` (Calauan), `staff2/staff123` (Dayap), `staff3/staff123` (San Pablo).

Tests use a separate database (they wipe it): create `capstone_test` once, then `php artisan test`.

Forgot the owner password? On the computer where the system runs: `php artisan owner:password`.

Backup and restore check: `powershell -ExecutionPolicy Bypass -File .\backup_restore.ps1`.
Backups are saved in `backups/`, which is listed in `.gitignore` and never uploaded, because a backup contains
every record and account in the database.

## Main routes

| Route | Who | Purpose |
|---|---|---|
| `GET /login`, `POST /login`, `POST /logout` | public / any | Log in and out |
| `GET/POST /account/password` | any | Change your own password |
| `GET /` | any | Dashboard |
| `GET /branch/{id}` | staff of that branch, owner | Branch page (`?date=` picks the end-of-day date) |
| `POST /add-production`, `/add-inventory`, `/use-inventory` | staff, owner | Daily inputs |
| `POST /deliveries/{id}/receive`, `/eod`, `/cash` | staff, owner | Receiving and end of day |
| `POST /production/{id}/delete`, `/inventory/adjust` | owner | Corrections |
| `GET /summary`, `GET /summary/export` | owner | BI dashboard (`?branch=&days=`), CSV export (`?type=eod|branches|inventory`) |
| `/owner/verify`, `/owner/pricing`, `/owner/deliveries`, `/owner/commissary`, `/owner/staff` | owner | Owner pages |

## Database

```mermaid
erDiagram
    BRANCHES ||--o{ USERS : "staff of"
    BRANCHES ||--o{ PRODUCTION : has
    BRANCHES ||--o{ INVENTORY : has
    BRANCHES ||--o{ INVENTORY_LOG : has
    BRANCHES ||--o{ INVENTORY_REQUESTS : has
    BRANCHES ||--o{ STOCK_ADJUSTMENTS : has
    BRANCHES ||--o{ SALES : has
    BRANCHES ||--o{ EOD_REPORTS : has
    BRANCHES ||--o{ CASH_REPORTS : has
    BRANCHES ||--o{ DELIVERY_SCHEDULES : has
    BRANCHES ||--o{ DELIVERIES : receives
    DELIVERIES ||--o{ DELIVERY_ITEMS : contains
    EOD_REPORTS ||--o{ SALES : writes
    PRODUCTION ||--o| INVENTORY_LOG : "uses marinated chicken"
    PRODUCTS ||--o{ PRICE_HISTORY : has
    USERS ||--o{ PRODUCTION : records
    USERS ||--o{ INVENTORY_LOG : uses
    USERS ||--o{ LOGIN_ACTIVITY : "access log"

    BRANCHES { int branch_id PK  varchar branch_name  varchar location  varchar description  varchar photo }
    USERS { bigint id PK  varchar username  varchar role  int branch_id FK  bool is_active  timestamp last_login_at  timestamp deleted_at }
    LOGIN_ACTIVITY { bigint activity_id PK  bigint user_id FK  varchar username  varchar event  varchar ip  varchar device  timestamp created_at }
    PRODUCTION { int production_id PK  int branch_id FK  date production_date  int actual_quantity  int raw_used  bigint recorded_by FK }
    INVENTORY { int inventory_id PK  int branch_id FK  varchar item_name  int stock_qty  int reorder_level }
    INVENTORY_LOG { int log_id PK  int branch_id FK  varchar item_name  int qty_used  date log_date  bigint used_by FK  varchar reason  int production_id FK }
    INVENTORY_REQUESTS { int request_id PK  int branch_id FK  varchar item_name  int qty  varchar status  bigint requested_by FK  bigint reviewed_by FK }
    STOCK_ADJUSTMENTS { int adjustment_id PK  int branch_id FK  varchar item_name  int old_qty  int new_qty  varchar reason }
    EOD_REPORTS { int eod_id PK  int branch_id FK  date report_date  int whole_sold  int half_sold  decimal wasted  decimal carried_in  decimal expected_sales }
    CASH_REPORTS { int cash_id PK  int branch_id FK  date report_date  decimal cash_on_hand  decimal opening_cash  decimal ewallet_sales  decimal discounts  decimal expenses }
    SALES { int sale_id PK  int branch_id FK  date sale_date  varchar product  int quantity  decimal total_amount  int eod_id FK }
    PRODUCTS { int product_id PK  varchar code  decimal chicken_equiv  decimal price }
    PRICE_HISTORY { int history_id PK  int product_id FK  decimal old_price  decimal new_price }
    DELIVERY_SCHEDULES { int schedule_id PK  int branch_id FK  smallint day_of_week  time delivery_time }
    DELIVERIES { int delivery_id PK  int branch_id FK  date delivery_date  varchar status }
    DELIVERY_ITEMS { int delivery_item_id PK  int delivery_id FK  varchar item_name  int qty_sent  int qty_received }
    MARINATIONS { int marination_id PK  int branch_id FK  date marination_date  int chickens  int marinade_used  decimal unit_cost }
    COMMISSARY_PURCHASES { int purchase_id PK  date purchase_date  varchar supplier  varchar item_name  int qty  decimal unit_cost }
```

Constraints: primary and foreign keys on every table, `CHECK` rules so stock, quantities and money can
never go negative, one end-of-day and one cash count per branch per day, unique item names per branch.

## Project structure (MVC)

| Part | Location |
|---|---|
| Routes | `routes/web.php` |
| Controllers | `AuthController`, `BranchController`, `OwnerController`, `StaffController`, `SummaryController` |
| Middleware | `RequireRole` (owner pages), `EnsureAccountActive` (switched-off accounts, last active, audit user) |
| Services | `InventoryService` (branch stock), `CommissaryService`, `Forecaster` (Holt-Winters), `DeliveryPlanner`, `SummaryService` |
| Models | `app/Models/` |
| Views | `resources/views/` |
| Migrations / seeders | `database/migrations`, `database/seeders` |
| Tests | `tests/Unit` (`ForecasterTest`, `HelpersTest`), `tests/Feature` (`OperationsTest`, `CommissaryRulesTest`) |

## Group members

- Larona, Trish Anne

- Cervantes, Chrissa Mae

- Alvarez, Timothy
