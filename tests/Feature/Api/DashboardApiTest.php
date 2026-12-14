<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
use App\Domain\Billing\InterestCalculator;
use App\Enums\BillStatus;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Database\Seeders\DemoSeeder;

/*
 * The dashboard (api-contract section 16). Golden figures are worked by hand from the fixtures below.
 * Every bill is KES 116,000 (fees 100,000 + VAT 16,000), so the arithmetic stays readable.
 */

function dashDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

function dashEstimate(Firm $firm, Matter $matter, User $author, array $over = []): Estimate
{
    static $n = 0;
    $n++;

    return Estimate::query()->forceCreate([
        'firm_id' => $firm->id, 'number' => sprintf('EST-2026-%04d', $n), 'version' => 1, 'client_id' => $matter->client_id, 'matter_id' => $matter->id,
        'matter_type' => 'conveyance', 'schedule' => 1, 'basis' => 'scale', 'matter_date' => dashDay(-30),
        'inputs' => json_encode([]), 'adjustments' => json_encode([]), 'add_ons' => json_encode([]), 'result_snapshot' => json_encode([]),
        'total_cents' => 58_000_00, 'fee_cents' => 50_000_00, 'minimum_cents' => 0, 'order_version_id' => AroVersion::query()->value('id'),
        'status' => 'accepted', 'accepted_on' => dashDay(-10), 'created_by' => $author->id, ...$over,
    ]);
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $member = function (FirmRole $role, string $name): User {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true, 'name' => $name]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $member(FirmRole::Associate, 'Amina Hassan');
    $this->zawadi = $member(FirmRole::Associate, 'Zawadi Njoki');

    $client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings']);
    $this->m1 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance, 'title' => 'Acme purchase']);
    $this->m2 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $client->id, 'responsible_advocate_id' => $this->zawadi->id, 'matter_type' => MatterType::Conveyance, 'title' => 'Acme lease']);

    $bill = function (string $number, int $deliveredAgo, array $over = [], $matter = null): Bill {
        $matter ??= $this->m1;

        return Bill::factory()->issued($number, dashDay(-$deliveredAgo))->create(['matter_id' => $matter->id, 'created_by' => $matter->responsible_advocate_id, ...$over]);
    };

    // B1: 40 days old, below the scale (shortfall 20,000), part paid 16,000 -> owes 100,000.
    $this->b1 = $bill('BILL-D-1', 40, ['result_snapshot' => ['warnings' => [['code' => 'below_minimum', 'severity' => 'warning', 'message' => 'x']], 'minimum_permitted' => 120_000_00, 'alternatives' => [['method' => 'scale', 'fee_amount' => 120_000_00]], 'add_ons_checklist' => []]]);
    // B2: 100 days old, deemed agreed, owes 116,000.
    $this->b2 = $bill('BILL-D-2', 100, ['status' => BillStatus::Agreed, 'agreement_basis' => 'deemed', 'agreed_on' => dashDay(-70)]);
    // B3: 5 days old and disputed, owes 116,000.
    $this->b3 = $bill('BILL-D-3', 5, ['status' => BillStatus::Disputed, 'disputed_on' => dashDay(-2), 'dispute_reason' => 'Too high']);
    // B4: 27 days old, deemed agreed in about 3 days, on the OTHER advocate's matter.
    $this->b4 = $bill('BILL-D-4', 27, [], $this->m2);

    Payment::query()->forceCreate([
        'firm_id' => $this->firm->id, 'bill_id' => $this->b1->id, 'client_id' => $this->b1->client_id, 'matter_id' => $this->m1->id,
        'number' => 'RCT-D-1', 'amount_cents' => 16_000_00, 'paid_on' => dashDay(-5), 'method' => 'mpesa', 'recorded_by' => $this->partner->id, 'position' => 1,
    ]);

    $this->range = '?from='.dashDay(-120).'&to='.dashDay();
});

