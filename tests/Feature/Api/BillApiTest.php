<?php

declare(strict_types=1);

use App\Domain\Billing\Exceptions\BillLockedException;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Models\WriteOff;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Support\Str;

/*
 * Bills (api-contract section 8): CRUD, the lifecycle and its roles, the Rule 3 override, the second reviewer,
 * issue and the frozen snapshot, revisions, the issued-bill lock, and the ownership scope.
 */

function billBody(array $overrides = []): array
{
    return ['inputs' => ['consideration' => 1_250_000_000], 'matter_date' => '2026-11-05', ...$overrides];
}

function billDay(int $plusDays = 0): string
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

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME', 'address' => 'Westlands', 'kra_pin' => 'P000111222Y']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance, 'reference' => 'CONV/1', 'title' => 'Sale of the plot']);
    $this->zawadiMatter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->zawadi->id, 'matter_type' => MatterType::Conveyance]);

    $this->draft = fn (array $overrides = []) => $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, ...$overrides]))->assertCreated()->json('data');

    // Review and issue as the partner, delivered `$ago` days ago; leaves the partner signed in.
    $this->issued = function (array $overrides = [], int $ago = 0) {
        $id = ($this->draft)($overrides)['id'];
        $this->actingAs($this->partner);
        $this->postJson("/api/v1/bills/{$id}/review")->assertOk();

        return $this->postJson("/api/v1/bills/{$id}/issue", ['delivered_on' => billDay(-$ago)])->assertOk()->json('data');
    };
});

// ---------------------------------------------------------------- create and read

it('creates a draft bill in the contract shape, taking client, type and Schedule from the matter', function () {
    $response = $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, 'notes' => 'For Acme', 'disbursements' => [['description' => 'Stamp duty', 'amount' => 500_000_00], ['description' => 'Searches', 'amount' => 5_000_00]]]))->assertCreated();

    assertContract($response, 'billResponse');

    $response->assertJsonPath('data.number', null)
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.client_id', $this->client->id)
        ->assertJsonPath('data.client.id', $this->client->id)
        ->assertJsonPath('data.matter.file_reference', 'CONV/1')
        ->assertJsonPath('data.matter_type', 'conveyance')
        ->assertJsonPath('data.schedule', 1)
        ->assertJsonPath('data.allowed_actions', ['edit', 'delete', 'review'])
        ->assertJsonPath('data.balance_due', null)
        ->assertJsonPath('data.settlement_state', null)
        ->assertJsonPath('data.days_outstanding', null)
        ->assertJsonPath('data.issued_snapshot', null)
        ->assertJsonPath('data.created_by_id', $this->partner->public_id)
        ->assertJsonPath('data.disbursements_total', 505_000_00);

    $data = $response->json('data');
    expect($data['subtotal'])->toBe($data['result_snapshot']['subtotal'])
        ->and($data['subtotal'])->toBe(212_500_00)
        ->and($data['total'])->toBe($data['result_snapshot']['total'] + 505_000_00)
        ->and($data['payable_total'])->toBe($data['total'])
        ->and($data['paid_total'])->toBe(0)
        ->and($data['order_version_id'])->toBe($data['result_snapshot']['order_version']['id'])
        ->and($data['result_snapshot'])->not->toHaveKey('disbursements_total');
});

it('defaults the matter date to the day the matter was opened', function () {
    $this->matter->forceFill(['opened_on' => '2026-11-03'])->save();

    $body = billBody(['matter_id' => $this->matter->id]);
    unset($body['matter_date']);

    $this->postJson('/api/v1/bills', $body)->assertCreated()->assertJsonPath('data.matter_date', '2026-11-03');
});

it('is open to partner and associate only (403 for accounts and admin, 401 for a guest)', function () {
    foreach ([$this->accounts, $this->admin] as $user) {
        $this->actingAs($user);
        $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id]))->assertForbidden();
    }

    $this->actingAs($this->amina);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id]))->assertCreated();

    auth()->logout();
    $this->postJson('/api/v1/bills', billBody())->assertUnauthorized();
});

