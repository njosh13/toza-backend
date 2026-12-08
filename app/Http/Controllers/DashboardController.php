<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Matter;
use Inertia\Inertia;
use Inertia\Response;

/** The Inertia shell's overview. The contract's dashboard endpoints (Phase 9) are the real one. */
final class DashboardController extends Controller
{
    public function __invoke(): Response
    {
        $payable = Bill::query()->whereIn('status', Bill::PAYABLE_STATUSES);

        return Inertia::render('dashboard', [
            'stats' => [
                'clients' => Client::query()->count(),
                'open_matters' => Matter::query()->where('status', 'open')->count(),
                'billed_cents' => (int) (clone $payable)->sum('total_cents'),
                'outstanding_cents' => (int) (clone $payable)->get()->sum(fn (Bill $b) => max(0, $b->balanceDue() ?? 0)),
            ],
        ]);
    }
}