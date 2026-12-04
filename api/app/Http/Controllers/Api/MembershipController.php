<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MembershipResource;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\MembershipService;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** SRS 5 / 6 / 29 - Memberships and renewals. */
class MembershipController extends Controller
{
    public function __construct(private readonly MembershipService $memberships) {}

    /** GET /api/memberships */
    public function index(Request $request): AnonymousResourceCollection
    {
        $memberships = Membership::query()
            ->visibleTo($request->user())
            ->forBranch($this->branchScope($request))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->string('payment_status')))
            // Reception searches for the person, not the membership: a name,
            // a membership number or a phone. The reference is matched too,
            // because that is what a printed receipt carries.
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->toString();
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';

                $q->where(function ($w) use ($term, $like) {
                    $w->where('reference', 'like', $like)
                        ->orWhereHas('member', fn ($m) => $m->search($term));
                });
            })
            ->when($request->filled('plan_id'), fn ($q) => $q->where('membership_plan_id', $request->integer('plan_id')))
            ->when($request->filled('expiring_before'), fn ($q) => $q->whereDate('end_date', '<=', $request->date('expiring_before')))
            ->with([
                // partner_member_id is in the column list because it is the
                // key the partner relation loads from; without it Laravel
                // has nothing to match on and every partner comes back null.
                'member:id,full_name,membership_number,telephone,status,photo_path,membership_expires_on,partner_member_id',
                'member.partner:id,full_name,membership_number',
                'partnerMembership.member:id,full_name,membership_number',
                'plan:id,name,code',
            ])
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request));

        return MembershipResource::collection($memberships);
    }

    /** POST /api/memberships */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_CREATE), 403);

        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'start_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'activate' => ['nullable', 'boolean'],
        ]);

        $member = Member::findOrFail($data['member_id']);
        $plan = MembershipPlan::findOrFail($data['membership_plan_id']);

        try {
            $membership = $this->memberships->create($member, $plan, $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            // Chiefly a shared package sold to somebody with no partner
            // linked. The message names what to do about it, so it has to
            // reach the desk rather than becoming a 500.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $membership->load([
            'member:id,full_name,membership_number',
            'plan:id,name,code',
            'invoices',
            'partnerMembership.member:id,full_name,membership_number',
        ]);

        $partner = $membership->partnerMembership;

        return (new MembershipResource($membership))
            ->additional(['message' => $partner === null
                ? "Membership {$membership->reference} created."
                : sprintf(
                    'Membership %s created, and %s for %s. %s each.',
                    $membership->reference,
                    $partner->reference,
                    $partner->member?->full_name ?? 'their partner',
                    number_format((float) $membership->final_amount, 2),
                ),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /** GET /api/memberships/{membership} */
    public function show(Membership $membership): MembershipResource
    {
        $membership->load([
            'member:id,full_name,membership_number,telephone,email,status,photo_path',
            'plan:id,name,code',
            'payments.receivedBy:id,name',
            'payments.settledFrom:id,receipt_number,member_id,amount',
            'payments.settledFrom.member:id,full_name,membership_number',
            'payments.settledPayments:id,settled_from_payment_id,receipt_number,member_id,amount',
            'payments.settledPayments.member:id,full_name,membership_number',
            'invoices.items',
            'renewedFrom:id,reference,start_date,end_date',
            'partnerMembership.member:id,full_name,membership_number',
        ]);

        return new MembershipResource($membership);
    }

    /**
     * POST /api/memberships/{membership}/renew
     *
     * SRS 6 - The new start and end dates are worked out by the service from
     * the existing membership and the chosen plan; the caller may override the
     * start date but does not have to reason about continuity.
     */
    public function renew(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_RENEW), 403);

        $data = $request->validate([
            'membership_plan_id' => ['nullable', 'integer', 'exists:membership_plans,id'],
            'start_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'activate' => ['nullable', 'boolean'],
        ]);

        $plan = isset($data['membership_plan_id'])
            ? MembershipPlan::findOrFail($data['membership_plan_id'])
            : null;

        $renewal = $this->memberships->renew($membership, $plan, $data);

        $renewal->load(['member:id,full_name,membership_number', 'plan:id,name,code', 'invoices']);

        return (new MembershipResource($renewal))
            ->additional([
                'message' => sprintf(
                    'Renewed as %s, running %s to %s.',
                    $renewal->reference,
                    $renewal->start_date->format('d M Y'),
                    $renewal->end_date->format('d M Y'),
                ),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * GET /api/memberships/{membership}/renewal-preview
     *
     * Lets reception quote dates and price before committing, which is what
     * the member asks about first.
     */
    public function renewalPreview(Request $request, Membership $membership): JsonResponse
    {
        $plan = $request->filled('membership_plan_id')
            ? MembershipPlan::findOrFail($request->integer('membership_plan_id'))
            : $membership->plan;

        abort_if($plan === null, 422, 'Choose a plan: the original plan no longer exists.');

        $start = $this->memberships->renewalStartDate($membership, $request->string('start_date')->toString() ?: null);
        $end = $plan->calculateEndDate($start);
        $discount = $request->filled('discount') ? (float) $request->input('discount') : (float) $plan->default_discount;

        return response()->json([
            'plan' => ['id' => $plan->id, 'name' => $plan->name, 'duration_label' => $plan->duration_label],
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'continues_from_previous' => $start->greaterThan(today()),
            'price' => (float) $plan->price,
            'discount' => $discount,
            'final_amount' => round(max(0, (float) $plan->price - $discount), 2),
        ]);
    }

    /**
     * POST /api/memberships/{membership}/upgrade
     *
     * SRS 6 - Move the member onto a different plan part-way through a term,
     * carrying what they have already paid onto the new one.
     *
     * Gated on MEMBERSHIPS_RENEW rather than a permission of its own: it is
     * the same act as a renewal from the desk's point of view - superseding
     * one term with another - and a new permission would be unassigned on
     * every existing installation, so nobody could use this until somebody
     * noticed and edited the roles.
     */
    public function upgrade(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_RENEW), 403);

        $data = $request->validate([
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'start_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'activate' => ['nullable', 'boolean'],
        ]);

        $plan = MembershipPlan::findOrFail($data['membership_plan_id']);

        // Read before the upgrade: afterwards the old term holds nothing,
        // because all of it has been moved onto the new one.
        $credit = round((float) $membership->paid_amount, 2);

        try {
            $upgraded = $this->memberships->upgrade($membership, $plan, $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $upgraded->load(['member:id,full_name,membership_number', 'plan:id,name,code', 'invoices']);
        $membership->refresh();

        return (new MembershipResource($upgraded))
            ->additional([
                'message' => sprintf(
                    'Upgraded to %s (%s), running %s to %s. %s balance outstanding.',
                    $upgraded->plan_name,
                    $upgraded->reference,
                    $upgraded->start_date->format('d M Y'),
                    $upgraded->end_date->format('d M Y'),
                    number_format(max(0, $upgraded->balance), 2),
                ),
                'replaced' => [
                    'id' => $membership->id,
                    'reference' => $membership->reference,
                    'plan_name' => $membership->plan_name,
                    'status' => $membership->status->value,
                    'credit_transferred' => $credit,
                ],
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * GET /api/memberships/{membership}/upgrade-preview
     *
     * What the member would pay today, before anything is committed.
     */
    public function upgradePreview(Request $request, Membership $membership): JsonResponse
    {
        // Validated rather than read straight into findOrFail: a missing
        // parameter reads as id 0 and comes back as a bare 404, which tells
        // whoever is wiring the screen up nothing at all.
        $request->validate([
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'start_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
        ]);

        $plan = MembershipPlan::findOrFail($request->integer('membership_plan_id'));

        return response()->json($this->memberships->upgradePreview($membership, $plan, [
            'start_date' => $request->string('start_date')->toString() ?: null,
            'discount' => $request->filled('discount') ? (float) $request->input('discount') : null,
            'registration_fee' => $request->filled('registration_fee') ? (float) $request->input('registration_fee') : null,
        ]));
    }

    /**
     * POST /api/memberships/{membership}/discount
     *
     * SRS 17 - Re-price a term, including one the member has already paid for.
     *
     * Gated on PAYMENTS_REFUND, which is the existing permission for "adjust
     * money that has already been taken" and in the seeded roles sits with
     * managers rather than the front desk. Discounting a paid membership to
     * zero and pocketing the difference is the obvious way to steal from a
     * gym, and MEMBERSHIPS_CREATE - which every receptionist holds - would
     * not stand in the way of it.
     */
    public function discount(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        $data = $request->validate([
            'discount' => ['required', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $membership = $this->memberships->applyDiscount(
                $membership,
                (float) $data['discount'],
                $data['reason'] ?? null,
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $membership->load(['member:id,full_name,membership_number', 'plan:id,name,code', 'invoices']);

        $credit = $membership->credit_amount;

        return $this->ok(
            $credit > 0
                // Said plainly, because the money is now the gym's to return
                // and nothing else in the interface will chase it.
                ? sprintf('%s now costs %s. The member has overpaid by %s — refund it from their payments.',
                    $membership->reference,
                    number_format((float) $membership->final_amount, 2),
                    number_format($credit, 2),
                )
                : sprintf('%s now costs %s.',
                    $membership->reference,
                    number_format((float) $membership->final_amount, 2),
                ),
            ['data' => new MembershipResource($membership)],
        );
    }

    /**
     * POST /api/memberships/{membership}/period
     *
     * Move a term's start and end dates.
     *
     * Behind both MEMBERSHIPS_RENEW and PAYMENTS_REFUND, which together mean
     * gym administrators and above. Either one alone is too broad: extending
     * a term is giving away access that was never paid for, so reception -
     * who hold RENEW - should not be able to do it unsupervised, and an
     * accountant, who holds REFUND, has no business moving the dates on
     * somebody's gym membership at all.
     */
    public function changePeriod(Request $request, Membership $membership): JsonResponse
    {
        abort_unless(
            $request->user()->can(Permissions::MEMBERSHIPS_RENEW)
                && $request->user()->can(Permissions::PAYMENTS_REFUND),
            403,
        );

        $data = $request->validate([
            'start_date' => ['required', 'date'],
            // Deliberately not `after_or_equal:start_date` - the service
            // raises that, and in its own words, so the API and a direct
            // call to the service cannot disagree about what is allowed.
            'end_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $membership = $this->memberships->changePeriod(
                $membership,
                $data['start_date'],
                $data['end_date'],
                $data['reason'] ?? null,
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $membership->load(['member:id,full_name,membership_number', 'plan:id,name,code']);

        return $this->ok(
            sprintf(
                '%s now runs %s to %s.',
                $membership->reference,
                $membership->start_date->format('d M Y'),
                $membership->end_date->format('d M Y'),
            ),
            ['data' => new MembershipResource($membership)],
        );
    }

    /** POST /api/memberships/{membership}/activate */
    public function activate(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_CREATE), 403);

        $membership = $this->memberships->activate($membership);

        return $this->ok("Membership {$membership->reference} is now active.", [
            'data' => new MembershipResource($membership),
        ]);
    }

    /** POST /api/memberships/{membership}/suspend */
    public function suspend(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_CANCEL), 403);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $membership = $this->memberships->suspend($membership, $data['reason'] ?? null);

        return $this->ok("Membership {$membership->reference} suspended.", [
            'data' => new MembershipResource($membership),
        ]);
    }

    /** DELETE /api/memberships/{membership} - cancel, never erase. */
    public function cancel(Request $request, Membership $membership): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::MEMBERSHIPS_CANCEL), 403);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $membership = $this->memberships->cancel($membership, $data['reason'] ?? null);

        return $this->ok("Membership {$membership->reference} cancelled.", [
            'data' => new MembershipResource($membership),
        ]);
    }
}
