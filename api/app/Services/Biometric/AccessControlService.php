<?php

namespace App\Services\Biometric;

use App\Models\BiometricDevice;
use App\Models\BiometricUser;
use App\Enums\MembershipStatus;
use App\Models\Member;
use App\Models\Membership;
use App\Services\Biometric\DTO\DeviceUser;
use App\Support\GymSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the reader's idea of who may come in matched to ours.
 *
 * A membership lapsing is a fact in the database; until somebody tells the
 * terminal, the finger still opens the door. The scan is checked on the way
 * in and a lapsed member is refused and recorded either way - but a door that
 * physically opens for somebody who has not paid is not a refusal anybody
 * believes in, and the member certainly does not.
 *
 * **Disabled, never deleted.** Hikvision keeps fingerprint templates against
 * the user record, so removing one to lock somebody out would mean enrolling
 * them again when they renew - a trip to the gym and a queue at the desk for
 * something that should take effect the moment the payment lands. Clearing
 * `Valid.enable` leaves the finger where it is and simply stops it working.
 *
 * Runs nightly for expiries nobody touched, and directly after a renewal so
 * that a member who has just paid is not told to come back tomorrow.
 */
class AccessControlService
{
    public function __construct(
        private readonly DeviceDriverFactory $drivers,
        private readonly EnrollmentService $enrollment,
    ) {}

    /** Two validity dates, either of which may be absent. */
    private function sameDay(?CarbonInterface $a, ?CarbonInterface $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        return $a->isSameDay($b);
    }