it('refuses a bill for a matter that is not yours, or does not exist, with 422 on matter_id', function () {
    $this->actingAs($this->amina);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->zawadiMatter->id]))->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => '9f0b6f6e-0000-4000-8000-000000000000']))->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);
    $this->postJson('/api/v1/bills', billBody())->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);
});

it('refuses an incomplete calculation with 422 on inputs, and malformed disbursements', function () {
    $this->postJson('/api/v1/bills', ['matter_id' => $this->matter->id])->assertUnprocessable()->assertJsonValidationErrors(['inputs']);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, 'disbursements' => [['description' => 'Fee', 'amount' => -5]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['disbursements.0.amount']);
});

it('links an estimate of the same matter that was put to the client', function () {
    $estimate = fn (Matter $matter, bool $send) => (function () use ($matter, $send) {
        $id = $this->postJson('/api/v1/estimates', ['matter_type' => 'conveyance', 'matter_date' => '2026-11-05', 'client_id' => $this->client->id, 'prospect' => null, 'matter_id' => $matter->id, 'inputs' => ['consideration' => 1_250_000_000]])->assertCreated()->json('data.id');
        $send && $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => billDay()])->assertOk();

        return $id;
    })();

    $sent = $estimate($this->matter, true);
    $draft = $estimate($this->matter, false);
    $elsewhere = $estimate($this->zawadiMatter, true);

    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, 'estimate_id' => $sent]))->assertCreated()->assertJsonPath('data.estimate_id', $sent);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, 'estimate_id' => $draft]))->assertUnprocessable()->assertJsonValidationErrors(['estimate_id']);
    $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->matter->id, 'estimate_id' => $elsewhere]))->assertUnprocessable()->assertJsonValidationErrors(['estimate_id']);
});

it('updates a draft by merging over it and pricing again, and refuses anything else with 409', function () {
    $bill = ($this->draft)(['notes' => 'First']);

    $this->patchJson("/api/v1/bills/{$bill['id']}", ['inputs' => ['consideration' => 500_000_000]])->assertOk()
        ->assertJsonPath('data.subtotal', 100_000_00)->assertJsonPath('data.notes', 'First');

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$bill['id']}/review")->assertOk();
    $this->patchJson("/api/v1/bills/{$bill['id']}", ['notes' => 'Late'])->assertStatus(409)->assertJsonPath('current_status', 'reviewed')->assertJsonPath('allowed_actions', ['return_to_draft', 'issue']);
});

it('deletes a draft (204) and never an issued bill (409)', function () {
    $draft = ($this->draft)();
    $this->deleteJson("/api/v1/bills/{$draft['id']}")->assertNoContent();
    $this->getJson("/api/v1/bills/{$draft['id']}")->assertNotFound();

    $issued = ($this->issued)();
    $this->deleteJson("/api/v1/bills/{$issued['id']}")->assertStatus(409)->assertJsonPath('current_status', 'issued');
});

// ---------------------------------------------------------------- review

it('lets only a partner review and return to draft', function () {
    $id = ($this->draft)()['id'];

    foreach (['review', 'return-to-draft'] as $action) {
        $this->actingAs($this->amina);
        $this->postJson("/api/v1/bills/{$id}/{$action}")->assertForbidden();
    }

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$id}/review")->assertOk()->assertJsonPath('data.status', 'reviewed')->assertJsonPath('data.reviewed_by_id', $this->partner->public_id)
        ->assertJsonPath('data.allowed_actions', ['return_to_draft', 'issue']);
    $this->postJson("/api/v1/bills/{$id}/review")->assertStatus(409);
    $this->postJson("/api/v1/bills/{$id}/return-to-draft")->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.reviewed_by_id', null);
    $this->postJson("/api/v1/bills/{$id}/return-to-draft")->assertStatus(409);
});

