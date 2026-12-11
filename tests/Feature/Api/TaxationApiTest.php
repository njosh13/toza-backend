<?php

declare(strict_types=1);

use App\Enums\BillStatus;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\OrderCalendar;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Taxation (api-contract section 11.2): the case and its items, the figures, the decision (the only way to `taxed`),
 * reasons, Rule 11 windows, vouchers, certificates, scope and reminders.
 */

function taxDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

/** A real 1x1 PNG, so the test needs no image library. */
function tinyPng(string $name = 'receipt.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
}

beforeEach(function () {
    seedPublishedAro();
    Storage::fake('local');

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

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance, 'title' => 'Acme conveyance']);

    // A disputed bill: fees 80,000 + a drawing of 10 folios 20,000 (= 100,000), VAT 16,000, disbursements 10,000 + 5,000.
    $this->disputed = function (string $number = 'BILL-T-1', ?User $author = null): Bill {
        $delivered = taxDay(-40);
        $bill = Bill::factory()->issued($number, $delivered)->create([
            'matter_id' => $this->matter->id,
            'created_by' => ($author ?? $this->amina)->id,
            'subtotal_cents' => 100_000_00, 'vat_cents' => 16_000_00, 'disbursements_cents' => 15_000_00, 'total_cents' => 131_000_00,
            'disbursements' => [['description' => 'Court fees', 'amount' => 10_000_00], ['description' => 'Search fees', 'amount' => 5_000_00]],
            'issued_snapshot' => [
                'number' => $number, 'issued_on' => $delivered, 'delivered_on' => $delivered,
                'lines' => [
                    ['schedule' => 1, 'description' => 'Instruction fee', 'basis' => 'scale', 'rate' => null, 'base_amount' => 1_000_000_00, 'amount' => 80_000_00, 'kind' => null, 'running' => null, 'rule_references' => ['Sch 1']],
                    ['schedule' => 1, 'description' => 'Drawing of pleadings', 'basis' => 'scale', 'rate' => 2_000_00, 'base_amount' => null, 'amount' => 20_000_00, 'kind' => 'drawing', 'folios' => 10, 'running' => null, 'rule_references' => []],
                ],
                'adjustments' => [], 'disbursements' => [['description' => 'Court fees', 'amount' => 10_000_00], ['description' => 'Search fees', 'amount' => 5_000_00]],
                'subtotal' => 100_000_00, 'vat_rate' => 1600, 'vat_amount' => 16_000_00, 'disbursements_total' => 15_000_00, 'total' => 116_000_00,
            ],
        ]);
        $bill->forceFill(['status' => BillStatus::Disputed, 'disputed_on' => taxDay(-35), 'dispute_reason' => 'Too high'])->save();

        return $bill;
    };

    $this->start = fn (Bill $bill, array $body = []) => $this->postJson("/api/v1/bills/{$bill->id}/taxation", ['applied_for_on' => taxDay(-30), ...$body]);
    $this->started = function (array $body = []): array {
        $bill = ($this->disputed)();

        return [$bill, ($this->start)($bill, $body)->assertCreated()->json('data')];
    };
});

// ---------------------------------------------------------------- start

it('starts a case from the disputed bill\'s saved calculation', function () {
    $bill = ($this->disputed)();
    $response = ($this->start)($bill, ['taxing_officer' => 'Hon. Wanjiru'])->assertCreated();
    assertContract($response, 'taxationResponse');

    $response->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.bill_id', $bill->id)
        ->assertJsonPath('data.taxing_officer', 'Hon. Wanjiru')
        ->assertJsonPath('data.allowed_actions', ['edit', 'update_items', 'decide'])
        ->assertJsonPath('data.claimed_total', 131_000_00)
        ->assertJsonPath('data.allowed_total', 131_000_00)
        ->assertJsonPath('data.taxed_off_total', 0)
        ->assertJsonPath('data.disallowed_share', 0)
        ->assertJsonPath('data.rule_77_exceeded', false)
        ->assertJsonPath('data.fees_claimed', 100_000_00)
        ->assertJsonPath('data.disbursements_claimed', 15_000_00)
        ->assertJsonPath('data.disbursements_without_voucher', 2)
        ->assertJsonPath('data.total_folios', 10)
        ->assertJsonPath('data.rule_65', null);

    expect($response->json('data.items'))->toHaveCount(4)
        ->and(array_column($response->json('data.items'), 'number'))->toBe([1, 2, 3, 4])
        ->and(array_column($response->json('data.items'), 'kind'))->toBe(['fee', 'fee', 'disbursement', 'disbursement'])
        ->and($response->json('data.items.1.folio_from'))->toBe(1)
        ->and($response->json('data.items.1.folio_to'))->toBe(10)
        ->and($response->json('data.items.0.folio_from'))->toBeNull();

    $bill->refresh();
    expect($bill->taxation_id)->toBe($response->json('data.id'))
        ->and($bill->taxation_applied_for_on->format('Y-m-d'))->toBe(taxDay(-30))
        ->and($bill->allowedActions())->not->toContain('tax');

    expect(AuditLog::query()->where('action', 'taxation.created')->where('bill_id', $bill->id)->exists())->toBeTrue();
});