it('totals the summary from the bills and payments', function () {
    $response = $this->getJson('/api/v1/dashboard/summary'.$this->range)->assertOk();
    assertContract($response, 'dashboardSummaryResponse');
    $data = $response->json('data');

    // Billed 4 x 116,000. Collected 16,000. Owed 100,000 + 116,000 x 3. Deemed agreed: B2.
    expect($data['period'])->toBe(['from' => dashDay(-120), 'to' => dashDay()])
        ->and($data['billed'])->toBe(['total' => 464_000_00, 'count' => 4])
        ->and($data['collected'])->toBe(['total' => 16_000_00, 'count' => 1])
        ->and($data['outstanding'])->toBe(['total' => 448_000_00, 'count' => 4])
        ->and($data['deemed_agreed'])->toBe(['total' => 116_000_00, 'count' => 1])
        // 16,000 / 464,000 = 3.448%: 345 basis points. Only B1 has a scale fee (120,000): 100,000 / 120,000 = 83.33%.
        ->and($data['realisation'])->toBe(['collected_rate' => 345, 'scale_rate' => 8333]);
});

it('counts interest as of today, claimed against not claimed', function () {
    $data = $this->getJson('/api/v1/dashboard/summary'.$this->range)->json('data.interest');

    // B1 and B2 are past their deemed date and unclaimed; B3 (disputed, 5 days old) and B4 (about 3 days to go) are not yet.
    $calculator = app(InterestCalculator::class);
    $expected = $calculator->forBill($this->b1->refresh())['accrued'] + $calculator->forBill($this->b2->refresh())['accrued'];

    expect($data['claimed_bills'])->toBe(0)->and($data['unclaimed_bills'])->toBe(2)->and($data['earned'])->toBe(0)->and($data['forgone'])->toBe($expected)->and($expected)->toBeGreaterThan(0);

    $this->b1->forceFill(['interest_claimed_on' => dashDay(-3)])->save();
    $after = $this->getJson('/api/v1/dashboard/summary'.$this->range)->json('data.interest');
    expect($after['claimed_bills'])->toBe(1)->and($after['earned'])->toBeGreaterThan(0)->and($after['earned'] + $after['forgone'])->toBe($expected);
});

it('rejects a bad or reversed range', function () {
    $this->getJson('/api/v1/dashboard/summary?from='.dashDay().'&to='.dashDay(-1))->assertStatus(422)->assertJsonValidationErrors(['from']);
    $this->getJson('/api/v1/dashboard/summary?from=yesterday')->assertStatus(422)->assertJsonValidationErrors(['from']);
});

it('ages what is owed from the delivery date, and the buckets add up to the outstanding total', function () {
    $response = $this->getJson('/api/v1/dashboard/ageing')->assertOk();
    assertContract($response, 'ageingResponse');
    $rows = collect($response->json('data'))->keyBy('key');

    expect(array_keys($rows->all()))->toBe(['0_30', '31_60', '61_90', 'over_90'])
        // 0-30: B3 and B4. 31-60: B1 (balance 100,000). Over 90: B2.
        ->and($rows['0_30']['amount'])->toBe(232_000_00)->and($rows['0_30']['count'])->toBe(2)
        ->and($rows['31_60']['amount'])->toBe(100_000_00)->and($rows['31_60']['count'])->toBe(1)
        ->and($rows['61_90']['amount'])->toBe(0)->and($rows['61_90']['count'])->toBe(0)
        ->and($rows['over_90']['amount'])->toBe(116_000_00)->and($rows['over_90']['count'])->toBe(1);

    $outstanding = $this->getJson('/api/v1/dashboard/summary')->json('data.outstanding.total');
    expect($rows->sum('amount'))->toBe($outstanding);
});

it('gives one row per month between from and to', function () {
    $response = $this->getJson('/api/v1/dashboard/monthly-billing'.$this->range)->assertOk();
    assertContract($response, 'monthlyBillingResponse');
    $rows = collect($response->json('data'));

    $from = new DateTimeImmutable(dashDay(-120));
    $to = new DateTimeImmutable(dashDay());
    $expectedMonths = (((int) $to->format('Y') - (int) $from->format('Y')) * 12) + (int) $to->format('n') - (int) $from->format('n') + 1;

    expect($rows)->toHaveCount($expectedMonths)
        ->and($rows->first()['month'])->toBe($from->format('Y-m'))
        ->and($rows->last()['month'])->toBe($to->format('Y-m'))
        ->and($rows->sum('billed'))->toBe(464_000_00)
        ->and($rows->sum('collected'))->toBe(16_000_00);

    $this->getJson('/api/v1/dashboard/monthly-billing?from=2020-01-01&to=2026-12-31')->assertStatus(422)->assertJsonValidationErrors(['to']);
});

