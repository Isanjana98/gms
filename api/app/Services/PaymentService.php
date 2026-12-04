<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * SRS 17 - Taking money and keeping every derived total in step with it.
 *
 * The payments table is the ledger. Invoice and membership totals are views
 * over it that this service recomputes after every write, so no code path can
 * leave a membership reading PAID while the ledger disagrees.
 */
class PaymentService
{
    public function __construct(
        private readonly NumberGenerator $numbers,
        private readonly InvoiceService $invoices,
        private readonly MembershipService $memberships,
    ) {}

    /**
     * Record a payment.
     *
     * @param  array{amount:float, method?:string, payment_type?:string, invoice_id?:int|null, membership_id?:int|null, reference?:string|null, paid_at?:string|null, notes?:string|null, discount?:float|null}  $data
     */
    public function record(Member $member, array $data): Payment
    {
        $amount = round((float) $data['amount'], 2);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('A payment amount must be greater than zero. Use refund() to return money.');
        }

        return $this->numbers->withRetry(fn () => DB::transaction(function () use ($member, $data, $amount) {
            $membership = isset($data['membership_id'])
                ? Membership::whereKey($data['membership_id'])->where('member_id', $member->id)->first()
                : null;

            $invoice = isset($data['invoice_id'])
                ? Invoice::whereKey($data['invoice_id'])->where('member_id', $member->id)->first()
                // Settle the membership's own invoice when one was not named.
                : $membership?->invoices()->first();

            $payment = Payment::create([
                'branch_id' => $member->branch_id,
                'member_id' => $member->id,
                'invoice_id' => $invoice?->id,
                'membership_id' => $membership?->id ?? $invoice?->membership_id,
                'receipt_number' => $this->numbers->receiptNumber(),
                'payment_type' => $data['payment_type'] ?? $this->inferType($membership),
                'amount' => $amount,
                'discount' => round((float) ($data['discount'] ?? 0), 2),
                'method' => $data['method'] ?? PaymentMethod::CASH->value,
                'reference' => $data['reference'] ?? null,
                'paid_at' => isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : now(),
                'status' => 'COMPLETED',
                'notes' => $data['notes'] ?? null,
                'received_by' => Auth::id(),
            ]);

            $this->settle($payment);

            $this->spillOntoPartner($payment, $membership, $data);

            return $payment->refresh();
        }));
    }

    /**
     * Carry what one half of a shared package was overpaid onto the other.
     *
     * A couple pays once. They hand over 20,000 at the counter for a package
     * that is two terms of 10,000, and reception takes it against whichever
     * of them is on the screen. Without this the whole 20,000 lands on that
     * member - who then reads as overpaid by 10,000 - while their partner
     * stays UNPAID and PENDING, which means refused at the door by a system
     * that has already been paid in full for them.
     *
     * Written as a second payment row rather than by moving the first,
     * because the two terms are separately invoiced and separately
     * refundable: one receipt that silently settles somebody else's invoice
     * is a receipt that cannot be unwound later. Each member ends up with
     * their own record of their own half, which is what the books need, while
     * the desk still takes one payment.
     *
     * Only the overflow moves, and only as far as the partner's balance: a
     * genuine overpayment on a couple term stays an overpayment rather than
     * being pushed onto somebody who does not owe it.
     */
    private function spillOntoPartner(Payment $payment, ?Membership $membership, array $data): void
    {
        if ($membership === null || $membership->partner_membership_id === null) {
            return;
        }

        // Refreshed because settle() has just rewritten paid_amount on it.
        $overflow = round(-1 * (float) $membership->refresh()->balance, 2);

        if ($overflow <= 0) {
            return;
        }

        $partner = Membership::with('member')->find($membership->partner_membership_id);

        if ($partner === null || $partner->status === MembershipStatus::CANCELLED) {
            return;
        }

        $owed = round((float) $partner->balance, 2);

        if ($owed <= 0) {
            return;
        }

        $share = min($overflow, $owed);

        $theirs = Payment::create([
            'branch_id' => $partner->branch_id,
            'member_id' => $partner->member_id,
            'invoice_id' => $partner->invoices()->value('id'),
            'membership_id' => $partner->getKey(),
            // The receipt the money was actually handed over on. Without this
            // the payments report reads as two people having each paid their
            // own half, when one of them paid the lot.
            'settled_from_payment_id' => $payment->getKey(),
            'receipt_number' => $this->numbers->receiptNumber(),
            'payment_type' => $payment->payment_type,
            'amount' => $share,
            'discount' => 0,
            'method' => $payment->method,
            'reference' => $payment->reference,
            'paid_at' => $payment->paid_at,
            'status' => 'COMPLETED',
            'notes' => trim(sprintf(
                "%s\n%s",
                (string) ($data['notes'] ?? ''),
                sprintf(
                    'Share of the %s package paid on receipt %s.',
                    $partner->plan_name,
                    $payment->receipt_number,
                ),
            )),
            'received_by' => Auth::id(),
        ]);

        // And take it back off the receipt that was holding it, so the two
        // rows add up to the one amount that crossed the counter.
        $payment->forceFill(['amount' => round((float) $payment->amount - $share, 2)])->save();

        $this->recompute($payment->invoice, $membership);
        $this->recompute($theirs->invoice, $partner);
    }

    /**
     * SRS 17 - Refund a payment, in part or in full.
     *
     * Written as a new negative row rather than an edit to the original, so
     * the receipt the member was handed still exists in the ledger exactly as
     * it was printed.
     */
    public function refund(Payment $payment, ?float $amount = null, ?string $reason = null): Payment
    {
        /*
         * A credit transfer is not money the gym holds.
         *
         * The incoming half of an upgrade's pair is the member's own earlier
         * payment arriving on a new term - and that earlier payment is still
         * in the ledger, still refundable, still showing a Refund button of
         * its own. Allowing both would pay the same five thousand back twice
         * and leave the books balanced, because the pair nets to nothing and
         * the two refunds are each individually defensible.
         *
         * To give an upgraded member their money back, refund the original
         * receipt they were handed. That is the one that records cash
         * actually crossing the counter.
         */
        if ($payment->payment_type === PaymentType::CREDIT_TRANSFER) {
            throw new \InvalidArgumentException(sprintf(
                'Receipt %s is a credit transfer, not money taken at the counter. '
                .'Refund the original payment it was carried over from.',
                $payment->receipt_number,
            ));
        }

        if ($payment->is_refund) {
            throw new \InvalidArgumentException('A refund cannot itself be refunded.');
        }

        $alreadyRefunded = abs((float) Payment::query()
            ->where('refund_of_payment_id', $payment->id)
            ->sum('amount'));

        $refundable = round((float) $payment->amount - $alreadyRefunded, 2);
        $amount = round($amount ?? $refundable, 2);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('Refund amount must be greater than zero.');
        }

        if ($amount > $refundable) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot refund %s: only %s of receipt %s remains unrefunded.',
                number_format($amount, 2),
                number_format($refundable, 2),
                $payment->receipt_number,
            ));
        }

        return $this->numbers->withRetry(fn () => DB::transaction(function () use ($payment, $amount, $reason, $refundable) {
            $refund = Payment::create([
                'branch_id' => $payment->branch_id,
                'member_id' => $payment->member_id,
                'invoice_id' => $payment->invoice_id,
                'membership_id' => $payment->membership_id,
                'refund_of_payment_id' => $payment->id,
                'receipt_number' => $this->numbers->receiptNumber(),
                'payment_type' => PaymentType::REFUND,
                'amount' => -$amount,
                'method' => $payment->method,
                'reference' => $payment->receipt_number,
                'paid_at' => now(),
                'status' => 'COMPLETED',
                'notes' => $reason,
                'received_by' => Auth::id(),
            ]);

            // Mark the original REFUNDED only when nothing is left on it.
            if (round($amount, 2) >= $refundable) {
                $payment->forceFill(['status' => 'REFUNDED'])->save();
            }

            $this->settle($refund);

            return $refund->refresh();
        }));
    }

    /**
     * SRS 17 - Correct the details of a payment that do not involve money.
     *
     * The method, the date, the reference and the note. Keying a card payment
     * as cash is the commonest mistake at a desk, and the only thing wrong
     * with the row is its label — refunding and re-taking money that was
     * never mis-taken, to fix a word, is how a clean ledger gets filled with
     * noise nobody can read later.
     *
     * The amount is deliberately not here. An editable amount on a receipt
     * the member is already holding is the single easiest way to steal from a
     * gym; correctAmount() handles that properly, by voiding and reissuing.
     *
     * Every change lands in the audit log on its own, because Payment is
     * Auditable and this is an ordinary update.
     *
     * @param  array{method?:string|null, paid_at?:string|null, reference?:string|null, notes?:string|null}  $data
     */
    public function amend(Payment $payment, array $data): Payment
    {
        $this->guardCorrectable($payment, 'amended');

        $changes = [];

        if (array_key_exists('method', $data) && $data['method'] !== null) {
            $changes['method'] = $data['method'];
        }

        if (array_key_exists('paid_at', $data) && $data['paid_at'] !== null) {
            $changes['paid_at'] = Carbon::parse($data['paid_at']);
        }

        // Cleared rather than ignored when sent empty: a reference typed onto
        // the wrong row has to be removable, not merely replaceable.
        if (array_key_exists('reference', $data)) {
            $changes['reference'] = $data['reference'];
        }

        if (array_key_exists('notes', $data)) {
            $changes['notes'] = $data['notes'];
        }

        if ($changes === []) {
            return $payment;
        }

        /*
         * No re-settle. Every total in the system is derived from `amount`
         * and the set of rows that count, and nothing here touches either —
         * a payment moved to a different date still settles the same
         * membership by the same amount.
         */
        $payment->forceFill($changes)->save();

        return $payment->refresh();
    }

    /**
     * SRS 17 - Put right an amount that was keyed wrongly.
     *
     * The original is voided and a fresh receipt issued, rather than the
     * figure being overwritten. The member is holding a piece of paper that
     * says 5,000; the ledger has to show that that receipt was cancelled and
     * what replaced it, or the two can never be reconciled.
     *
     * Not a refund either, and the difference matters to whoever reads the
     * day's takings: a refund says money was handed back, when all that
     * happened is that it was never taken in the first place.
     *
     * @return array{voided: Payment, replacement: Payment}
     */
    public function correctAmount(Payment $payment, float $amount, ?string $reason = null): array
    {
        $amount = round($amount, 2);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('A corrected amount must be greater than zero. Void the payment instead.');
        }

        $this->guardCorrectable($payment, 'corrected');

        if ((float) $payment->amount < 0) {
            throw new \InvalidArgumentException('A refund cannot be corrected. Void it and record the right one.');
        }

        return $this->numbers->withRetry(fn () => DB::transaction(function () use ($payment, $amount, $reason) {
            $replacement = Payment::create([
                'branch_id' => $payment->branch_id,
                'member_id' => $payment->member_id,
                'invoice_id' => $payment->invoice_id,
                'membership_id' => $payment->membership_id,
                'receipt_number' => $this->numbers->receiptNumber(),
                'payment_type' => $payment->payment_type,
                'amount' => $amount,
                'discount' => $payment->discount,
                'method' => $payment->method,
                'reference' => $payment->reference,
                // The corrected row keeps the date the money actually came
                // in. Stamping it with today would move a payment between
                // reporting periods to fix a typo.
                'paid_at' => $payment->paid_at,
                'status' => 'COMPLETED',
                'notes' => trim(sprintf(
                    'Replaces receipt %s, recorded as %s in error.%s',
                    $payment->receipt_number,
                    number_format((float) $payment->amount, 2),
                    $reason ? ' '.$reason : '',
                )),
                'received_by' => Auth::id(),
            ]);

            $voided = $this->void($payment, sprintf(
                'Amount keyed wrongly as %s; reissued as %s on receipt %s.',
                number_format((float) $payment->amount, 2),
                number_format($amount, 2),
                $replacement->receipt_number,
            ));

            // After the void, so the membership is settled against a ledger
            // that no longer counts the wrong figure.
            $this->settle($replacement);

            return ['voided' => $voided, 'replacement' => $replacement->refresh()];
        }));
    }

    /**
     * SRS 17 - Mark a payment as one that should never have been recorded.
     *
     * For a row entered twice, or against the wrong screen. The row is kept
     * and stays visible with its reason — deleting it would leave a gap in
     * the receipt numbers that nobody can later account for, which is exactly
     * the shape a covered-up theft leaves.
     *
     * Nothing else has to change for the totals to come right.
     * Payment::scopeCompleted lists the statuses that count and VOID is not
     * among them, so the row drops out of the membership's paid amount, its
     * invoice and every revenue report the moment this saves.
     *
     * A membership that this leaves unpaid is NOT deactivated. The member is
     * through the door and training; turning the reader off because the desk
     * fixed its own typo is not a decision this method gets to make. The
     * balance reappears on their record for reception to chase.
     */
    public function void(Payment $payment, string $reason): Payment
    {
        if ($payment->status === 'VOID') {
            throw new \InvalidArgumentException("Receipt {$payment->receipt_number} is already void.");
        }

        if ($payment->payment_type === PaymentType::CREDIT_TRANSFER) {
            throw new \InvalidArgumentException(
                'A credit transfer is half of a matched pair written by an upgrade. '
                .'Voiding one side on its own would leave the money in neither membership.',
            );
        }

        $refunded = (float) Payment::query()
            ->where('refund_of_payment_id', $payment->id)
            ->where('status', '!=', 'VOID')
            ->sum('amount');

        if ($refunded !== 0.0) {
            throw new \InvalidArgumentException(sprintf(
                'Receipt %s has refunds against it. Void those first, or the refund would outlive what it reversed.',
                $payment->receipt_number,
            ));
        }

        DB::transaction(function () use ($payment, $reason) {
            $payment->forceFill([
                'status' => 'VOID',
                'notes' => trim(trim((string) $payment->notes)."\n".sprintf(
                    '[%s] Voided: %s',
                    now()->format('d M Y H:i'),
                    $reason,
                )),
            ])->save();

            /*
             * Voiding a refund gives the payment it reversed its money back,
             * so the REFUNDED mark on that original is no longer true. Left
             * alone, the original would sit there refusing to be refunded
             * again for money it still holds.
             */
            if ($payment->refund_of_payment_id !== null) {
                $original = Payment::find($payment->refund_of_payment_id);

                if ($original !== null && $original->status === 'REFUNDED') {
                    $original->forceFill(['status' => 'COMPLETED'])->save();
                }
            }

            $this->settle($payment);
        });

        return $payment->refresh();
    }

    /**
     * SRS 17 - Move a payment to the member or the term it should have been
     * put against.
     *
     * Both ends are re-derived, not just the destination: the membership the
     * money has left is now short by that amount and nothing else would ever
     * notice. This is the whole reason recompute() takes records rather than
     * a payment — once the row has moved it can no longer name where it was.
     */
    public function reassign(Payment $payment, Member $member, ?Membership $membership = null): Payment
    {
        $this->guardCorrectable($payment, 'reassigned');

        if ($membership !== null && (int) $membership->member_id !== (int) $member->id) {
            throw new \InvalidArgumentException(sprintf(
                'Membership %s does not belong to %s.',
                $membership->reference,
                $member->full_name,
            ));
        }

        $fromInvoice = $payment->invoice;
        $fromMembership = $payment->membership;

        // The invoice follows the membership. Keeping the old one would
        // settle a document belonging to somebody else.
        $toInvoice = $membership?->invoices()->first();

        DB::transaction(function () use ($payment, $member, $membership, $fromInvoice, $fromMembership, $toInvoice) {
            $payment->forceFill([
                'branch_id' => $member->branch_id,
                'member_id' => $member->id,
                'membership_id' => $membership?->id,
                'invoice_id' => $toInvoice?->id,
            ])->save();

            /*
             * Both ends named outright, rather than letting settle() read
             * them back off the payment.
             *
             * `$payment->membership` is a loaded relation and does not follow
             * a change to the foreign key: after the save above it still
             * hands back the membership the money has just left. Settling
             * through it credited the old term twice and the new one never,
             * which is the one way this method could silently lose a payment.
             *
             * Source first: settling the destination can activate it, and
             * that should be decided against books that are already finished.
             */
            $this->recompute($fromInvoice, $fromMembership);
            $this->recompute($toInvoice, $membership);
        });

        return $payment->refresh();
    }

    /**
     * The rows a correction may not touch.
     *
     * Machine-written pairs and voided rows are out: the first because half a
     * pair is worse than none, the second because a void is final and the
     * replacement is where any further correction belongs.
     */
    private function guardCorrectable(Payment $payment, string $verb): void
    {
        if ($payment->status === 'VOID') {
            throw new \InvalidArgumentException(
                "Receipt {$payment->receipt_number} is void and cannot be {$verb}. Correct its replacement instead.",
            );
        }

        if ($payment->payment_type === PaymentType::CREDIT_TRANSFER) {
            throw new \InvalidArgumentException(
                "Receipt {$payment->receipt_number} is a credit transfer written by an upgrade and cannot be {$verb}.",
            );
        }
    }

    /**
     * SRS 6 - Carry money from one membership to another on an upgrade.
     *
     * Written as a matched pair of ledger rows - a negative one leaving the
     * term being replaced, a positive one arriving on the new term - for the
     * same reason a refund is a new row rather than an edit: the receipt the
     * member was handed must still exist in the ledger exactly as it was
     * printed. Re-pointing the original payment at the new membership would
     * rewrite history and make last month's takings report disagree with
     * itself.
     *
     * The pair sums to nothing, which is the truth: no cash crossed the
     * counter. Payment::scopeCash() is what keeps it out of revenue.
     *
     * @return array{out: Payment, in: Payment}
     */
    public function transferCredit(Membership $from, Membership $to, float $amount, ?string $reason = null): array
    {
        $amount = round($amount, 2);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('A credit transfer must be greater than zero.');
        }

        if ($from->is($to)) {
            throw new \InvalidArgumentException('Credit cannot be transferred to the same membership.');
        }

        /*
         * One member's money stays that member's money. Without this a typo
         * in a membership id would move one person's payment onto another
         * person's term, and both members' balances would then be wrong in
         * opposite directions - the kind of error that is only ever found by
         * the person who was wrongly charged.
         */
        if ((int) $from->member_id !== (int) $to->member_id) {
            throw new \InvalidArgumentException('Credit can only move between memberships belonging to the same member.');
        }

        $available = round((float) $from->payments()->completed()->sum('amount'), 2);

        if ($amount > $available) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot transfer %s: membership %s holds only %s.',
                number_format($amount, 2),
                $from->reference,
                number_format($available, 2),
            ));
        }

        return $this->numbers->withRetry(fn () => DB::transaction(function () use ($from, $to, $amount, $reason) {
            /*
             * `method` is not meaningful on a transfer - no money arrived by
             * any method - and the column has no value that says so. The
             * source term's own method is carried across rather than
             * defaulting to CASH, which would assert something untrue. These
             * rows are excluded from the by-method report either way.
             */
            $method = $from->payments()->completed()->latest('paid_at')->value('method')
                ?? PaymentMethod::CASH->value;

            $note = $reason ?? sprintf('Upgrade: credit moved from %s to %s.', $from->reference, $to->reference);

            $common = [
                'branch_id' => $to->branch_id,
                'member_id' => $to->member_id,
                'payment_type' => PaymentType::CREDIT_TRANSFER,
                'method' => $method,
                'paid_at' => now(),
                'status' => 'COMPLETED',
                'notes' => $note,
                'received_by' => Auth::id(),
            ];

            $out = Payment::create($common + [
                'invoice_id' => $from->invoices()->value('id'),
                'membership_id' => $from->id,
                'receipt_number' => $this->numbers->receiptNumber(),
                'amount' => -$amount,
                'reference' => $to->reference,
            ]);

            $in = Payment::create($common + [
                'invoice_id' => $to->invoices()->value('id'),
                'membership_id' => $to->id,
                'receipt_number' => $this->numbers->receiptNumber(),
                'amount' => $amount,
                'reference' => $from->reference,
            ]);

            // The source first: settling the destination can activate it, and
            // the member's cached state should be recomputed from a ledger
            // that has already given up the money, not one still holding it
            // on both terms at once.
            $this->settle($out);
            $this->settle($in);

            return ['out' => $out->refresh(), 'in' => $in->refresh()];
        }));
    }

    /**
     * Re-derive invoice and membership totals from the ledger, and activate a
     * membership that has just been paid off (SRS 32 steps 3 and 6).
     */
    private function settle(Payment $payment): void
    {
        $this->recompute($payment->invoice, $payment->membership);
    }

    /**
     * Re-derive an invoice's and a membership's totals from the ledger.
     *
     * Takes the two records rather than the payment, because a payment moved
     * from one membership to another leaves totals behind it that are now
     * wrong and that it can no longer name.
     */
    private function recompute(?Invoice $invoice, ?Membership $membership): void
    {
        if ($invoice) {
            $this->invoices->recalculate($invoice);
        }

        if ($membership === null) {
            return;
        }

        $paid = round((float) $membership->payments()->completed()->sum('amount'), 2);

        $membership->forceFill([
            'paid_amount' => $paid,
            'payment_status' => PaymentStatus::fromAmounts($paid, (float) $membership->final_amount),
        ])->save();

        $fullyPaid = $membership->payment_status === PaymentStatus::PAID;

        if ($fullyPaid && $membership->status === MembershipStatus::PENDING) {
            $this->memberships->activate($membership);

            return;
        }

        $this->memberships->refreshMemberState($membership->member);
    }

    private function inferType(?Membership $membership): string
    {
        if ($membership === null) {
            return PaymentType::OTHER->value;
        }

        return $membership->renewed_from_id
            ? PaymentType::RENEWAL->value
            : PaymentType::MEMBERSHIP->value;
    }
}
