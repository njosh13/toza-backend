<?php

declare(strict_types=1);

use App\Domain\Estimate\EstimateWorkflow;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Console\Scheduling\Schedule;

/*
 * Estimates (api-contract section 7): CRUD, the state machine, the prospect rule, the snapshot, the
 * Rule 3 override, expiry, numbering, and the ownership scope.
 */

function estimateBody(array $overrides = []): array
{
    return [
        'matter_type' => 'conveyance', 'matter_date' => '2026-11-05', 'client_id' => null, 'prospect' => null,
        'inputs' => ['consideration' => 1_250_000_000], ...$overrides,
    ];
}

function nairobiDay(int $plusDays = 0): string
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

    $this->draft = fn (array $overrides = []) => $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, ...$overrides]))->assertCreated()->json('data');
});

// ---------------------------------------------------------------- create and read

it('creates a draft estimate in the contract shape with the engine answer stored as the snapshot', function () {
    $response = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'matter_id' => $this->matter->id, 'notes' => 'For Acme', 'add_ons' => ['stamp_duty']]))->assertCreated();

    assertContract($response, 'estimateResponse');

    $year = OrderCalendar::make()->today()->format('Y');
    $response->assertJsonPath('data.number', "EST-{$year}-0001")
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.schedule', 1)
        ->assertJsonPath('data.client.id', $this->client->id)
        ->assertJsonPath('data.prospect', null)
        ->assertJsonPath('data.matter_id', $this->matter->id)
        ->assertJsonPath('data.allowed_actions', ['edit', 'delete', 'send'])
        ->assertJsonPath('data.created_by_id', $this->partner->public_id)
        ->assertJsonPath('data.created_by_name', $this->partner->name)
        ->assertJsonPath('data.add_ons', ['stamp_duty'])
        ->assertJsonPath('data.supersedes_id', null);

    $data = $response->json('data');
    expect($data['total_amount'])->toBe($data['result_snapshot']['total'])
        ->and($data['fee_amount'])->toBe($data['result_snapshot']['subtotal'])
        ->and($data['minimum_amount'])->toBe($data['result_snapshot']['minimum_permitted'])
        ->and($data['order_version_id'])->toBe($data['result_snapshot']['order_version']['id'])
        ->and($data['result_snapshot']['complete'])->toBeTrue()
        ->and($data['fee_amount'])->toBe(212_500_00);
});

it('is open to partner and associate only (403 for accounts and admin, 401 for a guest)', function () {
    foreach ([$this->accounts, $this->admin] as $user) {
        $this->actingAs($user);
        $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id]))->assertForbidden();
    }

    $this->actingAs($this->amina);
    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id]))->assertCreated();

    auth()->logout();
    $this->postJson('/api/v1/estimates', estimateBody())->assertUnauthorized();
});

it('lets accounts and admin read estimates', function () {
    $id = ($this->draft)()['id'];

    foreach ([$this->accounts, $this->admin] as $user) {
        $this->actingAs($user);
        $this->getJson("/api/v1/estimates/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    }
});

it('refuses an incomplete calculation with 422 on inputs', function () {
    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'inputs' => []]))
        ->assertUnprocessable()->assertJsonValidationErrors(['inputs']);

    expect(Estimate::query()->count())->toBe(0);
});

