import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import {
  Alert,
  Badge,
  Button,
  Card,
  EmptyState,
  Field,
  Input,
  LoadingBlock,
  Modal,
  PageHeader,
  Select,
  StatusBadge,
  FileButton,
  Table,
  Td,
  Textarea,
  Th,
  cx,
} from '../components/ui'
import { MemberDocuments } from '../components/MemberDocuments'
import { MemberHealth } from '../components/MemberHealth'
import { canCorrect, canRefund, CorrectModal, RefundModal } from '../components/PaymentActions'
import { useConfirm } from '../components/Confirm'
import { useToast } from '../components/Toast'
import { PhotoUpload } from '../components/PhotoUpload'
import { WeeklySchedule, type ScheduleDay, type ScheduleExercise } from '../components/WeeklySchedule'
import { api, errorMessage, fieldErrors } from '../lib/api'
import { P, useAuth } from '../lib/auth'
import { date, dateTime, duration, expiryLabel, money, relative, time, todayIso } from '../lib/format'
import type {
  Attendance,
  BiometricDevice,
  BiometricUser,
  Invoice,
  Member,
  Membership,
  MembershipPlan,
  Paginated,
  Payment,
  UpgradePreview,
} from '../lib/types'

type Tab =
  | 'memberships'
  | 'invoices'
  | 'payments'
  | 'attendance'
  | 'schedule'
  | 'health'
  | 'documents'
  | 'fingerprint'

