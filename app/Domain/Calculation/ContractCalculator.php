<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Domain\Aro\Engine\CostBasis;
use App\Domain\Aro\Engine\FeeRequest;
use App\Domain\Aro\Models\AroVersion;
use App\Domain\Aro\Services\FeeCalculator;
use App\Domain\Billing\Services\LineRounding;
use App\Domain\Order\OrderReference;
use App\Domain\Tax\Vat\VatCalculator;
use App\Domain\Tax\Vat\WithholdingTaxCalculator;
use App\Enums\MatterType;
use App\Models\Client;
use App\Models\Firm;
use Brick\Money\CurrencyDisplay;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Answers POST /estimates/calculate and /bills/calculate (api-contract section 5).
 * Stateless and deterministic: the same input, matter date and Order version give
 * the same answer. Missing figures are not errors: the answer is complete=false with
 * the missing paths, empty lines and zero totals.
 */
final class ContractCalculator
{
    private const BASES = ['scale', 'schedule5_hourly', 'negotiated'];

    public function __construct(
        private readonly HeadPlanner $planner,
        private readonly ScaleCalculator $scale,
        private readonly OrderVersionResolver $versions,
        private readonly FeeCalculator $engine,
        private readonly OrderReference $reference,
    ) {}

    /** @return array<string, mixed> */
    public function calculate(CalculationInput $in, Firm $firm): array
    {
        $version = $this->versions->forDate($in->matterDate)
            ?? throw new CalculationException('No Order version in the system covers that date.', 'matter_date');

        [$vatExempt, $agent] = $this->taxFlags($in, $firm);
        $schedule = $in->schedule();
        $onScale = $in->basis === 'scale';

        $plan = $this->planner->plan($in);
        // Adjustments only reach the scale fee; for the other bases the scale is read plain, as the Rule 3 floor.
        $scale = $this->scale->run($plan, $onScale ? $in->adjustments : [], $version, $firm);

        $missing = $this->missing($in, $plan, $scale);
        $complete = $missing === [];

        // Rule 3: in litigation the minimum is the party and party total, not the advocate and client figure.
        $scaleFee = $scale->isEmpty() || $plan->missing !== [] ? null : ($scale->partyAndPartyFee ?? $scale->subtotal);
        $minimum = $schedule === 5 || $scaleFee === null ? 0 : $scaleFee;

        $lines = [];
        $subtotal = 0;
        $hourlyFee = $this->hourlyFee($in, $version, $firm);

        if ($complete) {
            [$lines, $subtotal] = match ($in->basis) {
                'scale' => [$scale->lines, $scale->subtotal],
                'schedule5_hourly' => $this->hourlyLine($in, $version, $firm),
                default => $this->negotiatedLine($in),
            };
        }

        $vat = $vatExempt ? 0 : LineRounding::cents(VatCalculator::vat(Money::ofMinor($subtotal, 'KES'))->getMinorAmount()->toInt(), $firm);
        $wht = LineRounding::cents(WithholdingTaxCalculator::expected(Money::ofMinor($subtotal, 'KES'), $agent)->getMinorAmount()->toInt(), $firm);

        $adjustments = $onScale ? $scale->adjustments : array_map(
            fn (array $a) => ['rule_code' => $a['rule_code'], 'citation' => RuleCatalogue::citation($a['rule_code']), 'applied' => false, 'effect_amount' => 0, 'explanation' => 'Adjustments apply to the scale basis only.'],
            $in->adjustments,
        );

        $warnings = $this->warnings($in, $plan, $firm, $complete, $subtotal, $minimum);

        return [
            'schedule' => $schedule,
            'order_version' => OrderReference::versionPayload($version),
            'basis' => $in->basis,
            'complete' => $complete,
            'missing_inputs' => $missing,
            'lines' => $lines,
            'adjustments' => $adjustments,
            'subtotal' => $subtotal,
            'vat_rate' => $vatExempt ? 0 : (int) round((float) VatCalculator::STANDARD_RATE * 10000),
            'vat_amount' => $vat,
            'total' => $subtotal + $vat,
            'wht_memo_rate' => $agent ? (int) round((float) WithholdingTaxCalculator::RATE * 10000) : 0,
            'wht_memo_amount' => $wht,
            'minimum_permitted' => $complete ? $minimum : 0,
            'warnings' => $warnings,
            'alternatives' => $this->alternatives($in, $plan, $complete, $scaleFee, $hourlyFee, $minimum),
            'explainer' => $complete ? $this->explainer($in, $plan, $lines, $adjustments, $minimum, $vat, $wht, $vatExempt, $agent) : [],
            'add_ons_checklist' => $this->checklist($in),
            'litigation' => $this->litigationBlock($in, $plan, $scale, $complete && $onScale),
        ];
    }