it('requires exactly one of a client or a prospect', function () {
    $this->postJson('/api/v1/estimates', estimateBody())->assertUnprocessable()->assertJsonValidationErrors(['client_id']);

    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'prospect' => ['name' => 'Njoroge Ltd']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['prospect']);

    $this->postJson('/api/v1/estimates', estimateBody(['prospect' => ['email' => 'x@example.com']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['prospect.name']);
});

it('prices a prospect with their own tax flags and has no client', function () {
    $response = $this->postJson('/api/v1/estimates', estimateBody(['prospect' => ['name' => 'Njoroge Ltd', 'email' => 'a@b.co', 'is_vat_exempt' => true, 'is_withholding_agent' => true]]))->assertCreated();
    assertContract($response, 'estimateResponse');

    $response->assertJsonPath('data.client_id', null)->assertJsonPath('data.client', null)
        ->assertJsonPath('data.prospect.name', 'Njoroge Ltd')
        ->assertJsonPath('data.prospect.is_vat_exempt', true)
        ->assertJsonPath('data.prospect.phone', null)
        ->assertJsonPath('data.result_snapshot.vat_amount', 0);

    expect($response->json('data.result_snapshot.wht_memo_amount'))->toBeGreaterThan(0);
});

it('never links a prospect to a matter, and a matter must belong to the chosen client', function () {
    $this->postJson('/api/v1/estimates', estimateBody(['prospect' => ['name' => 'Njoroge Ltd'], 'matter_id' => $this->matter->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);

    $other = Client::factory()->create(['firm_id' => $this->firm->id]);
    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $other->id, 'matter_id' => $this->matter->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);

    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'matter_id' => 'nope']))
        ->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);
});

it('stores the quick flow verbatim, including empty answers as an object', function () {
    $flow = ['kind' => 'conveyance', 'answers' => ['side' => 'vendor']];
    $created = ($this->draft)(['flow' => $flow]);
    expect($created['flow'])->toBe($flow);

    $empty = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'flow' => ['kind' => 'conveyance', 'answers' => []]]))->assertCreated();
    assertContract($empty, 'estimateResponse');
    expect($empty->getContent())->toContain('"answers":{}');

    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'flow' => ['kind' => 'lease', 'answers' => []]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['flow.kind']);
});

it('stores a Schedule 5 hourly estimate with its hours and rate', function () {
    $response = $this->postJson('/api/v1/estimates', ['matter_type' => 'general_business', 'client_id' => $this->client->id, 'hourly' => ['hours' => 10, 'rate' => 1_200_000]])->assertCreated();
    assertContract($response, 'estimateResponse');

    $response->assertJsonPath('data.basis', 'schedule5_hourly')->assertJsonPath('data.hourly.hours', 10)->assertJsonPath('data.hourly.rate', 1_200_000)
        ->assertJsonPath('data.fee_amount', 12_000_000);
    expect($response->json('data.inputs'))->toBe([]);
    expect($response->getContent())->toContain('"inputs":{}');
});

it('stores litigation only for Schedule 6 and 7 matters', function () {
    $response = $this->postJson('/api/v1/estimates', [
        'matter_type' => 'subordinate_court_litigation', 'client_id' => $this->client->id, 'inputs' => ['sum_claimed' => 850_000_00],
        'litigation' => ['scale' => 'lower', 'items' => [['kind' => 'drawing', 'quantity' => 3]], 'certificates' => []],
    ])->assertCreated();
    assertContract($response, 'estimateResponse');

    expect($response->json('data.litigation.items'))->toHaveCount(1)
        ->and($response->json('data.result_snapshot.litigation'))->not->toBeNull();

    expect(($this->draft)()['litigation'])->toBeNull();
});

// ---------------------------------------------------------------- list

it('lists estimates newest first in the list envelope and filters and searches them', function () {
    $a = ($this->draft)();
    $this->travel(2)->seconds();
    $b = $this->postJson('/api/v1/estimates', estimateBody(['prospect' => ['name' => 'Zebra Traders']]))->assertCreated()->json('data');
    $this->postJson("/api/v1/estimates/{$a['id']}/send", ['sent_on' => nairobiDay()])->assertOk();

    $list = $this->getJson('/api/v1/estimates')->assertOk();
    assertContract($list, 'estimateListResponse');
    expect(array_column($list->json('data'), 'id'))->toBe([$b['id'], $a['id']])
        ->and($list->json('meta.total'))->toBe(2);

    expect(array_column($this->getJson('/api/v1/estimates?filter[status]=sent')->json('data'), 'id'))->toBe([$a['id']]);
    expect(array_column($this->getJson('/api/v1/estimates?q=zebra')->json('data'), 'id'))->toBe([$b['id']]);
    expect(array_column($this->getJson('/api/v1/estimates?q=cl-acme')->json('data'), 'id'))->toBe([$a['id']]);
    expect(array_column($this->getJson('/api/v1/estimates?q='.$b['number'])->json('data'), 'id'))->toBe([$b['id']]);
    expect($this->getJson("/api/v1/estimates?filter[matter_id]={$this->matter->id}")->json('meta.total'))->toBe(0);
});

