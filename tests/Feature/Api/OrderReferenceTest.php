<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
use App\Enums\FirmRole;
use App\Enums\MatterType;

beforeEach(function () {
    seedPublishedAro();
    $this->actingAsMember(FirmRole::Associate);
});

it('is open to every signed-in user, and 401 to a guest', function (string $path) {
    $this->getJson("/api/v1/order/{$path}")->assertOk()->assertJsonStructure(['data']);

    auth()->logout();
    $this->getJson("/api/v1/order/{$path}")->assertUnauthorized();
})->with(['versions', 'matter-types', 'rules', 'addons']);

it('lists the published Order versions', function () {
    $this->getJson('/api/v1/order/versions')->assertOk()
        ->assertJsonStructure(['data' => [['id', 'name', 'commencement_date', 'source_notes']]])
        ->assertJsonPath('data.0.id', AroVersion::current()->id)
        ->assertJsonPath('data.0.commencement_date', AroVersion::current()->effective_from->format('Y-m-d'));
});

it('lists a draft version only while nothing is published', function () {
    AroVersion::query()->update(['status' => 'draft']);

    $this->getJson('/api/v1/order/versions')->assertOk()->assertJsonCount(1, 'data');
});

it('describes every matter type with its Schedule, basis and inputs', function () {
    $types = collect($this->getJson('/api/v1/order/matter-types')->assertOk()->json('data'))->keyBy('key');

    expect($types->keys()->all())->toBe(array_column(MatterType::cases(), 'value'))
        ->and($types->pluck('schedule_number', 'key')->all())->toBe([
            'conveyance' => 1, 'lease' => 2, 'company_formation' => 3, 'trade_mark' => 4, 'general_business' => 5,
            'high_court_litigation' => 6, 'subordinate_court_litigation' => 7, 'landlord_tenant_tribunal' => 8,
            'rent_restriction_tribunal' => 9, 'probate_administration' => 10, 'other_tribunal' => 11, 'patent_design' => 12,
        ]);
});

it('uses the hourly basis for Schedule 5 and the scale for every other', function () {
    foreach ($this->getJson('/api/v1/order/matter-types')->json('data') as $type) {
        expect($type['default_basis'])->toBe($type['schedule_number'] === 5 ? 'schedule5_hourly' : 'scale', $type['key']);
    }
});

it('gives each matter type the input the contract names', function () {
    $inputs = collect($this->getJson('/api/v1/order/matter-types')->json('data'))
        ->mapWithKeys(fn (array $t) => [$t['key'] => collect($t['input_definitions'])->pluck('kind', 'key')->all()]);

    expect($inputs['conveyance'])->toBe(['consideration' => 'money'])
        ->and($inputs['lease'])->toBe(['annual_rent' => 'money'])
        ->and($inputs['company_formation'])->toBe(['nominal_capital' => 'money'])
        ->and($inputs['trade_mark'])->toBe(['classes' => 'integer'])
        ->and($inputs['general_business'])->toBe([])
        ->and($inputs['high_court_litigation'])->toBe(['sum_claimed' => 'money'])
        ->and($inputs['subordinate_court_litigation'])->toBe(['sum_claimed' => 'money'])
        ->and($inputs['landlord_tenant_tribunal'])->toBe(['amount_in_dispute' => 'money'])
        ->and($inputs['rent_restriction_tribunal'])->toBe(['amount_in_dispute' => 'money'])
        ->and($inputs['other_tribunal'])->toBe(['amount_in_dispute' => 'money'])
        ->and($inputs['probate_administration'])->toBe(['estate_value' => 'money'])
        ->and($inputs['patent_design'])->toBe(['applications' => 'integer']);

    $trade = collect($this->getJson('/api/v1/order/matter-types')->json('data'))->firstWhere('key', 'trade_mark');
    expect($trade['input_definitions'][0]['default'])->toBe(1)->and($trade['input_definitions'][0]['required'])->toBeTrue();
});

it('lists the adjustment rules the contract names, each with a legal effect and parameters', function () {
    $rules = collect($this->getJson('/api/v1/order/rules')->assertOk()->json('data'))->keyBy('code');

    expect($rules->keys()->all())->toBe(['R4', 'R5', 'R18A', 'R29', 'R32_44', 'R33', 'R34_36', 'R41', 'R46']);

    foreach ($rules as $rule) {
        expect($rule)->toHaveKeys(['code', 'citation', 'short_text', 'effect', 'rate', 'amount', 'applicable_schedules', 'params'])
            ->and($rule['effect'])->toBeIn(['percent_reduction', 'fixed_add', 'special_fee', 'engine_defined'])
            ->and($rule['applicable_schedules'])->each->toBeInt();
    }

    expect($rules['R4']['effect'])->toBe('special_fee')->and($rules['R4']['params'][0])->toBe(['key' => 'amount', 'label' => 'Amount', 'kind' => 'money'])
        ->and($rules['R41']['effect'])->toBe('fixed_add')->and($rules['R41']['params'][0]['kind'])->toBe('integer')
        ->and($rules['R32_44']['citation'])->toBe('Rule 32-44');
});

it('reads each rule\'s rate and amount from the Order data, never from the code', function () {
    $rules = collect($this->getJson('/api/v1/order/rules')->json('data'))->keyBy('code');

    // one-sixth, one-third and one-half off, in basis points; Sh 250 and Sh 120 in cents.
    expect($rules['R29']['rate'])->toBe(1667)
        ->and($rules['R18A']['rate'])->toBe(3333)
        ->and($rules['R34_36']['rate'])->toBe(5000)
        ->and($rules['R41']['amount'])->toBe(250_00)
        ->and($rules['R46']['amount'])->toBe(120_00)
        ->and($rules['R4']['rate'])->toBeNull()->and($rules['R4']['amount'])->toBeNull()
        ->and($rules['R29']['short_text'])->toContain('one-sixth')
        ->and($rules['R41']['applicable_schedules'])->toBe([1])
        ->and($rules['R4']['applicable_schedules'])->toBe(range(1, 12));
});

it('marks Rule 33 as not yet modelled rather than inventing its text', function () {
    $rule = collect($this->getJson('/api/v1/order/rules')->json('data'))->firstWhere('code', 'R33');

    expect($rule['effect'])->toBe('engine_defined')->and($rule['short_text'])->toContain('Not yet modelled')->and($rule['rate'])->toBeNull();
});

it('still lists the rules, without figures, when no Order is loaded', function () {
    AroVersion::query()->delete();

    $rules = $this->getJson('/api/v1/order/rules')->assertOk()->json('data');

    expect($rules)->toHaveCount(9)->and(array_filter(array_column($rules, 'rate')))->toBe([]);
});

it('lists the Rules 19-20 add-ons', function () {
    $addOns = collect($this->getJson('/api/v1/order/addons')->assertOk()->json('data'));

    expect($addOns->pluck('code')->all())->toBe(['stamp_duty', 'searches', 'registration_fees', 'land_control_consent', 'title_tracing'])
        ->and($addOns->pluck('rule_reference')->unique()->all())->toBe(['Rules 19-20']);
});
