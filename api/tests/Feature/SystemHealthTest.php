<?php

namespace Tests\Feature;

use App\Models\ScheduledTaskRun;
use App\Services\SystemHealthService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Can the system tell you whether its automatic side is actually running?
 *
 * Everything that happens without somebody pressing a button hangs off one
 * cron entry calling `schedule:run`. A missing entry fails silently: nothing
 * errors, memberships just stop expiring, and the reader keeps admitting
 * somebody whose term ran out in October.
 *
 * The test that matters here is the unhappy one. A health panel that says
 * "all good" when the scheduler is dead is worse than no panel, because it
 * is the thing somebody checks before concluding the problem is elsewhere.
 */
class SystemHealthTest extends TestCase
{
    use RefreshDatabase;

    private function beat(?string $at): void
    {
        if ($at === null) {
            return;
        }

        ScheduledTaskRun::create([
            'task' => ScheduledTaskRun::HEARTBEAT,
            'last_run_at' => $at,
            'last_success_at' => $at,
            'runs' => 1,
        ]);
    }

    private function report(): array
    {
        return app(SystemHealthService::class)->report();
    }

    /* --------------------------------------------------- the scheduler */

    #[Test]
    public function a_cron_entry_that_was_never_added_is_reported_as_never_run(): void
    {
        $report = $this->report();

        $this->assertSame('NEVER_RUN', $report['scheduler']['state']);
        $this->assertFalse($report['scheduler']['healthy']);

        // The fix has to be in the panel. The person reading it is usually
        // not the person who can log into a server, and both of the things
        // that go wrong - the path and the PHP binary - are in this line.
        $this->assertStringContainsString('schedule:run', $report['scheduler']['cron_line']);
        $this->assertStringContainsString(base_path(), $report['scheduler']['cron_line']);
        $this->assertStringContainsString('memberships will not expire', $report['scheduler']['what_to_do']);
    }

    #[Test]
    public function a_scheduler_that_ran_a_moment_ago_is_healthy(): void
    {
        $this->beat(now()->subSeconds(30)->toDateTimeString());

        $report = $this->report();

        $this->assertSame('RUNNING', $report['scheduler']['state']);
        $this->assertTrue($report['scheduler']['healthy']);
        // Nothing to do, so nothing is said. A panel that always shows a
        // remedy trains people to skip past it.
        $this->assertNull($report['scheduler']['cron_line']);
    }

    #[Test]
    public function a_few_minutes_late_is_still_healthy(): void
    {
        /*
         * A shared host under load runs cron a minute or two late without
         * anything being wrong. Alarming at two minutes would have this page
         * crying wolf daily, and a page that cries wolf is ignored on the
         * morning it is right.
         */
        $this->beat(now()->subMinutes(4)->toDateTimeString());

        $this->assertSame('RUNNING', $this->report()['scheduler']['state']);
    }

    #[Test]
    public function a_scheduler_that_has_stopped_is_reported_stale(): void
    {
        $this->beat(now()->subHours(9)->toDateTimeString());

        $report = $this->report();

        $this->assertSame('STALE', $report['scheduler']['state']);
        $this->assertFalse($report['scheduler']['healthy']);
        $this->assertSame(540, $report['scheduler']['minutes_ago']);
        // Different advice from NEVER_RUN on purpose: the entry exists and
        // has stopped, so sending somebody to add one again wastes the call
        // to their host.
        $this->assertStringContainsString('exists but has stopped', $report['scheduler']['what_to_do']);
    }

    /* ------------------------------------------------- the task statuses */

    #[Test]
    public function a_task_that_ran_last_night_is_fine(): void
    {
        $this->beat(now()->toDateTimeString());

        ScheduledTaskRun::create([
            'task' => 'biometric:sync-access',
            'last_run_at' => now()->subHours(10),
            'last_success_at' => now()->subHours(10),
            'runs' => 30,
        ]);

        $task = collect($this->report()['tasks'])->firstWhere('task', 'biometric:sync-access');

        $this->assertSame('OK', $task['state']);
        $this->assertSame('Update the fingerprint readers', $task['label']);
    }

    #[Test]
    public function a_daily_task_that_has_missed_a_night_is_overdue(): void
    {
        // The scheduler is alive, so this is not a cron problem - something
        // is wrong with the task itself, and saying so points at the right
        // thing.
        $this->beat(now()->toDateTimeString());

        ScheduledTaskRun::create([
            'task' => 'memberships:expire',
            'last_run_at' => now()->subHours(50),
            'last_success_at' => now()->subHours(50),
            'runs' => 3,
        ]);

        $task = collect($this->report()['tasks'])->firstWhere('task', 'memberships:expire');

        $this->assertSame('OVERDUE', $task['state']);
    }

