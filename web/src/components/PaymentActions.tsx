import { useMutation, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Alert, Button, Field, Input, Modal, Select } from './ui'
import { useConfirm } from './Confirm'
import { api, errorMessage } from '../lib/api'
import { dateTime, money } from '../lib/format'
import type { MemberSummary, Membership, Paginated, Payment } from '../lib/types'

/**
 * SRS 17 - The two ways a recorded payment can be put right.
 *
 * Shared by the payments screen and a member's own payments tab, because
 * reception reaches for these from whichever one they happen to be on when
 * the member is standing in front of them.
 */

/**
 * A credit transfer is half of a matched pair written by an upgrade, and
 * neither half can be put right on its own.
 *
 * Voiding one side would leave the money in neither membership. Refunding the
 * incoming side would hand back cash the gym never took: that row is the
 * member's own earlier payment arriving on a new term, and the receipt they
 * were actually handed is still in the ledger with a Refund button of its
 * own. PaymentService refuses both, so a button here is a button that can
 * only produce an error message.
 */
const isCreditTransfer = (payment: Payment) => payment.payment_type === 'CREDIT_TRANSFER'

/** Whether the Correct action applies to this row. Mirrors PaymentService::guardCorrectable(). */
export const canCorrect = (payment: Payment) => payment.status !== 'VOID' && !isCreditTransfer(payment)

/** Whether the Refund action applies. A void row has no money left to return. */
export const canRefund = (payment: Payment) =>
  payment.status === 'COMPLETED' && !payment.is_refund && !isCreditTransfer(payment)

