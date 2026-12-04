<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records that two receipts were one handover at the counter.
 *
 * A couple package is one price paid once. The ledger has to hold a row per
 * member, because a membership's paid amount is the sum of the payments
 * against it and a refund has to name whose money is going back - so the
 * 20,000 becomes 10,000 on each of their receipts.
 *
 * Read back without this column, that looks like two people each paid 10,000.
 * The payments page says Kamala paid, and Kamala paid nothing: Nimal handed
 * over the whole 20,000. Anyone reconciling the drawer against the report, or
 * asking who settled a package, is reading something that did not happen.
 *
 * `settled_from_payment_id` points from the carried half back to the receipt
 * the money was actually taken on. Null - every payment in the system today -
 * means the member named on the row paid it themselves.
 *
 * It is deliberately not a `paid_by_member_id`. The payer is one fact derived
 * from the origin receipt, and storing it separately gives two places for the
 * same truth to be recorded and one of them to drift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('settled_from_payment_id')
                ->nullable()
                ->after('refund_of_payment_id')
                ->constrained('payments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['settled_from_payment_id']);
            $table->dropColumn('settled_from_payment_id');
        });
    }
};
