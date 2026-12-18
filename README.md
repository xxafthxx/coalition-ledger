# Coalition Ledger · Lottery module

**Coalition Ledger** is a custom operations and finance system built for a large role-playing community
(a trading coalition in an online game). It connects contracts, payroll, partners, stock, caravans,
weekly planning and a central **Treasury**, so that every module writes into one source of truth and
projected money is kept separate from money that has actually moved.

This repository is a standalone, runnable extract of one of its modules: the **Coalition Lottery**
(internally `totalizator`), together with the minimum shared core it needs (database helpers,
sign-in, role permissions, CSRF, audit log, Treasury and the admin layout). Contracts, payroll,
inventory and the other modules are not included; their tables are still created by `setup.php` so
the Treasury schema and its foreign keys are complete.

## What the Lottery does

- **Three number games** with a configurable price ladder: 6/49 (premium), 6/42 and 5/35, the last one
  checked against two separate drawings.
- **Clerk terminal**: pick the game and open draw, click the player's numbers on a grid, register the
  ticket. Each sale is posted to Treasury as income in the same database transaction.
- **Automatic draws**: when a draw's time passes, the next page load (admin or public) generates the
  winning numbers with PHP's CSPRNG (`random_int`, partial Fisher-Yates), closes sales and settles it.
  A manual result entry remains as a recovery path.
- **Settlement engine**: the prize pool is a percentage of real ticket sales; each tier gets a share,
  winners in a tier split it equally, empty tiers and rounding remainders roll into the next jackpot.
  Settled draws store their own figures, so later changes to game settings never rewrite history.
- **Payout desk**: winners appear in a prize counter; paying a prize writes a Treasury expense and
  links it to the ticket.
- **Coalition profit**: the house share is tracked all-time; managers can withdraw it, and withdrawals
  are serialised with a MySQL advisory lock so two requests cannot spend the same balance.
- **Corrections with an audit trail**: void tickets (clerks only their own, before sales close), cancel
  draws (voids tickets and cancels their Treasury sales), edit or delete draws without ticket history.
  Every change is written to `audit_logs`.
- **Public results page** (`public-totalizator.php`): jackpots, upcoming draws and settled results, no
  player names, auto-refreshing.

## Roles

| Role | Lottery | Payouts | Draws and game settings | Treasury | Audit log |
|------|---------|---------|-------------------------|----------|-----------|
| admin | yes | yes | yes | yes | yes |
| manager | yes | yes | yes | yes | |
| cashier | sell | yes | | yes | |
| clerk | sell | | | | |
| worker | view | | | | |

Permissions are defined in `role_permissions()` in `includes/bootstrap.php`.

## Stack

PHP 8.1+ (PDO, no framework, no Composer), MySQL 5.7+ / MariaDB 10.4+, server-rendered HTML with a small
amount of vanilla JavaScript, a single stylesheet (`assets/style.css`).

## Structure

```
index.php                     front controller: ?page=totalizator|treasury|audit|login|logout, POST actions
setup.php                     installer + idempotent migrations, creates the first admin
public-totalizator.php        public results page
includes/bootstrap.php        config, PDO helpers (q, one, scalar), auth, permissions, CSRF, audit, layout
includes/totalizator.php      Lottery domain logic: schema, economics, secure draws, settlement
includes/totalizator-actions.php  POST handlers (sell, void, pay, open/edit/cancel/delete draws, withdraw)
includes/totalizator-page.php     staff screen (clerk terminal, prize counter, draw control, settings)
includes/treasury-page.php    Treasury transactions
includes/audit-page.php       audit log
includes/login-page.php       sign-in
assets/style.css              Ledger styles
```

## Setup

1. Create an empty MySQL/MariaDB database and a user with rights to create and alter tables.
2. Copy `config.example.php` to `config.php` and fill in the database details (or set the same names as
   environment variables). Set `TIMEZONE` to the time zone draws are scheduled in.
3. Serve the folder with PHP, for example `php -S 127.0.0.1:8000` or under Apache/XAMPP (the
   `.htaccess` blocks `config.php` and `includes/`).
4. Open `setup.php`, enter a name, email and password: this creates all tables, seeds lookup lists and
   fictional demo records, and creates the first **admin** account.
5. Sign in, open a draw under **Draw Control**, register tickets, and watch the draw settle itself once
   its time has passed. Further users can be added to the `users` table with one of the roles above.

Running `setup.php` again (signed in as admin) re-applies migrations without deleting data.

---

© xxafthxx. All rights reserved.
