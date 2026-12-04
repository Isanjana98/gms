<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'member_id' => $this->member_id,
            'invoice_id' => $this->invoice_id,
            'membership_id' => $this->membership_id,
            'refund_of_payment_id' => $this->refund_of_payment_id,
            'settled_from_payment_id' => $this->settled_from_payment_id,

            'receipt_number' => $this->receipt_number,
            'payment_type' => $this->payment_type->value,
            'payment_type_label' => $this->payment_type->label(),
            'amount' => (float) $this->amount,
            'discount' => (float) $this->discount,
            'method' => $this->method->value,
            'method_label' => $this->method->label(),
            'reference' => $this->reference,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'status' => $this->status,
            'is_refund' => $this->is_refund,
            'notes' => $this->notes,

            /*
             * The handover at the counter, when this receipt was part of one
             * that covered more than one member.
             *
             * Each row's `amount` stays what it settled, because that is what
             * the membership it belongs to was paid and what a refund would
             * return. But the row on its own reads as though that member paid
             * it, and for a couple package only one of them did. This says
             * which, and how much actually changed hands.
             */
            'counter' => $this->counterHandover(),

            'member' => new MemberSummaryResource($this->whenLoaded('member')),
            'received_by' => $this->whenLoaded('receivedBy', fn () => [
                'id' => $this->receivedBy?->id,
                'name' => $this->receivedBy?->name,
            ]),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Null for an ordinary payment - the overwhelming majority of rows, and
     * the ones where the member named on the receipt is simply the person who
     * paid it. The interface shows nothing extra for those.
     */
    private function counterHandover(): ?array
    {
        // Carried half: point back at where the money was taken.
        if ($this->settled_from_payment_id !== null) {
            if (! $this->relationLoaded('settledFrom') || $this->settledFrom === null) {
                return null;
            }

            return [
                'role' => 'carried',
                'origin_payment_id' => $this->settledFrom->id,
                'origin_receipt' => $this->settledFrom->receipt_number,
                'paid_by_member_id' => $this->settledFrom->member_id,
                'paid_by_name' => $this->settledFrom->relationLoaded('member')
                    ? $this->settledFrom->member?->full_name
                    : null,
                // What crossed the counter in that one handover.
                'total_taken' => round(
                    (float) $this->settledFrom->amount + (float) $this->amount,
                    2,
                ),
                'shares' => null,
            ];
        }

        if (! $this->relationLoaded('settledPayments') || $this->settledPayments->isEmpty()) {
            return null;
        }

        // Origin: this is the row the money was taken on, and some of it went
        // onto somebody else's term.
        $carried = $this->settledPayments;

        return [
            'role' => 'origin',
            'origin_payment_id' => $this->id,
            'origin_receipt' => $this->receipt_number,
            'paid_by_member_id' => $this->member_id,
            'paid_by_name' => $this->relationLoaded('member') ? $this->member?->full_name : null,
            'total_taken' => round(
                (float) $this->amount + (float) $carried->sum(fn ($p) => (float) $p->amount),
                2,
            ),
            'shares' => $carried->map(fn ($p) => [
                'payment_id' => $p->id,
                'receipt_number' => $p->receipt_number,
                'member_id' => $p->member_id,
                'member_name' => $p->relationLoaded('member') ? $p->member?->full_name : null,
                'amount' => round((float) $p->amount, 2),
            ])->values()->all(),
        ];
    }
}
