# Changelog

All notable changes to `credits-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.3.1 - 2026-12-16

### Fixed

- `InsufficientCreditsException` named a debit of `PHP_INT_MIN` as `9.2233720368548E+18`; it now shows the exact
  amount.

## 2.3.0 - 2026-11-16

### Added

- Extra ceilings outside the parent chain. A hold or debit can name more owners it must also fit, for example an AI
  agent's own budget beside the person's chain: `Credits::for($person)->alsoWithin($agentBudget)->hold(...)`, or
  `new CreditHoldData(..., alsoWithin: [$owner])` / `new CreditChangeData(..., alsoWithin: [$owner])`.
  - Each extra owner (with its own credit parents, each owner once) is a level like a parent. It is checked in the
    same transaction and gets a linked hold or debit.
  - `capture()`, `release()` and `expireHolds()` resolve every level, and `allowOverdraft` on a capture beyond the
    hold debits every level.
  - Extra ceilings apply whether or not `credits.parents.enabled` is on.
  - A ceiling on another ledger connection throws `InvalidCreditParentException`.
- `InsufficientCreditsException::blockedByCeiling()`, set when an extra ceiling (or one of its parents) blocked the
  call; `blockedByParent()` stays false then.
- `availableWithin($owner, $bucket, alsoWithin: [...])` and `Credits::for($owner)->alsoWithin(...)->availableWithin()`.
  `CreditsAvailability::$limitedByCeiling` says whether an extra ceiling sets the limit.

### Changed

- Every write on several owners takes their locks in one global order: nearest the top of its own chain first,
  then by morph type and key. For a parent chain alone this is the same top-down order as 2.2, so two single
  operations sharing owners can never deadlock.
- A hold's other levels are found wherever the `link_credit_holds_to_their_origin` columns exist, rather than only
  while parents are on. Switching parents off no longer strands a chained hold's levels.

### Upgrade

- Holds with extra ceilings need the `link_credit_holds_to_their_origin` migration from 2.2.0. Debits need none.

## 2.2.1 - 2026-11-15

### Fixed

- Capturing a hold made on an owner with credit parents threw `LazyLoadingViolationException` under
  `Model::preventLazyLoading()`, Laravel's default outside production. The ancestors' levels were read as one
  collection, then each level's owner was lazy-loaded. The levels now come with their owners eager-loaded (one
  query per owner type). A hold's own owner is read without a lazy load too, so a hold the app took from a
  collection can be captured. The whole suite now runs with lazy loading refused.

## 2.2.0 - 2026-11-15

### Added

- Nested budgets (parent ceilings). An owner can sit inside another one: a person inside a team inside a
  company. It names its parent by implementing the new `HasCreditParent` interface (`creditParent()`), or the app
  registers one resolver for every owner with `Credits::resolveParentsUsing($closure)`. Opt-in:
  `credits.parents.enabled` (`CREDITS_PARENTS`) is off by default, and while it is off no parent is ever looked up.
- On an owner with parents, a hold, a debit (`modify()` with a negative amount) and a `setTo()` that lowers the
  balance must fit every level's available balance in the same bucket. The whole chain is decided in one
  transaction, its owner locks taken from the top down. Two holds on sibling owners racing for the parent's last
  credits cannot both pass, and opposite-order requests cannot deadlock.
- A debit writes one ledger row per level. A hold writes one hold per level: the one returned, and a linked hold on
  each ancestor (`origin_hold_id`, `chain_depth`). `capture()` and `release()` resolve every level, and
  `expireHolds()` expires them together. `CreditsHeld`, `CreditsModified`, `CreditHoldCaptured`,
  `CreditHoldReleased` and `CreditHoldExpired` fire for every level that changed. A grant (a positive amount) and
  a `setTo()` that raises the balance stay with the owner.
- `Credits::availableWithin($owner, $bucket)` (and `Credits::for($owner)->availableWithin()`) returns a
  `CreditsAvailability`: the chain's smallest available balance, the owner that has it (`limitedBy`) and the
  number of levels.
- `InsufficientCreditsException` names the owner that blocked: `$creditable` is that owner, `$requestedBy` the one
  the call was made on, with `blockedByParent()`, `ownerType()` and `ownerKey()`. A refusal by a parent gets its own
  message naming the parent (en, sk).
- `capture()` takes `allowOverdraft`: with it, a hold can be captured for more than was held, and the excess is
  debited on every level of the chain. `Credits::for($owner)->allowOverdraft()->capture(…)` passes it too.
- `credits.parents.max_depth` (`CREDITS_PARENTS_MAX_DEPTH`, default 8) bounds a chain. A cycle, a chain deeper than
  that, or a parent whose ledger lives on another connection throws `InvalidCreditParentException`.
- `LinkedCreditHoldException`: an ancestor's level of a hold is resolved only through the hold the call made.
- `Credits::fake()` walks parents the way the ledger does, and records every level.
- `php artisan about` shows whether parents are on, and the depth limit.

### Changed

- `reset()` stays per owner: lowering an owner with parents in a reset does not debit them.

### Upgrade

- Nothing changes until you switch parents on. To use them with holds, publish and run the new
  `link_credit_holds_to_their_origin` migration (`php artisan vendor:publish --tag=credits-migrations`, then
  `php artisan migrate`). It adds two nullable/defaulted columns and an index to `credit_holds`. Hosts that use
  parents without holds need no migration.
- Switch parents off only once no hold made on an owner with parents is still active. Its linked levels are
  resolved only while parents are on.

## 2.1.0 - 2026-11-09

### Added

- Holds (reservations): `Credits::for($owner)->hold($amount, $expiresAt)` reserves credits in a bucket without
  writing a ledger row, lowering what can be spent until the hold is captured (`Credits::capture($hold, $amount)`
  — in full, or in part with the rest released), released (`Credits::release($hold)`) or expires. Holds are
  decided like debits — under the owner lock, against the available balance read under row locks — so two
  racing holds, or a hold and a debit, can never reserve more than the bucket can spend; a hold is captured or
  released at most once, and a capture racing the expiry sweep either wins or is refused. A capture writes one
  ledger debit (linked from the hold's `credit_id`) and is never refused for the minimum balance — the hold
  already reserved it. Also on the model: `$hold->capture()`, `$hold->release()`, `$user->holdCredits()`.
- Holds are opt-in: publish and run the new `create_credit_holds_table` migration, then set
  `credits.holds.enabled` (`CREDITS_HOLDS`). While holds are off nothing changes — `hold()` throws
  `CreditHoldsDisabledException` and the debit guard never reads the holds table. Once on, a debit (and
  `setTo()`) can no longer spend held credits. `credits.holds.expire_after_minutes`
  (`CREDITS_HOLD_EXPIRE_AFTER_MINUTES`) gives holds without an explicit expiry a default lifetime.
- Available vs held balances: `Credits::available($owner, $bucket)`, `Credits::held($owner, $bucket)`,
  `Credits::for($owner)->available()` / `held()` / `hasAvailable($amount)`, and on the model
  `availableCredits()`, `heldCredits()`, `hasAvailableCredits()`. `balance()` keeps returning the ledger balance.
- Hold expiry sweep: `Credits::expireHolds()`, the `credits:expire-holds` command and the queueable
  `ExpireCreditHolds` job — schedulable, idempotent and safe to run on several servers. An expired hold stops
  counting the moment its `expires_at` passes; the sweep marks it expired and fires the event.
- Events `CreditsHeld`, `CreditHoldCaptured` (with the released remainder), `CreditHoldReleased` and
  `CreditHoldExpired`, all dispatched after commit; a capture fires `CreditsModified` for its debit too.
- Exceptions `CreditHoldNotActiveException` (with the status the hold was found in),
  `ForeignCreditHoldException` (a scoped capture or release of another owner's hold) and
  `CreditHoldsDisabledException`, all `CreditsException`s, with English and Slovak messages.
- Periodic bucket resets: `Credits::for($owner)->bucket('free')->reset(ResetPeriod::Monthly, to: 100)` (or
  `Credits::reset()`, `$user->resetCredits()`) sets a bucket to an exact balance at most once per period —
  daily, weekly (ISO), monthly, yearly or an explicit period key — so a double-scheduled run never resets
  twice. The `credits:reset {bucket*} --period= --to=` command resets every owner with rows in the bucket (or
  the `credits.modifiable` resolvers' owners with `--resolvers`) and is meant for the scheduler. Needs the new
  `create_credit_resets_table` migration.
- `Credits::fake()` covers holds, captures, releases, expiry and resets in memory, with `assertHeld()`,
  `assertNothingHeld()`, `assertCaptured()`, `assertNothingCaptured()`, `assertReleased()`,
  `assertNothingReleased()`, `assertReset()` and `assertNothingReset()`.
- `php artisan about` shows whether holds are on and their default lifetime.

### Planned for the next major

- `credits.holds.enabled` defaults to on. It is off in 2.x only so that upgrading without running the new
  migration keeps working; a host that wants holds today sets it.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.1.2 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, money `^1.0.1`;
  dev: testing `^1.2.1`.

## 1.1.1 - 2026-10-06

### Changed

- Under `Credits::fake()`, a change, a `setTo()` delta or a total that does not fit the signed
  64-bit ledger now throws money's `RoundlyConsulting\Money\Exceptions\AmountOverflow`, as the
  real ledger does. A host test that overflowed under the fake used to get a `TypeError`; expect
  `AmountOverflow` instead.
- A point-in-time balance read (`balance($at)`, `creditsBalance($at)`, `Credits::balance(at:)`)
  that does not fit the signed 64-bit ledger now throws money's `AmountOverflow` instead of a
  `QueryException` (SQLite) or a value capped at `PHP_INT_MAX` / `PHP_INT_MIN` (PostgreSQL,
  MySQL).

### Fixed

- `Credits::fake()` refuses an int64 overflow exactly like the real ledger. A change whose
  resulting bucket balance does not fit (`add()` / `deduct()`, `modifyCredits()`,
  `modifyCreditsMoney()`, `Credits::modify()`), or a `setTo()` / `setCreditsTo()` whose delta
  does not fit, throws `AmountOverflow` with the real ledger's message and is not recorded.
  `balance()` and `total()` now add the fake's changes exactly, so a total across buckets past
  int64 throws `AmountOverflow`. The fake used to record the change, and the next balance read
  failed with a `TypeError`.
- `Credits::fake()` applies a deduction of exactly `PHP_INT_MIN` (`Credits::modify()` with an
  overdraft allowed) like the real ledger: the balance becomes `PHP_INT_MIN` and `assertDeducted()`
  sees it. The fake used to throw a `TypeError` instead. Assertions by amount are unchanged.
- A point-in-time balance over rows written out of `created_at` order (a backdated row, a test
  that moved the clock back) can add up past int64 even though every stored balance fits. The
  real ledger now checks the driver's exact sum, as `total()` does, and refuses it with the same
  `AmountOverflow` message `Credits::fake()` uses. It used to throw a `QueryException` on SQLite
  and silently return a capped `PHP_INT_MAX` / `PHP_INT_MIN` on PostgreSQL.
- The locked balance every change decides on (`modifyCredits()`, `setCreditsTo()`,
  `Credits::modify()` / `setTo()`, `add()` / `deduct()`) is now summed exactly. Its rows were added
  up in PHP in the order the engine returned them, so a running total could pass int64 on the way
  (rows returned in a different order than written, or a ledger row deleted between two big ones)
  and the change was decided against a wrong balance: a debit reported "only
  -9223372036854775808 are available", and an allowed overdraft or a `setTo()` used that number.
  A locked balance that does not fit int64 now throws `AmountOverflow` worded like the
  `balance()` refusal ("The credits balance of bucket [default] is [...], which does not fit a
  64-bit integer."), and nothing is written.

## 1.1.0 - 2026-10-06

### Added

- `InsufficientCreditsException::$minimum`: the `credits.minimum_balance` floor the guard
  enforced, so `$available - $minimum` is what could be spent. It is a new, defaulted fourth
  constructor argument; the existing properties are unchanged.

### Changed

- A change, a `setTo()` delta or a cross-bucket total that does not fit the signed 64-bit ledger
  now throws money's `RoundlyConsulting\Money\Exceptions\AmountOverflow` (the exception
  `modifyCreditsMoney()` already throws for a single oversized amount). Callers used to see a
  `TypeError`, a capped total or a `QueryException`; catch `AmountOverflow` where you handle very
  large balances.
- `CreditsModified` implements `ShouldDispatchAfterCommit`: inside `setCreditsTo()` or a host
  `DB::transaction()` it reaches listeners only once the outermost transaction commits, and never
  on a rollback. A listener that throws no longer rolls the change (or the host transaction)
  back; if you relied on that, check before making the change instead.
- With a non-zero `credits.minimum_balance`, the `InsufficientCreditsException` message names what
  can be spent above the floor ("… only 50 can be spent above the minimum balance of 50."), from
  the new `credits::messages.insufficient_above_minimum` line (English and Slovak). With no floor
  the wording is unchanged. Hosts that published the translations get the new line from the
  package until they add it to their copy.
- `credits:modify` requires `--amount` and refuses `--amount=0`: both now print an error and exit
  `1` before any resolver runs. A script that omitted `--amount` (or passed 0) must pass a
  non-zero amount.
- Documentation: the supported databases are stated — MySQL and PostgreSQL, SQLite for tests. SQL
  Server is not supported. The README hero image loads from its absolute URL, so it also renders
  on Packagist.

### Fixed

- One ledger connection: an owner on another database connection, or a `credits.model` with its
  own `$connection`, now reads its balance and total (`creditsBalance()`, `totalCreditsBalance()`,
  `Credits::balance()` / `total()`) from the connection its ledger rows are written to, and the
  owner lock and the transaction around a change run there too. Reads used to go to the default
  connection, so such an owner saw a balance of 0 and the overdraft guard could decide on another
  database's rows; a ledger model on its own connection was written outside the transaction that
  held the lock.
- A change whose resulting bucket balance does not fit the signed 64-bit ledger
  (`modifyCredits()`, `modifyCreditsMoney()`, `add()` / `deduct()`) or a `setCreditsTo()` whose
  delta does not fit is refused with `AmountOverflow` before anything is written. The row used to
  be committed and the call then failed with a `TypeError` (or, at the bottom of the range,
  succeeded with a wrong balance), leaving a bucket every later debit refused.
- A total across buckets past int64 (`totalCreditsBalance()`, `creditsBalanceForBuckets()`,
  `Credits::total()`, `buckets([...])->balance()`) throws `AmountOverflow` instead of returning
  `PHP_INT_MAX` (PostgreSQL / MySQL) or throwing a `QueryException` (SQLite).
- A point-in-time `$at` in another timezone than `app.timezone` (`creditsBalance($at)`,
  `totalCreditsBalance($at)`, `Credits::balance()` / `total()`, `Credit::query()->upTo($at)`) is
  now compared as an instant. It used to be bound by its wall clock, so 11:30 in Bratislava
  counted a row written at 10:00 UTC, and the fake answered the opposite way.
- A change that is rolled back — a host transaction around `modifyCredits()` that fails, or a
  failed `setCreditsTo()` — no longer reaches `CreditsModified` listeners; the event used to fire
  inside the still-open transaction.
- `php artisan about` renders `INVALID` for a broken `credits.model`, `credits.key_type`,
  `credits.primary_key_type` or `credits.allow_overdraft` instead of failing the whole command
  with an `InvalidConfigurationException`, like the other credits rows.
- An `InsufficientCreditsException` under a minimum balance no longer reports the raw balance as
  available: with a floor of 50, a refused debit of 60 on a balance of 100 read "only 100 are
  available". The fake's exception matches the real one.
- `Credits::fake()` compares a point-in-time `$at` at second precision, like the real ledger's
  `created_at`: a change made later in the same second now counts at `$at` on the fake too.
- `Credit::factory()` builds rows in `credits.default_bucket` (it used the migration's `'default'`
  column default) and builds the configured `credits.model`, so a host subclass's `factory()`
  returns the subclass instead of the packaged `Credit`.
- `credits:modify` without `--amount` (or with `--amount=0`) no longer writes a 0-amount ledger row
  and fires `CreditsModified` for every resolved entity while reporting success.

## 1.0.1 - 2026-10-04

### Changed

- Maintenance: `composer.json` `homepage` and `support.docs` now point to the documentation site.

### Fixed

- Slovak (`sk`) translations now ship alongside English for every language file.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Credits and wallet balances on any Eloquent model via the `HasCredits` trait and the
  `Creditable` contract, stored as an immutable, time-stamped ledger.
- `modifyCredits()` to grant or deduct, `setCreditsTo()` for an exact balance, and
  `creditsBalance()` / `hasCredits()` — current or as of any point in time.
- Overdraft protection: a deduction below `minimum_balance` throws
  `InsufficientCreditsException`, guarded by a row lock so concurrent deductions can't both
  pass; allow overdraft per call or globally.
- Named buckets (for example `promotional` and `purchased`) with isolated balances, plus totals
  across buckets (`creditsBalanceForBuckets()`, `totalCreditsBalance()`).
- Fractional credits through a configurable `scale`, with `displayCredits()` /
  `displayCreditsBalance()` rendering exact decimal strings and a configurable rounding mode.
- Currency-denominated buckets backed by money-for-laravel: `modifyCreditsMoney()`,
  `creditsBalanceMoney()` and `formatCreditsBalance()` for store credit or custom units such
  as loyalty points.
- Ledger query scopes (`grants()`, `deductions()`, `upTo()`, `forCreditable()`, `bucket()`) and a
  `CreditsModified` event after every change.
- A `Credits` facade (global alias `Credits`) over an injectable `CreditsManager`.
  `Credits::for($owner)` returns an immutable scope with `bucket()`, `allowOverdraft()`,
  `add()` / `deduct()` / `modify()` / `setTo()`, `balance()` / `has()` / `total()`,
  `buckets([...])->balance()` / `has()`, and the Money forms `money()` / `addMoney()` /
  `deductMoney()` / `modifyMoney()` / `format()` / `formatMoney()`. `Credits::format()` and
  `Credits::currency()` need no model. The flat verbs `modify()` / `setTo()` / `balance()` /
  `total()` take the owner as their first argument.
- `Credits::fake()` returns `CreditsFake`, a `CreditsManager` subtype. It writes no rows and
  fires no events, keeps an in-memory balance and still enforces the overdraft guard. It
  records changes made through the facade, the `HasCredits` trait and `credits:modify`, and
  asserts `assertAdded()`, `assertDeducted()`, `assertSet()`, `assertNothingAdded()`,
  `assertNothingDeducted()`, `assertNothingSet()` and `assertNothingModified()`.
- Single-purpose actions with one `execute()` each: `ModifyCreditsAction`,
  `SetCreditsAction`, `GetCreditsBalanceAction`, `GetCreditsTotalAction`,
  `FormatCreditsAction` and `ResolveBucketCurrencyAction`. The `credits:modify` command
  handles bulk grants such as a monthly bonus.

### Changed

- Every `HasCredits` method delegates to `CreditsManager` (through `Credits::for($this)`), and
  so does `credits:modify`.
- Multi-bucket and all-bucket sums moved from `GetCreditsBalanceAction::forBuckets()` /
  `forAllBuckets()` to `GetCreditsTotalAction` (`Credits::total()`).
- `ResolveBucketCurrencyAction::denominated()` is removed. The scope's Money methods throw
  `BucketNotDenominatedException` instead.

### Fixed

- `setCreditsTo()` read the balance without a lock and outside a transaction. Two racing calls
  could each apply the full delta, so two concurrent "set to 500" calls on a balance of 100
  ended at 900. It now takes the owner lock and reads the balance under a row lock, inside one
  transaction with the write.
- Under REPEATABLE READ or SERIALIZABLE, racing debits could both pass the overdraft guard
  (two -60 on 100 ended at -20) and racing `setCreditsTo()` calls could both apply their
  delta. The owner row was only locked, so the waiter read the balance from the snapshot it
  took before the wait. Every change now bumps the owner's row in a new `credit_locks` table
  (created by the same migration) and reads the ledger under a row lock, so racing changes
  serialise on every isolation level; a Postgres snapshot conflict is retried.
- `allow_overdraft` was read with a loose `(bool)` cast, so `CREDITS_ALLOW_OVERDRAFT=off` (or
  `no`, `false`) turned overdraft **on**, and `=1` overdrew while `about` reported `BLOCKED`.
  The guard, the fake and `about` now read it as a boolean (`1`/`true`/`on`/`yes`).
- `credits:modify` stopped at the first entity with insufficient credits: the entities before
  it were charged, the rest were not, and no summary was printed. It now reports each refused
  entity, finishes the run, and exits non-zero when any was refused. The `--allow-overdraft`
  help now says "below `credits.minimum_balance`" rather than "below zero".
- `CreditsModified::$balance` was summed after the commit, without the lock, so it could
  include another writer's rows. It is now the balance the change produced, read under the
  owner lock inside the transaction.
- The README's configuration section left out `key_type` (`CREDITS_KEY_TYPE`), the setting
  uuid- or ulid-keyed creditable models need, and its `about` list left out the two key-type
  rows. Both are documented now, along with the migration being forward-only.
- The README called the `Creditable` interface optional. Every API takes a `Model&Creditable`,
  so it is required.
