<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Client;
use App\Models\EngagementLetter;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;

/*
 * Engagement letters (api-contract section 10): one per matter, draft -> issued -> signed, the estimate
 * link, the derived matter.engagement_letter_status, and the ownership scope.
 */

function letterDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $make = function (FirmRole $role, string $name): User {
        $user = User::factory()->create(['name' => $name, 'current_firm_id' => $this->firm->id, 'is_advocate' => true]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $make(FirmRole::Associate, 'Amina Hassan');
    $this->zawadi = $make(FirmRole::Associate, 'Zawadi Njoki');
    $this->accounts = $make(FirmRole::Accounts, 'Brian Mwangi');
    $this->admin = $make(FirmRole::Admin, 'Grace Njeri');

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'address' => 'Westlands', 'email' => 'legal@acme.co.ke']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance, 'title' => 'Purchase of LR 209/1234']);

    $this->letter = fn (array $body = [], ?Matter $matter = null) => $this->postJson('/api/v1/matters/'.($matter ?? $this->matter)->id.'/engagement-letters', $body)->assertCreated()->json('data');

    $this->estimate = function (string $status = 'sent', ?Matter $matter = null): string {
        $id = $this->postJson('/api/v1/estimates', ['matter_type' => 'conveyance', 'client_id' => $this->client->id, 'matter_id' => ($matter ?? $this->matter)->id, 'inputs' => ['consideration' => 1_000_000_00]])->assertCreated()->json('data.id');

        if ($status !== 'draft') {
            $this->postJson("/api/v1/estimates/{$id}/send", ['sent_on' => letterDay()])->assertOk();
        }
        if ($status === 'declined') {
            $this->postJson("/api/v1/estimates/{$id}/decline")->assertOk();
        }

        return $id;
    };
});

it('creates a draft letter in the contract shape with the scope defaulting to the matter title', function () {
    $response = $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", [])->assertCreated();
    assertContract($response, 'engagementLetterResponse');

    $year = OrderCalendar::make()->today()->format('Y');
    $response->assertJsonPath('data.number', "ENG-{$year}-0001")
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.scope', 'Purchase of LR 209/1234')
        ->assertJsonPath('data.estimate_id', null)->assertJsonPath('data.estimate', null)
        ->assertJsonPath('data.issued_on', null)->assertJsonPath('data.signed_on', null)
        ->assertJsonPath('data.matter.id', $this->matter->id)->assertJsonPath('data.matter.schedule', 1)->assertJsonPath('data.matter.matter_type', 'conveyance')
        ->assertJsonPath('data.client.name', 'Acme Holdings')->assertJsonPath('data.client.address', 'Westlands')
        ->assertJsonPath('data.signatory_name', 'Amina Hassan')
        ->assertJsonPath('data.created_by_id', $this->partner->public_id)
        ->assertJsonPath('data.allowed_actions', ['edit', 'delete', 'issue']);
});

it('uses the author as signatory when the matter has no responsible advocate', function () {
    $matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => null]);

    $this->postJson("/api/v1/matters/{$matter->id}/engagement-letters", ['scope' => '  Own scope  '])->assertCreated()
        ->assertJsonPath('data.signatory_name', $this->partner->name)->assertJsonPath('data.scope', 'Own scope');
});

it('is open to partner and associate only', function () {
    foreach ([$this->accounts, $this->admin] as $user) {
        $this->actingAs($user);
        $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", [])->assertForbidden();
    }

    $this->actingAs($this->amina);
    $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", [])->assertCreated();

    auth()->logout();
    $this->getJson("/api/v1/matters/{$this->matter->id}/engagement-letters")->assertUnauthorized();
});

it('allows one letter per matter (422 on matter_id), but a deleted one frees the matter', function () {
    $first = ($this->letter)();

    $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", [])->assertUnprocessable()->assertJsonValidationErrors(['matter_id']);

    $this->deleteJson("/api/v1/engagement-letters/{$first['id']}")->assertNoContent();
    $second = ($this->letter)();
    expect($second['number'])->not->toBe($first['number']);
});

