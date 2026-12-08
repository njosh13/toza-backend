<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Tenancy\CurrentFirm;

const CLIENT_KEYS = ['id', 'name', 'type', 'client_number', 'kra_pin', 'id_number', 'email', 'phone', 'address', 'is_withholding_agent', 'is_vat_exempt', 'vat_exemption_reference', 'created_at', 'updated_at'];

function clientPayload(array $overrides = []): array
{
    return ['name' => 'Njeri Kamau', 'type' => 'individual', 'client_number' => 'CL-0100', ...$overrides];
}

beforeEach(function () {
    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);
});

it('creates a client in the contract shape', function () {
    $this->postJson('/api/v1/clients', clientPayload(['email' => 'njeri@example.com', 'kra_pin' => 'a123456789b']))
        ->assertCreated()
        ->assertJsonStructure(['data' => CLIENT_KEYS])
        ->assertJsonPath('data.name', 'Njeri Kamau')
        ->assertJsonPath('data.type', 'individual')
        ->assertJsonPath('data.kra_pin', 'A123456789B')
        ->assertJsonPath('data.is_withholding_agent', false)
        ->assertJsonPath('data.is_vat_exempt', false);

    expect(Client::query()->where('client_number', 'CL-0100')->first()->full_name)->toBe('Njeri Kamau');
});

it('stores corporate as a company and reads it back as corporate', function () {
    $id = $this->postJson('/api/v1/clients', clientPayload(['type' => 'corporate', 'name' => 'Acme Ltd', 'client_number' => 'CL-2']))->assertCreated()->json('data.id');

    expect(Client::query()->find($id)->client_type)->toBe('company');
    $this->getJson("/api/v1/clients/{$id}")->assertOk()->assertJsonPath('data.type', 'corporate');
});

it('reports a government client as corporate', function () {
    $client = Client::factory()->create(['firm_id' => $this->firm->id, 'client_type' => 'government']);

    $this->getJson("/api/v1/clients/{$client->id}")->assertJsonPath('data.type', 'corporate');
});

it('is open to every role', function (FirmRole $role) {
    $this->actingAsMember($role, $this->firm);

    $this->postJson('/api/v1/clients', clientPayload(['client_number' => 'CL-'.$role->value]))->assertCreated();
    $this->getJson('/api/v1/clients')->assertOk();
})->with(fn () => FirmRole::cases());

it('requires name, type and client number', function () {
    $this->postJson('/api/v1/clients', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'type', 'client_number']);
    $this->postJson('/api/v1/clients', clientPayload(['type' => 'company']))->assertJsonValidationErrors(['type']);
});

it('keeps client numbers unique within a firm, but not across firms', function () {
    $this->postJson('/api/v1/clients', clientPayload())->assertCreated();
    $this->postJson('/api/v1/clients', clientPayload(['name' => 'Someone Else']))->assertUnprocessable()->assertJsonValidationErrors(['client_number']);

    $other = Firm::factory()->create();
    $this->actingAsMember(FirmRole::Partner, $other);
    $this->postJson('/api/v1/clients', clientPayload())->assertCreated();
});

it('validates the KRA PIN, email and exemption rules', function () {
    $this->postJson('/api/v1/clients', clientPayload(['kra_pin' => '12345']))->assertJsonValidationErrors(['kra_pin']);
    $this->postJson('/api/v1/clients', clientPayload(['email' => 'nope']))->assertJsonValidationErrors(['email']);
    $this->postJson('/api/v1/clients', clientPayload(['is_vat_exempt' => true]))->assertJsonValidationErrors(['vat_exemption_reference']);
    $this->postJson('/api/v1/clients', clientPayload(['type' => 'corporate', 'is_vat_exempt' => true, 'vat_exemption_reference' => 'EXM/1']))
        ->assertJsonValidationErrors(['kra_pin']);
    $this->postJson('/api/v1/clients', clientPayload(['type' => 'corporate', 'is_vat_exempt' => true, 'vat_exemption_reference' => 'EXM/1', 'kra_pin' => 'P000111222Y']))
        ->assertCreated();
});

