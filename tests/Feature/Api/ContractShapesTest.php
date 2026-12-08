<?php

declare(strict_types=1);

use App\Domain\Billing\Models\Bill;
use App\Enums\FirmRole;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Contract\ContractCheck;

/*
 * Every implemented endpoint, checked against the frontend's own Zod schemas
 * (exported to tests/Contract/contract.json). When the frontend changes a
 * schema, re-export it and this file tells you what the API now gets wrong.
 */

beforeEach(function () {
    seedPublishedAro();
    Storage::fake('local');

    $this->firm = Firm::factory()->create(['address' => "Taifa Road\nNairobi"]);
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);
    $this->advocate = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true]);
    $this->firm->users()->attach($this->advocate, ['role' => FirmRole::Associate->value]);

    $this->client = Client::factory()->withholdingAgent()->vatExempt()->create(['firm_id' => $this->firm->id]);
    $this->matter = Matter::factory()->highCourt()->create([
        'firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->advocate->id,
        'value_cents' => 5_000_000_00, 'status' => 'completed', 'completed_on' => now()->toDateString(), 'description' => 'Notes',
    ]);
});

it('matches the client schemas', function () {
    assertContract($this->getJson('/api/v1/clients'), 'clientListResponse');
    assertContract($this->getJson("/api/v1/clients/{$this->client->id}"), 'clientResponse');
    assertContract($this->postJson('/api/v1/clients', ['name' => 'New Client', 'type' => 'corporate', 'client_number' => 'CL-NEW']), 'clientResponse');
    assertContract($this->patchJson("/api/v1/clients/{$this->client->id}", ['phone' => '0700']), 'clientResponse');
});

it('matches the matter schemas, with and without the embedded client', function () {
    assertContract($this->getJson('/api/v1/matters'), 'matterListResponse');
    assertContract($this->getJson('/api/v1/matters?include=client'), 'matterListResponse');
    assertContract($this->getJson("/api/v1/matters/{$this->matter->id}?include=client"), 'matterResponse');
    assertContract($this->getJson("/api/v1/matters/{$this->matter->id}"), 'matterResponse');
    assertContract($this->postJson('/api/v1/matters', [
        'client_id' => $this->client->id, 'title' => 'New', 'file_reference' => 'NEW/1', 'matter_type' => 'lease', 'forum' => 'non_contentious', 'opened_on' => '2026-11-01',
    ]), 'matterResponse');
});

it('matches the billing summary schema', function () {
    Bill::factory()->create(['matter_id' => $this->matter->id, 'status' => 'issued', 'total_cents' => 1_000_00]);

    assertContract($this->getJson("/api/v1/matters/{$this->matter->id}/billing-summary"), 'billingSummaryResponse');
});

it('matches the user and session schemas', function () {
    assertContract($this->getJson('/api/v1/users'), 'userListResponse');
    assertContract($this->getJson('/api/v1/auth/me'), 'sessionResponse');
});

it('matches the firm schema', function () {
    $admin = $this->actingAsMember(FirmRole::Admin, $this->firm);

    assertContract($this->getJson('/api/v1/firm'), 'firmResponse');
    assertContract($this->patchJson('/api/v1/firm', ['bill_terms' => ['Pay in 30 days.'], 'defaults' => ['floor_protection_mode' => 'block']]), 'firmResponse');
});

it('matches the order reference schemas', function () {
    assertContract($this->getJson('/api/v1/order/versions'), 'orderVersionsResponse');
    assertContract($this->getJson('/api/v1/order/matter-types'), 'matterTypesResponse');
    assertContract($this->getJson('/api/v1/order/rules'), 'rulesResponse');
    assertContract($this->getJson('/api/v1/order/addons'), 'addOnsResponse');
});

it('fails loudly when a response drifts from the schema', function () {
    $body = json_decode((string) $this->getJson("/api/v1/matters/{$this->matter->id}")->getContent(), true);
    $body['data']['schedule'] = 13;
    $body['data']['forum'] = 'small_claims';
    unset($body['data']['title']);
    $body['data']['surprise'] = true;

    expect(fn () => ContractCheck::assert('matterResponse', (string) json_encode($body)))
        ->toThrow(AssertionFailedError::class, 'data.title: missing');
});

it('matches the team schemas', function () {
    $admin = $this->actingAsMember(FirmRole::Admin, $this->firm);

    assertContract($this->postJson('/api/v1/users', ['name' => 'Zawadi Njoki', 'email' => 'zawadi@example.com', 'role' => 'associate', 'is_advocate' => true]), 'userResponse');
    assertContract($this->patchJson('/api/v1/users/'.$this->advocate->public_id, ['name' => 'Renamed Person']), 'userResponse');
});

it('matches the session schema on login and profile update', function () {
    $user = User::factory()->create(['password' => 'secret-pass-1']);
    $this->firm->users()->attach($user, ['role' => FirmRole::Partner->value]);
    $user->forceFill(['current_firm_id' => $this->firm->id])->save();
    auth()->logout();

    assertContract($this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret-pass-1']), 'sessionResponse');
    assertContract($this->patchJson('/api/v1/auth/me', ['name' => 'New Name']), 'sessionResponse');
});
