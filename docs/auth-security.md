# Sign-in security

Progressive account lockout, IP blocking, security notifications and administrator tools for signing in.
Settings: `config/auth_security.php` (every value has an `AUTH_*` environment variable, see `.env.example`).

## How it works

Every password sign-in (Fortify `/login`, Filament `/dashboard/login`, anything on the `web` guard) passes through
`App\Auth\SecureUserProvider`. It decides (locked? IP blocked? manually blocked?) but never counts. Counting happens once,
in `AuthSecurityListener::failed`, under a database row lock (`account_login_states`), so simultaneous requests are counted
one at a time. Attempts rejected by a lockout or IP block are not counted and do not extend the lockout.

| Failed attempt | Lockout | Account owner emailed | Administrators emailed |
|---|---|---|---|
| 1, 2 | - | - | - |
| 3 | - | yes | - |
| 4 | 15 min | - | - |
| 5 | 30 min | yes | yes |
| 6 / 7 | 1 h / 2 h | - | - |
| 8 | 4 h | yes | yes |
| 9 | 8 h | - | - |
| 10+ | 24 h | yes (once per cooldown beyond 10) | yes (idem), **critical**, IP of that attempt blocked permanently |

* The counter does not reset when a lockout ends; it resets on a completed sign-in, a password reset, an administrator
  reset, or 48 h after the last counted failure (never before a lockout ends).
* Two-factor failures never touch the password counter (Breezy limits codes itself, 5 per minute). For accounts with confirmed
  two-factor the counter is cleared only when the code is accepted (`TwoFactorChallenge`), not by the password step. Accounts
  without two-factor (the dashboard forces setup) are cleared at sign-in. Fortify's own 2FA is not active for this model.
* Unknown email addresses are never counted per account and never emailed, but do count towards the IP tracking.
* Public responses are identical for wrong password, unknown account, locked account and (without the right password) a
  manually blocked account. A manually blocked account's owner sees the block message only after entering the correct password.
* Hashing always runs, also for locked and unknown accounts, so response time does not reveal them.

IP blocking: the address that makes the 10th consecutive failed attempt on one account is blocked permanently (row in
`ip_blocks`, no expiry, survives restarts and password resets; only an administrator removes it). Separately, any address
with 30 failures or 8 different targeted accounts (existing or not) within 60 minutes is blocked for 24 hours. Blocks only
apply to authentication routes (`login`, `two-factor.*`, `password.*`, `register`, Filament `auth.*` pages, and Filament's
password sign-in itself); the public website, company pages and feedback forms never pass through the check.
Loopback, private, link-local and carrier-grade NAT ranges can never be blocked; one block is one address (/32 or /128), never a range.

Manual account blocks (`manual_account_blocks`) are separate from lockouts: sessions and remember-me tokens end immediately,
sign-in is refused, a password reset does not remove them, and the owner is emailed. Administrators cannot block themselves,
an account holding more access than themselves, or the last active Super Admin.

## Permissions (module `security`)

`security.view` (existing; the Account security page), `security.receive-notifications` (alert emails; Super Admins hold every
permission), `security.unlock`, `security.reset-attempts`, `security.block`, `security.unblock`, `security.ip-view`,
`security.ip-block`, `security.ip-unblock`. New permissions are not given to the default Administrator role. Every action
re-checks its permission in `App\Support\Security\SecurityAdmin`, not only in the UI. After deploying run
`php artisan permissions:sync` (or the seeder) and grant the new permissions to the right roles.

## Recovery when a legitimate address or account is blocked

1. An administrator with `security.ip-unblock` opens Administration, IP blocks, and unblocks the address (a reason is required).
2. No administrator can sign in: on the server run `php artisan auth-security:release --ip=203.0.113.9` and/or
   `php artisan auth-security:release --email=admin@example.com`. Both are written to the audit log.
3. Shared networks (schools, companies, VPN, carrier-grade NAT): the address that made the 10th failed attempt is blocked, so
   one user mistyping repeatedly can block a whole school network. Unblock it and, if it recurs, raise `AUTH_IP_PERMANENT_BLOCK_AT`.

## Password reset emails

What the code showed (production was not reachable, so none of this is confirmed there):

1. **The dashboard never used the hardened request page.** `DashboardPanelProvider` called `->passwordReset()` without a class,
   so `/dashboard/password-reset/request` served Filament's default page; `App\Filament\Pages\Auth\RequestPasswordReset`
   (same answer for unknown addresses) was never mounted. Unknown addresses therefore got a different message than known ones.
   Now wired with `->passwordReset(RequestPasswordReset::class)`.
2. **Filament's `ResetPassword` notification implements `ShouldQueue`.** With `QUEUE_CONNECTION=database` (the default in
   `.env.example`) the email only leaves the `jobs` table when `queue:work` runs. This is the most likely cause of "no email"
   on the dashboard page, but could not be verified without production access. Fortify's `/forgot-password` uses a notification
   that is not queued, so it cannot suffer from this.
3. **Filament only mails accounts that may open the dashboard** (`canAccessPanel`, i.e. `dashboard.view`). Others see "sent"
   and receive nothing. Intentional upstream behaviour; unchanged.
4. **Mail transport defaults**: `MAIL_MAILER=log` and `MAIL_FROM_ADDRESS=hello@example.com` in `.env.example`/`config/mail.php`.
   Anything deployed from those values writes mail to `storage/logs` only.
5. Local `storage/logs/laravel.log` held no mail errors; `bootstrap/cache` has no config cache.