it('lists what needs attention, in the contract order', function () {
    dashEstimate($this->firm, $this->m2, $this->zawadi, ['number' => 'EST-D-1', 'status' => 'sent', 'sent_on' => dashDay(-27), 'valid_until' => dashDay(3), 'accepted_on' => null]);
    Matter::query()->whereKey($this->m2->id)->update(['status' => 'completed', 'completed_on' => dashDay(-20)]);

    $response = $this->getJson('/api/v1/dashboard/attention')->assertOk();
    assertContract($response, 'attentionResponse');
    $rows = collect($response->json('data'));

    // Window = 7 days (the default largest lead). B4 is deemed agreed in about 3 days. The interest is unclaimed on B2 then B1 (oldest first).
    expect($rows->pluck('type')->all())->toBe(['bill_deemed_agreed_soon', 'interest_unclaimed', 'interest_unclaimed', 'estimate_expiring'])
        ->and($rows[0]['title'])->toBe('BILL-D-4')
        ->and($rows[1]['title'])->toBe('BILL-D-2')->and($rows[2]['title'])->toBe('BILL-D-1')
        ->and($rows[3]['title'])->toBe('EST-D-1')->and($rows[3]['date'])->toBe(dashDay(3))
        ->and($rows[0]['link'])->toBe(['kind' => 'bill', 'id' => $this->b4->id]);
});

it('nudges a completed matter with no bill 14 days on', function () {
    $lonely = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->m1->client_id, 'responsible_advocate_id' => $this->amina->id, 'status' => 'completed', 'completed_on' => dashDay(-20), 'title' => 'Unbilled job']);

    $rows = collect($this->getJson('/api/v1/dashboard/attention')->json('data'))->where('type', 'no_bill_after_completion');

    expect($rows)->toHaveCount(1)->and($rows->first()['title'])->toBe('Unbilled job')->and($rows->first()['date'])->toBe(dashDay(-6))
        ->and($rows->first()['link'])->toBe(['kind' => 'matter', 'id' => $lonely->id]);
});

it('reports the five compliance checks in order', function () {
    $response = $this->getJson('/api/v1/dashboard/compliance')->assertOk();
    assertContract($response, 'complianceResponse');
    $checks = collect($response->json('data'))->keyBy('key');

    expect($checks->keys()->all())->toBe(['below_scale', 'no_engagement_letter', 'election_not_notified', 'disputed_bills', 'taxation_deadlines'])
        // B1 is 20,000 short of the scale minimum.
        ->and($checks['below_scale']['count'])->toBe(1)->and($checks['below_scale']['amount'])->toBe(20_000_00)->and($checks['below_scale']['items'][0]['title'])->toBe('BILL-D-1')
        ->and($checks['no_engagement_letter']['count'])->toBe(2)
        ->and($checks['election_not_notified']['count'])->toBe(0)
        // B3 owes 116,000.
        ->and($checks['disputed_bills']['count'])->toBe(1)->and($checks['disputed_bills']['amount'])->toBe(116_000_00)
        ->and($checks['taxation_deadlines']['count'])->toBe(0);
});

it('adds up what was left on the table', function () {
    $response = $this->getJson('/api/v1/dashboard/left-on-table')->assertOk();
    assertContract($response, 'leftOnTableResponse');
    $data = $response->json('data');

    $interest = $this->getJson('/api/v1/dashboard/summary'.$this->range)->json('data.interest.forgone');
    $lines = collect($data['lines'])->keyBy('key');

    expect(array_keys($lines->all()))->toBe(['interest_unclaimed', 'below_scale', 'unbilled_add_ons'])
        ->and($lines['interest_unclaimed']['amount'])->toBe($interest)
        ->and($lines['below_scale'])->toBe(['key' => 'below_scale', 'amount' => 20_000_00, 'count' => 1, 'bills' => 1])
        ->and($lines['unbilled_add_ons']['amount'])->toBeNull()
        ->and($data['total'])->toBe($interest + 20_000_00);
});