it('refuses to review a bill with no fee line (422 on bill)', function () {
    $bill = Bill::factory()->create(['matter_id' => $this->matter->id, 'result_snapshot' => [...Bill::factory()->make()->result_snapshot, 'lines' => []]]);

    $this->postJson("/api/v1/bills/{$bill->id}/review")->assertUnprocessable()->assertJsonValidationErrors(['bill']);
});

it('refuses the author as reviewer when a second reviewer is required (422 on bill)', function () {
    $this->firm->forceFill(['defaults' => ['require_second_reviewer' => true]])->save();
    app(CurrentFirm::class)->set($this->firm->refresh());

    $mine = ($this->draft)();
    $this->postJson("/api/v1/bills/{$mine['id']}/review")->assertUnprocessable()->assertJsonValidationErrors(['bill']);

    $this->actingAs($this->amina);
    $hers = ($this->draft)();
    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$hers['id']}/review")->assertOk();
});

it('blocks review below the Rule 3 floor in block mode unless a partner gives a reason, and clears it on return to draft', function () {
    $this->firm->forceFill(['defaults' => ['floor_protection_mode' => 'block']])->save();
    app(CurrentFirm::class)->set($this->firm->refresh());

    $below = ($this->draft)(['basis' => 'negotiated', 'negotiated_fee' => 1_000_00]);
    expect(collect($below['result_snapshot']['warnings'])->firstWhere('code', 'below_minimum')['severity'])->toBe('block');

    $this->postJson("/api/v1/bills/{$below['id']}/review")->assertUnprocessable()->assertJsonValidationErrors(['override_reason']);
    $this->postJson("/api/v1/bills/{$below['id']}/review", ['override_reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['override_reason']);
    $this->postJson("/api/v1/bills/{$below['id']}/review", ['override_reason' => 'Charity client'])->assertOk()
        ->assertJsonPath('data.floor_override_reason', 'Charity client')->assertJsonPath('data.floor_overridden_by_name', $this->partner->name);

    $this->postJson("/api/v1/bills/{$below['id']}/return-to-draft")->assertOk()->assertJsonPath('data.floor_override_reason', null)->assertJsonPath('data.floor_overridden_by_name', null);
});

it('never lets a Schedule 5 bill with no scale be reviewed, even with a reason', function () {
    $matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'matter_type' => MatterType::GeneralBusiness]);
    $id = $this->postJson('/api/v1/bills', ['matter_id' => $matter->id, 'basis' => 'scale', 'matter_date' => '2026-11-05'])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/bills/{$id}/review", ['override_reason' => 'Please let me'])->assertUnprocessable()->assertJsonValidationErrors(['bill']);
});

// ---------------------------------------------------------------- issue

