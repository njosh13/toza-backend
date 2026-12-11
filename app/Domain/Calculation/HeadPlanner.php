<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Enums\MatterType;

/**
 * Maps a contract matter type (plus its inputs and quick flow) to the ARO heads
 * the engine prices. All figures live in the Order data; this class only decides
 * WHICH head applies. Where the contract gives no input to choose between heads,
 * it uses the engine's adopted reading and says so (a `flow_assumption` warning or
 * an explainer note) so an advocate can confirm it (open question Q11).
 */
final class HeadPlanner
{
    /** KES 1,000,000 in cents: below this the Schedule 10 item 1(a) brackets are provisional (interpretation I-9). */
    private const SCHEDULE_10_PROVISIONAL_BELOW = 100_000_000;

    public function plan(CalculationInput $in): Plan
    {
        $plan = new Plan;

        // Schedule 5 has no scale: only the hourly or negotiated basis can price it.
        if ($in->matterType === MatterType::GeneralBusiness) {
            return $plan;
        }

        match ($in->matterType) {
            MatterType::Conveyance => $this->conveyance($in, $plan),
            MatterType::Lease => $this->lease($in, $plan),
            MatterType::CompanyFormation => $this->company($in, $plan),
            MatterType::TradeMark => $this->tradeMark($in, $plan),
            MatterType::HighCourtLitigation, MatterType::SubordinateCourtLitigation => $this->litigation($in, $plan),
            MatterType::LandlordTenantTribunal, MatterType::RentRestrictionTribunal, MatterType::OtherTribunal => $this->tribunal($in, $plan),
            MatterType::ProbateAdministration => $this->probate($in, $plan),
            MatterType::PatentDesign => $this->patent($in, $plan),
            MatterType::GeneralBusiness => null,
        };

        return $plan;
    }

    private function conveyance(CalculationInput $in, Plan $plan): void
    {
        $amount = $in->positive('consideration');

        if ($amount === null) {
            $plan->missing('inputs.consideration');

            return;
        }

        $answers = $in->flow['answers'] ?? [];

        if (($in->flow['kind'] ?? null) !== 'charge') {
            // A sale or purchase: Sch 1 First Scale para 1 serves vendor's and purchaser's advocate alike.
            $plan->add(new PlannedLine('S1.SALE', $amount));

            return;
        }

        $grantor = ($answers['side'] ?? 'grantee') === 'grantor';
        $type = (string) ($answers['charge_type'] ?? 'legal_charge');
        $assumed = [];

        [$modifiers, $suffix] = match (true) {
            $type === 'equitable_mortgage' => [['S1.EQUITABLE', 'S1.EQUITABLE.FLOOR'], ' — equitable mortgage'],
            $type === 'discharge' && $grantor => [['S1.GRANTOR.DISCHARGE', 'S1.GRANTOR.DISCHARGE.FLOOR'], ' — discharge by grantor'],
            $type === 'discharge' => [['S1.DISCHARGE.UNDERTAKING', 'S1.DISCHARGE.UNDERTAKING.FLOOR'], ' — discharge'],
            $type === 'additional_security' => [['S1.ADDITIONAL_SECURITY.FIRST'], ' — additional security'],
            $grantor => [['S1.GRANTOR'], " — grantor's advocate"],
            default => [[], ''],
        };

        if ($type === 'discharge' && ! $grantor) {
            $assumed[] = 'a discharge is priced as a discharge WITH an undertaking (para 2(c)(i)); say if it is without one';
        }
        if ($type === 'equitable_mortgage' && $grantor) {
            $assumed[] = "an equitable mortgage is priced as the grantee's advocate would charge it";
        }

        $plan->add(new PlannedLine('S1.SECURITY.GRANTEE', $amount, modifierCodes: $modifiers, labelSuffix: $suffix === '' ? null : $suffix));

        $extra = max(0, (int) ($answers['additional_securities'] ?? 0));
        for ($i = 1; $i <= $extra; $i++) {
            $plan->add(new PlannedLine(
                'S1.SECURITY.GRANTEE',
                $amount,
                modifierCodes: [$i === 1 ? 'S1.ADDITIONAL_SECURITY.FIRST' : 'S1.ADDITIONAL_SECURITY.SUBSEQUENT'],
                labelSuffix: $i === 1 ? ' — second security to the same grantee' : ' — further security to the same grantee',
            ));
        }

        if ($assumed !== []) {
            $plan->warn('flow_assumption', 'info', 'Assumed: '.implode('; ', $assumed).'. An advocate should confirm this.', 'Sch 1, Second Scale');
        }
    }