it('shows the court certificates on the case as their references', function () {
    $bill = ($this->disputed)();
    // An issued bill is locked, so the saved calculation is set underneath the model.
    DB::table('bills')->where('id', $bill->id)->update(['litigation' => json_encode(['certificates' => ['multiple_advocates' => ['reference' => 'Ruling 12'], 'senior_counsel' => ['reference' => 'Ruling 13']]])]);

    $response = ($this->start)($bill)->assertCreated();
    assertContract($response, 'taxationResponse');

    $response->assertJsonPath('data.litigation_certificates', ['multiple_advocates' => 'Ruling 12', 'senior_counsel' => 'Ruling 13']);
});

it('refuses a bill that is not disputed (409), a second case (422), a bad date (422) and the wrong roles', function () {
    $issued = Bill::factory()->issued('BILL-T-9', taxDay(-40))->create(['matter_id' => $this->matter->id, 'created_by' => $this->amina->id]);
    ($this->start)($issued)->assertStatus(409)->assertJsonPath('current_status', 'issued');

    $bill = ($this->disputed)();
    ($this->start)($bill, ['applied_for_on' => taxDay(-50)])->assertStatus(422)->assertJsonValidationErrors('applied_for_on');
    ($this->start)($bill, ['applied_for_on' => taxDay(3)])->assertStatus(422)->assertJsonValidationErrors('applied_for_on');
    ($this->start)($bill)->assertCreated();
    ($this->start)($bill)->assertStatus(422)->assertJsonValidationErrors('bill');

    $this->actingAs($this->accounts);
    ($this->start)(($this->disputed)('BILL-T-2'))->assertForbidden();
});

it('hides another advocate\'s case from an associate (404) and shows an associate their own', function () {
    [$bill, $case] = ($this->started)();

    $this->actingAs($this->zawadi);
    $this->getJson("/api/v1/taxations/{$case['id']}")->assertNotFound();
    $this->patchJson("/api/v1/taxations/{$case['id']}", ['notes' => 'x'])->assertNotFound();
    expect($this->getJson('/api/v1/taxations')->json('data'))->toBe([]);

    $this->actingAs($this->amina);
    $this->getJson("/api/v1/taxations/{$case['id']}")->assertOk();
    expect($this->getJson('/api/v1/taxations')->json('meta.total'))->toBe(1);

    $other = Firm::factory()->create();
    $this->actingAsMember(FirmRole::Partner, $other);
    $this->getJson("/api/v1/taxations/{$case['id']}")->assertNotFound();
});

// ---------------------------------------------------------------- figures

