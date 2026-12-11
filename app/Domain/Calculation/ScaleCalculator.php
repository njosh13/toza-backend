<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Domain\Aro\Engine\Computed;
use App\Domain\Aro\Engine\CostBasis;
use App\Domain\Aro\Engine\FeeRequest;
use App\Domain\Aro\Models\AroItem;
use App\Domain\Aro\Models\AroModifier;
use App\Domain\Aro\Models\AroVersion;
use App\Domain\Aro\Services\FeeCalculator;
use App\Domain\Billing\Services\LineRounding;
use App\Models\Firm;
use Brick\Math\RoundingMode;
use Brick\Money\CurrencyDisplay;
use Brick\Money\Money;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Prices a plan through the ARO engine and tries each adjustment rule in turn.
 * An adjustment's effect is the change it makes to the total, so the effects
 * always add up to (subtotal - sum of the fee lines).
 *
 * Every line is rounded half up to the whole shilling (interpretation I-7, unless
 * the firm keeps cents), and the totals are sums of rounded lines.
 */
final class ScaleCalculator
{
    public function __construct(private readonly FeeCalculator $calculator) {}

    /** @param  list<array{rule_code: string, params: array<string, int>}>  $adjustments */
    public function run(Plan $plan, array $adjustments, AroVersion $version, Firm $firm): ScaleResult
    {
        if ($plan->lines === []) {
            return new ScaleResult(
                adjustments: array_map(fn (array $a) => $this->skipped($a['rule_code'], 'There is no scale fee to adjust.'), $adjustments),
            );
        }

        $litigation = $plan->litigation !== null;
        $costBasis = $litigation ? CostBasis::PartyParty : CostBasis::from($firm->default_cost_basis);

        $items = AroItem::query()->whereBelongsTo($version, 'version')->whereIn('code', array_values(array_filter(array_unique(array_map(fn (PlannedLine $l) => $l->itemCode, $plan->lines)))))->get()->keyBy('code');
        $modifiers = AroModifier::query()->whereBelongsTo($version, 'version')->whereIn('code', $this->allModifierCodes($plan, $adjustments))->get()->keyBy('code');

        /** @var array<int, list<string>> $extra */
        $extra = [];
        /** @var array<string, Money> $amounts */
        $amounts = [];

        $price = function (int $i) use ($plan, $version, $costBasis, &$extra, &$amounts, $firm): Computed {
            $line = $plan->lines[$i];

            if ($line->fixedCents !== null) {
                return $this->fixed($line);
            }

            if ($line->certificate !== null) {
                return $this->certificate($plan, $i, $version, $firm, $costBasis);
            }

            return $this->price($line, $version, [...$line->modifierCodes, ...($extra[$i] ?? [])], $amounts, $costBasis, $line->derivesFromInstruction ? $this->instructionFee($plan, $i, $version, $firm, $costBasis) : null);
        };

        $total = function () use ($plan, $price, $firm): int {
            return array_sum(array_map(fn (int $i) => LineRounding::cents($price($i)->amount->getMinorAmount()->toInt(), $firm), array_keys($plan->lines)));
        };

        // Base lines: the head as the planner chose it, before the user's adjustments.
        $lines = [];
        foreach ($plan->lines as $i => $line) {
            $computed = $price($i);
            $item = $items[$line->itemCode] ?? null;

            $lines[] = [
                'schedule' => $line->schedule ?? $item?->schedule,
                'description' => ($line->label ?? $item?->label).($line->labelSuffix ?? ''),
                'basis' => implode('; ', array_map(fn (array $s) => $s['description'], $computed->toArray()['steps'])),
                'rate' => null,
                'base_amount' => $line->basisCents,
                'amount' => LineRounding::cents($computed->amount->getMinorAmount()->toInt(), $firm),
                'kind' => $line->kind,
                'running' => null,
                'rule_references' => $line->fixedCents !== null ? [] : array_values(array_unique(array_filter([
                    $line->certificate === null ? $item?->rule_reference : ($line->certificate === 'two_advocates' ? 'Sch 6 proviso (ii)' : 'Sch 6 proviso (iii)'),
                    ...array_map(fn (string $code) => $modifiers[$code]->rule_reference ?? null, $line->modifierCodes),
                ]))),
            ];
        }

        $baseTotal = array_sum(array_column($lines, 'amount'));
        $previous = $baseTotal;
        $results = [];
        $missing = [];

        foreach ($adjustments as $n => $adjustment) {
            $code = $adjustment['rule_code'];
            $params = $adjustment['params'];
            $effect = RuleCatalogue::effect($code);

            if (RuleCatalogue::modifierCodes($code) === []) {
                $results[] = $this->skipped($code, 'Not yet modelled: the text of this rule has not been supplied by an advocate, so it is not applied.');

                continue;
            }

            $unit = null;

            if (RuleCatalogue::param($code) !== null) {
                $unit = $this->unitAmount($code, $params, $modifiers);

                if ($unit === null) {
                    $missing[] = "adjustments.{$n}.params.".RuleCatalogue::param($code);
                    $results[] = $this->skipped($code, $effect === 'special_fee' ? 'Enter the amount to charge.' : 'Enter how many.');

                    continue;
                }

                if ($unit->isZero()) {
                    $results[] = $this->skipped($code, 'Nothing to add.');

                    continue;
                }
            }

            $targets = $this->targets($plan, $code, $modifiers);

            if ($targets === []) {
                $results[] = $this->skipped($code, 'This rule does not apply to the head being charged.');

                continue;
            }

            foreach ($targets as $i => $codes) {
                $extra[$i] = [...($extra[$i] ?? []), ...$codes];

                foreach ($codes as $modifierCode) {
                    if ($unit !== null && $modifiers[$modifierCode]->op === 'add') {
                        $amounts[$modifierCode] = $unit;
                    }
                }
            }

            $now = $total();
            $results[] = [
                'rule_code' => $code,
                'citation' => RuleCatalogue::citation($code),
                'applied' => true,
                'effect_amount' => $now - $previous,
                'explanation' => $this->explain($code, $targets, $modifiers, $now - $previous),
            ];
            $previous = $now;
        }

        $subtotal = $previous;
        $partyAndParty = null;
        $advocateAndClient = null;

        if ($litigation) {
            $partyAndParty = $baseTotal;
            $uplift = $plan->litigation['costs_basis'] === 'advocate_and_client'
                ? LineRounding::cents(Money::ofMinor($baseTotal, 'KES')->multipliedBy('0.5', RoundingMode::HalfUp)->getMinorAmount()->toInt(), $firm)
                : 0;
            $advocateAndClient = $baseTotal + (int) ($uplift ?? 0);

            if ($uplift > 0) {
                $lines[] = [
                    'schedule' => $lines[0]['schedule'],
                    'description' => 'Advocate and client costs: party and party fees increased by 50%',
                    'basis' => '50% of the party and party fees',
                    'rate' => null,
                    'base_amount' => $baseTotal,
                    'amount' => $uplift,
                    'kind' => 'costs_uplift',
                    'running' => null,
                    'rule_references' => ['Sch 6, 7 Part B'],
                ];
                $subtotal += $uplift;
            }

            $running = 0;
            foreach ($lines as &$line) {
                $running += $line['amount'];
                $line['running'] = $running;
            }
            unset($line);
        }

        return new ScaleResult($lines, $results, $subtotal, $missing, $partyAndParty, $advocateAndClient, $litigation ? $this->payment($plan, $version, $firm, $costBasis) : null);
    }

