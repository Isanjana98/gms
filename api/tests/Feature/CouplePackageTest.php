<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\MembershipService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SRS 6 - Packages that cover more than one member.
 *
 * A couple package is one sale at one price. Before `members_covered` it was
 * an ordinary plan with a couple's name on it, so selling a 20,000 package to
 * two people put 20,000 against each of them and 40,000 in the books.
 */
class CouplePackageTest extends TestCase
{
    use RefreshDatabase;

    /** Two members linked as partners, as the member screen links them. */
    private function couple(): array
    {
        $one = $this->member(['full_name' => 'Hasini']);
        $two = $this->member(['full_name' => 'Malsha']);

        $one->forceFill(['partner_member_id' => $two->id])->save();
        $two->forceFill(['partner_member_id' => $one->id])->save();

        return [$one->refresh(), $two->refresh()];
    }

    private function couplePlan(array $attributes = []): \App\Models\MembershipPlan
    {
        return $this->plan(array_merge([
            'name' => 'Couple 3 Months',
            'price' => 20000,
            'duration_value' => 3,
            'members_covered' => 2,
        ], $attributes));
    }

    #[Test]
    public function a_couple_package_is_split_evenly_between_the_two_members(): void
    {
        [$one, $two] = $this->couple();

        $membership = app(MembershipService::class)->create($one, $this->couplePlan());

        $both = Membership::whereIn('member_id', [$one->id, $two->id])->get();

        $this->assertCount(2, $both, 'one term each');
        $this->assertSame(10000.0, (float) $membership->price);
        $this->assertSame(10000.0, (float) $membership->final_amount);

        // The point of the whole change: the package is worth what the price
        // list says, not twice it.
        $this->assertSame(20000.0, round($both->sum(fn ($m) => (float) $m->price), 2));
    }

    #[Test]
    public function both_members_get_the_same_three_months(): void
    {
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan(), [
            'start_date' => '2026-12-02',
        ]);

        $terms = Membership::whereIn('member_id', [$one->id, $two->id])->get();