    private function lease(CalculationInput $in, Plan $plan): void
    {
        $rent = $in->positive('annual_rent');

        if ($rent === null) {
            $plan->missing('inputs.annual_rent');

            return;
        }

        // The contract gives no side for a lease, so the lessor's advocate (para 1, the full scale) is used.
        $plan->add(new PlannedLine('S2.LEASE.PREPARE', $rent));
        $plan->note("Priced as the lessor's advocate (Sch 2, para 1). The lessee's advocate charges half (para 2).");
    }

    private function company(CalculationInput $in, Plan $plan): void
    {
        // Sch 3 para 1 is a fixed minimum; the capital is asked for (the contract requires it) but does not change the fee.
        if ($in->positive('nominal_capital') === null) {
            $plan->missing('inputs.nominal_capital');

            return;
        }

        $plan->add(new PlannedLine('S3.INCORPORATION'));
    }

    private function tradeMark(CalculationInput $in, Plan $plan): void
    {
        $classes = $this->wholeOrDefault($in->inputs['classes'] ?? null, 1);

        $plan->add(new PlannedLine('S4.TM.REGISTER.FIRST'));

        if ($classes > 1) {
            $plan->add(new PlannedLine('S4.TM.REGISTER.SUBSEQUENT', quantity: $classes - 1, labelSuffix: ' — each further class'));
        }

        $plan->note('Each class is priced as one trade mark application.');
    }

    private function litigation(CalculationInput $in, Plan $plan): void
    {
        $sum = $in->positive('sum_claimed');
        $highCourt = $in->matterType === MatterType::HighCourtLitigation;
        $options = $in->litigation ?? [];
        $scale = (string) ($options['scale'] ?? 'lower');
        $costsBasis = (string) ($options['costs_basis'] ?? 'advocate_and_client');
        $rule58 = $highCourt && ! empty($options['restrict_to_subordinate_scale']);

        // Schedule 6 prices a High Court matter; Rule 58 (and any subordinate court matter) uses Schedule 7.
        $sch6 = $highCourt && ! $rule58;
        $sch = $sch6 ? 6 : 7;

        $plan->litigation = [
            'scale' => $scale,
            'costs_basis' => $costsBasis,
            'rate_schedule' => $sch,
            'rule_58' => $rule58,
            'payment' => null,
        ];

        $hasOrder = ! empty($options['higher_scale_order']['reference'] ?? null);

        if ($scale === 'higher' && ! $hasOrder) {
            $plan->missing('litigation.higher_scale_order');
        }

        if ($sum === null) {
            $plan->missing('inputs.sum_claimed');
        }

        if ($sum !== null) {
            $payment = $sch6 ? $this->payment($options) : null;
            $basis = $payment ?? $sum;

            // The matter's stage is not asked for, so the defended table is used (the higher of the two).
            $plan->add($sch6
                ? new PlannedLine('S6.INSTR.DEFENDED', $basis, kind: 'instruction_fee')
                : new PlannedLine('S7.INSTR', $basis, scale: $scale === 'higher' ? 'higher' : 'lower', kind: 'instruction_fee'));

            if ($payment !== null) {
                $plan->litigation['payment'] = ['amount' => $payment, 'sum_claimed' => $sum];
            }

            if ($sch6 && ($options['getting_up_fee'] ?? true)) {
                $plan->add(new PlannedLine('S6.GETTING_UP', kind: 'getting_up_fee', derivesFromInstruction: true));
            }

            $this->certificates($options, $sch6, $plan);

            $plan->note($sch6
                ? 'Priced on the defended table of Sch 6 item 1 (the stage of the suit is not asked for).'
                : 'Priced on Sch 7 item 1.');
        }

        $this->items($options, $sch6, $plan);
        $this->notices($options, $plan, $sch6, $rule58, $scale, $hasOrder);
    }

