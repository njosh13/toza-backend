<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
use App\Enums\FirmRole;
use App\Models\Client;
use App\Models\Firm;

/*
 * POST /estimates/calculate and /bills/calculate (api-contract section 5).
 * Amounts are minor units (cents). Expected figures are worked out by hand from the
 * Order's tables so the adapter is checked against the law, not against itself.
 */

function calc(array $body = []): array
{
    return ['matter_type' => 'conveyance', 'matter_date' => '2026-11-05', ...$body];
}

function line_amounts(array $data): array
{
    return array_column($data['lines'], 'amount');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);
});

it('is open to every role and answers 401 to a guest', function (FirmRole $role) {
    $this->actingAsMember($role, $this->firm);

    $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_000_000_00]]))->assertOk();
    $this->postJson('/api/v1/bills/calculate', calc(['inputs' => ['consideration' => 1_000_000_00]]))->assertOk();
})->with(fn () => FirmRole::cases());

it('answers 401 to a guest', function () {
    auth()->logout();

    $this->postJson('/api/v1/estimates/calculate', calc())->assertUnauthorized();
    $this->postJson('/api/v1/bills/calculate', calc())->assertUnauthorized();
});

it('prices a conveyance from the Order and matches the contract shape', function () {
    // KES 12,500,000: 2% of the first 5,000,000 (100,000) + 1.5% of the next 7,500,000 (112,500).
    $response = $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000]]))->assertOk();
    assertContract($response, 'calculationResponse');

    $data = $response->json('data');

    expect($data['schedule'])->toBe(1)
        ->and($data['basis'])->toBe('scale')
        ->and($data['complete'])->toBeTrue()
        ->and($data['missing_inputs'])->toBe([])
        ->and(line_amounts($data))->toBe([212_500_00])
        ->and($data['lines'][0]['base_amount'])->toBe(1_250_000_000)
        ->and($data['lines'][0]['rule_references'])->toBe(['Sch 1, First Scale, para 1'])
        ->and($data['subtotal'])->toBe(212_500_00)
        ->and($data['vat_rate'])->toBe(1600)
        ->and($data['vat_amount'])->toBe(34_000_00)
        ->and($data['total'])->toBe(246_500_00)
        ->and($data['minimum_permitted'])->toBe(212_500_00)
        ->and($data['order_version']['id'])->toBe(AroVersion::current()->id)
        ->and($data['litigation'])->toBeNull()
        ->and($data['explainer'])->not->toBeEmpty();
});

it('is deterministic: the same request gives the same answer', function () {
    $body = calc(['inputs' => ['consideration' => 750_000_000], 'adjustments' => [['rule_code' => 'R29', 'params' => []]]]);

    expect($this->postJson('/api/v1/estimates/calculate', $body)->json())->toBe($this->postJson('/api/v1/estimates/calculate', $body)->json());
});

it('answers 200 with complete=false and the missing paths when a figure is missing', function () {
    $response = $this->postJson('/api/v1/estimates/calculate', calc())->assertOk();
    assertContract($response, 'calculationResponse');

    $data = $response->json('data');

    expect($data['complete'])->toBeFalse()
        ->and($data['missing_inputs'])->toBe(['inputs.consideration'])
        ->and($data['lines'])->toBe([])
        ->and([$data['subtotal'], $data['vat_amount'], $data['total'], $data['minimum_permitted']])->toBe([0, 0, 0, 0]);

    // zero counts as missing too
    $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 0]]))->assertJsonPath('data.missing_inputs', ['inputs.consideration']);
});

it('prices every matter type on the right Schedule', function (string $type, array $inputs, int $schedule, array $expected) {
    $data = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => $type, 'inputs' => $inputs]))->assertOk()->json('data');

    expect($data['schedule'])->toBe($schedule)->and($data['complete'])->toBeTrue()->and(line_amounts($data))->toBe($expected);
    assertContract($this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => $type, 'inputs' => $inputs])), 'calculationResponse');
})->with([
    'conveyance' => ['conveyance', ['consideration' => 1_250_000_000], 1, [212_500_00]],
    // KES 1,200,000 rent: 15% of the first 500,000 (75,000) + 3% of the next 700,000 (21,000).
    'lease' => ['lease', ['annual_rent' => 120_000_000], 2, [96_000_00]],
    'company formation' => ['company_formation', ['nominal_capital' => 100_000_000], 3, [60_000_00]],
    // three classes: 42,000 for the first, 29,000 for each further class.
    'trade mark' => ['trade_mark', ['classes' => 3], 4, [42_000_00, 58_000_00]],
    'one trade mark class by default' => ['trade_mark', [], 4, [42_000_00]],
    // landlord and tenant tribunal, KES 3,000,000, advocate and client costs (the firm's default basis).
    'landlord tenant tribunal' => ['landlord_tenant_tribunal', ['amount_in_dispute' => 300_000_000], 8, [116_250_00]],
    'rent restriction tribunal' => ['rent_restriction_tribunal', ['amount_in_dispute' => 300_000_000], 9, [103_935_00]],
    'other tribunal' => ['other_tribunal', ['amount_in_dispute' => 300_000_000], 11, [90_000_00]],
    'probate grant' => ['probate_administration', ['estate_value' => 2_000_000_000], 10, [240_000_00]],
    // three applications at 42,000 each.
    'patent or design' => ['patent_design', ['applications' => 3], 12, [126_000_00]],
]);