        foreach ($terms as $term) {
            $this->assertSame('2026-12-02', $term->start_date->toDateString());
            $this->assertSame('2027-03-01', $term->end_date->toDateString());
        }
    }

    #[Test]
    public function the_two_terms_point_at_each_other(): void
    {
        // Without the link nothing can find the other half later - to renew
        // it, to refund it, or to explain a report.
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        $this->assertSame($theirs->id, $mine->partner_membership_id);
        $this->assertSame($mine->id, $theirs->partner_membership_id);
    }

    #[Test]
    public function each_member_gets_their_own_invoice_for_their_own_half(): void
    {
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan());

        foreach ([$one, $two] as $member) {
            $membership = Membership::where('member_id', $member->id)->firstOrFail();
            $invoice = $membership->invoices()->firstOrFail();

            $this->assertSame(10000.0, (float) $invoice->total, "{$member->full_name}'s invoice");
        }
    }

    #[Test]
    public function paying_one_half_settles_only_that_half(): void
    {
        /*
         * The behaviour the requirement is really asking for: two individual
         * payment records. One partner paying must not mark the other as paid,
         * or the gym has no way to chase the half it is still owed.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(PaymentService::class)->record($one, ['amount' => 10000, 'membership_id' => $mine->id]);

        $this->assertSame(10000.0, (float) $mine->refresh()->paid_amount);
        $this->assertSame('PAID', $mine->payment_status->value);

        $this->assertSame(0.0, (float) $theirs->refresh()->paid_amount);
        $this->assertSame('UNPAID', $theirs->payment_status->value);
    }

    #[Test]
    public function an_odd_amount_still_adds_back_to_the_package_price(): void
    {
        // 15,000.01 cannot divide evenly. Rounding each half on its own would
        // lose or invent a cent and leave a total nobody can explain.
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan(['price' => 15000.01]));

        $total = Membership::whereIn('member_id', [$one->id, $two->id])
            ->get()
            ->sum(fn ($m) => (float) $m->price);

        $this->assertSame(15000.01, round($total, 2));
    }

    #[Test]
    public function a_package_discount_is_divided_the_same_way(): void
    {
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan(), ['discount' => 2000]);

        $terms = Membership::whereIn('member_id', [$one->id, $two->id])->get();

        foreach ($terms as $term) {
            $this->assertSame(1000.0, (float) $term->discount);
            $this->assertSame(9000.0, (float) $term->final_amount);
        }
    }

    #[Test]
    public function a_couple_package_cannot_be_sold_to_somebody_with_no_partner(): void
    {
        /*
         * Refused rather than sold at half price to one person. The quiet
         * version leaves the gym 10,000 short with nothing recording it.
         */
        $alone = $this->member(['full_name' => 'Nobody']);

        $this->expectException(\RuntimeException::class);

        app(MembershipService::class)->create($alone, $this->couplePlan());
    }

    #[Test]
    public function the_endpoint_explains_the_missing_partner_rather_than_failing(): void
    {
        $alone = $this->member(['full_name' => 'Nobody']);
        $plan = $this->couplePlan();

        $this->actingAs($this->admin())
            ->postJson('/api/memberships', [
                'member_id' => $alone->id,
                'membership_plan_id' => $plan->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Link the partner'));

        $this->assertSame(0, Membership::where('member_id', $alone->id)->count());
    }

    #[Test]
    public function an_ordinary_plan_is_untouched_by_any_of_this(): void
    {
        // members_covered defaults to 1, so every existing plan keeps the
        // behaviour it has today even for a member who has a partner linked.
        [$one, $two] = $this->couple();

        $membership = app(MembershipService::class)->create($one, $this->plan(['price' => 5000]));

        $this->assertSame(5000.0, (float) $membership->price);
        $this->assertNull($membership->partner_membership_id);
        $this->assertSame(0, Membership::where('member_id', $two->id)->count());
    }

    #[Test]
    public function a_joining_fee_is_charged_per_person_not_split(): void
    {
        /*
         * Deliberate, and the one part of the sale that is not divided: a
         * joining fee is what it costs to enrol a person, and a couple is two
         * people. A couple plan that should carry none sets the plan's fee to
         * zero.
         */
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan(['registration_fee' => 500]));

        foreach ([$one, $two] as $member) {
            $membership = Membership::where('member_id', $member->id)->firstOrFail();

            $this->assertSame(500.0, (float) $membership->registration_fee);
            $this->assertSame(10500.0, (float) $membership->final_amount);
        }
    }

    #[Test]
    public function both_members_are_admitted_once_the_package_is_activated(): void
    {
        [$one, $two] = $this->couple();

        app(MembershipService::class)->create($one, $this->couplePlan(), ['activate' => true]);

        foreach ([$one, $two] as $member) {
            $this->assertSame(
                'ACTIVE',
                Membership::where('member_id', $member->id)->firstOrFail()->status->value,
                "{$member->full_name} should be admitted",
            );
            $this->assertSame('ACTIVE', $member->refresh()->status->value);
        }
    }

    #[Test]
    public function a_shared_package_cannot_span_two_branches(): void
    {
        $one = $this->member(['full_name' => 'Here']);
        $other = Member::create([
            'branch_id' => \App\Models\Branch::create([
                'name' => 'Second branch', 'code' => 'SECOND', 'is_active' => true,
            ])->id,
            'membership_number' => 'GM-OTHER-0001',
            'full_name' => 'Elsewhere',
            'join_date' => today(),
            'status' => 'ACTIVE',
        ]);

        $one->forceFill(['partner_member_id' => $other->id])->save();

        $this->expectException(\RuntimeException::class);

        app(MembershipService::class)->create($one->refresh(), $this->couplePlan());
    }

    #[Test]
    public function one_payment_for_the_whole_package_settles_both_halves(): void
    {
        /*
         * What actually happens at the counter: a couple pays once. Without
         * this the whole 20,000 landed on whichever of them was on screen,
         * showing them overpaid by 10,000 while their partner stayed UNPAID
         * and PENDING - refused at the door by a system already paid in full
         * for them.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(PaymentService::class)->record($one, ['amount' => 20000, 'membership_id' => $mine->id]);

        foreach ([$mine, $theirs] as $term) {
            $term->refresh();
            $this->assertSame(10000.0, (float) $term->paid_amount, "{$term->reference} paid");
            $this->assertSame(0.0, (float) $term->balance, "{$term->reference} balance");
            $this->assertSame('PAID', $term->payment_status->value);
            $this->assertSame('ACTIVE', $term->status->value);
        }
    }

    #[Test]
    public function the_two_rows_add_up_to_the_one_amount_that_crossed_the_counter(): void
    {
        // The ledger must not claim the gym took 30,000 for a 20,000 package.
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());

        app(PaymentService::class)->record($one, ['amount' => 20000, 'membership_id' => $mine->id]);

        $total = Payment::whereIn('member_id', [$one->id, $two->id])
            ->where('status', 'COMPLETED')
            ->sum('amount');

        $this->assertSame(20000.0, round((float) $total, 2));
        $this->assertSame(2, Payment::whereIn('member_id', [$one->id, $two->id])->count());
    }

    #[Test]
    public function each_half_still_gets_its_own_receipt(): void
    {
        // "Individual payment records" is the requirement; one receipt that
        // silently settles somebody else's invoice cannot be unwound later.
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());

        app(PaymentService::class)->record($one, ['amount' => 20000, 'membership_id' => $mine->id]);

        $hers = Payment::where('member_id', $one->id)->firstOrFail();
        $his = Payment::where('member_id', $two->id)->firstOrFail();

        $this->assertNotSame($hers->receipt_number, $his->receipt_number);
        $this->assertSame(10000.0, (float) $hers->amount);
        $this->assertSame(10000.0, (float) $his->amount);
        $this->assertStringContainsString($hers->receipt_number, (string) $his->notes);
    }

    #[Test]
    public function paying_only_one_share_leaves_the_partner_owing_theirs(): void
    {
        // The spill is of overflow only. Half the package is still half.
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(PaymentService::class)->record($one, ['amount' => 10000, 'membership_id' => $mine->id]);

        $this->assertSame('PAID', $mine->refresh()->payment_status->value);
        $this->assertSame('UNPAID', $theirs->refresh()->payment_status->value);
        $this->assertSame(1, Payment::whereIn('member_id', [$one->id, $two->id])->count());
    }

    #[Test]
    public function money_over_the_whole_package_stays_an_overpayment(): void
    {
        /*
         * 25,000 for a 20,000 package is 5,000 the gym owes back, not 5,000
         * to push onto a partner who owes nothing.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(PaymentService::class)->record($one, ['amount' => 25000, 'membership_id' => $mine->id]);

        $this->assertSame(-5000.0, (float) $mine->refresh()->balance, 'the surplus stays where it was paid');
        $this->assertSame(0.0, (float) $theirs->refresh()->balance);
        $this->assertSame(10000.0, (float) $theirs->paid_amount);
    }

    #[Test]
    public function nothing_spills_onto_a_cancelled_partner_term(): void
    {
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(MembershipService::class)->cancel($theirs, 'Left the gym');

        app(PaymentService::class)->record($one, ['amount' => 20000, 'membership_id' => $mine->id]);

        $this->assertSame(0.0, (float) $theirs->refresh()->paid_amount);
        $this->assertSame(-10000.0, (float) $mine->refresh()->balance);
    }

    #[Test]
    public function an_ordinary_membership_never_spills_anywhere(): void
    {
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->plan(['price' => 5000]));

        app(PaymentService::class)->record($one, ['amount' => 9000, 'membership_id' => $mine->id]);

        $this->assertSame(-4000.0, (float) $mine->refresh()->balance);
        $this->assertSame(0, Payment::where('member_id', $two->id)->count());
    }

    #[Test]
    public function each_members_record_names_the_price_of_the_whole_package(): void
    {
        /*
         * Reception looks at one member at a time. If that screen only ever
         * says 10,000, the 20,000 the couple hands over looks like an
         * overpayment and gets taken twice. Both halves therefore publish the
         * package total alongside the share.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());

        foreach ([$one, $two] as $member) {
            $this->actingAs($this->admin())
                ->getJson("/api/members/{$member->id}")
                ->assertOk()
                ->assertJsonPath('data.memberships.0.final_amount', 10000)
                ->assertJsonPath('data.memberships.0.package.total_amount', 20000)
                ->assertJsonPath('data.memberships.0.package.members_covered', 2);
        }

        $this->actingAs($this->admin())
            ->getJson("/api/members/{$one->id}")
            ->assertJsonPath('data.memberships.0.package.partner_name', $two->full_name);

        $this->assertNotNull($mine->refresh()->partner_membership_id);
    }

    #[Test]
    public function an_ordinary_membership_publishes_no_package(): void
    {
        [$one] = $this->couple();

        app(MembershipService::class)->create($one, $this->plan(['price' => 5000]));

        $this->actingAs($this->admin())
            ->getJson("/api/members/{$one->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.memberships.0.package');
    }

    #[Test]
    public function the_payments_report_names_who_actually_handed_the_money_over(): void
    {
        /*
         * Two receipts of 10,000 read, on their own, as two people who each
         * paid their own half. For a couple package that is not what
         * happened: one of them paid 20,000. Anyone reconciling the drawer
         * against this page, or asking who settled a package, has to be able
         * to see that.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());

        app(PaymentService::class)->record($one, ['amount' => 20000, 'membership_id' => $mine->id]);

        $rows = collect($this->actingAs($this->admin())
            ->getJson('/api/payments')
            ->assertOk()
            ->json('data'));

        $origin = $rows->firstWhere('member_id', $one->id);
        $carried = $rows->firstWhere('member_id', $two->id);

        // The row the money was taken on says how much was taken.
        $this->assertSame('origin', $origin['counter']['role']);
        $this->assertSame(20000.0, (float) $origin['counter']['total_taken']);
        $this->assertSame($one->full_name, $origin['counter']['paid_by_name']);
        $this->assertSame($two->full_name, $origin['counter']['shares'][0]['member_name']);
        $this->assertSame(10000.0, (float) $origin['counter']['shares'][0]['amount']);

        // The carried row says whose money it was.
        $this->assertSame('carried', $carried['counter']['role']);
        $this->assertSame($one->full_name, $carried['counter']['paid_by_name']);
        $this->assertSame($origin['receipt_number'], $carried['counter']['origin_receipt']);
        $this->assertSame(20000.0, (float) $carried['counter']['total_taken']);

        // And the column still sums to what the gym actually took, once.
        $this->assertSame(20000.0, round((float) $rows->sum('amount'), 2));
    }

    #[Test]
    public function an_ordinary_payment_reports_no_counter_handover(): void
    {
        // Null on every payment the system has ever taken until now, so
        // nothing extra appears on a page full of normal receipts.
        [$one] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->plan(['price' => 5000]));

        app(PaymentService::class)->record($one, ['amount' => 5000, 'membership_id' => $mine->id]);

        $this->actingAs($this->admin())
            ->getJson('/api/payments')
            ->assertOk()
            ->assertJsonPath('data.0.counter', null)
            ->assertJsonPath('data.0.settled_from_payment_id', null);
    }

    #[Test]
    public function each_half_paid_separately_reports_no_handover_either(): void
    {
        // Nobody paid for anybody here - two people each paid their own half,
        // and the page should say exactly that and nothing more.
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->couplePlan());
        $theirs = Membership::where('member_id', $two->id)->firstOrFail();

        app(PaymentService::class)->record($one, ['amount' => 10000, 'membership_id' => $mine->id]);
        app(PaymentService::class)->record($two, ['amount' => 10000, 'membership_id' => $theirs->id]);

        $rows = collect($this->actingAs($this->admin())->getJson('/api/payments')->json('data'));

        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($r) => $r['counter'] === null));
        $this->assertSame(20000.0, round((float) $rows->sum('amount'), 2));
    }
}