    /**
     * @param  list<string>  $modifierCodes
     * @param  array<string, Money>  $amounts
     */
    private function price(PlannedLine $line, AroVersion $version, array $modifierCodes, array $amounts, CostBasis $costBasis, ?Money $instructionFee): Computed
    {
        $own = array_intersect_key($amounts, array_flip($modifierCodes));

        try {
            return $this->calculator->minimum(new FeeRequest(
                version: $version,
                itemCode: $line->itemCode,
                basis: $line->basisCents === null ? null : Money::ofMinor($line->basisCents, 'KES'),
                quantity: $line->quantity,
                scale: $line->scale,
                modifierCodes: array_values(array_unique($modifierCodes)),
                modifierAmounts: $own,
                costBasis: $costBasis,
                instructionFee: $instructionFee,
            ));
        } catch (InvalidArgumentException $e) {
            throw new CalculationException($e->getMessage(), previous: $e);
        }
    }

    /** An `other` item: the advocate's amount per unit, times the quantity. */
    private function fixed(PlannedLine $line): Computed
    {
        $quantity = max(1, (int) $line->quantity);

        return Computed::zero()->add(
            'Advocate-stated',
            $quantity === 1 ? 'amount entered by the advocate' : sprintf('amount entered by the advocate × %d', $quantity),
            Money::ofMinor((int) $line->fixedCents * $quantity, 'KES'),
        );
    }

    /**
     * Sch 6 provisos (ii) and (iii), shown as their own lines: a second advocate adds one more instruction fee;
     * senior counsel adds one-half of the fee as it stands (so, with both, one-half of the doubled fee).
     */
    private function certificate(Plan $plan, int $index, AroVersion $version, Firm $firm, CostBasis $costBasis): Computed
    {
        $instruction = $this->instructionFee($plan, $index, $version, $firm, $costBasis);
        $line = $plan->lines[$index];

        if ($line->certificate === 'two_advocates') {
            return Computed::zero()->add('Sch 6 proviso (ii)', 'a second advocate: one more instruction fee', $instruction);
        }

        $doubled = array_filter($plan->lines, fn (PlannedLine $l) => $l->certificate === 'two_advocates') !== [];
        $base = $doubled ? $instruction->multipliedBy(2) : $instruction;

        return Computed::zero()->add('Sch 6 proviso (iii)', 'senior counsel: one-half more', $base->multipliedBy('0.5', RoundingMode::HalfUp));
    }

