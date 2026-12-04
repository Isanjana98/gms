<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** SRS 17 / 18 - Payments, receipts and refunds. */
class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /** GET /api/payments */
    public function index(Request $request): AnonymousResourceCollection
    {
        $payments = Payment::query()
            ->visibleTo($request->user())
            ->forBranch($this->branchScope($request))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('method'), fn ($q) => $q->where('method', $request->string('method')))
            ->when($request->filled('payment_type'), fn ($q) => $q->where('payment_type', $request->string('payment_type')))
            ->when($request->filled('receipt_number'), fn ($q) => $q->where('receipt_number', 'like', '%'.$request->string('receipt_number').'%'))
            ->when($request->filled('from') && $request->filled('to'), fn ($q) => $q->between(
                $request->string('from')->toString(),
                $request->string('to')->toString(),
            ))
            ->with([
                'member:id,full_name,membership_number,photo_path',
                'receivedBy:id,name',
                // So a receipt that was half of one handover can say so,
                // instead of reading as a payment the member made alone.
                'settledFrom:id,receipt_number,member_id,amount',
                'settledFrom.member:id,full_name,membership_number',
                'settledPayments:id,settled_from_payment_id,receipt_number,member_id,amount',
                'settledPayments.member:id,full_name,membership_number',
            ])
            ->orderByDesc('paid_at')
            ->paginate($this->perPage($request));

        return PaymentResource::collection($payments);
    }

    /** POST /api/payments */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_CREATE), 403);

        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'membership_id' => ['nullable', 'integer', 'exists:memberships,id'],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(PaymentMethod::values())],
            /*
             * REFUND and CREDIT_TRANSFER are not offered here. Both are
             * written by the service that owns them - refund() and
             * transferCredit() - as part of a matched pair, and a hand-typed
             * row of either type would be half of a transaction whose other
             * half does not exist. CREDIT_TRANSFER rows are also excluded
             * from revenue, so one keyed in by mistake would be money the
             * takings report never shows.
             */
            'payment_type' => ['nullable', Rule::in(array_values(array_diff(
                PaymentType::values(),
                [PaymentType::REFUND->value, PaymentType::CREDIT_TRANSFER->value],
            )))],
            'reference' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $member = Member::findOrFail($data['member_id']);

        try {
            $payment = $this->payments->record($member, $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $payment->load(['member:id,full_name,membership_number', 'receivedBy:id,name', 'settledFrom:id,receipt_number,member_id,amount', 'settledFrom.member:id,full_name,membership_number', 'settledPayments:id,settled_from_payment_id,receipt_number,member_id,amount', 'settledPayments.member:id,full_name,membership_number']);

        return (new PaymentResource($payment))
            ->additional(['message' => "Receipt {$payment->receipt_number} recorded."])
            ->response()
            ->setStatusCode(201);
    }

    /** GET /api/payments/{payment} */
    public function show(Payment $payment): PaymentResource
    {
        $payment->load(['member:id,full_name,membership_number,telephone', 'receivedBy:id,name', 'invoice.items']);

        return new PaymentResource($payment);
    }

    /**
     * POST /api/payments/{payment}/refund
     *
     * SRS 17 - Recorded as a new negative entry; the original receipt is
     * never altered.
     */
    public function refund(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $refund = $this->payments->refund($payment, $data['amount'] ?? null, $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new PaymentResource($refund->load('member:id,full_name,membership_number')))
            ->additional([
                'message' => sprintf(
                    'Refund of %s recorded against receipt %s.',
                    number_format(abs((float) $refund->amount), 2),
                    $payment->receipt_number,
                ),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * PATCH /api/payments/{payment}
     *
     * SRS 17 - Correct the details of a payment that are not money: the
     * method, the date, the reference, the note.
     *
     * The amount is not accepted here, and that is not an oversight. Use
     * correct-amount, which voids the wrong receipt and issues a right one.
     *
     * All four correction endpoints sit behind PAYMENTS_REFUND. It is the
     * existing permission for "adjust money that has already been taken", and
     * in the seeded roles it belongs to managers rather than the front desk —
     * which is where the ability to rewrite receipts should sit.
     */
    public function update(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        $data = $request->validate([
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'paid_at' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $payment = $this->payments->amend($payment, $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->ok("Receipt {$payment->receipt_number} updated.", [
            'data' => new PaymentResource($payment->load('member:id,full_name,membership_number', 'receivedBy:id,name', 'settledFrom:id,receipt_number,member_id,amount', 'settledFrom.member:id,full_name,membership_number', 'settledPayments:id,settled_from_payment_id,receipt_number,member_id,amount', 'settledPayments.member:id,full_name,membership_number')),
        ]);
    }

    /**
     * POST /api/payments/{payment}/correct-amount
     *
     * SRS 17 - Void a receipt whose amount was keyed wrongly and issue the
     * right one in its place.
     */
    public function correctAmount(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->payments->correctAmount($payment, (float) $data['amount'], $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new PaymentResource($result['replacement']->load('member:id,full_name,membership_number')))
            ->additional([
                'message' => sprintf(
                    'Receipt %s voided and reissued as %s for %s.',
                    $result['voided']->receipt_number,
                    $result['replacement']->receipt_number,
                    number_format((float) $result['replacement']->amount, 2),
                ),
                'voided' => new PaymentResource($result['voided']),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * POST /api/payments/{payment}/void
     *
     * SRS 17 - Mark a payment as one that should never have been recorded.
     * The row stays visible; it simply stops counting.
     */
    public function void(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        // Required, unlike a refund's reason. A voided receipt is one the
        // gym is asserting never happened, and that assertion needs a name
        // against it in the audit log.
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $payment = $this->payments->void($payment, $data['reason']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->ok("Receipt {$payment->receipt_number} voided. It no longer counts towards any total.", [
            'data' => new PaymentResource($payment->load('member:id,full_name,membership_number')),
        ]);
    }

    /**
     * POST /api/payments/{payment}/reassign
     *
     * SRS 17 - Move a payment to the member, or the term, it should have been
     * recorded against. Both ends are re-settled.
     */
    public function reassign(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($request->user()->can(Permissions::PAYMENTS_REFUND), 403);

        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            // Null detaches the payment from any term and leaves it on the
            // member's account — which is what a payment for something other
            // than a membership looks like.
            'membership_id' => ['nullable', 'integer', 'exists:memberships,id'],
        ]);

        $member = Member::findOrFail($data['member_id']);
        $membership = isset($data['membership_id']) ? Membership::findOrFail($data['membership_id']) : null;

        try {
            $payment = $this->payments->reassign($payment, $member, $membership);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->ok(
            sprintf(
                'Receipt %s moved to %s%s.',
                $payment->receipt_number,
                $member->full_name,
                $membership ? ' · '.$membership->reference : '',
            ),
            ['data' => new PaymentResource($payment->load('member:id,full_name,membership_number'))],
        );
    }

    /** GET /api/members/{member}/payments - a member's payment history. */
    public function forMember(Request $request, Member $member): AnonymousResourceCollection
    {
        $payments = $member->payments()
            ->with('receivedBy:id,name')
            ->orderByDesc('paid_at')
            ->paginate($this->perPage($request, 50));

        return PaymentResource::collection($payments);
    }
}