it('lists a matter\'s letters newest first and lets accounts and admin read them', function () {
    $letter = ($this->letter)();

    foreach ([$this->partner, $this->accounts, $this->admin] as $user) {
        $this->actingAs($user);
        $list = $this->getJson("/api/v1/matters/{$this->matter->id}/engagement-letters")->assertOk();
        assertContract($list, 'engagementLettersResponse');
        expect(array_column($list->json('data'), 'id'))->toBe([$letter['id']]);
    }

    $empty = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);
    $this->getJson("/api/v1/matters/{$empty->id}/engagement-letters")->assertOk()->assertExactJson(['data' => []]);
});

it('links a sent, accepted or converted estimate of the matter and embeds it in full', function () {
    $estimate = ($this->estimate)();

    $response = $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", ['estimate_id' => $estimate])->assertCreated();
    assertContract($response, 'engagementLetterResponse');

    $response->assertJsonPath('data.estimate_id', $estimate)->assertJsonPath('data.estimate.id', $estimate)->assertJsonPath('data.estimate.status', 'sent');
    expect($response->json('data.estimate.result_snapshot.complete'))->toBeTrue();
});

it('refuses an estimate that is a draft, declined, another matter\'s or unknown (422 on estimate_id)', function () {
    $other = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);

    foreach ([($this->estimate)('draft'), ($this->estimate)('declined'), ($this->estimate)('sent', $other), 'nope', '0198aaaa-0000-7000-8000-000000000000'] as $id) {
        $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", ['estimate_id' => $id])->assertUnprocessable()->assertJsonValidationErrors(['estimate_id']);
    }

    expect(EngagementLetter::query()->count())->toBe(0);
});

it('edits a draft: scope and estimate, leaving what is not sent alone', function () {
    $estimate = ($this->estimate)();
    $letter = ($this->letter)(['scope' => 'Original']);

    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['estimate_id' => $estimate])->assertOk()
        ->assertJsonPath('data.estimate_id', $estimate)->assertJsonPath('data.scope', 'Original');

    $this->putJson("/api/v1/engagement-letters/{$letter['id']}", ['scope' => 'Changed'])->assertOk()
        ->assertJsonPath('data.scope', 'Changed')->assertJsonPath('data.estimate_id', $estimate);

    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['estimate_id' => null])->assertOk()->assertJsonPath('data.estimate_id', null)->assertJsonPath('data.estimate', null);
    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['scope' => null])->assertOk()->assertJsonPath('data.scope', 'Purchase of LR 209/1234');
    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['estimate_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['estimate_id']);
});

it('walks draft -> issued -> signed with exactly the contract\'s actions', function () {
    $letter = ($this->letter)();

    $issued = $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => '2026-11-10'])->assertOk();
    assertContract($issued, 'engagementLetterResponse');
    $issued->assertJsonPath('data.status', 'issued')->assertJsonPath('data.issued_on', '2026-11-10')->assertJsonPath('data.allowed_actions', ['sign']);

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => '2026-11-12'])->assertOk()
        ->assertJsonPath('data.status', 'signed')->assertJsonPath('data.signed_on', '2026-11-12')->assertJsonPath('data.allowed_actions', []);

    foreach (['issue' => ['issued_on' => letterDay()], 'sign' => ['signed_on' => letterDay()]] as $action => $body) {
        $this->postJson("/api/v1/engagement-letters/{$letter['id']}/{$action}", $body)->assertStatus(409)->assertJsonPath('current_status', 'signed')->assertJsonPath('allowed_actions', []);
    }
    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['scope' => 'x'])->assertStatus(409);
    $this->deleteJson("/api/v1/engagement-letters/{$letter['id']}")->assertStatus(409);
});

it('answers 409 to signing a draft and to editing, deleting or re-issuing an issued letter', function () {
    $letter = ($this->letter)();

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => letterDay()])->assertStatus(409)->assertJsonPath('allowed_actions', ['edit', 'delete', 'issue']);

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay()])->assertOk();

    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['scope' => 'x'])->assertStatus(409)->assertJsonPath('current_status', 'issued')->assertJsonPath('allowed_actions', ['sign']);
    $this->deleteJson("/api/v1/engagement-letters/{$letter['id']}")->assertStatus(409);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay()])->assertStatus(409);
});