it('issues a reviewed bill: number, snapshot, deemed-agreement date; partner only; delivered_on required', function () {
    $id = ($this->draft)(['disbursements' => [['description' => 'Stamp duty', 'amount' => 1_000_00]]])['id'];
    $this->actingAs($this->partner);

    $this->postJson("/api/v1/bills/{$id}/issue", ['delivered_on' => billDay()])->assertStatus(409)->assertJsonPath('current_status', 'draft');
    $this->postJson("/api/v1/bills/{$id}/review")->assertOk();

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/bills/{$id}/issue", ['delivered_on' => billDay()])->assertForbidden();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$id}/issue", [])->assertUnprocessable()->assertJsonValidationErrors(['delivered_on']);
    $this->postJson("/api/v1/bills/{$id}/issue", ['delivered_on' => billDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['delivered_on']);

    $delivered = '2026-01-31';
    $response = $this->postJson("/api/v1/bills/{$id}/issue", ['delivered_on' => $delivered])->assertOk();
    assertContract($response, 'billResponse');

    $year = OrderCalendar::make()->today()->format('Y');
    $response->assertJsonPath('data.status', 'issued')
        ->assertJsonPath('data.number', "BILL-{$year}-0001")
        ->assertJsonPath('data.issued_on', billDay())
        ->assertJsonPath('data.delivered_on', $delivered)
        ->assertJsonPath('data.deemed_agreed_on', '2026-02-28')
        ->assertJsonPath('data.issued_by_id', $this->partner->public_id)
        ->assertJsonPath('data.balance_due', $response->json('data.total'))
        ->assertJsonPath('data.settlement_state', 'unpaid')
        ->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'revise', 'record_payment', 'write_off', 'claim_interest']);

    $snapshot = $response->json('data.issued_snapshot');
    expect($snapshot['number'])->toBe("BILL-{$year}-0001")
        ->and($snapshot['client'])->toBe(['name' => 'Acme Holdings', 'address' => 'Westlands', 'kra_pin' => 'P000111222Y', 'is_vat_exempt' => false, 'vat_exemption_reference' => null, 'is_withholding_agent' => false])
        ->and($snapshot['matter'])->toBe(['title' => 'Sale of the plot', 'file_reference' => 'CONV/1', 'cause_number' => null])
        ->and($snapshot['disbursements'])->toBe([['description' => 'Stamp duty', 'amount' => 1_000_00]])
        ->and($snapshot['total'])->toBe($response->json('data.total'))
        ->and($snapshot['subtotal'])->toBe($response->json('data.subtotal'))
        ->and($snapshot['lines'])->not->toBeEmpty()
        ->and($snapshot)->not->toHaveKey('version');

    // Numbers run on per firm and year.
    expect(($this->issued)()['number'])->toBe("BILL-{$year}-0002");
});

it('freezes the snapshot: later changes to the client do not touch it', function () {
    $bill = ($this->issued)();
    $this->client->forceFill(['full_name' => 'Renamed Ltd'])->save();

    $this->getJson("/api/v1/bills/{$bill['id']}")->assertOk()->assertJsonPath('data.issued_snapshot.client.name', 'Acme Holdings')->assertJsonPath('data.client.name', 'Renamed Ltd');
});

it('refuses to change or delete an issued bill in the model (the lock)', function () {
    $bill = Bill::factory()->issued()->create(['matter_id' => $this->matter->id]);

    expect(fn () => $bill->update(['total_cents' => 1]))->toThrow(BillLockedException::class)
        ->and(fn () => $bill->update(['issued_snapshot' => ['number' => 'X']]))->toThrow(BillLockedException::class)
        ->and(fn () => $bill->update(['number' => 'BILL-9']))->toThrow(BillLockedException::class)
        ->and(fn () => $bill->delete())->toThrow(BillLockedException::class);

    // What the lifecycle needs still works.
    $bill->refresh()->update(['status' => 'agreed', 'agreed_on' => '2026-02-10', 'interest_claimed_on' => '2026-03-15', 'allowed_total_cents' => 100_000_00]);
    expect($bill->refresh()->status->value)->toBe('agreed')->and($bill->total_cents)->toBe(116_000_00);
});

// ---------------------------------------------------------------- agree and dispute

it('agrees an issued bill expressly, and refuses an agreement before delivery or in the future', function () {
    $bill = ($this->issued)([], 10);
    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay()])->assertForbidden();

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['agreed_on']);
    $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay(-11)])->assertUnprocessable()->assertJsonValidationErrors(['agreed_on']);

    $response = $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay(-2)])->assertOk();
    assertContract($response, 'billResponse');
    $response->assertJsonPath('data.status', 'agreed')->assertJsonPath('data.agreed_on', billDay(-2))->assertJsonPath('data.agreement_basis', 'express')
        ->assertJsonPath('data.allowed_actions', ['revise', 'record_payment', 'write_off']);

    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(), 'reason' => 'Too high'])->assertStatus(409)->assertJsonPath('current_status', 'agreed');
});