it('has no scale for Schedule 5: the scale basis is blocked, the hourly basis prices it', function () {
    $blocked = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'general_business', 'basis' => 'scale']))->assertOk()->json('data');

    expect($blocked['schedule'])->toBe(5)
        ->and($blocked['complete'])->toBeTrue()
        ->and($blocked['lines'])->toBe([])
        ->and(array_column($blocked['warnings'], 'severity', 'code'))->toBe(['no_scale' => 'block'])
        ->and($blocked['alternatives'][0])->toMatchArray(['method' => 'scale', 'available' => false, 'fee_amount' => null]);

    $hourly = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'general_business', 'hourly' => ['hours' => 10, 'rate' => 500_000]]))->assertOk();
    assertContract($hourly, 'calculationResponse');

    expect($hourly->json('data.basis'))->toBe('schedule5_hourly')
        ->and(line_amounts($hourly->json('data')))->toBe([50_000_00])
        ->and($hourly->json('data.lines.0.schedule'))->toBe(5)
        ->and($hourly->json('data.minimum_permitted'))->toBe(0)
        ->and($hourly->json('data.warnings'))->toBe([]);
});

describe('adjustments', function () {
    $conveyance = fn (array $adjustments, array $extra = []) => calc(['inputs' => ['consideration' => 1_250_000_000], 'adjustments' => $adjustments, ...$extra]);

    it('applies Rule 29 as exactly one-sixth off, and effects add up to the subtotal', function () use ($conveyance) {
        $data = $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R29', 'params' => []]]))->assertOk()->json('data');

        // 212,500 less one sixth (35,416.67, rounded half up to the shilling on the result): 177,083.
        expect($data['adjustments'])->toHaveCount(1)
            ->and($data['adjustments'][0])->toMatchArray(['rule_code' => 'R29', 'citation' => 'Rule 29', 'applied' => true, 'effect_amount' => -35_417_00])
            ->and($data['subtotal'])->toBe(177_083_00)
            ->and($data['subtotal'])->toBe(array_sum(line_amounts($data)) + array_sum(array_column($data['adjustments'], 'effect_amount')))
            ->and($data['minimum_permitted'])->toBe(177_083_00);
    });

    it('applies Rule 18A as a one-third reduction', function () use ($conveyance) {
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R18A', 'params' => []]]))
            ->assertJsonPath('data.adjustments.0.applied', true)
            ->assertJsonPath('data.subtotal', 141_667_00);
    });

    it('adds Rule 41 and Rule 46 per unit, once each', function () use ($conveyance) {
        $data = $this->postJson('/api/v1/estimates/calculate', $conveyance([
            ['rule_code' => 'R41', 'params' => ['count' => 2]],
            ['rule_code' => 'R46', 'params' => ['count' => 1]],
        ]))->assertOk()->json('data');

        // 2 x Sh 250 + 1 x Sh 120
        expect(array_column($data['adjustments'], 'effect_amount'))->toBe([500_00, 120_00])
            ->and($data['subtotal'])->toBe(212_500_00 + 620_00);
    });

    it('adds a special fee under Rule 4 or 5 from the advocate\'s amount, and asks for it when missing', function () use ($conveyance) {
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R5', 'params' => ['amount' => 25_000_00]]]))
            ->assertJsonPath('data.adjustments.0.effect_amount', 25_000_00)
            ->assertJsonPath('data.subtotal', 237_500_00);

        $missing = $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R4', 'params' => []]]))->assertOk()->json('data');

        expect($missing['complete'])->toBeFalse()
            ->and($missing['missing_inputs'])->toBe(['adjustments.0.params.amount'])
            ->and($missing['adjustments'][0]['applied'])->toBeFalse();
    });

    it('does not apply a rule that does not fit the head, or one the Order text has not supplied', function () {
        $lease = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'lease', 'inputs' => ['annual_rent' => 120_000_000], 'adjustments' => [['rule_code' => 'R18A', 'params' => []]]]))->json('data');
        expect($lease['adjustments'][0])->toMatchArray(['applied' => false, 'effect_amount' => 0])->and($lease['subtotal'])->toBe(96_000_00);

        $r33 = $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000], 'adjustments' => [['rule_code' => 'R33', 'params' => []]]]))->json('data');
        expect($r33['adjustments'][0])->toMatchArray(['rule_code' => 'R33', 'applied' => false, 'effect_amount' => 0])
            ->and($r33['adjustments'][0]['explanation'])->toContain('Not yet modelled')
            ->and($r33['subtotal'])->toBe(212_500_00);
    });

    it('applies adjustments to the scale basis only', function () use ($conveyance) {
        $data = $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R29', 'params' => []]], ['basis' => 'negotiated', 'negotiated_fee' => 300_000_00]))->assertOk()->json('data');

        expect($data['adjustments'][0]['applied'])->toBeFalse()->and($data['subtotal'])->toBe(300_000_00);
    });

    it('rejects an unknown or repeated rule code and a malformed parameter', function () use ($conveyance) {
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R999']]))->assertUnprocessable()->assertJsonValidationErrors(['adjustments.0.rule_code']);
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R29'], ['rule_code' => 'R29']]))->assertUnprocessable()->assertJsonValidationErrors(['adjustments.0.rule_code']);
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R41', 'params' => ['count' => 1.5]]]))->assertUnprocessable()->assertJsonValidationErrors(['adjustments.0.params.count']);
        $this->postJson('/api/v1/estimates/calculate', $conveyance([['rule_code' => 'R4', 'params' => ['amount' => -1]]]))->assertUnprocessable()->assertJsonValidationErrors(['adjustments.0.params.amount']);
    });
});

