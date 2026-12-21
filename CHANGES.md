# Capstone update: panel recommendations (Dec 2026)

## What changed, per recommendation

| Panel recommendation | Where it is in the system |
|---|---|
| **Predictive algorithm** | `app/Services/Forecaster.php`: Holt-Winters exponential smoothing (level + damped trend + day-of-week seasonality). It fits its own α, β, γ by grid search and is checked with a 7-day backtest against the old 7-day average. Used on the Summary page (forecast, accuracy, model card) and for raw-chicken demand per branch. |
| **Branch filter in Inventory Health** | Summary → Inventory Health: branch, status and item-search filters on the table itself. |
| **Branch comparison for inventory health** | Summary → "Inventory Health — Branch Comparison": health score per branch, OK/Low/Critical counts, average days of cover, most urgent item, pending entries, a stacked chart, and an item × branch stock matrix. |
| **When do you deliver raw chicken** | Owner → Deliveries: delivery days and time per branch, plus a **Delivery Plan** that predicts when each branch runs out and how many raw chickens to send (`app/Services/DeliveryPlanner.php`). Staff see the next delivery at the top of their branch page. |
| **Staff inputs inventory, owner verifies** | Staff stock entries become *pending* (`inventory_requests`). Owner → Verify: approve, reject with a reason, or approve all. Stock changes only on approval. Owner entries still apply right away and are logged as approved. |
| **Staff inputs cash** | Branch → End of Day → Cash Count (cash in drawer + cash paid out). It is compared with the sales count right away. |
| **Staff receives production and inventory stock** | Owner dispatches from the commissary (Deliveries page). Staff confirm on Branch → Deliveries what actually arrived. Stock is added then, and any difference shows on the owner's Verify page. Production now uses up the same number of raw chickens. |
| **Pricing setup: whole and half** | Owner → Pricing: whole and half prices with change history. Each EOD report saves the price used that day. |
| **EOD: how many sold** | Branch → End of Day: whole sold + half sold → expected cash, chickens sold (half = 0.5), leftover. It writes to `sales`, so revenue and sell-through on the Summary come from real counts. |

Also:
- Staff now choose their branch when registering and can only open that branch (owners see all).
- The timezone is `Asia/Manila`, so "today" matches the store's day.
- `SummaryController` now uses `SummaryService`. Before, the same code was duplicated.

## Install on your machine

See "Review fixes (Dec 21, 2026)" below for the current install steps.

## Demo data for the defense (optional)

```bash
php artisan db:seed --class=DemoDataSeeder
```
This simulates 8 weeks for all three branches, ending yesterday. It **deletes** existing production, sales, inventory, delivery, EOD and cash data, and it asks for confirmation first. Use a copy of the database, not the real one.
Logins: `owner/owner123`, `staff/staff123` (Calauan), `staff2/staff123` (Dayap), `staff3/staff123` (San Pablo).

## Tests

```sql
CREATE DATABASE capstone_test;   -- once
```
```bash
php artisan test
```
`phpunit.xml` now points tests to `capstone_test`. Before, tests would have used `capstone_db`, and `RefreshDatabase` would wipe it.
There are 32 tests: the forecaster (weekday pattern, beats the moving average, missing days) and every workflow (accounts, verification, stock use and corrections, commissary, deliveries, EOD, cash, pricing, branch access, summary, export).

## Explaining the forecast in the defense

1. **Why not the old method?** The old forecast repeated the average of the last 7 days, so it could not see that weekends sell more or that sales are growing.
2. **Holt-Winters** keeps three running estimates, each updated every day:
   - **level**: the normal daily volume
   - **trend**: whether volume is going up or down (damped by φ = 0.9, so long forecasts do not run away)
   - **season**: how much each weekday is above or below normal

   The forecast for a day = level + trend + that weekday's adjustment.
