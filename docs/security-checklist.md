# Security and scope verification

Verified **2026-11-26** against the running app (`http://mini_capstone.test`) with the seeded accounts, by code inspection plus live requests as a Super Admin (`admin@ecometrics.edu`) and a scoped Campus Manager (`marc@gmail.com`, campus 2 / office 3, so the effective scope is **office 3**).

Result: every mutating route requires a CSRF token, every consumption aggregate is reachable only through the caller's scope, the session id is regenerated on login, and account deletion requires the administrator's own password. Two intentional public figures and the limits of this pass are listed at the end.

## 1. Scope clamping on every aggregate

Two helpers do the work, and nothing else is allowed to build its own scope:

- `Auth::scope()` (`app/helpers/Auth.php`) returns the **most specific** assignment: an office assignment wins over a campus assignment, an account with neither gets `campus_id = -1` (matches nothing), and an administrator gets `[]` (unrestricted).
- `Auth::applyScope($filters)` (`app/helpers/Auth.php:195`) merges that scope into the request filters and **drops the conflicting level**: an office-scoped request cannot keep a `campus_id` parameter, and a campus-scoped request cannot keep `office_id`. URL parameters can narrow the view, never widen it.

| Surface | Where it is clamped |
| --- | --- |
| Dashboard cards, live estimate, recorded-vs-estimated banner, trend, recent records | `DashboardController::index` — `$scope = Auth::scope()` (line 29) passed to `live()`, `MonthlyBasisService::summary()`, `monthlyTrend()` and `paginate()`; appliance/office lists filtered with `Auth::allows()` |
| Analytics totals, trend, campus/office/category/appliance breakdown, estimate fallback, banner | `AnalyticsController::index` — `Auth::applyScope([...])` (line 26) feeds every query; `$monthBasis` is built from `array_intersect_key($filters, ['campus_id', 'office_id'])` (line 83) of that already-scoped array |
| History list, totals, estimate fallback, banner | `HistoryController::index` — `Auth::applyScope($filters)` (line 32); banner again derived from the same array (line 84) |
| History detail | `Auth::allows($record)` before rendering, 404 otherwise (line 109 / 174) |
| Usage page: recent records and appliance choices | `Auth::applyScope([])` (line 34), `allActive(Auth::scope())` (line 40) |
| Recording usage | `Auth::allows($appliance)` rejects an out-of-scope appliance id (line 58) |
| Printable period report and its CSV | `ReportController::periodFilters()` — `Auth::applyScope(...)` (line 196), shared by `period()` and `periodCsv()` |
| PDF report generation | `ReportController::generate` — `Auth::applyScope(...)` (line 47) before `ReportService` runs |
| Appliance list, detail, edit, archive, bulk actions | `Auth::applyScope()` (line 35) and `Auth::allows()` in `findOr404` (line 488), bulk delete (line 305), office choices (line 513) |
| Recycle bin appliances | `Auth::applyScope(['status' => 'archived'])` (line 35) and `Auth::allows()` on restore/purge (lines 177, 247) |
| Notifications | `Notification` model queries always include `WHERE user_id = ?`; `markRead`/`markAllRead` also match the owner |
| Admin-only data (campuses, offices, users, rates, emission factors, thresholds, audit logs, deleted accounts) | `guardAdmin()` → `Auth::canAdminister()`; a scoped manager receives **403** |

### Live evidence

| Request (as `marc@gmail.com`) | Result |
| --- | --- |
| `GET /analytics?date_from=2026-09-01&date_to=2026-09-30` | 2,137.50 kWh — exactly office 3's September snapshot |
| `GET /analytics?...&campus_id=1&office_id=1` (foreign scope in the URL) | **2,137.50 kWh — unchanged**; filters still resolve to office 3 |
| `GET /reports/period.csv` same period | `Filters` row = `Office: ICT_OFFICE (CHMSU_FORTUNE-TOWNE)`, `Total 2137.5000` |
| `GET /reports/period.csv?...&campus_id=1&office_id=1` | identical filter row and total — wide parameters ignored |
| `GET /history/9` (campus 1 record) / `GET /history/10` (office 3 record) | **404** / 200 |
| `GET /usage` | only `ICT_OFFICE (CHMSU_FORTUNE-TOWNE)` appears in the appliance choices |
| `GET /thresholds`, `/users`, `/rates` | 403, 403, 403 |
| `GET /dashboard`, `/reports`, `/reports/period`, `/reports/period.csv` with no session | 302 to `/login` |