    /** @return array{bool, bool} VAT exempt (client exempt, or firm not VAT registered), withholding agent */
    private function taxFlags(CalculationInput $in, Firm $firm): array
    {
        $flags = $in->taxFlags;

        if ($in->clientId !== null) {
            $client = Client::query()->findOrFail($in->clientId);
            $flags = ['is_vat_exempt' => $client->is_vat_exempt, 'is_withholding_agent' => $client->is_withholding_agent];
        }

        return [$flags['is_vat_exempt'] || ! $firm->vat_registered, $flags['is_withholding_agent']];
    }

    /** @return list<string> */
    private function missing(CalculationInput $in, Plan $plan, ScaleResult $scale): array
    {
        return match ($in->basis) {
            'scale' => [...$plan->missing, ...$scale->missing],
            'schedule5_hourly' => array_values(array_filter([
                $this->positiveNumber($in->hourly['hours'] ?? null) ? null : 'hourly.hours',
                $this->positiveNumber($in->hourly['rate'] ?? null) ? null : 'hourly.rate',
            ])),
            default => ($in->negotiatedFee ?? 0) > 0 ? [] : ['negotiated_fee'],
        };
    }

    private function positiveNumber(mixed $value): bool
    {
        return is_numeric($value) && (float) $value > 0;
    }

    private function hourlyFee(CalculationInput $in, AroVersion $version, Firm $firm): ?int
    {
        if (! $this->positiveNumber($in->hourly['hours'] ?? null) || ! $this->positiveNumber($in->hourly['rate'] ?? null)) {
            return null;
        }

        try {
            $computed = $this->engine->minimum(new FeeRequest(
                version: $version,
                itemCode: 'S5.HOURLY',
                quantity: (float) $in->hourly['hours'],
                agreedRate: Money::ofMinor((int) $in->hourly['rate'], 'KES'),
                costBasis: CostBasis::PartyParty,
            ));
        } catch (InvalidArgumentException $e) {
            throw new CalculationException($e->getMessage(), 'hourly', $e);
        }

        return LineRounding::cents($computed->amount->getMinorAmount()->toInt(), $firm);
    }

    /** @return array{list<array<string, mixed>>, int} */
    private function hourlyLine(CalculationInput $in, AroVersion $version, Firm $firm): array
    {
        $amount = $this->hourlyFee($in, $version, $firm) ?? 0;

        $line = [
            'schedule' => 5,
            'description' => 'Time charged at the agreed hourly rate',
            'basis' => sprintf('%s hours × %s', rtrim(rtrim(number_format((float) $in->hourly['hours'], 4, '.', ''), '0'), '.'), $this->kes((int) $in->hourly['rate'])),
            'rate' => null,
            'base_amount' => (int) $in->hourly['rate'],
            'amount' => $amount,
            'kind' => null,
            'running' => null,
            'rule_references' => ['Sch 5 Part I, para 2'],
        ];

        return [[$line], $amount];
    }

    /** @return array{list<array<string, mixed>>, int} */
    private function negotiatedLine(CalculationInput $in): array
    {
        $amount = (int) $in->negotiatedFee;

        return [[[
            'schedule' => 5,
            'description' => 'Negotiated fee',
            'basis' => 'Agreed with the client',
            'rate' => null,
            'base_amount' => null,
            'amount' => $amount,
            'kind' => null,
            'running' => null,
            'rule_references' => [],
        ]], $amount];
    }