it('counts the latest accepted estimate of each unbilled matter as work in progress', function () {
    $m3 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->m1->client_id, 'responsible_advocate_id' => $this->amina->id]);
    $m4 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->m1->client_id, 'responsible_advocate_id' => $this->zawadi->id]);

    dashEstimate($this->firm, $m3, $this->amina, ['accepted_on' => dashDay(-20), 'total_cents' => 30_000_00]);
    dashEstimate($this->firm, $m3, $this->amina, ['accepted_on' => dashDay(-5), 'total_cents' => 58_000_00, 'status' => 'converted']);
    dashEstimate($this->firm, $m4, $this->zawadi, ['total_cents' => 20_000_00]);
    dashEstimate($this->firm, $this->m1, $this->amina, ['total_cents' => 99_000_00]); // M1 already has issued bills: not WIP
    dashEstimate($this->firm, $m4, $this->zawadi, ['status' => 'sent', 'total_cents' => 77_000_00, 'accepted_on' => null]); // not accepted

    // The latest of M3's two (58,000) and M4's one (20,000).
    expect($this->getJson('/api/v1/dashboard/summary'.$this->range)->json('data.wip'))->toBe(['total' => 78_000_00, 'matters' => 2]);
});

it('breaks revenue, cycle and top clients down', function () {
    $response = $this->getJson('/api/v1/dashboard/performance'.$this->range)->assertOk();
    assertContract($response, 'performanceResponse');
    $data = $response->json('data');

    expect($data['scope'])->toBe(['advocate_id' => null, 'own_work' => false])
        ->and($data['revenue']['by_schedule'])->toBe([['key' => '1', 'label' => 'Schedule 1', 'fees' => 400_000_00, 'bills' => 4]])
        ->and($data['revenue']['by_client'][0])->toMatchArray(['label' => 'Acme Holdings', 'fees' => 400_000_00, 'bills' => 4])
        // Amina's matter has B1, B2 and B3 (300,000); Zawadi's has B4 (100,000).
        ->and(collect($data['revenue']['by_advocate'])->pluck('fees', 'label')->all())->toBe(['Amina Hassan' => 300_000_00, 'Zawadi Njoki' => 100_000_00])
        ->and($data['top_clients']['by_billed'][0])->toMatchArray(['name' => 'Acme Holdings', 'amount' => 464_000_00, 'bills' => 4])
        ->and($data['top_clients']['by_owed'][0])->toMatchArray(['name' => 'Acme Holdings', 'amount' => 448_000_00, 'bills' => 4])
        // The payment of B1 came 35 days after its delivery.
        ->and($data['cycle'])->toBe(['matter_to_bill_days' => null, 'matters_counted' => 0, 'bill_to_payment_days' => 35, 'payments_counted' => 1])
        ->and($data['taxation'])->toMatchArray(['cases' => 0, 'claimed' => 0, 'taken_off' => 0, 'average_share' => null]);
});

it('shows an associate only their own work, the same as a partner filtered to them', function () {
    $partnerFiltered = $this->getJson('/api/v1/dashboard/summary'.$this->range.'&advocate_id='.$this->amina->public_id)->assertOk()->json('data');

    $this->actingAs($this->amina);
    $own = $this->getJson('/api/v1/dashboard/summary'.$this->range)->assertOk()->json('data');

    // Amina's own: B1, B2, B3 (B4 belongs to Zawadi's matter).
    expect($own['billed'])->toBe(['total' => 348_000_00, 'count' => 3])->and($own)->toBe($partnerFiltered);

    $ageing = $this->getJson('/api/v1/dashboard/ageing')->json('data');
    $this->actingAs($this->partner);
    $filtered = $this->getJson('/api/v1/dashboard/ageing?advocate_id='.$this->amina->public_id)->json('data');
    expect($ageing)->toBe($filtered);

    $this->actingAs($this->amina);
    $performance = $this->getJson('/api/v1/dashboard/performance'.$this->range)->json('data');
    expect($performance['scope'])->toBe(['advocate_id' => $this->amina->public_id, 'own_work' => true]);
});