it('does not show another firm\'s estimates', function () {
    ($this->draft)();

    $other = Firm::factory()->create();
    $this->actingAsMember(FirmRole::Partner, $other);

    expect($this->getJson('/api/v1/estimates')->json('data'))->toBe([]);
});

// ---------------------------------------------------------------- edit and delete

it('edits a draft and runs the calculation again', function () {
    $draft = ($this->draft)();

    $response = $this->patchJson("/api/v1/estimates/{$draft['id']}", ['inputs' => ['consideration' => 5_000_000_00]])->assertOk();
    assertContract($response, 'estimateResponse');

    expect($response->json('data.fee_amount'))->toBe(100_000_00)
        ->and($response->json('data.result_snapshot.subtotal'))->toBe(100_000_00)
        ->and($response->json('data.number'))->toBe($draft['number'])
        ->and($response->json('data.client_id'))->toBe($this->client->id);
});

it('keeps the flow when a PATCH leaves it out, and swaps client for prospect', function () {
    $draft = ($this->draft)(['flow' => ['kind' => 'conveyance', 'answers' => ['side' => 'purchaser']]]);

    $this->patchJson("/api/v1/estimates/{$draft['id']}", ['notes' => 'Changed'])->assertOk()
        ->assertJsonPath('data.flow.answers.side', 'purchaser')->assertJsonPath('data.notes', 'Changed');

    $this->putJson("/api/v1/estimates/{$draft['id']}", ['prospect' => ['name' => 'New Prospect']])->assertOk()
        ->assertJsonPath('data.client_id', null)->assertJsonPath('data.prospect.name', 'New Prospect');

    $this->patchJson("/api/v1/estimates/{$draft['id']}", ['client_id' => $this->client->id])->assertOk()
        ->assertJsonPath('data.client_id', $this->client->id)->assertJsonPath('data.prospect', null);
});

it('answers 409 with the allowed actions when editing or deleting a sent estimate', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();

    $this->patchJson("/api/v1/estimates/{$id}", ['notes' => 'x'])->assertStatus(409)
        ->assertJsonPath('current_status', 'sent')->assertJsonPath('allowed_actions', ['accept', 'decline', 'revise']);
    $this->deleteJson("/api/v1/estimates/{$id}")->assertStatus(409)->assertJsonPath('current_status', 'sent');
});

it('deletes a draft with 204 and then it is gone', function () {
    $id = ($this->draft)()['id'];

    $this->deleteJson("/api/v1/estimates/{$id}")->assertNoContent();
    $this->getJson("/api/v1/estimates/{$id}")->assertNotFound();
});

// ---------------------------------------------------------------- state machine

it('walks the state machine and offers exactly the contract\'s actions at each step', function () {
    $id = ($this->draft)()['id'];

    $send = $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-11-10'])->assertOk();
    assertContract($send, 'estimateResponse');
    $send->assertJsonPath('data.status', 'sent')->assertJsonPath('data.sent_on', '2026-11-10')
        ->assertJsonPath('data.valid_until', '2026-12-10')->assertJsonPath('data.allowed_actions', ['accept', 'decline', 'revise']);

    $this->postJson("/api/v1/estimates/{$id}/accept", ['accepted_on' => '2026-11-12'])->assertOk()
        ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.accepted_on', '2026-11-12')->assertJsonPath('data.allowed_actions', ['revise', 'convert']);

    $this->postJson("/api/v1/estimates/{$id}/convert", ['matter_id' => $this->matter->id])->assertOk()
        ->assertJsonPath('data.status', 'converted')->assertJsonPath('data.matter_id', $this->matter->id)->assertJsonPath('data.allowed_actions', []);

    foreach (['send', 'accept', 'decline', 'revise', 'convert'] as $action) {
        $this->postJson("/api/v1/estimates/{$id}/{$action}", ['sent_on' => nairobiDay(), 'accepted_on' => nairobiDay()])->assertStatus(409)->assertJsonPath('current_status', 'converted');
    }
});

