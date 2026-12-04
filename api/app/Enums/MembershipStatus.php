<?php

namespace App\Enums;

/** SRS 5 - Membership statuses. */
enum MembershipStatus: string
{
    case PENDING = 'PENDING';
    case ACTIVE = 'ACTIVE';
    case EXPIRED = 'EXPIRED';
    case SUSPENDED = 'SUSPENDED';
    case CANCELLED = 'CANCELLED';

    /** Only an ACTIVE term grants access at the turnstile (SRS 10). */
    public function allowsEntry(): bool
    {
        return $this === self::ACTIVE;
    }

    /**
     * The statuses that let a member through the door, as a list for a query.
     *
     * Derived from allowsEntry() rather than written out again, so the two
     * can never disagree - a second hand-maintained list is how a status
     * added later ends up admitting people at the turnstile but not on the
     * readers, or the other way round.
     *
     * @return list<string>
     */
    public static function admitting(): array
    {
        return array_values(array_map(
            fn (self $case) => $case->value,
            array_filter(self::cases(), fn (self $case) => $case->allowsEntry()),
        ));
    }

    /** Terminal states never transition again, so jobs can skip them. */
    public function isTerminal(): bool
    {
        return in_array($this, [self::EXPIRED, self::CANCELLED], true);
    }

    public function label(): string
    {
        return ucfirst(strtolower($this->name));
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