    #[Test]
    public function a_task_whose_last_run_failed_says_so_and_why(): void
    {
        $this->beat(now()->toDateTimeString());

        ScheduledTaskRun::create([
            'task' => 'gms:backup --type=DAILY',
            'last_run_at' => now()->subHour(),
            'last_success_at' => now()->subDay(),
            'last_failure_at' => now()->subHour(),
            'last_error' => 'mysqldump: command not found',
            'runs' => 9,
            'failures' => 1,
        ]);

        $task = collect($this->report()['tasks'])->firstWhere('task', 'gms:backup --type=DAILY');

        $this->assertSame('FAILING', $task['state']);
        // The reason, not just the colour. "Failing" on its own sends
        // somebody to server logs they cannot reach on this host.
        $this->assertSame('mysqldump: command not found', $task['last_error']);
    }

    #[Test]
    public function a_daily_task_is_not_flagged_on_the_day_cron_was_set_up(): void
    {
        /*
         * The scheduler started an hour ago and the nightly tasks have not
         * come round yet. Five red rows for that is how a page gets ignored,
         * so they read as waiting rather than broken.
         */
        $this->beat(now()->toDateTimeString());

        foreach ($this->report()['tasks'] as $task) {
            if ($task['last_success_at'] === null) {
                $this->assertSame('WAITING', $task['state'], $task['task']);
            }
        }
    }

    #[Test]
    public function with_no_scheduler_at_all_the_tasks_do_not_claim_to_be_waiting(): void
    {
        // Nothing is waiting for its turn when nothing is going to run.
        foreach ($this->report()['tasks'] as $task) {
            $this->assertSame('UNKNOWN', $task['state'], $task['task']);
        }
    }

    /* ----------------------------------------------- recording, and access */

    #[Test]
    public function a_task_is_filed_under_its_command_not_its_description(): void
    {
        /*
         * The description is prose written for `schedule:list` and changes
         * whenever somebody improves the wording. Keyed on that, every
         * historical row would be orphaned by an edit to a sentence.
         */
        $this->assertSame(
            'memberships:expire',
            ScheduledTaskRun::taskKey('"/usr/local/bin/php" "artisan" memberships:expire', 'Expire lapsed memberships'),
        );

        $this->assertSame(
            'gms:backup --type=DAILY',
            ScheduledTaskRun::taskKey('"php" "artisan" gms:backup --type=DAILY', null),
        );

        // A closure has no command, and is named explicitly instead.
        $this->assertSame('heartbeat', ScheduledTaskRun::taskKey('', 'heartbeat'));
    }

    #[Test]
    public function recording_a_run_counts_it_rather_than_adding_a_row(): void
    {
        // A status board, not a history. A row per run would be a million
        // rows a year for the every-minute tasks.
        ScheduledTaskRun::record('biometric:sync', true);
        ScheduledTaskRun::record('biometric:sync', true);
        ScheduledTaskRun::record('biometric:sync', false, 'Device 192.0.2.10 did not answer');

        $row = ScheduledTaskRun::where('task', 'biometric:sync')->firstOrFail();

        $this->assertSame(1, ScheduledTaskRun::count());
        $this->assertSame(3, $row->runs);
        $this->assertSame(1, $row->failures);
        $this->assertSame('Device 192.0.2.10 did not answer', $row->last_error);
    }

    #[Test]
    public function a_long_error_is_truncated_rather_than_lost(): void
    {
        // The column has a limit, and a write that silently fails would lose
        // the failure entirely - which is the one thing this table exists for.
        ScheduledTaskRun::record('gms:backup --type=DAILY', false, str_repeat('x', 900));

        $row = ScheduledTaskRun::where('task', 'gms:backup --type=DAILY')->firstOrFail();

        $this->assertSame(500, mb_strlen($row->last_error));
    }

    #[Test]
    public function the_panel_is_behind_the_settings_permission(): void
    {
        // The report names this installation's own filesystem path, which is
        // not something to hand to every logged-in receptionist.
        $this->actingAs($this->userWithRole(Permissions::ROLE_RECEPTIONIST))
            ->getJson('/api/system/health')
            ->assertForbidden();

        $this->actingAs($this->admin())
            ->getJson('/api/system/health')
            ->assertOk()
            ->assertJsonPath('data.scheduler.state', 'NEVER_RUN')
            ->assertJsonStructure(['data' => ['scheduler', 'tasks' => [['task', 'label', 'state']]]]);
    }
}
