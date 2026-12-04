<?php

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\MembershipService;
use App\Services\PaymentService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SRS 6 / 17 - Upgrading a running term, and discounting one already paid for.
 */
class MembershipUpgradeTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------ upgrade */

    #[Test]
    public function an_upgrade_carries_the_whole_of_what_was_paid_onto_the_new_term(): void
    {
        // The offer this exists for: take a month, and the month comes off
        // the annual price however much of it you used.
        $member = $this->member();
        $monthly = $this->plan(['name' => 'Monthly', 'price' => 5000]);
        $annual = $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]);

        $first = app(MembershipService::class)->create($member, $monthly);
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $upgraded = app(MembershipService::class)->upgrade($first->refresh(), $annual);

        $this->assertSame(5000.0, (float) $upgraded->paid_amount);
        $this->assertSame(50000.0, (float) $upgraded->final_amount);
        $this->assertSame(45000.0, $upgraded->balance);
        $this->assertSame($first->id, $upgraded->upgraded_from_id);
        // Not a renewal: the two must stay tellable apart in reporting.
        $this->assertNull($upgraded->renewed_from_id);
    }

    #[Test]
    public function the_whole_credit_moves_even_when_the_term_is_nearly_used_up(): void
    {
        // 28 days of 30 used, and the member still gets all 5000 back. This
        // is the commercial decision the feature was asked for, so it is
        // pinned rather than left to be rediscovered.
        $member = $this->member();
        $monthly = $this->plan(['price' => 5000]);
        $annual = $this->plan(['price' => 50000, 'duration_value' => 12]);

        $first = app(MembershipService::class)->create($member, $monthly, [
            'start_date' => today()->subDays(28)->toDateString(),
        ]);
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $upgraded = app(MembershipService::class)->upgrade($first->refresh(), $annual);

        $this->assertSame(5000.0, (float) $upgraded->paid_amount);
    }

    #[Test]
    public function the_replaced_term_is_closed_and_says_what_replaced_it(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $upgraded = app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]),
        );

        $first->refresh();

        $this->assertSame(MembershipStatus::CANCELLED, $first->status);
        $this->assertNotNull($first->cancelled_at);
        $this->assertStringContainsString($upgraded->reference, (string) $first->cancellation_reason);
        // The money left with it.
        $this->assertSame(0.0, (float) $first->paid_amount);
        $this->assertSame(PaymentStatus::UNPAID, $first->payment_status);
    }

    #[Test]
    public function the_credit_is_a_matched_pair_of_ledger_rows_that_nets_to_nothing(): void
    {
        // Re-pointing the original payment would rewrite the receipt the
        // member is holding, so the money moves as two new rows instead.
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $original = app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $upgraded = app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['price' => 50000, 'duration_value' => 12]),
        );

        $transfers = Payment::where('payment_type', PaymentType::CREDIT_TRANSFER)->get();

        $this->assertCount(2, $transfers);
        $this->assertSame(0.0, round((float) $transfers->sum('amount'), 2));
        $this->assertSame(-5000.0, (float) $transfers->firstWhere('membership_id', $first->id)->amount);
        $this->assertSame(5000.0, (float) $transfers->firstWhere('membership_id', $upgraded->id)->amount);

        // The original receipt is untouched and still attached to the term
        // that was actually sold.
        $original->refresh();
        $this->assertSame(5000.0, (float) $original->amount);
        $this->assertSame($first->id, $original->membership_id);
        $this->assertSame('COMPLETED', $original->status);
    }

    #[Test]
    public function a_credit_transfer_is_not_counted_as_revenue(): void
    {
        /*
         * The pair nets to zero, so a naive total survives it - but the
         * gross/refunds split does not: without the exclusion the gym would
         * appear to have taken an extra 5000 and refunded an extra 5000 on a
         * day when it did neither.
         */
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['price' => 50000, 'duration_value' => 12]),
        );

        $today = today()->toDateString();
        $revenue = app(ReportService::class)->revenue($today, $today);

        $this->assertSame(5000.0, $revenue['gross']);
        $this->assertSame(0.0, $revenue['refunds']);
        $this->assertSame(5000.0, $revenue['net']);
    }

    #[Test]
    public function an_upgrade_the_credit_covers_in_full_activates_immediately(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 9000]));
        app(PaymentService::class)->record($member, ['amount' => 9000, 'membership_id' => $first->id]);

        // Cheaper than what has been paid, so nothing is left owing.
        $upgraded = app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['name' => 'Quarterly', 'price' => 7000, 'duration_value' => 3]),
        );

        $this->assertSame(MembershipStatus::ACTIVE, $upgraded->status);
        $this->assertSame(PaymentStatus::PAID, $upgraded->payment_status);
        // 2000 more than the new term costs: owed back, and surfaced rather
        // than hidden in a negative balance.
        $this->assertSame(2000.0, $upgraded->credit_amount);
        $this->assertSame($upgraded->id, $member->refresh()->current_membership_id);
    }

    #[Test]
    public function an_unpaid_term_upgrades_with_no_credit_and_no_ledger_rows(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $upgraded = app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['price' => 50000, 'duration_value' => 12]),
        );

        $this->assertSame(0.0, (float) $upgraded->paid_amount);
        $this->assertSame(PaymentStatus::UNPAID, $upgraded->payment_status);
        $this->assertSame(0, Payment::where('payment_type', PaymentType::CREDIT_TRANSFER)->count());
    }

    #[Test]
    public function a_cancelled_term_cannot_be_upgraded(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan());
        app(MembershipService::class)->cancel($first, 'Member left');

        $this->expectException(\RuntimeException::class);

        app(MembershipService::class)->upgrade($first->refresh(), $this->plan(['price' => 50000]));
    }

    #[Test]
    public function credit_cannot_be_moved_between_two_different_members(): void
    {
        // A mistyped membership id would otherwise take one member's money
        // and put it against somebody else's term.
        $alice = $this->member(['full_name' => 'Alice']);
        $bob = $this->member(['full_name' => 'Bob']);

        $hers = app(MembershipService::class)->create($alice, $this->plan(['price' => 5000]));
        $his = app(MembershipService::class)->create($bob, $this->plan(['price' => 5000]));

        app(PaymentService::class)->record($alice, ['amount' => 5000, 'membership_id' => $hers->id]);

        $this->expectException(\InvalidArgumentException::class);

        app(PaymentService::class)->transferCredit($hers->refresh(), $his, 5000);
    }

    #[Test]
    public function more_credit_than_a_term_holds_cannot_be_transferred(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $second = app(MembershipService::class)->create($member, $this->plan(['price' => 50000]));

        app(PaymentService::class)->record($member, ['amount' => 2000, 'membership_id' => $first->id]);

        $this->expectException(\InvalidArgumentException::class);

        app(PaymentService::class)->transferCredit($first->refresh(), $second, 2500);
    }

    #[Test]
    public function the_upgrade_preview_quotes_the_amount_due_without_committing(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $annual = $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]);
        $preview = app(MembershipService::class)->upgradePreview($first->refresh(), $annual);

        $this->assertSame(5000.0, $preview['credit_from_current']);
        $this->assertSame(45000.0, $preview['amount_due']);
        $this->assertSame(0.0, $preview['refund_due']);

        // Nothing moved. The term is ACTIVE rather than PENDING because
        // paying it in full activates it — the point here is that previewing
        // neither closed it nor created the replacement.
        $this->assertSame(MembershipStatus::ACTIVE, $first->refresh()->status);
        $this->assertNull($first->cancelled_at);
        $this->assertSame(1, Membership::where('member_id', $member->id)->count());
    }

    #[Test]
    public function the_upgrade_endpoint_reports_what_was_carried_across(): void
    {
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        $annual = $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]);

        $response = $this->actingAs($this->admin())
            ->postJson("/api/memberships/{$first->id}/upgrade", ['membership_plan_id' => $annual->id]);

        // 5000 and not 5000.0: a whole float is encoded without its fraction
        // in JSON, and assertJsonPath compares strictly.
        $response->assertCreated()
            ->assertJsonPath('data.paid_amount', 5000)
            ->assertJsonPath('data.upgraded_from_id', $first->id)
            ->assertJsonPath('replaced.credit_transferred', 5000)
            ->assertJsonPath('replaced.status', 'CANCELLED');
    }

    /* ----------------------------------------------------------- discount */

    #[Test]
    public function discounting_a_paid_term_leaves_the_overpayment_as_credit(): void
    {
        // The ledger is not touched: what the member handed over has not
        // changed, only what they owed.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);

        $membership = app(MembershipService::class)->applyDiscount($membership->refresh(), 1500, 'Manager approved');

        $this->assertSame(1500.0, (float) $membership->discount);
        $this->assertSame(3500.0, (float) $membership->final_amount);
        $this->assertSame(5000.0, (float) $membership->paid_amount);
        $this->assertSame(1500.0, $membership->credit_amount);
        $this->assertSame(PaymentStatus::PAID, $membership->payment_status);
        $this->assertStringContainsString('Manager approved', (string) $membership->notes);
    }

    #[Test]
    public function discounting_an_unpaid_term_simply_lowers_what_is_owed(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $membership = app(MembershipService::class)->applyDiscount($membership, 1000);

        $this->assertSame(4000.0, (float) $membership->final_amount);
        $this->assertSame(4000.0, $membership->balance);
        $this->assertSame(0.0, $membership->credit_amount);
        $this->assertSame(PaymentStatus::UNPAID, $membership->payment_status);
    }

    #[Test]
    public function a_discount_that_covers_the_remainder_settles_and_activates_the_term(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 3000, 'membership_id' => $membership->id]);

        $this->assertSame(PaymentStatus::PARTIAL, $membership->refresh()->payment_status);

        $membership = app(MembershipService::class)->applyDiscount($membership, 2000);

        $this->assertSame(3000.0, (float) $membership->final_amount);
        $this->assertSame(PaymentStatus::PAID, $membership->payment_status);
    }

    #[Test]
    public function the_invoice_follows_the_new_price(): void
    {
        // An invoice whose total disagrees with the membership it bills is a
        // bug nobody notices until an accountant does.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        app(MembershipService::class)->applyDiscount($membership, 1200);

        $invoice = $membership->invoices()->first()->refresh();

        $this->assertSame(5000.0, (float) $invoice->sub_total);
        $this->assertSame(1200.0, (float) $invoice->discount);
        $this->assertSame(3800.0, (float) $invoice->total);
    }

    #[Test]
    public function a_registration_fee_is_left_alone_when_the_term_is_discounted(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create(
            $member,
            $this->plan(['price' => 5000, 'registration_fee' => 1000]),
        );

        $membership = app(MembershipService::class)->applyDiscount($membership, 2000);

        // 5000 - 2000 discount, plus the joining fee still owed in full.
        $this->assertSame(4000.0, (float) $membership->final_amount);

        $invoice = $membership->invoices()->first()->refresh();
        $this->assertSame(6000.0, (float) $invoice->sub_total);
        $this->assertSame(2000.0, (float) $invoice->discount);
        $this->assertSame(4000.0, (float) $invoice->total);
    }

    #[Test]
    public function a_discount_larger_than_the_price_is_refused(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $this->expectException(\InvalidArgumentException::class);

        app(MembershipService::class)->applyDiscount($membership, 6000);
    }

    #[Test]
    public function the_discount_endpoint_is_closed_to_the_front_desk(): void
    {
        /*
         * Discounting a paid membership to zero and pocketing the difference
         * is the obvious way to steal from a gym, so this sits with the
         * refund permission rather than the membership ones.
         */
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $this->actingAs($this->userWithRole(\App\Support\Permissions::ROLE_RECEPTIONIST))
            ->postJson("/api/memberships/{$membership->id}/discount", ['discount' => 5000])
            ->assertForbidden();

        $this->assertSame(0.0, (float) $membership->refresh()->discount);
    }

    #[Test]
    public function the_discount_endpoint_names_the_overpayment(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);

        $this->actingAs($this->admin())
            ->postJson("/api/memberships/{$membership->id}/discount", [
                'discount' => 1500,
                'reason' => 'Promotion',
            ])
            ->assertOk()
            ->assertJsonPath('data.credit_amount', 1500)
            ->assertJsonPath('data.final_amount', 3500);
    }

    #[Test]
    public function a_credit_transfer_cannot_be_refunded(): void
    {
        /*
         * The hole this closes: an upgraded member's money appears twice in
         * the ledger - once as the receipt they were handed, and once as the
         * transfer carrying it onto the new term. Both were refundable, both
         * defensibly so on their own, and refunding each in turn pays back
         * double what was ever collected while leaving the books balanced,
         * because the transfer pair nets to nothing.
         */
        $member = $this->member();
        $monthly = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $monthly->id]);

        $annual = $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]);
        app(MembershipService::class)->upgrade($monthly->refresh(), $annual);

        $transfers = Payment::where('payment_type', PaymentType::CREDIT_TRANSFER)->get();
        $this->assertCount(2, $transfers, 'the upgrade should write a matched pair');

        foreach ($transfers as $transfer) {
            try {
                app(PaymentService::class)->refund($transfer, 100);
                $this->fail("Receipt {$transfer->receipt_number} was refundable and should not have been.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('credit transfer', $e->getMessage());
            }
        }

        // The original receipt is still refundable: that is where the money
        // actually came in, and it is the one reception should reach for.
        $original = Payment::where('payment_type', PaymentType::MEMBERSHIP)->firstOrFail();
        $refund = app(PaymentService::class)->refund($original, 5000, 'Member left');

        $this->assertSame(-5000.0, (float) $refund->amount);
    }

    #[Test]
    public function a_credit_transfer_cannot_be_voided(): void
    {
        // Voiding one half of the pair would leave the money in neither term.
        $member = $this->member();
        $monthly = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $monthly->id]);

        $annual = $this->plan(['name' => 'Annual', 'price' => 50000, 'duration_value' => 12]);
        app(MembershipService::class)->upgrade($monthly->refresh(), $annual);

        $transfer = Payment::where('payment_type', PaymentType::CREDIT_TRANSFER)->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);

        app(PaymentService::class)->void($transfer, 'Testing');
    }
}
