<?php

declare(strict_types=1);

use App\Models\Bill;
use App\Models\Payment;
use App\Enums\CourtLevel;
use App\Enums\FirmRole;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;

const MATTER_KEYS = ['id', 'client_id', 'title', 'file_reference', 'matter_type', 'schedule', 'forum', 'cause_number', 'value_amount', 'opened_on', 'completed_on', 'status', 'responsible_advocate_id', 'schedule5_election_notice_on', 'engagement_letter_status', 'notes', 'schedule5_election_required', 'created_at', 'updated_at'];

function matterPayload(Client $client, array $overrides = []): array
{
    return [
        'client_id' => $client->id, 'title' => 'Sale of LR 1/2', 'file_reference' => 'CONV/1', 'matter_type' => 'conveyance',
        'forum' => 'non_contentious', 'opened_on' => '2026-11-02', ...$overrides,
    ];
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);
    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);

    $make = function (FirmRole $role): User {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $make(FirmRole::Associate);
    $this->zawadi = $make(FirmRole::Associate);
});

it('creates a matter in the contract shape with a derived Schedule', function () {
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['value_amount' => 1_250_000_000, 'notes' => 'Priority']))
        ->assertCreated()
        ->assertJsonStructure(['data' => MATTER_KEYS])
        ->assertJsonPath('data.schedule', 1)
        ->assertJsonPath('data.matter_type', 'conveyance')
        ->assertJsonPath('data.forum', 'non_contentious')
        ->assertJsonPath('data.value_amount', 1_250_000_000)
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.engagement_letter_status', 'none')
        ->assertJsonPath('data.schedule5_election_required', false)
        ->assertJsonPath('data.notes', 'Priority')
        ->assertJsonPath('data.responsible_advocate_id', null)
        ->assertJsonMissingPath('data.client');
});

it('derives the Schedule from the matter type', function (string $type, int $schedule) {
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['matter_type' => $type, 'file_reference' => "F/{$type}"]))
        ->assertCreated()->assertJsonPath('data.schedule', $schedule);
})->with([
    ['conveyance', 1], ['lease', 2], ['company_formation', 3], ['trade_mark', 4], ['general_business', 5],
    ['high_court_litigation', 6], ['subordinate_court_litigation', 7], ['landlord_tenant_tribunal', 8],
    ['rent_restriction_tribunal', 9], ['probate_administration', 10], ['other_tribunal', 11], ['patent_design', 12],
]);

it('keeps the legacy court level in step with the matter type', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['matter_type' => 'high_court_litigation', 'forum' => 'high_court', 'file_reference' => 'L/1']))->json('data.id');
    expect(Matter::query()->find($id)->court_level)->toBe(CourtLevel::HighCourt);

    $this->patchJson("/api/v1/matters/{$id}", ['matter_type' => 'lease'])->assertOk()->assertJsonPath('data.schedule', 2);
    expect(Matter::query()->find($id)->court_level)->toBe(CourtLevel::None);
});

it('ignores derived fields when they are sent', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['schedule' => 9, 'engagement_letter_status' => 'signed', 'schedule5_election_required' => true]))
        ->assertCreated()->assertJsonPath('data.schedule', 1)->assertJsonPath('data.engagement_letter_status', 'none')->assertJsonPath('data.schedule5_election_required', false)->json('data.id');

    $this->patchJson("/api/v1/matters/{$id}", ['schedule' => 3])->assertOk()->assertJsonPath('data.schedule', 1);
});

it('validates required fields, enums, references and money', function () {
    $this->postJson('/api/v1/matters', [])->assertUnprocessable()
        ->assertJsonValidationErrors(['client_id', 'title', 'file_reference', 'matter_type', 'forum', 'opened_on']);

    $this->postJson('/api/v1/matters', matterPayload($this->client, ['matter_type' => 'nonsense']))->assertJsonValidationErrors(['matter_type']);
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['forum' => 'nonsense']))->assertJsonValidationErrors(['forum']);
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['value_amount' => -5]))->assertJsonValidationErrors(['value_amount']);
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['value_amount' => 12.5]))->assertJsonValidationErrors(['value_amount']);
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['opened_on' => '02/11/2026']))->assertJsonValidationErrors(['opened_on']);
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['client_id' => fake()->uuid()]))->assertJsonValidationErrors(['client_id']);
});

it('refuses another firm\'s client', function () {
    $foreign = Client::factory()->create();

    $this->postJson('/api/v1/matters', matterPayload($foreign))->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
});

it('keeps file references unique within the firm', function () {
    $this->postJson('/api/v1/matters', matterPayload($this->client))->assertCreated();
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['title' => 'Another']))->assertUnprocessable()->assertJsonValidationErrors(['file_reference']);
});

