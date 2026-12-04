<?php

namespace App\Http\Resources;

use App\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Membership */
class MembershipResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'member_id' => $this->member_id,
            'membership_plan_id' => $this->membership_plan_id,
            'renewed_from_id' => $this->renewed_from_id,
            'upgraded_from_id' => $this->upgraded_from_id,
            // Set when this term was half of a package sold to two people.
            'partner_membership_id' => $this->partner_membership_id,
            'reference' => $this->reference,
            'plan_name' => $this->plan_name,

            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'grace_days' => $this->grace_days,
            'access_until' => $this->access_until->toDateString(),
            'days_remaining' => $this->days_remaining,
            'is_expired' => $this->is_expired,

            'price' => (float) $this->price,
            'discount' => (float) $this->discount,
            'registration_fee' => (float) $this->registration_fee,
            'final_amount' => (float) $this->final_amount,
            'paid_amount' => (float) $this->paid_amount,
            'balance' => $this->balance,
            // Money held on this term over and above its price, after a
            // discount was applied to something already paid for, or an
            // upgrade carried more across than the new term costs. The
            // interface shows it so nobody has to notice a negative balance.
            'credit_amount' => $this->credit_amount,

            'payment_status' => $this->payment_status->value,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),

            'activated_at' => $this->activated_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'notes' => $this->notes,

            /*
             * The package this term is half of, seen whole.
             *
             * Each half carries its own share in `final_amount`, because that
             * is what this member's invoice is for and what their payments
             * have to settle. But the person at the counter is looking at a
             * 20,000 package, and a screen that only ever says 10,000 invites
             * them to collect it twice. So both numbers are published and the
             * interface shows both: the package total, and this member's
             * share of it.
             */
            'package' => $this->when(
                $this->partner_membership_id !== null && $this->relationLoaded('partnerMembership'),
                fn () => $this->partnerMembership === null ? null : [
                    'membership_id' => $this->partnerMembership->id,
                    'reference' => $this->partnerMembership->reference,
                    'members_covered' => 2,
                    // What the gym collects for the package, once, across both
                    // halves - not what either member owes on their own.
                    'total_amount' => round(
                        (float) $this->final_amount + (float) $this->partnerMembership->final_amount,
                        2,
                    ),
                    'total_paid' => round(
                        (float) $this->paid_amount + (float) $this->partnerMembership->paid_amount,
                        2,
                    ),
                    'partner_member_id' => $this->partnerMembership->member_id,
                    'partner_name' => $this->partnerMembership->relationLoaded('member')
                        ? $this->partnerMembership->member?->full_name
                        : null,
                    'partner_payment_status' => $this->partnerMembership->payment_status->value,
                    'partner_status' => $this->partnerMembership->status->value,
                ],
            ),

            'member' => new MemberSummaryResource($this->whenLoaded('member')),
            'plan' => new MembershipPlanResource($this->whenLoaded('plan')),
            'payments' => PaymentResource::collection($this->whenLoaded('payments')),
            'invoices' => InvoiceResource::collection($this->whenLoaded('invoices')),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
