<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Http\Api\ApiResponse;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The audit trail (api-contract section 14). Read-only: no endpoint edits or deletes an entry.
 * Answers in order: 404 (a bill that is not visible), 403 (the unscoped log is for `audit.view`), 422.
 */
final class AuditLogController extends Controller
{
    /** The filters that scope the log to one record. Without one the log is firm-wide, and only `audit.view` may read it. */
    private const SCOPES = ['subject_id', 'bill_id', 'matter_id', 'client_id'];

    /** GET /audit-logs */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->scoped($request)) {
            Gate::authorize(Action::AuditView->value);
        }

        $spec = new ListSpec(
            sortable: ['created_at' => 'audit_logs.created_at'],
            defaultSort: '-created_at',
            searchable: ['audit_logs.subject_label', 'audit_logs.reason'],
            filters: [
                'subject_type' => 'audit_logs.subject_type', 'subject_id' => 'audit_logs.subject_id', 'bill_id' => 'audit_logs.bill_id',
                'matter_id' => 'audit_logs.matter_id', 'client_id' => 'audit_logs.client_id', 'actor_id' => 'audit_logs.actor_id',
                'action' => 'audit_logs.action',
            ],
            // ...and the client's name.
            extraSearch: fn (Builder $q, string $like) => $q->whereIn('audit_logs.client_id', fn ($sub) => $sub->from('clients')->selectRaw('CAST(id AS VARCHAR(36))')
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like])),
        );

        return ApiResponse::paginated(ListQuery::paginate(Visible::scopedList(AuditLog::class, $request, $user), $request, $spec), AuditLogResource::class);
    }

    /** GET /bills/{bill}/events: the bill's milestones, oldest first. 404 for a bill the user cannot see. */
    public function billEvents(Request $request, string $bill): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Bill::class, $bill, $user);

        $events = AuditLog::query()
            ->where('bill_id', $record->id)
            ->where('milestone', true)
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return ApiResponse::collection($events, AuditLogResource::class);
    }

    private function scoped(Request $request): bool
    {
        $filter = $request->query('filter');

        if (! is_array($filter)) {
            return false;
        }

        foreach (self::SCOPES as $key) {
            if (isset($filter[$key]) && is_scalar($filter[$key]) && $filter[$key] !== '') {
                return true;
            }
        }

        return false;
    }
}