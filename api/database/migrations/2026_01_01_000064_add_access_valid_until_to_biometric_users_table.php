<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What expiry date was last written onto the reader for this member.
 *
 * Until now the reader was told only *whether* a member may come in, with
 * the validity window on the device left at a far horizon. That means the
 * device never expires anybody by itself: a membership lapsing is a fact in
 * the database, and the door keeps opening until something here says
 * otherwise.
 *
 * Writing the member's real `access_until` onto the device instead makes the
 * terminal enforce expiry on its own - through a network outage, a dead cron
 * entry, or this application being down altogether.
 *
 * The column is needed because the sync only talks to a reader when
 * something has *changed*. Without somewhere to record the date that was
 * pushed, a renewal that moves the expiry from March to June would look
 * identical to the sync (still admitted, still enabled) and would never be
 * sent - and the member would be refused in March by a device nobody had
 * told.
 *
 * NULL means the far horizon the device was given before this existed, which
 * is every enrolled member today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biometric_users', function (Blueprint $table) {
            $table->date('access_valid_until')->nullable()->after('access_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('biometric_users', function (Blueprint $table) {
            $table->dropColumn('access_valid_until');
        });
    }
};