3. **α, β, γ** (0–1) control how fast each estimate reacts to new data. The system tries 200 combinations and keeps the one with the smallest one-step-ahead error on the history.
4. **Validation**: the last 7 days are hidden, forecast from the rest, and compared with what really happened (MAPE/MAE). The old method gets the same test. Both numbers appear on the Summary page. On the demo data, Holt-Winters error is about a third of the moving average's.
5. **From prediction to decision (prescriptive)**:
   - recommended delivery = forecast demand between this delivery and the next + safety stock (1.65 × forecast error × √days, about a 95% service level) − raw chicken still left when the truck arrives
   - demand = chickens sold + chickens thrown away, because both used up raw chicken
   - commissary purchase = what the next deliveries need − raw chicken already in the commissary
   - the stock-out date comes from subtracting the daily forecast from what is on hand

The model falls back to Holt's linear trend with 4–13 days of history, and to a simple average with fewer than 4.

6. **Missing days**: a day with no end-of-day report is not counted as zero sales (that would make the forecast too low and the delivery too small). It is estimated from the average of the same weekday. A day reported as 0 (store closed) stays 0.

## New / changed files

New: `app/Services/{Forecaster,DeliveryPlanner,InventoryService}.php`, `app/Http/Controllers/OwnerController.php`,
models `Product, PriceHistory, InventoryRequest, DeliverySchedule, Delivery, DeliveryItem, EodReport, CashReport`,
migration `2026_12_09_000001_add_operations_tables.php`, views `layouts/app`, `owner/{verify,pricing,deliveries}`,
`database/seeders/DemoDataSeeder.php`, `tests/Unit/ForecasterTest.php`, `tests/Feature/OperationsTest.php`.

Changed: `routes/web.php`, `BranchController`, `SummaryController`, `SummaryService`, `AuthController`, `User`, `Branch`, `Sale`,
`branch.blade.php`, `summary.blade.php`, `register.blade.php`, `partials/navbar.blade.php`, `public/css/style.css` (navbar fits more links),
`config/app.php` (timezone), `phpunit.xml`, `capstone_extras.sql` (section 5), `DatabaseSeeder` (seeded staff → Calauan).

## Visual redesign

- **Colors from the real stalls:** signboard yellow, brand green, deep leaf green for text, and flame orange used only for things that need action now (entries to verify, raw chicken running out, receiving a delivery).
- **Fonts:** Bitter for headings and numbers, DM Sans for text. They are bundled in `public/fonts` (SIL Open Font License, see the OFL files), so they work without internet.
- **Dashboard:** opens with a yellow "signboard" that greets the user (Magandang umaga / hapon / gabi) and shows today's live numbers. Each branch card shows its photo, today's grilled/sold/raw chicken figures and a raw-chicken status. Staff see only their own branch.
- **Login and register:** split screen, with the signboard on one side and the form on the other.
- **All pages:** one shared layout (`layouts/app.blade.php`), sentence-case headings, a cleaner navbar, recommendations as a list, and charts in the brand colors (`public/js/charts-theme.js`).
- The branch photos were resized to 900 px wide (about 10x smaller), so the dashboard loads faster.

---

# Review fixes (Dec 21, 2026)

## Install on your machine (current)

```bash
php artisan migrate          # adds the new columns/tables only; existing data is kept
php artisan db:seed          # fills branch photos/descriptions, adds missing first accounts (safe to re-run)
```
Then, in pgAdmin, run all of `capstone_extras.sql` again (it is safe to re-run): the audit trigger now records the app user, and section 6 grants privileges on the new tables.