The same `applyScope()` path is used by the remaining pages listed above, so a parameter cannot widen them either; only the four consumption surfaces were exercised over HTTP.

## 2. CSRF on every mutating route

- Tokens are 32 random bytes (`bin2hex(random_bytes(32))`, `Session::generateCsrfToken`) and compared with `hash_equals` (`Session::verifyCsrfToken`, `app/helpers/Session.php:73`).
- `routes/web.php` has **43 POST route entries** mapping to **41 distinct controller actions** (two aliases). Every one of the 41 calls `guardCsrf(...)` (controllers with a redirect) or `Session::verifyCsrfToken` (`AuthController::login`). Verified by reflecting each routed action and scanning its body:

```
POST route entries: 43, distinct handlers: 41, guarded: 41, unguarded: 0
```

- All **23 POST forms** in `app/views` submit `csrf_token` (41 token inputs across the views, because some forms are rendered in loops). No view with a POST form lacks the field.
- Live rejection: `POST /users/5/delete` without a token → 302 back to `/users`, flash "Security token expired. Please try again.", account untouched; `POST /notifications/read-all` without a token → same 302 + flash, no rows changed.

## 3. Session fixation and session hardening

`Auth::attemptLogin` (`app/helpers/Auth.php`) calls `session_regenerate_id(true)` **after** `password_verify` succeeds and before any identity is stored (line 29), so a planted session id is worthless after login. `Session::start()` (`app/helpers/Session.php`) starts sessions with `use_strict_mode`, `cookie_httponly`, `cookie_samesite=Lax`, `cookie_secure` when HTTPS is on, and a one-hour `gc_maxlifetime`; `Auth::isLoggedIn()` also enforces a one-hour idle timeout, and `AuthMiddleware` calls `Auth::syncSession()` every request so a role, campus or office change applies immediately (and a deactivated account is logged out).

Live evidence — same client, cookie jar before and after logging in:

```
session id before login: 200jmi92udqt2pdlpnl0o7of2fncb
session id after login:  dj156frk68hf8399rlii8g0v6p
REGENERATED: yes
```

## 4. Administrator password gate on account deletion

`UserController::destroy` requires, in order: an administrator (`guardAdmin`), a valid CSRF token, a target that is not the current account, a target that is not the last active Super Admin, and the **current administrator's password** re-entered and checked with `password_verify` against their own hash (line 154). A wrong password writes an audit row and deletes nothing.

Live evidence — `POST /users/5/delete` with a valid CSRF token and `password=definitely-wrong`:

```
302 -> /users
flash: The password you entered is incorrect. The account was not deleted.
user 5 still active: 1
audit: DELETE users 5  Failed account deletion attempt (incorrect password) for marc@gmail.com
```

Deletion is a soft delete (moved to the Recycle Bin), where restoring or purging an account is again administrator-only and CSRF-guarded; appliances in the bin are additionally scope-checked.

## 5. Prepared statements and output escaping (spot check)