describe('tax', function () {
    it('takes VAT and withholding from the client\'s flags', function () {
        $exempt = Client::factory()->vatExempt()->create(['firm_id' => $this->firm->id]);
        $agent = Client::factory()->withholdingAgent()->create(['firm_id' => $this->firm->id, 'is_vat_exempt' => false]);
        $body = fn (Client $c) => calc(['client_id' => $c->id, 'inputs' => ['consideration' => 1_250_000_000]]);

        $a = $this->postJson('/api/v1/estimates/calculate', $body($exempt))->assertOk()->json('data');
        expect([$a['vat_rate'], $a['vat_amount'], $a['total'], $a['wht_memo_amount']])->toBe([0, 0, 212_500_00, 0]);

        $b = $this->postJson('/api/v1/estimates/calculate', $body($agent))->assertOk()->json('data');
        expect([$b['vat_rate'], $b['wht_memo_rate'], $b['wht_memo_amount']])->toBe([1600, 500, 10_625_00]);
    });

    it('takes the flags from the request for a prospect', function () {
        $data = $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000], 'tax_flags' => ['is_vat_exempt' => true, 'is_withholding_agent' => true]]))->json('data');

        expect([$data['vat_amount'], $data['wht_memo_rate'], $data['wht_memo_amount']])->toBe([0, 500, 10_625_00]);
    });

    it('charges no VAT when the firm is not VAT registered', function () {
        $this->firm->update(['vat_registered' => false]);

        $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000]]))
            ->assertJsonPath('data.vat_rate', 0)->assertJsonPath('data.vat_amount', 0)->assertJsonPath('data.total', 212_500_00);
    });

    it('refuses an unknown client, or another firm\'s client', function () {
        $this->postJson('/api/v1/estimates/calculate', calc(['client_id' => fake()->uuid()]))->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
        $this->postJson('/api/v1/estimates/calculate', calc(['client_id' => Client::factory()->create()->id]))->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
    });
});

