<?php

declare(strict_types=1);

use App\Domain\Billing\InterestCalculator;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Support\OrderCalendar;
use Illuminate\Console\Scheduling\Schedule;

/*
 * Payments, write-offs and Rule 7 interest (api-contract section 9), plus the Rule 6 daily job.
 */

function payDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $make = function (FirmRole $role): User {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $make(FirmRole::Associate);
    $this->zawadi = $make(FirmRole::Associate);
    $this->accounts = $make(FirmRole::Accounts);
    $this->admin = $make(FirmRole::Admin);

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance]);

    // An issued bill of KES 116,000 delivered N days ago, deemed agreed (set explicitly) 30 days after delivery.
    $this->bill = fn (int $deliveredAgo = 40, string $number = 'BILL-P-1') => Bill::factory()->issued($number, payDay(-$deliveredAgo))->create(['matter_id' => $this->matter->id, 'created_by' => $this->amina->id, 'deemed_agreed_on' => payDay(30 - $deliveredAgo)]);
    $this->pay = fn (Bill $bill, array $body = []) => $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 16_000_00, 'paid_on' => payDay(), 'method' => 'mpesa', ...$body]);
});

// ---------------------------------------------------------------- record

it('records a part-payment with a receipt number, balance_after and the bill\'s new state', function () {
    $bill = ($this->bill)();

    $response = ($this->pay)($bill, ['reference' => 'SJK4X9T2LP'])->assertCreated();
    assertContract($response, 'paymentResponse');

    $year = OrderCalendar::make()->today()->format('Y');
    $response->assertJsonPath('data.number', "RCT-{$year}-0001")
        ->assertJsonPath('data.amount', 16_000_00)
        ->assertJsonPath('data.reference', 'SJK4X9T2LP')
        ->assertJsonPath('data.method', 'mpesa')
        ->assertJsonPath('data.bill_id', $bill->id)
        ->assertJsonPath('data.client_id', $this->client->id)
        ->assertJsonPath('data.matter_id', $this->matter->id)
        ->assertJsonPath('data.recorded_by_id', $this->partner->public_id)
        ->assertJsonPath('data.balance_after', 100_000_00)
        ->assertJsonPath('data.voided_at', null)
        ->assertJsonPath('data.allowed_actions', ['void'])
        ->assertJsonPath('data.client.name', 'Acme Holdings')
        ->assertJsonPath('data.bill.number', 'BILL-P-1')
        ->assertJsonPath('data.bill.total', 116_000_00)
        ->assertJsonPath('data.bill.balance_due', 100_000_00)
        ->assertJsonPath('data.bill.settlement_state', 'part_paid');

    ($this->pay)($bill, ['amount' => 100_000_00])->assertCreated()->assertJsonPath('data.number', "RCT-{$year}-0002")->assertJsonPath('data.balance_after', 0)->assertJsonPath('data.bill.settlement_state', 'paid');

    $this->getJson("/api/v1/bills/{$bill->id}")->assertJsonPath('data.paid_total', 116_000_00)->assertJsonPath('data.balance_due', 0)->assertJsonPath('data.settlement_state', 'paid')
        ->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'revise']);
});

it('rejects an overpayment (422 on amount) and a bill that is already paid (409)', function () {
    $bill = ($this->bill)();

    ($this->pay)($bill, ['amount' => 116_000_01])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    ($this->pay)($bill, ['amount' => 116_000_00])->assertCreated();
    ($this->pay)($bill, ['amount' => 1])->assertStatus(409)->assertJsonPath('current_status', 'issued');
    expect(Payment::query()->count())->toBe(1);
});