- Every query goes through PDO `prepare()`/`execute()` with bound parameters. A scan for interpolated `$_GET`/`$_POST` values or `exec()` in `app/` returns no matches. The only interpolated SQL is `LIMIT`/`OFFSET`: those arrive as `int`-typed parameters (no string can reach them under `strict_types`) and are normalized with `max(1, ...)` in every paginate helper, `Notification::forUser`, `ConsumptionSnapshot::all` and `summaryBy`.
- Views use `View::e()` (HTML-escaped with `ENT_QUOTES`) for user data — 323 call sites; numeric output goes through `number_format`/`(int)`/`(float)`. Data handed to Chart.js and the live ticker is encoded with `json_encode(..., JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)`.
- Passwords are stored with `password_hash(..., PASSWORD_BCRYPT)` (`app/models/User.php`) and only verified, never echoed; the CSRF token is server-generated hex.

## 6. Deliberate public figures and known limits

These are stated so the checklist is evidence, not a claim of completeness:

1. **Public landing page.** `HomeController::index` shows anonymous visitors institution-wide counts and the recorded kWh total (`app/views/home/index.php`, "Total kWh Recorded"). No cost, carbon, campus or office figure is public. If that total should be private too, gate it on `Auth::isLoggedIn()` in the view or pass `0` when signed out.
2. **Appliance category counts.** `/appliance-categories` is readable by any signed-in user and shows a per-category appliance count across the institution (`ApplianceCategory::paginate`). It is catalogue metadata (no kWh, cost, carbon or location) and all writes are administrator-only.
3. **Not covered by this pass:** login rate limiting or lockout, security headers (CSP/HSTS) in PHP, logout being a GET link, and rotation of the CSRF token at login (the session id is rotated, which is what defeats fixation). File-import validation is handled by `ApplianceImportService` and is outside this checklist.

## 7. Re-running the checks

```bash
# 1. every POST route is CSRF-guarded (41/41 expected)
php -r '
require "vendor/autoload.php";
$routes = require "routes/web.php"; $bad = 0;
foreach ($routes["POST"] as $path => $h) {
    [$c, $m] = explode("@", $h, 2);
    $r = new ReflectionMethod("App\\Controllers\\" . $c, $m);
    $b = implode("", array_slice(file($r->getFileName()), $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
    if (!str_contains($b, "guardCsrf") && !str_contains($b, "csrfValid") && !str_contains($b, "verifyCsrfToken")) { $bad++; echo "UNGUARDED $path -> $h\n"; }
}
echo $bad === 0 ? "all POST handlers guarded\n" : "$bad unguarded\n";'

# 2. session id changes across login (replace the account as needed)
curl -s -c /tmp/s.jar -o /dev/null http://mini_capstone.test/login
grep PHPSESSID /tmp/s.jar | awk '{print "before:", $7}'
TOKEN=$(curl -s -b /tmp/s.jar -c /tmp/s.jar http://mini_capstone.test/login | grep -oE 'name="csrf_token" value="[a-f0-9]{64}"' | head -1 | sed -E 's/.*value="([a-f0-9]{64})"/\1/')
curl -s -b /tmp/s.jar -c /tmp/s.jar -o /dev/null --data-urlencode "email=marc@gmail.com" --data-urlencode "password=Password123!" --data-urlencode "csrf_token=$TOKEN" http://mini_capstone.test/login
grep PHPSESSID /tmp/s.jar | awk '{print "after: ", $7}'

# 3. a foreign scope id in the URL changes nothing
curl -s -b /tmp/s.jar "http://mini_capstone.test/analytics?date_from=2026-09-01&date_to=2026-09-30" | grep -o '>[0-9,]*\.[0-9][0-9] kWh<' | head -1
curl -s -b /tmp/s.jar "http://mini_capstone.test/analytics?date_from=2026-09-01&date_to=2026-09-30&campus_id=1&office_id=1" | grep -o '>[0-9,]*\.[0-9][0-9] kWh<' | head -1

# 4. CSRF rejection (no token) - expect a 302 and the "Security token expired" flash
curl -s -b /tmp/s.jar -o /dev/null -w "%{http_code} -> %{redirect_url}\n" -X POST http://mini_capstone.test/notifications/read-all
curl -s -b /tmp/s.jar http://mini_capstone.test/notifications | grep -o "Security token expired[^<]*"
```