it('validates the dates: required, not in the future, and signing not before issuing', function () {
    $letter = ($this->letter)();

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", [])->assertUnprocessable()->assertJsonValidationErrors(['issued_on']);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['issued_on']);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => '10/11/2026'])->assertUnprocessable()->assertJsonValidationErrors(['issued_on']);

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => '2026-11-10'])->assertOk();

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => letterDay(1)])->assertUnprocessable()->assertJsonValidationErrors(['signed_on']);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => '2026-11-09'])->assertUnprocessable()->assertJsonValidationErrors(['signed_on']);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => '2026-11-10'])->assertOk();
});

it('deletes a draft with 204', function () {
    $letter = ($this->letter)();

    $this->deleteJson("/api/v1/engagement-letters/{$letter['id']}")->assertNoContent();
    expect(EngagementLetter::query()->count())->toBe(0);
});

it('derives the matter\'s engagement_letter_status from its letter, on show and on the list', function () {
    $status = fn () => [
        $this->getJson("/api/v1/matters/{$this->matter->id}")->json('data.engagement_letter_status'),
        collect($this->getJson('/api/v1/matters')->json('data'))->firstWhere('id', $this->matter->id)['engagement_letter_status'],
    ];

    expect($status())->toBe(['none', 'none']);

    $letter = ($this->letter)();
    expect($status())->toBe(['draft', 'draft']);

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay()])->assertOk();
    expect($status())->toBe(['issued', 'issued']);

    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => letterDay()])->assertOk();
    expect($status())->toBe(['signed', 'signed']);

    $this->deleteJson("/api/v1/matters/{$this->matter->id}")->assertStatus(409)->assertJsonPath('current_status', 'has_engagement_letters');
});

it('does not run a query per matter when listing matters', function () {
    foreach (range(1, 4) as $i) {
        $matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]);
        $this->postJson("/api/v1/matters/{$matter->id}/engagement-letters", [])->assertCreated();
    }

    DB::enableQueryLog();
    $this->getJson('/api/v1/matters')->assertOk();
    $few = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($few)->toBeLessThan(15);
});

it('numbers letters per firm and year without gaps', function () {
    $year = OrderCalendar::make()->today()->format('Y');
    $a = ($this->letter)();
    $b = ($this->letter)(matter: Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id]));

    expect([$a['number'], $b['number']])->toBe(["ENG-{$year}-0001", "ENG-{$year}-0002"]);
});

it('hides another associate\'s matter\'s letters (404) but shows an associate their own', function () {
    $letter = ($this->letter)();

    $this->actingAs($this->amina);
    $this->getJson("/api/v1/matters/{$this->matter->id}/engagement-letters")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay()])->assertOk();

    $this->actingAs($this->zawadi);
    $this->getJson("/api/v1/matters/{$this->matter->id}/engagement-letters")->assertNotFound();
    $this->postJson("/api/v1/matters/{$this->matter->id}/engagement-letters", [])->assertNotFound();
    $this->patchJson("/api/v1/engagement-letters/{$letter['id']}", ['scope' => 'x'])->assertNotFound();
    $this->deleteJson("/api/v1/engagement-letters/{$letter['id']}")->assertNotFound();
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/sign", ['signed_on' => letterDay()])->assertNotFound();
});

it('answers 404 before 403 before 409 before 422', function () {
    $letter = ($this->letter)();
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", ['issued_on' => letterDay()])->assertOk();

    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", [])->assertForbidden();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/engagement-letters/{$letter['id']}/issue", [])->assertStatus(409);
    $this->postJson('/api/v1/engagement-letters/0198aaaa-0000-7000-8000-000000000000/issue', [])->assertNotFound();
    $this->patchJson('/api/v1/engagement-letters/not-a-uuid', [])->assertNotFound();
});

it('keeps another firm\'s matter and letters out of reach', function () {
    $letter = ($this->letter)();

    $other = Firm::factory()->create();
    $this->actingAsMember(FirmRole::Partner, $other);

    $this->getJson("/api/v1/matters/{$this->matter->id}/engagement-letters")->assertNotFound();
    $this->deleteJson("/api/v1/engagement-letters/{$letter['id']}")->assertNotFound();
});