it('works out the figures as items are cut, with VAT on what is allowed', function () {
    [, $case] = ($this->started)();
    $first = $case['items'][0]['id'];

    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 10_000_00])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 80_001_00, 'reason' => 'Excessive'])->assertStatus(422)->assertJsonValidationErrors('taxed_off');

    $response = $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 10_000_00, 'reason' => 'Overcharged'])->assertOk();
    assertContract($response, 'taxationResponse');

    $response->assertJsonPath('data.fees_taxed_off', 10_000_00)
        ->assertJsonPath('data.allowed_vat', 14_400_00)
        ->assertJsonPath('data.allowed_total', 119_400_00)
        ->assertJsonPath('data.taxed_off_total', 11_600_00)
        ->assertJsonPath('data.disallowed_share', 870)
        ->assertJsonPath('data.rule_77_exceeded', false)
        ->assertJsonPath('data.items.0.allowed', 70_000_00)
        ->assertJsonPath('data.items.0.reason', 'Overcharged');

    // Disbursements carry no VAT.
    $disb = $case['items'][2]['id'];
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$disb}", ['taxed_off' => 2_000_00, 'reason' => 'No receipt'])
        ->assertJsonPath('data.allowed_total', 117_400_00);

    // More than a sixth of the claim cut: Rule 77.
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 30_000_00, 'reason' => 'Far too high'])
        ->assertJsonPath('data.rule_77_exceeded', true);

    // Back to nothing taken off: the reason is cleared and the total is the bill's again.
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 0])->assertJsonPath('data.items.0.reason', null);
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$disb}", ['taxed_off' => 0])->assertJsonPath('data.allowed_total', 131_000_00);
});

it('gives Rule 65 dates when the costs order date is known', function () {
    [, $case] = ($this->started)(['costs_order_on' => '2026-03-01']);

    expect($case['rule_65'])->toBe(['window_opens_on' => '2026-03-15', 'window_closes_on' => '2026-04-15']);
});

// ---------------------------------------------------------------- decision, reasons, objections

it('decides the case: the bill becomes taxed with its allowed total and a Rule 11 window opens', function () {
    [$bill, $case] = ($this->started)();
    $first = $case['items'][0]['id'];
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 10_000_00, 'reason' => 'Overcharged']);

    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-31)])->assertStatus(422)->assertJsonValidationErrors('decision_on');
    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(2)])->assertStatus(422);

    $response = $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-5), 'costs_of_taxation' => 2_500_00])->assertOk();
    assertContract($response, 'taxationResponse');

    $response->assertJsonPath('data.status', 'decided')
        ->assertJsonPath('data.decision_on', taxDay(-5))
        ->assertJsonPath('data.costs_of_taxation', 2_500_00)
        ->assertJsonPath('data.allowed_actions', ['edit', 'record_reasons'])
        ->assertJsonPath('data.objections.0.type', 'to_decision')
        ->assertJsonPath('data.objections.0.due_on', taxDay(9))
        ->assertJsonPath('data.objections.0.status', 'open')
        ->assertJsonPath('data.objections.0.rule', 'Rule 11');

    $bill->refresh();
    expect($bill->status)->toBe(BillStatus::Taxed)
        ->and($bill->allowed_total_cents)->toBe(119_400_00)
        ->and($bill->taxed_on->format('Y-m-d'))->toBe(taxDay(-5))
        ->and($bill->payableTotal())->toBe(119_400_00);

    $entry = AuditLog::query()->where('action', 'bill.taxed')->where('bill_id', $bill->id)->first();
    expect($entry)->not->toBeNull()->and($entry->milestone)->toBeTrue();

    // Done once; items are frozen.
    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-4)])->assertStatus(409);
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 0])->assertStatus(409);
});

it('keeps the allowed total equal to the bill total when nothing is taken off', function () {
    [$bill, $case] = ($this->started)();

    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-1)])->assertOk()
        ->assertJsonPath('data.allowed_total', 131_000_00)
        ->assertJsonPath('data.disallowed_share', 0);

    expect($bill->refresh()->allowed_total_cents)->toBe($bill->total_cents);
});

it('refuses a decision that would leave the bill overpaid (422 on allowed_total)', function () {
    [$bill, $case] = ($this->started)();
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 125_000_00, 'paid_on' => taxDay(), 'method' => 'mpesa'])->assertCreated();
    $first = $case['items'][0]['id'];
    $this->patchJson("/api/v1/taxations/{$case['id']}/items/{$first}", ['taxed_off' => 10_000_00, 'reason' => 'Overcharged']);

    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-1)])->assertStatus(422)->assertJsonValidationErrors('allowed_total');
    expect($bill->refresh()->status)->toBe(BillStatus::Disputed);
});

