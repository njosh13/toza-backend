<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The reports and the client statement (api-contract section 17). Golden figures are worked by hand from the fixtures below.
 * Every bill is KES 116,000 (fees 100,000 + VAT 16,000), so the arithmetic stays readable.
 */

function repDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

function repEstimate(Firm $firm, Matter $matter, User $author, array $over = []): Estimate
{
    static $n = 0;
    $n++;

    return Estimate::query()->forceCreate([
        'firm_id' => $firm->id, 'number' => sprintf('EST-2026-%04d', $n), 'version' => 1, 'client_id' => $matter->client_id, 'matter_id' => $matter->id,
        'matter_type' => 'conveyance', 'schedule' => 1, 'basis' => 'scale', 'matter_date' => repDay(-30),
        'inputs' => json_encode([]), 'adjustments' => json_encode([]), 'add_ons' => json_encode([]), 'result_snapshot' => json_encode([]),
        'total_cents' => 58_000_00, 'fee_cents' => 50_000_00, 'minimum_cents' => 0, 'order_version_id' => AroVersion::query()->value('id'),
        'status' => 'accepted', 'accepted_on' => repDay(-10), 'created_by' => $author->id, ...$over,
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

        return Bill::factory()->issued($number, repDay(-$deliveredAgo))->create(['matter_id' => $matter->id, 'created_by' => $matter->responsible_advocate_id, ...$over]);
    };

    // B1: 40 days old, below the scale (shortfall 20,000), part paid 16,000 -> owes 100,000.
    $this->b1 = $bill('BILL-D-1', 40, ['result_snapshot' => ['warnings' => [['code' => 'below_minimum', 'severity' => 'warning', 'message' => 'x']], 'minimum_permitted' => 120_000_00, 'alternatives' => [['method' => 'scale', 'fee_amount' => 120_000_00]], 'add_ons_checklist' => []]]);
    // B2: 100 days old, deemed agreed, owes 116,000.
    $this->b2 = $bill('BILL-D-2', 100, ['status' => BillStatus::Agreed, 'agreement_basis' => 'deemed', 'agreed_on' => repDay(-70)]);
    // B3: 5 days old and disputed, owes 116,000.
    $this->b3 = $bill('BILL-D-3', 5, ['status' => BillStatus::Disputed, 'disputed_on' => repDay(-2), 'dispute_reason' => 'Too high']);
    // B4: 27 days old, deemed agreed in about 3 days, on the OTHER advocate's matter.
    $this->b4 = $bill('BILL-D-4', 27, [], $this->m2);

    Payment::query()->forceCreate([
        'firm_id' => $this->firm->id, 'bill_id' => $this->b1->id, 'client_id' => $this->b1->client_id, 'matter_id' => $this->m1->id,
        'number' => 'RCT-D-1', 'amount_cents' => 16_000_00, 'paid_on' => repDay(-5), 'method' => 'mpesa', 'recorded_by' => $this->partner->id, 'position' => 1,
    ]);

    $this->range = '?from='.repDay(-120).'&to='.repDay();
});

