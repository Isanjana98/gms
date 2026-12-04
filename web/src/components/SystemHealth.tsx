import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Alert, Button, Card, LoadingBlock } from './ui'
import { api } from '../lib/api'
import { dateTime, relative } from '../lib/format'

/**
 * Is the automatic side of the system actually running?
 *
 * Everything that happens without somebody pressing a button — memberships
 * expiring, the fingerprint readers being told who may come in, reminders,
 * nightly backups — depends on one cron entry on the server. When that entry
 * is missing or wrong, nothing errors. Things simply stop happening, and the
 * first anyone knows is a member walking in on a term that ran out weeks ago.
 *
 * So this panel exists to answer the question from inside the system rather
 * than by inference. "No backups, so probably no cron" is a guess; this is
 * the system saying when it last ran.
 */

type SchedulerState = 'RUNNING' | 'STALE' | 'NEVER_RUN'
type TaskState = 'OK' | 'WAITING' | 'OVERDUE' | 'FAILING' | 'UNKNOWN'

interface Health {
  scheduler: {
    state: SchedulerState
    healthy: boolean
    last_run_at: string | null
    minutes_ago: number | null
    summary: string
    what_to_do: string | null
    cron_line: string | null
  }
  tasks: {
    task: string
    label: string
    detail: string
    last_success_at: string | null
    last_failure_at: string | null
    last_error: string | null
    runs: number
    failures: number
    state: TaskState
  }[]
}

const TASK_TONE: Record<TaskState, string> = {
  OK: 'bg-green-100 text-green-800',
  WAITING: 'bg-ink-100 text-ink-600',
  OVERDUE: 'bg-amber-100 text-amber-800',
  FAILING: 'bg-red-100 text-red-700',
  UNKNOWN: 'bg-ink-100 text-ink-500',
}

const TASK_LABEL: Record<TaskState, string> = {
  OK: 'running',
  // Not a problem on its own: a daily task an hour after cron was set up has
  // simply not come round yet. Flagging those red teaches people to ignore
  // this page, which is the one outcome worth avoiding.
  WAITING: 'not due yet',
  OVERDUE: 'overdue',
  FAILING: 'failing',
  UNKNOWN: 'never run',
}

function CronLine({ line }: { line: string }) {
  const [copied, setCopied] = useState(false)

  return (
    <div className="mt-2">
      <pre className="overflow-x-auto rounded border border-ink-300 bg-white px-3 py-2 text-xs text-ink-800">
        {line}
      </pre>
      <button
        type="button"
        className="mt-1.5 text-xs font-medium underline"
        onClick={() => {
          void navigator.clipboard.writeText(line).then(() => {
            setCopied(true)
            setTimeout(() => setCopied(false), 2000)
          })
        }}
      >
        {copied ? 'Copied' : 'Copy this line'}
      </button>
    </div>
  )
}

export function SystemHealth() {
  const { data, isLoading, error, refetch, isFetching } = useQuery({
    queryKey: ['system-health'],
    queryFn: async () => (await api.get<{ data: Health }>('/system/health')).data.data,
    // The heartbeat is written every minute, so there is a real answer to
    // refetch for — and somebody who has just added the cron entry in cPanel
    // should see this turn green without reloading the page.
    refetchInterval: 60_000,
  })

  if (isLoading) return <LoadingBlock />
  if (error || !data) return null

  const { scheduler, tasks } = data

  return (
    <Card
      title="Automatic tasks"
      actions={
        <Button size="sm" variant="secondary" loading={isFetching} onClick={() => void refetch()}>
          Check again
        </Button>
      }
    >
      <div className="space-y-4">
        {scheduler.healthy ? (
          <div className="flex items-start gap-2.5 rounded-lg border border-green-200 bg-green-50 px-3.5 py-3">
            <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-green-600" />
            <div className="text-sm">
              <p className="font-medium text-green-900">{scheduler.summary}</p>
              <p className="mt-0.5 text-green-800">
                Memberships expire on their own, the fingerprint readers are kept up to date, and
                backups are being taken.
              </p>
            </div>
          </div>
        ) : (
          <Alert tone="danger">
            <p className="font-medium">{scheduler.summary}</p>
            {scheduler.what_to_do && <p className="mt-1">{scheduler.what_to_do}</p>}
            {scheduler.cron_line && <CronLine line={scheduler.cron_line} />}
          </Alert>
        )}

        <div className="divide-y divide-ink-100 rounded-lg border border-ink-200">
          {tasks.map((task) => (
            <div key={task.task} className="flex flex-wrap items-start justify-between gap-3 px-3.5 py-3">
              <div className="min-w-0">
                <p className="text-sm font-medium text-ink-900">{task.label}</p>
                <p className="text-xs text-ink-500">{task.detail}</p>
                {/* The reason, not just the colour. A row that says "failing"
                    and nothing else sends somebody to the server logs, which
                    on this host means raising a ticket. */}
                {task.state === 'FAILING' && task.last_error && (
                  <p className="mt-1 text-xs text-red-700">{task.last_error}</p>
                )}
              </div>
              <div className="shrink-0 text-right">
                <span className={`inline-block rounded px-2 py-0.5 text-xs font-medium ${TASK_TONE[task.state]}`}>
                  {TASK_LABEL[task.state]}
                </span>
                <p className="mt-1 text-xs text-ink-500" title={dateTime(task.last_success_at)}>
                  {task.last_success_at ? `last ran ${relative(task.last_success_at)}` : 'has not run yet'}
                </p>
              </div>
            </div>
          ))}
        </div>

        {scheduler.last_run_at && (
          <p className="text-xs text-ink-500">Last checked in {dateTime(scheduler.last_run_at)}.</p>
        )}
      </div>
    </Card>
  )
}