    /**
     * The instruction fee both ways when money was paid into court (Sch 6 proviso (v)).
     *
     * @return array{amount: int, instruction_fee_on_sum_claimed: int, instruction_fee_on_payment: int}|null
     */
    private function payment(Plan $plan, AroVersion $version, Firm $firm, CostBasis $costBasis): ?array
    {
        $payment = $plan->litigation['payment'] ?? null;

        if ($payment === null) {
            return null;
        }

        foreach ($plan->lines as $line) {
            if ($line->kind !== 'instruction_fee') {
                continue;
            }

            $onSum = new PlannedLine($line->itemCode, $payment['sum_claimed'], scale: $line->scale, kind: 'instruction_fee');
            $fee = fn (PlannedLine $l) => LineRounding::cents($this->price($l, $version, [], [], $costBasis, null)->amount->getMinorAmount()->toInt(), $firm);

            return [
                'amount' => $payment['amount'],
                'instruction_fee_on_sum_claimed' => $fee($onSum),
                'instruction_fee_on_payment' => $fee($line),
            ];
        }

        return null;
    }

    /** One-third getting-up fees are priced on the instruction fee line above them, before the user's adjustments. */
    private function instructionFee(Plan $plan, int $index, AroVersion $version, Firm $firm, CostBasis $costBasis): Money
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if ($plan->lines[$i]->kind === 'instruction_fee') {
                $computed = $this->price($plan->lines[$i], $version, $plan->lines[$i]->modifierCodes, [], $costBasis, null);

                return Money::ofMinor(LineRounding::cents($computed->amount->getMinorAmount()->toInt(), $firm), 'KES');
            }
        }

        throw new CalculationException('A getting-up fee needs an instruction fee line.');
    }

    /**
     * The money a rule adds (per unit times count, or the advocate's amount), or null when the figure is missing.
     *
     * @param  array<string, int>  $params
     * @param  Collection<string, AroModifier>  $modifiers
     */
    private function unitAmount(string $code, array $params, $modifiers): ?Money
    {
        $param = (string) RuleCatalogue::param($code);

        if (! array_key_exists($param, $params)) {
            return null;
        }

        $value = (int) $params[$param];

        if ($param === 'amount') {
            return Money::ofMinor($value, 'KES');
        }

        $perUnit = (int) ($modifiers[RuleCatalogue::modifierCodes($code)[0]]->value ?? 0);

        return Money::ofMinor($perUnit * $value, 'KES');
    }

    /**
     * Which lines take the rule, and which of its modifiers apply to each. Percentage rules reach every
     * line they fit; an amount to add is charged once, on the first line it fits.
     *
     * @param  Collection<string, AroModifier>  $modifiers
     * @return array<int, list<string>>
     */
    private function targets(Plan $plan, string $code, $modifiers): array
    {
        $once = RuleCatalogue::effect($code) !== 'percent_reduction';
        $targets = [];

        foreach ($plan->lines as $i => $line) {
            if ($line->derivesFromInstruction || $line->certificate !== null || $line->fixedCents !== null) {
                continue;
            }

            $fits = array_values(array_filter(
                RuleCatalogue::modifierCodes($code),
                fn (string $m) => isset($modifiers[$m]) && ($modifiers[$m]->applies_to_codes === null || in_array($line->itemCode, $modifiers[$m]->applies_to_codes, true)),
            ));

            if ($fits === []) {
                continue;
            }

            $targets[$i] = $fits;

            if ($once) {
                break;
            }
        }

        return $targets;
    }

    /**
     * @param  array<int, list<string>>  $targets
     * @param  Collection<string, AroModifier>  $modifiers
     */
    private function explain(string $code, array $targets, $modifiers, int $effect): string
    {
        $first = $modifiers[array_values($targets)[0][0]];
        $sign = $effect < 0 ? 'reduces' : 'adds';

        return sprintf('%s (%s) %s the fee by %s.', $first->label, $first->rule_reference, $sign, $this->kes(abs($effect)));
    }

    /** @return array{rule_code: string, citation: string, applied: false, effect_amount: 0, explanation: string} */
    private function skipped(string $code, string $why): array
    {
        return ['rule_code' => $code, 'citation' => RuleCatalogue::citation($code), 'applied' => false, 'effect_amount' => 0, 'explanation' => $why];
    }

    /**
     * @param  list<array{rule_code: string, params: array<string, int>}>  $adjustments
     * @return list<string>
     */
    private function allModifierCodes(Plan $plan, array $adjustments): array
    {
        return array_values(array_unique([
            ...array_merge(...array_map(fn (PlannedLine $l) => $l->modifierCodes, $plan->lines)),
            ...array_merge([], ...array_map(fn (array $a) => RuleCatalogue::modifierCodes($a['rule_code']), $adjustments)),
        ]));
    }

    private function kes(int $cents): string
    {
        return Money::ofMinor($cents, 'KES')->formatToLocale('en_KE', CurrencyDisplay::Code);
    }
}