it('validates the payment body', function () {
    $bill = ($this->bill)();

    ($this->pay)($bill, ['amount' => 0])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    ($this->pay)($bill, ['amount' => 10.5])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    ($this->pay)($bill, ['paid_on' => payDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['paid_on']);
    ($this->pay)($bill, ['method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors(['method']);
    $this->postJson("/api/v1/bills/{$bill->id}/payments", [])->assertUnprocessable()->assertJsonValidationErrors(['amount', 'paid_on', 'method']);
});

it('takes payments only on issued, agreed, disputed or taxed bills', function () {
    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);
    ($this->pay)($draft)->assertStatus(409)->assertJsonPath('current_status', 'draft');

    foreach (['agreed', 'disputed', 'taxed'] as $status) {
        $bill = Bill::factory()->issued("BILL-S-{$status}")->create(['matter_id' => $this->matter->id, 'status' => $status]);
        ($this->pay)($bill)->assertCreated();
    }

    $superseded = Bill::factory()->issued('BILL-S-old')->create(['matter_id' => $this->matter->id, 'status' => 'superseded']);
    ($this->pay)($superseded)->assertStatus(409);
});

it('lets partner, associate and accounts record a payment, not admin; associates only on their own bills', function () {
    $bill = ($this->bill)();

    $this->actingAs($this->admin);
    ($this->pay)($bill)->assertForbidden();

    foreach ([$this->accounts, $this->amina, $this->partner] as $user) {
        $this->actingAs($user);
        ($this->pay)($bill, ['amount' => 1_000_00])->assertCreated();
    }

    $this->actingAs($this->zawadi);
    ($this->pay)($bill)->assertNotFound();
});

it('pays against a taxed bill\'s allowed total', function () {
    $bill = Bill::factory()->issued('BILL-TX')->create(['matter_id' => $this->matter->id, 'status' => 'taxed', 'allowed_total_cents' => 50_000_00, 'taxed_on' => '2026-03-01']);

    ($this->pay)($bill, ['amount' => 50_000_01])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    ($this->pay)($bill, ['amount' => 50_000_00])->assertCreated()->assertJsonPath('data.balance_after', 0)->assertJsonPath('data.bill.total', 116_000_00)->assertJsonPath('data.bill.settlement_state', 'paid');
});

// ---------------------------------------------------------------- void

it('voids a payment as a reversal: it stays, leaves the totals, and has no balance_after', function () {
    $bill = ($this->bill)();
    $first = ($this->pay)($bill, ['amount' => 10_000_00])->json('data.id');
    $second = ($this->pay)($bill, ['amount' => 20_000_00])->json('data.id');

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/payments/{$first}/void", ['reason' => 'Entered twice'])->assertForbidden();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/payments/{$first}/void", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $response = $this->postJson("/api/v1/payments/{$first}/void", ['reason' => 'Entered twice'])->assertOk();
    assertContract($response, 'paymentResponse');
    $response->assertJsonPath('data.void_reason', 'Entered twice')->assertJsonPath('data.voided_by_id', $this->partner->public_id)->assertJsonPath('data.balance_after', null)
        ->assertJsonPath('data.allowed_actions', [])->assertJsonPath('data.bill.balance_due', 96_000_00);
    expect($response->json('data.voided_at'))->not->toBeNull();

    $this->postJson("/api/v1/payments/{$first}/void", ['reason' => 'Again'])->assertStatus(409);
    $this->getJson("/api/v1/bills/{$bill->id}")->assertJsonPath('data.paid_total', 20_000_00)->assertJsonPath('data.balance_due', 96_000_00);
    expect(Payment::query()->count())->toBe(2);

    // balance_after is what the bill owed right after THAT payment, so the voided one no longer counts in it.
    $list = collect($this->getJson('/api/v1/payments')->json('data'))->keyBy('id');
    expect($list[$second]['balance_after'])->toBe(96_000_00)->and($list[$first]['balance_after'])->toBeNull();
});

it('works out balance_after in the order the payments were applied, with write-offs up to then', function () {
    $bill = ($this->bill)();
    $a = ($this->pay)($bill, ['amount' => 10_000_00, 'paid_on' => payDay(-5)])->json('data.id');
    $b = ($this->pay)($bill, ['amount' => 5_000_00, 'paid_on' => payDay(-9)])->json('data.id');     // an earlier date, entered later
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 1_000_00, 'reason' => 'Rounding', 'written_off_on' => payDay(-7)])->assertCreated();
    $c = ($this->pay)($bill, ['amount' => 2_000_00, 'paid_on' => payDay(-5)])->json('data.id');     // same day as $a, entered after it

    $balance = fn (string $id) => collect($this->getJson('/api/v1/payments')->json('data'))->firstWhere('id', $id)['balance_after'];

    expect($balance($b))->toBe(116_000_00 - 5_000_00)
        ->and($balance($a))->toBe(116_000_00 - 5_000_00 - 1_000_00 - 10_000_00)
        ->and($balance($c))->toBe(116_000_00 - 5_000_00 - 1_000_00 - 10_000_00 - 2_000_00);
});