describe('hourly and negotiated fees (Rule 3 floor, Rule 22 election)', function () {
    $hourly = fn (int $hours, array $extra = []) => calc(['basis' => 'schedule5_hourly', 'inputs' => ['consideration' => 1_250_000_000], 'hourly' => ['hours' => $hours, 'rate' => 500_000], ...$extra]);

    it('warns about the election and the floor when the hourly fee is below the scale', function () use ($hourly) {
        $response = $this->postJson('/api/v1/estimates/calculate', $hourly(2))->assertOk();
        assertContract($response, 'calculationResponse');
        $data = $response->json('data');

        expect($data['subtotal'])->toBe(10_000_00)
            ->and($data['minimum_permitted'])->toBe(212_500_00)
            ->and(array_column($data['warnings'], 'severity', 'code'))->toBe(['schedule5_election' => 'warning', 'below_minimum' => 'warning'])
            ->and($data['warnings'][1]['rule_reference'])->toBe('Rule 3')
            ->and($data['warnings'][1]['message'])->not->toContain('partner');
    });

    it('blocks in block mode, and says a partner can override', function () use ($hourly) {
        $this->firm->update(['defaults' => ['floor_protection_mode' => 'block']]);

        $warning = collect($this->postJson('/api/v1/estimates/calculate', $hourly(2))->json('data.warnings'))->firstWhere('code', 'below_minimum');

        expect($warning['severity'])->toBe('block')->and($warning['message'])->toContain('A partner can override this with a reason');
    });

    it('does not warn about the floor once the fee reaches the scale', function () use ($hourly) {
        $codes = array_column($this->postJson('/api/v1/estimates/calculate', $hourly(50))->json('data.warnings'), 'code');

        expect($codes)->toBe(['schedule5_election']);
    });

    it('prices a negotiated fee and shows all three alternatives', function () {
        $response = $this->postJson('/api/v1/estimates/calculate', calc(['basis' => 'negotiated', 'inputs' => ['consideration' => 1_250_000_000], 'negotiated_fee' => 300_000_00]))->assertOk();
        assertContract($response, 'calculationResponse');
        $data = $response->json('data');

        expect($data['subtotal'])->toBe(300_000_00)
            ->and(array_column($data['alternatives'], 'method'))->toBe(['scale', 'schedule5_hourly', 'negotiated'])
            ->and($data['alternatives'][0]['fee_amount'])->toBe(212_500_00)
            ->and($data['alternatives'][2]['fee_amount'])->toBe(300_000_00);
    });

    it('lists the missing hourly or negotiated figures', function () {
        $this->postJson('/api/v1/estimates/calculate', calc(['basis' => 'schedule5_hourly']))->assertJsonPath('data.missing_inputs', ['hourly.hours', 'hourly.rate']);
        $this->postJson('/api/v1/estimates/calculate', calc(['basis' => 'schedule5_hourly', 'hourly' => ['hours' => 3]]))->assertJsonPath('data.missing_inputs', ['hourly.rate']);
        $this->postJson('/api/v1/estimates/calculate', calc(['basis' => 'negotiated']))->assertJsonPath('data.missing_inputs', ['negotiated_fee']);
    });

    it('reads the scale as the floor even when the scale inputs are not given', function () {
        $data = $this->postJson('/api/v1/estimates/calculate', calc(['basis' => 'schedule5_hourly', 'hourly' => ['hours' => 2, 'rate' => 500_000]]))->json('data');

        expect($data['complete'])->toBeTrue()->and($data['minimum_permitted'])->toBe(0)->and(array_column($data['warnings'], 'code'))->toBe(['schedule5_election']);
    });
});

describe('quick flows', function () {
    $charge = fn (array $answers, int $secured = 500_000_000) => calc(['inputs' => ['consideration' => $secured], 'flow' => ['kind' => 'charge', 'answers' => $answers]]);

    it('prices a charge on the security scale, with each further security on its own line', function () use ($charge) {
        // KES 5,000,000 secured: 2% of 2.5M (50,000) + 1.75% of 2.5M (43,750) = 93,750.
        // A second security is 25% of that (23,437.50 -> 23,438); a third and later 10% (9,375).
        $data = $this->postJson('/api/v1/estimates/calculate', $charge(['side' => 'grantee', 'charge_type' => 'legal_charge', 'additional_securities' => 2]))->assertOk()->json('data');

        expect(line_amounts($data))->toBe([93_750_00, 23_438_00, 9_375_00])
            ->and($data['subtotal'])->toBe(126_563_00);
    });

    it('halves the fee for the grantor, and prices an equitable mortgage at half with its minimum', function () use ($charge) {
        expect(line_amounts($this->postJson('/api/v1/estimates/calculate', $charge(['side' => 'grantor']))->json('data')))->toBe([46_875_00])
            ->and(line_amounts($this->postJson('/api/v1/estimates/calculate', $charge(['charge_type' => 'equitable_mortgage']))->json('data')))->toBe([46_875_00]);
    });

    it('states its assumption where the answers do not decide the head', function () use ($charge) {
        $data = $this->postJson('/api/v1/estimates/calculate', $charge(['charge_type' => 'discharge']))->json('data');

        $assumption = collect($data['warnings'])->firstWhere('code', 'flow_assumption');
        expect($assumption['severity'])->toBe('info')->and($assumption['message'])->toContain('WITH an undertaking')
            ->and(line_amounts($data))->toBe([23_438_00]);
    });

    it('prices a sale the same for vendor and purchaser', function () {
        foreach (['purchaser', 'vendor'] as $side) {
            expect(line_amounts($this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000], 'flow' => ['kind' => 'conveyance', 'answers' => ['side' => $side]]]))->json('data')))->toBe([212_500_00]);
        }
    });

    it('prices a succession by stage', function () {
        $stage = fn (string $stage) => $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'probate_administration', 'inputs' => ['estate_value' => 2_000_000_000], 'flow' => ['kind' => 'succession', 'answers' => ['stage' => $stage, 'deceased' => 'John Doe']]]))->json('data');

        expect(line_amounts($stage('grant')))->toBe([240_000_00])
            ->and(line_amounts($stage('confirmation')))->toBe([15_000_00])
            ->and(collect($stage('administration')['warnings'])->pluck('code')->all())->toBe(['flow_assumption']);
    });

    it('prices a lease and an incorporation whatever the flow answers', function () {
        $lease = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'lease', 'inputs' => ['annual_rent' => 120_000_000], 'flow' => ['kind' => 'lease', 'answers' => ['agreement' => 'tenancy', 'term_years' => 3]]]))->json('data');
        $company = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'company_formation', 'inputs' => ['nominal_capital' => 100_000_000], 'flow' => ['kind' => 'incorporation', 'answers' => ['company_type' => 'guarantee']]]))->json('data');

        expect(line_amounts($lease))->toBe([96_000_00])->and(line_amounts($company))->toBe([60_000_00]);
    });

    it('answers 422 for a malformed flow', function () {
        $body = ['inputs' => ['consideration' => 1_250_000_000]];

        $this->postJson('/api/v1/estimates/calculate', calc([...$body, 'flow' => ['kind' => 'nonsense', 'answers' => []]]))->assertUnprocessable()->assertJsonValidationErrors(['flow.kind']);
        $this->postJson('/api/v1/estimates/calculate', calc([...$body, 'flow' => ['kind' => 'lease', 'answers' => []]]))->assertUnprocessable()->assertJsonValidationErrors(['flow.kind']);
        $this->postJson('/api/v1/estimates/calculate', calc([...$body, 'flow' => ['answers' => []]]))->assertUnprocessable()->assertJsonValidationErrors(['flow.kind']);
        $this->postJson('/api/v1/estimates/calculate', calc([...$body, 'flow' => ['kind' => 'conveyance']]))->assertUnprocessable()->assertJsonValidationErrors(['flow.answers']);
        $this->postJson('/api/v1/estimates/calculate', calc([...$body, 'flow' => ['kind' => 'conveyance', 'answers' => ['side' => ['x']]]]))->assertUnprocessable()->assertJsonValidationErrors(['flow.answers.side']);
    });
});

