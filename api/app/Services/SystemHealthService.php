<?php

namespace App\Services;

use App\Models\ScheduledTaskRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Is the system doing the things nobody presses a button for?
 *
 * There is one answer that matters here: has the scheduler run recently.
 * Everything automatic in this application - memberships expiring, readers
 * being told who may come in, expiry reminders, nightly backups - hangs off
 * a single cron entry calling `schedule:run`. A missing or misconfigured
 * entry fails in total silence. Nothing errors; things simply stop
 * happening, and the first anyone knows is a member walking in on a term
 * that ran out three weeks ago.
 *
 * Written to be read by someone who is not a developer. What an owner or a
 * receptionist needs is "yes, it is running", or "no, and here is the line
 * to give your host".
 */
class SystemHealthService
{
    /**
     * How long without a heartbeat before something is wrong.
     *
     * The heartbeat is scheduled every minute, so a few minutes' silence
     * means cron is not calling us. Five rather than two: a shared host
     * under load can be a couple of minutes late without anything being
     * broken, and an alarm that cries wolf gets ignored exactly when it is
     * right.
     */
    private const STALE_AFTER_MINUTES = 5;

    /** The tasks worth naming on the panel, and what each one is for. */
    private const WATCHED = [
        'memberships:expire' => [
            'label' => 'Expire lapsed memberships',
            'detail' => 'Marks terms expired once their grace period runs out. Runs 00:15 daily.',
            'expect_within_hours' => 25,
        ],
        'biometric:sync-access' => [
            'label' => 'Update the fingerprint readers',
            'detail' => 'Disables expired members on every reader, and lets back in anyone who renewed. Runs 00:30 daily.',
            'expect_within_hours' => 25,
        ],
        'biometric:sync' => [
            'label' => 'Pull attendance from the readers',
            'detail' => 'Collects scans from every device. Runs every minute.',
            'expect_within_hours' => 1,
        ],
        'notifications:dispatch' => [
            'label' => 'Send reminders and messages',
            'detail' => 'Drains the outbox. Runs every 15 minutes.',
            'expect_within_hours' => 2,
        ],
        'gms:backup --type=DAILY' => [
            'label' => 'Nightly database backup',
            'detail' => 'Runs 02:00 daily.',
            'expect_within_hours' => 26,
        ],
    ];

    /** @return array{scheduler: array, tasks: list<array>} */
    public function report(): array
    {
        $rows = ScheduledTaskRun::all()->keyBy('task');
        $heartbeat = $rows->get(ScheduledTaskRun::HEARTBEAT);
        $lastBeat = $heartbeat?->last_success_at ?? $heartbeat?->last_run_at;

        return [
            'scheduler' => $this->schedulerStatus($lastBeat),
            'tasks' => $this->taskStatuses($rows, $lastBeat !== null),
        ];
    }

    private function schedulerStatus(?Carbon $lastBeat): array
    {
        if ($lastBeat === null) {
            return [
                'state' => 'NEVER_RUN',
                'healthy' => false,
                'last_run_at' => null,
                'minutes_ago' => null,
                'summary' => 'The scheduler has never run.',
                /*
                 * The fix goes in the panel, because the person reading this
                 * is usually not the person who can log into a server - and
                 * the two things that go wrong (the path and the PHP binary)
                 * are both in this one line.
                 */
                'what_to_do' => 'Nothing automatic is happening: memberships will not expire, the '
                    .'fingerprint readers will not be updated, no reminders will go out and no '
                    .'backups will be taken. In cPanel open Cron Jobs and add this line, set to '
                    .'run every minute:',
                'cron_line' => $this->cronLine(),
            ];
        }

        $minutes = (int) $lastBeat->diffInMinutes(now());

        if ($minutes > self::STALE_AFTER_MINUTES) {
            return [
                'state' => 'STALE',
                'healthy' => false,
                'last_run_at' => $lastBeat->toIso8601String(),
                'minutes_ago' => $minutes,
                'summary' => sprintf('The scheduler last ran %s.', $lastBeat->diffForHumans()),
                'what_to_do' => 'It was working before, so the cron entry exists but has stopped. '
                    .'Check that Cron Jobs in cPanel is still enabled and that the hosting account '
                    .'has not run out of disk or been suspended. The line should be:',
                'cron_line' => $this->cronLine(),
            ];
        }

        return [
            'state' => 'RUNNING',
            'healthy' => true,
            'last_run_at' => $lastBeat->toIso8601String(),
            'minutes_ago' => $minutes,
            'summary' => $minutes < 2
                ? 'The scheduler is running.'
                : sprintf('The scheduler is running. Last checked in %d minutes ago.', $minutes),
            'what_to_do' => null,
            'cron_line' => null,
        ];
    }

    /**
     * @param  Collection<string, ScheduledTaskRun>  $rows
     * @return list<array>
     */
    private function taskStatuses(Collection $rows, bool $schedulerAlive): array
    {
        $tasks = [];

        foreach (self::WATCHED as $task => $meta) {
            $row = $rows->get($task);
            $last = $row?->last_success_at;

            $tasks[] = [
                'task' => $task,
                'label' => $meta['label'],
                'detail' => $meta['detail'],
                'last_success_at' => $last?->toIso8601String(),
                'last_failure_at' => $row?->last_failure_at?->toIso8601String(),
                'last_error' => $row?->last_error,
                'runs' => (int) ($row?->runs ?? 0),
                'failures' => (int) ($row?->failures ?? 0),
                'state' => $this->taskState(
                    $last,
                    $row?->last_failure_at,
                    $meta['expect_within_hours'],
                    $schedulerAlive,
                ),
            ];
        }

        return $tasks;
    }

    private function taskState(?Carbon $last, ?Carbon $failed, int $withinHours, bool $schedulerAlive): string
    {
        /*
         * A task that has never run is only a problem if the scheduler is
         * alive. An hour after cron was first added the daily tasks are
         * simply not due yet, and five red rows for that teaches people to
         * ignore this page.
         */
        if ($last === null) {
            return $schedulerAlive ? 'WAITING' : 'UNKNOWN';
        }

        if ($failed !== null && $failed->greaterThan($last)) {
            return 'FAILING';
        }

        return $last->diffInHours(now()) > $withinHours ? 'OVERDUE' : 'OK';
    }

    /**
     * The exact line to paste into cPanel, with this installation's own path
     * filled in rather than a placeholder somebody has to work out.
     */
    public function cronLine(): string
    {
        return sprintf(
            '* * * * * cd %s && %s artisan schedule:run >/dev/null 2>&1',
            base_path(),
            PHP_BINARY ?: 'php',
        );
    }
}
