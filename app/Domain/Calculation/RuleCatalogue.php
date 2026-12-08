<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Domain\Aro\Models\AroModifier;
use App\Domain\Aro\Models\AroVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The contract's adjustment rule codes (api-contract sections 4 and 5), tied to
 * the engine's modifiers. The legal content (wording, fractions, amounts) is
 * always read from the Order data in the database; only the pairing of a
 * contract code to the modifiers that carry it lives here.
 *
 * R33 has no modifier in the seeded Order text. It is listed so the frontend can
 * show it, and is never applied (explanation says so) until an advocate supplies
 * the rule (open question Q11).
 */
final class RuleCatalogue
{
    public const ALL_SCHEDULES = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

    /**
     * @var array<string, array{citation: string, effect: string, modifiers: list<string>, schedules: list<int>, param: string|null}>
     */
    private const RULES = [
        'R4' => ['citation' => 'Rule 4', 'effect' => 'special_fee', 'modifiers' => ['P4.EXCEPTIONAL_DISPATCH'], 'schedules' => self::ALL_SCHEDULES, 'param' => 'amount'],
        'R5' => ['citation' => 'Rule 5', 'effect' => 'special_fee', 'modifiers' => ['P5.SPECIAL_FEE'], 'schedules' => self::ALL_SCHEDULES, 'param' => 'amount'],
        'R18A' => ['citation' => 'Rule 18A', 'effect' => 'percent_reduction', 'modifiers' => ['S1.VENDOR_NO_AGREEMENT'], 'schedules' => [1], 'param' => null],
        'R29' => ['citation' => 'Rule 29', 'effect' => 'percent_reduction', 'modifiers' => ['S1.BOTH_VENDOR_PURCHASER'], 'schedules' => [1], 'param' => null],
        'R32_44' => ['citation' => 'Rule 32-44', 'effect' => 'percent_reduction', 'modifiers' => ['S1.PRINTED_FORM', 'S1.PRINTED_FORM.HALF_FLOOR', 'S2.PRINTED_FORM'], 'schedules' => [1, 2], 'param' => null],
        'R33' => ['citation' => 'Rule 33', 'effect' => 'engine_defined', 'modifiers' => [], 'schedules' => [1], 'param' => null],
        'R34_36' => ['citation' => 'Rule 34-36', 'effect' => 'percent_reduction', 'modifiers' => ['S1.MORTGAGE_WITH_CONVEYANCE.SAME_ADVOCATE'], 'schedules' => [1], 'param' => null],
        'R41' => ['citation' => 'Rule 41', 'effect' => 'fixed_add', 'modifiers' => ['S1.ADDITIONAL_PARTY_APPROVAL'], 'schedules' => [1], 'param' => 'count'],
        'R46' => ['citation' => 'Rule 46', 'effect' => 'fixed_add', 'modifiers' => ['S1.JOINING_PARTY.CONCURRENCE'], 'schedules' => [1, 2], 'param' => 'count'],
    ];

    private const NO_ORDER_LOADED = 'Order data not loaded; seed the catalogue to see the rule text.';

    private const NOT_MODELLED = 'Not yet modelled: the text of this rule has not been supplied by an advocate, so it is never applied.';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::RULES);
    }

    public static function has(string $code): bool
    {
        return isset(self::RULES[$code]);
    }

    public static function citation(string $code): string
    {
        return self::RULES[$code]['citation'];
    }

    public static function effect(string $code): string
    {
        return self::RULES[$code]['effect'];
    }

    /** "count" for per-unit rules, "amount" for special fees, null for percentage rules. */
    public static function param(string $code): ?string
    {
        return self::RULES[$code]['param'];
    }

    /** @return list<string> engine modifier codes that carry this rule */
    public static function modifierCodes(string $code): array
    {
        return self::RULES[$code]['modifiers'];
    }

    /**
     * Reference data for GET /order/rules. `rate` (basis points) and `amount`
     * (cents per unit) come from the Order data, and are null when no version
     * is loaded or the rule has no single figure.
     *
     * @return list<array<string, mixed>>
     */
    public function reference(?AroVersion $version): array
    {
        $modifiers = $version === null
            ? collect()
            : AroModifier::query()->whereBelongsTo($version, 'version')->whereIn('code', array_merge(...array_column(self::RULES, 'modifiers')))->get()->keyBy('code');

        $out = [];

        foreach (self::RULES as $code => $rule) {
            $first = $modifiers->get($rule['modifiers'][0] ?? '');

            $out[] = [
                'code' => $code,
                'citation' => $rule['citation'],
                'short_text' => $first?->label ?? ($rule['modifiers'] === [] ? self::NOT_MODELLED : self::NO_ORDER_LOADED),
                'effect' => $rule['effect'],
                'rate' => $rule['effect'] === 'percent_reduction' && $first !== null ? self::reductionBasisPoints($first->value) : null,
                'amount' => $rule['effect'] === 'fixed_add' && $first !== null ? (int) $first->value : null,
                'applicable_schedules' => $rule['schedules'],
                'params' => $this->params($rule['param']),
            ];
        }

        return $out;
    }

    /** A multiplier of 0.8333… is a reduction of 16.67%, i.e. 1667 basis points. */
    public static function reductionBasisPoints(string $multiplier): int
    {
        return BigDecimal::one()->minus($multiplier)->multipliedBy(10000)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** @return list<array{key: string, label: string, kind: string}> */
    private function params(?string $param): array
    {
        return match ($param) {
            'amount' => [['key' => 'amount', 'label' => 'Amount', 'kind' => 'money']],
            'count' => [['key' => 'count', 'label' => 'Number of additional parties or units', 'kind' => 'integer']],
            default => [],
        };
    }
}
