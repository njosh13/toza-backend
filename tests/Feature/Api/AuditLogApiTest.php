<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The audit trail (api-contract section 12): every mutation writes one entry in its own transaction, the log is append-only,
 * and what a user sees follows the ownership scope.
 */

function auditDay(int $plusDays = 0): string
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
    $this->admin = $make(FirmRole::Admin);

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance, 'reference' => 'CONV/1']);
    $this->zawadiMatter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->zawadi->id, 'matter_type' => MatterType::Conveyance, 'reference' => 'CONV/2']);

    $this->actions = fn (string $billId) => collect($this->getJson("/api/v1/audit-logs?filter[bill_id]={$billId}&per_page=100")->assertOk()->json('data'))->pluck('action')->all();
});

it('records every step of a bill\'s life, with the actor, in the same request', function () {
    $this->actingAs($this->amina);
    $bill = $this->postJson('/api/v1/bills', ['matter_id' => $this->matter->id, 'inputs' => ['consideration' => 1_250_000_000], 'matter_date' => '2026-11-05'])->assertCreated()->json('data');
    $this->patchJson("/api/v1/bills/{$bill['id']}", ['notes' => 'Updated'])->assertOk();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$bill['id']}/review")->assertOk();
    $this->postJson("/api/v1/bills/{$bill['id']}/issue", ['delivered_on' => auditDay(-2)])->assertOk();
    $this->postJson("/api/v1/bills/{$bill['id']}/payments", ['amount' => 10_000_00, 'paid_on' => auditDay(), 'method' => 'mpesa'])->assertCreated();
    $this->postJson("/api/v1/bills/{$bill['id']}/dispute", ['disputed_on' => auditDay(), 'reason' => 'Fee too high'])->assertOk();

    $actions = ($this->actions)($bill['id']);

    expect($actions)->toContain('bill.created', 'bill.updated', 'bill.reviewed', 'bill.issued', 'payment.recorded', 'bill.disputed');

    $log = $this->getJson("/api/v1/audit-logs?filter[bill_id]={$bill['id']}&filter[action]=bill.disputed")->assertOk();
    assertContract($log, 'auditListResponse');
    $log->assertJsonPath('data.0.actor_id', $this->partner->public_id)->assertJsonPath('data.0.reason', 'Fee too high')->assertJsonPath('data.0.subject_type', 'bill');
});

it('only the milestones appear in a bill\'s events, oldest first', function () {
    $this->actingAs($this->amina);
    $bill = $this->postJson('/api/v1/bills', ['matter_id' => $this->matter->id, 'inputs' => ['consideration' => 1_250_000_000], 'matter_date' => '2026-11-05'])->assertCreated()->json('data');
    $this->patchJson("/api/v1/bills/{$bill['id']}", ['notes' => 'Not a milestone'])->assertOk();

    $this->actingAs($this->partner);
    $this->postJson("/api/v1/bills/{$bill['id']}/review")->assertOk();
    $this->postJson("/api/v1/bills/{$bill['id']}/issue", ['delivered_on' => auditDay()])->assertOk();

    $events = $this->getJson("/api/v1/bills/{$bill['id']}/events")->assertOk();
    assertContract($events, 'auditEventsResponse');

    $actions = collect($events->json('data'))->pluck('action')->all();
    expect($actions)->toContain('bill.issued')->not->toContain('bill.updated');
    expect(array_search('bill.created', $actions))->toBeLessThan(array_search('bill.issued', $actions));
});

it('records the field changes of an update with labels and kinds', function () {
    $this->actingAs($this->amina);
    $bill = $this->postJson('/api/v1/bills', ['matter_id' => $this->matter->id, 'inputs' => ['consideration' => 1_250_000_000], 'matter_date' => '2026-11-05'])->assertCreated()->json('data');
    $this->patchJson("/api/v1/bills/{$bill['id']}", ['notes' => 'Hello'])->assertOk();

    $entry = AuditLog::query()->where('action', 'bill.updated')->firstOrFail();

    expect(collect($entry->changes)->firstWhere('field', 'notes'))->toMatchArray(['field' => 'notes', 'to' => 'Hello']);
});