it('disputes an issued bill, then settles it; a disputed bill can start taxation but never be taxed directly', function () {
    $bill = ($this->issued)([], 10);
    $this->actingAs($this->amina);

    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(), 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['reason' => 'Too high'])->assertUnprocessable()->assertJsonValidationErrors(['disputed_on']);
    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(-20), 'reason' => 'Too high'])->assertUnprocessable()->assertJsonValidationErrors(['disputed_on']);
    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(-3), 'reason' => 'Too high', 'taxation_applied_for_on' => billDay(-20)])->assertUnprocessable()->assertJsonValidationErrors(['taxation_applied_for_on']);

    $response = $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(-3), 'reason' => 'Too high', 'taxation_applied_for_on' => billDay(-1)])->assertOk();
    assertContract($response, 'billResponse');
    $response->assertJsonPath('data.status', 'disputed')->assertJsonPath('data.disputed_on', billDay(-3))->assertJsonPath('data.dispute_reason', 'Too high')
        ->assertJsonPath('data.taxation_applied_for_on', billDay(-1))->assertJsonPath('data.allowed_actions', ['agree', 'tax', 'revise', 'record_payment', 'write_off']);

    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => billDay(), 'reason' => 'Again'])->assertStatus(409);
    $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay(-4)])->assertUnprocessable()->assertJsonValidationErrors(['agreed_on']);
    $this->postJson("/api/v1/bills/{$bill['id']}/agree", ['agreed_on' => billDay(-2)])->assertOk()->assertJsonPath('data.status', 'agreed');
});

it('offers `tax` only on a disputed bill that has no taxation case yet', function () {
    $bill = Bill::factory()->issued()->create(['matter_id' => $this->matter->id, 'status' => 'disputed', 'disputed_on' => '2026-02-10', 'dispute_reason' => 'x']);
    expect($bill->allowedActions())->toContain('tax');

    $bill->update(['taxation_id' => (string) Str::uuid()]);
    expect($bill->refresh()->allowedActions())->not->toContain('tax');
});

// ---------------------------------------------------------------- revise

it('revises an issued bill: a new draft of the same number, superseding the old one only when issued', function () {
    $v1 = ($this->issued)([], 20);
    $this->actingAs($this->amina);

    $this->postJson("/api/v1/bills/{$v1['id']}/revise", [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    $response = $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'Attendance was missing'])->assertCreated();
    assertContract($response, 'billResponse');
    $v2 = $response->json('data');

    expect($v2['id'])->not->toBe($v1['id']);
    $response->assertJsonPath('data.number', $v1['number'])->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.supersedes_id', $v1['id'])->assertJsonPath('data.revision_reason', 'Attendance was missing')
        ->assertJsonPath('data.created_by_id', $this->amina->public_id)->assertJsonPath('data.delivered_on', null)->assertJsonPath('data.interest_claimed_on', null)
        ->assertJsonPath('data.allowed_actions', ['edit', 'delete', 'review']);
        
    // Only one open revision at a time; the old version stays as it was until the revision is issued.
    $this->getJson("/api/v1/bills/{$v1['id']}")->assertJsonPath('data.status', 'issued')->assertJsonPath('data.allowed_actions', ['agree', 'dispute', 'record_payment', 'write_off']);
    $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'Again'])->assertStatus(409);

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$v2['id']}/review")->assertOk();
    $this->postJson("/api/v1/bills/{$v2['id']}/issue", ['delivered_on' => billDay()])->assertOk()
        ->assertJsonPath('data.number', $v1['number'])->assertJsonPath('data.deemed_agreed_on', OrderCalendar::make()->deemedAgreedOn(billDay())->format('Y-m-d'));

    $this->getJson("/api/v1/bills/{$v1['id']}")->assertJsonPath('data.status', 'superseded')->assertJsonPath('data.allowed_actions', []);
});

