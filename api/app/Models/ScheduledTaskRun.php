<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * When a scheduled task last ran, and whether it worked.
 *
 * Written by the hooks in bootstrap/app.php, read by the system health panel.
 */
#[Fillable([
    'task', 'last_run_at', 'last_success_at', 'last_failure_at',
    'last_error', 'runs', 'failures',
])]
class ScheduledTaskRun extends Model
{
    /** The do-nothing task that proves the scheduler itself is alive. */
    public const HEARTBEAT = 'heartbeat';

    protected function casts(): array
    {
        return [
            'last_run_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    /**
     * The name to file a scheduled task under.
     *
     * For a command this is the artisan call itself - `memberships:expire`,
     * `gms:backup --type=DAILY` - and not the command's description, which
     * is prose, is written for `schedule:list`, and changes whenever someone
     * improves the wording. The description would quietly orphan every
     * historical row the first time it was edited.
     *
     * `$event->command` arrives as the full shell invocation, with an
     * absolute path to the PHP binary that differs between this machine and
     * the server. Everything up to and including `artisan` is cut off so the
     * key is the same in both places.
     *
     * A closure-based task has no command at all; those are named explicitly
     * with `->name()`, which is where `heartbeat` comes from.
     */
    public static function taskKey(string $command, ?string $description): string
    {
        if ($command === '') {
            return $description ?: 'unnamed task';
        }

        if (preg_match('~artisan"?\s+(.*)$~', $command, $matches) === 1) {
            return trim(str_replace('"', '', $matches[1]));
        }

        return trim($command);
    }

    /**
     * Record that a task ran.
     *
     * updateOrCreate rather than a model instance because this is called from
     * a scheduler hook that must not throw: the task has already done its
     * work by then, and failing to write the status row is not a reason to
     * report the task as failed.
     */
    public static function record(string $task, bool $succeeded, ?string $error = null): void
    {
        $row = static::firstOrNew(['task' => $task]);

        $row->last_run_at = now();
        $row->runs = (int) $row->runs + 1;

        if ($succeeded) {
            $row->last_success_at = now();
        } else {
            $row->last_failure_at = now();
            $row->failures = (int) $row->failures + 1;
            // Truncated rather than wrapped: a column limit that silently
            // rejects the write would lose the failure entirely.
            $row->last_error = $error === null ? null : mb_substr($error, 0, 500);
        }

        $row->save();
    }
}