    /**
     * Bring one member's access into line on every reader they are on.
     *
     * @return int how many readers were actually changed
     */
    public function syncMember(Member $member): int
    {
        $shouldAdmit = $this->enrollment->shouldAdmit($member);
        $changed = 0;

        $mappings = BiometricUser::query()
            ->with('device')
            ->where('member_id', $member->getKey())
            ->where('is_active', true)
            ->get();

        foreach ($mappings as $mapping) {
            if ($this->apply($mapping, $member, $shouldAdmit)) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Describe what one member's record on a reader should say.
     *
     * Public because the user-upload path needs the same answer and must not
     * work it out separately: `upsertUser` with the defaults writes
     * `enable: true` and a ten-year horizon, which silently re-admits every
     * lapsed member on the device and wipes the expiry dates off it.
     */
    public function desiredState(BiometricUser $mapping, Member $member): DeviceUser
    {
        $shouldAdmit = $this->enrollment->shouldAdmit($member);
        $validUntil = $this->validUntilFor($member, $shouldAdmit);

        return new DeviceUser(
            biometricUserId: $mapping->biometric_user_id,
            name: $mapping->device_user_name ?? $member->full_name,
            validTo: $validUntil?->endOfDay()->format('Y-m-d\TH:i:s'),
            enabled: $shouldAdmit,
        );
    }

    /**
     * Sweep enrolled members, for as long as we are willing to wait.
     *
     * Talking to a reader is a network round trip, and a reader that is off
     * or unplugged takes the full HTTP timeout to say so. A gym with a few
     * hundred members is therefore minutes of work, not seconds - and the
     * first version of the on-demand button ran the lot inline and was cut
     * off by Cloudflare at 100 seconds, having done an unknown amount of it.
     *
     * So the work is resumable. Hand back where it got to, and the caller
     * comes straight back for the next slice. The nightly command passes no
     * budget and runs the whole thing, which is correct: nothing is waiting
     * on it at half past midnight.
     *
     * @param  int|null  $afterId  resume after this biometric_users id
     * @param  float|null  $budgetSeconds  stop and report back after this long
     * @return array{checked: int, changed: int, failed: int, last_id: int|null, done: bool, unreachable: list<string>}
     */
    public function syncAll(
        ?BiometricDevice $device = null,
        bool $force = false,
        ?int $afterId = null,
        ?float $budgetSeconds = null,
    ): array {
        $started = microtime(true);

        $checked = 0;
        $changed = 0;
        $failed = 0;
        $lastId = $afterId;
        $done = true;

        /*
         * Readers that have stopped answering in this run.
         *
         * Without this, one unplugged terminal costs the HTTP timeout per
         * member - fifteen seconds each, hundreds of times - and a sweep that
         * should take a minute never finishes. Three refusals in a row is
         * enough to conclude the device is not there; the others still get
         * done, and this one is retried on the next run.
         */
        $strikes = [];
        $dead = [];

        $query = BiometricUser::query()
            ->with(['device', 'member.currentMembership'])
            ->when($device !== null, fn ($q) => $q->where('device_id', $device->getKey()))
            ->when($afterId !== null, fn ($q) => $q->where('id', '>', $afterId))
            ->whereNotNull('member_id')
            ->where('is_active', true)
            ->orderBy('id');

        // Ordered and paged by id rather than chunkById, because the cursor
        // handed back to the caller has to mean the same thing on the next
        // call - and rows change underneath a sweep that takes minutes.
        foreach ($query->lazyById(100) as $mapping) {
            $member = $mapping->member;
            $lastId = $mapping->getKey();

            if ($member === null) {
                continue;
            }

            $deviceId = $mapping->device_id;

            if (isset($dead[$deviceId])) {
                // Counted as neither checked nor failed: it was not looked at.
                continue;
            }

            $checked++;

            try {
                if ($this->apply($mapping, $member, $this->enrollment->shouldAdmit($member), $force)) {
                    $changed++;
                }

                unset($strikes[$deviceId]);
            } catch (\Throwable $e) {
                $failed++;
                $strikes[$deviceId] = ($strikes[$deviceId] ?? 0) + 1;

                if ($strikes[$deviceId] >= 3) {
                    $dead[$deviceId] = $mapping->device?->name ?? $mapping->device?->code ?? "device {$deviceId}";
                }

                Log::warning('Could not sync device access.', [
                    'device' => $mapping->device?->code,
                    'biometric_user_id' => $mapping->biometric_user_id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($budgetSeconds !== null && (microtime(true) - $started) >= $budgetSeconds) {
                // Out of time, not out of work. The caller resumes from
                // last_id; nothing is skipped and nothing is done twice.
                $done = false;
                break;
            }
        }

        return [
            'checked' => $checked,
            'changed' => $changed,
            'failed' => $failed,
            'last_id' => $lastId,
            'done' => $done,
            'unreachable' => array_values($dead),
        ];
    }

    /**
     * Push the decision to one reader, if it differs from what we last sent.
     *
     * Nothing is sent when the state already matches. A nightly sweep across
     * every member would otherwise rewrite every user record on the terminal
     * each night, which is a lot of traffic to a small device for no change
     * at all.
     */
    private function apply(BiometricUser $mapping, Member $member, bool $shouldAdmit, bool $force = false): bool
    {
        if ($mapping->device === null || ! $mapping->device->is_active) {
            return false;
        }

        $validUntil = $this->validUntilFor($member, $shouldAdmit);

        /*
         * Nothing is sent when the state already matches. A nightly sweep
         * across every member would otherwise rewrite every user record on
         * the terminal each night, which is a lot of traffic to a small
         * device for no change at all.
         *
         * The date is part of that state, not just the flag. A renewal that
         * moves the expiry from March to June leaves the member admitted and
         * enabled either way - identical on the flag alone, never sent, and
         * the member refused in March by a device nobody had told.
         */
        $sameDate = $this->sameDay($mapping->access_valid_until, $validUntil);

        if (! $force && $mapping->access_enabled === $shouldAdmit && $sameDate) {
            return false;
        }

        $this->drivers->for($mapping->device)->upsertUser($this->desiredState($mapping, $member));

        $mapping->forceFill([
            'access_enabled' => $shouldAdmit,
            'access_valid_until' => $validUntil,
            'sync_status' => 'SYNCED',
            'sync_error' => null,
            'last_synced_at' => now(),
        ])->save();

        return true;
    }

    /**
     * The date to write onto the reader as this member's last valid day, or
     * null to leave the device on its far horizon.
     *
     * `access_until` rather than `end_date`: it is the end date plus the
     * plan's grace days, which is the same rule reception quotes at the
     * counter and the same one the turnstile applies. A device that locked
     * somebody out on their end date while the system still admitted them
     * would be a contradiction nobody could explain to a member.
     *
     * Null when the setting is off, and null for a member who may not come in
     * at all - there the enable flag is doing the work, and a date as well
     * would be two mechanisms saying the same thing with one of them liable
     * to drift.
     */
    private function validUntilFor(Member $member, bool $shouldAdmit): ?CarbonInterface
    {
        if (! $shouldAdmit) {
            return null;
        }

        if (! (bool) app(GymSettings::class)->get('biometric.push_validity_period', null, true)) {
            return null;
        }

        /*
         * The furthest paid-up date the member holds, not the term they are
         * inside today.
         *
         * A member who renews in advance has two live terms: the one running
         * now and the one that starts when it ends. Writing the current
         * term's expiry onto the reader would lock them out on the day the
         * first one finishes - having already paid for the second, and with
         * nothing in the system wrong. The device only gets talked to when
         * something changes, so nobody would find out until a member was
         * standing at the turnstile.
         *
         * Only terms that admit the member count. A renewal written up at the
         * desk but not paid for is PENDING and must not extend anybody's
         * access - SRS 32 says a term begins at payment, and the door has to
         * agree with that.
         */
        $furthest = $member->memberships()
            ->whereIn('status', MembershipStatus::admitting())
            ->get(['id', 'end_date', 'grace_days'])
            ->map(fn (Membership $m) => $m->access_until)
            ->filter(fn (CarbonInterface $date) => $date->endOfDay()->isFuture())
            ->sort()
            ->last();

        return $furthest;
    }
}
