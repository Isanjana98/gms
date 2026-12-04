<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\PaymentStatus;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\Biometric\AccessControlService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SRS 5 / 6 - Selling, renewing and expiring memberships.
 *
 * Every method that writes does so inside a transaction: a membership, its
 * invoice, the member's cached pointer and the member's status are one fact
 * split across four tables, and a half-applied sale is worse than a failed one.
 */
class MembershipService
{
    public function __construct(
        private readonly NumberGenerator $numbers,
        private readonly InvoiceService $invoices,
    ) {}

    /**
     * Sell a new membership term.
     *
     * @param  array{start_date?:string|null, discount?:float|null, registration_fee?:float|null, notes?:string|null, activate?:bool}  $options
     */
    public function create(Member $member, MembershipPlan $plan, array $options = []): Membership
    {
        // A package priced for two people is not two packages. Everything
        // about the split lives in createShared(); this stays the ordinary
        // one-member path it has always been.
        if ((int) $plan->members_covered > 1) {
            return $this->createShared($member, $plan, $options);
        }

        $membership = $this->numbers->withRetry(fn () => DB::transaction(function () use ($member, $plan, $options) {
            $start = isset($options['start_date'])
                ? Carbon::parse($options['start_date'])->startOfDay()
                : today();

            $discount = round((float) ($options['discount'] ?? $plan->default_discount), 2);
            $registrationFee = round((float) ($options['registration_fee'] ?? $plan->registration_fee), 2);
            $price = round((float) $plan->price, 2);

            $membership = Membership::create([
                'branch_id' => $member->branch_id,
                'member_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'reference' => $this->numbers->membershipReference(),
                // Copied, not referenced: repricing a plan must never rewrite
                // what an existing member was sold.
                'plan_name' => $plan->name,
                'start_date' => $start,
                'end_date' => $plan->calculateEndDate($start),
                'grace_days' => $plan->grace_days,
                'price' => $price,
                'discount' => $discount,
                'registration_fee' => $registrationFee,
                'final_amount' => $this->finalAmount($price, $discount, $registrationFee),
                'paid_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID,
                'status' => MembershipStatus::PENDING,
                'notes' => $options['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->invoices->forMembership($membership);

            // SRS 32 activates only after payment, but a gym that takes a
            // deposit and lets the member start today needs the override.
            if ($options['activate'] ?? false) {
                $this->activate($membership);
            }

            $this->refreshMemberState($member->refresh());

            return $membership->refresh();
        }));

        $this->pushAccessToReaders($member);

        return $membership;
    }

    /**
     * SRS 6 - Sell a package that covers more than one member.
     *
     * One sale, one price, a term each. A "Couple 3 Months" at 20,000 becomes
     * two memberships of 10,000, both running the same three months, each on
     * its own member's record with its own invoice and its own receipts.
     *
     * The alternative - one membership carrying both people - was rejected
     * because every other part of the system reads a membership as one
     * member's right of entry: the reader sync, the expiry sweep, attendance,
     * the member's own profile. Two linked terms need none of that rewritten,
     * and they also answer the question the gym actually asks, which is what
     * each person has paid.
     *
     * What is split and what is not:
     *
     *  - `price` is the package price, so it divides between them.
     *  - `discount` is a discount on the package, so it divides too.
     *  - `registration_fee` does not. It is a joining fee for a person, and
     *    two people joining is two of them. A couple plan that should carry
     *    no joining fee sets the plan's fee to zero.
     *
     * The division is done in cents with the odd one given to the first
     * member, so the two shares always add back to exactly the package price.
     * Dividing 10,000.01 and leaving each with 5,000.005 to round on its own
     * would lose or invent a cent, and the gym would be unable to explain a
     * total that is a cent off the price list.
     */
    private function createShared(Member $member, MembershipPlan $plan, array $options = []): Membership
    {
        $covers = (int) $plan->members_covered;

        $members = $this->packageMembers($member, $plan, $covers);

        $start = isset($options['start_date'])
            ? Carbon::parse($options['start_date'])->startOfDay()
            : today();

        $end = $plan->calculateEndDate($start);

        $prices = $this->splitMoney(round((float) $plan->price, 2), $covers);
        $discounts = $this->splitMoney(
            round((float) ($options['discount'] ?? $plan->default_discount), 2),
            $covers,
        );

        $registrationFee = round((float) ($options['registration_fee'] ?? $plan->registration_fee), 2);

        $created = $this->numbers->withRetry(fn () => DB::transaction(function () use (
            $members, $plan, $options, $start, $end, $prices, $discounts, $registrationFee
        ) {
            $memberships = [];

            foreach ($members as $i => $each) {
                $memberships[] = Membership::create([
                    'branch_id' => $each->branch_id,
                    'member_id' => $each->id,
                    'membership_plan_id' => $plan->id,
                    'reference' => $this->numbers->membershipReference(),
                    'plan_name' => $plan->name,
                    'start_date' => $start,
                    'end_date' => $end,
                    'grace_days' => $plan->grace_days,
                    'price' => $prices[$i],
                    'discount' => $discounts[$i],
                    'registration_fee' => $registrationFee,
                    'final_amount' => $this->finalAmount($prices[$i], $discounts[$i], $registrationFee),
                    'paid_amount' => 0,
                    'payment_status' => PaymentStatus::UNPAID,
                    'status' => MembershipStatus::PENDING,
                    'notes' => $options['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);
            }

            /*
             * Link them to each other once they all have ids. Written as a
             * ring rather than a pair so that a plan covering three or more
             * still joins up: each points at the next, the last at the first.
             */
            foreach ($memberships as $i => $each) {
                $each->forceFill([
                    'partner_membership_id' => $memberships[($i + 1) % count($memberships)]->getKey(),
                ])->save();

                $this->invoices->forMembership($each);

                if ($options['activate'] ?? false) {
                    $this->activate($each);
                }
            }

            foreach ($members as $each) {
                $this->refreshMemberState($each->refresh());
            }

            return $memberships;
        }));

        foreach ($members as $each) {
            $this->pushAccessToReaders($each->refresh());
        }

        // The one belonging to the member who was asked for, not whichever
        // was created first - the caller is showing this to that member.
        return collect($created)
            ->first(fn (Membership $m) => (int) $m->member_id === (int) $member->getKey())
            ->refresh();
    }

    /**
     * Who a package covers, starting from the member it is being sold to.
     *
     * @return array<int, Member>
     */
    private function packageMembers(Member $member, MembershipPlan $plan, int $covers): array
    {
        $members = [$member];

        $partner = $member->partner;

        if ($partner !== null) {
            $members[] = $partner;
        }

        if (count($members) !== $covers) {
            /*
             * Refused rather than quietly sold to one person at half price.
             * That would leave the gym having taken 10,000 for a 20,000
             * package with nothing recording the shortfall, and it is the
             * kind of error nobody finds until the member is standing at the
             * desk arguing about what they were charged.
             */
            throw new \RuntimeException(sprintf(
                '%s covers %d members and %s has %s. Link the partner on the member\'s profile first.',
                $plan->name,
                $covers,
                $member->full_name,
                $partner === null ? 'no partner linked' : 'a different number linked',
            ));
        }

        foreach ($members as $each) {
            if ((int) $each->branch_id !== (int) $member->branch_id) {
                throw new \RuntimeException(
                    'A shared package cannot span two branches: the members belong to different ones.',
                );
            }
        }

        return $members;
    }

    /**
     * Divide an amount of money into whole cents that add back to it exactly.
     *
     * @return array<int, float>
     */
    private function splitMoney(float $total, int $parts): array
    {
        $cents = (int) round($total * 100);
        $each = intdiv($cents, $parts);
        $remainder = $cents - ($each * $parts);

        $shares = [];

        for ($i = 0; $i < $parts; $i++) {
            // The odd cents go to the earliest shares, one each, so the
            // difference between any two members is never more than a cent.
            $shares[] = ($each + ($i < $remainder ? 1 : 0)) / 100;
        }

        return $shares;
    }

    /**
     * SRS 6 - Renew an existing membership.
     *
     * The new term continues from the old expiry date rather than from today,
     * so a member who renews a week early keeps the days they already paid
     * for. Once the old term is far enough past (renew_chain_grace_days) that
     * continuity is a fiction, the new term simply starts today.
     */
    public function renew(Membership $previous, ?MembershipPlan $plan = null, array $options = []): Membership
    {
        $plan = $plan ?? $previous->plan;

        if ($plan === null) {
            throw new \RuntimeException('Cannot renew: the original plan no longer exists. Choose a plan explicitly.');
        }

        $membership = $this->numbers->withRetry(fn () => DB::transaction(function () use ($previous, $plan, $options) {
            $member = $previous->member;
            $start = $this->renewalStartDate($previous, $options['start_date'] ?? null);

            $discount = round((float) ($options['discount'] ?? $plan->default_discount), 2);
            // A renewal never re-charges the joining fee unless asked to.
            $registrationFee = round((float) ($options['registration_fee'] ?? 0), 2);
            $price = round((float) $plan->price, 2);

            $membership = Membership::create([
                'branch_id' => $member->branch_id,
                'member_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'renewed_from_id' => $previous->id,
                'reference' => $this->numbers->membershipReference(),
                'plan_name' => $plan->name,
                'start_date' => $start,
                'end_date' => $plan->calculateEndDate($start),
                'grace_days' => $plan->grace_days,
                'price' => $price,
                'discount' => $discount,
                'registration_fee' => $registrationFee,
                'final_amount' => $this->finalAmount($price, $discount, $registrationFee),
                'paid_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID,
                'status' => MembershipStatus::PENDING,
                'notes' => $options['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->invoices->forMembership($membership);

            // The superseded term is closed out only once the new one starts,
            // so a member renewing early keeps access in the meantime.
            if ($previous->status === MembershipStatus::ACTIVE && $start->lessThanOrEqualTo(today())) {
                $previous->forceFill(['status' => MembershipStatus::EXPIRED])->save();
            }

            if ($options['activate'] ?? false) {
                $this->activate($membership);
            }

            $this->refreshMemberState($member->refresh());

            return $membership->refresh();
        }));

        // The member of the term being renewed: `$member` inside the closure
        // above is the closure's own, and is not in scope out here.
        $this->pushAccessToReaders($previous->member);

        return $membership;
    }

    /**
     * Where a renewal term begins.
     *
     * Continuing from an expiry date means starting the day *after* it: the
     * old term's end_date is itself a day of access, so reusing it would sell
     * the member a day they already have.
     */
    public function renewalStartDate(Membership $previous, ?string $explicit = null): CarbonInterface
    {
        if ($explicit !== null) {
            return Carbon::parse($explicit)->startOfDay();
        }

        if (! config('gms.membership.renew_from_expiry', true)) {
            return today();
        }

        $dayAfterPrevious = $previous->end_date->copy()->addDay()->startOfDay();

        if ($dayAfterPrevious->greaterThan(today())) {
            return $dayAfterPrevious;
        }

        // Lapsed, but recently enough that the member reads it as continuous.
        $graceDays = (int) config('gms.membership.renew_chain_grace_days', 30);

        if ($dayAfterPrevious->greaterThanOrEqualTo(today()->subDays($graceDays))) {
            return $dayAfterPrevious;
        }

        return today();
    }

    /**
     * SRS 6 - Move a member onto a different plan part-way through a term.
     *
     * Not a renewal. A renewal begins where the current term ends and leaves
     * it alone; an upgrade replaces a term that is still running, carries
     * everything the member paid for it onto the new one, and closes it.
     *
     * The whole of what was paid moves across, not the unused share of it.
     * That is a commercial decision, not an arithmetic one: it is the "take a
     * month, and it comes off the annual price" offer, and it is the only
     * version reception can explain without a calculator. A member who used
     * 28 of their 30 days keeps the full credit.
     *
     * An upgrade to something cheaper than what has been paid is allowed and
     * leaves the new term overpaid; the difference shows as the membership's
     * `credit_amount` for reception to refund. Refusing it outright would
     * block the legitimate case of correcting a term sold on the wrong plan.
     *
     * @param  array{start_date?:string|null, discount?:float|null, registration_fee?:float|null, notes?:string|null, activate?:bool}  $options
     */
    public function upgrade(Membership $current, MembershipPlan $plan, array $options = []): Membership
    {
        if ($current->status === MembershipStatus::CANCELLED) {
            throw new \RuntimeException('A cancelled membership cannot be upgraded. Sell a new one instead.');
        }

        $member = $current->member;

        if ($member === null) {
            throw new \RuntimeException('Cannot upgrade: the membership has no member.');
        }

        $membership = $this->numbers->withRetry(fn () => DB::transaction(function () use ($current, $plan, $options, $member) {
            $start = isset($options['start_date'])
                ? Carbon::parse($options['start_date'])->startOfDay()
                : today();

            $discount = round((float) ($options['discount'] ?? $plan->default_discount), 2);
            // Like a renewal, an upgrade does not re-charge the joining fee:
            // the member already joined.
            $registrationFee = round((float) ($options['registration_fee'] ?? 0), 2);
            $price = round((float) $plan->price, 2);

            $upgraded = Membership::create([
                'branch_id' => $member->branch_id,
                'member_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'upgraded_from_id' => $current->id,
                'reference' => $this->numbers->membershipReference(),
                'plan_name' => $plan->name,
                'start_date' => $start,
                'end_date' => $plan->calculateEndDate($start),
                'grace_days' => $plan->grace_days,
                'price' => $price,
                'discount' => $discount,
                'registration_fee' => $registrationFee,
                'final_amount' => $this->finalAmount($price, $discount, $registrationFee),
                'paid_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID,
                'status' => MembershipStatus::PENDING,
                'notes' => $options['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->invoices->forMembership($upgraded);

            /*
             * Close the old term before the money moves.
             *
             * Settling the transfer recomputes the member's cached pointer,
             * and while both terms are still open the superseded one can win
             * that comparison and leave the member pointed at a term they
             * have just upgraded away from.
             */
            $current->forceFill([
                'status' => MembershipStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => sprintf('Upgraded to %s (%s).', $plan->name, $upgraded->reference),
            ])->save();

            $credit = round((float) $current->payments()->completed()->sum('amount'), 2);

            if ($credit > 0) {
                /*
                 * Inside the transaction on purpose: an upgrade that created
                 * the new term and then failed to move the money would leave
                 * the member paying twice for the same period, and nothing in
                 * the interface would show that it had happened.
                 *
                 * Resolved from the container rather than injected, because
                 * PaymentService already takes this class in its constructor
                 * and asking for it back is a cycle the container cannot
                 * build. By the time this line runs both objects exist.
                 */
                app(PaymentService::class)->transferCredit(
                    $current,
                    $upgraded,
                    $credit,
                    sprintf('Upgrade from %s to %s: %s carried over.', $current->plan_name, $plan->name, number_format($credit, 2)),
                );
            }

            if (($options['activate'] ?? false) && $upgraded->refresh()->status === MembershipStatus::PENDING) {
                $this->activate($upgraded);
            }

            $this->refreshMemberState($member->refresh());

            return $upgraded->refresh();
        }));

        $this->pushAccessToReaders($member->refresh());

        return $membership;
    }

    /**
     * What an upgrade would cost, without committing to it.
     *
     * Reception is asked "so what do I pay today?" before anything else, and
     * answering it by performing the upgrade and undoing it is not an option.
     *
     * @return array<string, mixed>
     */
    public function upgradePreview(Membership $current, MembershipPlan $plan, array $options = []): array
    {
        $start = isset($options['start_date'])
            ? Carbon::parse($options['start_date'])->startOfDay()
            : today();

        $discount = array_key_exists('discount', $options) && $options['discount'] !== null
            ? round((float) $options['discount'], 2)
            : round((float) $plan->default_discount, 2);

        $registrationFee = round((float) ($options['registration_fee'] ?? 0), 2);
        $price = round((float) $plan->price, 2);
        $finalAmount = $this->finalAmount($price, $discount, $registrationFee);
        $credit = round((float) $current->payments()->completed()->sum('amount'), 2);

        return [
            'plan' => ['id' => $plan->id, 'name' => $plan->name, 'duration_label' => $plan->duration_label],
            'start_date' => $start->toDateString(),
            'end_date' => $plan->calculateEndDate($start)->toDateString(),
            'price' => $price,
            'discount' => $discount,
            'registration_fee' => $registrationFee,
            'final_amount' => $finalAmount,
            // What the member already paid on the term being replaced, all of
            // which comes off the new one.
            'credit_from_current' => $credit,
            'amount_due' => round(max(0, $finalAmount - $credit), 2),
            // Non-zero when the term they are leaving cost more than the one
            // they are moving to: owed back, not carried forward.
            'refund_due' => round(max(0, $credit - $finalAmount), 2),
            'replaces' => [
                'id' => $current->id,
                'reference' => $current->reference,
                'plan_name' => $current->plan_name,
                'end_date' => $current->end_date->toDateString(),
                'days_remaining' => $current->days_remaining,
            ],
        ];
    }

    /**
     * SRS 17 - Change the discount on a term, including one already paid for.
     *
     * The discount set at the counter is not always the one that ends up
     * being given: a manager approves something after the fact, or a price
     * was keyed wrongly and the member has already handed over the money.
     *
     * Only the price moves. The ledger is not touched, because nothing about
     * what the member actually handed over has changed — so a term that was
     * paid in full becomes overpaid, and the difference surfaces as
     * `credit_amount` for reception to refund or leave sitting against the
     * membership. Quietly writing a refund row here would decide that
     * question on the gym's behalf.
     */
    public function applyDiscount(Membership $membership, float $discount, ?string $reason = null): Membership
    {
        if ($membership->status === MembershipStatus::CANCELLED) {
            throw new \RuntimeException('A cancelled membership cannot be re-priced. Refund it instead.');
        }

        $discount = round($discount, 2);
        $price = round((float) $membership->price, 2);

        if ($discount < 0) {
            throw new \InvalidArgumentException('A discount cannot be negative.');
        }

        if ($discount > $price) {
            throw new \InvalidArgumentException(sprintf(
                'A discount of %s is more than the %s this term costs.',
                number_format($discount, 2),
                number_format($price, 2),
            ));
        }

        DB::transaction(function () use ($membership, $discount, $reason, $price) {
            $was = round((float) $membership->discount, 2);

            $membership->forceFill([
                'discount' => $discount,
                'final_amount' => $this->finalAmount($price, $discount, (float) $membership->registration_fee),
                // Written into the term's own notes rather than left only in
                // the audit log, because this is the line reception reads
                // when the member asks why the price on their receipt and the
                // price on their record disagree.
                'notes' => $this->appendNote($membership->notes, sprintf(
                    'Discount changed from %s to %s%s.',
                    number_format($was, 2),
                    number_format($discount, 2),
                    $reason ? ' — '.$reason : '',
                )),
            ])->save();

            // Re-derived from the ledger, never adjusted in place: the new
            // total may have turned a PARTIAL term into a PAID one.
            $paid = round((float) $membership->payments()->completed()->sum('amount'), 2);

            $membership->forceFill([
                'paid_amount' => $paid,
                'payment_status' => PaymentStatus::fromAmounts($paid, (float) $membership->final_amount),
            ])->save();

            $this->invoices->syncMembershipPricing($membership);
            $this->refreshMemberState($membership->member);
        });

        $this->pushAccessToReaders($membership->member);

        return $membership->refresh();
    }

    /** Append a dated line to a free-text notes field. */
    private function appendNote(?string $notes, string $line): string
    {
        $stamp = sprintf('[%s] %s', now()->format('d M Y H:i'), $line);

        return trim(trim((string) $notes)."\n".$stamp);
    }

    /**
     * Move a term's start and end dates.
     *
     * The dates are otherwise set once, when the term is created, from the
     * plan's duration - and nothing could put them right afterwards. That is
     * fine until an upgrade starts a month out and cancels the term that was
     * covering the member until then, or reception picks the wrong start date
     * on a Monday morning. Both leave somebody paid-up and locked out, with
     * no way to fix it short of editing the database by hand.
     *
     * This does not touch the price. A term that costs what it costs for a
     * month still costs that when the month moves; charging differently for
     * the same product because it was entered wrongly is a separate decision,
     * and `applyDiscount` is where it belongs.
     *
     * @param  string  $start  Y-m-d, first day of access
     * @param  string  $end    Y-m-d, last day before the grace period
     */
    public function changePeriod(Membership $membership, string $start, string $end, ?string $reason = null): Membership
    {
        if ($membership->status === MembershipStatus::CANCELLED) {
            throw new \RuntimeException(
                sprintf('%s is cancelled. Its dates are a record of what happened, not a plan.', $membership->reference),
            );
        }

        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->startOfDay();

        if ($to->lessThan($from)) {
            throw new \InvalidArgumentException('A membership cannot end before it starts.');
        }

        /*
         * No two live terms may cover the same day.
         *
         * This is the rule whose absence produced the mess this method was
         * written for: a member held a pending renewal and an upgraded term
         * that both ran 09 Dec - 08 Jan, and their profile showed whichever
         * of the two sorted first - the unpaid one. Nothing was wrong with
         * the money; the member simply looked unpaid and was refused entry.
         *
         * Grace days count on both sides, because a term that still admits
         * the member through its grace period is still a term that admits
         * them, and two of those overlapping is the same ambiguity.
         */
        $clash = $membership->member->memberships()
            ->whereKeyNot($membership->getKey())
            ->whereNotIn('status', [MembershipStatus::CANCELLED, MembershipStatus::EXPIRED])
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereRaw('DATE_ADD(end_date, INTERVAL grace_days DAY) >= ?', [$from->toDateString()])
            ->first();

        if ($clash !== null) {
            throw new \RuntimeException(sprintf(
                'Those dates overlap %s (%s to %s), which is %s. Cancel it first, or pick dates outside it.',
                $clash->reference,
                $clash->start_date->format('d M Y'),
                $clash->end_date->format('d M Y'),
                strtolower($clash->status->value),
            ));
        }

        $was = sprintf('%s to %s', $membership->start_date->format('d M Y'), $membership->end_date->format('d M Y'));

        DB::transaction(function () use ($membership, $from, $to, $reason, $was) {
            $membership->forceFill([
                'start_date' => $from,
                'end_date' => $to,
                'notes' => $this->appendNote(
                    $membership->notes,
                    sprintf(
                        'Period changed from %s to %s to %s.%s',
                        $was,
                        $from->format('d M Y'),
                        $to->format('d M Y'),
                        $reason ? ' '.$reason : '',
                    ),
                ),
            ])->save();

            /*
             * A paid term whose start date has now arrived should admit the
             * member. Without this it keeps the PENDING it was given while it
             * was still in the future, and the one thing the person asked for
             * - the door opening - does not happen.
             */
            if ($membership->status === MembershipStatus::PENDING
                && $membership->payment_status === PaymentStatus::PAID
                && ! $from->isAfter(today())) {
                $membership->forceFill([
                    'status' => MembershipStatus::ACTIVE,
                    'activated_at' => $membership->activated_at ?? now(),
                ])->save();
            }

            $this->refreshMemberState($membership->member);
        });

        $this->pushAccessToReaders($membership->member->refresh());

        return $membership->refresh();
    }

    /** SRS 32 step 6 - Activate a membership so it admits the member. */
    public function activate(Membership $membership): Membership
    {
        if ($membership->status === MembershipStatus::CANCELLED) {
            throw new \RuntimeException('A cancelled membership cannot be activated.');
        }

        DB::transaction(function () use ($membership) {
            $membership->forceFill([
                'status' => MembershipStatus::ACTIVE,
                'activated_at' => $membership->activated_at ?? now(),
            ])->save();

            $this->refreshMemberState($membership->member);
        });

        $this->pushAccessToReaders($membership->member);

        return $membership->refresh();
    }

    public function suspend(Membership $membership, ?string $reason = null): Membership
    {
        DB::transaction(function () use ($membership, $reason) {
            $membership->forceFill([
                'status' => MembershipStatus::SUSPENDED,
                'notes' => trim((string) $membership->notes."\n".($reason ? "Suspended: {$reason}" : '')) ?: null,
            ])->save();

            $this->refreshMemberState($membership->member);
        });

        $this->pushAccessToReaders($membership->member);

        return $membership->refresh();
    }

    public function cancel(Membership $membership, ?string $reason = null): Membership
    {
        DB::transaction(function () use ($membership, $reason) {
            $membership->forceFill([
                'status' => MembershipStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();

            $this->refreshMemberState($membership->member);
        });

        $this->pushAccessToReaders($membership->member);

        return $membership->refresh();
    }

    /**
     * Recompute the member's cached membership state.
     *
     * `current_membership_id` and `membership_expires_on` exist so the
     * fingerprint path can validate entry with one indexed read instead of
     * sorting the member's whole history at the turnstile. They are a cache,
     * and this is the single place allowed to write it.
     */
    public function refreshMemberState(Member $member): void
    {
        $today = today()->toDateString();

        // The term that admits them *today* wins.
        //
        // Picking the furthest-out term instead would break the common case of
        // renewing early: the member would be pointed at next month's unpaid
        // renewal and refused at the door, despite holding a paid term that is
        // still running. Grace days count, so the comparison is against
        // end_date + grace_days rather than end_date.
        $active = $member->memberships()
            ->where('status', MembershipStatus::ACTIVE)
            ->whereDate('start_date', '<=', $today)
            ->whereRaw('DATE_ADD(end_date, INTERVAL grace_days DAY) >= ?', [$today])
            ->orderByDesc('end_date')
            ->first();

        // Nothing covers today: fall back to the soonest term still to come,
        // so the profile shows what they have bought rather than nothing.
        $upcoming = $active ?? $member->memberships()
            ->whereIn('status', [MembershipStatus::ACTIVE, MembershipStatus::PENDING])
            ->orderBy('start_date')
            ->first();

        /*
         * Nothing live at all: show the most recent term so the profile still
         * says when they lapsed.
         *
         * Cancelled terms are excluded. They are not a date the member can
         * rely on, and upgrades make that reachable routinely: moving from an
         * annual to a monthly package cancels a term that still has the
         * furthest-out end_date, and without this the member's profile would
         * go on advertising an expiry from a package they no longer hold.
         */
        $latest = $member->memberships()
            ->where('status', '!=', MembershipStatus::CANCELLED)
            ->orderByDesc('end_date')
            ->first();

        $status = $member->status;

        // Never overwrite a deliberate administrative decision. Blacklisting
        // someone must not be undone by the nightly job noticing they renewed.
        if (! in_array($status, [MemberStatus::BLACKLISTED, MemberStatus::SUSPENDED], true)) {
            $status = match (true) {
                $active !== null => MemberStatus::ACTIVE,
                $latest === null => MemberStatus::INACTIVE,
                $latest->is_expired => MemberStatus::EXPIRED,
                default => MemberStatus::INACTIVE,
            };
        }

        $member->forceFill([
            'current_membership_id' => $active?->id ?? $upcoming?->id ?? $latest?->id,
            // The date the member actually loses access, which is the end of
            // the term they are on now - not of a renewal they have not
            // started yet.
            'membership_expires_on' => ($active ?? $latest)?->end_date,
            'status' => $status,
        ])->save();

    }

    /**
     * Tell the readers who may now come in.
     *
     * Called by each public method *after* its transaction has returned, not
     * from inside `refreshMemberState`. Two reasons, and the second is the
     * one that matters:
     *
     *  - A reader on the end of a slow network must never be holding a
     *    database transaction open while somebody is paying at the counter.
     *  - Deferring it to `DB::afterCommit` would put it past the point where
     *    anything can observe it, including a test - and a hook that silently
     *    never runs is worse than not having one.
     *
     * Failure is swallowed deliberately. An unreachable reader is not a
     * reason to fail a payment that has already been taken, and the nightly
     * sweep picks up whatever did not land. Nothing is sent at all unless the
     * decision actually changed, so the ordinary save touches no hardware.
     */
    private function pushAccessToReaders(Member $member): void
    {
        try {
            app(AccessControlService::class)->syncMember($member->refresh());
        } catch (\Throwable $e) {
            Log::warning('Could not push access to the readers after a membership change.', [
                'member_id' => $member->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * SRS 6 - Nightly sweep that expires terms whose grace period has run out.
     *
     * @return int number of memberships expired
     */
    public function expireLapsed(): int
    {
        $count = 0;

        Membership::query()
            ->lapsed()
            ->with('member')
            ->chunkById(200, function ($memberships) use (&$count) {
                foreach ($memberships as $membership) {
                    DB::transaction(function () use ($membership, &$count) {
                        $membership->forceFill(['status' => MembershipStatus::EXPIRED])->save();

                        if ($membership->member) {
                            $this->refreshMemberState($membership->member);
                        }

                        $count++;
                    });
                }
            });

        return $count;
    }

    private function finalAmount(float $price, float $discount, float $registrationFee): float
    {
        // Guard against a discount larger than the price producing a negative
        // invoice that the payment ledger would then have to explain.
        return round(max(0, $price - $discount) + $registrationFee, 2);
    }
}