export function MemberDetailPage() {
  const { id } = useParams<{ id: string }>()
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const toast = useToast()
  const confirm = useConfirm()
  const navigate = useNavigate()

  const [tab, setTab] = useState<Tab>('memberships')
  const [renewing, setRenewing] = useState<Membership | null>(null)
  const [upgrading, setUpgrading] = useState<Membership | null>(null)
  const [discounting, setDiscounting] = useState<Membership | null>(null)
  const [redating, setRedating] = useState<Membership | null>(null)
  const [selling, setSelling] = useState(false)
  const [paying, setPaying] = useState<Membership | null>(null)
  const [enrolling, setEnrolling] = useState(false)
  const [editing, setEditing] = useState(false)

  const memberQuery = useQuery({
    queryKey: ['member', id],
    queryFn: async () => (await api.get<{ data: Member }>(`/members/${id}`)).data.data,
    enabled: !!id,
  })

  /*
   * Keyed on the prefix alone, deliberately.
   *
   * `id` here is the route parameter, a string, while the tabs below are
   * handed `member.id`, a number — and React Query compares keys
   * structurally, so ['member-payments', '5'] never matched the tab's
   * ['member-payments', 5] and those lists were quietly not refreshing. The
   * schedule key had already been patched with Number() for the same reason.
   * There is only one member on this screen, so the id buys nothing here.
   */
  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['member'] })
    queryClient.invalidateQueries({ queryKey: ['member-payments'] })
    queryClient.invalidateQueries({ queryKey: ['member-invoices'] })
    queryClient.invalidateQueries({ queryKey: ['member-attendance'] })
    queryClient.invalidateQueries({ queryKey: ['member-schedule'] })
  }

  /**
   * Removing a member is a soft delete on the server: the row and its
   * financial history stay, and the member stops appearing in the system.
   * Declared above the early returns because hooks cannot be conditional.
   */
  const remove = useMutation({
    mutationFn: async () => (await api.delete(`/members/${id}`)).data,
    onSuccess: (result: { message: string }) => {
      toast.success(result.message)
      queryClient.invalidateQueries({ queryKey: ['members'] })
      navigate('/members')
    },
    onError: (err) => toast.error('Could not remove the member', errorMessage(err)),
  })

  if (memberQuery.isLoading) return <LoadingBlock />
  if (memberQuery.error) return <Alert>{errorMessage(memberQuery.error)}</Alert>

  const member = memberQuery.data
  if (!member) return null

  const current = member.current_membership

  const askDelete = async () => {
    const ok = await confirm({
      title: `Remove ${member.full_name}?`,
      tone: 'danger',
      confirmLabel: 'Remove member',
      // The membership number has to be typed out. Reception works down a
      // list of similar names, and this is the one action on the page that
      // cannot be undone from the panel.
      typeToConfirm: member.membership_number,
      message: (
        <>
          {member.full_name} will stop appearing anywhere in the system. Their memberships,
          invoices, payments and attendance are kept, so the financial record stays intact and an
          administrator can restore them from the database.
        </>
      ),
      detail: (
        <>
          {member.membership_number} · joined {date(member.join_date)}
          {member.total_visits > 0 &&
            ` · ${member.total_visits} recorded visit${member.total_visits === 1 ? '' : 's'}`}
        </>
      ),
    })

    if (ok) remove.mutate()
  }

  const tabs: Array<{ key: Tab; label: string; show: boolean }> = [
    { key: 'memberships', label: 'Memberships', show: can(P.membershipsView) },
    { key: 'invoices', label: 'Invoices', show: can(P.invoicesView) },
    { key: 'payments', label: 'Payments', show: can(P.paymentsView) },
    { key: 'attendance', label: 'Attendance', show: can(P.attendanceView) },
    { key: 'schedule', label: 'Gym schedule', show: can(P.workoutsView) },
    { key: 'health', label: 'Health', show: can(P.healthView) },
    { key: 'documents', label: 'Documents', show: can(P.documentsView) },
    { key: 'fingerprint', label: 'Fingerprint', show: can(P.devicesView) },
  ]
  const visibleTabs = tabs.filter((t) => t.show)

  return (
    <>
      <PageHeader
        title={member.full_name}
        subtitle={
          <span className="flex flex-wrap items-center gap-2">
            <span>{member.membership_number}</span>
            <StatusBadge status={member.status} />
            {member.trainer && <span>· Trainer: {member.trainer.full_name}</span>}
            {/* The other half of a couple package. Shown here rather than in
                a tab because the question "who is this person here with" is
                asked while they are standing at the desk. */}
            {member.partner && (
              <span>
                · Partner:{' '}
                <Link to={`/members/${member.partner.id}`} className="font-medium text-brand-600 hover:underline">
                  {member.partner.full_name}
                </Link>
              </span>
            )}
          </span>
        }
        actions={
          <>
            <Link to="/members">
              <Button variant="secondary" size="sm">
                Back to members
              </Button>
            </Link>
            {can(P.membersUpdate) && (
              <Button variant="secondary" size="sm" onClick={() => setEditing(true)}>
                Edit member
              </Button>
            )}
            {can(P.membershipsRenew) && current && (
              <Button size="sm" onClick={() => setRenewing(current)}>
                Renew membership
              </Button>
            )}
            {/* Renewing continues an existing term; a member who has none, or
                whose last one was cancelled, needs a new one sold instead.
                Both actions never apply at once, so only one ever shows. */}
            {can(P.membershipsCreate) && !current && (
              <Button size="sm" onClick={() => setSelling(true)}>
                Sell membership
              </Button>
            )}
            {can(P.membersDelete) && (
              <Button
                variant="danger"
                size="sm"
                onClick={askDelete}
                disabled={remove.isPending}
              >
                {remove.isPending ? 'Removing…' : 'Remove member'}
              </Button>
            )}
          </>
        }
      />

      {/* min-w-0 on the grid children: a grid track otherwise sizes to its
          content's intrinsic minimum and refuses to shrink on a phone. */}
      <div className="grid gap-6 lg:grid-cols-4">
        <div className="min-w-0 space-y-6 lg:col-span-1">
          <Card>
            <PhotoUpload
              memberId={member.id}
              photoUrl={member.photo_url}
              name={member.full_name}
              canEdit={can(P.membersUpdate)}
            />
            <p className="mt-3 text-center font-semibold text-ink-900">{member.full_name}</p>
            <p className="text-center text-xs text-ink-500">{member.membership_number}</p>

            <dl className="mt-5 space-y-2.5 text-sm">
              <Detail label="Telephone" value={member.telephone} />
              <Detail label="Email" value={member.email} />
              <Detail label="NIC / Passport" value={member.nic_passport} />
              <Detail label="Date of birth" value={member.date_of_birth ? `${date(member.date_of_birth)}${member.age ? ` (${member.age})` : ''}` : null} />
              <Detail label="Gender" value={member.gender} />
              <Detail label="Address" value={[member.address, member.city].filter(Boolean).join(', ') || null} />
              <Detail label="Joined" value={date(member.join_date)} />
              <Detail
                label="Emergency"
                value={
                  member.emergency_contact_name
                    ? `${member.emergency_contact_name} · ${member.emergency_contact_number ?? ''}`
                    : null
                }
              />
            </dl>
          </Card>

          <Card title="Activity">
            <dl className="space-y-2.5 text-sm">
              <Detail label="Total visits" value={String(member.total_visits)} />
              <Detail label="Last visit" value={member.last_visit_at ? relative(member.last_visit_at) : 'never'} />
            </dl>
          </Card>
        </div>

        <div className="min-w-0 space-y-6 lg:col-span-3">
          <Card title="Current membership">
            {current ? (
              <div className="space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="text-base font-semibold text-ink-900">{current.plan_name}</p>
                    <p className="text-sm text-ink-500">
                      {date(current.start_date)} – {date(current.end_date)} · {current.reference}
                    </p>
                  </div>
                  <div className="flex gap-2">
                    <StatusBadge status={current.status} />
                    <StatusBadge status={current.payment_status} />
                  </div>
                </div>

                {current.package && (
                  // Both numbers, deliberately. The metrics below are this
                  // member's half, because that is what their invoice is for
                  // and what their payments settle. But the couple was quoted
                  // one price and will hand it over once, so the price of the
                  // package is said first and said plainly - a screen that
                  // only ever shows the half invites reception to collect it
                  // twice.
                  <div className="rounded-lg border border-brand-200 bg-brand-50 px-3.5 py-3 text-sm">
                    <p className="font-medium text-brand-900">
                      Couple package · {money(current.package.total_amount)} for both members
                    </p>
                    <p className="mt-0.5 text-brand-800">
                      Shared with{' '}
                      {current.package.partner_name ? (
                        <Link
                          to={`/members/${current.package.partner_member_id}`}
                          className="font-medium underline"
                        >
                          {current.package.partner_name}
                        </Link>
                      ) : (
                        'their partner'
                      )}{' '}
                      ({current.package.reference}). The figures below are this member's share of it —{' '}
                      {money(current.final_amount)}.
                    </p>
                    {current.package.total_paid < current.package.total_amount && (
                      <p className="mt-1 text-brand-800">
                        {money(current.package.total_amount - current.package.total_paid)} still owed on the package.
                        One payment of the whole amount settles both halves; it does not have to be taken twice.
                      </p>
                    )}
                  </div>
                )}

                <div className="grid gap-3 sm:grid-cols-4">
                  <Metric
                    label={current.package ? 'Their share' : 'Value'}
                    value={money(current.final_amount)}
                  />
                  <Metric label="Paid" value={money(current.paid_amount)} />
                  <Metric
                    label="Balance"
                    value={money(current.balance)}
                    tone={current.balance > 0 ? 'danger' : 'success'}
                  />
                  <Metric
                    label="Expires"
                    value={expiryLabel(current.days_remaining)}
                    tone={current.days_remaining <= 7 ? 'warning' : 'neutral'}
                  />
                </div>

                {current.credit_amount > 0 && (
                  // The gym is holding money it no longer has a reason to —
                  // after a discount on a paid term, or an upgrade to
                  // something cheaper. Nothing else chases it, so it is said
                  // here plainly.
                  <Alert tone="warning">
                    {money(current.credit_amount)} overpaid on this membership. Refund it from the payments tab, or
                    leave it standing against the member.
                  </Alert>
                )}

                {current.balance > 0 && can(P.paymentsCreate) && (
                  // An already-active membership keeps admitting the member
                  // even with a balance on it — only a PENDING one is gated on
                  // payment. Saying otherwise would send reception to argue a
                  // point that is not true.
                  <Alert tone="warning">
                    {money(current.balance)} outstanding.{' '}
                    {current.status === 'PENDING'
                      ? 'The membership will not admit the member until it is settled.'
                      : 'The membership is active; this balance is still owed.'}{' '}
                    <button type="button" onClick={() => setPaying(current)} className="font-medium underline">
                      Take payment
                    </button>
                  </Alert>
                )}
              </div>
            ) : (
              <EmptyState
                title="No membership on record"
                description="Sell a membership so this member can be admitted."
                action={
                  can(P.membershipsCreate) ? (
                    <Button onClick={() => setSelling(true)}>Sell membership</Button>
                  ) : undefined
                }
              />
            )}
          </Card>

          <Card padded={false}>
            {/* Six tabs will not fit on a phone. A scrolling strip is the
                right answer for tabs — wrapping them onto two rows makes the
                header taller than the content it labels. */}
            <div className="flex gap-1 overflow-x-auto border-b border-ink-200 px-3 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
              {visibleTabs.map((item) => (
                <button
                  key={item.key}
                  type="button"
                  onClick={() => setTab(item.key)}
                  className={cx(
                    'shrink-0 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium transition',
                    tab === item.key
                      ? 'border-brand-600 text-brand-700'
                      : 'border-transparent text-ink-500 hover:text-ink-800',
                  )}
                >
                  {item.label}
                </button>
              ))}
            </div>

            {tab === 'memberships' && (
              <MembershipsTab
                member={member}
                onRenew={setRenewing}
                onUpgrade={setUpgrading}
                onDiscount={setDiscounting}
                onRedate={setRedating}
                onPay={setPaying}
              />
            )}
            {tab === 'invoices' && <InvoicesTab memberId={member.id} />}
            {tab === 'payments' && <PaymentsTab memberId={member.id} />}
            {tab === 'attendance' && <AttendanceTab memberId={member.id} />}
            {tab === 'schedule' && <ScheduleTab memberId={member.id} />}
            {tab === 'health' && <MemberHealth memberId={member.id} />}
            {tab === 'documents' && (
              <MemberDocuments memberId={member.id} canManage={can(P.documentsManage)} />
            )}
            {tab === 'fingerprint' && (
              <FingerprintTab member={member} onEnrol={() => setEnrolling(true)} onChanged={refresh} />
            )}
          </Card>
        </div>
      </div>

      {renewing && (
        <RenewModal
          membership={renewing}
          onClose={() => setRenewing(null)}
          onDone={(message) => {
            setRenewing(null)
            toast.success('Membership renewed', message)
            refresh()
          }}
        />
      )}

      {upgrading && (
        <UpgradeModal
          membership={upgrading}
          onClose={() => setUpgrading(null)}
          onDone={(message) => {
            setUpgrading(null)
            toast.success('Membership upgraded', message)
            refresh()
          }}
        />
      )}

      {discounting && (
        <DiscountModal
          membership={discounting}
          onClose={() => setDiscounting(null)}
          onDone={(message) => {
            setDiscounting(null)
            toast.success('Price updated', message)
            refresh()
          }}
        />
      )}

      {redating && (
        <PeriodModal
          membership={redating}
          onClose={() => setRedating(null)}
          onDone={(message) => {
            setRedating(null)
            toast.success('Dates changed', message)
            refresh()
          }}
        />
      )}

      {selling && (
        <SellMembershipModal
          member={member}
          onClose={() => setSelling(false)}
          onDone={(message) => {
            setSelling(false)
            toast.success('Membership created', message)
            refresh()
          }}
        />
      )}

      {paying && (
        <PaymentModal
          membership={paying}
          memberId={member.id}
          onClose={() => setPaying(null)}
          onDone={(message) => {
            setPaying(null)
            toast.success('Payment recorded', message)
            refresh()
          }}
        />
      )}

      {enrolling && (
        <EnrolModal
          memberId={member.id}
          onClose={() => setEnrolling(false)}
          onDone={(message) => {
            setEnrolling(false)
            toast.success('Fingerprint registered', message)
            refresh()
          }}
        />
      )}

      {editing && (
        <EditMemberModal
          member={member}
          onClose={() => setEditing(false)}
          onSaved={(statusChanged) => {
            setEditing(false)
            toast.success(
              'Member updated',
              statusChanged ? `${member.full_name} is now ${statusChanged.toLowerCase()}.` : undefined,
            )
            refresh()
            queryClient.invalidateQueries({ queryKey: ['members'] })
          }}
        />
      )}
    </>
  )
}

function Detail({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="shrink-0 text-xs text-ink-500">{label}</dt>
      {/* min-w-0 and wrap-anywhere together: without them an email address
          with no spaces sets a floor on this column's width, which on a phone
          widened the whole page and made it scroll sideways. */}
      <dd className="min-w-0 wrap-anywhere text-right text-sm text-ink-800">
        {value || <span className="text-ink-400">—</span>}
      </dd>
    </div>
  )
}

function Metric({
  label,
  value,
  tone = 'neutral',
}: {
  label: string
  value: string
  tone?: 'neutral' | 'success' | 'warning' | 'danger'
}) {
  const toneClass = {
    neutral: 'text-ink-900',
    success: 'text-emerald-700',
    warning: 'text-amber-700',
    danger: 'text-red-700',
  }[tone]

  return (
    <div className="rounded-lg bg-ink-50 px-3 py-2.5">
      <p className="text-[11px] uppercase tracking-wide text-ink-500">{label}</p>
      <p className={cx('mt-0.5 text-sm font-semibold tabular', toneClass)}>{value}</p>
    </div>
  )
}