describe('litigation (Schedules 6 and 7)', function () {
    $suit = fn (?array $litigation = null, array $extra = []) => calc(['matter_type' => 'high_court_litigation', 'inputs' => ['sum_claimed' => 500_000_000], 'litigation' => $litigation, ...$extra]);

    it('prices the instruction and getting-up fees, with the advocate and client uplift on its own line', function () use ($suit) {
        // KES 5,000,000 sued: instruction 200,000; getting up one third 66,667; party and party 266,667; uplift 50%.
        $response = $this->postJson('/api/v1/estimates/calculate', $suit())->assertOk();
        assertContract($response, 'calculationResponse');
        $data = $response->json('data');

        expect(array_column($data['lines'], 'kind'))->toBe(['instruction_fee', 'getting_up_fee', 'costs_uplift'])
            ->and(line_amounts($data))->toBe([200_000_00, 66_667_00, 133_334_00])
            ->and(array_column($data['lines'], 'running'))->toBe([200_000_00, 266_667_00, 400_001_00])
            ->and($data['subtotal'])->toBe(400_001_00)
            ->and($data['litigation'])->toBe([
                'court_level' => 'high_court', 'rate_schedule' => 6, 'scale' => 'lower', 'costs_basis' => 'advocate_and_client',
                'party_and_party_fee' => 266_667_00, 'advocate_and_client_fee' => 400_001_00, 'rule_58_restricted' => false, 'payment_into_court' => null,
            ]);
    });

    it('leaves out the uplift on party and party costs, and the getting-up fee when switched off', function () use ($suit) {
        $data = $this->postJson('/api/v1/estimates/calculate', $suit(['costs_basis' => 'party_and_party', 'getting_up_fee' => false]))->json('data');

        expect(array_column($data['lines'], 'kind'))->toBe(['instruction_fee'])
            ->and($data['subtotal'])->toBe(200_000_00)
            ->and($data['litigation']['party_and_party_fee'])->toBe(200_000_00)
            ->and($data['litigation']['advocate_and_client_fee'])->toBe(200_000_00);
    });

    it('prices Schedule 7 on the lower scale, or the higher once the order is named', function () {
        $sub = fn (array $litigation) => $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'subordinate_court_litigation', 'inputs' => ['sum_claimed' => 100_000_000], 'litigation' => ['costs_basis' => 'party_and_party', ...$litigation]]))->assertOk()->json('data');

        $lower = $sub(['scale' => 'lower']);
        expect(line_amounts($lower))->toBe([65_000_00])->and($lower['litigation'])->toMatchArray(['court_level' => 'subordinate_court', 'rate_schedule' => 7]);

        $higher = $sub(['scale' => 'higher']);
        expect($higher['complete'])->toBeFalse()->and($higher['missing_inputs'])->toBe(['litigation.higher_scale_order'])->and($higher['litigation']['party_and_party_fee'])->toBeNull();

        $named = $sub(['scale' => 'higher', 'higher_scale_order' => ['reference' => 'Order 2026/123']]);
        expect($named['complete'])->toBeTrue()->and($named['subtotal'])->toBeGreaterThan(65_000_00);
    });

    it('asks for the sum claimed', function () {
        $data = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'high_court_litigation']))->assertOk()->json('data');

        expect($data['missing_inputs'])->toBe(['inputs.sum_claimed'])->and($data['litigation']['party_and_party_fee'])->toBeNull();
    });

    it('prices items on one default head per kind, and says which defaults it chose', function () use ($suit) {
        // Instruction 200,000 + drawing 12 folios x 180 + perusal 10 x 50 + 2 attendances x 1,000 + service 1,400 + other 2 x 750.
        $response = $this->postJson('/api/v1/estimates/calculate', $suit(['costs_basis' => 'party_and_party', 'getting_up_fee' => false, 'items' => [
            ['kind' => 'drawing', 'quantity' => 12, 'description' => 'Defence'],
            ['kind' => 'perusal', 'quantity' => 10],
            ['kind' => 'attendance', 'quantity' => 2],
            ['kind' => 'service', 'quantity' => 1],
            ['kind' => 'other', 'quantity' => 2, 'amount' => 750_00, 'description' => 'Courier'],
        ]]))->assertOk();
        assertContract($response, 'calculationResponse');
        $data = $response->json('data');

        expect(array_column($data['lines'], 'kind'))->toBe(['instruction_fee', 'drawing', 'perusal', 'attendance', 'service', 'other'])
            ->and(line_amounts($data))->toBe([200_000_00, 2_160_00, 500_00, 2_000_00, 1_400_00, 1_500_00])
            ->and($data['subtotal'])->toBe(207_560_00)
            ->and($data['litigation']['party_and_party_fee'])->toBe(207_560_00)
            ->and($data['lines'][1]['description'])->toContain('Defence');

        $codes = array_column($data['warnings'], 'code');
        expect($codes)->toContain('flow_assumption')->not->toContain('litigation_pending');
    });

    it('asks for an amount on an other item, and charges the uplift on the items too', function () use ($suit) {
        $data = $this->postJson('/api/v1/estimates/calculate', $suit(['getting_up_fee' => false, 'items' => [['kind' => 'attendance', 'quantity' => 1], ['kind' => 'other', 'quantity' => 1]]]))->assertOk()->json('data');
        expect($data['complete'])->toBeFalse()->and($data['missing_inputs'])->toBe(['litigation.items.1']);

        $priced = $this->postJson('/api/v1/estimates/calculate', $suit(['getting_up_fee' => false, 'items' => [['kind' => 'attendance', 'quantity' => 1]]]))->assertOk()->json('data');
        // Party and party 201,000; the 50% uplift is 100,500.
        expect($priced['litigation']['party_and_party_fee'])->toBe(201_000_00)->and($priced['subtotal'])->toBe(301_500_00);
    });

    it('prices the certificates on their own lines', function () use ($suit) {
        $certificates = fn (array $c) => $this->postJson('/api/v1/estimates/calculate', $suit(['costs_basis' => 'party_and_party', 'certificates' => $c]))->assertOk()->json('data');

        // Instruction 200,000; getting up 66,667. A second advocate adds 200,000; senior counsel adds one-half of what stands.
        $two = $certificates(['multiple_advocates' => ['reference' => 'Ruling 12']]);
        expect(array_column($two['lines'], 'kind'))->toBe(['instruction_fee', 'getting_up_fee', 'additional_advocate'])
            ->and($two['subtotal'])->toBe(466_667_00)
            ->and(array_column($two['warnings'], 'code'))->toContain('certificate_multiple_advocates');

        $senior = $certificates(['senior_counsel' => ['reference' => 'Ruling 13']]);
        expect($senior['subtotal'])->toBe(366_667_00)->and(array_column($senior['warnings'], 'code'))->toContain('certificate_senior_counsel');

        $both = $certificates(['multiple_advocates' => ['reference' => 'Ruling 12'], 'senior_counsel' => ['reference' => 'Ruling 13']]);
        expect(line_amounts($both))->toBe([200_000_00, 66_667_00, 200_000_00, 200_000_00])->and($both['subtotal'])->toBe(666_667_00);
    });

    it('prices the instruction fee on the amount paid into court and shows both fees', function () use ($suit) {
        // Sum 5,000,000: instruction 200,000. Paid in 2,000,000: 120,000 + 2% of 1,000,000 = 140,000; getting up 46,667.
        $response = $this->postJson('/api/v1/estimates/calculate', $suit(['costs_basis' => 'party_and_party', 'payment_into_court' => ['amount' => 200_000_000]]))->assertOk();
        assertContract($response, 'calculationResponse');
        $data = $response->json('data');

        expect(line_amounts($data))->toBe([140_000_00, 46_667_00])
            ->and($data['litigation']['payment_into_court'])->toBe(['amount' => 200_000_000, 'instruction_fee_on_sum_claimed' => 200_000_00, 'instruction_fee_on_payment' => 140_000_00])
            ->and(array_column($data['warnings'], 'code'))->toContain('payment_into_court');
    });

    it('restricts a High Court matter to the subordinate scale under Rule 58', function () {
        $data = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'high_court_litigation', 'inputs' => ['sum_claimed' => 100_000_000], 'litigation' => ['costs_basis' => 'party_and_party', 'restrict_to_subordinate_scale' => true]]))->assertOk()->json('data');

        expect(line_amounts($data))->toBe([65_000_00])
            ->and($data['litigation'])->toMatchArray(['court_level' => 'high_court', 'rate_schedule' => 7, 'rule_58_restricted' => true])
            ->and(array_column($data['warnings'], 'code'))->toContain('rule_58');
    });

    it('does not apply Schedule 6 provisos to a Schedule 7 matter', function () {
        $data = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'subordinate_court_litigation', 'inputs' => ['sum_claimed' => 100_000_000], 'litigation' => [
            'costs_basis' => 'party_and_party',
            'certificates' => ['senior_counsel' => ['reference' => 'R1']],
            'payment_into_court' => ['amount' => 50_000_000],
            'items' => [['kind' => 'perusal', 'quantity' => 3, 'amount' => 100_00]],
        ]]))->assertOk()->json('data');

        // Instruction 65,000 + three perusals at the amount entered (Schedule 7 has no per-folio rate).
        expect($data['subtotal'])->toBe(65_300_00)
            ->and($data['litigation']['payment_into_court'])->toBeNull()
            ->and(array_column($data['warnings'], 'code'))->toContain('certificate_not_applied', 'payment_into_court');
    });

    it('takes the Rule 3 minimum from the party and party total', function () use ($suit) {
        $data = $this->postJson('/api/v1/estimates/calculate', $suit())->assertOk()->json('data');

        expect($data['subtotal'])->toBe(400_001_00)->and($data['minimum_permitted'])->toBe(266_667_00);
    });

    it('answers 422 for malformed litigation values', function () use ($suit) {
        $this->postJson('/api/v1/estimates/calculate', $suit(['scale' => 'middle']))->assertJsonValidationErrors(['litigation.scale']);
        $this->postJson('/api/v1/estimates/calculate', $suit(['items' => [['kind' => 'nonsense', 'quantity' => 1]]]))->assertJsonValidationErrors(['litigation.items.0.kind']);
        $this->postJson('/api/v1/estimates/calculate', $suit(['items' => [['kind' => 'drawing', 'quantity' => 0]]]))->assertJsonValidationErrors(['litigation.items.0.quantity']);
        $this->postJson('/api/v1/estimates/calculate', $suit(['items' => [['kind' => 'other', 'quantity' => 1, 'amount' => -5]]]))->assertJsonValidationErrors(['litigation.items.0.amount']);
        $this->postJson('/api/v1/estimates/calculate', $suit(['certificates' => ['senior_counsel' => ['note' => 'x']]]))->assertJsonValidationErrors(['litigation.certificates.senior_counsel.reference']);
    });
});