it('uses the given valid_until, and rejects one before sent_on or a sent_on in the future', function () {
    $id = ($this->draft)()['id'];

    $this->postJson("/api/v1/estimates/{$id}/send", [])->assertUnprocessable()->assertJsonValidationErrors(['sent_on']);
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['sent_on']);
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-11-10', 'valid_until' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors(['valid_until']);

    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-11-10', 'valid_until' => '2026-11-20'])->assertOk()->assertJsonPath('data.valid_until', '2026-11-20');
});

it('cannot accept before the day it was sent', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-11-10'])->assertOk();

    $this->postJson("/api/v1/estimates/{$id}/accept", ['accepted_on' => '2026-11-09'])->assertUnprocessable()->assertJsonValidationErrors(['accepted_on']);
    $this->postJson("/api/v1/estimates/{$id}/accept", ['accepted_on' => '2026-11-10'])->assertOk();
});

it('declines with an optional reason and offers revise afterwards', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();

    $this->postJson("/api/v1/estimates/{$id}/decline", ['reason' => 'Too expensive'])->assertOk()
        ->assertJsonPath('data.status', 'declined')->assertJsonPath('data.decline_reason', 'Too expensive')
        ->assertJsonPath('data.declined_on', nairobiDay())->assertJsonPath('data.allowed_actions', ['revise']);

    $other = ($this->draft)();
    $this->postJson("/api/v1/estimates/{$other['id']}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$other['id']}/decline")->assertOk()->assertJsonPath('data.decline_reason', null);
});

it('answers 409 to accept, decline, revise and convert on a draft, and to send on a sent estimate', function () {
    $id = ($this->draft)()['id'];

    foreach (['accept' => ['accepted_on' => nairobiDay()], 'decline' => [], 'revise' => [], 'convert' => []] as $action => $body) {
        $this->postJson("/api/v1/estimates/{$id}/{$action}", $body)->assertStatus(409)->assertJsonPath('allowed_actions', ['edit', 'delete', 'send']);
    }

    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertStatus(409);
});

it('revises into a new draft version of the same number and supersedes the old one at once', function () {
    $old = ($this->draft)(['notes' => 'First', 'matter_id' => $this->matter->id]);
    $this->postJson("/api/v1/estimates/{$old['id']}/send", ['sent_on' => nairobiDay()])->assertOk();

    $this->actingAs($this->amina);
    $revision = $this->postJson("/api/v1/estimates/{$old['id']}/revise")->assertCreated();
    assertContract($revision, 'estimateResponse');

    $revision->assertJsonPath('data.number', $old['number'])->assertJsonPath('data.version', 2)->assertJsonPath('data.supersedes_id', $old['id'])
        ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.notes', 'First')->assertJsonPath('data.created_by_id', $this->amina->public_id)
        ->assertJsonPath('data.floor_override_reason', null)->assertJsonPath('data.sent_on', null)->assertJsonPath('data.allowed_actions', ['edit', 'delete', 'send']);

    $this->getJson("/api/v1/estimates/{$old['id']}")->assertJsonPath('data.status', 'superseded')->assertJsonPath('data.allowed_actions', []);
    $this->postJson("/api/v1/estimates/{$old['id']}/revise")->assertStatus(409);
});

it('offers revise on declined and expired estimates too', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$id}/decline")->assertOk();
    $this->postJson("/api/v1/estimates/{$id}/revise")->assertCreated()->assertJsonPath('data.version', 2);

    $expired = ($this->draft)();
    $this->postJson("/api/v1/estimates/{$expired['id']}/send", ['sent_on' => '2026-01-02', 'valid_until' => '2026-01-10'])->assertOk();
    Estimate::query()->whereKey($expired['id'])->firstOrFail();
    app(EstimateWorkflow::class)->expireDue();
    $this->getJson("/api/v1/estimates/{$expired['id']}")->assertJsonPath('data.status', 'expired')->assertJsonPath('data.allowed_actions', ['revise']);
    $this->postJson("/api/v1/estimates/{$expired['id']}/revise")->assertCreated();
});