/* ---------------------------------------------------------------- Tabs */

function MembershipsTab({
  member,
  onRenew,
  onUpgrade,
  onDiscount,
  onRedate,
  onPay,
}: {
  member: Member
  onRenew: (m: Membership) => void
  onUpgrade: (m: Membership) => void
  onDiscount: (m: Membership) => void
  onRedate: (m: Membership) => void
  onPay: (m: Membership) => void
}) {
  const { can } = useAuth()
  const memberships = member.memberships ?? []

  if (!memberships.length) return <EmptyState title="No memberships yet" />

  return (
    <Table>
      <thead>
        <tr>
          <Th>Reference</Th>
          <Th>Plan</Th>
          <Th>Period</Th>
          <Th align="right">Value</Th>
          <Th align="right">Balance</Th>
          <Th align="right">Status</Th>
          <Th />
        </tr>
      </thead>
      <tbody className="divide-y divide-ink-100">
        {memberships.map((m) => (
          <tr key={m.id}>
            <Td>
              <span className="font-medium">{m.reference}</span>
              {m.renewed_from_id && <span className="block text-xs text-ink-500">renewal</span>}
              {m.upgraded_from_id && <span className="block text-xs text-ink-500">upgrade</span>}
              {m.package && <span className="block text-xs text-ink-500">half of a couple package</span>}
            </Td>
            <Td>{m.plan_name}</Td>
            <Td>
              <span className="block text-sm">{date(m.start_date)}</span>
              <span className="block text-xs text-ink-500">to {date(m.end_date)}</span>
            </Td>
            <Td align="right">
              {money(m.final_amount)}
              {m.package && (
                <span className="block text-xs text-ink-500">{money(m.package.total_amount)} the pair</span>
              )}
            </Td>
            <Td align="right">
              <span className={m.balance > 0 ? 'font-medium text-red-600' : 'text-ink-500'}>{money(m.balance)}</span>
            </Td>
            <Td align="right">
              <div className="flex justify-end gap-1.5">
                <StatusBadge status={m.status} />
                <StatusBadge status={m.payment_status} />
              </div>
            </Td>
            <Td align="right">
              <div className="flex justify-end gap-1.5">
                {m.balance > 0 && can(P.paymentsCreate) && (
                  <Button size="sm" variant="secondary" onClick={() => onPay(m)}>
                    Pay
                  </Button>
                )}
                {can(P.membershipsRenew) && (
                  <Button size="sm" variant="ghost" onClick={() => onRenew(m)}>
                    Renew
                  </Button>
                )}
                {/* Only a term that is still running can be upgraded — an
                    expired or cancelled one has nothing left to replace, and
                    the server refuses it anyway. */}
                {can(P.membershipsRenew) && (m.status === 'ACTIVE' || m.status === 'PENDING') && (
                  <Button size="sm" variant="ghost" onClick={() => onUpgrade(m)}>
                    Upgrade
                  </Button>
                )}
                {can(P.paymentsRefund) && m.status !== 'CANCELLED' && (
                  <Button size="sm" variant="ghost" onClick={() => onDiscount(m)}>
                    Discount
                  </Button>
                )}
                {/* Both permissions, matching the endpoint: extending a term
                    gives away access nobody paid for, so it is not reception's
                    to do. A cancelled term's dates are a record, not a plan. */}
                {can(P.membershipsRenew) && can(P.paymentsRefund) && m.status !== 'CANCELLED' && (
                  <Button size="sm" variant="ghost" onClick={() => onRedate(m)}>
                    Dates
                  </Button>
                )}
              </div>
            </Td>
          </tr>
        ))}
      </tbody>
    </Table>
  )
}

/**
 * Every invoice raised for this member, each downloadable as a PDF.
 *
 * The documents already existed - `GET /invoices/{id}/pdf` has been there all
 * along - but nothing in the panel linked to them, so reception could only
 * reach an invoice through the outstanding-balance report, and then only while
 * it was still unpaid. A settled invoice had no route to it at all.
 */
function InvoicesTab({ memberId }: { memberId: number }) {
  const { data, isLoading, error } = useQuery({
    queryKey: ['member-invoices', String(memberId)],
    queryFn: async () =>
      (await api.get<Paginated<Invoice>>('/invoices', { params: { member_id: memberId, per_page: 100 } })).data,
  })

  if (isLoading) return <LoadingBlock />
  if (error) return <Alert>{errorMessage(error)}</Alert>
  if (!data?.data?.length) {
    return (
      <EmptyState
        title="No invoices yet"
        description="An invoice is raised when a membership is sold or renewed."
      />
    )
  }

  return (
    <Table>
      <thead>
        <tr>
          <Th>Invoice</Th>
          <Th>Issued</Th>
          <Th>Due</Th>
          <Th align="right">Total</Th>
          <Th align="right">Paid</Th>
          <Th align="right">Balance</Th>
          <Th align="right">Status</Th>
          <Th />
        </tr>
      </thead>
      <tbody className="divide-y divide-ink-100">
        {data.data.map((invoice) => (
          <tr key={invoice.id}>
            <Td>
              <span className="font-medium">{invoice.invoice_number}</span>
            </Td>
            <Td>{date(invoice.issue_date)}</Td>
            <Td>{invoice.due_date ? date(invoice.due_date) : '—'}</Td>
            <Td align="right">{money(invoice.total)}</Td>
            <Td align="right">{money(invoice.paid_amount)}</Td>
            <Td align="right">
              <span className={invoice.balance > 0 ? 'font-medium text-red-600' : 'text-ink-500'}>
                {money(invoice.balance)}
              </span>
            </Td>
            <Td align="right">
              <StatusBadge status={invoice.status} />
            </Td>
            <Td align="right">
              {/* FileButton, not a link: the PDF needs the session header, and
                  a plain href drops it and lands reception on a 401 page. */}
              <FileButton
                url={`/invoices/${invoice.id}/pdf`}
                filename={`invoice-${invoice.invoice_number}.pdf`}
                variant="ghost"
              >
                PDF
              </FileButton>
            </Td>
          </tr>
        ))}
      </tbody>
    </Table>
  )
}

function PaymentsTab({ memberId }: { memberId: number }) {
  const { can } = useAuth()
  const toast = useToast()
  const queryClient = useQueryClient()
  const [refunding, setRefunding] = useState<Payment | null>(null)
  const [correcting, setCorrecting] = useState<Payment | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['member-payments', memberId],
    queryFn: async () => (await api.get<Paginated<Payment>>(`/members/${memberId}/payments`)).data,
  })

  // A correction moves money between terms, so the member's memberships and
  // their cached current-membership pointer are stale too, not just this list.
  const afterChange = (message: string) => {
    toast.success('Payment updated', message)

    /*
     * Prefix keys, without the id.
     *
     * The page keys its member query on the route parameter, which is a
     * string, while this tab is handed a number — and React Query compares
     * keys structurally, so ['member', 5] never matches ['member', '5'] and
     * the header would go on showing the old balance. Matching on the prefix
     * alone sidesteps the question; there is only ever one member on screen.
     */
    queryClient.invalidateQueries({ queryKey: ['member'] })
    queryClient.invalidateQueries({ queryKey: ['member-payments'] })
    queryClient.invalidateQueries({ queryKey: ['member-invoices'] })
    queryClient.invalidateQueries({ queryKey: ['payments'] })
  }

  if (isLoading) return <LoadingBlock />
  if (!data?.data?.length) return <EmptyState title="No payments recorded" />

  return (
    <>
      <Table>
        <thead>
        <tr>
          <Th>Receipt</Th>
          <Th>Date</Th>
          <Th>For</Th>
          <Th>Method</Th>
          <Th align="right">Amount</Th>
          <Th />
        </tr>
      </thead>
      <tbody className="divide-y divide-ink-100">
        {data.data.map((payment) => (
          <tr key={payment.id}>
            <Td>
              <span className="font-medium">{payment.receipt_number}</span>
              {/* A voided or refunded receipt stays on the member's record.
                  Reception is usually looking at this tab because the member
                  is disputing something, and a row that quietly vanished is
                  the one they cannot then explain. */}
              {(payment.status === 'VOID' || payment.status === 'REFUNDED') && (
                <span className="ml-1.5">
                  <StatusBadge status={payment.status} />
                </span>
              )}
            </Td>
            <Td>{dateTime(payment.paid_at)}</Td>
            <Td>{payment.payment_type_label}</Td>
            <Td>{payment.method_label}</Td>
            <Td align="right">
              <span
                className={
                  payment.status === 'VOID'
                    ? 'text-ink-400 line-through'
                    : payment.is_refund
                      ? 'font-medium text-red-600'
                      : ''
                }
              >
                {money(payment.amount)}
              </span>
              {/* Half of a couple package. Without this the member's own tab
                  shows a 10,000 receipt they have no memory of paying, or
                  omits the fact that the 10,000 they did pay was half of the
                  20,000 they handed over. */}
              {payment.counter?.role === 'carried' && (
                <span className="block text-xs text-ink-500">
                  paid by {payment.counter.paid_by_name ?? 'their partner'} on {payment.counter.origin_receipt}
                </span>
              )}
              {payment.counter?.role === 'origin' && (
                <span className="block text-xs text-ink-500">
                  {money(payment.counter.total_taken)} taken for the package
                </span>
              )}
            </Td>
            <Td align="right">
              <div className="flex justify-end gap-1.5">
                <FileButton
                  url={`/payments/${payment.id}/receipt`}
                  filename={`receipt-${payment.receipt_number}.pdf`}
                  variant="ghost"
                >
                  Receipt
                </FileButton>
                {can(P.paymentsRefund) && canCorrect(payment) && (
                  <Button size="sm" variant="ghost" onClick={() => setCorrecting(payment)}>
                    Correct
                  </Button>
                )}
                {can(P.paymentsRefund) && canRefund(payment) && (
                  <Button size="sm" variant="ghost" onClick={() => setRefunding(payment)}>
                    Refund
                  </Button>
                )}
              </div>
            </Td>
          </tr>
        ))}
        </tbody>
      </Table>

      {refunding && (
        <RefundModal
          payment={refunding}
          onClose={() => setRefunding(null)}
          onDone={(message) => {
            setRefunding(null)
            afterChange(message)
          }}
        />
      )}

      {correcting && (
        <CorrectModal
          payment={correcting}
          onClose={() => setCorrecting(null)}
          onDone={(message) => {
            setCorrecting(null)
            afterChange(message)
          }}
        />
      )}
    </>
  )
}