it('records the reasons once, after the decision, and opens the second window', function () {
    [, $case] = ($this->started)();

    $this->postJson("/api/v1/taxations/{$case['id']}/reasons-received", ['received_on' => taxDay()])->assertStatus(409);
    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-10)])->assertOk();

    $this->postJson("/api/v1/taxations/{$case['id']}/reasons-received", ['received_on' => taxDay(-11)])->assertStatus(422);
    $response = $this->postJson("/api/v1/taxations/{$case['id']}/reasons-received", ['received_on' => taxDay(-2)])->assertOk();
    assertContract($response, 'taxationResponse');

    $response->assertJsonPath('data.reasons_received_on', taxDay(-2))
        ->assertJsonPath('data.allowed_actions', ['edit'])
        ->assertJsonPath('data.objections.1.type', 'to_reasons')
        ->assertJsonPath('data.objections.1.due_on', taxDay(12));

    $this->postJson("/api/v1/taxations/{$case['id']}/reasons-received", ['received_on' => taxDay(-1)])->assertStatus(409);
});

it('derives the objection status and takes the filing and its outcome', function () {
    [, $case] = ($this->started)();
    $decided = $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-20)])->assertOk()->json('data');
    $window = $decided['objections'][0]; // due 6 days ago
    expect($window['status'])->toBe('overdue');

    $this->patchJson("/api/v1/objections/{$window['id']}", ['outcome' => 'allowed'])->assertStatus(422)->assertJsonValidationErrors('outcome');
    $this->patchJson("/api/v1/objections/{$window['id']}", ['filed_on' => taxDay(-21)])->assertStatus(422)->assertJsonValidationErrors('filed_on');
    $this->patchJson("/api/v1/objections/{$window['id']}", ['filed_on' => taxDay(1)])->assertStatus(422);

    $late = $this->patchJson("/api/v1/objections/{$window['id']}", ['filed_on' => taxDay(-3), 'outcome' => 'pending', 'notes' => 'Filed at the registry'])->assertOk();
    $late->assertJsonPath('data.objections.0.status', 'filed_late')->assertJsonPath('data.objections.0.outcome', 'pending');

    $ontime = $this->patchJson("/api/v1/objections/{$window['id']}", ['filed_on' => taxDay(-10), 'outcome' => 'dismissed'])->assertOk();
    $ontime->assertJsonPath('data.objections.0.status', 'filed')->assertJsonPath('data.objections.0.outcome', 'dismissed');

    $this->patchJson('/api/v1/objections/not-a-uuid', ['notes' => 'x'])->assertNotFound();
});

it('lets the case details be edited before and after the decision', function () {
    [$bill, $case] = ($this->started)();

    $this->patchJson("/api/v1/taxations/{$case['id']}", ['taxing_officer' => 'Hon. Otieno', 'notes' => 'Hearing adjourned', 'costs_order_on' => taxDay(-20)])->assertOk()
        ->assertJsonPath('data.taxing_officer', 'Hon. Otieno')
        ->assertJsonPath('data.rule_65.window_opens_on', taxDay(-6));

    $this->patchJson("/api/v1/taxations/{$case['id']}", ['applied_for_on' => taxDay(-35)])->assertOk();
    expect($bill->refresh()->taxation_applied_for_on->format('Y-m-d'))->toBe(taxDay(-35));

    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-1)])->assertOk();
    $this->putJson("/api/v1/taxations/{$case['id']}", ['costs_of_taxation' => 1_000_00])->assertOk()->assertJsonPath('data.costs_of_taxation', 1_000_00);
    expect(AuditLog::query()->where('action', 'taxation.updated')->count())->toBeGreaterThanOrEqual(2);
});

// ---------------------------------------------------------------- vouchers