    /** The amount paid into court when it applies (Sch 6 proviso (v)), else null. */
    private function payment(array $options): ?int
    {
        $amount = $options['payment_into_court']['amount'] ?? null;

        return is_int($amount) && $amount > 0 ? $amount : null;
    }

    /** Sch 6 provisos (ii) and (iii): charged only on the court's certificate (Rules 59 and 60). */
    private function certificates(array $options, bool $sch6, Plan $plan): void
    {
        $two = ! empty($options['certificates']['multiple_advocates']['reference'] ?? null);
        $senior = ! empty($options['certificates']['senior_counsel']['reference'] ?? null);

        if (! $sch6) {
            if ($two || $senior) {
                $plan->warn('certificate_not_applied', 'info', 'The certificates are not applied: provisos (ii) and (iii) belong to Schedule 6 instruction fees, and this matter is priced on Schedule 7.', 'Rules 59, 60');
            }

            return;
        }

        if ($two) {
            $ref = (string) $options['certificates']['multiple_advocates']['reference'];
            $plan->add(new PlannedLine('S6.INSTR.DEFENDED', kind: 'additional_advocate', labelSuffix: ' — certificate for more than one advocate', certificate: 'two_advocates'));
            $plan->warn('certificate_multiple_advocates', 'info', "Certificate for more than one advocate ({$ref}): the instruction fee is doubled.", 'Sch 6 proviso (ii), Rule 59');
        }

        if ($senior) {
            $ref = (string) $options['certificates']['senior_counsel']['reference'];
            $plan->add(new PlannedLine('S6.INSTR.DEFENDED', kind: 'senior_counsel', labelSuffix: ' — certificate for senior counsel', certificate: 'senior_counsel'));
            $plan->warn('certificate_senior_counsel', 'info', "Certificate for senior counsel ({$ref}): the instruction fee is increased by one-half.", 'Sch 6 proviso (iii), Rule 60');
        }
    }

    /**
     * Attendances, drawings, perusals, service and other items. Each kind takes one default head
     * (the advocate confirms it); the Order's own figure is used, never a typed one, except for `other`.
     */
    private function items(array $options, bool $sch6, Plan $plan): void
    {
        $heads = $sch6
            ? ['attendance' => 'S6.ATTEND.REGISTRAR', 'drawing' => 'S6.DRAWING.OTHER', 'perusal' => 'S6.PERUSAL', 'service' => 'S6.SERVICE.LOCAL']
            : ['attendance' => 'S7.ATTEND.MAGISTRATE', 'drawing' => 'S7.AFFIDAVIT', 'perusal' => null, 'service' => 'S7.SERVICE.LOCAL'];

        $assumed = [];

        foreach (array_values(array_filter((array) ($options['items'] ?? []), 'is_array')) as $n => $item) {
            $kind = (string) ($item['kind'] ?? 'other');
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $amount = isset($item['amount']) ? (int) $item['amount'] : 0;
            $suffix = isset($item['description']) && $item['description'] !== '' ? ' — '.$item['description'] : null;
            $head = $heads[$kind] ?? null;

            if ($head !== null) {
                $plan->add(new PlannedLine($head, quantity: $quantity, kind: $kind, labelSuffix: $suffix));
                $assumed[$kind] = true;

                continue;
            }

            // `other`, or a kind the schedule has no head for (perusal under Schedule 7): the advocate's own amount per unit.
            if ($amount <= 0) {
                $plan->missing("litigation.items.{$n}");

                continue;
            }

            $plan->add(new PlannedLine('', quantity: $quantity, kind: $kind, labelSuffix: $suffix, fixedCents: $amount, label: $kind === 'other' ? 'Other item' : ucfirst($kind), schedule: $sch6 ? 6 : 7));

            if ($kind !== 'other') {
                $plan->warn('flow_assumption', 'info', 'Assumed: Schedule 7 has no per-folio rate for '.$kind.'s, so the amount you entered is charged per unit. An advocate should confirm this.', 'Sch 7');
            }
        }

        $defaults = array_filter([
            isset($assumed['attendance']) ? ($sch6 ? 'each attendance as an attendance on the registrar (Sch 6 item 7(a))' : 'each attendance as an attendance on the magistrate (Sch 7 item 6)') : null,
            isset($assumed['drawing']) ? ($sch6 ? 'each drawing as drawing "all other documents", per folio (Sch 6 item 4(d))' : 'each drawing as drawing and filing an affidavit (Sch 7 item 11)') : null,
            isset($assumed['perusal']) ? 'each perusal as perusing pleadings and other documents, per folio (Sch 6 item 8(a))' : null,
            isset($assumed['service']) ? ($sch6 ? 'each service as service within 3 km (Sch 6 item 9(a))' : 'each service as service within 3 km (Sch 7 item 10(i))') : null,
        ]);

        if ($defaults !== []) {
            $plan->warn('flow_assumption', 'info', 'Assumed: '.implode('; ', $defaults).'. An advocate should confirm these.', 'Sch '.($sch6 ? '6' : '7'));
        }
    }

