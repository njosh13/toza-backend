<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Models\Firm;
use Illuminate\Validation\ValidationException;

/**
 * What estimates and bills share when they SAVE a calculation: it must be complete, and its answer is stored
 * with the document and never recalculated.
 */
final class SavedCalculation
{
    public function __construct(private readonly ContractCalculator $calculator) {}

    /** @return array<string, mixed> the engine's answer; 422 when it is incomplete or malformed */
    public function price(CalculationInput $input, Firm $firm): array
    {
        try {
            $answer = $this->calculator->calculate($input, $firm);
        } catch (CalculationException $e) {
            throw ValidationException::withMessages([$e->field => [$e->getMessage()]]);
        }

        if (! $answer['complete']) {
            throw ValidationException::withMessages(['inputs' => ['The calculation is incomplete. Still needed: '.implode(', ', $answer['missing_inputs']).'.']]);
        }

        return $answer;
    }

    /**
     * Litigation as the contract returns it: every omitted field takes its default (api-contract section 11.1).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function litigation(array $in): array
    {
        $order = $in['higher_scale_order'] ?? null;
        $certificates = [];

        foreach (['multiple_advocates', 'senior_counsel'] as $key) {
            if (is_array($in['certificates'][$key] ?? null) && isset($in['certificates'][$key]['reference'])) {
                $certificates[$key] = ['reference' => (string) $in['certificates'][$key]['reference']];
            }
        }

        return [
            'scale' => $in['scale'] ?? 'lower',
            'higher_scale_order' => is_array($order) && isset($order['reference']) ? ['reference' => (string) $order['reference'], 'date' => $order['date'] ?? null] : null,
            'restrict_to_subordinate_scale' => (bool) ($in['restrict_to_subordinate_scale'] ?? false),
            'getting_up_fee' => (bool) ($in['getting_up_fee'] ?? true),
            'costs_basis' => $in['costs_basis'] ?? 'advocate_and_client',
            'items' => array_values(array_map(fn (array $item) => [
                'kind' => (string) $item['kind'],
                'description' => isset($item['description']) ? (string) $item['description'] : null,
                'quantity' => (int) $item['quantity'],
                'amount' => isset($item['amount']) ? (int) $item['amount'] : null,
            ], array_filter((array) ($in['items'] ?? []), 'is_array'))),
            'certificates' => $certificates,
            'payment_into_court' => isset($in['payment_into_court']['amount']) ? ['amount' => (int) $in['payment_into_court']['amount']] : null,
        ];
    }
}