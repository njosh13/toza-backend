<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Domain\Billing\PaymentWorkflow;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The contract's payment (api-contract section 9). `bill` is the bill's current state, which for the payment just
 * recorded is its state after that payment. `balance_after` is what the bill owed right after this payment.
 *
 * @mixin Payment
 */
final class PaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Payment $p */
        $p = $this->resource;
        $bill = $p->relationLoaded('bill') ? $p->bill : $p->bill()->firstOrFail();
        $client = $p->relationLoaded('client') ? $p->client : $p->client()->first();
        $recorder = $p->relationLoaded('recorder') ? $p->recorder : $p->recorder()->first();
        $voider = $p->relationLoaded('voider') ? $p->voider : $p->voider()->first();

        return [
            'id' => $p->id,
            'bill_id' => $p->bill_id,
            'client_id' => $p->client_id,
            'matter_id' => $p->matter_id,
            'number' => $p->number,
            'amount' => $p->amount_cents,
            'paid_on' => $p->paid_on->format('Y-m-d'),
            'method' => $p->method->value,
            'reference' => $p->reference,
            'recorded_by_id' => $recorder?->public_id,
            'recorded_by_name' => $recorder?->name,
            'voided_at' => $p->voided_at?->toIso8601ZuluString(),
            'voided_by_id' => $voider?->public_id,
            'void_reason' => $p->void_reason,
            'bill' => [
                'id' => $bill->id,
                'number' => $bill->number,
                'status' => $bill->status->value,
                'total' => $bill->total_cents,
                'balance_due' => $bill->balanceDue(),
                'settlement_state' => $bill->settlementState()?->value,
            ],
            'client' => $client === null ? null : ['id' => $client->id, 'name' => $client->full_name, 'email' => $client->email],
            'balance_after' => app(PaymentWorkflow::class)->balanceAfter($p, $bill),
            'allowed_actions' => $p->allowedActions(),
            'created_at' => $p->created_at?->toIso8601ZuluString(),
            'updated_at' => $p->updated_at?->toIso8601ZuluString(),
        ];
    }
}