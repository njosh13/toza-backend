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