<?php

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Models\AuditLog;
use App\Models\BiometricDevice;
use App\Models\BiometricUser;
use App\Models\Member;
use App\Services\Biometric\AccessControlService;
use App\Services\Biometric\DTO\DeviceUser;
use App\Services\Biometric\EnrollmentService;
use App\Services\MembershipService;
use App\Services\PaymentService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeDeviceDriver;
use Tests\TestCase;

/**
 * Changing the id a member is known by, opening the door, and keeping the
 * reader's idea of who may come in matched to the membership.
 *
 * The thing these tests are really guarding is that **nobody loses a
 * fingerprint by accident**. Hikvision stores templates against the employee
 * number and gives no way to move one, so a change that recreates the user on
 * the device silently costs the member another trip to the counter. Which of
 * the two paths runs has to be decided by asking the reader, not by guessing.
 */
class DeviceAccessControlTest extends TestCase
{
    use RefreshDatabase;

    private BiometricDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        FakeDeviceDriver::reset();
        config(['gms.biometric.drivers.fake' => FakeDeviceDriver::class]);

        $this->device = BiometricDevice::create([
            'branch_id' => $this->branch->id,
            'code' => 'FAKE-01',
            'name' => 'Main Door',
            'driver' => 'fake',
            'ip_address' => '192.0.2.10',
            'mode' => 'AUTO',
            'sync_mode' => 'PULL',
            'is_active' => true,
        ]);
    }

    private function activeMember(): Member
    {
        $member = $this->member();
        app(MembershipService::class)->create($member, $this->plan(), ['activate' => true]);

        return $member->refresh();
    }

    /**
     * Let the member's term actually run out.
     *
     * Dating it in the past matters: a renewal continues from the old expiry
     * rather than from today, so a term "expired" while still dated in the
     * future renews into a term that has not started yet - and the member
     * still cannot get in, correctly.
     */
    private function lapse(Member $member): void
    {
        $member->currentMembership->forceFill([
            'status' => MembershipStatus::EXPIRED,
            'start_date' => today()->subDays(40),
            'end_date' => today()->subDays(10),
        ])->save();

        $member->refresh();
    }

    /** Two members linked as partners, as the member screen links them. */
    private function couple(): array
    {
        $one = $this->member(['full_name' => 'Hasini']);
        $two = $this->member(['full_name' => 'Malsha']);

        $one->forceFill(['partner_member_id' => $two->id])->save();
        $two->forceFill(['partner_member_id' => $one->id])->save();

        return [$one->refresh(), $two->refresh()];
    }

    private function mapping(Member $member, string $id, int $fingerprints = 2): BiometricUser
    {
        return BiometricUser::create([
            'member_id' => $member->id,
            'device_id' => $this->device->id,
            'biometric_user_id' => $id,
            'device_user_name' => $member->full_name,
            'enrollment_status' => $fingerprints > 0 ? 'ENROLLED' : 'PENDING',
            'fingerprint_count' => $fingerprints,
            'sync_status' => 'SYNCED',
            'is_active' => true,
            // A reader that is genuinely up to date holds the member's expiry
            // date as well as the flag. Leaving this null would describe a
            // reader that has never been told when the member runs out, which
            // is a different situation and has its own test below.
            'access_valid_until' => $member->currentMembership?->access_until,
            'verified_at' => $fingerprints > 0 ? now() : null,
        ]);
    }

    /* ------------------------------------------------------ changing the id */

    #[Test]
    public function adopting_an_id_the_reader_already_has_keeps_the_fingerprint(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        // The reader was enrolled before this member was in the system, under
        // the number its own screen shows. This is the case worth getting
        // right: nothing on the device needs to move.
        FakeDeviceDriver::$users = [
            new DeviceUser(biometricUserId: '47', name: 'Kasun', fingerprintCount: 3),
        ];

        $result = app(EnrollmentService::class)->changeId($mapping, '47');

        $this->assertFalse($result['reenrol']);
        $this->assertSame('47', $mapping->refresh()->biometric_user_id);
        $this->assertSame(3, $mapping->fingerprint_count);
        $this->assertSame('ENROLLED', $mapping->enrollment_status);

        // Nothing was deleted, so no template was thrown away.
        $this->assertSame([], FakeDeviceDriver::$deleted);
        $this->assertStringContainsString('existing fingerprint still works', $result['message']);
    }

    #[Test]
    public function moving_to_an_id_the_reader_does_not_have_costs_the_fingerprint(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        FakeDeviceDriver::$users = [
            new DeviceUser(biometricUserId: '112', name: 'Kasun', fingerprintCount: 3),
        ];

        $result = app(EnrollmentService::class)->changeId($mapping, '900');

        $this->assertTrue($result['reenrol']);
        $this->assertSame('900', $mapping->refresh()->biometric_user_id);

        // Back to square one, and said so plainly: the member has to present
        // a finger again, and reception needs to know before the member walks
        // out of the building.
        $this->assertSame(0, $mapping->fingerprint_count);
        $this->assertSame('PENDING', $mapping->enrollment_status);
        $this->assertNull($mapping->verified_at);
        $this->assertStringContainsString('enrol their fingerprint again', $result['message']);

        $this->assertContains('900', FakeDeviceDriver::$uploaded);
        $this->assertContains('112', FakeDeviceDriver::$deleted);
    }

    #[Test]
    public function the_new_user_is_created_before_the_old_one_is_removed(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        app(EnrollmentService::class)->changeId($mapping, '900');

        // If the order were the other way round, a device that accepted the
        // delete and rejected the create would leave the member with no way
        // in at all.
        $this->assertSame(['900'], FakeDeviceDriver::$uploaded);
        $this->assertSame(['112'], FakeDeviceDriver::$deleted);
    }

    #[Test]
    public function the_system_can_be_corrected_without_touching_the_reader(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        // The ordinary case, and the only one available when the server
        // cannot reach the reader at all: somebody read 47 off the terminal
        // and is fixing our record to match.
        $result = app(EnrollmentService::class)->changeId($mapping, '47', updateDevice: false);

        $this->assertSame('47', $mapping->refresh()->biometric_user_id);
        $this->assertFalse($result['reenrol']);
        $this->assertSame([], FakeDeviceDriver::$uploaded);
        $this->assertSame([], FakeDeviceDriver::$deleted);
        $this->assertStringContainsString('in the system only', $result['message']);
    }

    #[Test]
    public function an_id_held_by_another_member_is_refused(): void
    {
        $mine = $this->mapping($this->activeMember(), '112');
        $this->mapping($this->activeMember(), '47');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already assigned to another member');

        app(EnrollmentService::class)->changeId($mine, '47');
    }

    #[Test]
    public function an_unmatched_device_user_holding_the_id_is_absorbed(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        // Found on the device during a users sync and matched to nobody. It
        // is the same identity we are adopting, and the unique index will not
        // hold both rows.
        BiometricUser::create([
            'member_id' => null,
            'device_id' => $this->device->id,
            'biometric_user_id' => '47',
            'device_user_name' => 'Unknown 47',
            'enrollment_status' => 'ENROLLED',
            'fingerprint_count' => 1,
            'sync_status' => 'SYNCED',
            'is_active' => true,
        ]);

        FakeDeviceDriver::$users = [
            new DeviceUser(biometricUserId: '47', fingerprintCount: 1),
        ];

        app(EnrollmentService::class)->changeId($mapping, '47');

        $this->assertSame('47', $mapping->refresh()->biometric_user_id);
        $this->assertSame(
            1,
            BiometricUser::withTrashed()->where('device_id', $this->device->id)->where('biometric_user_id', '47')->count(),
        );
    }

    #[Test]
    public function the_id_must_be_digits_because_that_is_what_the_device_shows(): void
    {
        $mapping = $this->mapping($this->activeMember(), '112');

        $this->actingAs($this->admin())
            ->postJson("/api/biometric/users/{$mapping->id}/change-id", [
                'biometric_user_id' => 'ENT-01',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.biometric_user_id.0', 'The ID must be digits only — it is the number the device itself shows.');
    }

    /* ----------------------------------------------------------- the door */

    #[Test]
    public function reception_can_release_the_door(): void
    {
        $this->actingAs($this->userWithRole(Permissions::ROLE_RECEPTIONIST))
            ->postJson("/api/biometric/devices/{$this->device->id}/open-door", [
                'reason' => 'Finger would not read',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Main Door unlocked.');

        $this->assertSame([1], FakeDeviceDriver::$doorsOpened);
    }

    #[Test]
    public function opening_the_door_is_recorded_even_when_the_device_refuses(): void
    {
        FakeDeviceDriver::$throwOnOpenDoor = 'Device is offline.';

        $this->actingAs($this->userWithRole(Permissions::ROLE_RECEPTIONIST))
            ->postJson("/api/biometric/devices/{$this->device->id}/open-door")
            ->assertStatus(422);

        // A refused attempt is exactly the one somebody will want to find
        // later, so the audit entry is written before the attempt rather
        // than after a success.
        $this->assertDatabaseHas('audit_logs', ['event' => 'door_opened']);
    }

    #[Test]
    public function a_trainer_cannot_open_the_door(): void
    {
        $this->actingAs($this->userWithRole(Permissions::ROLE_TRAINER))
            ->postJson("/api/biometric/devices/{$this->device->id}/open-door")
            ->assertForbidden();

        $this->assertSame([], FakeDeviceDriver::$doorsOpened);
    }

    #[Test]
    public function the_audit_entry_names_who_opened_it(): void
    {
        $user = $this->userWithRole(Permissions::ROLE_RECEPTIONIST);

        $this->actingAs($user)
            ->postJson("/api/biometric/devices/{$this->device->id}/open-door", ['reason' => 'Delivery'])
            ->assertOk();

        $entry = AuditLog::where('event', 'door_opened')->firstOrFail();

        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('Delivery', $entry->new_values['reason']);
    }

    /* ------------------------------------------------- membership expiry */

    #[Test]
    public function a_lapsed_membership_stops_the_reader_admitting_them(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        $this->lapse($member);

        $changed = app(AccessControlService::class)->syncMember($member->refresh());

        $this->assertSame(1, $changed);
        $this->assertFalse($mapping->refresh()->access_enabled);

        // Disabled, not deleted. The fingerprint must survive, or every
        // renewal becomes a fresh enrolment and a queue at the desk.
        $this->assertSame([], FakeDeviceDriver::$deleted);
        $this->assertSame(['id' => '112', 'enabled' => false], FakeDeviceDriver::$upsertedWith[0]);
    }

    #[Test]
    public function renewing_lets_them_back_in_without_re_enrolling(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        $this->lapse($member);
        $membership = $member->currentMembership;
        app(AccessControlService::class)->syncMember($member->refresh());

        $this->assertFalse($mapping->refresh()->access_enabled);

        FakeDeviceDriver::$upsertedWith = [];

        // Activated, because that is what taking the money does. A renewal
        // sitting unpaid must not open the door - see the test below.
        app(MembershipService::class)->renew($membership->refresh(), null, ['activate' => true]);

        $this->assertTrue($mapping->refresh()->access_enabled);

        // Re-enabled, not re-enrolled: no fingerprint was ever removed, so
        // the member walks in on the finger they gave the first time.
        $this->assertSame([], FakeDeviceDriver::$deleted);
        $this->assertSame(['id' => '112', 'enabled' => true], FakeDeviceDriver::$upsertedWith[0]);
    }

    #[Test]
    public function a_renewal_that_has_not_been_paid_for_does_not_open_the_door(): void
    {
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '112');

        $this->lapse($member);
        $membership = $member->currentMembership;
        app(AccessControlService::class)->syncMember($member->refresh());

        // Written up at the desk but not activated: SRS 32 says a term
        // begins at payment, and the door has to agree with that.
        app(MembershipService::class)->renew($membership->refresh());

        $this->assertFalse($mapping->refresh()->access_enabled);
    }

    #[Test]
    public function a_sweep_that_changes_nothing_does_not_touch_the_hardware(): void
    {
        $member = $this->activeMember();
        $this->mapping($member, '112');

        FakeDeviceDriver::$upsertedWith = [];

        $result = app(AccessControlService::class)->syncAll();

        // A nightly run over every member must not rewrite every user record
        // on a small terminal to tell it what it already knows.
        $this->assertSame(1, $result['checked']);
        $this->assertSame(0, $result['changed']);
        $this->assertSame([], FakeDeviceDriver::$upsertedWith);
    }

    #[Test]
    public function an_unreachable_reader_does_not_stop_the_sweep(): void
    {
        $member = $this->activeMember();
        $this->mapping($member, '112');
        $this->lapse($member);

        $other = $this->activeMember();
        $this->mapping($other, '113');
        $this->lapse($other);

        // One reader will not take the write. The sweep has to carry on: the
        // others still need locking down tonight, and this one is retried
        // tomorrow.
        FakeDeviceDriver::$throwOnUpsertFor = '112';

        $result = app(AccessControlService::class)->syncAll();

        $this->assertSame(2, $result['checked']);
        $this->assertSame(1, $result['changed']);
        $this->assertSame(1, $result['failed']);

        // The one that worked is recorded as done; the one that failed is not
        // marked as pushed, so tomorrow's run tries it again.
        $this->assertFalse(BiometricUser::where('biometric_user_id', '113')->sole()->access_enabled);
        $this->assertTrue(BiometricUser::where('biometric_user_id', '112')->sole()->access_enabled);
    }

    #[Test]
    public function a_member_enrolled_while_lapsed_is_created_disabled(): void
    {
        $member = $this->member();

        // No membership at all. Putting them on the reader as admissible
        // would mean the door opens for somebody who has never paid.
        app(EnrollmentService::class)->enroll($member, $this->device);

        $this->assertSame(
            false,
            FakeDeviceDriver::$upsertedWith[0]['enabled'],
        );
    }

    /* --------------------------------------------- the nightly chain */

    #[Test]
    public function the_nightly_pair_of_commands_locks_an_expired_member_out(): void
    {
        /*
         * The two scheduled commands as the server runs them, in order and
         * with nothing in between. This is the whole of SRS item 2: nobody
         * touches anything, the term runs out overnight, and the finger stops
         * working.
         *
         * Ordering is the point. Run the sync first and the membership has
         * not been marked expired yet, so the reader keeps admitting them for
         * another day.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '501');

        // Let the term run out without touching anything else - exactly what
        // the passage of a night does.
        $member->currentMembership->forceFill([
            'start_date' => today()->subDays(40),
            'end_date' => today()->subDays(1),
        ])->save();

        $this->assertTrue($mapping->refresh()->access_enabled, 'admitted before the term ran out');

        $this->artisan('memberships:expire')->assertSuccessful();
        $this->artisan('biometric:sync-access')->assertSuccessful();

        $this->assertSame(
            MembershipStatus::EXPIRED,
            $member->currentMembership()->first()?->status ?? $member->memberships()->latest('id')->first()->status,
        );
        $this->assertFalse($mapping->refresh()->access_enabled, 'the reader was told');
        $this->assertSame(['id' => '501', 'enabled' => false], FakeDeviceDriver::$upsertedWith[0]);
        $this->assertSame([], FakeDeviceDriver::$deleted, 'the fingerprint survives');
    }

    #[Test]
    public function the_sync_alone_locks_them_out_even_if_the_expiry_sweep_never_ran(): void
    {
        /*
         * Belt and braces, and worth having: whether a member may come in is
         * derived from the dates on their term, not from the EXPIRED label.
         * So a night when the expiry sweep fails - or a cron entry that was
         * never added - still does not leave a lapsed member walking in.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '502');

        $member->currentMembership->forceFill([
            'start_date' => today()->subDays(40),
            'end_date' => today()->subDays(1),
        ])->save();

        $this->artisan('biometric:sync-access')->assertSuccessful();

        $this->assertFalse($mapping->refresh()->access_enabled);
    }

    #[Test]
    public function a_grace_period_keeps_the_door_open_until_it_runs_out(): void
    {
        // Expiry is not the same day as lock-out when a plan grants grace
        // days, and the reader has to follow the same rule reception quotes.
        $member = $this->member();
        app(MembershipService::class)->create($member, $this->plan(['grace_days' => 5]), ['activate' => true]);
        $mapping = $this->mapping($member->refresh(), '503');

        $member->currentMembership->forceFill([
            'start_date' => today()->subDays(40),
            'end_date' => today()->subDays(2),
        ])->save();

        // Two days past the end date, three of the five grace days left.
        $this->artisan('biometric:sync-access')->assertSuccessful();
        $this->assertTrue($mapping->refresh()->access_enabled, 'still inside the grace period');

        $member->currentMembership->forceFill(['end_date' => today()->subDays(6)])->save();

        $this->artisan('biometric:sync-access')->assertSuccessful();
        $this->assertFalse($mapping->refresh()->access_enabled, 'grace has run out');
    }

    #[Test]
    public function paying_for_a_couple_package_in_one_go_opens_the_door_for_both(): void
    {
        /*
         * The partner's term is PENDING until the money lands, and a PENDING
         * term does not open the door. One payment covers the package, so
         * both fingers have to start working on it - without reception
         * knowing to go and do anything to the second member.
         */
        [$one, $two] = $this->couple();

        $mine = app(MembershipService::class)->create($one, $this->plan([
            'code' => 'DEVCOUPLE',
            'price' => 20000,
            'members_covered' => 2,
        ]));

        $hers = $this->mapping($one->refresh(), '601');
        $his = $this->mapping($two->refresh(), '602');

        app(AccessControlService::class)->syncMember($one->refresh());
        app(AccessControlService::class)->syncMember($two->refresh());

        $this->assertFalse($hers->refresh()->access_enabled, 'unpaid, so no entry');
        $this->assertFalse($his->refresh()->access_enabled, 'unpaid, so no entry');

        app(PaymentService::class)->record($one, [
            'amount' => 20000,
            'membership_id' => $mine->id,
        ]);

        $this->assertTrue($hers->refresh()->access_enabled, 'the member who paid');
        $this->assertTrue($his->refresh()->access_enabled, 'and the partner they paid for');
    }

    /* ------------------------------- the expiry date on the device itself */

    #[Test]
    public function the_reader_is_told_when_the_member_runs_out(): void
    {
        /*
         * The difference between a reader that is told who may come in and
         * one that knows when they stop being allowed. Only the second keeps
         * a lapsed member out through a network outage, a dead cron entry, or
         * this application being down altogether - which is the whole of SRS
         * item 2 as the gym asked for it.
         */
        $member = $this->member();
        app(MembershipService::class)->create($member, $this->plan(['grace_days' => 0]), ['activate' => true]);
        $member->refresh();

        BiometricUser::create([
            'member_id' => $member->id,
            'device_id' => $this->device->id,
            'biometric_user_id' => '701',
            'enrollment_status' => 'ENROLLED',
            'fingerprint_count' => 2,
            'sync_status' => 'SYNCED',
            'is_active' => true,
            // Never been told a date: every member enrolled before this
            // existed looks like this.
            'access_valid_until' => null,
        ]);

        app(AccessControlService::class)->syncMember($member->refresh());

        $expiry = $member->currentMembership->access_until;

        $this->assertSame(
            $expiry->endOfDay()->format('Y-m-d\TH:i:s'),
            FakeDeviceDriver::$validityPushed[0]['valid_to'],
        );
    }

    #[Test]
    public function the_date_written_is_the_one_reception_quotes(): void
    {
        /*
         * access_until, not end_date: the end date plus the plan's grace
         * days. A device that locked somebody out on their end date while
         * this system still admitted them would be a contradiction nobody
         * could explain to a member standing at the turnstile.
         */
        $member = $this->member();
        app(MembershipService::class)->create($member, $this->plan(['grace_days' => 5]), ['activate' => true]);
        $member->refresh();

        $this->mapping($member, '702');
        $membership = $member->currentMembership;

        $this->assertTrue(
            $membership->access_until->isSameDay($membership->end_date->copy()->addDays(5)),
            'grace days are part of access_until',
        );

        // Move the term so the sweep has something to send.
        $membership->forceFill(['end_date' => $membership->end_date->copy()->addMonth()])->save();

        app(AccessControlService::class)->syncMember($member->refresh());

        $this->assertSame(
            $member->refresh()->currentMembership->access_until->endOfDay()->format('Y-m-d\TH:i:s'),
            FakeDeviceDriver::$validityPushed[0]['valid_to'],
        );
    }

    #[Test]
    public function a_renewal_rewrites_the_date_even_though_nothing_else_changed(): void
    {
        /*
         * The case the flag alone cannot see, and the reason this needs a
         * column of its own. A member renews in good standing: admitted
         * before, admitted after, enabled both times. On the flag alone the
         * sweep finds nothing to do, says nothing to the reader, and the
         * member is refused on their old expiry date by a device nobody told.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '703');

        $before = $mapping->access_valid_until;

        FakeDeviceDriver::$upsertedWith = [];
        FakeDeviceDriver::$validityPushed = [];

        app(MembershipService::class)->renew($member->currentMembership, null, ['activate' => true]);

        $after = $mapping->refresh()->access_valid_until;

        $this->assertTrue($after->greaterThan($before), 'the stored date moved with the renewal');
        $this->assertNotSame([], FakeDeviceDriver::$validityPushed, 'and the reader was actually told');
        $this->assertTrue($mapping->access_enabled, 'still admitted either way - which is the point');
    }

    #[Test]
    public function a_second_sweep_with_the_same_dates_says_nothing(): void
    {
        // The date is now part of what gets compared, so it must not become a
        // reason to rewrite every user record on a small terminal nightly.
        $member = $this->activeMember();
        $this->mapping($member, '704');

        app(AccessControlService::class)->syncMember($member->refresh());

        FakeDeviceDriver::$upsertedWith = [];

        $this->assertSame(0, app(AccessControlService::class)->syncMember($member->refresh()));
        $this->assertSame([], FakeDeviceDriver::$upsertedWith);
    }

    #[Test]
    public function a_member_who_may_not_come_in_is_disabled_rather_than_dated(): void
    {
        /*
         * Two mechanisms saying the same thing is one of them waiting to
         * drift. Where the member is refused outright the flag carries it,
         * and no date is sent.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '705');

        $this->lapse($member);

        app(AccessControlService::class)->syncMember($member->refresh());

        $this->assertFalse($mapping->refresh()->access_enabled);
        $this->assertNull($mapping->access_valid_until);
        $this->assertNull(FakeDeviceDriver::$validityPushed[0]['valid_to']);
    }

    #[Test]
    public function the_date_can_be_turned_off_and_the_flag_carries_expiry_alone(): void
    {
        /*
         * The opposite failure is real and is the gym's call, not ours. With
         * the date on, a renewal that cannot reach the reader refuses a
         * member who has paid. With it off, a reader nobody can reach goes on
         * admitting people whose memberships ran out. Which mistake costs
         * more is a decision for whoever runs the gym, so it is a setting.
         */
        config(['gms.biometric.push_validity_period' => false]);

        $member = $this->member();
        app(MembershipService::class)->create($member, $this->plan(), ['activate' => true]);
        $member->refresh();

        BiometricUser::create([
            'member_id' => $member->id,
            'device_id' => $this->device->id,
            'biometric_user_id' => '706',
            'enrollment_status' => 'ENROLLED',
            'fingerprint_count' => 2,
            'sync_status' => 'SYNCED',
            'is_active' => true,
            'access_valid_until' => null,
        ]);

        // Admitted, no date ever sent, and nothing to say - so the reader is
        // left alone entirely.
        $this->assertSame(0, app(AccessControlService::class)->syncMember($member->refresh()));
        $this->assertSame([], FakeDeviceDriver::$validityPushed);
    }

    #[Test]
    public function renewing_early_extends_the_date_to_the_end_of_the_new_term(): void
    {
        /*
         * The trap in writing a date onto hardware, and the reason this is
         * not simply `currentMembership->access_until`.
         *
         * A member who renews in advance holds two live terms: the one
         * running now and the one that starts when it ends. Send the current
         * term's expiry and the reader locks them out the day the first
         * finishes - paid up, nothing wrong anywhere, and nobody finds out
         * until they are standing at the turnstile, because the device is
         * only talked to when something changes.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '707');

        $current = $member->currentMembership;
        $renewal = app(MembershipService::class)->renew($current->refresh(), null, ['activate' => true]);

        $this->assertTrue(
            $renewal->start_date->greaterThan($current->end_date),
            'the renewal starts after the current term, which is what makes this a trap',
        );

        $this->assertTrue(
            $mapping->refresh()->access_valid_until->isSameDay($renewal->access_until),
            'the reader holds the end of the LAST term, not the one running today',
        );
    }

    #[Test]
    public function a_renewal_nobody_paid_for_does_not_extend_the_date(): void
    {
        // SRS 32: a term begins at payment. A renewal written up at the desk
        // and left unpaid is PENDING, and the reader must not be told the
        // member is good for another three months on the strength of it.
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '708');

        $before = $mapping->access_valid_until;

        app(MembershipService::class)->renew($member->currentMembership);

        $this->assertTrue(
            $mapping->refresh()->access_valid_until->isSameDay($before),
            'unpaid, so nothing moved',
        );
    }

    /* ------------------------------------------ pushing on demand */

    #[Test]
    public function uploading_users_does_not_re_admit_everybody(): void
    {
        /*
         * This was a real hole. "Read users"'s sibling, the user upload path,
         * built its own device record by hand - and the defaults are
         * `enable: true` with a ten-year validity window. One press
         * re-admitted every lapsed member on the reader and wiped the expiry
         * dates off it, silently undoing the access control, with a green
         * toast saying it had worked.
         */
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '801');

        $this->lapse($member);
        app(AccessControlService::class)->syncMember($member->refresh());

        $this->assertFalse($mapping->refresh()->access_enabled);

        FakeDeviceDriver::$upsertedWith = [];
        $mapping->forceFill(['sync_status' => 'PENDING'])->save();

        app(\App\Services\Biometric\BiometricSyncService::class)->syncUsersUp($this->device);

        $this->assertSame(
            ['id' => '801', 'enabled' => false],
            FakeDeviceDriver::$upsertedWith[0],
            'the upload must not switch a lapsed member back on',
        );
        $this->assertFalse($mapping->refresh()->access_enabled);
    }

    #[Test]
    public function reception_can_push_access_to_every_reader_on_demand(): void
    {
        // The nightly sweep is quiet by design. Somebody who has just turned
        // expiry dates on should not have to wait until 00:30 to find out
        // whether the readers took them.
        $member = $this->activeMember();
        $mapping = $this->mapping($member, '802');

        // A reader that has been factory reset: it holds nothing, and nothing
        // in this system knows that.
        $mapping->forceFill(['access_valid_until' => null])->save();

        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push')
            ->assertOk()
            ->assertJsonPath('changed', 1)
            ->assertJsonPath('failed', 0);

        $this->assertNotNull($mapping->refresh()->access_valid_until);
    }

    #[Test]
    public function pushing_again_reports_that_everything_was_already_right(): void
    {
        // Pressing it twice must not look like it did something.
        $member = $this->activeMember();
        $this->mapping($member, '803');

        app(AccessControlService::class)->syncMember($member->refresh());

        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push')
            ->assertOk()
            ->assertJsonPath('changed', 0)
            ->assertJsonPath('message', '1 member(s) checked. Every reader was already up to date.');
    }

    #[Test]
    public function a_forced_push_rewrites_a_reader_that_already_looks_right(): void
    {
        /*
         * The case no ordinary sweep can see. A reader is replaced or factory
         * reset: it holds nothing, this system believes it holds everything,
         * and because nothing has "changed" the sweep will never say a word
         * to it again.
         */
        $member = $this->activeMember();
        $this->mapping($member, '804');

        app(AccessControlService::class)->syncMember($member->refresh());
        FakeDeviceDriver::$upsertedWith = [];

        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push', ['device_id' => $this->device->id, 'force' => true])
            ->assertOk()
            ->assertJsonPath('changed', 1);

        $this->assertSame(['id' => '804', 'enabled' => true], FakeDeviceDriver::$upsertedWith[0]);
    }

    #[Test]
    public function a_reader_that_could_not_be_reached_is_not_reported_as_success(): void
    {
        // 207, not 200. Some took it and some did not, and a plain success
        // would have somebody walk away from a reader still admitting a
        // member who left in March.
        $member = $this->activeMember();
        $this->mapping($member, '805');

        $this->lapse($member);
        FakeDeviceDriver::$throwOnUpsertFor = '805';

        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push')
            ->assertStatus(207)
            ->assertJsonPath('failed', 1);
    }

    #[Test]
    public function pushing_access_needs_the_sync_permission(): void
    {
        $member = $this->activeMember();
        $this->mapping($member, '806');

        $this->actingAs($this->userWithRole(Permissions::ROLE_TRAINER))
            ->postJson('/api/biometric/access/push')
            ->assertForbidden();
    }

    /* --------------------------- surviving a gym's worth of members */

    /** @return list<\App\Models\Member> */
    private function enrolled(int $count): array
    {
        $members = [];

        for ($i = 0; $i < $count; $i++) {
            $member = $this->member(['full_name' => "Member {$i}"]);
            app(MembershipService::class)->create($member, $this->plan(), ['activate' => true]);
            $this->mapping($member->refresh(), (string) (900 + $i));
            $members[] = $member;
        }

        FakeDeviceDriver::reset();
        config(['gms.biometric.drivers.fake' => FakeDeviceDriver::class]);

        return $members;
    }

    #[Test]
    public function a_push_that_runs_out_of_time_says_where_it_got_to(): void
    {
        /*
         * The bug this is here for: the first version of the button walked
         * every member on every reader inline and was cut off by Cloudflare
         * at 100 seconds with a 524 and no body - having done an unknown
         * amount of the work. The worst possible outcome, because nobody
         * could tell what had landed and what had not.
         */
        $members = $this->enrolled(4);

        // Each reader call costs something, as a real one does.
        FakeDeviceDriver::$upsertDelay = 0.05;

        foreach ($members as $member) {
            BiometricUser::where('member_id', $member->id)->update(['access_valid_until' => null]);
        }

        $first = app(AccessControlService::class)->syncAll(null, false, null, 0.06);

        $this->assertFalse($first['done'], 'it should have stopped early');
        $this->assertNotNull($first['last_id'], 'and said where');
        $this->assertLessThan(4, $first['checked']);

        // Resuming from the cursor finishes the rest - nothing skipped,
        // nothing done twice.
        FakeDeviceDriver::$upsertDelay = 0.0;
        $second = app(AccessControlService::class)->syncAll(null, false, $first['last_id']);

        $this->assertTrue($second['done']);
        $this->assertSame(4, $first['checked'] + $second['checked']);
    }

    #[Test]
    public function the_nightly_sweep_has_no_time_limit(): void
    {
        // Nothing is waiting on it at half past midnight, and a nightly run
        // that silently stopped half way would be the worst of both.
        $this->enrolled(3);

        $result = app(AccessControlService::class)->syncAll();

        $this->assertTrue($result['done']);
        $this->assertSame(3, $result['checked']);
    }

    #[Test]
    public function a_reader_that_has_stopped_answering_is_given_up_on(): void
    {
        /*
         * The other half of the 524. A reader that is off takes the full HTTP
         * timeout to admit it - fifteen seconds, once per member. Three
         * hundred members behind one unplugged terminal is over an hour of
         * waiting, and the sweep never reaches the readers that are working.
         */
        $this->enrolled(10);
        FakeDeviceDriver::$upsertAlwaysFails = true;

        $result = app(AccessControlService::class)->syncAll(null, true);

        $this->assertSame(3, $result['failed'], 'three strikes and it stops asking');
        $this->assertSame(3, $result['checked'], 'the other seven were never attempted');
        $this->assertSame([$this->device->name], $result['unreachable']);
        $this->assertTrue($result['done']);
    }

    #[Test]
    public function a_reader_that_answers_again_is_not_held_against_it(): void
    {
        // Two failures and then a success must not count toward the third
        // strike, or an intermittent network would retire a working reader.
        $members = $this->enrolled(5);

        FakeDeviceDriver::$throwOnUpsertFor = (string) (900 + 0);

        $result = app(AccessControlService::class)->syncAll(null, true);

        $this->assertSame(1, $result['failed']);
        $this->assertSame(5, $result['checked'], 'it kept going');
        $this->assertSame([], $result['unreachable']);
        $this->assertNotEmpty($members);
    }

    #[Test]
    public function the_endpoint_hands_back_a_cursor_and_the_caller_finishes_the_job(): void
    {
        // What the browser actually does, end to end.
        $this->enrolled(4);
        FakeDeviceDriver::$upsertDelay = 0.0;

        $response = $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push', ['force' => true])
            ->assertOk();

        // Nothing here is slow, so one slice covers it - but the shape the
        // browser loops on has to be there either way.
        $this->assertTrue($response->json('done'));
        $this->assertSame(4, $response->json('checked'));
        $this->assertNotNull($response->json('cursor'));

        // Resuming past the end is harmless and reports nothing left.
        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push', ['cursor' => $response->json('cursor')])
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('checked', 0);
    }

    #[Test]
    public function an_unreachable_reader_is_named_rather_than_counted(): void
    {
        // "3 failed" sends somebody to look at every device. A name sends
        // them to the one that is actually off.
        $this->enrolled(6);
        FakeDeviceDriver::$upsertAlwaysFails = true;

        $this->actingAs($this->admin())
            ->postJson('/api/biometric/access/push', ['force' => true])
            ->assertStatus(207)
            ->assertJsonPath('unreachable', [$this->device->name])
            // Not "every reader was already up to date" - nothing was
            // updated because nothing could be reached, and saying that as
            // reassurance is the opposite of what happened.
            ->assertJsonFragment(['message' => "3 member(s) checked, none updated. Gave up on {$this->device->name} - check it is switched on and reachable."]);
    }
}