Fix: `App\Notifications\PasswordResetNotification` (branded view, not queued) is used by Fortify and, through a container binding,
by Filament. Links are built from `APP_URL` (never the Host header). Link lifetime: `AUTH_PASSWORD_RESET_EXPIRE` (minutes, default 60).
Requests are limited per email (3/h) and per IP (10/h) and always answer the same. A mail transport failure is reported but
looks like success. **A queue worker is still required for the security notices, administrator alerts and block notices
(they are queued).** Because reset mail is now sent during the request, response time can differ slightly between known and
unknown addresses (residual timing signal; fix by queueing it with a worker if that matters).

## Retention of sign-in security data

| Storage | Location | Contents | Purpose | Retention | Removal | Personal data | Status |
|---|---|---|---|---|---|---|---|
| Failed attempt counter, lockout | table `account_login_states` | user id, counts, first/last failure, lock end, last 5 IP addresses with time, notification times | lockout, admin overview | 48 h after last failure, never before lockout end (`AUTH_ATTEMPT_HISTORY_HOURS`) | `auth-security:prune` every 10 min; cascades on user delete | yes (account, IP) | implemented |
| Manual account blocks | table `manual_account_blocks` | user, administrator, reason, expiry, unblock actor/time/reason | blocking, accountability | active until lifted/expired, then 365 days (`AUTH_BLOCK_HISTORY_DAYS`) | `auth-security:prune` | yes (account, free text reason) | implemented period; **365 d is a proposal, needs approval** |
| IP blocks | table `ip_blocks` | address, version, severity, source, reason, counters, timestamps, administrator | block authentication | active blocks: until removed (no expiry); lifted/expired: 180 days (`AUTH_IP_BLOCK_HISTORY_DAYS`) | `auth-security:prune`; manual unblock | yes (IP address) | implemented; **permanent retention of active blocks and 180 d history need approval** |
| IP failure counters | cache key `auth-sec:ip:<ip>` | attempt count, keyed hashes of targeted emails | IP tracking | 60 min sliding (`AUTH_IP_WINDOW_MINUTES`) | cache TTL | yes (IP, hashed emails) | implemented |
| Reset request limiter | cache `auth-sec:reset:*` | counters per keyed email hash and IP | flood protection | 1 h | cache TTL | yes | implemented |
| One-time email keys | cache `auth-sec:mail:*` | key `kind:user:count:time` | no duplicate security emails | 24 h | cache TTL | no (ids only) | implemented |
| Security events | table `activity_log` (audit) | `security.lockout.*`, `security.ip.*`, `security.account.*`, `security.notification.sent`, existing `auth.*` | audit trail | existing audit retention: `security`/`auth` 90 d, high/critical severity 365 d | `audit:prune` | yes (IP, user agent) | implemented; **block, unblock and IP-block events are high severity, so kept 365 d: proposal** |
| Password reset tokens | table `password_reset_tokens` | hashed token | reset | expire after `AUTH_PASSWORD_RESET_EXPIRE`; deleted on use; expired rows are only replaced on the next request for that address | `auth:clear-resets`, scheduled daily | yes (email) | implemented in this change |
| Sessions, remember tokens | `sessions`, `users.remember_token` | unchanged | sign-in | session lifetime 120 min; both rotated/removed on reset and manual block | n/a | yes | unchanged |

`ATIx-Data-Retention-Audit.xlsx` (docs/privacy) already lists the three tables, `auth-security:prune` and `auth-security:release`
from an earlier snapshot of this work. It was open in Excel and edited by another process, so it was not modified here. Missing
or changed since that snapshot: cache keys `auth-sec:ip:*` and `auth-sec:mail:*`, column `account_login_states.lock_expiry_logged_at`
and `admin_notified_at`/`user_notified_at`, the 365-day high-severity audit retention of the new events, and the proposals above.

## Existing behaviour that overlaps

* `config/audit.php` `alerts.rules` (`failed_logins_per_ip`, `failed_logins_per_account`, `privilege_events`) keep running on the audit
  trail. The new high/critical events open `privilege_events` alerts, and `AUDIT_ALERT_MAIL_TO` (if set) receives a mail outside the
  `security.receive-notifications` permission model. They do not conflict with lockouts (alerts only observe) but can duplicate them.
* Fortify's `login` limiter (5/min per email and IP) and Filament's login limiter (5/min) stay; they answer 429 before the lockout
  logic and those requests are not counted as wrong passwords.

## Review findings outside this change (not fixed)

* Fortify registration (`/register`) is enabled. New accounts have no role and cannot open the dashboard, but anyone can create
  rows in `users` and can trigger reset mails to arbitrary addresses they register. Consider disabling `Features::registration()`.
* Fortify's own two-factor feature is inactive for this `User` (it uses Breezy's trait); two-factor for the dashboard is Breezy.
  Fortify's `/two-factor-challenge` is therefore unused. Breezy's recovery code handling and its limiter were not reviewed in depth.
* Fortify's `/login` and `/user/confirm-password` issue sessions for accounts without dashboard access; only the dashboard is protected by `canAccessPanel`.
* IPv6 blocks are per address (/128); an attacker with a /64 can rotate. A prefix-based policy needs a deliberate decision.
* `TRUSTED_PROXIES=*` trusts every sender of `X-Forwarded-For`; only use it when the proxy is the sole path to the app.
* Per-account counters allow deliberate lockouts (an attacker guessing wrongly for a victim). Impact is limited by the 24 h cap,
  the IP block at attempt 10, and password reset clearing the lockout.
