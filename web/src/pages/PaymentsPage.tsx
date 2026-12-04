import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import {
  Alert,
  Button,
  Card,
  EmptyState,
  FilterBar,
  FileButton,
  Input,
  LoadingBlock,
  MemberCell,
  PageHeader,
  Select,
  StatusBadge,
  Table,
  Td,
  Th,
} from '../components/ui'
import { canCorrect, canRefund, CorrectModal, RefundModal } from '../components/PaymentActions'
import { Pager, RecordCard, RecordList } from '../components/RecordList'
import { api, errorMessage } from '../lib/api'
import { P, useAuth } from '../lib/auth'
import { dateTime, isoDaysAgo, money, todayIso } from '../lib/format'
import type { Paginated, Payment } from '../lib/types'

/** SRS 17 / 18 - Payments, receipts and refunds. */
export function PaymentsPage() {
  const { can } = useAuth()
  const queryClient = useQueryClient()

  const [from, setFrom] = useState(isoDaysAgo(29))
  const [to, setTo] = useState(todayIso())
  const [method, setMethod] = useState('')
  const [page, setPage] = useState(1)
  const [refunding, setRefunding] = useState<Payment | null>(null)
  const [correcting, setCorrecting] = useState<Payment | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)

  const { data, isLoading, error } = useQuery({
    queryKey: ['payments', from, to, method, page],
    queryFn: async () =>
      (
        await api.get<Paginated<Payment>>('/payments', {
          params: { from, to, method: method || undefined, page, per_page: 25 },
        })
      ).data,
  })

  const meta = data?.meta ?? data
  const lastPage = meta?.last_page ?? 1

  const total = (data?.data ?? []).reduce((sum, payment) => sum + Number(payment.amount), 0)

  return (
    <>
      <PageHeader
        title="Payments"
        subtitle={meta?.total != null ? `${meta.total.toLocaleString()} entries in this range` : undefined}
      />

      {notice && (
        <div className="mb-5">
          <Alert tone={notice.tone}>{notice.text}</Alert>
        </div>
      )}

      <Card padded={false}>
        <FilterBar>
          <label className="text-xs font-medium text-ink-600">
            From
            <Input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} className="mt-1" />
          </label>
          <label className="text-xs font-medium text-ink-600">
            To
            <Input type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1) }} className="mt-1" />
          </label>
          <label className="text-xs font-medium text-ink-600">
            Method
            <Select value={method} onChange={(e) => { setMethod(e.target.value); setPage(1) }} className="mt-1">
              <option value="">All methods</option>
              <option value="CASH">Cash</option>
              <option value="CARD">Card</option>
              <option value="BANK_TRANSFER">Bank transfer</option>
              <option value="ONLINE">Online</option>
            </Select>
          </label>
          <div className="ml-auto pb-1 text-right">
            <p className="text-[11px] uppercase tracking-wide text-ink-500">This page</p>
            <p className="text-sm font-semibold tabular">{money(total)}</p>
          </div>
        </FilterBar>

        {error ? (
          <div className="p-5">
            <Alert>{errorMessage(error)}</Alert>
          </div>
        ) : isLoading ? (
          <LoadingBlock />
        ) : !data?.data?.length ? (
          <EmptyState title="No payments in this range" />
        ) : (
          <>
            <RecordList
              items={data.data}
              keyOf={(payment) => payment.id}
              card={(payment) => (
                <RecordCard
                  title={payment.receipt_number}
                  subtitle={payment.member?.full_name}
                  to={payment.member_id ? `/members/${payment.member_id}` : undefined}
                  badge={
                    <span className={payment.is_refund ? 'font-semibold text-red-600' : 'font-semibold text-ink-900'}>
                      {money(payment.amount)}
                    </span>
                  }
                  facts={[
                    { label: 'Date', value: dateTime(payment.paid_at) },
                    { label: 'Method', value: payment.method_label },
                    { label: 'For', value: payment.payment_type_label },
                    { label: 'Status', value: <StatusBadge status={payment.status} /> },
                  ]}
                  actions={
                    <>
                      <FileButton
                        url={`/payments/${payment.id}/receipt`}
                        filename={`receipt-${payment.receipt_number}.pdf`}
                        onError={(text) => setNotice({ tone: 'danger', text })}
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
                    </>
                  }
                />
              )}
              table={
                <Table>
              <thead>
                <tr>
                  <Th>Receipt</Th>
                  <Th>Member</Th>
                  <Th>Date</Th>
                  <Th>For</Th>
                  <Th>Method</Th>
                  <Th align="right">Amount</Th>
                  <Th align="right">Actions</Th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink-100">
                {data.data.map((payment) => (
                  <tr key={payment.id} className="hover:bg-ink-50">
                    <Td>
                      <span className="font-medium">{payment.receipt_number}</span>
                      {payment.status === 'REFUNDED' && (
                        <span className="ml-1.5">
                          <StatusBadge status="REFUNDED" />
                        </span>
                      )}
                      {/* A voided row stays on the list rather than
                          disappearing: a receipt number that simply stops
                          existing is what nobody can account for later. */}
                      {payment.status === 'VOID' && (
                        <span className="ml-1.5">
                          <StatusBadge status="VOID" />
                        </span>
                      )}
                    </Td>
                    <Td>
                      <MemberCell member={payment.member} />
                      {/* A couple package is one price paid once, but the
                          ledger holds a row per member so each membership's
                          paid amount is right and a refund knows whose money
                          goes back. Left at that, this page would read as two
                          people each paying their own half when one of them
                          paid the lot. */}
                      {payment.counter?.role === 'carried' && (
                        <span className="block text-xs text-ink-500">
                          paid by {payment.counter.paid_by_name ?? 'their partner'} on{' '}
                          {payment.counter.origin_receipt}
                        </span>
                      )}
                    </Td>
                    <Td>{dateTime(payment.paid_at)}</Td>
                    <Td>{payment.payment_type_label}</Td>
                    <Td>
                      <span className="text-sm">{payment.method_label}</span>
                      {payment.reference && <span className="block text-xs text-ink-500">{payment.reference}</span>}
                    </Td>
                    <Td align="right">
                      <span className={payment.is_refund ? 'font-medium text-red-600' : 'font-medium'}>
                        {money(payment.amount)}
                      </span>
                      {/* The amount column stays what each row settled, so it
                          still adds up to what the gym actually took. The
                          handover is said underneath rather than in place of
                          it, or the two rows would sum to 30,000 for a 20,000
                          package. */}
                      {payment.counter?.role === 'origin' && (
                        <span className="block text-xs text-ink-500">
                          {money(payment.counter.total_taken)} taken ·{' '}
                          {payment.counter.shares
                            ?.map((s) => `${money(s.amount)} to ${s.member_name ?? 'partner'}`)
                            .join(', ')}
                        </span>
                      )}
                      {payment.counter?.role === 'carried' && (
                        <span className="block text-xs text-ink-500">
                          part of {money(payment.counter.total_taken)}
                        </span>
                      )}
                    </Td>
                    <Td align="right">
                      <div className="flex justify-end gap-1.5">
                        <FileButton
                          url={`/payments/${payment.id}/receipt`}
                          filename={`receipt-${payment.receipt_number}.pdf`}
                          onError={(text) => setNotice({ tone: 'danger', text })}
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
              }
            />

            <Pager page={meta?.current_page ?? page} lastPage={lastPage} onChange={setPage} />
          </>
        )}
      </Card>

      {refunding && (
        <RefundModal
          payment={refunding}
          onClose={() => setRefunding(null)}
          onDone={(message) => {
            setRefunding(null)
            setNotice({ tone: 'success', text: message })
            queryClient.invalidateQueries({ queryKey: ['payments'] })
          }}
        />
      )}

      {correcting && (
        <CorrectModal
          payment={correcting}
          onClose={() => setCorrecting(null)}
          onDone={(message) => {
            setCorrecting(null)
            setNotice({ tone: 'success', text: message })
            queryClient.invalidateQueries({ queryKey: ['payments'] })
          }}
        />
      )}
    </>
  )
}