it('ignores advocate_id for an associate, and matches nothing for an unknown advocate', function () {
    $this->actingAs($this->amina);
    $asked = $this->getJson('/api/v1/dashboard/summary'.$this->range.'&advocate_id='.$this->zawadi->public_id)->assertOk()->json('data.billed');
    expect($asked['count'])->toBe(3);

    $this->actingAs($this->partner);
    expect($this->getJson('/api/v1/dashboard/summary'.$this->range.'&advocate_id=nobody')->json('data.billed.count'))->toBe(0);
});

it('requires a session', function () {
    $this->app['auth']->forgetGuards();
    $this->flushSession();

    $this->getJson('/api/v1/dashboard/ageing')->assertUnauthorized();
});

it('does not count another firm\'s bills', function () {
    $other = Firm::factory()->create();
    $client = Client::factory()->create(['firm_id' => $other->id]);
    $matter = Matter::factory()->create(['firm_id' => $other->id, 'client_id' => $client->id]);
    Bill::factory()->issued('BILL-X-1', dashDay(-10))->create(['matter_id' => $matter->id]);

    expect($this->getJson('/api/v1/dashboard/summary'.$this->range)->json('data.billed.count'))->toBe(4);
});

// ---------------------------------------------------------------- the demo data

describe('with the demo data', function () {
    beforeEach(function () {
        $this->as = function (string $email): User {
            $user = User::query()->where('email', $email)->firstOrFail();
            app(CurrentFirm::class)->set($user->resolveCurrentFirm());
            $this->actingAs($user);

            return $user;
        };
    });

    it('serves every dashboard endpoint in the contract shape, and the figures agree', function () {
        $this->seed(DemoSeeder::class);
        ($this->as)('test@example.com');

        assertContract($this->getJson('/api/v1/dashboard/summary')->assertOk(), 'dashboardSummaryResponse');
        assertContract($this->getJson('/api/v1/dashboard/ageing')->assertOk(), 'ageingResponse');
        assertContract($this->getJson('/api/v1/dashboard/monthly-billing')->assertOk(), 'monthlyBillingResponse');
        assertContract($this->getJson('/api/v1/dashboard/attention')->assertOk(), 'attentionResponse');
        assertContract($this->getJson('/api/v1/dashboard/compliance')->assertOk(), 'complianceResponse');
        assertContract($this->getJson('/api/v1/dashboard/left-on-table')->assertOk(), 'leftOnTableResponse');
        assertContract($this->getJson('/api/v1/dashboard/performance')->assertOk(), 'performanceResponse');

        $summary = $this->getJson('/api/v1/dashboard/summary')->json('data');
        $ageing = $this->getJson('/api/v1/dashboard/ageing')->json('data');
        expect(array_sum(array_column($ageing, 'amount')))->toBe($summary['outstanding']['total'])
            ->and($summary['outstanding']['total'])->toBeGreaterThan(0)
            ->and($summary['billed']['count'])->toBeGreaterThan(0);
    });

    it('gives an associate exactly what a partner filtered to them sees', function () {
        $this->seed(DemoSeeder::class);
        $partner = ($this->as)('test@example.com');
        $amina = User::query()->where('email', 'associate@example.com')->firstOrFail();

        $paths = ['summary', 'ageing', 'attention', 'compliance', 'left-on-table', 'performance'];
        $filtered = [];
        foreach ($paths as $path) {
            $filtered[$path] = $this->getJson("/api/v1/dashboard/{$path}?advocate_id={$amina->public_id}")->assertOk()->json('data');
        }

        ($this->as)('associate@example.com');
        foreach ($paths as $path) {
            expect($this->getJson("/api/v1/dashboard/{$path}")->assertOk()->json('data'))->toBe($filtered[$path], $path);
        }
    });
});