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