function AttendanceTab({ memberId }: { memberId: number }) {
  const { data, isLoading } = useQuery({
    queryKey: ['member-attendance', memberId],
    queryFn: async () => (await api.get<Paginated<Attendance>>(`/attendance/member/${memberId}`)).data,
  })

  if (isLoading) return <LoadingBlock />
  if (!data?.data?.length) return <EmptyState title="No visits recorded" />

  return (
    <Table>
      <thead>
        <tr>
          <Th>Date</Th>
          <Th>In</Th>
          <Th>Out</Th>
          <Th align="right">Duration</Th>
          <Th>How</Th>
          <Th align="right">Status</Th>
        </tr>
      </thead>
      <tbody className="divide-y divide-ink-100">
        {data.data.map((visit) => (
          <tr key={visit.id}>
            <Td>{date(visit.attendance_date)}</Td>
            <Td>{time(visit.check_in_time)}</Td>
            <Td>{time(visit.check_out_time)}</Td>
            <Td align="right">{duration(visit.duration_minutes)}</Td>
            <Td>
              <span className="text-xs text-ink-500">
                {visit.attendance_type === 'BIOMETRIC' ? visit.verification_type.toLowerCase() : visit.attendance_type.toLowerCase()}
              </span>
            </Td>
            <Td align="right">
              {visit.membership_valid ? (
                <StatusBadge status={visit.status} />
              ) : (
                <Badge tone="danger">invalid membership</Badge>
              )}
            </Td>
          </tr>
        ))}
      </tbody>
    </Table>
  )
}

/** SRS 20 - the member's training week, as reception sees it at the counter. */
function ScheduleTab({ memberId }: { memberId: number }) {
  const { can } = useAuth()

  const { data, isLoading, error } = useQuery({
    queryKey: ['member-schedule', memberId],
    queryFn: async () =>
      (
        await api.get<{
          plan: {
            id: number
            title: string
            goal: string | null
            status: string
            start_date: string | null
            end_date: string | null
            trainer: string | null
            notes: string | null
          } | null
          days: ScheduleDay[]
          every_session: ScheduleExercise[]
        }>(`/members/${memberId}/schedule`)
      ).data,
  })

  if (isLoading) return <LoadingBlock />
  if (error) return <div className="p-5"><Alert>{errorMessage(error)}</Alert></div>

  if (!data?.plan) {
    return (
      <EmptyState
        title="No gym schedule yet"
        description="Create a weekly training programme for this member."
        action={
          can(P.workoutsManage) && (
            <Link to="/schedule">
              <Button>Go to gym schedules</Button>
            </Link>
          )
        }
      />
    )
  }

  return (
    <div className="p-5">
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="font-semibold text-ink-900">{data.plan.title}</p>
          <p className="text-xs text-ink-500">
            {data.plan.goal ? data.plan.goal.replace(/_/g, ' ').toLowerCase() : 'no goal set'}
            {data.plan.trainer ? ` · ${data.plan.trainer}` : ' · unassigned'}
            {data.plan.start_date ? ` · from ${date(data.plan.start_date)}` : ''}
          </p>
        </div>
        <div className="flex items-center gap-2">
          <StatusBadge status={data.plan.status} />
          {can(P.workoutsManage) && (
            <Link to="/schedule">
              <Button size="sm" variant="secondary">
                Edit
              </Button>
            </Link>
          )}
        </div>
      </div>

      <WeeklySchedule days={data.days} everySession={data.every_session} compact />

      {data.plan.notes && <p className="mt-4 rounded-lg bg-ink-50 p-3 text-xs text-ink-600">{data.plan.notes}</p>}
    </div>
  )
}

/** SRS 8 - fingerprint registration and its verification. */
function FingerprintTab({
  member,
  onEnrol,
  onChanged,
}: {
  member: Member
  onEnrol: () => void
  onChanged: () => void
}) {
  const { can } = useAuth()
  const [message, setMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)

  const verify = useMutation({
    mutationFn: async (mappingId: number) => (await api.post(`/biometric/users/${mappingId}/verify`)).data,
    onSuccess: (data: { message: string }) => {
      setMessage({ tone: 'success', text: data.message })
      onChanged()
    },
    onError: (error) => setMessage({ tone: 'danger', text: errorMessage(error) }),
  })

  const [changingId, setChangingId] = useState<BiometricUser | null>(null)

  const mappings = member.biometric_users ?? []

  return (
    <div className="p-5">
      {message && (
        <div className="mb-4">
          <Alert tone={message.tone}>{message.text}</Alert>
        </div>
      )}

      {mappings.length === 0 ? (
        <EmptyState
          title="No fingerprint registered"
          description="Create the member on a reader, then have them enrol their fingerprint at the device."
          action={
            can(P.enrollmentManage) && <Button onClick={onEnrol}>Register fingerprint</Button>
          }
        />
      ) : (
        <>
          <Table>
            <thead>
              <tr>
                <Th>Device</Th>
                <Th>Biometric ID</Th>
                <Th>Fingerprints</Th>
                <Th>Status</Th>
                <Th align="right" />
              </tr>
            </thead>
            <tbody className="divide-y divide-ink-100">
              {mappings.map((mapping) => (
                <tr key={mapping.id}>
                  <Td>{mapping.device?.name ?? `Device ${mapping.device_id}`}</Td>
                  <Td>
                    <code className="rounded bg-ink-100 px-1.5 py-0.5 text-xs">{mapping.biometric_user_id}</code>
                  </Td>
                  <Td>{mapping.fingerprint_count}</Td>
                  <Td>
                    <div className="flex gap-1.5">
                      <StatusBadge status={mapping.enrollment_status} />
                      {mapping.sync_status === 'FAILED' && <Badge tone="danger">not on device</Badge>}
                      {mapping.access_enabled === false && <Badge tone="warning">door disabled</Badge>}
                    </div>
                    {mapping.sync_error && <p className="mt-1 text-xs text-red-600">{mapping.sync_error}</p>}
                  </Td>
                  <Td align="right">
                    {can(P.enrollmentManage) && (
                      <div className="flex flex-wrap justify-end gap-1.5">
                        <Button
                          size="sm"
                          variant="secondary"
                          loading={verify.isPending}
                          onClick={() => verify.mutate(mapping.id)}
                        >
                          Verify on device
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setChangingId(mapping)}>
                          Change ID
                        </Button>
                      </div>
                    )}
                  </Td>
                </tr>
              ))}
            </tbody>
          </Table>

          {can(P.enrollmentManage) && (
            <div className="mt-4">
              <Button variant="secondary" size="sm" onClick={onEnrol}>
                Register on another device
              </Button>
            </div>
          )}
        </>
      )}

      {changingId && (
        <ChangeBiometricIdModal
          mapping={changingId}
          memberName={member.full_name}
          onClose={() => setChangingId(null)}
          onDone={(text) => {
            setChangingId(null)
            setMessage({ tone: 'success', text })
            onChanged()
          }}
        />
      )}
    </div>
  )
}