it('answers 404 when voiding another associate\'s payment, and 403 for accounts', function () {
    $bill = ($this->bill)();
    $id = ($this->pay)($bill)->json('data.id');

    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/payments/{$id}/void", ['reason' => 'Mistake'])->assertForbidden();

    $this->actingAs($this->zawadi);
    $this->postJson("/api/v1/payments/{$id}/void", ['reason' => 'Mistake'])->assertNotFound();
});

it('refuses to delete a payment in the model', function () {
    $id = ($this->pay)(($this->bill)())->json('data.id');

    expect(fn () => Payment::query()->findOrFail($id)->delete())->toThrow(RuntimeException::class);
});

// ---------------------------------------------------------------- write-offs

it('writes off part of a balance, then the rest, and answers with the updated bill', function () {
    $bill = ($this->bill)();

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 1_000_00, 'reason' => 'Goodwill'])->assertForbidden();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 1_000_00, 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['reason' => 'Goodwill'])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 1_000_00, 'reason' => 'Goodwill', 'written_off_on' => payDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['written_off_on']);
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 116_000_01, 'reason' => 'Goodwill'])->assertUnprocessable()->assertJsonValidationErrors(['amount']);

    $part = $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 16_000_00, 'reason' => 'Goodwill'])->assertCreated();
    assertContract($part, 'billResponse');
    $part->assertJsonPath('data.written_off_total', 16_000_00)->assertJsonPath('data.balance_due', 100_000_00)->assertJsonPath('data.settlement_state', 'part_paid');

    $all = $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 100_000_00, 'reason' => 'Client insolvent', 'written_off_on' => payDay(-1)])->assertCreated();
    $all->assertJsonPath('data.balance_due', 0)->assertJsonPath('data.settlement_state', 'written_off')->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'revise']);

    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 1, 'reason' => 'More'])->assertStatus(409);
    ($this->pay)($bill)->assertStatus(409);
});

it('writes off only on a bill that is owed money', function () {
    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);

    $this->postJson("/api/v1/bills/{$draft->id}/write-offs", ['amount' => 1_00, 'reason' => 'Goodwill'])->assertStatus(409);
});

// ---------------------------------------------------------------- list