    /** @return list<array{code: string, severity: string, message: string, rule_reference: string|null}> */
    private function warnings(CalculationInput $in, Plan $plan, Firm $firm, bool $complete, int $subtotal, int $minimum): array
    {
        $warnings = [];
        $onScale = $in->basis === 'scale';
        $schedule = $in->schedule();

        if ($onScale && $schedule === 5) {
            $warnings[] = ['code' => 'no_scale', 'severity' => 'block', 'message' => 'Schedule 5 has no scale. Choose the hourly rate or a negotiated fee.', 'rule_reference' => 'Sch 5'];
        }

        if (! $onScale && $schedule !== 5) {
            $warnings[] = [
                'code' => 'schedule5_election',
                'severity' => 'warning',
                'message' => "This matter falls under Schedule {$schedule}. Charging on Schedule 5 needs a written election communicated to the client.",
                'rule_reference' => 'Rule 22',
            ];
        }

        if ($complete && ! $onScale && $schedule !== 5 && $minimum > 0 && $subtotal < $minimum) {
            $block = ($firm->settings()['floor_protection_mode'] ?? 'warn') === 'block';
            $warnings[] = [
                'code' => 'below_minimum',
                'severity' => $block ? 'block' : 'warning',
                'message' => sprintf('The fee of %s is below the scale minimum of %s.%s', $this->kes($subtotal), $this->kes($minimum), $block ? ' A partner can override this with a reason.' : ''),
                'rule_reference' => 'Rule 3',
            ];
        }

        if ($onScale) {
            foreach ($plan->warnings as $warning) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    /** @return list<array<string, mixed>> */
    private function alternatives(CalculationInput $in, Plan $plan, bool $complete, ?int $scaleFee, ?int $hourlyFee, int $minimum): array
    {
        $floor = $complete ? $minimum : 0;
        $schedule = $in->schedule();

        return [
            [
                'method' => 'scale',
                'label' => 'Scale fee',
                'available' => $schedule !== 5,
                'fee_amount' => $schedule === 5 || ! $complete ? null : $scaleFee,
                'minimum_permitted' => $floor,
                'rule_reference' => $schedule === 5 ? null : "Schedule {$schedule}",
                'note' => $schedule === 5 ? 'Schedule 5 has no scale.' : null,
            ],
            [
                'method' => 'schedule5_hourly',
                'label' => 'Schedule 5 hourly rate',
                'available' => true,
                'fee_amount' => $complete ? $hourlyFee : null,
                'minimum_permitted' => $floor,
                'rule_reference' => 'Sch 5 Part I, para 2',
                'note' => $schedule === 5 ? null : 'Needs a written election (Rule 22) and may not fall below the scale fee.',
            ],
            [
                'method' => 'negotiated',
                'label' => 'Negotiated fee',
                'available' => true,
                'fee_amount' => $complete && ($in->negotiatedFee ?? 0) > 0 ? $in->negotiatedFee : null,
                'minimum_permitted' => $floor,
                'rule_reference' => null,
                'note' => $schedule === 5 ? null : 'May not fall below the scale fee.',
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $adjustments
     * @return list<array{text: string, rule_references: list<string>}>
     */
    private function explainer(CalculationInput $in, Plan $plan, array $lines, array $adjustments, int $minimum, int $vat, int $wht, bool $vatExempt, bool $agent): array
    {
        $out = [];

        foreach ($lines as $line) {
            $out[] = [
                'text' => sprintf('%s: %s = %s.', $line['description'], $line['basis'], $this->kes($line['amount'])),
                'rule_references' => $line['rule_references'],
            ];
        }

        foreach ($adjustments as $adjustment) {
            if ($adjustment['applied']) {
                $out[] = ['text' => $adjustment['explanation'], 'rule_references' => [$adjustment['citation']]];
            }
        }

        if ($in->basis === 'scale') {
            foreach ($plan->notes as $note) {
                $out[] = ['text' => $note, 'rule_references' => []];
            }
        }

        if ($in->schedule() !== 5 && $minimum > 0) {
            $out[] = ['text' => sprintf('Rule 3: the fee may not be less than the scale fee of %s.', $this->kes($minimum)), 'rule_references' => ['Rule 3']];
        }

        $out[] = [
            'text' => $vatExempt ? 'No VAT is charged.' : sprintf('VAT at 16%% on the fee comes to %s.', $this->kes($vat)),
            'rule_references' => ['VAT Act 2013'],
        ];

        if ($agent) {
            $out[] = ['text' => sprintf('The client is a withholding agent: 5%% withholding tax of %s is deducted when it pays.', $this->kes($wht)), 'rule_references' => ['Income Tax Act s.35']];
        }

        return $out;
    }

    /** @return list<array{code: string, item: string, rule_reference: string, billed: bool}> */
    private function checklist(CalculationInput $in): array
    {
        $schedule = $in->schedule();

        return array_values(array_map(
            fn (array $a) => ['code' => $a['code'], 'item' => $a['item'], 'rule_reference' => $a['rule_reference'], 'billed' => in_array($a['code'], $in->addOns, true)],
            array_filter($this->reference->addOns(), fn (array $a) => in_array($schedule, $a['applicable_schedules'], true)),
        ));
    }

    /** @return array<string, mixed>|null */
    private function litigationBlock(CalculationInput $in, Plan $plan, ScaleResult $scale, bool $priced): ?array
    {
        if (! in_array($in->matterType, [MatterType::HighCourtLitigation, MatterType::SubordinateCourtLitigation], true)) {
            return null;
        }

        $high = $in->matterType === MatterType::HighCourtLitigation;
        $options = $plan->litigation ?? ['scale' => 'lower', 'costs_basis' => 'advocate_and_client', 'rate_schedule' => $high ? 6 : 7, 'rule_58' => false];

        return [
            'court_level' => $high ? 'high_court' : 'subordinate_court',
            'rate_schedule' => $options['rate_schedule'],
            'scale' => $options['scale'],
            'costs_basis' => $options['costs_basis'],
            'party_and_party_fee' => $priced ? $scale->partyAndPartyFee : null,
            'advocate_and_client_fee' => $priced ? $scale->advocateAndClientFee : null,
            'rule_58_restricted' => $options['rule_58'],
            'payment_into_court' => $priced ? $scale->payment : null,
        ];
    }

    private function kes(int $cents): string
    {
        return Money::ofMinor($cents, 'KES')->formatToLocale('en_KE', CurrencyDisplay::Code);
    }
}