After migrating:
1. Log in as the owner and change the password (click your name > My password).
2. Open **Staff**: every staff account without a branch shows "No branch" and can no longer open any branch. Assign their branch there (or switch the account off).
3. Open **Commissary** and record the raw chicken and supplies currently at the commissary (a purchase with today's date). Deliveries now come out of the commissary stock, so a delivery is refused until the commissary has the stock.
4. On each branch page, set realistic **reorder levels** (Inventory tab, owner only).

## Accounts and security
| Problem found | Fix |
|---|---|
| Anyone could create a staff account for any branch from the login page | **Public sign-up removed** (`/register` is gone). Owner > **Staff** is now the only way to create an account. |
| No way to manage accounts | Staff page: create account (name, username, branch, first password), change branch, reset password, switch an account off. Switched-off accounts cannot log in and are logged out on their next click. Owner can add/rename branches (branch details are no longer hard-coded). |
| Nobody could change their password | **My password** page for every user (click your name in the navbar). |
| Staff with no branch could open every branch | Staff need a branch assigned by the owner; without one they see a notice and cannot open any branch. |
| `/home` showed every branch's totals to staff | Removed (the Summary covers it). |
| Audit trigger recorded only the database login | Each request tells PostgreSQL the app username (`EnsureAccountActive`), and the trigger stores it. |

## Accountability and corrections
| Problem found | Fix |
|---|---|
| "Use stock" had no reason and no name | Staff pick a reason (cooking, packaging, spoiled, damaged, other). Name and reason are saved, and the owner sees all hand-used stock on **Verify** (spoiled/damaged highlighted). |
| Production had no name | Each entry saves who recorded it and how much raw chicken it used. |
| Mistakes could not be undone | Owner can remove a production entry (raw chicken goes back to stock), cancel a delivery that is still on the way (items go back to the commissary), and correct stock after a physical count (saved with reason in `stock_adjustments`). |
| Reorder levels could not be set (all were 10) | Owner sets them per item per branch, and per item at the commissary. |

## End of day and cash
| Problem found | Fix |
|---|---|
| EOD accepted any number (e.g. 900 sold) | Sold + thrown away cannot be more than grilled that day + leftover from the day before. |
| Leftovers and waste were not tracked | EOD has "Thrown away"; the rest carries over to the next day automatically. Summary shows carried in / thrown away / left over and warns about high waste. |
| Cash count showed false differences | Cash count now has change fund, GCash/Maya, and senior/PWD discounts. Difference = (cash − change fund + paid out + GCash/Maya) − (expected − discounts). |
| A missed day could not be filed | Staff can enter today or yesterday; the owner can enter or correct any of the last 60 days. Correcting a day updates the next day's carried-over leftovers. |
| Missing reports went unnoticed | Verify and Summary list missing end-of-day / cash reports for the last 7 days, with a link to enter them. |

## Commissary, cost and profit (new)
- **Commissary** page: record supplier purchases (date, supplier, item, qty, cost each). Stock and a weighted average cost are kept per item.
- Dispatching a delivery takes the items out of the commissary (refused if not enough). Up to 3 extra items per delivery (was 1).
- Delivery plan and Summary say how many raw chickens the commissary should **buy** for the next deliveries, and the estimated cost.
- Summary shows **estimated gross profit** = net sales (after discounts) − cost of what each branch used (production, supplies, spoiled; at the commissary's average cost) − cash paid out.

## Summary (BI) fixes
| Problem found | Fix |
|---|---|
| No date range; KPIs mixed 60 days, 14 days and all-time | **Period filter** (7, 30, 60, 90 days, all time) applied to production totals, sales, profit, branch performance and the EOD table. The forecast always learns from the last 60 days. |
| Sell-through compared all production with sales since EOD started (false "sold only 49%") | Sell-through uses only days that have an end-of-day count, and includes leftovers. |
| Missing EOD days counted as zero sales in the forecast (forecast 24% too low in a test) | Missing days are estimated from the same weekday (`Forecaster::fillGaps`). |
| Week-over-week counted today (not finished) | Compares the last 7 full days with the 7 before. |
| Raw chicken demand used sales only | Demand = sold + thrown away. Today's demand is not counted twice after production is recorded. |
| No export | **Export** menu: end-of-day, branch performance and inventory health as CSV (opens in Excel), and Print / save as PDF. |

## Housekeeping
- Removed: `public/js/script.js` (debug alert), `welcome.blade.php`, `home.blade.php`, `register.blade.php`, `database/database.sqlite`, old session/cache files, `.phpunit.result.cache`; emptied `storage/logs/laravel.log`.
- `README.md` is now the project README (the old one was Laravel's default); `app/README.md` merged into it.
- `UserFactory` matches the users table; `ExampleTest` no longer fails on a fresh test database.
- `backup_restore.ps1` compares every table, not only the first six.
- `capstone_extras.sql` explains that the app uses one database login (roles are for direct database access).
- Demo data covers every feature: commissary purchases, leftovers and waste, change fund, GCash/Maya, discounts, two missing reports, spoiled stock.

New files: `app/Http/Controllers/StaffController.php`, `app/Http/Middleware/EnsureAccountActive.php`, `app/Services/CommissaryService.php`,
models `CommissaryStock, CommissaryPurchase, StockAdjustment`, migration `2026_12_21_000001_add_controls_and_commissary.php`,
views `owner/staff`, `owner/commissary`, `account/password`.

---

# Accounts, clock and access log (Dec 21, 2026)

## Install
```bash
php artisan migrate     # adds users.deleted_at / last_login_at / last_seen_at and the login_activity table
```
Nothing else changes. Existing accounts and records are kept.

## Delete a staff account (Owner > Staff > Edit > Delete account)
- The owner types the staff member's username to confirm. Owner accounts cannot be deleted.
- **No records yet** (e.g. an account made by mistake): removed completely.
- **Has records** (production, stock, end-of-day, cash, deliveries): the account cannot log in and leaves the list,
  but every old record still shows who made it. It is listed under **Deleted accounts** and can be **restored**
  (it comes back switched off). The username stays reserved so old records are never confused with a new person.
- Why not erase it completely? End-of-day counts, cash counts and stock entries point to the person who made them.
  Erasing the account would break that link, and the owner could no longer see who reported a shortage or used stock.

## Live clock on every page
- A yellow strip under the menu shows the date and time (Philippine time) on every page, for the owner and staff,
  and the login page shows it too. It starts from the server's time, so a phone or PC with a wrong clock still shows the right time.
- Files: `resources/views/partials/clock.blade.php`, `public/js/clock.js`.

## Access log (Owner > Staff > Access log tab)
- Records every log in, log out, failed log-in (wrong password or unknown username), blocked log-in (switched-off or
  deleted account), and account changes (created, branch changed, switched on/off, password reset or changed, deleted, restored).
- Each entry: date and time, account, what happened, details, device (e.g. "Chrome on Android") and IP address.
- Filters: account, what happened, period (today and yesterday, 7, 30, 90 days); 40 entries per page.
- The account list shows each person's last login, "online now" / last active, logins in the last 30 days and failed attempts this week.
- A warning appears when someone tries usernames that do not exist (could be someone guessing).
- Files: `app/Models/LoginActivity.php`, migration `2026_12_21_000002_add_access_log_and_account_delete.php`.

## Startup warning removed
`PHP_CLI_SERVER_WORKERS=4` was removed from `.env`. It only works with `php artisan serve --no-reload`, so Laravel showed a warning and ignored it.

---

# Access log actions and dark mode (Dec 21, 2026)

## Install
```bash
php artisan migrate     # adds users.access_reviewed_at
```

## Why the Access log number would not go away (fixed)
The number counted every failed or blocked log-in from the last 7 days, and nothing marked them as seen.
The old "Clear" button only reset the filters, so the number stayed until the attempts were a week old.
Now:
- **Mark as reviewed (N)** clears the number and the warning. The entries stay in the log. The number comes back only for new failed or blocked log-ins.
- **Reset filters** (renamed from "Clear") goes back to all accounts, everything, last 30 days.
- **Clear log…** deletes entries older than 90, 30 or 7 days, or everything. The owner types `CLEAR` to confirm. One "Log cleared" entry is kept, saying how many were deleted, when and by whom.

## Export and print the access log
- **Export to Excel (CSV)**: every entry that matches the current filters (not only the page you see).
- **Print / save as PDF**: opens a clean printable page with the logo, the filters used, and who printed it. The print dialog's "Save as PDF" makes a PDF.

## Dark mode
- A sun/moon switch is in the navbar on every page and on the login page. Click the moon and the knob slides to it; click the sun and it slides back.
- The choice is saved in that browser, so each person (and each device) keeps their own setting, and the page never flashes white while loading.
- Same brand idea on a dark background: deep green-black page, brand green navbar, yellow clock strip, yellow titles and numbers, green buttons and links, orange for urgent items. The dashboard signboard becomes a dark mustard board with yellow lettering.
- Charts switch colors immediately, without reloading.
- Printing and "Save as PDF" always use the light design.
- Files: `resources/views/partials/theme-head.blade.php`, `partials/theme-toggle.blade.php`, `public/js/theme.js`, `public/js/charts-theme.js`, and the "Dark mode" section at the end of `public/css/style.css`.

---

# Clear the access log by date and time (Dec 21, 2026)

No new migration. Owner > Staff > Access log > **Clear log…** now has two ways:
- **By age** (unchanged): entries older than 90, 30 or 7 days, or everything.
- **Pick dates** (new): calendar fields for **From** and **To**, each with an optional time.
  - Without times, the whole days are deleted: from 12:00 AM of the first day to 11:59 PM of the last day.
  - With times, only from that time up to that time (the whole "to" minute is included).
  - Only one time is fine too: e.g. no "from" time means from 12:00 AM of the first day.
  - "To" before "from" is refused. "Remove times" clears both times.
- Before confirming, the box shows how many entries will be deleted, e.g. "Will delete 3 entries (from Dec 19, 2026 11:00 PM to Dec 19, 2026 11:59 PM)".

## Why there is no delete button on each entry
The access log is an audit trail: it is only useful if nobody can quietly remove a single record, for example
a failed log-in or the time a staff member logged in during a cash-shortage dispute. Honest-business practice
(and the accountability principle of the Data Privacy Act of 2012) is that logs are removed only in bulk, and the removal itself stays visible.
So:
- There is no per-entry delete.
- **"Log cleared" notes can never be deleted**, by any option. Each one shows the exact dates/times removed,
  how many entries, and who did it. A narrow date-and-time range can still remove a single entry, but never invisibly.

---

# Fix: orange dashboard tiles on hover (Dec 21, 2026)
The orange "needs attention" tiles on the dashboard (raw chicken running out, deliveries to receive, entries to verify,
branches that need raw chicken) turned white on hover in light mode, hiding their white label, and in dark mode the number
kept its own orange background, showing an orange bar. The normal tiles' hover rule was overriding the orange one.
Now orange tiles stay orange on hover (a shade darker in light mode, lighter in dark mode), with white text. Only `public/css/style.css` changed.

---

# Final check (Dec 21, 2026)

What was checked: fresh install from the zip; upgrade from the original October version (no data lost: 168 production days,
168 end-of-day reports, 336 sales kept); code checks (syntax, route/config/view caches, no debug code, no unescaped output,
every form has its CSRF token); every page as owner and staff in light and dark mode on an empty database, an upgraded old
database and demo data (0 errors); every form used through the browser; 37 attack tests (staff using owner actions, staff
using another branch, missing CSRF token, role changes through extra fields, SQL-injection-looking filters, harmful names,
formula injection, negative/zero numbers); 48 automated tests.

Fixed in this check:
| Problem | Fix |
|---|---|
| Staff could add stock by "receiving" more than the commissary sent | The received number cannot be more than what was sent; the form also limits it. |
| Excel formula injection: a typed username like `=HYPERLINK(...)` on the login page was saved and would run as a formula in the exported CSV | Every CSV cell that starts with = + - @ is saved as text (`app/Support/Csv.php`). |
| Removing a production entry after its end-of-day count could leave "sold more than grilled" | Refused, with a message to correct the end-of-day count first. |
| Login limit counted correct log-ins too (staff sharing one computer could be blocked) | Only wrong passwords count, per username: 5 per minute, then a wait. The block is written to the access log. |
| A page open longer than 2 hours showed "419 Page Expired" when saving | Login lasts 12 hours (`SESSION_LIFETIME=720`, one shift); if it still expires, the login page explains what happened. |
| The owner had no way back in after forgetting the password | `php artisan owner:password` resets it on the computer where the system runs. |
| A link to a branch tab (e.g. #deliveries) did not switch tabs when already on that page | The branch page now follows the address. |

Not changed on purpose (decide before deploying online):
- `.env` has `APP_DEBUG=true`, which is right for running on your laptop (it shows error details). If the system is ever
  put on the internet, set `APP_DEBUG=false` and `APP_ENV=production`, so error pages do not show technical details.
- Backups are manual (`backup_restore.ps1`). Run it regularly, e.g. every week and before each defense or update.


## Round 7: Calauan Plaza is the commissary (separate delivery schedules)

- **Calauan Plaza is the commissary** (`branches.is_commissary`). Its stock *is* the commissary stock (one stock).
  The old separate commissary stock is merged into Calauan's inventory when you migrate.
- **Supplier to Calauan:** Calauan's schedule on the Deliveries page now means the **supplier delivery days** (fresh chicken
  and marinade). The planner says how many fresh chickens to buy for the next supplier day, for all three branches
  (Calauan's own grilling + Dayap + San Pablo, Holt-Winters per branch + safety stock - chicken still left everywhere).
- **Marinating (new):** on Calauan's Production tab, staff record a batch: Fresh Chicken + Marinade -> Marinated Chicken.
  The planner suggests how many to marinate today. The owner sees the batches on the Commissary page.
- **Calauan to Dayap / San Pablo:** the owner sends **Marinated Chicken** (plus packaging if needed). The commissary can't
  send to itself. Their schedules are listed separately ("Marinated chicken deliveries to the branches").
- **Every branch grills from Marinated Chicken.** Existing "Fresh Chicken" stock and history at the branches is renamed
  to "Marinated Chicken" when you migrate.
- **Who can add which items by hand:** owner: anything. Calauan staff: everything except Marinated Chicken.
  Dayap / San Pablo staff: no Fresh Chicken, Marinade or Marinated Chicken (those come only by delivery).
  Uses the commissary flag instead of a fixed id, so it replaces the manual `CAN_ADD_DELIVERY_ITEMS = [1]` edit.
- Profit: marinating and sending are transfers, not cost of goods. A marinated chicken costs the fresh chicken + its marinade share.
- New migration `2026_12_21_000004_calauan_is_the_commissary.php`; `capstone_extras.sql` grants updated (marinations).
- Tests: 50 passing (new: marinating, no delivery to itself, item rules per branch, transfers not in COGS).

## Round 8: Look and feel, 100 tests

- Dashboard: branch cards stretch to the full width (`auto-fit`); a staff account's single card keeps a normal size.
  The strip says "Next supplier delivery to Calauan Plaza" for the commissary.
- Login page: yellow and green run across the whole page, darker amber gradient towards the right,
  login card on the right at 78% opacity with blur (`--login-card-opacity` in style.css), bigger slogan, description
  and branch tags (raised with `padding-bottom: 12vh`).
- Show / hide password (eye button) on every password box: login, change password, create account, reset password
  (`public/js/password-toggle.js`).
- Tests: 100 (added `tests/Unit/HelpersTest.php` and `tests/Feature/CommissaryRulesTest.php`; removed Laravel's
  placeholder `tests/Unit/ExampleTest.php`).
- `.env`: DB_USERNAME is now `postgres` (the login that owns the tables). Put your own pgAdmin password in DB_PASSWORD.

## Round 9: English / Tagalog switch for staff

- **EN | TL** button in the top bar and on the login page. The choice is saved on the device (session + 1-year cookie `lm-lang`).
- Translated into simple everyday Filipino: login, dashboard, the whole branch page (Luto, Stock, Delivery, Pagsasara),
  change password, the success and error messages staff see, form error messages (`lang/fil/validation.php`),
  day and month names (Lunes, Disyembre) and the clock. Owner-only pages stay in English.
- Files: `app/Http/Middleware/SetLocale.php`, `resources/views/partials/lang-toggle.blade.php`,
  `lang/fil.json` (all the Filipino text, ~260 lines: edit the wording there), `lang/fil/validation.php`.
- Tests: 104 (4 new for the language switch).
