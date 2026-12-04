<?php

declare(strict_types=1);

namespace RoundlyConsulting\Credits\Exceptions;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Credits\Support\CreditParents;
use RoundlyConsulting\Credits\Support\Int64;

/**
 * A debit would take the bucket below `credits.minimum_balance`. `$available` is the raw
 * balance and `$minimum` the floor the guard enforced, so `$available - $minimum` is what
 * could be spent; the message shows that amount whenever the floor is not 0.
 *
 * `$creditable` is the owner that blocked. On an owner with credit parents that can be an
 * ancestor: `$requestedBy` is then the owner the call was made on, and the message names the
 * blocking owner (`ownerType()`, `ownerKey()`). An extra ceiling (`alsoWithin`) that blocks is
 * named the same way, with {@see self::blockedByCeiling()}.
 */
final class InsufficientCreditsException extends CreditsException
{
    public function __construct(
        public readonly Model $creditable,
        public readonly int $requested,
        public readonly int $available,
        public readonly int $minimum = 0,
        public readonly ?Model $requestedBy = null,
        public readonly bool $ceiling = false,
    ) {
        parent::__construct(match (true) {
            $this->blockedByParent() || $this->blockedByCeiling() => (string) trans('credits::messages.insufficient_within_parent', [
                'owner' => CreditParents::identity($creditable),
                'requested' => self::magnitude($requested),
                'available' => Int64::subtract($available, $minimum),
            ]),
            $minimum === 0 => (string) trans('credits::messages.insufficient', [
                'requested' => self::magnitude($requested),
                'available' => $available,
            ]),
            default => (string) trans('credits::messages.insufficient_above_minimum', [
                'requested' => self::magnitude($requested),
                'spendable' => Int64::subtract($available, $minimum),
                'minimum' => $minimum,
            ]),
        });
    }

    /**
     * The exact size of the requested change: `abs(PHP_INT_MIN)` is a float, which rendered as
     * `9.2233720368548E+18`.
     */
    private static function magnitude(int $requested): string
    {
        return ltrim((string) $requested, '-');
    }

    /** Whether a credit parent of the owner the call was made on blocked it, not that owner itself. */
    public function blockedByParent(): bool
    {
        return ! $this->ceiling && $this->requestedBy !== null && ! $this->requestedBy->is($this->creditable);
    }

    /** Whether an extra ceiling (`alsoWithin`), or one of its parents, blocked it. */
    public function blockedByCeiling(): bool
    {
        return $this->ceiling;
    }

    /** The blocking owner's morph type. */
    public function ownerType(): string
    {
        return $this->creditable->getMorphClass();
    }

    /** The blocking owner's key. */
    public function ownerKey(): mixed
    {
        return $this->creditable->getKey();
    }
}