describe('the Order version', function () {
    it('uses the version in force on the matter date, and refuses a date before any version', function () {
        $this->postJson('/api/v1/estimates/calculate', calc(['matter_date' => '2022-12-31', 'inputs' => ['consideration' => 1_250_000_000]]))->assertOk();

        $this->postJson('/api/v1/estimates/calculate', calc(['matter_date' => '2022-12-30', 'inputs' => ['consideration' => 1_250_000_000]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['matter_date']);
    });

    it('defaults the matter date to today in Nairobi', function () {
        $this->postJson('/api/v1/estimates/calculate', ['matter_type' => 'conveyance', 'inputs' => ['consideration' => 1_250_000_000]])->assertOk();
    });

    it('prices on a draft version only while nothing is published', function () {
        AroVersion::query()->update(['status' => 'draft']);

        $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000]]))->assertOk()->assertJsonPath('data.subtotal', 212_500_00);
    });
});

it('answers 422 for malformed values, not for missing ones', function () {
    $body = fn (array $overrides) => $this->postJson('/api/v1/estimates/calculate', calc($overrides));

    $this->postJson('/api/v1/estimates/calculate', [])->assertUnprocessable()->assertJsonValidationErrors(['matter_type']);
    $body(['matter_type' => 'nonsense'])->assertUnprocessable()->assertJsonValidationErrors(['matter_type']);
    $body(['matter_date' => '05/11/2026'])->assertUnprocessable()->assertJsonValidationErrors(['matter_date']);
    $body(['basis' => 'free'])->assertUnprocessable()->assertJsonValidationErrors(['basis']);
    $body(['inputs' => ['consideration' => -5]])->assertUnprocessable()->assertJsonValidationErrors(['inputs.consideration']);
    $body(['inputs' => ['consideration' => 12.5]])->assertUnprocessable()->assertJsonValidationErrors(['inputs.consideration']);
    $body(['inputs' => ['consideration' => 'lots']])->assertUnprocessable()->assertJsonValidationErrors(['inputs.consideration']);
    $body(['matter_type' => 'trade_mark', 'inputs' => ['classes' => 0]])->assertUnprocessable()->assertJsonValidationErrors(['inputs.classes']);
    $body(['add_ons' => ['gold_plating']])->assertUnprocessable()->assertJsonValidationErrors(['add_ons.0']);
    $body(['hourly' => ['hours' => 2, 'rate' => 12.5]])->assertUnprocessable()->assertJsonValidationErrors(['hourly.rate']);
    $body(['hourly' => ['hours' => -1, 'rate' => 100]])->assertUnprocessable()->assertJsonValidationErrors(['hourly.hours']);
    $body(['negotiated_fee' => -1])->assertUnprocessable()->assertJsonValidationErrors(['negotiated_fee']);
    $body(['tax_flags' => ['is_vat_exempt' => 'maybe']])->assertUnprocessable()->assertJsonValidationErrors(['tax_flags.is_vat_exempt']);
});