/**
 * Make the number on the reader and the number in here agree.
 *
 * The two ways of doing that are not equivalent and the difference costs the
 * member a trip, so the choice is put in front of whoever is doing it rather
 * than decided for them. The default is the safe one: correct our record to
 * match the terminal, and leave the hardware alone.
 */
function ChangeBiometricIdModal({
  mapping,
  memberName,
  onClose,
  onDone,
}: {
  mapping: BiometricUser
  memberName: string
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [value, setValue] = useState(mapping.biometric_user_id)
  const [updateDevice, setUpdateDevice] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const change = useMutation({
    mutationFn: async () =>
      (
        await api.post(`/biometric/users/${mapping.id}/change-id`, {
          biometric_user_id: value.trim(),
          update_device: updateDevice,
        })
      ).data,
    onSuccess: (data: { message: string }) => onDone(data.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Change biometric ID"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={change.isPending} onClick={() => change.mutate()}>
            Change ID
          </Button>
        </>
      }
    >
      {error && (
        <div className="mb-4">
          <Alert tone="danger">{error}</Alert>
        </div>
      )}

      <p className="text-sm text-ink-700">
        {memberName} is currently <code className="rounded bg-ink-100 px-1.5 py-0.5 text-xs">{mapping.biometric_user_id}</code>{' '}
        on {mapping.device?.name ?? 'this reader'}.
      </p>

      <div className="mt-4">
        <Field label="New ID" hint="Digits only — the number the device itself displays.">
          <Input
            value={value}
            onChange={(e) => setValue(e.target.value)}
            inputMode="numeric"
            maxLength={20}
            autoFocus
          />
        </Field>
      </div>

      <label className="mt-4 flex cursor-pointer items-start gap-2.5">
        <input
          type="checkbox"
          className="mt-0.5"
          checked={updateDevice}
          onChange={(e) => setUpdateDevice(e.target.checked)}
        />
        <span className="text-sm text-ink-700">
          Change it on the reader too
          <span className="mt-0.5 block text-xs text-ink-500">
            Leave this off if you are correcting our record to match what the terminal already shows — nothing on
            the hardware moves and the fingerprint keeps working.
          </span>
        </span>
      </label>

      {updateDevice && (
        <div className="mt-3">
          <Alert tone="warning">
            If the reader does not already have that ID, the user is recreated under the new number and{' '}
            <strong>the fingerprint does not come with it</strong> — {memberName} will have to enrol again at the
            device. The reader stores fingerprints against the ID and offers no way to move one.
          </Alert>
        </div>
      )}
    </Modal>
  )
}

/* -------------------------------------------------------------- Modals */

/**
 * Sell a membership to a member who has none.
 *
 * Selling and renewing are different operations and only one applies at a
 * time: a renewal continues from the previous end date, while this opens a
 * term from a date reception chooses. An invoice is raised either way, which
 * is why the Invoices tab fills in as soon as this is saved.
 */
function SellMembershipModal({
  member,
  onClose,
  onDone,
}: {
  member: Member
  onClose: () => void
  onDone: (message: string) => void
}) {
  const memberId = member.id
  const partner = member.partner ?? null
  const [planId, setPlanId] = useState('')
  const [startDate, setStartDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [discount, setDiscount] = useState('')
  const [registrationFee, setRegistrationFee] = useState('')
  const [notes, setNotes] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})

  const { data: plans, isLoading: plansLoading } = useQuery({
    queryKey: ['plans'],
    queryFn: async () => (await api.get<{ data: MembershipPlan[] }>('/membership-plans')).data.data,
  })

  const plan = plans?.find((p) => String(p.id) === planId)

  // How many members this package covers. Older API responses predate the
  // field, so an absent value means the ordinary one-member plan.
  const covers = Math.max(1, plan?.members_covered ?? 1)

  const sell = useMutation({
    mutationFn: async () =>
      (
        await api.post('/memberships', {
          member_id: memberId,
          membership_plan_id: Number(planId),
          start_date: startDate || undefined,
          // An empty box means "nothing", not "zero" - sending 0 would write a
          // deliberate zero discount over whatever the plan itself carries.
          discount: discount === '' ? undefined : Number(discount),
          registration_fee: registrationFee === '' ? undefined : Number(registrationFee),
          notes: notes.trim() || undefined,
        })
      ).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => {
      setError(errorMessage(err))
      setErrors(fieldErrors(err))
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Sell membership"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={sell.isPending} disabled={!planId} onClick={() => sell.mutate()}>
            Create membership
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <Field label="Package" required error={errors.membership_plan_id}>
          <Select value={planId} onChange={(e) => setPlanId(e.target.value)} disabled={plansLoading}>
            <option value="">Choose a package…</option>
            {plans?.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name} — {p.duration_label} — {money(p.price)}
              </option>
            ))}
          </Select>
        </Field>

        <Field label="Starts on" required error={errors.start_date}>
          <Input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
        </Field>

        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Discount" hint="Leave empty for none." error={errors.discount}>
            <Input
              type="number"
              min="0"
              step="0.01"
              value={discount}
              onChange={(e) => setDiscount(e.target.value)}
            />
          </Field>
          <Field label="Registration fee" hint="Leave empty for the package default." error={errors.registration_fee}>
            <Input
              type="number"
              min="0"
              step="0.01"
              value={registrationFee}
              onChange={(e) => setRegistrationFee(e.target.value)}
            />
          </Field>
        </div>

        <Field label="Notes" error={errors.notes}>
          <Textarea rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} />
        </Field>

        {plan && (
          <div className="rounded-lg border border-ink-200 bg-ink-50 p-4 text-sm">
            <div className="flex justify-between py-1">
              <span className="text-ink-500">{covers > 1 ? 'Total package' : 'Package price'}</span>
              <span className="font-medium">{money(plan.price)}</span>
            </div>

            {/* A shared package is the one case where what this member is
                charged is not the price on the list, so both numbers are
                shown rather than leaving reception to divide it. */}
            {covers > 1 && (
              <>
                <div className="flex justify-between py-1">
                  <span className="text-ink-500">{member.full_name}</span>
                  <span className="tabular font-medium">{money(plan.price / covers)}</span>
                </div>
                <div className="flex justify-between py-1">
                  <span className="text-ink-500">{partner ? partner.full_name : 'Partner'}</span>
                  <span className="tabular font-medium">{money(plan.price / covers)}</span>
                </div>
              </>
            )}

            {covers > 1 && !partner ? (
              <p className="mt-2 text-xs text-amber-700">
                This package covers {covers} members and {member.full_name} has no partner linked. Edit the member and
                choose a partner first — the package cannot be sold to one person.
              </p>
            ) : (
              <p className="mt-2 text-xs text-ink-500">
                {covers > 1
                  ? `Two memberships are created, one each, both running ${plan.duration_label}. Each has its own invoice and is paid separately.`
                  : 'The invoice is raised when this is saved. The membership admits the member once it is paid.'}
              </p>
            )}
          </div>
        )}
      </div>
    </Modal>
  )
}