function repTaxation(Firm $firm, Bill $bill, string $decisionOn, array $items): void
{
    $id = (string) Str::uuid();
    $claimed = array_sum(array_column($items, 0));
    $off = array_sum(array_column($items, 1));

    DB::table('taxations')->insert([
        'id' => $id, 'firm_id' => $firm->id, 'bill_id' => $bill->id, 'client_id' => $bill->client_id, 'matter_id' => $bill->matter_id,
        'status' => 'decided', 'applied_for_on' => $decisionOn, 'decision_on' => $decisionOn,
        'claimed_total_cents' => $claimed, 'allowed_total_cents' => $claimed - $off, 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ($items as $position => [$claim, $takenOff]) {
        DB::table('taxation_items')->insert([
            'id' => (string) Str::uuid(), 'firm_id' => $firm->id, 'taxation_id' => $id, 'position' => $position + 1, 'kind' => 'fee',
            'description' => 'Item', 'rule_references' => json_encode([]), 'claimed_cents' => $claim, 'taxed_off_cents' => $takenOff, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

/** A second client with one 116,000 bill, 10 days old, on Zawadi's new matter. */
function repSecondClient(object $t): Bill
{
    $beta = Client::factory()->create(['firm_id' => $t->firm->id, 'full_name' => 'Beta Traders']);
    $matter = Matter::factory()->create(['firm_id' => $t->firm->id, 'client_id' => $beta->id, 'responsible_advocate_id' => $t->zawadi->id, 'matter_type' => MatterType::Conveyance, 'title' => 'Beta sale']);

    return Bill::factory()->issued('BILL-D-5', repDay(-10))->create(['matter_id' => $matter->id, 'client_id' => $beta->id, 'created_by' => $t->zawadi->id]);
}

// ---------------------------------------------------------------- Report 2: aged debtors

it('lists the debtors with their ageing buckets (Report 2)', function () {
    $response = $this->getJson('/api/v1/reports/aged-debtors')->assertOk();
    assertContract($response, 'agedDebtorListResponse');
    $row = $response->json('data.0');

    // Acme: B3 and B4 are 0-30 (232,000), B1 31-60 (100,000 after its 16,000 payment), B2 over 90 (116,000); the oldest is 100 days.
    expect($response->json('data'))->toHaveCount(1)
        ->and($row['client']['name'])->toBe('Acme Holdings')
        ->and($row['buckets'])->toBe(['0_30' => 232_000_00, '31_60' => 100_000_00, '61_90' => 0, 'over_90' => 116_000_00])
        ->and($row['total'])->toBe(448_000_00)->and($row['bills'])->toBe(4)->and($row['oldest_days'])->toBe(100)
        ->and($response->json('meta.total'))->toBe(1);
});

it('sorts, searches and pages the debtors', function () {
    repSecondClient($this);

    // Default: largest balance first. Beta owes 116,000.
    expect(collect($this->getJson('/api/v1/reports/aged-debtors')->json('data'))->pluck('client.name')->all())->toBe(['Acme Holdings', 'Beta Traders'])
        ->and(collect($this->getJson('/api/v1/reports/aged-debtors?sort=-name')->json('data'))->pluck('client.name')->all())->toBe(['Beta Traders', 'Acme Holdings'])
        ->and(collect($this->getJson('/api/v1/reports/aged-debtors?sort=oldest_days')->json('data'))->pluck('client.name')->all())->toBe(['Beta Traders', 'Acme Holdings'])
        ->and(collect($this->getJson('/api/v1/reports/aged-debtors?sort=nonsense')->json('data'))->pluck('client.name')->all())->toBe(['Acme Holdings', 'Beta Traders'])
        ->and(collect($this->getJson('/api/v1/reports/aged-debtors?q=beta')->json('data'))->pluck('client.name')->all())->toBe(['Beta Traders']);

    $page = $this->getJson('/api/v1/reports/aged-debtors?per_page=1&page=2')->assertOk();
    expect($page->json('data.0.client.name'))->toBe('Beta Traders')
        ->and($page->json('meta'))->toMatchArray(['current_page' => 2, 'last_page' => 2, 'per_page' => 1, 'total' => 2])
        ->and($page->json('links.next'))->toBeNull()->and($page->json('links.prev'))->not->toBeNull();
});

it('leaves out bills that owe nothing, and drafts', function () {
    Payment::query()->forceCreate([
        'firm_id' => $this->firm->id, 'bill_id' => $this->b3->id, 'client_id' => $this->b3->client_id, 'matter_id' => $this->m1->id,
        'number' => 'RCT-D-2', 'amount_cents' => 116_000_00, 'paid_on' => repDay(-1), 'method' => 'mpesa', 'recorded_by' => $this->partner->id, 'position' => 1,
    ]);
    Bill::factory()->create(['matter_id' => $this->m1->id, 'created_by' => $this->amina->id]); // a draft

    $row = $this->getJson('/api/v1/reports/aged-debtors')->json('data.0');
    expect($row['bills'])->toBe(3)->and($row['total'])->toBe(332_000_00)->and($row['buckets']['0_30'])->toBe(116_000_00);
});

// ---------------------------------------------------------------- Report 3: unbilled work

function repWip(object $t): void
{
    $t->m3 = Matter::factory()->create(['firm_id' => $t->firm->id, 'client_id' => $t->m1->client_id, 'responsible_advocate_id' => $t->amina->id, 'title' => 'Acme debt recovery']);
    $t->m4 = Matter::factory()->create(['firm_id' => $t->firm->id, 'client_id' => $t->m1->client_id, 'responsible_advocate_id' => $t->zawadi->id, 'title' => 'Acme sublease']);

    repEstimate($t->firm, $t->m3, $t->amina, ['accepted_on' => repDay(-20), 'total_cents' => 30_000_00]);
    repEstimate($t->firm, $t->m3, $t->amina, ['accepted_on' => repDay(-5), 'total_cents' => 58_000_00, 'status' => 'converted']);
    repEstimate($t->firm, $t->m4, $t->zawadi, ['total_cents' => 20_000_00]);
    repEstimate($t->firm, $t->m1, $t->amina, ['total_cents' => 99_000_00]); // M1 already has issued bills: not WIP
}

it('lists the matters that are accepted and not yet billed (Report 3)', function () {
    repWip($this);

    $response = $this->getJson('/api/v1/reports/unbilled-work')->assertOk();
    assertContract($response, 'unbilledListResponse');
    $rows = collect($response->json('data'));

    // The latest accepted estimate of each matter: 58,000 (5 days) and 20,000 (10 days).
    expect($rows->pluck('matter.title')->all())->toBe(['Acme debt recovery', 'Acme sublease'])
        ->and($rows->pluck('amount')->all())->toBe([58_000_00, 20_000_00])
        ->and($rows->pluck('days_waiting')->all())->toBe([5, 10])
        ->and($rows[0]['advocate_name'])->toBe('Amina Hassan')->and($rows[0]['client']['name'])->toBe('Acme Holdings')
        ->and($rows[0]['accepted_on'])->toBe(repDay(-5))
        ->and($response->json('meta.total_amount'))->toBe(78_000_00);
});

it('sorts and searches the unbilled work; the total follows the search', function () {
    repWip($this);

    expect(collect($this->getJson('/api/v1/reports/unbilled-work?sort=-days_waiting')->json('data'))->pluck('matter.title')->all())->toBe(['Acme sublease', 'Acme debt recovery'])
        ->and(collect($this->getJson('/api/v1/reports/unbilled-work?sort=title')->json('data'))->pluck('matter.title')->all())->toBe(['Acme debt recovery', 'Acme sublease']);

    $searched = $this->getJson('/api/v1/reports/unbilled-work?q=SUBLEASE')->assertOk();
    expect($searched->json('data'))->toHaveCount(1)->and($searched->json('meta.total_amount'))->toBe(20_000_00)->and($searched->json('meta.total'))->toBe(1);
});

it('has the same work in progress as the dashboard', function () {
    repWip($this);

    $dashboard = $this->getJson('/api/v1/dashboard/summary?from='.repDay(-120).'&to='.repDay())->json('data.wip');
    $report = $this->getJson('/api/v1/reports/unbilled-work')->json('meta');

    expect($report['total_amount'])->toBe($dashboard['total'])->and($report['total'])->toBe($dashboard['matters']);
});

// ---------------------------------------------------------------- Report 4: fees by schedule

function repScheduleTwoBill(object $t): Bill
{
    return Bill::factory()->issued('BILL-D-6', repDay(-8))->create([
        'matter_id' => $t->m1->id, 'created_by' => $t->amina->id, 'schedule' => 2,
        'subtotal_cents' => 50_000_00, 'vat_cents' => 8_000_00, 'disbursements_cents' => 2_000_00, 'total_cents' => 60_000_00,
    ]);
}

it('groups what was billed by the bill\'s own Schedule (Report 4)', function () {
    repScheduleTwoBill($this);

    $response = $this->getJson('/api/v1/reports/fees-by-schedule?from='.repDay(-120).'&to='.repDay())->assertOk();
    assertContract($response, 'feesByScheduleResponse');
    $data = $response->json('data');

    expect($data['period'])->toBe(['from' => repDay(-120), 'to' => repDay()])
        ->and($data['rows'][0])->toBe(['schedule' => 1, 'bills' => 4, 'fees' => 400_000_00, 'vat' => 64_000_00, 'disbursements' => 0, 'billed' => 464_000_00, 'collected' => 16_000_00, 'outstanding' => 448_000_00])
        ->and($data['rows'][1])->toBe(['schedule' => 2, 'bills' => 1, 'fees' => 50_000_00, 'vat' => 8_000_00, 'disbursements' => 2_000_00, 'billed' => 60_000_00, 'collected' => 0, 'outstanding' => 60_000_00])
        ->and($data['totals'])->toBe(['bills' => 5, 'fees' => 450_000_00, 'vat' => 72_000_00, 'disbursements' => 2_000_00, 'billed' => 524_000_00, 'collected' => 16_000_00, 'outstanding' => 508_000_00]);

    foreach ($data['rows'] as $row) {
        expect($row['billed'])->toBe($row['fees'] + $row['vat'] + $row['disbursements']);
    }
});

it('counts only bills issued in the period, and not drafts', function () {
    Bill::factory()->create(['matter_id' => $this->m1->id, 'created_by' => $this->amina->id]);

    $data = $this->getJson('/api/v1/reports/fees-by-schedule?from='.repDay(-50).'&to='.repDay())->json('data');

    // B1, B3 and B4 (B2 was issued 100 days ago).
    expect($data['rows'])->toHaveCount(1)
        ->and($data['totals'])->toBe(['bills' => 3, 'fees' => 300_000_00, 'vat' => 48_000_00, 'disbursements' => 0, 'billed' => 348_000_00, 'collected' => 16_000_00, 'outstanding' => 332_000_00]);

    $empty = $this->getJson('/api/v1/reports/fees-by-schedule?from='.repDay(-300).'&to='.repDay(-200))->assertOk()->json('data');
    expect($empty['rows'])->toBe([])->and($empty['totals']['billed'])->toBe(0);
});

it('rejects a reversed range on the period reports', function () {
    foreach (['fees-by-schedule', 'taxation-outcomes', 'productivity'] as $path) {
        $this->getJson("/api/v1/reports/{$path}?from=".repDay().'&to='.repDay(-1))->assertStatus(422)->assertJsonValidationErrors(['from']);
    }
});

// ---------------------------------------------------------------- Report 5: taxation outcomes

function repDecidedCases(object $t): void
{
    DB::table('matters')->where('id', $t->m1->id)->update(['forum' => 'high_court']);
    DB::table('matters')->where('id', $t->m2->id)->update(['forum' => 'magistrates_court']);

    // B1: claimed 120,000, 20,000 taken off (16.67%; Rule 77 needs more than a sixth, and this is exactly a sixth).
    repTaxation($t->firm, $t->b1, repDay(-10), [[100_000_00, 20_000_00], [20_000_00, 0]]);
    // B4: claimed 60,000, 12,000 taken off (20%: more than a sixth).
    repTaxation($t->firm, $t->b4, repDay(-3), [[60_000_00, 12_000_00]]);
}

it('lists the decided cases with the amounts taken off (Report 5)', function () {
    repDecidedCases($this);

    $response = $this->getJson('/api/v1/reports/taxation-outcomes?from='.repDay(-120).'&to='.repDay())->assertOk();
    assertContract($response, 'taxationOutcomeListResponse');
    $rows = collect($response->json('data'));

    expect($rows->pluck('bill.number')->all())->toBe(['BILL-D-4', 'BILL-D-1'])
        ->and($rows[0])->toMatchArray(['forum' => 'magistrates_court', 'decision_on' => repDay(-3), 'claimed' => 60_000_00, 'taken_off' => 12_000_00, 'allowed' => 48_000_00, 'share' => 2000, 'rule_77_exceeded' => true, 'advocate_name' => 'Zawadi Njoki'])
        ->and($rows[1])->toMatchArray(['forum' => 'high_court', 'claimed' => 120_000_00, 'taken_off' => 20_000_00, 'allowed' => 100_000_00, 'share' => 1667, 'rule_77_exceeded' => false, 'advocate_name' => 'Amina Hassan'])
        ->and($rows[0]['client']['name'])->toBe('Acme Holdings')
        // 32,000 of 180,000 = 17.78%.
        ->and($response->json('meta.summary'))->toBe(['cases' => 2, 'claimed' => 180_000_00, 'taken_off' => 32_000_00, 'average_share' => 1778, 'rule_77_cases' => 1]);
});

it('filters, sorts and searches the taxation outcomes; the summary follows', function () {
    repDecidedCases($this);
    $range = '?from='.repDay(-120).'&to='.repDay();

    $court = $this->getJson('/api/v1/reports/taxation-outcomes'.$range.'&filter[forum]=high_court')->json();
    expect($court['data'])->toHaveCount(1)->and($court['meta']['summary'])->toBe(['cases' => 1, 'claimed' => 120_000_00, 'taken_off' => 20_000_00, 'average_share' => 1667, 'rule_77_cases' => 0])
        ->and(collect($this->getJson('/api/v1/reports/taxation-outcomes'.$range.'&sort=claimed')->json('data'))->pluck('bill.number')->all())->toBe(['BILL-D-4', 'BILL-D-1'])
        ->and(collect($this->getJson('/api/v1/reports/taxation-outcomes'.$range.'&sort=-share')->json('data'))->pluck('bill.number')->all())->toBe(['BILL-D-4', 'BILL-D-1'])
        ->and(collect($this->getJson('/api/v1/reports/taxation-outcomes'.$range.'&q=amina')->json('data'))->pluck('bill.number')->all())->toBe(['BILL-D-1']);

    // Decision dates outside the range leave the case out.
    expect($this->getJson('/api/v1/reports/taxation-outcomes?from='.repDay(-5).'&to='.repDay())->json('meta.summary.cases'))->toBe(1);
});

it('agrees with the dashboard on taxation', function () {
    repDecidedCases($this);
    $range = '?from='.repDay(-120).'&to='.repDay();

    $summary = $this->getJson('/api/v1/reports/taxation-outcomes'.$range)->json('meta.summary');
    $dashboard = $this->getJson('/api/v1/dashboard/performance'.$range)->json('data.taxation');

    expect(['cases' => $dashboard['cases'], 'claimed' => $dashboard['claimed'], 'taken_off' => $dashboard['taken_off'], 'average_share' => $dashboard['average_share']])
        ->toBe(['cases' => $summary['cases'], 'claimed' => $summary['claimed'], 'taken_off' => $summary['taken_off'], 'average_share' => $summary['average_share']]);
});

it('leaves an open taxation case out', function () {
    repDecidedCases($this);
    DB::table('taxations')->where('bill_id', $this->b4->id)->update(['status' => 'open', 'decision_on' => null]);

    expect($this->getJson('/api/v1/reports/taxation-outcomes?from='.repDay(-120).'&to='.repDay())->json('meta.summary.cases'))->toBe(1);
});

// ---------------------------------------------------------------- Report 8: compliance exceptions

it('lists the three compliance checks as one list (Report 8)', function () {
    $response = $this->getJson('/api/v1/reports/compliance-exceptions?sort=-amount')->assertOk();
    assertContract($response, 'complianceExceptionListResponse');
    $rows = collect($response->json('data'));

    expect($rows)->toHaveCount(3)
        ->and($response->json('meta.counts'))->toBe(['below_scale' => 1, 'no_engagement_letter' => 2, 'election_not_notified' => 0])
        // B1 is 20,000 short of the scale minimum.
        ->and($rows[0])->toMatchArray([
            'id' => $this->b1->id, 'type' => 'below_scale', 'title' => 'BILL-D-1', 'reference' => $this->m1->reference, 'subtitle' => 'Acme Holdings',
            'date' => repDay(-40), 'amount' => 20_000_00, 'advocate_name' => 'Amina Hassan', 'link' => ['kind' => 'bill', 'id' => $this->b1->id],
        ])
        ->and($rows->where('type', 'no_engagement_letter')->pluck('title')->sort()->values()->all())->toBe(['Acme lease', 'Acme purchase'])
        ->and($rows->where('type', 'no_engagement_letter')->first()['amount'])->toBeNull()
        ->and($rows->where('type', 'no_engagement_letter')->first()['link']['kind'])->toBe('matter');
});

it('filters the exceptions by type and keeps the counts of every type', function () {
    $response = $this->getJson('/api/v1/reports/compliance-exceptions?filter[type]=no_engagement_letter')->assertOk();

    expect($response->json('data'))->toHaveCount(2)->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.counts'))->toBe(['below_scale' => 1, 'no_engagement_letter' => 2, 'election_not_notified' => 0]);

    $searched = $this->getJson('/api/v1/reports/compliance-exceptions?q=bill-d-1')->json();
    expect($searched['data'])->toHaveCount(1)->and($searched['meta']['counts'])->toBe(['below_scale' => 1, 'no_engagement_letter' => 0, 'election_not_notified' => 0]);

    expect(collect($this->getJson('/api/v1/reports/compliance-exceptions?filter[type]=below_scale,election_not_notified')->json('data'))->pluck('type')->all())->toBe(['below_scale']);
});

it('has the same counts as the dashboard compliance card', function () {
    $counts = $this->getJson('/api/v1/reports/compliance-exceptions')->json('meta.counts');
    $card = collect($this->getJson('/api/v1/dashboard/compliance')->json('data'))->keyBy('key');

    expect($counts)->toBe(['below_scale' => $card['below_scale']['count'], 'no_engagement_letter' => $card['no_engagement_letter']['count'], 'election_not_notified' => $card['election_not_notified']['count']]);
});

// ---------------------------------------------------------------- Report 9: productivity

function repProductivityFixtures(object $t): void
{
    repWip($t);

    DB::table('matters')->where('id', $t->m1->id)->update(['opened_on' => repDay(-60), 'completed_on' => repDay(-110)]);
    DB::table('matters')->where('id', $t->m2->id)->update(['opened_on' => repDay(-200)]);
}

it('gives one row per advocate (Report 9)', function () {
    repProductivityFixtures($this);

    $response = $this->getJson('/api/v1/reports/productivity?from='.repDay(-120).'&to='.repDay())->assertOk();
    assertContract($response, 'productivityResponse');
    $rows = collect($response->json('data.rows'))->keyBy('advocate_name');

    expect($rows->keys()->all())->toBe(['Amina Hassan', 'Zawadi Njoki'])
        ->and($rows['Amina Hassan']['advocate_id'])->toBe($this->amina->public_id)->and($rows['Amina Hassan']['role'])->toBe('associate')
        // Amina: M1 and M3 open; M1 opened and completed in the period; 3 estimates; B1, B2, B3 billed 348,000; collected 16,000;
        // owes 100,000 + 116,000 + 116,000; WIP is M3's latest estimate (58,000); M1 was completed 110 days ago and first billed 100 days ago.
        ->and($rows['Amina Hassan'])->toMatchArray([
            'matters_open' => 2, 'matters_opened' => 1, 'matters_completed' => 1, 'estimates' => 3, 'bills_issued' => 3, 'billed' => 348_000_00,
            'collected' => 16_000_00, 'outstanding' => 332_000_00, 'wip' => 58_000_00, 'avg_days_to_bill' => 10,
        ])
        // Zawadi: M2 and M4 open; M2 opened before the period; B4; WIP is M4's estimate (20,000).
        ->and($rows['Zawadi Njoki'])->toMatchArray([
            'matters_open' => 2, 'matters_opened' => 0, 'matters_completed' => 0, 'estimates' => 1, 'bills_issued' => 1, 'billed' => 116_000_00,
            'collected' => 0, 'outstanding' => 116_000_00, 'wip' => 20_000_00, 'avg_days_to_bill' => null,
        ])
        ->and($response->json('data.totals'))->toBe([
            'matters_open' => 4, 'matters_opened' => 1, 'matters_completed' => 1, 'estimates' => 4, 'bills_issued' => 4, 'billed' => 464_000_00,
            'collected' => 16_000_00, 'outstanding' => 448_000_00, 'wip' => 78_000_00,
        ]);
});

it('agrees with the dashboard on work in progress, billing and what is owed', function () {
    repProductivityFixtures($this);
    $range = '?from='.repDay(-120).'&to='.repDay();

    $totals = $this->getJson('/api/v1/reports/productivity'.$range)->json('data.totals');
    $summary = $this->getJson('/api/v1/dashboard/summary'.$range)->json('data');
    $unbilled = $this->getJson('/api/v1/reports/unbilled-work')->json('meta.total_amount');
    $debtors = collect($this->getJson('/api/v1/reports/aged-debtors')->json('data'))->sum('total');

    expect($totals['wip'])->toBe($summary['wip']['total'])->and($totals['wip'])->toBe($unbilled)
        ->and($totals['billed'])->toBe($summary['billed']['total'])->and($totals['bills_issued'])->toBe($summary['billed']['count'])
        ->and($totals['collected'])->toBe($summary['collected']['total'])
        ->and($totals['outstanding'])->toBe($summary['outstanding']['total'])->and($totals['outstanding'])->toBe($debtors);
});

it('counts an estimate on the Nairobi day it was created', function () {
    $estimate = repEstimate($this->firm, $this->m1, $this->amina, ['status' => 'draft', 'accepted_on' => null]);
    $count = fn () => collect($this->getJson('/api/v1/reports/productivity?from='.repDay().'&to='.repDay())->json('data.rows'))->keyBy('advocate_name')['Amina Hassan']['estimates'];

    // 23:30 Nairobi today (20:30 UTC) is in today's range; 23:30 Nairobi yesterday is not.
    DB::table('estimates')->where('id', $estimate->id)->update(['created_at' => OrderCalendar::make()->day(repDay(1))->utc()->subMinutes(30)->format('Y-m-d H:i:s')]);
    expect($count())->toBe(1);

    DB::table('estimates')->where('id', $estimate->id)->update(['created_at' => OrderCalendar::make()->day(repDay())->utc()->subMinutes(30)->format('Y-m-d H:i:s')]);
    expect($count())->toBe(0);
});

it('leaves out advocates who are not active, and non-advocates', function () {
    $this->zawadi->forceFill(['active' => false])->save();
    $this->partner->forceFill(['is_advocate' => false])->save();

    expect(collect($this->getJson('/api/v1/reports/productivity')->json('data.rows'))->pluck('advocate_name')->all())->toBe(['Amina Hassan']);
});

// ---------------------------------------------------------------- who sees what

it('gives an associate exactly what a partner filtered to them sees', function () {
    repProductivityFixtures($this);
    repDecidedCases($this);
    repScheduleTwoBill($this);
    $range = '?from='.repDay(-120).'&to='.repDay();
    $paths = ['aged-debtors', 'unbilled-work', 'fees-by-schedule', 'taxation-outcomes', 'compliance-exceptions', 'productivity'];

    $filtered = [];
    foreach ($paths as $path) {
        $filtered[$path] = $this->getJson("/api/v1/reports/{$path}{$range}&advocate_id={$this->amina->public_id}")->assertOk()->json();
    }

    $this->actingAs($this->amina);
    foreach ($paths as $path) {
        $own = $this->getJson("/api/v1/reports/{$path}{$range}")->assertOk()->json();
        expect($own['data'])->toBe($filtered[$path]['data'], $path)->and($own['meta'] ?? null)->toBe($filtered[$path]['meta'] ?? null, $path);
    }

    // Amina's own: B1, B2, B3 and the Schedule 2 bill, never Zawadi's B4; and only her own productivity row.
    expect($this->getJson('/api/v1/reports/aged-debtors')->json('data.0.bills'))->toBe(4)
        ->and(collect($this->getJson("/api/v1/reports/productivity{$range}")->json('data.rows'))->pluck('advocate_name')->all())->toBe(['Amina Hassan'])
        ->and($this->getJson("/api/v1/reports/taxation-outcomes{$range}")->json('meta.summary.cases'))->toBe(1);
});

it('ignores advocate_id for an associate, and gives an unknown advocate no rows', function () {
    $this->actingAs($this->amina);
    expect($this->getJson('/api/v1/reports/aged-debtors?advocate_id='.$this->zawadi->public_id)->json('data.0.bills'))->toBe(3);

    $this->actingAs($this->partner);
    expect($this->getJson('/api/v1/reports/aged-debtors?advocate_id=nobody')->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/reports/productivity?advocate_id=nobody')->json('data.rows'))->toBe([]);
});

it('does not show another firm\'s figures', function () {
    $other = Firm::factory()->create();
    $client = Client::factory()->create(['firm_id' => $other->id]);
    $matter = Matter::factory()->create(['firm_id' => $other->id, 'client_id' => $client->id]);
    Bill::factory()->issued('BILL-X-1', repDay(-10))->create(['matter_id' => $matter->id]);

    expect($this->getJson('/api/v1/reports/aged-debtors')->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/v1/reports/fees-by-schedule')->json('data.totals.bills'))->toBe(4);
});

it('requires a session', function () {
    $this->app['auth']->forgetGuards();
    $this->flushSession();

    $this->getJson('/api/v1/reports/aged-debtors')->assertUnauthorized();
    $this->getJson('/api/v1/clients/'.$this->m1->client_id.'/statement')->assertUnauthorized();
});

// ---------------------------------------------------------------- the client statement

it('writes a statement that runs from the opening balance (Statement)', function () {
    $clientId = $this->m1->client_id;

    $response = $this->getJson("/api/v1/clients/{$clientId}/statement?from=".repDay(-30).'&to='.repDay())->assertOk();
    assertContract($response, 'statementResponse');
    $data = $response->json('data');

    // Before the range: B2 (-100) and B1 (-40) are billed, 232,000. In it: B4 (-27), B3 (-5) and B1's payment (-5).
    expect($data['client']['name'])->toBe('Acme Holdings')
        ->and($data['from'])->toBe(repDay(-30))->and($data['to'])->toBe(repDay())
        ->and($data['opening_balance'])->toBe(232_000_00)
        ->and($data['entries'])->toHaveCount(3)
        ->and($data['entries'][0])->toMatchArray(['date' => repDay(-27), 'type' => 'bill', 'reference' => 'BILL-D-4', 'debit' => 116_000_00, 'credit' => 0, 'balance' => 348_000_00, 'bill_id' => $this->b4->id])
        ->and(collect($data['entries'])->pluck('type')->sort()->values()->all())->toBe(['bill', 'bill', 'payment'])
        ->and($data['totals'])->toBe(['debit' => 232_000_00, 'credit' => 16_000_00])
        ->and($data['closing_balance'])->toBe(448_000_00)
        ->and(collect($data['entries'])->last()['balance'])->toBe(448_000_00);
});

it('ties the closing balance to what the client owes, through every kind of entry', function () {
    $clientId = $this->m1->client_id;

    // A payment on B3 that is voided today, a write-off on B3, and a taxation decision that cuts B4 to 100,000.
    Payment::query()->forceCreate([
        'firm_id' => $this->firm->id, 'bill_id' => $this->b3->id, 'client_id' => $this->b3->client_id, 'matter_id' => $this->m1->id,
        'number' => 'RCT-D-9', 'amount_cents' => 8_000_00, 'paid_on' => repDay(-3), 'method' => 'cash', 'recorded_by' => $this->partner->id, 'position' => 1,
        'voided_at' => now(), 'voided_by' => $this->partner->id, 'void_reason' => 'Bounced',
    ]);
    DB::table('write_offs')->insert(['id' => (string) Str::uuid(), 'firm_id' => $this->firm->id, 'bill_id' => $this->b3->id, 'amount_cents' => 6_000_00, 'reason' => 'Goodwill', 'written_off_on' => repDay(-1), 'recorded_by' => $this->partner->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('bills')->where('id', $this->b4->id)->update(['allowed_total_cents' => 100_000_00, 'taxed_on' => repDay(-2)]);

    $data = $this->getJson("/api/v1/clients/{$clientId}/statement?from=".repDay(-120).'&to='.repDay())->assertOk()->json('data');
    $byType = collect($data['entries'])->groupBy('type');

    expect($byType->keys()->sort()->values()->all())->toBe(['bill', 'payment', 'payment_reversal', 'taxation', 'write_off'])
        ->and($byType['taxation'][0])->toMatchArray(['date' => repDay(-2), 'debit' => 0, 'credit' => 16_000_00, 'bill_id' => $this->b4->id])
        ->and($byType['write_off'][0])->toMatchArray(['date' => repDay(-1), 'credit' => 6_000_00])
        ->and($byType['payment_reversal'][0])->toMatchArray(['date' => repDay(), 'debit' => 8_000_00, 'credit' => 0, 'reference' => 'RCT-D-9'])
        ->and($data['opening_balance'])->toBe(0);

    $owed = Bill::query()->where('client_id', $clientId)->get()->sum(fn (Bill $b) => (int) $b->balanceDue());
    // 464,000 billed - 16,000 (B1 paid) - 16,000 (taxed off B4) - 6,000 (written off) = 426,000.
    expect($data['closing_balance'])->toBe($owed)->and($owed)->toBe(426_000_00)
        ->and($data['totals']['debit'] - $data['totals']['credit'])->toBe($data['closing_balance']);

    // Each running balance is the one before it, moved by the entry.
    $running = 0;
    foreach ($data['entries'] as $entry) {
        $running += $entry['debit'] - $entry['credit'];
        expect($entry['balance'])->toBe($running);
    }
});

it('ages the statement the same way as the dashboard', function () {
    $clientId = $this->m1->client_id;

    $statement = $this->getJson("/api/v1/clients/{$clientId}/statement")->json('data.ageing');

    expect($statement)->toBe($this->getJson('/api/v1/dashboard/ageing')->json('data'));
});

it('leaves out drafts and superseded bills on the statement', function () {
    Bill::factory()->create(['matter_id' => $this->m1->id, 'created_by' => $this->amina->id]);
    DB::table('bills')->where('id', $this->b2->id)->update(['status' => 'superseded']);

    $data = $this->getJson('/api/v1/clients/'.$this->m1->client_id.'/statement?from='.repDay(-120).'&to='.repDay())->json('data');

    expect(collect($data['entries'])->where('type', 'bill')->pluck('reference')->sort()->values()->all())->toBe(['BILL-D-1', 'BILL-D-3', 'BILL-D-4']);
});

it('answers a statement request 404, then 403, then 422', function () {
    $clientId = $this->m1->client_id;

    // An associate may not read the firm-wide ledger (a known client is 403; an unknown one is 404 first).
    $this->actingAs($this->amina);
    $this->getJson("/api/v1/clients/{$clientId}/statement")->assertForbidden();
    $this->getJson('/api/v1/clients/'.Str::uuid().'/statement')->assertNotFound();
    $this->getJson('/api/v1/clients/not-an-id/statement')->assertNotFound();

    $this->actingAs($this->partner);
    $this->getJson("/api/v1/clients/{$clientId}/statement?from=".repDay().'&to='.repDay(-1))->assertStatus(422)->assertJsonValidationErrors(['from']);
    $this->getJson("/api/v1/clients/{$clientId}/statement?to=soon")->assertStatus(422)->assertJsonValidationErrors(['to']);
});

it('lets accounts and admin read a statement, and not another firm\'s client', function () {
    $clientId = $this->m1->client_id;

    foreach ([FirmRole::Accounts, FirmRole::Admin] as $role) {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id]);
        $this->firm->users()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        $this->getJson("/api/v1/clients/{$clientId}/statement")->assertOk();
    }

    $other = Client::factory()->create(['firm_id' => Firm::factory()->create()->id]);
    $this->getJson("/api/v1/clients/{$other->id}/statement")->assertNotFound();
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

    it('serves every report and a statement in the contract shape, and the figures agree', function () {
        $this->seed(DemoSeeder::class);
        ($this->as)('test@example.com');

        assertContract($this->getJson('/api/v1/reports/aged-debtors')->assertOk(), 'agedDebtorListResponse');
        assertContract($this->getJson('/api/v1/reports/unbilled-work')->assertOk(), 'unbilledListResponse');
        assertContract($this->getJson('/api/v1/reports/fees-by-schedule')->assertOk(), 'feesByScheduleResponse');
        assertContract($this->getJson('/api/v1/reports/taxation-outcomes')->assertOk(), 'taxationOutcomeListResponse');
        assertContract($this->getJson('/api/v1/reports/compliance-exceptions')->assertOk(), 'complianceExceptionListResponse');
        assertContract($this->getJson('/api/v1/reports/productivity')->assertOk(), 'productivityResponse');

        $debtors = collect($this->getJson('/api/v1/reports/aged-debtors?per_page=100')->json('data'));
        $summary = $this->getJson('/api/v1/dashboard/summary')->json('data');
        expect($debtors->sum('total'))->toBe($summary['outstanding']['total'])
            ->and($this->getJson('/api/v1/reports/unbilled-work')->json('meta.total_amount'))->toBe($summary['wip']['total'])
            ->and($this->getJson('/api/v1/reports/productivity')->json('data.totals.wip'))->toBe($summary['wip']['total']);

        $fees = $this->getJson('/api/v1/reports/fees-by-schedule')->json('data');
        expect($fees['totals']['billed'])->toBe($summary['billed']['total'])->and($fees['totals']['bills'])->toBe($summary['billed']['count']);

        $first = $debtors->first();
        expect($first)->not->toBeNull();
        $statement = $this->getJson("/api/v1/clients/{$first['client_id']}/statement")->assertOk();
        assertContract($statement, 'statementResponse');
        expect($statement->json('data.closing_balance'))->toBeGreaterThanOrEqual($first['total']);
    });

    it('gives an associate exactly what a partner filtered to them sees', function () {
        $this->seed(DemoSeeder::class);
        ($this->as)('test@example.com');
        $amina = User::query()->where('email', 'associate@example.com')->firstOrFail();

        $paths = ['aged-debtors', 'unbilled-work', 'fees-by-schedule', 'taxation-outcomes', 'compliance-exceptions', 'productivity'];
        $filtered = [];
        foreach ($paths as $path) {
            $filtered[$path] = $this->getJson("/api/v1/reports/{$path}?advocate_id={$amina->public_id}")->assertOk()->json('data');
        }

        ($this->as)('associate@example.com');
        foreach ($paths as $path) {
            expect($this->getJson("/api/v1/reports/{$path}")->assertOk()->json('data'))->toBe($filtered[$path], $path);
        }
    });
});