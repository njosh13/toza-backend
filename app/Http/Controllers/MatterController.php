<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CourtLevel;
use App\Http\Requests\MatterRequest;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Matter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class MatterController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Matter::class);

        $search = trim((string) $request->query('q', ''));

        return Inertia::render('matters/index', [
            'matters' => Matter::query()
                ->with('client:id,full_name')
                ->when($search !== '', fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($search).'%']))
                ->orderByDesc('created_at')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (Matter $m) => [
                    'id' => $m->id, 'title' => $m->title, 'reference' => $m->reference, 'court_level' => $m->court_level->value,
                    'court_level_label' => $m->court_level->label(), 'status' => $m->status, 'client' => $m->client->full_name,
                    'value_cents' => $m->value_cents,
                ]),
            'filters' => ['q' => $search],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Matter::class);

        return Inertia::render('matters/create', [
            'clients' => Client::query()->orderBy('full_name')->get(['id', 'full_name']),
            'courtLevels' => self::courtLevels(),
        ]);
    }

    public function store(MatterRequest $request): RedirectResponse
    {
        Gate::authorize('create', Matter::class);

        $matter = Matter::create($request->matterAttributes());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Matter opened.')]);

        return to_route('matters.show', $matter);
    }

    public function show(Matter $matter): Response
    {
        Gate::authorize('view', $matter);

        $matter->load(['client']);

        return Inertia::render('matters/show', [
            'matter' => [
                'id' => $matter->id, 'title' => $matter->title, 'reference' => $matter->reference,
                'court_level' => $matter->court_level->value, 'court_level_label' => $matter->court_level->label(),
                'schedule' => $matter->court_level->schedule(), 'cause_number' => $matter->cause_number,
                'description' => $matter->description, 'value_cents' => $matter->value_cents, 'status' => $matter->status,
                'opened_on' => $matter->opened_on?->toDateString(),
                'client' => $matter->client->only(['id', 'full_name', 'kra_pin', 'is_withholding_agent', 'is_vat_exempt']),
            ],
            'bills' => $matter->bills()->latest()->get()->map(fn (Bill $b) => [
                'id' => $b->id, 'number' => $b->number, 'status' => $b->status->value, 'version' => $b->version,
                'total_cents' => $b->total_cents, 'issued_on' => $b->issued_on?->toDateString(),
            ]),
            'courtLevels' => self::courtLevels(),
            'can' => ['update' => Gate::allows('update', $matter)],
        ]);
    }

    public function edit(Matter $matter): Response
    {
        Gate::authorize('update', $matter);

        return Inertia::render('matters/edit', [
            'matter' => [
                ...$matter->only(['id', 'client_id', 'title', 'reference', 'cause_number', 'description', 'status']),
                'court_level' => $matter->court_level->value,
                'value' => $matter->value_cents === null ? null : $matter->value_cents / 100,
                'opened_on' => $matter->opened_on?->toDateString(),
            ],
            'clients' => Client::query()->orderBy('full_name')->get(['id', 'full_name']),
            'courtLevels' => self::courtLevels(),
        ]);
    }

    public function update(MatterRequest $request, Matter $matter): RedirectResponse
    {
        Gate::authorize('update', $matter);

        $matter->update($request->matterAttributes());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Matter updated.')]);

        return to_route('matters.show', $matter);
    }

    /** @return list<array{value:string, label:string, schedule:int|null}> */
    public static function courtLevels(): array
    {
        return array_map(fn (CourtLevel $c) => ['value' => $c->value, 'label' => $c->label(), 'schedule' => $c->schedule()], CourtLevel::cases());
    }
}