it('allows a revision to be deleted, leaving the original as it was', function () {
    $v1 = ($this->issued)();
    $v2 = $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'Fix it'])->assertCreated()->json('data');

    $this->deleteJson("/api/v1/bills/{$v2['id']}")->assertNoContent();
    $this->getJson("/api/v1/bills/{$v1['id']}")->assertJsonPath('data.status', 'issued');
    $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'Fix it again'])->assertCreated();
});

it('refuses to issue a revision whose original can no longer be replaced', function () {
    $v1 = ($this->issued)();
    $v2 = $this->postJson("/api/v1/bills/{$v1['id']}/revise", ['reason' => 'Fix it'])->assertCreated()->json('data');
    $this->postJson("/api/v1/bills/{$v2['id']}/review")->assertOk();

    Bill::query()->whereKey($v1['id'])->update(['status' => 'taxed']);

    $this->postJson("/api/v1/bills/{$v2['id']}/issue", ['delivered_on' => billDay()])->assertStatus(409);
});

// ---------------------------------------------------------------- ownership scope, filters, sort

it('shows an associate only their own bills (404 on others), and a partner everything', function () {
    $this->actingAs($this->zawadi);
    $hers = $this->postJson('/api/v1/bills', billBody(['matter_id' => $this->zawadiMatter->id]))->assertCreated()->json('data.id');

    $this->actingAs($this->partner);
    $mine = ($this->draft)()['id'];

    $this->actingAs($this->amina);
    $this->getJson("/api/v1/bills/{$hers}")->assertNotFound();
    foreach (['review', 'issue', 'agree', 'dispute', 'revise', 'return-to-draft'] as $action) {
        $this->postJson("/api/v1/bills/{$hers}/{$action}")->assertNotFound();
    }
    $this->deleteJson("/api/v1/bills/{$hers}")->assertNotFound();
    $this->patchJson("/api/v1/bills/{$hers}", ['notes' => 'x'])->assertNotFound();
    $this->getJson("/api/v1/bills/{$hers}/interest")->assertNotFound();
    expect(collect($this->getJson('/api/v1/bills')->json('data'))->pluck('id')->all())->toBe([$mine]);

    $this->actingAs($this->accounts);
    expect($this->getJson('/api/v1/bills')->json('meta.total'))->toBe(2);

    $this->getJson("/api/v1/bills?filter[advocate_id]={$this->zawadi->public_id}")->assertOk();
    expect(collect($this->getJson("/api/v1/bills?filter[advocate_id]={$this->zawadi->public_id}")->json('data'))->pluck('id')->all())->toBe([$hers]);
});

it('lists bills in the contract shape with filters, search and the default sort', function () {
    $a = ($this->draft)();
    $b = ($this->issued)();

    $list = $this->getJson('/api/v1/bills')->assertOk();
    assertContract($list, 'billListResponse');
    expect($list->json('meta.total'))->toBe(2)
        ->and(collect($this->getJson('/api/v1/bills?filter[status]=issued')->json('data'))->pluck('id')->all())->toBe([$b['id']])
        ->and(collect($this->getJson('/api/v1/bills?filter[status]=draft,issued')->json('data'))->count())->toBe(2)
        ->and(collect($this->getJson("/api/v1/bills?filter[matter_id]={$this->matter->id}&filter[schedule]=1")->json('data'))->count())->toBe(2)
        ->and(collect($this->getJson('/api/v1/bills?filter[schedule]=2')->json('data')))->toBeEmpty()
        ->and(collect($this->getJson('/api/v1/bills?q=Acme')->json('data'))->count())->toBe(2)
        ->and(collect($this->getJson('/api/v1/bills?q=CONV/1')->json('data'))->count())->toBe(2)
        ->and(collect($this->getJson('/api/v1/bills?q='.$b['number'])->json('data'))->pluck('id')->all())->toBe([$b['id']])
        ->and(collect($this->getJson('/api/v1/bills?q=nothing-like-this')->json('data')))->toBeEmpty()
        ->and($a['id'])->not->toBe($b['id']);
});