it('forbids a cause number on a non-contentious matter', function () {
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['cause_number' => 'HCCC 1/2026']))
        ->assertUnprocessable()->assertJsonValidationErrors(['cause_number']);

    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['forum' => 'high_court', 'cause_number' => 'HCCC 1/2026', 'matter_type' => 'high_court_litigation']))
        ->assertCreated()->assertJsonPath('data.cause_number', 'HCCC 1/2026')->json('data.id');

    $this->patchJson("/api/v1/matters/{$id}", ['forum' => 'non_contentious'])->assertUnprocessable()->assertJsonValidationErrors(['cause_number']);
    $this->patchJson("/api/v1/matters/{$id}", ['forum' => 'non_contentious', 'cause_number' => null])->assertOk()->assertJsonPath('data.cause_number', null);
});

it('refuses a completion date before the opening date', function () {
    $this->postJson('/api/v1/matters', matterPayload($this->client, ['completed_on' => '2026-11-01']))
        ->assertUnprocessable()->assertJsonValidationErrors(['completed_on']);

    $id = $this->postJson('/api/v1/matters', matterPayload($this->client))->json('data.id');
    $this->patchJson("/api/v1/matters/{$id}", ['completed_on' => '2026-10-01'])->assertUnprocessable()->assertJsonValidationErrors(['completed_on']);
});

it('moves a matter through complete, close and reopen with plain PATCHes', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client))->json('data.id');

    $this->patchJson("/api/v1/matters/{$id}", ['status' => 'completed', 'completed_on' => '2026-11-10'])
        ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.completed_on', '2026-11-10');
    $this->patchJson("/api/v1/matters/{$id}", ['status' => 'closed'])
        ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.completed_on', '2026-11-10');
    $this->patchJson("/api/v1/matters/{$id}", ['status' => 'open', 'completed_on' => null])
        ->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.completed_on', null);
    $this->patchJson("/api/v1/matters/{$id}", ['status' => 'archived'])->assertJsonValidationErrors(['status']);
});

it('completes with today (Nairobi) when no date is sent', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['opened_on' => '2026-01-05']))->json('data.id');

    $this->patchJson("/api/v1/matters/{$id}", ['status' => 'completed'])
        ->assertOk()->assertJsonPath('data.completed_on', OrderCalendar::make()->todayString());
});

it('records the Schedule 5 election notice date, never in the future', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client))->json('data.id');

    $this->patchJson("/api/v1/matters/{$id}", ['schedule5_election_notice_on' => OrderCalendar::make()->today()->addDay()->format('Y-m-d')])
        ->assertUnprocessable()->assertJsonValidationErrors(['schedule5_election_notice_on']);
    $this->patchJson("/api/v1/matters/{$id}", ['schedule5_election_notice_on' => '2026-11-05'])
        ->assertOk()->assertJsonPath('data.schedule5_election_notice_on', '2026-11-05');
});

it('assigns a responsible advocate by public id, and only from this firm', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['responsible_advocate_id' => $this->amina->public_id]))
        ->assertCreated()->assertJsonPath('data.responsible_advocate_id', $this->amina->public_id)->json('data.id');

    expect(Matter::query()->find($id)->responsible_advocate_id)->toBe($this->amina->id);

    $outsider = User::factory()->create();
    Firm::factory()->create()->users()->attach($outsider, ['role' => FirmRole::Partner->value]);

    $this->patchJson("/api/v1/matters/{$id}", ['responsible_advocate_id' => $outsider->public_id])->assertUnprocessable()->assertJsonValidationErrors(['responsible_advocate_id']);
    $this->patchJson("/api/v1/matters/{$id}", ['responsible_advocate_id' => $this->partner->id])->assertUnprocessable();
    $this->patchJson("/api/v1/matters/{$id}", ['responsible_advocate_id' => null])->assertOk()->assertJsonPath('data.responsible_advocate_id', null);
});

it('assigns a matter an associate creates to that associate', function () {
    $this->actingAs($this->amina);

    $this->postJson('/api/v1/matters', matterPayload($this->client))
        ->assertCreated()->assertJsonPath('data.responsible_advocate_id', $this->amina->public_id);
});

it('shows an associate only their own matters, and 404s the rest', function () {
    $mine = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'title' => 'Mine']);
    $theirs = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->zawadi->id, 'title' => 'Theirs']);

    $this->actingAs($this->amina);
    expect(collect($this->getJson('/api/v1/matters')->json('data'))->pluck('title')->all())->toBe(['Mine']);
    $this->getJson("/api/v1/matters/{$mine->id}")->assertOk();
    $this->getJson("/api/v1/matters/{$theirs->id}")->assertNotFound();
    $this->patchJson("/api/v1/matters/{$theirs->id}", ['title' => 'Stolen'])->assertNotFound();
    $this->deleteJson("/api/v1/matters/{$theirs->id}")->assertNotFound();
    $this->getJson("/api/v1/matters/{$theirs->id}/billing-summary")->assertNotFound();

    $this->actingAs($this->partner);
    expect($this->getJson('/api/v1/matters')->json('meta.total'))->toBe(2);
    expect(collect($this->getJson("/api/v1/matters?filter[advocate_id]={$this->zawadi->public_id}")->json('data'))->pluck('title')->all())->toBe(['Theirs']);
});

