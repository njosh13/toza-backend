<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Models\Client;
use App\Models\Matter;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Database\Seeders\DemoSeeder;
use App\Enums\MatterType;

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
    expect(Matter::query()->visibleTo($amina)->pluck('title')->all())->toHaveCount(1)
        ->and(Matter::query()->visibleTo($amina)->first()->responsible_advocate_id)->toBe($amina->id);

    $zawadi = ($this->as)('associate2@example.com');
    expect(Matter::query()->visibleTo($zawadi)->count())->toBe(1);

    $partner = ($this->as)('test@example.com');
    expect(Matter::query()->visibleTo($partner)->count())->toBe(3);

    expect(Matter::query()->visibleTo($amina)->pluck('title')->all())->toHaveCount(3)
    ->and(Matter::query()->visibleTo($amina)->pluck('responsible_advocate_id')->unique()->all())->toBe([$amina->id]);
    expect(Matter::query()->visibleTo($zawadi)->count())->toBe(3);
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