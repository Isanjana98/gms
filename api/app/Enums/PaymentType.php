<?php

namespace App\Enums;

/** SRS 17 - What a payment row is for. */
enum PaymentType: string
{
    case MEMBERSHIP = 'MEMBERSHIP';
    case RENEWAL = 'RENEWAL';
    case REGISTRATION_FEE = 'REGISTRATION_FEE';
    case PERSONAL_TRAINING = 'PERSONAL_TRAINING';
    case OTHER = 'OTHER';
    case REFUND = 'REFUND';

    /**
     * Money carried from one membership to another when a member upgrades.
     *
     * Always written as a matched pair that sums to nothing: a negative row
     * leaving the term being replaced and a positive row arriving on the new
     * one. No cash crosses the counter, so a day's takings must not count it
     * — see Payment::scopeCash().
     */
    case CREDIT_TRANSFER = 'CREDIT_TRANSFER';

    public function label(): string
    {
        return ucwords(strtolower(str_replace('_', ' ', $this->name)));
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
