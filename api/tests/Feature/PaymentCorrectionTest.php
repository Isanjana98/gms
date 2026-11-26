<?php

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Payment;
use App\Services\MembershipService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** SRS 17 - Putting right what the desk keyed wrongly. */
class PaymentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    /* -------------------------------------------------------------- amend */

    #[Test]
    public function the_method_and_date_can_be_corrected_without_touching_the_money(): void
    {
        // Keying a card payment as cash is the commonest mistake at a desk,
        // and refunding to fix a word would fill the ledger with noise.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000,
            'membership_id' => $membership->id,
            'method' => 'CASH',
        ]);

        $payment = app(PaymentService::class)->amend($payment, [
            'method' => 'CARD',
            'paid_at' => '2026-11-20 10:30:00',
            'reference' => 'AUTH-9931',
        ]);

        $this->assertSame('CARD', $payment->method->value);
        $this->assertSame('2026-11-20', $payment->paid_at->toDateString());
        $this->assertSame('AUTH-9931', $payment->reference);

        // Still one row, still the same money, membership untouched.
        $this->assertSame(5000.0, (float) $payment->amount);
        $this->assertSame(1, Payment::count());
        $this->assertSame(5000.0, (float) $membership->refresh()->paid_amount);
    }

    #[Test]
    public function amending_leaves_the_old_and_new_values_in_the_audit_log(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan());
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id, 'method' => 'CASH',
        ]);

        app(PaymentService::class)->amend($payment, ['method' => 'CARD']);

        $audit = \App\Models\AuditLog::query()
            ->where('auditable_type', Payment::class)
            ->where('auditable_id', $payment->id)
            ->where('event', 'updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit, 'Amending a payment must be audited.');
        $this->assertSame('CASH', data_get($audit->old_values, 'method'));
        $this->assertSame('CARD', data_get($audit->new_values, 'method'));
    }

    #[Test]
    public function a_reference_can_be_cleared_not_merely_replaced(): void
    {
        // A reference typed onto the wrong row has to be removable.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan());
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id, 'reference' => 'WRONG',
        ]);

        $payment = app(PaymentService::class)->amend($payment, ['reference' => null]);

        $this->assertNull($payment->reference);
    }

    /* ------------------------------------------------------ correct amount */

    #[Test]
    public function a_mis_keyed_amount_voids_the_receipt_and_reissues_it(): void
    {
        // 5000 keyed for a 500 payment. The member holds a receipt saying
        // 5000, so the ledger has to show that it was cancelled and what
        // replaced it — not that the gym refunded 4500 it never had.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $wrong = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id, 'method' => 'CARD',
        ]);

        $result = app(PaymentService::class)->correctAmount($wrong, 500, 'Keyed an extra zero');

        $this->assertSame('VOID', $result['voided']->status);
        $this->assertSame(500.0, (float) $result['replacement']->amount);
        // The replacement inherits the original's method and date.
        $this->assertSame('CARD', $result['replacement']->method->value);
        $this->assertSame(
            $wrong->paid_at->toDateTimeString(),
            $result['replacement']->paid_at->toDateTimeString(),
        );

        // The membership now reflects 500, not 5000 and not 5500.
        $membership->refresh();
        $this->assertSame(500.0, (float) $membership->paid_amount);
        $this->assertSame(PaymentStatus::PARTIAL, $membership->payment_status);
    }

    #[Test]
    public function a_correction_is_not_recorded_as_a_refund(): void
    {
        /*
         * The difference matters to whoever reads the day's takings: a refund
         * says money was handed back, when all that happened is that it was
         * never taken.
         */
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $wrong = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id,
        ]);

        app(PaymentService::class)->correctAmount($wrong, 500);

        $this->assertSame(0, Payment::where('payment_type', PaymentType::REFUND)->count());

        $today = today()->toDateString();
        $revenue = app(ReportService::class)->revenue($today, $today);

        $this->assertSame(500.0, $revenue['gross']);
        $this->assertSame(0.0, $revenue['refunds']);
        $this->assertSame(500.0, $revenue['net']);
    }

    /* --------------------------------------------------------------- void */

    #[Test]
    public function a_voided_payment_stops_counting_but_stays_on_the_record(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payments = app(PaymentService::class);

        $real = $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);
        $duplicate = $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);

        $this->assertSame(10000.0, (float) $membership->refresh()->paid_amount);

        $duplicate = $payments->void($duplicate, 'Entered twice');

        $this->assertSame('VOID', $duplicate->status);
        // Deleting would leave a gap in the receipt numbers that nobody can
        // account for, which is the shape a covered-up theft leaves.
        $this->assertNotNull(Payment::find($duplicate->id));
        $this->assertStringContainsString('Entered twice', (string) $duplicate->notes);

        $this->assertSame(5000.0, (float) $membership->refresh()->paid_amount);
        $this->assertSame(5000.0, (float) $real->refresh()->amount);
    }

    #[Test]
    public function voiding_does_not_shut_a_member_out(): void
    {
        // The member is through the door and training. Turning the reader off
        // because the desk fixed its own typo is not this method's decision.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id,
        ]);

        $this->assertSame(MembershipStatus::ACTIVE, $membership->refresh()->status);

        app(PaymentService::class)->void($payment, 'Recorded against the wrong screen');

        $membership->refresh();
        $this->assertSame(MembershipStatus::ACTIVE, $membership->status);
        // But the balance is back for reception to chase.
        $this->assertSame(5000.0, $membership->balance);
        $this->assertSame(PaymentStatus::UNPAID, $membership->payment_status);
    }

    #[Test]
    public function a_voided_payment_is_left_out_of_revenue(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payments = app(PaymentService::class);

        $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);
        $duplicate = $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);
        $payments->void($duplicate, 'Duplicate');

        $today = today()->toDateString();
        $revenue = app(ReportService::class)->revenue($today, $today);

        $this->assertSame(5000.0, $revenue['gross']);
        $this->assertSame(5000.0, $revenue['net']);
    }

    #[Test]
    public function voiding_a_refund_gives_the_original_its_money_back(): void
    {
        // Otherwise the original sits there marked REFUNDED, refusing to be
        // refunded again for money it still holds.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payments = app(PaymentService::class);

        $payment = $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);
        $refund = $payments->refund($payment, null, 'Asked to cancel');

        $this->assertSame('REFUNDED', $payment->refresh()->status);
        $this->assertSame(0.0, (float) $membership->refresh()->paid_amount);

        $payments->void($refund, 'Member changed their mind; no money left the till');

        $this->assertSame('COMPLETED', $payment->refresh()->status);
        $this->assertSame(5000.0, (float) $membership->refresh()->paid_amount);
    }

    #[Test]
    public function a_payment_with_refunds_against_it_cannot_be_voided(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payments = app(PaymentService::class);

        $payment = $payments->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);
        $payments->refund($payment, 2000);

        $this->expectException(\InvalidArgumentException::class);

        $payments->void($payment, 'Mistake');
    }

    #[Test]
    public function half_of_an_upgrade_credit_transfer_cannot_be_voided(): void
    {
        // Voiding one side on its own would leave the money in neither term.
        $member = $this->member();
        $first = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $first->id]);

        app(MembershipService::class)->upgrade(
            $first->refresh(),
            $this->plan(['price' => 50000, 'duration_value' => 12]),
        );

        $transfer = Payment::where('payment_type', PaymentType::CREDIT_TRANSFER)->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);

        app(PaymentService::class)->void($transfer, 'Mistake');
    }

    /* ----------------------------------------------------------- reassign */

    #[Test]
    public function a_payment_can_be_moved_to_another_members_membership(): void
    {
        // Money taken but credited to the wrong person's account.
        $alice = $this->member(['full_name' => 'Alice']);
        $bob = $this->member(['full_name' => 'Bob']);
        $memberships = app(MembershipService::class);

        $hers = $memberships->create($alice, $this->plan(['price' => 5000]));
        $his = $memberships->create($bob, $this->plan(['price' => 5000]));

        $payment = app(PaymentService::class)->record($alice, [
            'amount' => 5000, 'membership_id' => $hers->id,
        ]);

        $this->assertSame(5000.0, (float) $hers->refresh()->paid_amount);

        app(PaymentService::class)->reassign($payment, $bob, $his);

        // Both ends re-derived: the term the money left is short by it, and
        // nothing else would ever have noticed.
        $this->assertSame(0.0, (float) $hers->refresh()->paid_amount);
        $this->assertSame(PaymentStatus::UNPAID, $hers->refresh()->payment_status);
        $this->assertSame(5000.0, (float) $his->refresh()->paid_amount);
        $this->assertSame(PaymentStatus::PAID, $his->refresh()->payment_status);
        $this->assertSame($bob->id, $payment->refresh()->member_id);
    }

    #[Test]
    public function the_invoice_follows_the_membership_on_a_reassign(): void
    {
        // Keeping the old one would settle a document belonging to somebody
        // else.
        $member = $this->member();
        $memberships = app(MembershipService::class);
        $first = $memberships->create($member, $this->plan(['price' => 5000]));
        $second = $memberships->create($member, $this->plan(['price' => 7000]));

        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $first->id,
        ]);

        app(PaymentService::class)->reassign($payment, $member, $second);

        $this->assertSame($second->invoices()->value('id'), $payment->refresh()->invoice_id);
        $this->assertSame(0.0, (float) $first->invoices()->first()->refresh()->paid_amount);
        $this->assertSame(5000.0, (float) $second->invoices()->first()->refresh()->paid_amount);
    }

    #[Test]
    public function a_payment_cannot_be_moved_to_a_membership_of_another_member(): void
    {
        $alice = $this->member(['full_name' => 'Alice']);
        $bob = $this->member(['full_name' => 'Bob']);
        $memberships = app(MembershipService::class);

        $hers = $memberships->create($alice, $this->plan());
        $his = $memberships->create($bob, $this->plan());

        $payment = app(PaymentService::class)->record($alice, [
            'amount' => 5000, 'membership_id' => $hers->id,
        ]);

        $this->expectException(\InvalidArgumentException::class);

        // Bob's membership, but Alice named as the member.
        app(PaymentService::class)->reassign($payment, $alice, $his);
    }

    /* --------------------------------------------------------- endpoints */

    #[Test]
    public function the_front_desk_cannot_rewrite_a_receipt(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id, 'method' => 'CASH',
        ]);

        $desk = $this->userWithRole(Permissions::ROLE_RECEPTIONIST);

        $this->actingAs($desk)->patchJson("/api/payments/{$payment->id}", ['method' => 'CARD'])->assertForbidden();
        $this->actingAs($desk)->postJson("/api/payments/{$payment->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($desk)->postJson("/api/payments/{$payment->id}/correct-amount", ['amount' => 1])->assertForbidden();
        $this->actingAs($desk)->postJson("/api/payments/{$payment->id}/reassign", ['member_id' => $member->id])->assertForbidden();

        $payment->refresh();
        $this->assertSame('CASH', $payment->method->value);
        $this->assertSame('COMPLETED', $payment->status);
    }

    #[Test]
    public function voiding_through_the_api_requires_a_reason(): void
    {
        // A voided receipt is one the gym asserts never happened, and that
        // assertion needs a name against it.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id,
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/payments/{$payment->id}/void", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');
    }

    #[Test]
    public function the_amount_cannot_be_overwritten_through_the_edit_endpoint(): void
    {
        /*
         * An editable amount on a receipt the member is already holding is
         * the single easiest way to steal from a gym. It has to go through
         * correct-amount, which voids and reissues.
         */
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id,
        ]);

        $this->actingAs($this->admin())
            ->patchJson("/api/payments/{$payment->id}", ['amount' => 1, 'method' => 'CARD'])
            ->assertOk();

        $payment->refresh();

        $this->assertSame(5000.0, (float) $payment->amount);
        $this->assertSame('CARD', $payment->method->value);
    }

    #[Test]
    public function the_correct_amount_endpoint_names_both_receipts(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $payment = app(PaymentService::class)->record($member, [
            'amount' => 5000, 'membership_id' => $membership->id,
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/payments/{$payment->id}/correct-amount", ['amount' => 500])
            ->assertCreated()
            ->assertJsonPath('data.amount', 500)
            ->assertJsonPath('voided.status', 'VOID');
    }
}