it('checks exemption rules against the merged record on update', function () {
    $client = Client::factory()->create(['firm_id' => $this->firm->id, 'client_type' => 'company', 'kra_pin' => null]);

    $this->patchJson("/api/v1/clients/{$client->id}", ['is_vat_exempt' => true, 'vat_exemption_reference' => 'EXM/9'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kra_pin']);
    $this->patchJson("/api/v1/clients/{$client->id}", ['is_vat_exempt' => true, 'vat_exemption_reference' => 'EXM/9', 'kra_pin' => 'p000111222y'])
        ->assertOk()->assertJsonPath('data.kra_pin', 'P000111222Y');
});

it('updates with PATCH or PUT and a partial body, and may keep its own number', function () {
    $client = Client::factory()->create(['firm_id' => $this->firm->id, 'client_number' => 'CL-7']);

    $this->patchJson("/api/v1/clients/{$client->id}", ['name' => 'Renamed', 'client_number' => 'CL-7'])
        ->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.client_number', 'CL-7');
    $this->putJson("/api/v1/clients/{$client->id}", ['phone' => '+254 700 111 222'])
        ->assertOk()->assertJsonPath('data.phone', '+254 700 111 222')->assertJsonPath('data.name', 'Renamed');
});

it('answers 404 for another firm\'s client or a malformed id', function () {
    $foreign = Client::factory()->create();

    $this->getJson("/api/v1/clients/{$foreign->id}")->assertNotFound()->assertJsonStructure(['message']);
    $this->patchJson("/api/v1/clients/{$foreign->id}", ['name' => 'Hijack'])->assertNotFound();
    $this->deleteJson("/api/v1/clients/{$foreign->id}")->assertNotFound();
    $this->getJson('/api/v1/clients/not-a-uuid')->assertNotFound();
});

it('deletes a client without matters (204) and refuses one with matters (409)', function () {
    $free = Client::factory()->create(['firm_id' => $this->firm->id]);
    $busy = Client::factory()->create(['firm_id' => $this->firm->id]);
    Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $busy->id]);

    $this->deleteJson("/api/v1/clients/{$free->id}")->assertNoContent();
    expect(Client::query()->find($free->id))->toBeNull();

    $this->deleteJson("/api/v1/clients/{$busy->id}")
        ->assertStatus(409)->assertJsonStructure(['message', 'current_status', 'allowed_actions'])->assertJsonPath('current_status', 'has_matters');
});

it('lists newest first with the list envelope, and never another firm\'s clients', function () {
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Older', 'created_at' => now()->subDay()]);
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Newer', 'created_at' => now()]);
    Client::factory()->create(['full_name' => 'Foreign']);

    $response = $this->getJson('/api/v1/clients')->assertOk()
        ->assertJsonStructure(['data' => [CLIENT_KEYS], 'meta' => ['current_page', 'last_page', 'per_page', 'total'], 'links' => ['first', 'last', 'prev', 'next']]);

    expect(collect($response->json('data'))->pluck('name')->all())->toBe(['Newer', 'Older'])
        ->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.per_page'))->toBe(15);
});

it('searches name, number, email, phone and PIN, and sorts by name', function () {
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Zebra Co', 'client_number' => 'CL-A1', 'email' => 'z@x.com', 'phone' => '0711', 'kra_pin' => 'P111111111A']);
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Apple Co', 'client_number' => 'CL-B2', 'email' => 'a@x.com', 'phone' => '0722', 'kra_pin' => 'P222222222B']);

    foreach (['zebra', 'cl-a1', 'z@x', '0711', 'p111111111a'] as $term) {
        expect(collect($this->getJson('/api/v1/clients?q='.$term)->json('data'))->pluck('name')->all())->toBe(['Zebra Co'], $term);
    }

    expect(collect($this->getJson('/api/v1/clients?sort=name&per_page=8')->json('data'))->pluck('name')->all())->toBe(['Apple Co', 'Zebra Co']);
});

it('filters by type', function () {
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Person', 'client_type' => 'individual']);
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Company', 'client_type' => 'company']);
    Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Ministry', 'client_type' => 'government']);

    $names = fn (string $type) => collect($this->getJson("/api/v1/clients?filter[type]={$type}&sort=name")->json('data'))->pluck('name')->all();

    expect($names('individual'))->toBe(['Person'])->and($names('corporate'))->toBe(['Company', 'Ministry']);
});

it('answers 401 to a guest', function () {
    app(CurrentFirm::class)->set(null);
    auth()->logout();

    $this->getJson('/api/v1/clients')->assertUnauthorized();
});

it('keeps a deleted client\'s number reserved', function () {
    $id = $this->postJson('/api/v1/clients', clientPayload(['client_number' => 'CL-GONE']))->json('data.id');
    $this->deleteJson("/api/v1/clients/{$id}")->assertNoContent();

    $this->postJson('/api/v1/clients', clientPayload(['client_number' => 'CL-GONE', 'name' => 'Replacement']))
        ->assertUnprocessable()->assertJsonValidationErrors(['client_number']);
});