it('ignores unknown input keys, and lists the add-ons that fit the Schedule with the billed ones ticked', function () {
    $data = $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000, 'colour' => 'red'], 'add_ons' => ['stamp_duty', 'title_tracing']]))->assertOk()->json('data');

    expect(collect($data['add_ons_checklist'])->pluck('billed', 'code')->all())->toBe(['stamp_duty' => true, 'searches' => false, 'registration_fees' => false, 'land_control_consent' => false, 'title_tracing' => true]);

    $lease = $this->postJson('/api/v1/estimates/calculate', calc(['matter_type' => 'lease', 'inputs' => ['annual_rent' => 120_000_000]]))->json('data');
    expect(array_column($lease['add_ons_checklist'], 'code'))->toBe(['stamp_duty', 'searches', 'registration_fees']);
});

describe('POST /bills/calculate', function () {
    it('adds the disbursements to the total, untaxed', function () {
        $response = $this->postJson('/api/v1/bills/calculate', calc([
            'inputs' => ['consideration' => 1_250_000_000],
            'disbursements' => [['description' => 'Stamp duty', 'amount' => 500_000_00], ['description' => 'Searches', 'amount' => 1_000_00]],
        ]))->assertOk();
        assertContract($response, 'billCalculationResponse');

        expect($response->json('data.disbursements_total'))->toBe(501_000_00)
            ->and($response->json('data.total'))->toBe(246_500_00)
            ->and($response->json('data.bill_total'))->toBe(747_500_00);
    });

    it('gives zero disbursements when there are none, and a bill total for an incomplete calculation', function () {
        $data = $this->postJson('/api/v1/bills/calculate', calc())->assertOk()->json('data');

        expect($data['complete'])->toBeFalse()->and($data['disbursements_total'])->toBe(0)->and($data['bill_total'])->toBe(0);
    });

    it('refuses malformed disbursements', function () {
        $this->postJson('/api/v1/bills/calculate', calc(['disbursements' => [['description' => 'x', 'amount' => -1]]]))->assertJsonValidationErrors(['disbursements.0.amount']);
        $this->postJson('/api/v1/bills/calculate', calc(['disbursements' => [['amount' => 10]]]))->assertJsonValidationErrors(['disbursements.0.description']);
        $this->postJson('/api/v1/bills/calculate', calc(['disbursements' => [['description' => 'x', 'amount' => 1.5]]]))->assertJsonValidationErrors(['disbursements.0.amount']);
    });

    it('is ignored on the estimate endpoint', function () {
        $this->postJson('/api/v1/estimates/calculate', calc(['inputs' => ['consideration' => 1_250_000_000], 'disbursements' => [['description' => 'x', 'amount' => 100]]]))
            ->assertOk()->assertJsonMissingPath('data.disbursements_total');
    });
});

it('is rate limited per user', function () {
    foreach (range(1, 60) as $i) {
        $this->postJson('/api/v1/estimates/calculate', calc())->assertOk();
    }

    $this->postJson('/api/v1/estimates/calculate', calc())->assertStatus(429);
});