it('filters by date range on issued_on and delivered_on', function () {
    $old = ($this->issued)([], 40);
    $new = ($this->issued)([], 2);

    $ids = fn (string $query) => collect($this->getJson("/api/v1/bills?{$query}")->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids('filter[delivered_on][gte]='.billDay(-10)))->toBe([$new['id']])
        ->and($ids('filter[delivered_on][lte]='.billDay(-10)))->toBe([$old['id']])
        ->and($ids('filter[delivered_on][gte]='.billDay(-50).'&filter[delivered_on][lte]='.billDay()))->toBe(collect([$old['id'], $new['id']])->sort()->values()->all())
        ->and($ids('filter[issued_on][gte]='.billDay()))->toBe(collect([$old['id'], $new['id']])->sort()->values()->all())
        ->and($ids('filter[issued_on][lt]='.billDay()))->toBe([]);
});

it('filters and sorts by the derived balance_due and settlement_state, and agrees with the model', function () {
    $mk = fn (array $state, string $number) => Bill::factory()->issued($number)->create(['matter_id' => $this->matter->id, ...$state]);

    $unpaid = $mk([], 'BILL-T-1');
    $part = $mk([], 'BILL-T-2');
    $paid = $mk([], 'BILL-T-3');
    $written = $mk([], 'BILL-T-4');
    $partWritten = $mk([], 'BILL-T-5');
    $taxed = $mk(['status' => 'taxed', 'allowed_total_cents' => 50_000_00], 'BILL-T-6');
    $draft = Bill::factory()->create(['matter_id' => $this->matter->id]);

    $payment = function (Bill $bill, int $amount, int $n = 1, ?string $voided = null) {
        Payment::create(['bill_id' => $bill->id, 'client_id' => $bill->client_id, 'matter_id' => $bill->matter_id, 'number' => "RCT-T-{$bill->number}-{$n}", 'position' => $n, 'amount_cents' => $amount, 'paid_on' => '2026-02-10', 'method' => 'bank', 'voided_at' => $voided]);
    };
    $payment($part, 16_000_00);
    $payment($paid, 116_000_00);
    $payment($unpaid, 116_000_00, 1, now()->toDateTimeString());
    $payment($taxed, 50_000_00);
    WriteOff::create(['bill_id' => $written->id, 'amount_cents' => 116_000_00, 'reason' => 'Hardship', 'written_off_on' => '2026-02-20']);
    WriteOff::create(['bill_id' => $partWritten->id, 'amount_cents' => 16_000_00, 'reason' => 'Hardship', 'written_off_on' => '2026-02-20']);

    $rows = collect($this->getJson('/api/v1/bills?per_page=100')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$unpaid->id]['settlement_state'])->toBe('unpaid')->and($rows[$unpaid->id]['balance_due'])->toBe(116_000_00)
        ->and($rows[$part->id]['settlement_state'])->toBe('part_paid')->and($rows[$part->id]['balance_due'])->toBe(100_000_00)
        ->and($rows[$paid->id]['settlement_state'])->toBe('paid')->and($rows[$paid->id]['balance_due'])->toBe(0)
        ->and($rows[$written->id]['settlement_state'])->toBe('written_off')->and($rows[$written->id]['written_off_total'])->toBe(116_000_00)
        ->and($rows[$partWritten->id]['settlement_state'])->toBe('part_paid')->and($rows[$partWritten->id]['balance_due'])->toBe(100_000_00)
        ->and($rows[$taxed->id]['settlement_state'])->toBe('paid')->and($rows[$taxed->id]['payable_total'])->toBe(50_000_00)
        ->and($rows[$draft->id]['settlement_state'])->toBeNull()->and($rows[$draft->id]['balance_due'])->toBeNull();

    // The SQL filter gives the same answer as the model for every state.
    foreach (['unpaid', 'part_paid', 'paid', 'written_off'] as $state) {
        $viaSql = collect($this->getJson("/api/v1/bills?filter[settlement_state]={$state}&per_page=100")->json('data'))->pluck('id')->sort()->values()->all();
        $viaModel = Bill::query()->get()->filter(fn (Bill $b) => $b->settlementState()?->value === $state)->pluck('id')->sort()->values()->all();
        expect($viaSql)->toBe($viaModel, $state);
    }

    $ids = fn (string $query) => collect($this->getJson("/api/v1/bills?per_page=100&{$query}")->json('data'))->pluck('id')->all();

    expect($ids('filter[outstanding]=true'))->toEqualCanonicalizing([$unpaid->id, $part->id, $partWritten->id])
        ->and($ids('filter[balance_due][gt]=0'))->toEqualCanonicalizing([$unpaid->id, $part->id, $partWritten->id])
        ->and($ids('filter[balance_due][gte]=116000000'))->toBe([])
        ->and($ids('filter[balance_due]=0'))->toEqualCanonicalizing([$paid->id, $written->id, $taxed->id])
        ->and($ids('sort=-balance_due&filter[outstanding]=true')[0])->toBe($unpaid->id)
        ->and($ids('sort=balance_due&filter[outstanding]=true')[2])->toBe($unpaid->id)
        ->and($ids('sort=settlement_state')[0])->toBe($unpaid->id)
        ->and(array_slice($ids('sort=-settlement_state'), -2))->toContain($unpaid->id);
});