// ---------------------------------------------------------------- convert

it('converts with the ids the estimate lacks and clears the prospect', function () {
    $prospect = $this->postJson('/api/v1/estimates', estimateBody(['prospect' => ['name' => 'Njoroge Ltd']]))->assertCreated()->json('data');
    $this->postJson("/api/v1/estimates/{$prospect['id']}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$prospect['id']}/accept", ['accepted_on' => nairobiDay()])->assertOk();

    $this->postJson("/api/v1/estimates/{$prospect['id']}/convert", [])->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
    $this->postJson("/api/v1/estimates/{$prospect['id']}/convert", ['client_id' => '0198aaaa-0000-7000-8000-000000000000'])->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
    $this->postJson("/api/v1/estimates/{$prospect['id']}/convert", ['client_id' => $this->client->id])->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);

    $other = Client::factory()->create(['firm_id' => $this->firm->id]);
    $this->postJson("/api/v1/estimates/{$prospect['id']}/convert", ['client_id' => $other->id, 'matter_id' => $this->matter->id])->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);

    $this->postJson("/api/v1/estimates/{$prospect['id']}/convert", ['client_id' => $this->client->id, 'matter_id' => $this->matter->id])->assertOk()
        ->assertJsonPath('data.status', 'converted')->assertJsonPath('data.client_id', $this->client->id)
        ->assertJsonPath('data.matter_id', $this->matter->id)->assertJsonPath('data.prospect', null);
});

