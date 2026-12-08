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
        $high = $in->matterType === MatterType::HighCourtLitigation;
        $options = $in->litigation ?? [];
        $scale = (string) ($options['scale'] ?? 'lower');
        $costsBasis = (string) ($options['costs_basis'] ?? 'advocate_and_client');

        $plan->litigation = ['scale' => $scale, 'costs_basis' => $costsBasis];

        if ($scale === 'higher' && empty($options['higher_scale_order']['reference'] ?? null)) {
            $plan->missing('litigation.higher_scale_order');
        }

        if ($sum === null) {
            $plan->missing('inputs.sum_claimed');
        }

        if ($sum !== null) {
            // The matter's stage is not asked for, so the defended table is used (the higher of the two).
            $plan->add($high
                ? new PlannedLine('S6.INSTR.DEFENDED', $sum, kind: 'instruction_fee')
                : new PlannedLine('S7.INSTR', $sum, scale: $scale === 'higher' ? 'higher' : 'lower', kind: 'instruction_fee'));

            if ($high && ($options['getting_up_fee'] ?? true)) {
                $plan->add(new PlannedLine('S6.GETTING_UP', kind: 'getting_up_fee', derivesFromInstruction: true));
            }

            $plan->note($high
                ? 'Priced on the defended table of Sch 6 item 1 (the stage of the suit is not asked for).'
                : 'Priced on Sch 7 item 1.');
        }

        $pending = array_filter([
            ! empty($options['items']) ? 'attendances, drawings, perusals and other items' : null,
            ! empty($options['certificates']['multiple_advocates']) || ! empty($options['certificates']['senior_counsel']) ? 'certificates (Rules 59, 60)' : null,
            ! empty($options['payment_into_court']) ? 'payment into court' : null,
            ! empty($options['restrict_to_subordinate_scale']) ? 'Rule 58' : null,
            $high && $scale === 'higher' ? 'the higher scale (Rule 50A)' : null,
        ]);

        if ($pending !== []) {
            $plan->warn('litigation_pending', 'warning', 'Not priced yet: '.implode(', ', $pending).'. The fee shown is the instruction fee'.($high ? ' and getting-up fee' : '').' only.', 'Sch '.($high ? '6' : '7'));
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