it('lists payments with filters, search and sort, scoped to the associate\'s own bills', function () {
    $mine = ($this->bill)(40, 'BILL-M');
    $other = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->zawadi->id, 'matter_type' => MatterType::Conveyance]);
    $theirs = Bill::factory()->issued('BILL-T')->create(['matter_id' => $other->id, 'created_by' => $this->zawadi->id]);

    $a = ($this->pay)($mine, ['amount' => 5_000_00, 'paid_on' => payDay(-3), 'reference' => 'REF-ALPHA'])->json('data.id');
    $b = ($this->pay)($mine, ['amount' => 9_000_00, 'paid_on' => payDay(-1), 'method' => 'bank'])->json('data.id');
    $c = ($this->pay)($theirs, ['amount' => 7_000_00, 'paid_on' => payDay(-2)])->json('data.id');

    $list = $this->getJson('/api/v1/payments')->assertOk();
    assertContract($list, 'paymentListResponse');
    $ids = fn (string $query) => collect($this->getJson("/api/v1/payments?{$query}")->json('data'))->pluck('id')->all();

    expect($list->json('data.*.id'))->toBe([$b, $c, $a])
        ->and($ids('sort=paid_on'))->toBe([$a, $c, $b])
        ->and($ids('sort=-amount'))->toBe([$b, $c, $a])
        ->and($ids('sort=amount'))->toBe([$a, $c, $b])
        ->and($ids('filter[method]=bank'))->toBe([$b])
        ->and($ids("filter[bill_id]={$theirs->id}"))->toBe([$c])
        ->and($ids("filter[client_id]={$this->client->id}"))->toBe([$b, $c, $a])
        ->and($ids('filter[paid_on][gte]='.payDay(-2)))->toBe([$b, $c])
        ->and($ids('filter[paid_on][lte]='.payDay(-2)))->toBe([$c, $a])
        ->and($ids('q=REF-ALPHA'))->toBe([$a])
        ->and($ids('q=Acme'))->toBe([$b, $c, $a])
        ->and($ids('q=RCT-'))->toBe([$b, $c, $a])
        ->and($ids('q=nothing-like-this'))->toBe([]);

    $this->actingAs($this->amina);
    expect($this->getJson('/api/v1/payments')->json('data.*.id'))->toBe([$b, $a]);

    $this->actingAs($this->accounts);
    expect($this->getJson('/api/v1/payments')->json('meta.total'))->toBe(3);
});

// ---------------------------------------------------------------- interest (Rule 7)

it('rounds simple interest half up per segment, in whole integers', function () {
    // 116,000.00 x 14% x 10 / 365 = 444.9315... => 444.93
    expect(InterestCalculator::interest(116_000_00, 10))->toBe(444_93)
        ->and(InterestCalculator::interest(0, 30))->toBe(0)
        ->and(InterestCalculator::interest(100_00, 0))->toBe(0)
        // 1,000.00 x 14% x 1 / 365 = 0.3835616... => 0.38
        ->and(InterestCalculator::interest(1_000_00, 1))->toBe(38)
        // exactly half: 3650 cents x 14% x 5 / 365 = 7.0 (no rounding needed)
        ->and(InterestCalculator::interest(3_650_00, 5))->toBe(7_00)
        // x.5 rounds up: 25 x 1400 x 365 / 3,650,000 = 3.5 => 4
        ->and(InterestCalculator::interest(25, 365))->toBe(4);
});