export function RefundModal({
  payment,
  onClose,
  onDone,
}: {
  payment: Payment
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [amount, setAmount] = useState(String(payment.amount))
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const confirm = useConfirm()

  const refund = useMutation({
    mutationFn: async () =>
      (await api.post(`/payments/${payment.id}/refund`, { amount: Number(amount), reason: reason || undefined })).data,
    onSuccess: (data: { message: string }) => onDone(data.message),
    onError: (err) => setError(errorMessage(err)),
  })

  /**
   * A second step before money goes back.
   *
   * The form itself can be filled in and submitted without ever stating the
   * amount plainly — this does, next to the member's name, so an extra zero
   * is caught before the till is short.
   */
  const start = async () => {
    const value = Number(amount)

    if (!value || value <= 0) {
      setError('Enter an amount greater than zero.')
      return
    }

    const ok = await confirm({
      title: 'Record this refund?',
      tone: 'danger',
      confirmLabel: `Refund ${money(value)}`,
      message: (
        <>
          <strong>{money(value)}</strong> will be recorded as returned to {payment.member?.full_name ?? 'this member'}.
        </>
      ),
      detail: (
        <>
          The original receipt {payment.receipt_number} is kept exactly as issued. The refund is added as its own entry
          in the ledger, and cannot be removed.
        </>
      ),
    })

    if (ok) refund.mutate()
  }

  return (
    <Modal
      open
      onClose={onClose}
      title={`Refund receipt ${payment.receipt_number}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="danger" loading={refund.isPending} onClick={start}>
            Record refund
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <div className="rounded-lg bg-ink-50 p-3 text-sm">
          <div className="flex justify-between">
            <span className="text-ink-500">{payment.member?.full_name}</span>
            <span className="tabular font-medium">{money(payment.amount)}</span>
          </div>
          <p className="mt-1 text-xs text-ink-500">{dateTime(payment.paid_at)} · {payment.method_label}</p>
        </div>

        <Field label="Refund amount" required hint="Can be less than the original for a partial refund.">
          <Input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} />
        </Field>

        <Field label="Reason">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Why is this being refunded?" />
        </Field>

        <p className="text-xs text-ink-500">
          The original receipt is kept exactly as issued. The refund is recorded as its own entry in the ledger.
        </p>
      </div>
    </Modal>
  )
}

type CorrectionMode = 'details' | 'amount' | 'move' | 'void'

const MODES: { key: CorrectionMode; label: string; blurb: string }[] = [
  { key: 'details', label: 'Method or date', blurb: 'The money is right; the label is wrong.' },
  { key: 'amount', label: 'Amount', blurb: 'Voids this receipt and issues a corrected one.' },
  { key: 'move', label: 'Wrong member or package', blurb: 'Moves the money, re-settling both ends.' },
  { key: 'void', label: 'Never happened', blurb: 'Entered twice, or against the wrong screen.' },
]

/**
 * One way in for every correction, rather than four buttons on every row.
 *
 * Reception knows what is wrong with the receipt, not which of our endpoints
 * fixes it - so the choice offered is the mistake, and the right mechanism
 * follows from it. It also keeps the two that rewrite the books behind a
 * deliberate choice rather than next to the harmless one.
 */
export function CorrectModal({
  payment,
  onClose,
  onDone,
}: {
  payment: Payment
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [mode, setMode] = useState<CorrectionMode>('details')
  const [error, setError] = useState<string | null>(null)
  const confirm = useConfirm()

  // details
  const [method, setMethod] = useState(payment.method)
  const [paidAt, setPaidAt] = useState(payment.paid_at.slice(0, 10))
  const [reference, setReference] = useState(payment.reference ?? '')

  // amount
  const [amount, setAmount] = useState(String(payment.amount))

  // reason, shared by amount and void
  const [reason, setReason] = useState('')

  // move
  const [memberId, setMemberId] = useState<number>(payment.member_id)
  const [memberName, setMemberName] = useState(payment.member?.full_name ?? '')
  const [term, setTerm] = useState('')
  const [search, setSearch] = useState('')
  const [membershipId, setMembershipId] = useState<string>(
    payment.membership_id ? String(payment.membership_id) : '',
  )

  useEffect(() => {
    const timer = setTimeout(() => setSearch(term.trim()), 300)
    return () => clearTimeout(timer)
  }, [term])

  const results = useQuery({
    queryKey: ['payment-move-member-search', search],
    queryFn: async () =>
      (await api.get<Paginated<MemberSummary>>('/members', { params: { search, per_page: 8 } })).data,
    enabled: mode === 'move' && search.length >= 2,
  })

  // The chosen member's own terms, so the package list cannot offer one
  // belonging to somebody else. The server refuses that pairing anyway.
  const terms = useQuery({
    queryKey: ['payment-move-memberships', memberId],
    queryFn: async () =>
      (await api.get<Paginated<Membership>>('/memberships', { params: { member_id: memberId, per_page: 50 } })).data,
    enabled: mode === 'move',
  })

  const run = useMutation({
    mutationFn: async () => {
      if (mode === 'details') {
        return (
          await api.patch(`/payments/${payment.id}`, {
            method,
            paid_at: paidAt,
            reference: reference.trim() || null,
          })
        ).data
      }

      if (mode === 'amount') {
        return (
          await api.post(`/payments/${payment.id}/correct-amount`, {
            amount: Number(amount),
            reason: reason.trim() || undefined,
          })
        ).data
      }

      if (mode === 'move') {
        return (
          await api.post(`/payments/${payment.id}/reassign`, {
            member_id: memberId,
            membership_id: membershipId ? Number(membershipId) : null,
          })
        ).data
      }

      return (await api.post(`/payments/${payment.id}/void`, { reason: reason.trim() })).data
    },
    onSuccess: (data: { message: string }) => onDone(data.message),
    onError: (err) => setError(errorMessage(err)),
  })

  /**
   * The two that rewrite the books get a second step, naming the figure.
   *
   * A form can be filled in and submitted without the person ever reading the
   * number back. This puts it in a sentence next to the member's name, which
   * is where an extra zero gets noticed.
   */
  const start = async () => {
    setError(null)

    if (mode === 'void' && reason.trim() === '') {
      setError('Say why this receipt should not exist. It goes in the audit log.')
      return
    }

    if (mode === 'amount') {
      const value = Number(amount)

      if (!value || value <= 0) {
        setError('Enter an amount greater than zero.')
        return
      }

      const ok = await confirm({
        title: 'Reissue this receipt?',
        tone: 'danger',
        confirmLabel: `Reissue at ${money(value)}`,
        message: (
          <>
            Receipt {payment.receipt_number} for <strong>{money(payment.amount)}</strong> will be voided, and a new one
            issued to {payment.member?.full_name ?? 'this member'} for <strong>{money(value)}</strong>.
          </>
        ),
        detail: <>Both rows stay in the ledger. Nothing is recorded as refunded, because no money went back.</>,
      })

      if (!ok) return
    }

    if (mode === 'void') {
      const ok = await confirm({
        title: 'Void this receipt?',
        tone: 'danger',
        confirmLabel: `Void ${money(payment.amount)}`,
        message: (
          <>
            <strong>{money(payment.amount)}</strong> on receipt {payment.receipt_number} will stop counting towards
            every total.
          </>
        ),
        detail: (
          <>
            Use this only when the money was never taken. If it was taken and given back, use Refund instead - the
            day&rsquo;s figures read differently.
          </>
        ),
      })

      if (!ok) return
    }

    run.mutate()
  }

  return (
    <Modal
      open
      onClose={onClose}
      title={`Correct receipt ${payment.receipt_number}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button
            variant={mode === 'details' || mode === 'move' ? 'primary' : 'danger'}
            loading={run.isPending}
            onClick={start}
          >
            {mode === 'details' ? 'Save' : mode === 'move' ? 'Move it' : mode === 'amount' ? 'Reissue' : 'Void'}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}

        <p className="text-sm text-ink-600">
          {money(payment.amount)} · {payment.method_label} · {dateTime(payment.paid_at)} ·{' '}
          {payment.member?.full_name ?? 'no member'}
        </p>

        <Field label="What is wrong with it?">
          <div className="space-y-1.5">
            {MODES.map((item) => (
              <label
                key={item.key}
                className="flex cursor-pointer gap-2.5 rounded-lg border border-ink-200 px-3 py-2 hover:bg-ink-50"
              >
                <input
                  type="radio"
                  name="correction-mode"
                  className="mt-1"
                  checked={mode === item.key}
                  onChange={() => {
                    setMode(item.key)
                    setError(null)
                  }}
                />
                <span>
                  <span className="block text-sm font-medium text-ink-900">{item.label}</span>
                  <span className="block text-xs text-ink-500">{item.blurb}</span>
                </span>
              </label>
            ))}
          </div>
        </Field>

        {mode === 'details' && (
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Method">
              <Select value={method} onChange={(e) => setMethod(e.target.value as Payment['method'])}>
                <option value="CASH">Cash</option>
                <option value="CARD">Card</option>
                <option value="BANK_TRANSFER">Bank transfer</option>
                <option value="ONLINE">Online</option>
              </Select>
            </Field>
            <Field label="Date paid">
              <Input type="date" value={paidAt} onChange={(e) => setPaidAt(e.target.value)} />
            </Field>
            <div className="sm:col-span-2">
              <Field label="Reference" hint="Leave empty to clear it.">
                <Input value={reference} onChange={(e) => setReference(e.target.value)} maxLength={100} />
              </Field>
            </div>
          </div>
        )}

        {mode === 'amount' && (
          <>
            <Field label="Correct amount">
              <Input type="number" min={0.01} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} />
            </Field>
            <Field label="Reason" hint="Kept on both receipts.">
              <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
            </Field>
          </>
        )}

        {mode === 'move' && (
          <>
            <Field label="Member" hint="Type at least two characters to search for a different one.">
              <div className="space-y-2">
                <span className="inline-block rounded-full bg-brand-50 px-2.5 py-1 text-sm font-medium text-brand-700">
                  {memberName || `Member ${memberId}`}
                </span>
                <Input value={term} onChange={(e) => setTerm(e.target.value)} placeholder="Search for another member" />
                {results.data?.data.length ? (
                  <ul className="divide-y divide-ink-100 rounded-lg border border-ink-200">
                    {results.data.data.map((found) => (
                      <li key={found.id}>
                        <button
                          type="button"
                          className="w-full px-3 py-2 text-left text-sm hover:bg-ink-50"
                          onClick={() => {
                            setMemberId(found.id)
                            setMemberName(found.full_name)
                            // A package cannot survive a change of member:
                            // the server refuses the mismatched pair.
                            setMembershipId('')
                            setTerm('')
                          }}
                        >
                          {found.full_name}
                          <span className="ml-2 text-xs text-ink-500">{found.membership_number}</span>
                        </button>
                      </li>
                    ))}
                  </ul>
                ) : null}
              </div>
            </Field>

            <Field label="Package" hint="Leave as none to park it on the account without a term.">
              <Select value={membershipId} onChange={(e) => setMembershipId(e.target.value)}>
                <option value="">— none —</option>
                {terms.data?.data.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.reference} — {m.plan_name} — {money(m.final_amount)}
                  </option>
                ))}
              </Select>
            </Field>
          </>
        )}

        {mode === 'void' && (
          <Field label="Why does this receipt not exist?" hint="Required, and written to the audit log.">
            <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
          </Field>
        )}
      </div>
    </Modal>
  )
}
