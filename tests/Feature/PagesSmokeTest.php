<?php

declare(strict_types=1);

use App\Domain\Aro\Models\AroVersion;
use App\Enums\FirmRole;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => seedPublishedAro());

it('renders every advocate-facing page for a firm owner', function () {
    $firm = Firm::factory()->create();
    actingAsMemberOf($firm, FirmRole::Admin);
    $client = Client::factory()->create(['firm_id' => $firm->id]);
    $matter = Matter::factory()->highCourt()->create(['firm_id' => $firm->id, 'client_id' => $client->id]);
    Bill::factory()->create(['matter_id' => $matter->id]);
    $version = AroVersion::firstOrFail();

    $pages = [
        route('dashboard') => 'dashboard',
        route('calculator.index') => 'calculator/index',
        route('clients.index') => 'clients/index',
        route('clients.create') => 'clients/create',
        route('clients.edit', $client) => 'clients/edit',
        route('matters.index') => 'matters/index',
        route('matters.create') => 'matters/create',
        route('matters.show', $matter) => 'matters/show',
        route('matters.edit', $matter) => 'matters/edit',
        route('firm.edit') => 'settings/firm',
        route('firms.create') => 'firms/create',
        route('admin.aro.index') => 'admin/aro/index',
        route('admin.aro.show', $version) => 'admin/aro/show',
    ];

    foreach ($pages as $url => $component) {
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
    }
});

it('gives the matter page its bills and permissions', function () {
    $firm = Firm::factory()->create();
    actingAsMemberOf($firm);
    $matter = Matter::factory()->create(['firm_id' => $firm->id]);
    Bill::factory()->create(['matter_id' => $matter->id]);

    $this->get(route('matters.show', $matter))->assertInertia(fn (Assert $page) => $page
        ->component('matters/show')
        ->where('can.update', true)
        ->has('bills', 1));
});