it('needs bill.write as well as estimate.write to convert, and creates no bill or letter', function () {
    $id = ($this->draft)(['matter_id' => $this->matter->id])['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$id}/accept", ['accepted_on' => nairobiDay()])->assertOk();

    // Partner and associate hold both keys; nobody else holds estimate.write at all.
    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/estimates/{$id}/convert", [])->assertForbidden();

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/estimates/{$id}/convert", [])->assertOk();

    expect(DB::table('engagement_letters')->count())->toBe(0);
});

// ---------------------------------------------------------------- Rule 3 override

it('blocks sending below the Rule 3 floor in block mode unless a partner gives a reason', function () {
    $this->firm->forceFill(['defaults' => ['floor_protection_mode' => 'block']])->save();
    app(CurrentFirm::class)->set($this->firm->refresh());

    // A negotiated fee of KES 1,000 on a KES 12.5m sale is far below the scale minimum.
    $below = ($this->draft)(['basis' => 'negotiated', 'negotiated_fee' => 1_000_00, 'matter_id' => $this->matter->id]);
    expect(collect($below['result_snapshot']['warnings'])->firstWhere('code', 'below_minimum')['severity'])->toBe('block');

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/estimates/{$below['id']}/send", ['sent_on' => nairobiDay(), 'override_reason' => 'Pro bono'])->assertUnprocessable()->assertJsonValidationErrors(['estimate']);

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/estimates/{$below['id']}/send", ['sent_on' => nairobiDay()])->assertUnprocessable()->assertJsonValidationErrors(['override_reason']);
    $this->postJson("/api/v1/estimates/{$below['id']}/send", ['sent_on' => nairobiDay(), 'override_reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['override_reason']);

    $this->postJson("/api/v1/estimates/{$below['id']}/send", ['sent_on' => nairobiDay(), 'override_reason' => 'Charity client'])->assertOk()
        ->assertJsonPath('data.floor_override_reason', 'Charity client')->assertJsonPath('data.floor_overridden_by_name', $this->partner->name);

    // A revision starts without the override.
    $this->postJson("/api/v1/estimates/{$below['id']}/revise")->assertCreated()->assertJsonPath('data.floor_override_reason', null)->assertJsonPath('data.floor_overridden_by_name', null);
});

it('only warns below the floor in warn mode, and never lets a Schedule 5 estimate with no scale be sent', function () {
    $below = ($this->draft)(['basis' => 'negotiated', 'negotiated_fee' => 1_000_00]);
    $this->postJson("/api/v1/estimates/{$below['id']}/send", ['sent_on' => nairobiDay()])->assertOk()->assertJsonPath('data.floor_override_reason', null);

    // Schedule 5 has no scale: the answer carries a `no_scale` block that no partner can override.
    $noScale = $this->postJson('/api/v1/estimates', ['matter_type' => 'general_business', 'client_id' => $this->client->id, 'basis' => 'scale'])->assertCreated()->json('data');
    expect(collect($noScale['result_snapshot']['warnings'])->pluck('code')->all())->toContain('no_scale');

    $this->postJson("/api/v1/estimates/{$noScale['id']}/send", ['sent_on' => nairobiDay(), 'override_reason' => 'Please let me'])->assertUnprocessable()->assertJsonValidationErrors(['estimate']);
});

// ---------------------------------------------------------------- expiry

it('expires sent estimates whose last day has passed, but not one that falls today', function () {
    $mk = function (string $validUntil) {
        $id = ($this->draft)()['id'];
        $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-01-01', 'valid_until' => $validUntil])->assertOk();

        return $id;
    };
    $past = $mk(nairobiDay(-1));
    $todayId = $mk(nairobiDay());
    $future = $mk(nairobiDay(5));
    $draft = ($this->draft)()['id'];

    $this->artisan('estimates:expire')->assertSuccessful();

    expect(Estimate::query()->find($past)->status->value)->toBe('expired')
        ->and(Estimate::query()->find($todayId)->status->value)->toBe('sent')
        ->and(Estimate::query()->find($future)->status->value)->toBe('sent')
        ->and(Estimate::query()->find($draft)->status->value)->toBe('draft');

    // Idempotent.
    $this->artisan('estimates:expire')->assertSuccessful();
    expect(Estimate::query()->find($past)->status->value)->toBe('expired');
});

it('expires across every firm, and is scheduled daily in Nairobi', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => '2026-01-01', 'valid_until' => '2026-01-31'])->assertOk();

    app(CurrentFirm::class)->forget();
    expect(app(EstimateWorkflow::class)->expireDue())->toBe(1);

    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'estimates:expire'));
    expect($event)->not->toBeNull()->and($event->timezone)->toBe('Africa/Nairobi')->and($event->expression)->toBe('10 0 * * *');
});

// ---------------------------------------------------------------- numbering

it('numbers estimates per firm and year without gaps, and a revision keeps its number', function () {
    $year = OrderCalendar::make()->today()->format('Y');

    $a = ($this->draft)();
    $b = ($this->draft)();
    $failed = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'inputs' => []]));
    $c = ($this->draft)();

    expect([$a['number'], $b['number'], $c['number']])->toBe(["EST-{$year}-0001", "EST-{$year}-0002", "EST-{$year}-0003"])
        ->and($failed->status())->toBe(422);

    $other = Firm::factory()->create();
    $this->actingAsMember(FirmRole::Partner, $other);
    $client = Client::factory()->create(['firm_id' => $other->id]);
    $first = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $client->id]))->assertCreated()->json('data.number');
    expect($first)->toBe("EST-{$year}-0001");
});

// ---------------------------------------------------------------- ownership scope

it('shows an associate only estimates they wrote or on matters they are responsible for (404 on the rest)', function () {
    $ownMatter = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'matter_id' => $this->matter->id]))->assertCreated()->json('data.id');
    $partnersOwn = ($this->draft)()['id'];

    $this->actingAs($this->amina);
    $written = ($this->draft)()['id'];

    expect(collect($this->getJson('/api/v1/estimates')->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$ownMatter, $written])->sort()->values()->all());
    $this->getJson("/api/v1/estimates/{$partnersOwn}")->assertNotFound();
    $this->postJson("/api/v1/estimates/{$partnersOwn}/send", ['sent_on' => nairobiDay()])->assertNotFound();
    $this->deleteJson("/api/v1/estimates/{$partnersOwn}")->assertNotFound();
    $this->patchJson("/api/v1/estimates/{$partnersOwn}", ['notes' => 'x'])->assertNotFound();

    $this->actingAs($this->zawadi);
    $this->getJson("/api/v1/estimates/{$ownMatter}")->assertNotFound();
    expect($this->getJson('/api/v1/estimates')->json('data'))->toBe([]);

    // A partner filtered to Amina sees exactly what Amina sees.
    $this->actingAs($this->partner);
    expect(collect($this->getJson("/api/v1/estimates?filter[advocate_id]={$this->amina->public_id}")->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$ownMatter, $written])->sort()->values()->all());
});

