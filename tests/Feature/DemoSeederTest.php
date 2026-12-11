<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Client;
use App\Models\EngagementLetter;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Database\Seeders\DemoSeeder;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\WriteOff;

beforeEach(function () {
    seedAro();
    $this->seed(DemoSeeder::class);

    $this->as = function (string $email): User {
        $user = User::query()->where('email', $email)->firstOrFail();
        $firm = $user->resolveCurrentFirm();
        app(CurrentFirm::class)->set($firm);
        $this->actingAs($user);

        return $user;
    };
});

it('seeds one demo user per contract role, plus a second associate', function () {
    $roles = ['admin@example.com' => FirmRole::Admin, 'test@example.com' => FirmRole::Partner, 'partner@example.com' => FirmRole::Partner,
        'associate@example.com' => FirmRole::Associate, 'associate2@example.com' => FirmRole::Associate, 'accounts@example.com' => FirmRole::Accounts];

    foreach ($roles as $email => $role) {
        $user = ($this->as)($email);
        expect($user->roleIn($user->resolveCurrentFirm()))->toBe($role, $email);
    }
});

it('gives every demo user the password "password"', function () {
    foreach (['admin@example.com', 'test@example.com', 'associate@example.com', 'mutua@example.com'] as $email) {
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/v1/auth/logout');
    }
});

it('hides other associates\' matters from an associate but not from a partner', function () {
    $amina = ($this->as)('associate@example.com');
    expect(Matter::query()->visibleTo($amina)->pluck('title')->all())->toHaveCount(3)
        ->and(Matter::query()->visibleTo($amina)->pluck('responsible_advocate_id')->unique()->all())->toBe([$amina->id]);

    $zawadi = ($this->as)('associate2@example.com');
    expect(Matter::query()->visibleTo($zawadi)->count())->toBe(3);

    $partner = ($this->as)('test@example.com');
    expect(Matter::query()->visibleTo($partner)->count())->toBe(13);
});

it('keeps the second firm completely apart from the first', function () {
    $lucy = ($this->as)('mutua@example.com');

    expect(Client::query()->pluck('full_name')->all())->toBe(['Mwangi Traders Ltd'])
        ->and(Matter::query()->count())->toBe(0);

    $names = collect($this->getJson('/api/v1/users')->json('data'))->pluck('name')->all();
    expect($names)->toBe([$lucy->name]);

    ($this->as)('test@example.com');
    expect(Client::query()->pluck('full_name')->all())->not->toContain('Mwangi Traders Ltd')
        ->and(collect($this->getJson('/api/v1/users?per_page=100')->json('data')))->toHaveCount(6);
});

it('seeds every matter type and every matter status', function () {
    ($this->as)('test@example.com');

    expect(Matter::query()->pluck('matter_type')->map->value->unique()->sort()->values()->all())
        ->toBe(collect(MatterType::cases())->map->value->sort()->values()->all())
        ->and(Matter::query()->pluck('status')->unique()->sort()->values()->all())->toBe(['closed', 'completed', 'open']);
});

it('seeds individual, corporate, withholding-agent and VAT-exempt clients with unique numbers', function () {
    ($this->as)('test@example.com');

    $clients = Client::query()->get();

    expect($clients)->toHaveCount(6)
        ->and($clients->pluck('client_number')->unique())->toHaveCount(6)
        ->and($clients->map->apiType()->unique()->sort()->values()->all())->toBe(['corporate', 'individual'])
        ->and($clients->where('is_withholding_agent', true))->not->toBeEmpty()
        ->and($clients->where('is_vat_exempt', true)->every(fn ($c) => $c->vat_exemption_reference !== null && $c->kra_pin !== null))->toBeTrue();
});

it('gives the firm profile placeholder wording and the second firm different settings', function () {
    ($this->as)('admin@example.com');
    $kimondo = $this->getJson('/api/v1/firm')->assertOk()->json('data');

    expect($kimondo['bill_terms'])->not->toBeEmpty()->and($kimondo['address_lines'])->toBe(['Reinsurance Plaza, 4th Floor', 'Taifa Road, Nairobi'])
        ->and($kimondo['defaults']['floor_protection_mode'])->toBe('warn');

    ($this->as)('mutua@example.com');
    $mutua = $this->getJson('/api/v1/firm')->json('data');

    expect($mutua['defaults'])->toBe(['require_second_reviewer' => true, 'floor_protection_mode' => 'block', 'reminder_lead_days' => [14, 7, 2]]);
});

it('serves the seeded data in the exact shapes of the frontend schemas', function () {
    ($this->as)('test@example.com');

    assertContract($this->getJson('/api/v1/clients?per_page=100'), 'clientListResponse');
    assertContract($this->getJson('/api/v1/matters?include=client&per_page=100'), 'matterListResponse');
    assertContract($this->getJson('/api/v1/firm'), 'firmResponse');
    assertContract($this->getJson('/api/v1/users?per_page=100'), 'userListResponse');

    $matter = Matter::query()->firstOrFail();
    assertContract($this->getJson("/api/v1/matters/{$matter->id}/billing-summary"), 'billingSummaryResponse');
});