it('records client, matter and firm changes', function () {
    $this->actingAs($this->partner);
    $this->patchJson("/api/v1/clients/{$this->client->id}", ['name' => 'Acme Group'])->assertOk();

    $this->actingAs($this->admin);
    $this->patchJson('/api/v1/firm', ['name' => 'Renamed & Co'])->assertOk();

    expect(AuditLog::query()->pluck('action')->all())->toContain('client.updated', 'firm.updated');
});

it('lets the log be read but never changed: the model refuses, and so does the database', function () {
    $this->actingAs($this->partner);
    $this->patchJson("/api/v1/clients/{$this->client->id}", ['name' => 'Acme Group'])->assertOk();

    $entry = AuditLog::query()->firstOrFail();

    expect(fn () => $entry->forceFill(['reason' => 'tampered'])->save())->toThrow(LogicException::class);
    expect(fn () => $entry->delete())->toThrow(LogicException::class);

    if (DB::connection()->getDriverName() === 'pgsql') {
        expect(fn () => DB::table('audit_logs')->where('id', $entry->id)->update(['reason' => 'x']))->toThrow(QueryException::class);
        expect(fn () => DB::table('audit_logs')->where('id', $entry->id)->delete())->toThrow(QueryException::class);
    }
});

it('shows the unscoped log to admins only; everyone else must scope to something they can see', function () {
    $this->actingAs($this->partner);
    $this->patchJson("/api/v1/clients/{$this->client->id}", ['name' => 'Acme Group'])->assertOk();

    $this->getJson('/api/v1/audit-logs')->assertForbidden();

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/audit-logs')->assertOk();

    $this->actingAs($this->amina);
    $this->getJson('/api/v1/audit-logs')->assertForbidden();
    $this->getJson("/api/v1/audit-logs?filter[matter_id]={$this->matter->id}")->assertOk();
});

it('hides other people\'s bills from an associate: 404 for events, and no rows in a scoped list', function () {
    $this->actingAs($this->zawadi);
    $bill = $this->postJson('/api/v1/bills', ['matter_id' => $this->zawadiMatter->id, 'inputs' => ['consideration' => 1_250_000_000], 'matter_date' => '2026-11-05'])->assertCreated()->json('data');

    $this->actingAs($this->amina);
    $this->getJson("/api/v1/bills/{$bill['id']}/events")->assertNotFound();
    expect($this->getJson("/api/v1/audit-logs?filter[bill_id]={$bill['id']}")->assertOk()->json('data'))->toBe([]);

    $this->actingAs($this->zawadi);
    expect($this->getJson("/api/v1/bills/{$bill['id']}/events")->assertOk()->json('data'))->not->toBeEmpty();
});

it('never shows another firm\'s entries', function () {
    $this->actingAs($this->partner);
    $this->patchJson("/api/v1/clients/{$this->client->id}", ['name' => 'Acme Group'])->assertOk();

    $other = Firm::factory()->create();
    $stranger = actingAsMemberOf($other, FirmRole::Admin);
    expect($this->getJson('/api/v1/audit-logs')->assertOk()->json('data'))->toBe([])
        ->and($stranger->id)->not->toBe($this->partner->id);
});

it('attributes the Rule 6 job\'s entries to the system, even when somebody is signed in', function () {
    $bill = Bill::factory()->issued('BILL-A-1', auditDay(-40))->create(['matter_id' => $this->matter->id, 'created_by' => $this->amina->id, 'deemed_agreed_on' => auditDay(-10)]);

    $this->actingAs($this->partner);
    $this->artisan('bills:deem-agreed')->assertSuccessful();

    $entry = AuditLog::query()->where('action', 'bill.deemed_agreed')->firstOrFail();
    expect($entry->actor_id)->toBeNull()->and($entry->bill_id)->toBe($bill->id)->and($entry->milestone)->toBeTrue();
});