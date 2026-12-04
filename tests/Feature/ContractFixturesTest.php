<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Credits\DataTransferObjects\CreditResetResult;
use RoundlyConsulting\Credits\DataTransferObjects\CreditsAvailability;
use RoundlyConsulting\Credits\Enums\ResetPeriod;
use RoundlyConsulting\Credits\Events\CreditHoldCaptured;
use RoundlyConsulting\Credits\Events\CreditHoldExpired;
use RoundlyConsulting\Credits\Events\CreditHoldReleased;
use RoundlyConsulting\Credits\Events\CreditsHeld;
use RoundlyConsulting\Credits\Events\CreditsModified;
use RoundlyConsulting\Credits\Exceptions\InsufficientCreditsException;
use RoundlyConsulting\Credits\Facades\Credits;
use RoundlyConsulting\Credits\Models\Credit;
use RoundlyConsulting\Credits\Models\CreditHold;
use RoundlyConsulting\Credits\Support\CreditResets;
use RoundlyConsulting\Credits\Support\LedgerBounds;
use RoundlyConsulting\Credits\Tests\Fixtures\Budget;
use RoundlyConsulting\Credits\Tests\Fixtures\User;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\Money\Support\RoundingModes;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (credits-for-rust-laravel) copies byte-identical: the
 * SQLite schema of the four tables, the ledger math (display formatting under every rounding
 * mode, the reset period keys, every int64 refusal and overdraft message), and the stored rows,
 * owner-lock versions and event sequence of a fixed scenario with holds, resets, money buckets
 * and nested budgets. Run with CREDITS_WRITE_CONTRACT=1 to rewrite them. Only the default key
 * types on SQLite produce them.
 */

function creditsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('CREDITS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function creditsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * What a call returned, or the class basename and message of what it threw.
 *
 * @return array<string, mixed>
 */
function creditsOutcome(Closure $call): array
{
    try {
        return ['ok' => $call()];
    } catch (Throwable $e) {
        return ['error' => class_basename($e), 'message' => $e->getMessage()];
    }
}

function creditsInstant(?CarbonInterface $at): ?string
{
    return $at === null ? null : CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
}

/** @return array{type: string, id: int|string} */
function creditsOwner(mixed $owner): array
{
    return ['type' => $owner->getMorphClass(), 'id' => $owner->getKey()];
}

/** @return array<string, mixed> */
function creditsReset(CreditResetResult $result): array
{
    return ['reset' => $result->reset, 'period' => $result->period, 'credit' => $result->credit?->getKey()];
}

/** @return array<string, mixed> */
function creditsWithin(CreditsAvailability $availability): array
{
    return [
        'available' => $availability->available,
        'limited_by' => creditsOwner($availability->limitedBy),
        'levels' => $availability->levels,
        'limited_by_ceiling' => $availability->limitedByCeiling,
    ];
}

/** @return array<string, mixed> */
function creditsHoldRow(CreditHold $hold): array
{
    return [
        'id' => $hold->getKey(),
        'creditable' => ['type' => $hold->creditable_type, 'id' => (int) $hold->creditable_id],
        'bucket' => $hold->bucket,
        'amount' => $hold->amount,
        'status' => $hold->status->value,
        'captured_amount' => $hold->captured_amount,
        'credit_id' => $hold->credit_id === null ? null : (int) $hold->credit_id,
        'description' => $hold->description,
        'meta' => $hold->meta,
        'expires_at' => creditsInstant($hold->expires_at),
        'resolved_at' => creditsInstant($hold->resolved_at),
        'origin_hold_id' => $hold->origin_hold_id === null ? null : (int) $hold->origin_hold_id,
        'chain_depth' => (int) $hold->chain_depth,
    ];
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite'
        || KeyType::fromConfig('credits.key_type') !== KeyType::BigInt
        || KeyType::fromConfig('credits.primary_key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['credits', 'credit_locks', 'credit_holds', 'credit_resets'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    creditsContract('schema.sqlite.json', creditsContractJson($tables));
});

it('matches the ledger contract fixture', function (): void {
    app()->setLocale('en');
    Relation::morphMap(['user' => User::class, 'budget' => Budget::class], false);

    // [amount, display scale, rounding, stored scale]
    $formats = [
        [150, null, null, 2], [150, 0, null, 2], [150, 1, null, 2], [-150, 0, null, 2], [125, 1, null, 2],
        [-125, 1, null, 2], [135, 1, 'half_even', 2], [125, 1, 'half_even', 2], [125, 1, 'half_odd', 2],
        [125, 1, 'half_towards_zero', 2], [-125, 1, 'half_towards_zero', 2], [121, 1, 'away_from_zero', 2],
        [-121, 1, 'away_from_zero', 2], [129, 1, 'towards_zero', 2], [-129, 1, 'towards_zero', 2],
        [121, 1, 'positive_infinity', 2], [-121, 1, 'positive_infinity', 2], [129, 1, 'negative_infinity', 2],
        [-129, 1, 'negative_infinity', 2], [7, 3, null, 0], [-7, 2, null, 0], [5, null, null, 3],
        [-5, null, null, 3], [0, 4, null, 2], [PHP_INT_MAX, 6, null, 0], [PHP_INT_MIN, 6, null, 0],
        [PHP_INT_MAX, 0, null, 18], [PHP_INT_MIN, 2, 'half_even', 18], [PHP_INT_MAX, null, null, 18],
        [999, -3, null, 2], [1_000_000_000_000_000_000, 0, null, 18], [500_000_000_000_000_000, 0, 'half_even', 18],
        [1_500_000_000_000_000_000, 0, 'half_even', 18], [-2_500_000_000_000_000_000, 0, 'half_even', 18],
    ];

    $format = [];

    foreach ($formats as [$amount, $scale, $rounding, $stored]) {
        $format[] = [
            'amount' => $amount,
            'scale' => $scale,
            'rounding' => $rounding,
            'stored_scale' => $stored,
            'formatted' => Credits::format($amount, $scale, $rounding === null ? null : RoundingModes::fromValue($rounding, 'credits.rounding', RoundingMode::HalfAwayFromZero), $stored),
        ];
    }

    $periods = [];

    foreach (['2026-11-09T10:00:00Z', '2026-12-28T00:00:00Z', '2027-01-03T23:59:59Z', '2020-12-31T12:00:00Z', '2021-01-03T12:00:00Z', '2024-02-29T23:30:00Z', '2026-01-01T00:00:00Z'] as $instant) {
        $at = CarbonImmutable::parse($instant)->utc();
        $periods[] = [
            'at' => $instant,
            'keys' => array_combine(
                array_map(static fn (ResetPeriod $period): string => $period->value, ResetPeriod::cases()),
                array_map(static fn (ResetPeriod $period): string => $period->key($at), ResetPeriod::cases()),
            ),
        ];
    }

    $keys = [];

    foreach (['  2026-11  ', 'promo-week', '', '   ', str_repeat('k', 64), str_repeat('k', 65), str_repeat('ž', 64), str_repeat('ž', 65)] as $key) {
        $keys[] = ['key' => $key, 'outcome' => creditsOutcome(static fn (): string => CreditResets::key($key, CarbonImmutable::now()))];
    }

    $user = User::query()->create(['name' => 'Ada']);
    $budget = Budget::under(null, 'Acme');

    $bounds = [
        'balance_after' => creditsOutcome(static fn (): int => LedgerBounds::balanceAfter(PHP_INT_MAX, 1, 'default')),
        'balance_after_low' => creditsOutcome(static fn (): int => LedgerBounds::balanceAfter(PHP_INT_MIN, -1, 'promo')),
        'balance_after_fits' => creditsOutcome(static fn (): int => LedgerBounds::balanceAfter(PHP_INT_MAX, -1, 'default')),
        'available' => creditsOutcome(static fn (): int => LedgerBounds::available(PHP_INT_MIN, 1, 'default')),
        'delta' => creditsOutcome(static fn (): int => LedgerBounds::delta(PHP_INT_MAX, -1, 'default')),
        'delta_low' => creditsOutcome(static fn (): int => LedgerBounds::delta(PHP_INT_MIN, 1, 'promo')),
        'balance_refused' => LedgerBounds::balanceOverflow('default')->getMessage(),
        'balance' => creditsOutcome(static fn (): int => LedgerBounds::balance('9223372036854775808', 'default')),
        'balance_negative' => creditsOutcome(static fn (): int => LedgerBounds::balance('-9223372036854775809', 'promo')),
        'total_refused' => LedgerBounds::totalOverflow(null)->getMessage(),
        'total' => creditsOutcome(static fn (): int => LedgerBounds::total('18446744073709551614', null)),
        'total_buckets' => creditsOutcome(static fn (): int => LedgerBounds::total('18446744073709551614', ['default', 'promo'])),
        'total_buckets_refused' => LedgerBounds::totalOverflow(['default', 'promo'])->getMessage(),
    ];

    $insufficient = [
        'plain' => (new InsufficientCreditsException($user, -150, 100))->getMessage(),
        'above_minimum' => (new InsufficientCreditsException($user, -150, 100, 20))->getMessage(),
        'negative_minimum' => (new InsufficientCreditsException($user, -150, 100, -50))->getMessage(),
        'within_parent' => (new InsufficientCreditsException($budget, -150, 100, 20, $user))->getMessage(),
        'ceiling' => (new InsufficientCreditsException($budget, -150, 100, 0, $user, true))->getMessage(),
        'ceiling_self' => (new InsufficientCreditsException($user, -150, 100, 0, $user, true))->getMessage(),
        'not_parent' => (new InsufficientCreditsException($user, -150, 100, 0, $user))->getMessage(),
        'min_int' => (new InsufficientCreditsException($user, PHP_INT_MIN, PHP_INT_MIN, PHP_INT_MAX))->getMessage(),
    ];

    Relation::morphMap([], false);

    creditsContract('ledger.json', creditsContractJson([
        'format' => $format,
        'periods' => $periods,
        'period_keys' => $keys,
        'bounds' => $bounds,
        'insufficient' => $insufficient,
    ]));
});

it('matches the wire contract fixture', function (): void {
    app()->setLocale('en');
    Relation::morphMap(['user' => User::class, 'budget' => Budget::class], false);
    config()->set('credits.holds.enabled', true);
    config()->set('credits.parents.enabled', true);
    config()->set('credits.currencies', ['store_credit' => 'EUR', 'points' => 'PTS']);
    Carbon::setTestNow('2026-11-09 10:00:00');
    CarbonImmutable::setTestNow('2026-11-09 10:00:00');

    $events = [];
    Event::listen(CreditsModified::class, function (CreditsModified $event) use (&$events): void {
        $events[] = ['event' => 'CreditsModified', 'creditable' => creditsOwner($event->creditable), 'credit' => $event->credit->getKey(), 'balance' => $event->balance];
    });
    Event::listen(CreditsHeld::class, function (CreditsHeld $event) use (&$events): void {
        $events[] = ['event' => 'CreditsHeld', 'creditable' => creditsOwner($event->creditable), 'hold' => $event->hold->getKey(), 'available' => $event->available];
    });
    Event::listen(CreditHoldCaptured::class, function (CreditHoldCaptured $event) use (&$events): void {
        $events[] = ['event' => 'CreditHoldCaptured', 'creditable' => creditsOwner($event->creditable), 'hold' => $event->hold->getKey(), 'credit' => $event->credit->getKey(), 'released' => $event->released];
    });
    Event::listen(CreditHoldReleased::class, function (CreditHoldReleased $event) use (&$events): void {
        $events[] = ['event' => 'CreditHoldReleased', 'hold' => $event->hold->getKey()];
    });
    Event::listen(CreditHoldExpired::class, function (CreditHoldExpired $event) use (&$events): void {
        $events[] = ['event' => 'CreditHoldExpired', 'hold' => $event->hold->getKey()];
    });

    try {
        $ada = User::query()->create(['name' => 'Ada']);
        $lin = User::query()->create(['name' => 'Lin']);
        $steps = [];
        $step = static function (string $name, Closure $call) use (&$steps): void {
            $steps[] = ['step' => $name] + creditsOutcome($call);
        };
        $id = static fn (mixed $model): mixed => $model?->getKey();

        // Plain buckets.
        $step('grant', fn () => $id(Credits::for($ada)->add(100, 'Welcome', ['source' => 'signup'])));
        $step('grant promo', fn () => $id(Credits::for($ada)->bucket('promo')->add(50)));
        $step('deduct', fn () => $id(Credits::for($ada)->deduct(30, 'Report')));
        $step('deduct too much', fn () => $id(Credits::for($ada)->deduct(1000)));
        $step('deduct negative', fn () => $id(Credits::for($ada)->deduct(-5)));
        $step('add negative', fn () => $id(Credits::for($ada)->add(-5)));
        $step('modify zero', fn () => $id(Credits::for($ada)->modify(0)));
        $step('overdraft', fn () => $id(Credits::for($lin)->allowOverdraft()->deduct(25)));
        $step('set to', fn () => $id(Credits::for($ada)->setTo(200, 'Top up')));
        $step('set to again', fn () => $id(Credits::for($ada)->setTo(200)));
        $step('balance', fn () => Credits::balance($ada));
        $step('balance promo', fn () => Credits::balance($ada, 'promo'));
        $step('total', fn () => Credits::total($ada));
        $step('total of', fn () => Credits::total($ada, ['promo', 'promo', 'missing']));
        $step('total of none', fn () => Credits::total($ada, []));
        $step('lin balance', fn () => $lin->creditsBalance());
        $step('has', fn () => [$ada->hasCredits(200), $ada->hasCredits(201)]);
        $step('display', fn () => $ada->displayCreditsBalance(null, 2));

        // Holds.
        $hold = null;
        $step('hold', function () use ($ada, &$hold, $id) {
            $hold = Credits::for($ada)->hold(40, CarbonImmutable::now()->addHour(), 'Order 7', ['order' => 7]);

            return $id($hold);
        });
        $step('held', fn () => [Credits::held($ada), Credits::available($ada), $ada->hasAvailableCredits(160), $ada->hasAvailableCredits(161)]);
        $step('deduct over available', fn () => $id(Credits::for($ada)->deduct(161)));
        $step('hold too much', fn () => $id(Credits::for($ada)->hold(161)));
        $step('hold zero', fn () => $id(Credits::for($ada)->hold(0)));
        $step('hold in the past', fn () => $id(Credits::for($ada)->hold(1, CarbonImmutable::now()->subMinute())));
        $step('capture foreign', fn () => $id(Credits::for($lin)->capture($hold)));
        $step('capture too much', fn () => $id(Credits::capture($hold, 41)));
        $step('capture', fn () => $id(Credits::capture($hold, 25, 'Order 7 shipped')));
        $step('capture again', fn () => $id(Credits::capture($hold)));
        $step('release captured', fn () => $id(Credits::release($hold)));
        $second = null;
        $step('hold second', function () use ($ada, &$second, $id) {
            $second = Credits::for($ada)->bucket('promo')->hold(10);

            return $id($second);
        });
        $step('release', fn () => $id(Credits::for($ada)->release($second)));
        $step('hold expiring', fn () => $id(Credits::for($ada)->hold(5, CarbonImmutable::now()->addMinute())));
        $step('hold overdrawn', fn () => $id(Credits::for($lin)->allowOverdraft()->hold(15)));
        $overdrawn = CreditHold::query()->latest('id')->first();
        $step('capture over hold', fn () => $id(Credits::capture($overdrawn, 20, null, null, true)));
        Carbon::setTestNow('2026-11-09 10:02:00');
        CarbonImmutable::setTestNow('2026-11-09 10:02:00');
        $step('expire holds', fn () => Credits::expireHolds());
        $step('expire holds again', fn () => Credits::expireHolds());

        // Periodic resets.
        $step('reset', fn () => creditsReset(Credits::for($ada)->reset(ResetPeriod::Monthly, 500)));
        $step('reset again', fn () => creditsReset(Credits::for($ada)->reset(ResetPeriod::Monthly, 900)));
        $step('reset key', fn () => creditsReset(Credits::for($ada)->bucket('promo')->reset('promo-week', 0, 'Promo over')));
        $step('reset bad key', fn () => creditsReset(Credits::for($ada)->reset('  ')));

        // Money buckets.
        $step('money add', fn () => $id($ada->modifyCreditsMoney(Money::ofMinor(1050, 'EUR'), 'Refund', null, false, 'store_credit')));
        $step('money mismatch', fn () => $id($ada->modifyCreditsMoney(Money::ofMinor(100, 'USD'), null, null, false, 'store_credit')));
        $step('money plain bucket', fn () => $id($ada->modifyCreditsMoney(Money::ofMinor(100, 'EUR'))));
        $step('money points', fn () => $id(Credits::for($ada)->bucket('points')->addMoney(Money::ofMinor(7, 'PTS'))));
        $step('money balance', fn () => $ada->creditsBalanceMoney('store_credit')->minor());
        $step('money display', fn () => [$ada->displayCreditsBalance('store_credit'), $ada->displayCreditsBalance('store_credit', 0), $ada->displayCreditsBalance('points', 2)]);
        $step('money format en', fn () => $ada->formatCreditsBalance('store_credit', 'en'));
        $step('money format sk', fn () => $ada->formatCreditsBalance('store_credit', 'sk'));
        $step('currency', fn () => [Credits::currency('store_credit')?->code, Credits::currency('points')?->code, Credits::currency()?->code]);

        // Nested budgets.
        $company = Budget::under(null, 'Acme', 1000);
        $team = Budget::under($company, 'Research', 300);
        $person = Budget::under($team, 'Ada', 100);
        $agent = Budget::under(null, 'Agent', 10);
        $within = static fn (Budget $owner, array $also = []): array => creditsWithin(Credits::availableWithin($owner, null, $also));

        $step('chain debit', fn () => $id(Credits::for($person)->deduct(50, 'Lunch')));
        $step('within', fn () => $within($person));
        $step('blocked by self', fn () => $id(Credits::for($person)->deduct(60)));
        $step('grant person', fn () => $id(Credits::for($person)->add(1000)));
        $step('blocked by team', fn () => $id(Credits::for($person)->deduct(400)));
        $step('within after grant', fn () => $within($person));
        $step('chain hold', function () use ($person, $id) {
            return $id(Credits::for($person)->hold(20, null, 'Taxi'));
        });
        $origin = CreditHold::query()->whereNull('origin_hold_id')->latest('id')->first();
        $linked = CreditHold::query()->whereNotNull('origin_hold_id')->latest('id')->first();
        $step('capture linked', fn () => $id(Credits::capture($linked)));
        $step('chain capture', fn () => $id(Credits::capture($origin, 15)));
        $step('ceiling blocks', fn () => $id(Credits::for($person)->alsoWithin($agent)->deduct(20)));
        $step('within ceiling', fn () => $within($person, [$agent]));
        $step('ceiling debit', fn () => $id(Credits::for($person)->alsoWithin($agent)->deduct(5)));
        $step('chain set lower', fn () => $id(Credits::for($person)->setTo(900)));
        $step('chain reset', fn () => creditsReset(Credits::for($team)->reset('2026-Q4', 50)));
        $step('levels', fn () => array_map(static fn (Budget $budget): array => [Credits::balance($budget), Credits::held($budget)], [$company, $team, $person, $agent]));

        $credits = Credit::query()->withTrashed()->orderBy('id')->get()->map(static fn (Credit $credit): array => [
            'id' => $credit->getKey(),
            'creditable' => ['type' => $credit->creditable_type, 'id' => (int) $credit->creditable_id],
            'bucket' => $credit->bucket,
            'amount' => $credit->amount,
            'description' => $credit->description,
            'meta' => $credit->meta,
            'created_at' => creditsInstant($credit->created_at),
        ])->all();

        $holds = CreditHold::query()->withTrashed()->orderBy('id')->get()->map(creditsHoldRow(...))->all();

        $resets = DB::table('credit_resets')->orderBy('creditable_type')->orderBy('creditable_id')->orderBy('bucket')->orderBy('period')->get()->map(static fn (object $row): array => [
            'creditable' => ['type' => $row->creditable_type, 'id' => (int) $row->creditable_id],
            'bucket' => $row->bucket,
            'period' => $row->period,
            'reset_to' => (int) $row->reset_to,
            'credit_id' => $row->credit_id === null ? null : (int) $row->credit_id,
        ])->all();

        $locks = DB::table('credit_locks')->orderBy('creditable_type')->orderBy('creditable_id')->get()->map(static fn (object $row): array => [
            'creditable' => ['type' => $row->creditable_type, 'id' => (int) $row->creditable_id],
            'version' => (int) $row->version,
        ])->all();

        creditsContract('wire.json', creditsContractJson([
            'steps' => $steps,
            'credits' => $credits,
            'holds' => $holds,
            'resets' => $resets,
            'locks' => $locks,
            'events' => $events,
        ]));
    } finally {
        Relation::morphMap([], false);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }
});