it('lets each associate list only their own three matters over the API', function () {
    ($this->as)('associate@example.com');
    expect($this->getJson('/api/v1/matters')->json('meta.total'))->toBe(3);

    ($this->as)('associate2@example.com');
    expect($this->getJson('/api/v1/matters')->json('meta.total'))->toBe(3);
});

it('seeds an estimate in every status, including a prospect\'s and a revised one', function () {
    ($this->as)('test@example.com');

    $estimates = Estimate::query()->get();
    expect($estimates->pluck('status')->map->value->unique()->sort()->values()->all())
        ->toBe(['accepted', 'converted', 'declined', 'draft', 'expired', 'sent', 'superseded'])
        ->and($estimates->whereNull('client_id')->whereNotNull('prospect')->count())->toBe(1)
        ->and($estimates->where('version', 2)->count())->toBe(1)
        ->and($estimates->where('status', 'declined')->first()->decline_reason)->not->toBeEmpty()
        ->and($estimates->pluck('number')->unique()->count())->toBe($estimates->count() - 1);

    $response = $this->getJson('/api/v1/estimates?per_page=100')->assertOk();
    assertContract($response, 'estimateListResponse');
    expect($response->json('meta.total'))->toBe($estimates->count());
});

it('seeds an engagement letter in each status and a Rule 22 election to act on', function () {
    ($this->as)('test@example.com');

    expect(EngagementLetter::query()->pluck('status')->map->value->sort()->values()->all())->toBe(['draft', 'issued', 'signed']);

    $matters = collect($this->getJson('/api/v1/matters?per_page=100')->json('data'));
    expect($matters->pluck('engagement_letter_status')->unique()->sort()->values()->all())->toBe(['draft', 'issued', 'none', 'signed'])
        ->and($matters->where('schedule5_election_required', true)->pluck('file_reference')->all())->toBe(['PROB/2026/006']);

    $sale = Matter::query()->where('reference', 'CONV/2026/014')->firstOrFail();
    $letters = $this->getJson("/api/v1/matters/{$sale->id}/engagement-letters")->assertOk();
    assertContract($letters, 'engagementLettersResponse');
});

it('lets an associate see only the estimates they wrote or on their own matters', function () {
    $amina = ($this->as)('associate@example.com');

    $rows = collect($this->getJson('/api/v1/estimates?per_page=100')->json('data'));
    expect($rows)->not->toBeEmpty();

    foreach ($rows as $row) {
        $estimate = Estimate::query()->findOrFail($row['id']);
        $own = $estimate->created_by === $amina->id || ($estimate->matter?->responsible_advocate_id === $amina->id);
        expect($own)->toBeTrue($row['number']);
    }

    expect($rows->count())->toBeLessThan(Estimate::query()->count());
});

it('seeds bills in every state, with a taxation case decided and one open, payments, a void, a write-off and an interest claim', function () {
    ($this->as)('test@example.com');

    $statuses = Bill::query()->pluck('status')->map(fn ($s) => $s->value)->unique()->sort()->values()->all();
    expect($statuses)->toBe(['agreed', 'disputed', 'draft', 'issued', 'reviewed', 'superseded', 'taxed']);

    $cases = $this->getJson('/api/v1/taxations')->assertOk()->tap(fn ($r) => assertContract($r, 'taxationListResponse'))->json('data');
    expect(array_column($cases, 'status'))->toContain('open', 'decided')
        ->and(collect($cases)->flatMap(fn ($c) => $c['vouchers'])->count())->toBe(1)
        ->and(collect($cases)->flatMap(fn ($c) => $c['objections'])->count())->toBe(2)
        ->and(collect($cases)->flatMap(fn ($c) => $c['certificates'])->count())->toBe(1);

    expect(Payment::query()->whereNotNull('voided_at')->count())->toBe(1)
        ->and(WriteOff::query()->count())->toBeGreaterThanOrEqual(1)
        ->and(Bill::query()->whereNotNull('interest_claimed_on')->count())->toBe(1)
        ->and(Bill::query()->where('agreement_basis', 'deemed')->count())->toBeGreaterThanOrEqual(1);

    $this->getJson('/api/v1/bills?per_page=100')->assertOk()->tap(fn ($r) => assertContract($r, 'billListResponse'));
    $this->getJson('/api/v1/payments')->assertOk()->tap(fn ($r) => assertContract($r, 'paymentListResponse'));
    expect($this->getJson('/api/v1/bills?filter[outstanding]=true')->json('meta.total'))->toBeGreaterThan(0);
});

it('scopes the demo bills and payments to an associate\'s own matters', function () {
    $all = ($this->as)('test@example.com');
    $total = $this->getJson('/api/v1/bills?per_page=100')->json('meta.total');

    ($this->as)('associate@example.com');
    $mine = $this->getJson('/api/v1/bills?per_page=100')->json('meta.total');
    expect($mine)->toBeLessThan($total);
});