it('stores a voucher privately and serves it only through a signed link to someone who can see the case', function () {
    [, $case] = ($this->started)();
    $disb = $case['items'][2]['id'];

    $response = $this->post("/api/v1/taxations/{$case['id']}/vouchers", ['file' => tinyPng('receipt.png'), 'item_id' => $disb, 'description' => 'Court receipt'], ['Accept' => 'application/json'])->assertCreated();
    assertContract($response, 'taxationResponse');

    $voucher = $response->json('data.vouchers.0');
    expect($voucher['mime'])->toBe('image/png')
        ->and($voucher['file_name'])->toBe('receipt.png')
        ->and($voucher['item_id'])->toBe($disb)
        ->and($voucher['url'])->toStartWith("/api/v1/vouchers/{$voucher['id']}/file?")
        ->and($response->json('data.items.2.voucher_count'))->toBe(1)
        ->and($response->json('data.disbursements_without_voucher'))->toBe(1);

    // On disk under a random name, not the client's.
    $files = Storage::disk('local')->allFiles();
    expect($files)->toHaveCount(1)->and($files[0])->not->toContain('receipt')->and($files[0])->toEndWith('.png');

    $file = $this->get($voucher['url'])->assertOk();
    expect($file->headers->get('Content-Type'))->toBe('image/png')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    $this->get("/api/v1/vouchers/{$voucher['id']}/file")->assertForbidden();             // unsigned
    $this->get($voucher['url'].'x')->assertForbidden();                                    // tampered

    $this->actingAs($this->zawadi);
    $this->get($voucher['url'])->assertNotFound();                                          // signed, but cannot see the case
});

it('checks the real type and the size of a voucher, and the item it belongs to', function () {
    [, $case] = ($this->started)();
    $url = "/api/v1/taxations/{$case['id']}/vouchers";
    $json = ['Accept' => 'application/json'];

    // A text file wearing a .pdf name is refused: the bytes decide.
    $fake = UploadedFile::fake()->createWithContent('invoice.pdf', 'just some text');
    $this->post($url, ['file' => $fake], $json)->assertStatus(422)->assertJsonValidationErrors('file');

    $this->post($url, ['file' => UploadedFile::fake()->create('big.pdf', 6_000, 'application/pdf')], $json)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post($url, ['file' => tinyPng('a.png'), 'item_id' => $case['items'][0]['id']], $json)->assertStatus(422)->assertJsonValidationErrors('item_id');
    $this->post($url, [], $json)->assertStatus(422)->assertJsonValidationErrors('file');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('removes a voucher while the case is open, not after the decision', function () {
    [, $case] = ($this->started)();
    $add = fn () => $this->post("/api/v1/taxations/{$case['id']}/vouchers", ['file' => tinyPng('a.png')], ['Accept' => 'application/json'])->assertCreated()->json('data.vouchers');

    $vouchers = $add();
    $this->deleteJson("/api/v1/vouchers/{$vouchers[0]['id']}")->assertNoContent();
    expect(Storage::disk('local')->allFiles())->toBe([]);

    $vouchers = $add();
    $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-1)])->assertOk();
    $this->deleteJson("/api/v1/vouchers/{$vouchers[0]['id']}")->assertStatus(409);
});

// ---------------------------------------------------------------- certificates

it('issues and removes a Rule 62A and a Rule 68A certificate', function () {
    [, $case] = ($this->started)();
    $url = "/api/v1/taxations/{$case['id']}/certificates";

    $this->postJson($url, ['type' => 'change_of_advocates_62A', 'details' => ['change_date' => taxDay(-90)]])->assertStatus(422)->assertJsonValidationErrors('details.previous_advocate');
    $this->postJson($url, ['type' => 'nonsense', 'details' => []])->assertStatus(422)->assertJsonValidationErrors('type');

    $year = OrderCalendar::make()->today()->format('Y');
    $a = $this->postJson($url, ['type' => 'change_of_advocates_62A', 'details' => ['previous_advocate' => 'Kamau & Co', 'change_date' => taxDay(-90), 'notes' => 'Handover']])->assertCreated();
    assertContract($a, 'taxationResponse');
    $a->assertJsonPath('data.certificates.0.number', "CERT-{$year}-0001")
        ->assertJsonPath('data.certificates.0.details.previous_advocate', 'Kamau & Co')
        ->assertJsonPath('data.certificates.0.details.judgment_date', null);

    $b = $this->postJson($url, ['type' => 'default_judgment_68A', 'issued_on' => taxDay(-1), 'details' => ['judgment_date' => taxDay(-60), 'judgment_sum' => 500_000_00, 'previous_advocate' => 'ignored']])->assertCreated();
    $b->assertJsonPath('data.certificates.1.number', "CERT-{$year}-0002")
        ->assertJsonPath('data.certificates.1.details.judgment_sum', 500_000_00)
        ->assertJsonPath('data.certificates.1.details.previous_advocate', null);

    $this->deleteJson('/api/v1/certificates/'.$a->json('data.certificates.0.id'))->assertNoContent();
    expect($this->getJson("/api/v1/taxations/{$case['id']}")->json('data.certificates'))->toHaveCount(1);

    $this->actingAs($this->accounts);
    $this->postJson($url, ['type' => 'change_of_advocates_62A', 'details' => ['previous_advocate' => 'X', 'change_date' => taxDay(-1)]])->assertForbidden();
});

