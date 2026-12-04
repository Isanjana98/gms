<?php

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Services\MembershipService;
use App\Services\PaymentService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Moving a term's start and end dates.
 *
 * Written after a member was left paid-up and locked out: an upgrade started
 * a month ahead and cancelled the term covering them until then, and nothing
 * in the application could move either date.
 */
class MembershipPeriodTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_administrator_can_move_a_terms_dates(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $this->actingAs($this->admin())
            ->postJson("/api/memberships/{$membership->id}/period", [
                'start_date' => today()->toDateString(),
                'end_date' => today()->addDays(29)->toDateString(),
                'reason' => 'Entered with next month by mistake',
            ])
            ->assertOk();

        $membership->refresh();

        $this->assertSame(today()->toDateString(), $membership->start_date->toDateString());
        $this->assertSame(today()->addDays(29)->toDateString(), $membership->end_date->toDateString());

        // The change says what it was, so the next person to read the record
        // can see that the dates were moved rather than mistyped at creation.
        $this->assertStringContainsString('Period changed from', (string) $membership->notes);
        $this->assertStringContainsString('Entered with next month by mistake', (string) $membership->notes);
    }

    #[Test]
    public function a_paid_term_starts_admitting_the_member_once_its_start_date_arrives(): void
    {
        /*
         * The point of the whole feature.
         *
         * Paying in full marks the term ACTIVE immediately, whatever its
         * dates - but refreshMemberState only admits a member whose term has
         * actually started, so a future-dated one leaves them paid up and
         * outside. Moving the start date to today is what opens the door, and
         * the assertion that matters is on the member, not the term.
         */
        $member = $this->member();
        $plan = $this->plan(['price' => 5000]);

        $membership = app(MembershipService::class)->create($member, $plan, [
            'start_date' => today()->addDays(14)->toDateString(),
        ]);

        app(PaymentService::class)->record($member, ['amount' => 5000, 'membership_id' => $membership->id]);

        $this->assertNotSame('ACTIVE', $member->refresh()->status->value, 'a term that has not started must not admit anybody');

        app(MembershipService::class)->changePeriod(
            $membership,
            today()->toDateString(),
            today()->addDays(29)->toDateString(),
        );

        $this->assertSame(MembershipStatus::ACTIVE, $membership->refresh()->status);
        $this->assertSame($membership->id, $member->refresh()->current_membership_id);
        $this->assertSame('ACTIVE', $member->status->value);
    }

    #[Test]
    public function an_unpaid_term_moved_into_the_present_does_not_start_admitting_anybody(): void
    {
        // Moving a date must not become a way of letting somebody in free.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]), [
            'start_date' => today()->addDays(14)->toDateString(),
        ]);

        app(MembershipService::class)->changePeriod(
            $membership,
            today()->toDateString(),
            today()->addDays(29)->toDateString(),
        );

        $this->assertSame(MembershipStatus::PENDING, $membership->refresh()->status);
    }

    #[Test]
    public function dates_that_overlap_another_live_term_are_refused(): void
    {
        /*
         * The rule whose absence caused the original fault: two live terms
         * covering the same day, and the profile showing whichever sorted
         * first - which was the unpaid one.
         */
        $member = $this->member();
        $plan = $this->plan(['price' => 5000]);

        app(MembershipService::class)->create($member, $plan, [
            'start_date' => today()->toDateString(),
        ]);

        $second = app(MembershipService::class)->create($member, $plan, [
            'start_date' => today()->addMonths(6)->toDateString(),
        ]);

        $this->expectException(\RuntimeException::class);

        app(MembershipService::class)->changePeriod(
            $second,
            today()->toDateString(),
            today()->addDays(29)->toDateString(),
        );
    }

    #[Test]
    public function the_overlap_check_ignores_the_term_being_moved(): void
    {
        // Otherwise every term would clash with itself and nothing could move.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        app(MembershipService::class)->changePeriod(
            $membership,
            $membership->start_date->copy()->addDay()->toDateString(),
            $membership->end_date->copy()->addDay()->toDateString(),
        );

        $this->assertTrue(true, 'moving a term by one day must not clash with itself');
    }

    #[Test]
    public function a_cancelled_term_cannot_be_moved(): void
    {
        // Its dates are a record of what happened, not a plan.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        app(MembershipService::class)->cancel($membership, 'Left the gym');

        $this->expectException(\RuntimeException::class);

        app(MembershipService::class)->changePeriod(
            $membership->refresh(),
            today()->toDateString(),
            today()->addDays(29)->toDateString(),
        );
    }

    #[Test]
    public function a_term_cannot_end_before_it_starts(): void
    {
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $this->expectException(\InvalidArgumentException::class);

        app(MembershipService::class)->changePeriod(
            $membership,
            today()->addDays(10)->toDateString(),
            today()->toDateString(),
        );
    }

    #[Test]
    public function reception_cannot_move_a_terms_dates(): void
    {
        /*
         * Reception holds MEMBERSHIPS_RENEW, which is enough to sell another
         * month. Extending one for nothing is a different act, and the second
         * permission is what separates them.
         */
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));
        $original = $membership->end_date->toDateString();

        $this->actingAs($this->userWithRole(Permissions::ROLE_RECEPTIONIST))
            ->postJson("/api/memberships/{$membership->id}/period", [
                'start_date' => today()->toDateString(),
                'end_date' => today()->addYear()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertSame($original, $membership->refresh()->end_date->toDateString());
    }

    #[Test]
    public function an_accountant_cannot_move_a_terms_dates_either(): void
    {
        // They hold PAYMENTS_REFUND but no membership permissions at all.
        $member = $this->member();
        $membership = app(MembershipService::class)->create($member, $this->plan(['price' => 5000]));

        $this->actingAs($this->userWithRole(Permissions::ROLE_ACCOUNTANT))
            ->postJson("/api/memberships/{$membership->id}/period", [
                'start_date' => today()->toDateString(),
                'end_date' => today()->addDays(29)->toDateString(),
            ])
            ->assertForbidden();
    }

    #[Test]
    public function the_endpoint_explains_an_overlap_rather_than_failing_silently(): void
    {
        $member = $this->member();
        $plan = $this->plan(['price' => 5000]);

        $running = app(MembershipService::class)->create($member, $plan, [
            'start_date' => today()->toDateString(),
        ]);

        $later = app(MembershipService::class)->create($member, $plan, [
            'start_date' => today()->addMonths(6)->toDateString(),
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/memberships/{$later->id}/period", [
                'start_date' => today()->toDateString(),
                'end_date' => today()->addDays(29)->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($message) => str_contains($message, $running->reference));
    }
}
