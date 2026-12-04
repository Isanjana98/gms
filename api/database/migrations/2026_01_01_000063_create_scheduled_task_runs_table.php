<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof that the scheduler is actually running.
 *
 * Everything that happens without somebody pressing a button - memberships
 * expiring, readers being told who may come in, reminders, backups - hangs
 * off one cron entry calling `schedule:run`. If that entry is missing, wrong
 * about the PHP binary, or pointing at the wrong directory, nothing fails
 * loudly. Memberships simply stop expiring, and the first anyone knows is a
 * member walking in on a term that ran out three weeks ago.
 *
 * A row per task, rewritten on each run, so the panel can say when each one
 * last ran and whether it worked. Deliberately a table and not the cache: a
 * cache that gets cleared, or a file cache that does not survive a deploy,
 * would report the scheduler as dead when it is fine - and an alarm that
 * cries wolf gets ignored exactly when it is right.
 *
 * `heartbeat` is a task like any other, running every minute and doing
 * nothing. It is what distinguishes "the scheduler is not running" from "the
 * scheduler is running and nothing was due yet today".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table) {
            $table->id();

            // The artisan command, or 'heartbeat'. One row per task, updated
            // in place: this is a status board, not a history, and a row per
            // run would be a million rows a year for the minute tasks.
            $table->string('task', 150)->unique();

            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();

            // Trimmed hard. This is for telling someone what went wrong, not
            // for storing output - and a stack trace in a status table is how
            // a status table becomes the biggest one in the database.
            $table->string('last_error', 500)->nullable();

            $table->unsignedInteger('runs')->default(0);
            $table->unsignedInteger('failures')->default(0);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_runs');
    }
};