it('embeds the client only when asked', function () {
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);

    $this->getJson('/api/v1/matters')->assertJsonMissingPath('data.0.client');
    $this->getJson('/api/v1/matters?include=client')
        ->assertJsonPath('data.0.client.name', 'Acme Holdings')->assertJsonPath('data.0.client.type', 'individual');
});

it('lists newest-opened first and searches title, reference, cause number and the client', function () {
    $other = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Baraka Traders', 'client_number' => 'CL-BARAKA']);
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'title' => 'Old lease', 'reference' => 'REF-OLD', 'opened_on' => '2026-01-01']);
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $other->id, 'title' => 'New suit', 'reference' => 'REF-NEW', 'cause_number' => 'HCCC 77/2026', 'opened_on' => '2026-06-01']);

    $titles = fn (string $query) => collect($this->getJson("/api/v1/matters?{$query}")->json('data'))->pluck('title')->all();

    expect($titles(''))->toBe(['New suit', 'Old lease'])
        ->and($titles('q=old'))->toBe(['Old lease'])
        ->and($titles('q=ref-new'))->toBe(['New suit'])
        ->and($titles('q=hccc 77'))->toBe(['New suit'])
        ->and($titles('q=baraka'))->toBe(['New suit'])
        ->and($titles('q=cl-acme'))->toBe(['Old lease'])
        ->and($titles('sort=title'))->toBe(['New suit', 'Old lease']);
});

it('filters by status, forum, matter type, client and responsible advocate', function () {
    $other = Client::factory()->create(['firm_id' => $this->firm->id]);
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'title' => 'A', 'status' => 'open', 'responsible_advocate_id' => $this->amina->id]);
    Matter::factory()->highCourt()->create(['firm_id' => $this->firm->id, 'client_id' => $other->id, 'title' => 'B', 'status' => 'completed', 'responsible_advocate_id' => $this->zawadi->id]);
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $other->id, 'title' => 'C', 'status' => 'closed']);

    $titles = fn (string $query) => collect($this->getJson("/api/v1/matters?sort=title&{$query}")->json('data'))->pluck('title')->all();

    expect($titles('filter[status]=open,completed'))->toBe(['A', 'B'])
        ->and($titles('filter[forum]=high_court'))->toBe(['B'])
        ->and($titles('filter[matter_type]=high_court_litigation'))->toBe(['B'])
        ->and($titles("filter[client_id]={$this->client->id}"))->toBe(['A'])
        ->and($titles("filter[responsible_advocate_id]={$this->zawadi->public_id}"))->toBe(['B'])
        ->and($titles('filter[responsible_advocate_id]=01HZZZZZZZZZZZZZZZZZZZZZZZ'))->toBe([]);
});

it('derives the type and forum of a matter created the old way', function () {
    $matter = Matter::factory()->highCourt()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);

    $this->getJson("/api/v1/matters/{$matter->id}")->assertJsonPath('data.matter_type', 'high_court_litigation')->assertJsonPath('data.forum', 'high_court')->assertJsonPath('data.schedule', 6);
});

it('deletes a matter without bills (204) and refuses one with bills (409)', function () {
    $free = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);
    $busy = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);
    Bill::factory()->create(['matter_id' => $busy->id]);

    $this->deleteJson("/api/v1/matters/{$free->id}")->assertNoContent();
    $this->deleteJson("/api/v1/matters/{$busy->id}")->assertStatus(409)->assertJsonPath('current_status', 'has_bills');
});

it('summarises billing for a matter', function () {
    $matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);
    $issued = Bill::factory()->issued()->create(['matter_id' => $matter->id, 'total_cents' => 100_000_00]);
    Bill::factory()->create(['matter_id' => $matter->id, 'total_cents' => 999_00]);
    Payment::create(['bill_id' => $issued->id, 'client_id' => $issued->client_id, 'matter_id' => $matter->id, 'number' => 'RCT-2026-0001', 'position' => 1, 'amount_cents' => 40_000_00, 'paid_on' => '2026-02-10', 'method' => 'mpesa']);
    Payment::create(['bill_id' => $issued->id, 'client_id' => $issued->client_id, 'matter_id' => $matter->id, 'number' => 'RCT-2026-0002', 'position' => 2, 'amount_cents' => 5_000_00, 'paid_on' => '2026-02-11', 'method' => 'mpesa', 'voided_at' => now()]);

    $this->getJson("/api/v1/matters/{$matter->id}/billing-summary")->assertOk()->assertExactJson(['data' => [
        'matter_id' => $matter->id, 'estimated_total' => null, 'billed_total' => 100_000_00, 'collected_total' => 40_000_00,
        'outstanding_total' => 60_000_00, 'still_chargeable' => [],
    ]]);
});

it('keeps a deleted matter\'s file reference reserved', function () {
    $id = $this->postJson('/api/v1/matters', matterPayload($this->client, ['file_reference' => 'GONE/1']))->json('data.id');
    $this->deleteJson("/api/v1/matters/{$id}")->assertNoContent();

    $this->postJson('/api/v1/matters', matterPayload($this->client, ['file_reference' => 'GONE/1', 'title' => 'Replacement']))
        ->assertUnprocessable()->assertJsonValidationErrors(['file_reference']);
});