function RenewModal({
  membership,
  onClose,
  onDone,
}: {
  membership: Membership
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [planId, setPlanId] = useState<string>(String(membership.membership_plan_id))
  const [error, setError] = useState<string | null>(null)

  const { data: plans } = useQuery({
    queryKey: ['plans'],
    queryFn: async () => (await api.get<{ data: MembershipPlan[] }>('/membership-plans')).data.data,
  })

  // The quote comes from the server so the dates reception sees are the dates
  // that will actually be written - no second implementation of the rules here.
  const { data: preview, isFetching } = useQuery({
    queryKey: ['renewal-preview', membership.id, planId],
    queryFn: async () =>
      (
        await api.get(`/memberships/${membership.id}/renewal-preview`, {
          params: { membership_plan_id: planId || undefined },
        })
      ).data,
  })

  const renew = useMutation({
    mutationFn: async () =>
      (await api.post(`/memberships/${membership.id}/renew`, { membership_plan_id: Number(planId) })).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Renew membership"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={renew.isPending} onClick={() => renew.mutate()}>
            Confirm renewal
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <p className="text-sm text-ink-600">
          Current term runs to <strong>{date(membership.end_date)}</strong>.
        </p>

        <Field label="Package">
          <Select value={planId} onChange={(e) => setPlanId(e.target.value)}>
            {plans?.map((plan) => (
              <option key={plan.id} value={plan.id}>
                {plan.name} — {plan.duration_label} — {money(plan.price)}
              </option>
            ))}
          </Select>
        </Field>

        {isFetching ? (
          <LoadingBlock label="Calculating dates…" />
        ) : (
          preview && (
            <div className="rounded-lg border border-ink-200 bg-ink-50 p-4 text-sm">
              <div className="flex justify-between py-1">
                <span className="text-ink-500">New period</span>
                <span className="font-medium">
                  {date(preview.start_date)} – {date(preview.end_date)}
                </span>
              </div>
              <div className="flex justify-between py-1">
                <span className="text-ink-500">Price</span>
                <span className="tabular">{money(preview.price)}</span>
              </div>
              {preview.discount > 0 && (
                <div className="flex justify-between py-1">
                  <span className="text-ink-500">Discount</span>
                  <span className="tabular">− {money(preview.discount)}</span>
                </div>
              )}
              <div className="mt-1 flex justify-between border-t border-ink-200 pt-2 font-semibold">
                <span>Total</span>
                <span className="tabular">{money(preview.final_amount)}</span>
              </div>
              {preview.continues_from_previous && (
                <p className="mt-2 text-xs text-emerald-700">
                  Continues from the current expiry date — no days are lost.
                </p>
              )}
            </div>
          )
        )}
      </div>
    </Modal>
  )
}

/**
 * Move a member onto a different package part-way through a term.
 *
 * Not the same as renewing. A renewal starts where the current term ends; an
 * upgrade replaces a term that is still running and carries everything paid
 * for it onto the new one. The figures all come from the server's own
 * preview, so what reception quotes is what will be written.
 */
function UpgradeModal({
  membership,
  onClose,
  onDone,
}: {
  membership: Membership
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [chosenPlanId, setPlanId] = useState<string>('')
  const [error, setError] = useState<string | null>(null)

  const { data: plans } = useQuery({
    queryKey: ['plans'],
    queryFn: async () => (await api.get<{ data: MembershipPlan[] }>('/membership-plans')).data.data,
  })

  /*
   * Default to the first package that is not the one they are already on:
   * upgrading to the same plan is almost always a mis-click.
   *
   * Derived during render rather than written into state from an effect,
   * which would render once with nothing selected and again with the
   * default — and briefly fire the preview query for the wrong plan.
   */
  const fallback = plans?.find((p) => p.id !== membership.membership_plan_id) ?? plans?.[0]
  const planId = chosenPlanId || (fallback ? String(fallback.id) : '')

  const { data: preview, isFetching } = useQuery({
    enabled: Boolean(planId),
    queryKey: ['upgrade-preview', membership.id, planId],
    queryFn: async () =>
      (
        await api.get<UpgradePreview>(`/memberships/${membership.id}/upgrade-preview`, {
          params: { membership_plan_id: planId },
        })
      ).data,
  })

  const upgrade = useMutation({
    mutationFn: async () =>
      (await api.post(`/memberships/${membership.id}/upgrade`, { membership_plan_id: Number(planId) })).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Upgrade package"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={upgrade.isPending} disabled={!planId} onClick={() => upgrade.mutate()}>
            Confirm upgrade
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <p className="text-sm text-ink-600">
          Currently on <strong>{membership.plan_name}</strong> until <strong>{date(membership.end_date)}</strong>.
          Everything paid for it comes off the new package.
        </p>

        <Field label="New package">
          <Select value={planId} onChange={(e) => setPlanId(e.target.value)}>
            {plans?.map((plan) => (
              <option key={plan.id} value={plan.id}>
                {plan.name} — {plan.duration_label} — {money(plan.price)}
              </option>
            ))}
          </Select>
        </Field>

        {isFetching ? (
          <LoadingBlock label="Working out the credit…" />
        ) : (
          preview && (
            <div className="rounded-lg border border-ink-200 bg-ink-50 p-4 text-sm">
              <div className="flex justify-between py-1">
                <span className="text-ink-500">New period</span>
                <span className="font-medium">
                  {date(preview.start_date)} – {date(preview.end_date)}
                </span>
              </div>
              <div className="flex justify-between py-1">
                <span className="text-ink-500">Package price</span>
                <span className="tabular">{money(preview.price)}</span>
              </div>
              {preview.discount > 0 && (
                <div className="flex justify-between py-1">
                  <span className="text-ink-500">Discount</span>
                  <span className="tabular">− {money(preview.discount)}</span>
                </div>
              )}
              <div className="flex justify-between py-1 text-emerald-700">
                <span>Credit from {preview.replaces.plan_name}</span>
                <span className="tabular">− {money(preview.credit_from_current)}</span>
              </div>
              <div className="mt-1 flex justify-between border-t border-ink-200 pt-2 font-semibold">
                <span>To pay today</span>
                <span className="tabular">{money(preview.amount_due)}</span>
              </div>

              {preview.refund_due > 0 && (
                <p className="mt-2 text-xs text-amber-700">
                  The new package costs less than has already been paid. {money(preview.refund_due)} will be owed
                  back to the member — refund it from their payments.
                </p>
              )}

              <p className="mt-2 text-xs text-ink-500">
                {preview.replaces.reference} will be closed as upgraded. The receipts already issued against it are
                kept.
              </p>
            </div>
          )
        )}
      </div>
    </Modal>
  )
}

/**
 * Change the price of a term, including one already paid for.
 *
 * Only the price moves; the payment ledger is untouched. If the member has
 * already paid more than the new price, the difference becomes a credit the
 * gym owes them, and the modal says so rather than leaving reception to work
 * it out from a negative balance.
 */

/**
 * Move a term's start and end dates.
 *
 * The only way to put right a membership entered with the wrong dates, or to
 * close the gap an upgrade leaves when it starts next month and cancels the
 * term that was covering the member until then.
 *
 * It deliberately does not touch the price. A month costs what a month costs
 * wherever it sits in the calendar, and re-pricing is what Discount is for.
 */
function PeriodModal({
  membership,
  onClose,
  onDone,
}: {
  membership: Membership
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [start, setStart] = useState(membership.start_date.slice(0, 10))
  const [end, setEnd] = useState(membership.end_date.slice(0, 10))
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const today = todayIso()
  const backwards = end < start
  const unchanged = start === membership.start_date.slice(0, 10) && end === membership.end_date.slice(0, 10)

  /*
   * How long the term runs, counted inclusively: a membership that starts and
   * ends on the same day is one day of access, not nought. Shown because the
   * mistake this screen exists to fix is a date typed a month out, and the
   * length is where that shows up as an obviously wrong number.
   */
  const days =
    backwards ? 0 : Math.round((Date.parse(end) - Date.parse(start)) / 86_400_000) + 1

  const wasDays =
    Math.round((Date.parse(membership.end_date) - Date.parse(membership.start_date)) / 86_400_000) + 1

  const save = useMutation({
    mutationFn: async () =>
      (
        await api.post(`/memberships/${membership.id}/period`, {
          start_date: start,
          end_date: end,
          reason: reason.trim() || undefined,
        })
      ).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Change membership dates"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={backwards || unchanged} onClick={() => save.mutate()}>
            Save dates
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <p className="text-sm text-ink-600">
          {membership.reference} — {membership.plan_name}, currently {date(membership.start_date)} to{' '}
          {date(membership.end_date)} ({wasDays} days).
        </p>

        <div className="grid grid-cols-2 gap-3">
          <Field label="Starts">
            <Input type="date" value={start} onChange={(e) => setStart(e.target.value)} />
          </Field>
          <Field label="Ends" error={backwards ? 'Before the start date.' : undefined}>
            <Input type="date" value={end} onChange={(e) => setEnd(e.target.value)} />
          </Field>
        </div>

        <Field label="Reason" hint="Kept on the membership so the change can be explained later.">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
        </Field>

        <div className="rounded-lg border border-ink-200 bg-ink-50 p-4 text-sm">
          <div className="flex justify-between py-1">
            <span className="text-ink-500">Length</span>
            <span className="tabular font-medium">
              {days} days{days !== wasDays && !backwards ? ` (was ${wasDays})` : ''}
            </span>
          </div>

          {/* The two cases worth naming, because neither is visible in a pair
              of dates on their own. */}
          {!backwards && start > today && (
            <p className="mt-2 text-xs text-ink-500">
              Starts in the future, so the member is not admitted until {date(start)}.
            </p>
          )}

          {!backwards && end < today && (
            <p className="mt-2 text-xs text-amber-700">
              This ends in the past. The membership will count as expired as soon as it is saved.
            </p>
          )}

          {!backwards && days > wasDays && (
            <p className="mt-2 text-xs text-amber-700">
              {days - wasDays} more {days - wasDays === 1 ? 'day' : 'days'} than the member paid for. The price does not
              change — use Discount if it should.
            </p>
          )}
        </div>

        <p className="text-xs text-ink-500">
          The fingerprint readers are updated overnight. To let somebody in before then, open the door from the devices
          screen.
        </p>
      </div>
    </Modal>
  )
}
function DiscountModal({
  membership,
  onClose,
  onDone,
}: {
  membership: Membership
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [discount, setDiscount] = useState(String(membership.discount || ''))
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const value = Number(discount) || 0
  const newTotal = Math.max(0, membership.price - value) + membership.registration_fee
  const overpaid = Math.max(0, membership.paid_amount - newTotal)
  const tooLarge = value > membership.price

  const save = useMutation({
    mutationFn: async () =>
      (
        await api.post(`/memberships/${membership.id}/discount`, {
          discount: value,
          reason: reason.trim() || undefined,
        })
      ).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Discount membership"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={tooLarge} onClick={() => save.mutate()}>
            Apply discount
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <p className="text-sm text-ink-600">
          {membership.reference} — {membership.plan_name}, priced at {money(membership.price)}.
        </p>

        <Field
          label="Discount"
          error={tooLarge ? `More than the ${money(membership.price)} this package costs.` : undefined}
        >
          <Input
            type="number"
            min={0}
            step="0.01"
            value={discount}
            onChange={(e) => setDiscount(e.target.value)}
          />
        </Field>

        <Field label="Reason" hint="Kept on the membership so the price can be explained later.">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
        </Field>

        <div className="rounded-lg border border-ink-200 bg-ink-50 p-4 text-sm">
          <div className="flex justify-between py-1">
            <span className="text-ink-500">New total</span>
            <span className="tabular font-medium">{money(newTotal)}</span>
          </div>
          <div className="flex justify-between py-1">
            <span className="text-ink-500">Already paid</span>
            <span className="tabular">{money(membership.paid_amount)}</span>
          </div>

          {overpaid > 0 ? (
            <p className="mt-2 text-xs text-amber-700">
              The member has already paid more than this. {money(overpaid)} will be owed back — refund it from their
              payments, or leave it standing against the membership.
            </p>
          ) : (
            <div className="mt-1 flex justify-between border-t border-ink-200 pt-2 font-semibold">
              <span>Still to pay</span>
              <span className="tabular">{money(Math.max(0, newTotal - membership.paid_amount))}</span>
            </div>
          )}
        </div>
      </div>
    </Modal>
  )
}

function PaymentModal({
  membership,
  memberId,
  onClose,
  onDone,
}: {
  membership: Membership
  memberId: number
  onClose: () => void
  onDone: (message: string) => void
}) {
  /*
   * What is still owed on the package as a whole, when this term is half of
   * one. The couple was quoted one price and pays it once; asking reception
   * to take two payments of 10,000 for a 20,000 package is how one of them
   * ends up unpaid and locked out at the door. The API carries whatever is
   * over this member's own share onto their partner's term, so a single
   * payment of the whole amount settles both halves.
   */
  const packageOwed = membership.package
    ? Math.max(0, membership.package.total_amount - membership.package.total_paid)
    : 0
  const owed = packageOwed > 0 ? packageOwed : membership.balance

  const [amount, setAmount] = useState(String(owed))
  const [method, setMethod] = useState('CASH')
  const [reference, setReference] = useState('')
  const [error, setError] = useState<string | null>(null)

  const pay = useMutation({
    mutationFn: async () =>
      (
        await api.post('/payments', {
          member_id: memberId,
          membership_id: membership.id,
          amount: Number(amount),
          method,
          reference: reference || undefined,
        })
      ).data,
    onSuccess: (result: { message: string }) => onDone(result.message),
    onError: (err) => setError(errorMessage(err)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Record payment"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={pay.isPending} onClick={() => pay.mutate()}>
            Record payment
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <div className="rounded-lg bg-ink-50 p-3 text-sm">
          <div className="flex justify-between">
            <span className="text-ink-500">{membership.plan_name}</span>
            <span>{membership.reference}</span>
          </div>
          <div className="mt-1 flex justify-between font-medium">
            <span>Outstanding{membership.package ? ' on this half' : ''}</span>
            <span className="tabular">{money(membership.balance)}</span>
          </div>
          {membership.package && packageOwed > 0 && (
            <div className="mt-1 flex justify-between border-t border-ink-200 pt-2 font-semibold">
              <span>Outstanding on the couple package</span>
              <span className="tabular">{money(packageOwed)}</span>
            </div>
          )}
        </div>

        {membership.package && packageOwed > membership.balance && (
          <Alert tone="info">
            This is one half of a package shared with{' '}
            {membership.package.partner_name ?? 'their partner'}. Taking the full{' '}
            {money(packageOwed)} here settles both halves — a second payment is not needed. Anything over{' '}
            {money(membership.balance)} is receipted against{' '}
            {membership.package.partner_name ?? 'the partner'} automatically.
          </Alert>
        )}

        <Field label="Amount received" required>
          <Input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} />
        </Field>

        <Field label="Method" required>
          <Select value={method} onChange={(e) => setMethod(e.target.value)}>
            <option value="CASH">Cash</option>
            <option value="CARD">Card</option>
            <option value="BANK_TRANSFER">Bank transfer</option>
            <option value="ONLINE">Online</option>
          </Select>
        </Field>

        {method !== 'CASH' && (
          <Field label="Reference" hint="Card approval code, transfer reference or transaction id.">
            <Input value={reference} onChange={(e) => setReference(e.target.value)} />
          </Field>
        )}

        <p className="text-xs text-ink-500">
          Paying the balance in full activates the membership immediately.
        </p>
      </div>
    </Modal>
  )
}

/**
 * SRS 4 - Edit a member, including their status.
 *
 * The status field needs explaining, because two different things share one
 * column. SUSPENDED and BLACKLISTED are decisions a person makes about a
 * person, and the system never overwrites them. ACTIVE, INACTIVE and EXPIRED
 * are derived from the membership and are recomputed on every membership
 * change — setting one of those by hand looks like it worked and then quietly
 * reverts, which is worse than not offering it. So the form says so.
 */
function EditMemberModal({
  member,
  onClose,
  onSaved,
}: {
  member: Member
  onClose: () => void
  /** Reports the new status when it changed, so the toast can say so. */
  onSaved: (statusChanged?: string) => void
}) {
  const [form, setForm] = useState<Record<string, string>>({
    full_name: member.full_name ?? '',
    telephone: member.telephone ?? '',
    email: member.email ?? '',
    nic_passport: member.nic_passport ?? '',
    date_of_birth: member.date_of_birth ?? '',
    gender: member.gender ?? '',
    address: member.address ?? '',
    city: member.city ?? '',
    emergency_contact_name: member.emergency_contact_name ?? '',
    emergency_contact_number: member.emergency_contact_number ?? '',
    status: member.status,
    notes: member.notes ?? '',
    partner_member_id: member.partner_member_id ? String(member.partner_member_id) : '',
  })
  const [error, setError] = useState<string | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})

  // Couple partner. Held separately from `form` because the form carries ids
  // while the field has to show a name - nobody recognises member 391.
  const [partner, setPartner] = useState(member.partner ?? null)
  const [partnerTerm, setPartnerTerm] = useState('')
  const [partnerSearch, setPartnerSearch] = useState('')

  useEffect(() => {
    const timer = setTimeout(() => setPartnerSearch(partnerTerm.trim()), 300)
    return () => clearTimeout(timer)
  }, [partnerTerm])

  const partnerResults = useQuery({
    queryKey: ['partner-search', partnerSearch],
    queryFn: async () =>
      (await api.get<Paginated<Member>>('/members', { params: { search: partnerSearch, per_page: 8 } })).data,
    enabled: partner === null && partnerSearch.length >= 2,
  })

  const choosePartner = (chosen: Member | null) => {
    setPartner(
      chosen && {
        id: chosen.id,
        full_name: chosen.full_name,
        membership_number: chosen.membership_number,
      },
    )
    setPartnerTerm('')
    setForm((prev) => ({ ...prev, partner_member_id: chosen ? String(chosen.id) : '' }))
  }

  const save = useMutation({
    mutationFn: async () => {
      // Send blanks as null rather than '' so clearing a field actually
      // clears it instead of storing an empty string.
      const payload = Object.fromEntries(
        Object.entries(form).map(([key, value]) => [key, value === '' ? null : value]),
      )

      return (await api.put(`/members/${member.id}`, payload)).data
    },
    onSuccess: () => onSaved(statusChanged ? status : undefined),
    onError: (err) => {
      setError(errorMessage(err))
      setErrors(fieldErrors(err))
    },
  })

  const set = (key: string) => (e: { target: { value: string } }) =>
    setForm((prev) => ({ ...prev, [key]: e.target.value }))

  const status = form.status
  const isEnforced = status === 'SUSPENDED' || status === 'BLACKLISTED'
  const isDerived = status === 'ACTIVE' || status === 'INACTIVE' || status === 'EXPIRED'
  const statusChanged = status !== member.status

  return (
    <Modal
      open
      onClose={onClose}
      title={`Edit ${member.full_name}`}
      wide
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button
            variant={isEnforced && statusChanged ? 'danger' : 'primary'}
            loading={save.isPending}
            onClick={() => save.mutate()}
          >
            {isEnforced && statusChanged
              ? status === 'BLACKLISTED'
                ? 'Save and blacklist'
                : 'Save and suspend'
              : 'Save changes'}
          </Button>
        </>
      }
    >
      <div className="space-y-5">
        {error && <Alert>{error}</Alert>}

        <div className="grid gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <Field label="Full name" required error={errors.full_name}>
              <Input value={form.full_name} onChange={set('full_name')} required />
            </Field>
          </div>

          <Field label="Telephone" error={errors.telephone}>
            <Input value={form.telephone} onChange={set('telephone')} inputMode="tel" />
          </Field>

          <Field label="NIC / Passport" error={errors.nic_passport}>
            <Input value={form.nic_passport} onChange={set('nic_passport')} />
          </Field>

          <Field label="Email" error={errors.email}>
            <Input type="email" value={form.email} onChange={set('email')} />
          </Field>

          <Field label="Date of birth" error={errors.date_of_birth}>
            <Input type="date" value={form.date_of_birth} onChange={set('date_of_birth')} />
          </Field>

          <Field label="Gender">
            <Select value={form.gender} onChange={set('gender')}>
              <option value="">Not stated</option>
              <option value="MALE">Male</option>
              <option value="FEMALE">Female</option>
              <option value="OTHER">Other</option>
            </Select>
          </Field>

          <Field label="City">
            <Input value={form.city} onChange={set('city')} />
          </Field>

          <div className="sm:col-span-2">
            <Field label="Address">
              <Input value={form.address} onChange={set('address')} />
            </Field>
          </div>

          <Field label="Emergency contact name">
            <Input value={form.emergency_contact_name} onChange={set('emergency_contact_name')} />
          </Field>

          <Field label="Emergency contact number">
            <Input value={form.emergency_contact_number} onChange={set('emergency_contact_number')} />
          </Field>
        </div>

        <Field
          label="Couple partner"
          hint="The other half of a couple package. Linking one side links the other."
          error={errors.partner_member_id}
        >
          {partner ? (
            <div className="flex items-center justify-between gap-3 rounded-lg border border-ink-200 px-3 py-2">
              <span className="min-w-0 truncate text-sm">
                <span className="font-medium text-ink-900">{partner.full_name}</span>
                <span className="text-ink-500"> · {partner.membership_number}</span>
              </span>
              <Button variant="secondary" size="sm" onClick={() => choosePartner(null)}>
                Remove
              </Button>
            </div>
          ) : (
            <>
              <Input
                value={partnerTerm}
                onChange={(e) => setPartnerTerm(e.target.value)}
                placeholder="Search a name or membership number"
                autoComplete="off"
              />

              {partnerSearch.length >= 2 && (
                <div className="mt-1 max-h-40 overflow-y-auto rounded-lg border border-ink-200">
                  {partnerResults.isFetching && !partnerResults.data ? (
                    <p className="px-3 py-2 text-sm text-ink-500">Searching…</p>
                  ) : (
                    (() => {
                      // Nobody is their own partner, so this member is never
                      // offered even when their own name is what was typed.
                      const found = (partnerResults.data?.data ?? []).filter((m) => m.id !== member.id)

                      if (found.length === 0) {
                        return (
                          <p className="px-3 py-2 text-sm text-ink-500">
                            No member matches “{partnerSearch}”.
                          </p>
                        )
                      }

                      return (
                        <ul className="divide-y divide-ink-100">
                          {found.map((candidate) => (
                            <li key={candidate.id}>
                              <button
                                type="button"
                                onClick={() => choosePartner(candidate)}
                                className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-ink-50"
                              >
                                <span className="min-w-0 truncate">{candidate.full_name}</span>
                                <span className="shrink-0 text-xs text-ink-500">
                                  {candidate.membership_number}
                                </span>
                              </button>
                            </li>
                          ))}
                        </ul>
                      )
                    })()
                  )}
                </div>
              )}
            </>
          )}
        </Field>

        <div className="rounded-lg border border-ink-200 bg-ink-50 p-4">
          <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-ink-600">Access</p>

          <Field label="Member status">
            <Select value={form.status} onChange={set('status')}>
              <optgroup label="Set by you — the system will not change these">
                <option value="SUSPENDED">Suspended — temporarily barred from entry</option>
                <option value="BLACKLISTED">Blacklisted — permanently barred from entry</option>
              </optgroup>
              <optgroup label="Managed automatically from the membership">
                <option value="ACTIVE">Active</option>
                <option value="INACTIVE">Inactive</option>
                <option value="EXPIRED">Expired</option>
              </optgroup>
            </Select>
          </Field>

          {isEnforced && (
            <Alert tone={status === 'BLACKLISTED' ? 'danger' : 'warning'}>
              {status === 'BLACKLISTED'
                ? 'This member will be refused at the door, whatever their membership says, until the status is changed back.'
                : 'This member will be refused at the door while suspended, even with a paid membership.'}
            </Alert>
          )}

          {isDerived && statusChanged && (
            <Alert tone="warning">
              This status is worked out from the member&apos;s membership and will be recalculated the next time
              anything changes. To stop someone entering, use <strong>Suspended</strong> or{' '}
              <strong>Blacklisted</strong> instead — or suspend the membership itself.
            </Alert>
          )}

          <div className="mt-4">
            <Field label="Notes" hint="Why the status was changed, for the next person who looks.">
              <Textarea value={form.notes} onChange={set('notes')} rows={2} />
            </Field>
          </div>
        </div>
      </div>
    </Modal>
  )
}

/** SRS 8 steps 2-4. */
function EnrolModal({
  memberId,
  onClose,
  onDone,
}: {
  memberId: number
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [deviceId, setDeviceId] = useState('')
  // Optional. Left blank the member gets their own member ID, which keeps the
  // two sides in step without anybody thinking about it. Filled in, it claims
  // a user the reader already has - including whatever that user has already
  // scanned.
  const [biometricId, setBiometricId] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [success, setSuccess] = useState<string | null>(null)

  const { data: devices } = useQuery({
    queryKey: ['devices'],
    queryFn: async () => (await api.get<{ data: BiometricDevice[] }>('/biometric/devices')).data.data,
  })

  const enrol = useMutation({
    mutationFn: async () =>
      (
        await api.post('/biometric/users', {
          member_id: memberId,
          device_id: Number(deviceId),
          ...(biometricId.trim() ? { biometric_user_id: biometricId.trim() } : {}),
        })
      ).data,
    onSuccess: (data: { message: string }) => {
      setSuccess(data.message)
      setError(null)
    },
    onError: (err) => {
      setError(errorMessage(err))
      setSuccess(null)
    },
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Register fingerprint"
      footer={
        <>
          <Button variant="secondary" onClick={() => (success ? onDone(success) : onClose())}>
            {success ? 'Done' : 'Cancel'}
          </Button>
          {!success && (
            <Button loading={enrol.isPending} disabled={!deviceId} onClick={() => enrol.mutate()}>
              Create on device
            </Button>
          )}
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}
        {success && <Alert tone="success">{success}</Alert>}

        <Field label="Device" required>
          <Select value={deviceId} onChange={(e) => setDeviceId(e.target.value)}>
            <option value="">Choose a reader…</option>
            {devices?.map((device) => (
              <option key={device.id} value={device.id}>
                {device.name} ({device.ip_address}) — {device.connection_status.toLowerCase()}
              </option>
            ))}
          </Select>
        </Field>

        <Field
          label="ID on the device"
          hint="Leave blank to use the member's own ID. Fill it in only to claim a user the reader already has."
        >
          <Input
            value={biometricId}
            onChange={(e) => setBiometricId(e.target.value)}
            placeholder={`${memberId} (default)`}
            inputMode="numeric"
            maxLength={20}
          />
        </Field>

        <div className="rounded-lg bg-ink-50 p-3 text-xs text-ink-600">
          <p className="font-medium text-ink-800">What happens next</p>
          <ol className="mt-1.5 list-decimal space-y-1 pl-4">
            <li>A user is created on the reader with a unique biometric ID.</li>
            <li>The member enrols their fingerprint at the device itself.</li>
            <li>Press “Verify on device” here to confirm it took.</li>
          </ol>
          <p className="mt-2">
            The fingerprint never leaves the reader — only the ID mapping is stored here.
          </p>
          <p className="mt-2">
            If that ID has already been scanning, those scans become this member&apos;s attendance, backdated.
          </p>
        </div>
      </div>
    </Modal>
  )
}