it('accrues interest in segments on the balance after each payment and write-off, up to but not including as_of', function () {
    $bill = ($this->bill)(40);   // delivered 40 days ago; deemed agreed (interest from) 10 days ago
    $from = $bill->deemed_agreed_on->format('Y-m-d');

    ($this->pay)($bill, ['amount' => 16_000_00, 'paid_on' => payDay(-6)])->assertCreated();
    $this->postJson("/api/v1/bills/{$bill->id}/write-offs", ['amount' => 10_000_00, 'reason' => 'Goodwill', 'written_off_on' => payDay(-3)])->assertCreated();
    ($this->pay)($bill, ['amount' => 1_000_00, 'paid_on' => payDay(-2)])->assertCreated()->json('data.id');
    $voided = ($this->pay)($bill, ['amount' => 50_000_00, 'paid_on' => payDay(-4)])->json('data.id');
    $this->postJson("/api/v1/payments/{$voided}/void", ['reason' => 'Bounced'])->assertOk();

    $response = $this->getJson("/api/v1/bills/{$bill->id}/interest?as_of=".payDay())->assertOk();
    assertContract($response, 'interestResponse');

    $segments = $response->json('data.segments');
    expect($response->json('data'))->toMatchArray(['bill_id' => $bill->id, 'as_of' => payDay(), 'rate' => 1400, 'interest_from' => $from, 'claimed_on' => null, 'days' => 10, 'eligible' => true])
        ->and($segments)->toBe([
            ['from' => $from, 'to' => payDay(-6), 'balance' => 116_000_00, 'days' => 4, 'interest' => InterestCalculator::interest(116_000_00, 4)],
            ['from' => payDay(-6), 'to' => payDay(-3), 'balance' => 100_000_00, 'days' => 3, 'interest' => InterestCalculator::interest(100_000_00, 3)],
            ['from' => payDay(-3), 'to' => payDay(-2), 'balance' => 90_000_00, 'days' => 1, 'interest' => InterestCalculator::interest(90_000_00, 1)],
            ['from' => payDay(-2), 'to' => payDay(), 'balance' => 89_000_00, 'days' => 2, 'interest' => InterestCalculator::interest(89_000_00, 2)],
        ])
        ->and($response->json('data.accrued'))->toBe(array_sum(array_column($segments, 'interest')))
        ->and($response->json('data.method'))->toBeString()->and($response->json('data.note'))->toBeString();
});

it('counts a payment made before interest starts from the first day, and defaults as_of to today', function () {
    $bill = ($this->bill)(40);
    ($this->pay)($bill, ['amount' => 16_000_00, 'paid_on' => payDay(-30)])->assertCreated();

    $data = $this->getJson("/api/v1/bills/{$bill->id}/interest")->assertOk()->json('data');

    expect($data['as_of'])->toBe(payDay())->and($data['segments'])->toHaveCount(1)->and($data['segments'][0]['balance'])->toBe(100_000_00)
        ->and($data['accrued'])->toBe(InterestCalculator::interest(100_000_00, 10));
});

it('accrues nothing before interest starts, or on a bill that is not yet issued', function () {
    $bill = ($this->bill)(5);   // deemed agreed in 25 days
    $early = $this->getJson("/api/v1/bills/{$bill->id}/interest")->assertOk()->json('data');
    expect($early['accrued'])->toBe(0)->and($early['days'])->toBe(0)->and($early['segments'])->toBe([])->and($early['eligible'])->toBeTrue()->and($early['note'])->toContain($bill->deemed_agreed_on->format('Y-m-d'));

    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);
    $none = $this->getJson("/api/v1/bills/{$draft->id}/interest")->assertOk();
    assertContract($none, 'interestResponse');
    expect($none->json('data.eligible'))->toBeFalse()->and($none->json('data.interest_from'))->toBeNull()->and($none->json('data.accrued'))->toBe(0);

    $this->getJson("/api/v1/bills/{$bill->id}/interest?as_of=not-a-date")->assertUnprocessable()->assertJsonValidationErrors(['as_of']);
});

it('claims interest once the bill is deemed agreed and owes money; the date is checked', function () {
    $bill = ($this->bill)(40);

    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", ['claimed_on' => payDay()])->assertForbidden();

    $this->actingAs($this->amina);
    $this->getJson("/api/v1/bills/{$bill->id}")->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'revise', 'record_payment', 'write_off', 'claim_interest']);
    $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", [])->assertUnprocessable()->assertJsonValidationErrors(['claimed_on']);
    $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", ['claimed_on' => payDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['claimed_on']);
    $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", ['claimed_on' => payDay(-41)])->assertUnprocessable()->assertJsonValidationErrors(['claimed_on']);

    $claimed = $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", ['claimed_on' => payDay(-1)])->assertOk();
    assertContract($claimed, 'billResponse');
    $claimed->assertJsonPath('data.interest_claimed_on', payDay(-1))->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'revise', 'record_payment', 'write_off']);

    $this->postJson("/api/v1/bills/{$bill->id}/interest-claim", ['claimed_on' => payDay()])->assertStatus(409);
    $this->getJson("/api/v1/bills/{$bill->id}/interest")->assertJsonPath('data.claimed_on', payDay(-1));
});

