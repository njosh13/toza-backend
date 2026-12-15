<?php

declare(strict_types=1);

use App\Models\User;
use App\Tenancy\CurrentFirm;
use Database\Seeders\DemoSeeder;

/*
 * Phase 10 invariants. These do not check one hand-worked figure; they check rules that must hold for every
 * row the demo data produces, and that the different endpoints agree with each other. When one fails, the
 * message names the bill, payment or case at fault.
 */

beforeEach(function () {
    seedAro();
    $this->seed(DemoSeeder::class);

    $partner = User::query()->where('email', 'test@example.com')->firstOrFail();
    app(CurrentFirm::class)->set($partner->resolveCurrentFirm());
    $this->actingAs($partner);

    $this->all = function (string $path): array {
        $response = $this->getJson($path.(str_contains($path, '?') ? '&' : '?').'per_page=100')->assertOk();
        expect($response->json('data'))->toBeArray();

        return $response->json('data');
    };
});

it('keeps every bill\'s money identities', function () {
    $bills = ($this->all)('/api/v1/bills');
    expect($bills)->not->toBeEmpty()->and(count($bills))->toBeLessThan(100);

    foreach ($bills as $b) {
        $label = ($b['number'] ?? 'draft').' '.$b['id'];

        expect($b['total'])->toBe($b['subtotal'] + $b['vat_amount'] + $b['disbursements_total'], "total of {$label}");

        if (in_array($b['status'], ['draft', 'reviewed'], true)) {
            expect($b['balance_due'])->toBeNull("balance of {$label}")->and($b['settlement_state'])->toBeNull();

            continue;
        }

        $payable = $b['allowed_total'] ?? $b['total'];
        $expectedBalance = $payable - $b['paid_total'] - $b['written_off_total'];

        expect($b['payable_total'])->toBe($payable, "payable of {$label}")
            ->and($b['balance_due'])->toBe($expectedBalance, "balance of {$label}")
            ->and($b['balance_due'])->toBeGreaterThanOrEqual(0, "negative balance on {$label}")
            ->and($b['paid_total'])->toBeGreaterThanOrEqual(0)
            ->and($b['written_off_total'])->toBeGreaterThanOrEqual(0);

        $settled = $b['paid_total'] + $b['written_off_total'];
        $expectedState = match (true) {
            $b['balance_due'] === 0 => $b['written_off_total'] > 0 ? 'written_off' : 'paid',
            $settled > 0 => 'part_paid',
            default => 'unpaid',
        };
        expect($b['settlement_state'])->toBe($expectedState, "settlement state of {$label}");
    }
});

it('gives every issued bill a number, and never repeats a number and version', function () {
    $bills = ($this->all)('/api/v1/bills');
    $seen = [];

    foreach ($bills as $b) {
        if (in_array($b['status'], ['draft', 'reviewed'], true)) {
            continue; // numbered at issue
        }
        expect($b['number'])->not->toBeNull("number of {$b['id']}");
        $key = $b['number'].'|'.($b['version'] ?? 1);
        expect($seen)->not->toHaveKey($key);
        $seen[$key] = true;
    }
});

it('makes a bill\'s paid total the sum of its payments that are not voided', function () {
    $bills = collect(($this->all)('/api/v1/bills'))->keyBy('id');
    $payments = ($this->all)('/api/v1/payments');
    expect($payments)->not->toBeEmpty();

    $sums = [];
    $numbers = [];
    foreach ($payments as $p) {
        expect($numbers)->not->toHaveKey($p['number']);
        $numbers[$p['number']] = true;

        if ($p['voided_at'] !== null) {
            expect($p['balance_after'])->toBeNull("balance_after on voided {$p['number']}");

            continue;
        }

        expect($p['amount'])->toBeGreaterThan(0);
        $sums[$p['bill_id']] = ($sums[$p['bill_id']] ?? 0) + $p['amount'];

        $bill = $bills[$p['bill_id']];
        expect($p['balance_after'])->toBeGreaterThanOrEqual(0)
            ->and($p['balance_after'])->toBeLessThanOrEqual($bill['payable_total'], "balance_after on {$p['number']}");
    }

    foreach ($bills as $id => $b) {
        expect($b['paid_total'] ?? 0)->toBe($sums[$id] ?? 0, "paid total of {$b['number']}");
    }
});