// ---------------------------------------------------------------- list

it('lists cases with filters, search and sorting', function () {
    [, $a] = ($this->started)();
    $second = ($this->disputed)('BILL-T-2');
    $b = ($this->start)($second)->assertCreated()->json('data');
    $this->patchJson("/api/v1/taxations/{$b['id']}/items/{$b['items'][0]['id']}", ['taxed_off' => 20_000_00, 'reason' => 'Too much']);
    $this->postJson("/api/v1/taxations/{$b['id']}/decision", ['decision_on' => taxDay(-1)])->assertOk();

    $list = $this->getJson('/api/v1/taxations');
    assertContract($list, 'taxationListResponse');
    expect($list->json('meta.total'))->toBe(2);

    expect(array_column($this->getJson('/api/v1/taxations?filter[status]=decided')->json('data'), 'id'))->toBe([$b['id']])
        ->and(array_column($this->getJson('/api/v1/taxations?q=BILL-T-2')->json('data'), 'id'))->toBe([$b['id']])
        ->and(array_column($this->getJson('/api/v1/taxations?q=acme')->json('data'), 'id'))->toHaveCount(2)
        ->and(array_column($this->getJson("/api/v1/taxations?filter[bill_id]={$a['bill_id']}")->json('data'), 'id'))->toBe([$a['id']])
        ->and(array_column($this->getJson('/api/v1/taxations?sort=-disallowed_share')->json('data'), 'id'))->toBe([$b['id'], $a['id']])
        ->and(array_column($this->getJson('/api/v1/taxations?sort=allowed_total')->json('data'), 'id'))->toBe([$b['id'], $a['id']]);
});

// ---------------------------------------------------------------- reminders

it('reminds about an unfiled Rule 11 window and a closing Rule 65 window, once each', function () {
    [, $case] = ($this->started)(['costs_order_on' => taxDay(-14 - 28)]); // Rule 65 window closes in 2 days
    $decided = $this->postJson("/api/v1/taxations/{$case['id']}/decision", ['decision_on' => taxDay(-12)])->assertOk()->json('data'); // objection due in 2 days

    // The Rule 65 reminder is for open cases, so take it before the decision in a second case.
    $other = ($this->disputed)('BILL-T-3');
    $open = ($this->start)($other, ['costs_order_on' => taxDay(-14 - 28)])->assertCreated()->json('data');

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    $notes = UserNotification::withoutGlobalScopes()->whereIn('type', ['objection_deadline', 'taxation_deadline'])->get();
    expect($notes->where('type', 'objection_deadline'))->toHaveCount(1)
        ->and($notes->where('type', 'taxation_deadline'))->toHaveCount(1)
        ->and($notes->firstWhere('type', 'taxation_deadline')->link_id)->toBe($open['id'])
        ->and($notes->firstWhere('type', 'taxation_deadline')->link_kind)->toBe('taxation')
        ->and($notes->firstWhere('type', 'objection_deadline')->user_id)->toBe($this->amina->id)
        ->and($notes->firstWhere('type', 'objection_deadline')->key)->toEndWith(':3');

    // Filing the objection ends the reminders.
    $this->patchJson('/api/v1/objections/'.$decided['objections'][0]['id'], ['filed_on' => taxDay()])->assertOk();
    UserNotification::withoutGlobalScopes()->delete();
    $this->artisan('reminders:send')->assertSuccessful();
    expect(UserNotification::withoutGlobalScopes()->where('type', 'objection_deadline')->count())->toBe(0);
});