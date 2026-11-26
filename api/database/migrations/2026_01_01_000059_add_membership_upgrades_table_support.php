<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SRS 6 - Upgrading a running membership to a different plan.
 *
 * Two things are needed, and they are here together because neither is any
 * use without the other.
 *
 * `upgraded_from_id` is deliberately not `renewed_from_id`. A renewal is a
 * term that begins where the last one ended; an upgrade replaces a term that
 * is still running. They produce different receipts, different revenue
 * reporting and different conversations at the desk, and collapsing them into
 * one column would mean no report could ever tell them apart again.
 *
 * `CREDIT_TRANSFER` is how the money moves. What the member paid for the term
 * they are leaving is carried onto the new one as a matched pair of ledger
 * rows - out of the old, into the new - rather than by editing the original
 * payment. The receipt they were handed stays in the ledger exactly as it was
 * printed, which is the same rule refunds already follow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('upgraded_from_id')
                ->nullable()
                ->after('renewed_from_id')
                ->constrained('memberships')
                ->nullOnDelete();
        });

        $this->setPaymentTypes([
            'MEMBERSHIP',
            'RENEWAL',
            'REGISTRATION_FEE',
            'PERSONAL_TRAINING',
            'OTHER',
            'REFUND',
            'CREDIT_TRANSFER',
        ]);
    }

    public function down(): void
    {
        // Nothing can remain on a value the column is about to lose, or MySQL
        // silently rewrites those rows to an empty string.
        DB::table('payments')
            ->where('payment_type', 'CREDIT_TRANSFER')
            ->update(['payment_type' => 'OTHER']);

        $this->setPaymentTypes([
            'MEMBERSHIP',
            'RENEWAL',
            'REGISTRATION_FEE',
            'PERSONAL_TRAINING',
            'OTHER',
            'REFUND',
        ]);

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropForeign(['upgraded_from_id']);
            $table->dropColumn('upgraded_from_id');
        });
    }

    /**
     * Rewrite the payment_type enum.
     *
     * Raw SQL because an enum's member list is not something the schema
     * builder can change: it can only drop and recreate the column, which on
     * a populated payments table would throw the ledger away.
     *
     * @param  array<int, string>  $values
     */
    private function setPaymentTypes(array $values): void
    {
        $list = implode(', ', array_map(fn (string $value) => "'".$value."'", $values));

        DB::statement("ALTER TABLE payments MODIFY COLUMN payment_type ENUM({$list}) NOT NULL DEFAULT 'MEMBERSHIP'");
    }
};