it('agrees on what is outstanding across the dashboard, the bill list and the ageing buckets', function () {
    $summary = $this->getJson('/api/v1/dashboard/summary')->assertOk()->json('data');
    $ageing = $this->getJson('/api/v1/dashboard/ageing')->assertOk()->json('data');
    $owing = collect(($this->all)('/api/v1/bills?filter[outstanding]=true'));

    expect($owing->sum('balance_due'))->toBe($summary['outstanding']['total'])
        ->and($owing->count())->toBe($summary['outstanding']['count'])
        ->and(array_sum(array_column($ageing, 'amount')))->toBe($summary['outstanding']['total'])
        ->and(array_sum(array_column($ageing, 'count')))->toBe($summary['outstanding']['count'])
        ->and($summary['deemed_agreed']['total'])->toBeLessThanOrEqual($summary['outstanding']['total']);

    foreach ($owing as $b) {
        expect($b['balance_due'])->toBeGreaterThan(0)->and($b['status'])->toBeIn(['issued', 'agreed', 'disputed', 'taxed']);
    }
});

it('keeps a taxation case consistent with its items and its bill', function () {
    $cases = ($this->all)('/api/v1/taxations');
    expect($cases)->not->toBeEmpty();

    foreach ($cases as $c) {
        $label = $c['bill']['number'] ?? $c['id'];

        $claimed = 0;
        $takenOff = 0;
        foreach ($c['items'] as $i => $item) {
            expect($item['number'])->toBe($i + 1, "item order in {$label}")
                ->and($item['allowed'])->toBe($item['claimed'] - $item['taxed_off'], "item allowed in {$label}")
                ->and($item['taxed_off'])->toBeGreaterThanOrEqual(0)
                ->and($item['taxed_off'])->toBeLessThanOrEqual($item['claimed']);
            $claimed += $item['claimed'];
            $takenOff += $item['taxed_off'];
        }

        // Case totals include VAT, so they are not the sum of the items (which are fees and disbursements only).
        expect($c['claimed_total'])->toBe($c['bill']['total'], "claimed total of {$label}")
            ->and($c['allowed_total'])->toBe($c['claimed_total'] - $c['taxed_off_total'], "allowed total of {$label}")
            ->and($c['allowed_total'])->toBeLessThanOrEqual($c['claimed_total']);

        if ($takenOff === 0) {
            expect($c['taxed_off_total'])->toBe(0, "nothing taken off {$label}");
        }

        $expectedShare = $claimed > 0 ? (int) round($takenOff * 10_000 / $claimed) : null;
        expect($c['disallowed_share'])->toBe($expectedShare, "share of {$label}");

        if ($c['status'] === 'decided') {
            $bill = $this->getJson('/api/v1/bills/'.$c['bill']['id'])->assertOk()->json('data');
            expect($bill['status'])->toBe('taxed', "bill status of {$label}")
                ->and($bill['allowed_total'])->toBe($c['allowed_total'], "bill allowed total of {$label}")
                ->and($bill['payable_total'])->toBe($c['allowed_total']);
        }
    }
});

it('reports the same work in progress on the dashboard and in the productivity report', function () {
    $wip = $this->getJson('/api/v1/dashboard/summary')->assertOk()->json('data.wip');
    $productivity = $this->getJson('/api/v1/reports/productivity')->assertOk()->json('data');

    expect($wip['total'])->toBeGreaterThanOrEqual(0)
        ->and($productivity['totals']['wip'])->toBe($wip['total']);
});

it('closes every client statement at the sum of what that client\'s bills still owe', function () {
    $clients = ($this->all)('/api/v1/clients');
    expect($clients)->not->toBeEmpty();
    // The statement carries issued, agreed, disputed and taxed bills; a superseded version is replaced by its revision.
    $bills = collect(($this->all)('/api/v1/bills'))->whereIn('status', ['issued', 'agreed', 'disputed', 'taxed']);

    foreach ($clients as $client) {
        $statement = $this->getJson("/api/v1/clients/{$client['id']}/statement")->assertOk()->json('data');
        $owed = $bills->where('client_id', $client['id'])->sum('balance_due');

        expect($statement['closing_balance'])->toBe($owed, "closing balance of {$client['id']}");
    }
});

it('shows no firm another firm\'s bills, payments or cases', function () {
    $mutua = User::query()->where('email', 'mutua@example.com')->firstOrFail();
    $mine = collect(($this->all)('/api/v1/bills'))->pluck('id');

    app(CurrentFirm::class)->set($mutua->resolveCurrentFirm());
    $this->actingAs($mutua);

    $theirs = collect(($this->all)('/api/v1/bills'))->pluck('id');
    expect($mine->intersect($theirs))->toBeEmpty()
        ->and(($this->all)('/api/v1/payments'))->toBe([])
        ->and(($this->all)('/api/v1/taxations'))->toBe([]);
});