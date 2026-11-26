<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SRS 17 - A payment status for a row that should never have existed.
 *
 * Distinct from REFUNDED, and the distinction is the whole point. A refund
 * says money was taken and later handed back; it belongs in the day's figures
 * twice, once each way. A void says the money was never taken at all -
 * reception keyed the same payment twice, or against the wrong screen - and
 * putting that through as a refund would tell the accountant the gym returned
 * cash it never had.
 *
 * Nothing else needs changing to make the totals right: Payment::scopeCompleted
 * already lists the statuses that count, and VOID is not one of them, so a
 * voided row drops out of every balance, invoice total and revenue report the
 * moment it is marked. The row itself stays, visible, with its reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setStatuses(['COMPLETED', 'PENDING', 'FAILED', 'REFUNDED', 'VOID']);
    }

    public function down(): void
    {
        /*
         * A voided row cannot simply become COMPLETED again - that would put
         * money back into the books that was never taken. FAILED is the
         * closest of the remaining statuses: it also means "this one did not
         * happen", and it is likewise excluded from scopeCompleted, so the
         * totals do not move.
         */
        DB::table('payments')->where('status', 'VOID')->update(['status' => 'FAILED']);

        $this->setStatuses(['COMPLETED', 'PENDING', 'FAILED', 'REFUNDED']);
    }

    /**
     * Rewrite the status enum.
     *
     * Raw SQL because an enum's member list is not something the schema
     * builder can change: it can only drop and recreate the column, which on
     * a populated payments table would throw the ledger away.
     *
     * New values go on the END. MySQL stores an enum as the position of the
     * value rather than its text, so inserting one in the middle silently
     * relabels every row at or after that position.
     *
     * @param  array<int, string>  $values
     */
    private function setStatuses(array $values): void
    {
        $list = implode(', ', array_map(fn (string $value) => "'".$value."'", $values));

        DB::statement("ALTER TABLE payments MODIFY COLUMN status ENUM({$list}) NOT NULL DEFAULT 'COMPLETED'");
    }
};
