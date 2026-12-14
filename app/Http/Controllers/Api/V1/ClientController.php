<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Changes;
use App\Domain\Audit\Tracked;
use App\Domain\Reporting\ClientStatement;
use App\Domain\Reporting\Period;
use App\Http\Api\ApiResponse;
use App\Http\Api\InvalidStateException;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveClientRequest;
use App\Http\Resources\Api\ClientResource;
use App\Models\Client;
use App\Models\Estimate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Clients are visible to every role (api-contract section 2). */
final class ClientController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** GET /clients */
    public function index(Request $request): JsonResponse
    {
        $query = Client::query();

        // `corporate` covers companies and government bodies in storage.
        $filter = $request->query('filter');
        $types = is_array($filter) && is_string($filter['type'] ?? null) ? array_filter(explode(',', $filter['type'])) : [];
        if ($types !== []) {
            $stored = array_map(fn (string $t) => $t === 'individual' ? ['individual'] : ($t === 'corporate' ? ['company', 'government'] : []), $types);
            $query->whereIn('client_type', array_merge(...$stored) ?: ['__none__']);
        }

        $spec = new ListSpec(
            sortable: ['created_at' => 'created_at', 'updated_at' => 'updated_at', 'name' => 'full_name', 'client_number' => 'client_number'],
            defaultSort: '-created_at',
            searchable: ['full_name', 'client_number', 'email', 'phone', 'kra_pin'],
        );

        return ApiResponse::paginated(ListQuery::paginate($query, $request, $spec), ClientResource::class);
    }

    /** POST /clients */
    public function store(SaveClientRequest $request): JsonResponse
    {
        $client = DB::transaction(function () use ($request): Client {
            $client = Client::create($request->columns());
            $this->audit->record('client.created', $client, Changes::created(Tracked::client($client), Tracked::CLIENT));

            return $client;
        });

        return ApiResponse::item(new ClientResource($client->refresh()), 201);
    }

    /** GET /clients/{client} */
    public function show(string $client): JsonResponse
    {
        return ApiResponse::item(new ClientResource(Visible::open(Client::class, $client)));
    }

    /** GET /clients/{client}/statement?from&to: the firm-wide ledger, so not for an associate (answer order 404, 403, 422) */
    public function statement(Request $request, ClientStatement $statement, string $client): JsonResponse
    {
        $record = Visible::open(Client::class, $client);

        Gate::authorize(Action::DataFirm->value);

        return response()->json(['data' => $statement->build($record, Period::from($request))]);
    }

    /** PATCH|PUT /clients/{client} */
    public function update(SaveClientRequest $request, string $client): JsonResponse
    {
        $record = Visible::open(Client::class, $client);

        DB::transaction(function () use ($record, $request): void {
            $before = Tracked::client($record);
            $record->update($request->columns());
            $this->audit->record('client.updated', $record, Changes::diff($before, Tracked::client($record), Tracked::CLIENT));
        });

        return ApiResponse::item(new ClientResource($record->refresh()));
    }

    /** DELETE /clients/{client}: a client with matters or estimates is kept (409). */
    public function destroy(string $client): JsonResponse
    {
        $record = Visible::open(Client::class, $client);

        if ($record->matters()->exists()) {
            throw new InvalidStateException('This client has matters and cannot be deleted.', 'has_matters');
        }

        if (Estimate::query()->where('client_id', $record->id)->exists()) {
            throw new InvalidStateException('This client has estimates and cannot be deleted.', 'has_estimates');
        }

        DB::transaction(function () use ($record): void {
            $this->audit->record('client.deleted', $record);
            $record->delete();
        });

        return ApiResponse::noContent();
    }
}