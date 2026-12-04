<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SRS 6 - Packages that cover more than one member.
 *
 * A "Couple 3 Months" plan was until now an ordinary plan that happened to be
 * named after two people. Selling it to a couple meant creating a membership
 * for each of them at the full package price, so a 20,000 package arrived in
 * the books as 40,000 and each member's record claimed they owed the whole of
 * it on their own. Nothing in the data said the two terms were one sale.
 *
 * `members_covered` is what makes the plan's price a package price rather
 * than a per-person price. It defaults to 1, so every plan that exists keeps
 * behaving exactly as it does today; a gym turns a plan into a couple plan by
 * setting it to 2.
 *
 * `partner_membership_id` records that two terms were sold together. It is
 * needed because the split is only half the problem: without the link,
 * renewing one half, refunding it or reading a report gives no way to find
 * the other half, and the pair drifts apart silently. Mutual - each side
 * points at the other - because with two members there is no primary one, and
 * asking which of a couple is the "main" member is a question the gym should
 * never have to answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('members_covered')->default(1)->after('price');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('partner_membership_id')
                ->nullable()
                ->after('upgraded_from_id')
                ->constrained('memberships')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_membership_id');
        });

        Schema::table('membership_plans', function (Blueprint $table) {
            $table->dropColumn('members_covered');
        });
    }
};
