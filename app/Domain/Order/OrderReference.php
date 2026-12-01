<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Aro\Models\AroVersion;
use App\Domain\Calculation\RuleCatalogue;
use App\Enums\MatterType;

/**
     * Read-only reference data for the frontend's forms (api-contract section 4).
     *
     * Versions and rules come from the Order data (rules through RuleCatalogue, which pairs
     * each contract code with its engine modifiers); matter types come from the MatterType enum.
     * The ADD-ON catalogue below (Rules 19-20) is still the contract's list: which Schedules each
     * applies to awaits an advocate (open question Q11).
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

        return $versions->map(fn (AroVersion $v) => self::versionPayload($v))->values()->all();
    }

    /** @return array{id: string, name: string, commencement_date: string|null, source_notes: string|null} */
    public static function versionPayload(AroVersion $v): array
    {
        return [
            'id' => $v->id,
            'name' => $v->legal_notice,
            'commencement_date' => $v->effective_from?->format('Y-m-d'),
            'source_notes' => $v->source_url,
        ];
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
        return (new RuleCatalogue)->reference(AroVersion::current());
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