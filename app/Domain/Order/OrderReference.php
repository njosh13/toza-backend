<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Aro\Models\AroVersion;
use App\Enums\MatterType;

/**
 * Read-only reference data for the frontend's forms (api-contract section 4).
 *
 * Versions and matter types come from the Order data and the MatterType enum.
 * RULES and ADD-ONS are the contract's catalogue: their codes, schedules and
 * parameters are firm, but the display text, rates and amounts are PLACEHOLDERS
 * until the engine (phase 4) owns them and an advocate signs the wording off
 * (open question Q8). `rate` and `amount` are display-only and stay null here
 * rather than repeat a number the mock invented.
 */
final class OrderReference
{
    private const ALL_SCHEDULES = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

    /** @return list<array{id: string, name: string, commencement_date: string|null, source_notes: string|null}> */
    public function versions(): array
    {
        $versions = AroVersion::query()->where('status', AroVersion::STATUS_PUBLISHED)->orderBy('effective_from')->get();

        // A fresh install has nothing published yet: show what exists, as the calculator does.
        if ($versions->isEmpty()) {
            $versions = AroVersion::query()->orderBy('effective_from')->get();
        }

        return $versions->map(fn (AroVersion $v) => [
            'id' => $v->id,
            'name' => $v->legal_notice,
            'commencement_date' => $v->effective_from?->format('Y-m-d'),
            'source_notes' => $v->source_url,
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function matterTypes(): array
    {
        return array_map(fn (MatterType $type) => [
            'key' => $type->value,
            'label' => $type->label(),
            'schedule_number' => $type->schedule(),
            'default_basis' => $type->defaultBasis(),
            'input_definitions' => $type->inputDefinitions(),
        ], MatterType::cases());
    }

    /** @return list<array<string, mixed>> */
    public function rules(): array
    {
        $special = [['key' => 'amount', 'label' => 'Amount', 'kind' => 'money']];
        $count = fn (string $label): array => [['key' => 'count', 'label' => $label, 'kind' => 'integer']];

        $rule = fn (string $code, string $text, string $effect, array $schedules, array $params = []): array => [
            'code' => $code,
            'citation' => 'Rule '.str_replace('_', '-', substr($code, 1)),
            'short_text' => $text,
            'effect' => $effect,
            'rate' => null,
            'amount' => null,
            'applicable_schedules' => $schedules,
            'params' => $params,
        ];

        return [
            $rule('R4', 'Additional remuneration for exceptional dispatch (advocate and client only).', 'special_fee', self::ALL_SCHEDULES, $special),
            $rule('R5', 'Special fee for exceptional importance or unusual complexity.', 'special_fee', self::ALL_SCHEDULES, $special),
            $rule('R18A', 'Vendor\'s advocate adjustment.', 'percent_reduction', [1]),
            $rule('R29', 'Reduction where the same advocate acts for more than one party.', 'percent_reduction', [1]),
            $rule('R32_44', 'Adjustment on a charge or lease transaction.', 'percent_reduction', [1, 2]),
            $rule('R33', 'Adjustment on a charge.', 'percent_reduction', [1]),
            $rule('R34_36', 'Adjustment on a sale or charge.', 'percent_reduction', [1]),
            $rule('R41', 'Additional fee for each additional party.', 'fixed_add', [1, 2], $count('Number of additional parties')),
            $rule('R46', 'Additional fee per unit.', 'fixed_add', [1], $count('Number of units')),
        ];
    }

    /** @return list<array{code: string, item: string, rule_reference: string, applicable_schedules: list<int>}> */
    public function addOns(): array
    {
        $addOn = fn (string $code, string $item, array $schedules): array => [
            'code' => $code,
            'item' => $item,
            'rule_reference' => 'Rules 19-20',
            'applicable_schedules' => $schedules,
        ];

        return [
            $addOn('stamp_duty', 'Stamp duty', [1, 2, 3]),
            $addOn('searches', 'Searches', [1, 2]),
            $addOn('registration_fees', 'Registration fees', [1, 2, 3, 4]),
            $addOn('land_control_consent', 'Land control board consent', [1]),
            $addOn('title_tracing', 'Tracing of title', [1]),
        ];
    }
}