it('does not offer an interest claim before the deemed date, on a paid bill, or on a draft', function () {
    $early = ($this->bill)(5, 'BILL-E');
    $this->postJson("/api/v1/bills/{$early->id}/interest-claim", ['claimed_on' => payDay()])->assertStatus(409);

    $paid = ($this->bill)(40, 'BILL-F');
    ($this->pay)($paid, ['amount' => 116_000_00])->assertCreated();
    $this->postJson("/api/v1/bills/{$paid->id}/interest-claim", ['claimed_on' => payDay()])->assertStatus(409);

    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);
    $this->postJson("/api/v1/bills/{$draft->id}/interest-claim", ['claimed_on' => payDay()])->assertStatus(409);

    $superseded = Bill::factory()->issued('BILL-G', payDay(-40))->create(['matter_id' => $this->matter->id, 'status' => 'superseded']);
    $this->postJson("/api/v1/bills/{$superseded->id}/interest-claim", ['claimed_on' => payDay()])->assertStatus(409);
});

// ---------------------------------------------------------------- Rule 6 (the daily job)

it('deems an undisputed issued bill agreed the day after its deemed date, and leaves the others', function () {
    $due = ($this->bill)(32, 'BILL-R-1');      // deemed agreed 2 days ago
    $today = ($this->bill)(30, 'BILL-R-2');    // the date is today or yesterday depending on month length: tested below
    $future = ($this->bill)(5, 'BILL-R-3');
    $disputed = Bill::factory()->issued('BILL-R-4', payDay(-40))->create(['matter_id' => $this->matter->id, 'status' => 'disputed', 'disputed_on' => payDay(-35), 'dispute_reason' => 'x']);
    $applied = Bill::factory()->issued('BILL-R-5', payDay(-40))->create(['matter_id' => $this->matter->id, 'taxation_applied_for_on' => payDay(-35)]);
    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);

    $this->artisan('bills:deem-agreed')->assertSuccessful();

    $due->refresh();
    expect($due->status->value)->toBe('agreed')->and($due->agreement_basis)->toBe('deemed')->and($due->agreed_on->format('Y-m-d'))->toBe($due->deemed_agreed_on->format('Y-m-d'))
        ->and($future->refresh()->status->value)->toBe('issued')
        ->and($disputed->refresh()->status->value)->toBe('disputed')
        ->and($applied->refresh()->status->value)->toBe('issued')
        ->and($draft->refresh()->status->value)->toBe('draft')
        ->and($today->refresh()->deemed_agreed_on)->not->toBeNull();

    // Twice is harmless.
    $this->artisan('bills:deem-agreed')->assertSuccessful();
    expect($due->refresh()->status->value)->toBe('agreed');

    $this->getJson("/api/v1/bills/{$due->id}")->assertJsonPath('data.agreement_basis', 'deemed')->assertJsonPath('data.allowed_actions', ['revise', 'record_payment', 'write_off', 'claim_interest']);
});

it('does not deem a bill agreed on the very day its deemed date falls', function () {
    $bill = Bill::factory()->issued('BILL-DAY', payDay(-10))->create(['matter_id' => $this->matter->id, 'deemed_agreed_on' => payDay()]);

    $this->artisan('bills:deem-agreed')->assertSuccessful();
    expect($bill->refresh()->status->value)->toBe('issued');

    $this->travel(1)->days();
    $this->artisan('bills:deem-agreed')->assertSuccessful();
    expect($bill->refresh()->status->value)->toBe('agreed');
});

it('is on the scheduler, daily after the estimate expiry job, in Nairobi', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'bills:deem-agreed'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('20 0 * * *')->and($event->timezone)->toBe('Africa/Nairobi');
});