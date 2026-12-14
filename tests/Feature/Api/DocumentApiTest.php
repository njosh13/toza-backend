<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Document;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Support\OrderCalendar;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Documents (api-contract section 12): POST /documents records that a PDF was produced, GET /documents lists the records.
 * What a user sees follows the ownership scope.
 */

function docDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $member = function (FirmRole $role, string $name): User {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true, 'name' => $name]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $member(FirmRole::Associate, 'Amina Hassan');
    $this->zawadi = $member(FirmRole::Associate, 'Zawadi Njoki');
    $this->accounts = $member(FirmRole::Accounts, 'Brian Mwangi');

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings']);
    $this->m1 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance]);
    $this->m2 = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->zawadi->id, 'matter_type' => MatterType::Conveyance]);

    $estimate = fn (Matter $matter, User $author): Estimate => Estimate::query()->forceCreate([
        'firm_id' => $this->firm->id, 'number' => 'EST-D-'.Str::random(4), 'version' => 1, 'client_id' => $matter->client_id, 'matter_id' => $matter->id,
        'matter_type' => 'conveyance', 'schedule' => 1, 'basis' => 'scale', 'matter_date' => docDay(-30),
        'inputs' => json_encode([]), 'adjustments' => json_encode([]), 'add_ons' => json_encode([]), 'result_snapshot' => json_encode([]),
        'total_cents' => 58_000_00, 'fee_cents' => 50_000_00, 'minimum_cents' => 0, 'order_version_id' => AroVersion::query()->value('id'),
        'status' => 'accepted', 'accepted_on' => docDay(-10), 'created_by' => $author->id,
    ]);
    $this->e1 = $estimate($this->m1, $this->amina);
    $this->e2 = $estimate($this->m2, $this->zawadi);

    $bill = fn (string $number, Matter $matter, User $author): Bill => Bill::factory()->issued($number, docDay(-20))->create(['matter_id' => $matter->id, 'client_id' => $matter->client_id, 'created_by' => $author->id]);
    $this->b1 = $bill('BILL-D-1', $this->m1, $this->amina);
    $this->b2 = $bill('BILL-D-2', $this->m2, $this->zawadi);

    $pay = fn (Bill $bill): Payment => Payment::query()->forceCreate([
        'firm_id' => $this->firm->id, 'bill_id' => $bill->id, 'client_id' => $bill->client_id, 'matter_id' => $bill->matter_id,
        'number' => 'RCT-'.Str::random(5), 'amount_cents' => 10_000_00, 'paid_on' => docDay(-3), 'method' => 'mpesa', 'recorded_by' => $this->partner->id, 'position' => 1,
    ]);
    $this->p1 = $pay($this->b1);
    $this->p2 = $pay($this->b2);

    $taxation = function (Bill $bill): string {
        $id = (string) Str::uuid();
        DB::table('taxations')->insert([
            'id' => $id, 'firm_id' => $this->firm->id, 'bill_id' => $bill->id, 'client_id' => $bill->client_id, 'matter_id' => $bill->matter_id,
            'status' => 'open', 'applied_for_on' => docDay(-5), 'claimed_total_cents' => 0, 'allowed_total_cents' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    $this->t1 = $taxation($this->b1);
    $this->t2 = $taxation($this->b2);
});

/** A plain document post: type, subject type, subject id. */
function docPost(object $t, string $type, string $subjectType, string $subjectId, ?string $number = null)
{
    return $t->postJson('/api/v1/documents', array_filter(['type' => $type, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'number' => $number], fn ($v) => $v !== null));
}

// ---------------------------------------------------------------- POST /documents

it('records a document and resolves what it belongs to, for every kind of subject', function () {
    $cases = [
        // type, subject type, subject id, number, [matter, client, bill]
        ['fee_estimate', 'estimate', $this->e1->id, $this->e1->number, [$this->m1->id, $this->client->id, null]],
        ['fee_note', 'bill', $this->b1->id, 'BILL-D-1', [$this->m1->id, $this->client->id, $this->b1->id]],
        ['interest_statement', 'bill', $this->b1->id, null, [$this->m1->id, $this->client->id, $this->b1->id]],
        ['receipt', 'payment', $this->p1->id, $this->p1->number, [$this->m1->id, $this->client->id, $this->b1->id]],
        ['engagement_letter', 'matter', $this->m1->id, 'ENG-2026-0001', [$this->m1->id, $this->client->id, null]],
        ['schedule5_election_notice', 'matter', $this->m1->id, null, [$this->m1->id, $this->client->id, null]],
        ['client_statement', 'client', $this->client->id, null, [null, $this->client->id, null]],
        ['bill_of_costs', 'taxation', $this->t1, null, [$this->m1->id, $this->client->id, $this->b1->id]],
        ['certificate_62a', 'taxation', $this->t1, 'CERT-2026-0001', [$this->m1->id, $this->client->id, $this->b1->id]],
        ['certificate_68a', 'taxation', $this->t1, 'CERT-2026-0002', [$this->m1->id, $this->client->id, $this->b1->id]],
    ];

    foreach ($cases as [$type, $subjectType, $subjectId, $number, [$matterId, $clientId, $billId]]) {
        $response = docPost($this, $type, $subjectType, $subjectId, $number)->assertCreated();
        assertContract($response, 'documentResponse');

        expect($response->json('data'))->toMatchArray([
            'type' => $type, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'number' => $number,
            'matter_id' => $matterId, 'client_id' => $clientId, 'bill_id' => $billId,
            'generated_by_id' => $this->partner->public_id, 'generated_by_name' => $this->partner->name,
        ], $type);
    }

    expect(Document::query()->count())->toBe(10);
});

it('takes the author from the session, never from the body', function () {
    $this->actingAs($this->amina);

    $response = $this->postJson('/api/v1/documents', [
        'type' => 'fee_note', 'subject_type' => 'bill', 'subject_id' => $this->b1->id, 'generated_by_id' => $this->zawadi->public_id, 'generated_at' => '2020-01-01T00:00:00Z',
    ])->assertCreated();

    expect($response->json('data.generated_by_id'))->toBe($this->amina->public_id)->and($response->json('data.generated_by_name'))->toBe('Amina Hassan')
        ->and(substr($response->json('data.generated_at'), 0, 10))->toBe(docDay());
});

it('records the same document each time the frontend posts it', function () {
    docPost($this, 'fee_note', 'bill', $this->b1->id, 'BILL-D-1')->assertCreated();
    docPost($this, 'fee_note', 'bill', $this->b1->id, 'BILL-D-1')->assertCreated();

    expect($this->getJson("/api/v1/documents?filter[bill_id]={$this->b1->id}")->json('meta.total'))->toBe(2);
});

it('answers 422 for a subject that does not exist, and for one that does not fit the type', function () {
    docPost($this, 'fee_note', 'bill', (string) Str::uuid())->assertStatus(422)->assertJsonValidationErrors(['subject_id']);
    docPost($this, 'fee_note', 'bill', 'not-an-id')->assertStatus(422)->assertJsonValidationErrors(['subject_id']);

    // A fee note is about a bill: a matter's id is the wrong kind of subject.
    docPost($this, 'fee_note', 'matter', $this->m1->id)->assertStatus(422)->assertJsonValidationErrors(['type']);
    docPost($this, 'receipt', 'bill', $this->b1->id)->assertStatus(422)->assertJsonValidationErrors(['type']);

    // A real id of the wrong kind is no subject at all.
    docPost($this, 'fee_note', 'bill', $this->m1->id)->assertStatus(422)->assertJsonValidationErrors(['subject_id']);

    expect(Document::query()->count())->toBe(0);
});

it('rejects malformed bodies', function () {
    $this->postJson('/api/v1/documents', [])->assertStatus(422)->assertJsonValidationErrors(['type', 'subject_type', 'subject_id']);
    $this->postJson('/api/v1/documents', ['type' => 'invoice', 'subject_type' => 'bill', 'subject_id' => $this->b1->id])->assertStatus(422)->assertJsonValidationErrors(['type']);
    $this->postJson('/api/v1/documents', ['type' => 'fee_note', 'subject_type' => 'firm', 'subject_id' => $this->b1->id])->assertStatus(422)->assertJsonValidationErrors(['subject_type']);
    docPost($this, 'fee_note', 'bill', $this->b1->id, str_repeat('x', 41))->assertStatus(422)->assertJsonValidationErrors(['number']);
});

it('is open to every role, but an associate can only record about their own work', function () {
    $this->actingAs($this->accounts);
    docPost($this, 'receipt', 'payment', $this->p2->id, $this->p2->number)->assertCreated();

    $this->actingAs($this->amina);
    docPost($this, 'fee_note', 'bill', $this->b1->id)->assertCreated();
    docPost($this, 'fee_estimate', 'estimate', $this->e1->id)->assertCreated();
    docPost($this, 'engagement_letter', 'matter', $this->m1->id)->assertCreated();
    docPost($this, 'client_statement', 'client', $this->client->id)->assertCreated(); // clients are visible to every role

    // Zawadi's records are not Amina's: treated as not existing.
    foreach ([['fee_note', 'bill', $this->b2->id], ['fee_estimate', 'estimate', $this->e2->id], ['receipt', 'payment', $this->p2->id], ['engagement_letter', 'matter', $this->m2->id], ['bill_of_costs', 'taxation', $this->t2]] as [$type, $subjectType, $id]) {
        docPost($this, $type, $subjectType, $id)->assertStatus(422)->assertJsonValidationErrors(['subject_id']);
    }

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->postJson('/api/v1/documents', [])->assertUnauthorized();
});

it('does not record about another firm\'s records', function () {
    $other = Firm::factory()->create();
    $client = Client::factory()->create(['firm_id' => $other->id]);
    $matter = Matter::factory()->create(['firm_id' => $other->id, 'client_id' => $client->id]);
    $bill = Bill::factory()->issued('BILL-X-1', docDay(-10))->create(['matter_id' => $matter->id, 'client_id' => $client->id]);

    docPost($this, 'fee_note', 'bill', $bill->id)->assertStatus(422)->assertJsonValidationErrors(['subject_id']);
    docPost($this, 'client_statement', 'client', $client->id)->assertStatus(422)->assertJsonValidationErrors(['subject_id']);
});

it('still lists the documents of a draft that was deleted afterwards', function () {
    DB::table('estimates')->where('id', $this->e1->id)->update(['status' => 'draft', 'accepted_on' => null]);

    docPost($this, 'fee_estimate', 'estimate', $this->e1->id, $this->e1->number)->assertCreated();
    $this->deleteJson("/api/v1/estimates/{$this->e1->id}")->assertNoContent();

    expect($this->getJson("/api/v1/documents?filter[subject_id]={$this->e1->id}")->json('meta.total'))->toBe(1);
    docPost($this, 'fee_estimate', 'estimate', $this->e1->id)->assertStatus(422);
});

// ---------------------------------------------------------------- GET /documents

function docSeedList(object $t): void
{
    // Oldest first, so the default sort (newest first) is the reverse of this order.
    foreach ([
        [$t->partner, 'fee_estimate', 'estimate', $t->e1->id, 6],
        [$t->partner, 'fee_note', 'bill', $t->b1->id, 5],
        [$t->partner, 'receipt', 'payment', $t->p1->id, 4],
        [$t->partner, 'fee_note', 'bill', $t->b2->id, 3],
        [$t->partner, 'receipt', 'payment', $t->p2->id, 2],
        [$t->partner, 'client_statement', 'client', $t->client->id, 1],
    ] as [$user, $type, $subjectType, $id, $minutesAgo]) {
        $t->actingAs($user);
        $response = docPost($t, $type, $subjectType, $id)->assertCreated();
        Document::query()->whereKey($response->json('data.id'))->update(['generated_at' => now()->subMinutes($minutesAgo)]);
    }
}

it('lists the documents newest first, in the contract shape', function () {
    docSeedList($this);

    $response = $this->getJson('/api/v1/documents')->assertOk();
    assertContract($response, 'documentListResponse');

    expect(collect($response->json('data'))->pluck('type')->all())->toBe(['client_statement', 'receipt', 'fee_note', 'receipt', 'fee_note', 'fee_estimate'])
        ->and($response->json('meta'))->toMatchArray(['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 6])
        ->and(collect($this->getJson('/api/v1/documents?sort=generated_at')->json('data'))->pluck('type')->first())->toBe('fee_estimate')
        ->and(collect($this->getJson('/api/v1/documents?sort=nonsense')->json('data'))->pluck('type')->first())->toBe('client_statement');
});

it('filters by bill, matter, client, subject and type', function () {
    docSeedList($this);
    $types = fn (string $query) => collect($this->getJson("/api/v1/documents?{$query}")->assertOk()->json('data'))->pluck('type')->all();

    // A bill's Documents tab: the fee note and the receipt of that bill.
    expect($types("filter[bill_id]={$this->b1->id}"))->toBe(['receipt', 'fee_note'])
        // A matter's tab adds the estimate.
        ->and($types("filter[matter_id]={$this->m1->id}"))->toBe(['receipt', 'fee_note', 'fee_estimate'])
        ->and($types("filter[client_id]={$this->client->id}"))->toHaveCount(6)
        ->and($types('filter[subject_type]=payment'))->toBe(['receipt', 'receipt'])
        ->and($types("filter[subject_id]={$this->e1->id}"))->toBe(['fee_estimate'])
        ->and($types('filter[type]=fee_note,fee_estimate'))->toBe(['fee_note', 'fee_note', 'fee_estimate'])
        ->and($types("filter[matter_id]={$this->m1->id}&filter[type]=receipt"))->toBe(['receipt'])
        ->and($types('filter[bill_id]=not-an-id'))->toBe([])
        ->and($types('filter[unknown]=x'))->toHaveCount(6);
});

it('pages the list', function () {
    docSeedList($this);

    $page = $this->getJson('/api/v1/documents?per_page=4&page=2')->assertOk();

    expect($page->json('data'))->toHaveCount(2)
        ->and($page->json('meta'))->toMatchArray(['current_page' => 2, 'last_page' => 2, 'per_page' => 4, 'total' => 6])
        ->and($page->json('links.next'))->toBeNull()->and($page->json('links.prev'))->not->toBeNull();
    expect($this->getJson('/api/v1/documents?per_page=1000')->json('meta.per_page'))->toBe(100);
});

it('shows an associate only the documents about their own work', function () {
    docSeedList($this);

    $this->actingAs($this->amina);
    $rows = collect($this->getJson('/api/v1/documents')->assertOk()->json('data'));

    // Amina's estimate, bill and payment, and the client statement (clients are visible to all); never Zawadi's bill or payment.
    expect($rows->pluck('subject_id')->sort()->values()->all())->toBe(collect([$this->e1->id, $this->b1->id, $this->p1->id, $this->client->id])->sort()->values()->all())
        ->and($this->getJson("/api/v1/documents?filter[bill_id]={$this->b2->id}")->json('data'))->toBe([])
        ->and($this->getJson("/api/v1/documents?filter[matter_id]={$this->m2->id}")->json('meta.total'))->toBe(0);
});

it('gives an associate exactly what a partner filtered to them sees', function () {
    docSeedList($this);

    $filtered = $this->getJson("/api/v1/documents?filter[advocate_id]={$this->amina->public_id}")->assertOk()->json('data');

    $this->actingAs($this->amina);
    expect($this->getJson('/api/v1/documents')->json('data'))->toBe($filtered)
        // An associate cannot widen the view with advocate_id.
        ->and($this->getJson("/api/v1/documents?filter[advocate_id]={$this->zawadi->public_id}")->json('data'))->toBe($filtered);
});

it('shows a bill\'s documents to an associate who wrote the bill on someone else\'s matter', function () {
    $bill = Bill::factory()->issued('BILL-D-3', docDay(-5))->create(['matter_id' => $this->m2->id, 'client_id' => $this->client->id, 'created_by' => $this->amina->id]);
    docPost($this, 'fee_note', 'bill', $bill->id, 'BILL-D-3')->assertCreated();

    $this->actingAs($this->amina);
    expect($this->getJson("/api/v1/documents?filter[bill_id]={$bill->id}")->json('meta.total'))->toBe(1);

    $this->actingAs($this->zawadi);
    // It is on Zawadi's matter, so it is hers too.
    expect($this->getJson("/api/v1/documents?filter[bill_id]={$bill->id}")->json('meta.total'))->toBe(1);
});

it('lets accounts and admin see every document, and nobody see another firm\'s', function () {
    docSeedList($this);

    $this->actingAs($this->accounts);
    expect($this->getJson('/api/v1/documents')->json('meta.total'))->toBe(6);

    $other = Firm::factory()->create();
    $user = User::factory()->create(['current_firm_id' => $other->id]);
    $other->users()->attach($user, ['role' => FirmRole::Partner->value]);
    $this->actingAs($user);
    app(App\Tenancy\CurrentFirm::class)->set($other);
    expect($this->getJson('/api/v1/documents')->json('meta.total'))->toBe(0);
});

it('requires a session to list', function () {
    $this->app['auth']->forgetGuards();
    $this->flushSession();

    $this->getJson('/api/v1/documents')->assertUnauthorized();
});

it('writes no audit entry and has no way to change a record', function () {
    $id = docPost($this, 'fee_note', 'bill', $this->b1->id)->assertCreated()->json('data.id');

    expect(DB::table('audit_logs')->where('subject_type', 'document')->count())->toBe(0);
    $this->patchJson("/api/v1/documents/{$id}", ['type' => 'receipt'])->assertNotFound();
    $this->deleteJson("/api/v1/documents/{$id}")->assertNotFound();
});

// ---------------------------------------------------------------- the demo data

it('seeds documents that list in the contract shape', function () {
    $this->seed(DemoSeeder::class);
    $user = User::query()->where('email', 'partner@example.com')->firstOrFail();
    app(App\Tenancy\CurrentFirm::class)->set($user->resolveCurrentFirm());
    $this->actingAs($user);

    $response = $this->getJson('/api/v1/documents?per_page=100')->assertOk();
    assertContract($response, 'documentListResponse');
    $types = collect($response->json('data'))->pluck('type');

    expect($types->unique()->sort()->values()->all())->toBe(['client_statement', 'fee_estimate', 'fee_note', 'interest_statement', 'receipt'])
        ->and($types->filter(fn ($t) => $t === 'fee_note')->count())->toBe(2);

    $this->actingAs(User::query()->where('email', 'associate@example.com')->firstOrFail());
    expect($this->getJson('/api/v1/documents')->assertOk()->json('meta.total'))->toBeLessThanOrEqual($response->json('meta.total'));
});