it('counts days outstanding from delivery while money is owed', function () {
    $owed = Bill::factory()->issued('BILL-D-1', billDay(-30))->create(['matter_id' => $this->matter->id]);
    $settled = Bill::factory()->issued('BILL-D-2', billDay(-30))->create(['matter_id' => $this->matter->id]);
    WriteOff::create(['bill_id' => $settled->id, 'amount_cents' => 116_000_00, 'reason' => 'Hardship', 'written_off_on' => billDay()]);

    expect($owed->daysOutstanding())->toBe(30)->and($settled->refresh()->daysOutstanding())->toBe(0);
});

// ---------------------------------------------------------------- Rule 22

it('makes the Schedule 5 election necessary once a bill on a Schedule 5 basis is reviewed or later', function () {
    $matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'matter_type' => MatterType::Conveyance]);
    $id = $this->postJson('/api/v1/bills', ['matter_id' => $matter->id, 'basis' => 'schedule5_hourly', 'hourly' => ['hours' => 10, 'rate' => 10_000_00], 'matter_date' => '2026-11-05'])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/matters/{$matter->id}")->assertJsonPath('data.schedule5_election_required', false);
    $this->postJson("/api/v1/bills/{$id}/review")->assertOk();
    $this->getJson("/api/v1/matters/{$matter->id}")->assertJsonPath('data.schedule5_election_required', true);
    $this->getJson('/api/v1/matters')->assertJsonFragment(['id' => $matter->id, 'schedule5_election_required' => true]);

    $this->postJson("/api/v1/bills/{$id}/return-to-draft")->assertOk();
    $this->getJson("/api/v1/matters/{$matter->id}")->assertJsonPath('data.schedule5_election_required', false);
});

it('keeps a matter with bills (409), and lists its bills in the billing summary', function () {
    ($this->issued)();

    $this->deleteJson("/api/v1/matters/{$this->matter->id}")->assertStatus(409)->assertJsonPath('current_status', 'has_bills');
    $summary = $this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary")->assertOk();
    assertContract($summary, 'billingSummaryResponse');
    expect($summary->json('data.billed_total'))->toBeGreaterThan(0)->and($summary->json('data.collected_total'))->toBe(0);
});