it('answers 404 before 403 before 409 before 422', function () {
    $id = ($this->draft)()['id'];
    $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => nairobiDay()])->assertOk();

    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/estimates/{$id}/send", [])->assertForbidden();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/estimates/{$id}/send", [])->assertStatus(409);
    $this->postJson('/api/v1/estimates/0198aaaa-0000-7000-8000-000000000000/send', [])->assertNotFound();
    $this->getJson('/api/v1/estimates/not-a-uuid')->assertNotFound();
});

it('keeps estimates apart from the Rule 22 election until they are sent', function () {
    $lease = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'matter_type' => MatterType::Lease]);

    $hourly = $this->postJson('/api/v1/estimates', ['matter_type' => 'lease', 'client_id' => $this->client->id, 'matter_id' => $lease->id, 'basis' => 'schedule5_hourly', 'hourly' => ['hours' => 4, 'rate' => 1_000_000], 'inputs' => ['annual_rent' => 1_200_000_00]])->assertCreated()->json('data.id');
    $this->getJson("/api/v1/matters/{$lease->id}")->assertJsonPath('data.schedule5_election_required', false);

    $this->postJson("/api/v1/estimates/{$hourly}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->getJson("/api/v1/matters/{$lease->id}")->assertJsonPath('data.schedule5_election_required', true);
    expect(collect($this->getJson('/api/v1/matters')->json('data'))->firstWhere('id', $lease->id)['schedule5_election_required'])->toBeTrue();

    $this->postJson("/api/v1/estimates/{$hourly}/decline")->assertOk();
    $this->getJson("/api/v1/matters/{$lease->id}")->assertJsonPath('data.schedule5_election_required', false);
});

it('feeds the latest draft, sent or accepted estimate into the matter billing summary', function () {
    $this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary")->assertJsonPath('data.estimated_total', null);

    $first = $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'matter_id' => $this->matter->id]))->assertCreated()->json('data');
    $this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary")->assertJsonPath('data.estimated_total', $first['total_amount']);

    $this->postJson("/api/v1/estimates/{$first['id']}/send", ['sent_on' => nairobiDay()])->assertOk();
    $revision = $this->postJson("/api/v1/estimates/{$first['id']}/revise")->assertCreated()->json('data.id');
    $second = $this->patchJson("/api/v1/estimates/{$revision}", ['inputs' => ['consideration' => 5_000_000_00]])->assertOk()->json('data');
    $this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary")->assertJsonPath('data.estimated_total', $second['total_amount']);

    $this->postJson("/api/v1/estimates/{$revision}/send", ['sent_on' => nairobiDay()])->assertOk();
    $this->postJson("/api/v1/estimates/{$revision}/decline")->assertOk();
    $this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary")->assertJsonPath('data.estimated_total', null);
});

it('keeps a client and a matter with estimates from being deleted (409)', function () {
    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $this->client->id, 'matter_id' => $this->matter->id]))->assertCreated();

    $this->deleteJson("/api/v1/matters/{$this->matter->id}")->assertStatus(409)->assertJsonPath('current_status', 'has_estimates');

    $bare = Client::factory()->create(['firm_id' => $this->firm->id]);
    $this->postJson('/api/v1/estimates', estimateBody(['client_id' => $bare->id]))->assertCreated();
    $this->deleteJson("/api/v1/clients/{$bare->id}")->assertStatus(409)->assertJsonPath('current_status', 'has_estimates');
});