    private function notices(array $options, Plan $plan, bool $sch6, bool $rule58, string $scale, bool $hasOrder): void
    {
        if ($rule58) {
            $plan->warn('rule_58', 'info', 'Rule 58: costs are restricted to the subordinate court scale, so the Schedule 7 rates are used and there is no getting-up fee.', 'Rule 58');
        }

        if ($scale === 'higher' && $hasOrder) {
            $reference = (string) $options['higher_scale_order']['reference'];
            $plan->warn('higher_scale_order', 'info', $sch6
                ? "Higher scale ordered ({$reference}). Schedule 6 has higher rates only for court attendances (item 7(d)), which are not priced here, so the figures shown are unchanged. An advocate should confirm this."
                : "Higher scale ordered ({$reference}): the Schedule 7 instruction fee uses the higher scale.", 'Rule 50A');
        }

        if (! empty($options['payment_into_court']['amount'] ?? null) && $this->payment($options) !== null && $sch6) {
            $plan->warn('payment_into_court', 'info', 'The instruction fee is calculated on the amount paid into court, not the sum claimed. The reductions for a late or refused payment are not applied because acceptance is not asked.', 'Sch 6 proviso (v)');
        } elseif (! empty($options['payment_into_court']['amount'] ?? null)) {
            $plan->warn('payment_into_court', 'info', 'Payment into court is not applied: the proviso belongs to Schedule 6, and this matter is priced on Schedule 7.', 'Sch 6 proviso (v)');
        }
    }

    private function tribunal(CalculationInput $in, Plan $plan): void
    {
        $amount = $in->positive('amount_in_dispute');

        if ($amount === null) {
            $plan->missing('inputs.amount_in_dispute');

            return;
        }

        $code = match ($in->matterType) {
            MatterType::LandlordTenantTribunal => 'S8.INSTR',
            MatterType::RentRestrictionTribunal => 'S9.INSTR',
            default => 'S11.INSTR',
        };

        $plan->add(new PlannedLine($code, $amount, scale: 'lower'));
        $plan->note('Priced on the lower scale; the contract does not ask which scale the tribunal applies.');
    }

    private function probate(CalculationInput $in, Plan $plan): void
    {
        $value = $in->positive('estate_value');

        if ($value === null) {
            $plan->missing('inputs.estate_value');

            return;
        }

        $stage = (string) ($in->flow['answers']['stage'] ?? 'grant');

        if ($stage === 'confirmation') {
            $plan->add(new PlannedLine('S10.CONFIRMATION.UNCONTESTED'));

            return;
        }

        $plan->add(new PlannedLine('S10.GRANT.UNCONTESTED', $value));

        if ($stage === 'administration') {
            $plan->warn('flow_assumption', 'info', 'Assumed: the administration stage is priced as the grant of probate or letters of administration. An advocate should confirm this.', 'Sch 10');
        }

        if ($value <= self::SCHEDULE_10_PROVISIONAL_BELOW) {
            $plan->warn('provisional_scale', 'info', 'The Schedule 10 brackets for estates up to KES 1,000,000 are provisional (interpretation I-9).', 'Sch 10, item 1(a)');
        }
    }

    private function patent(CalculationInput $in, Plan $plan): void
    {
        $plan->add(new PlannedLine('S12.PATENT', quantity: $this->wholeOrDefault($in->inputs['applications'] ?? null, 1)));
        $plan->note('Each application is priced as one patent, utility model or design registration.');
    }

    private function wholeOrDefault(mixed $value, int $default): int
    {
        return is_int($value) && $value >= 1 ? $value : $default;
    }
}
