<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Notifications\NotificationType;
use App\Http\Api\ApiResponse;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\NotificationResource;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The signed-in user's own notifications and email preferences (api-contract section 13). Open to every role: there is
 * no action key, and nobody can read another user's.
 */
final class NotificationController extends Controller
{
    /** GET /notifications: newest first; `filter[unread]=true`, `filter[type]=`. `meta.unread_count` ignores the filters. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $query = $this->own($user);

        $filter = $request->query('filter');
        if (is_array($filter) && in_array(strtolower((string) ($filter['unread'] ?? '')), ['1', 'true', 'yes', 'on'], true)) {
            $query->whereNull('read_at');
        }

        $spec = new ListSpec(
            sortable: ['created_at' => 'created_at'],
            defaultSort: '-created_at',
            filters: ['type' => 'type'],
        );

        return ApiResponse::paginated(ListQuery::paginate($query, $request, $spec), NotificationResource::class, ['unread_count' => $this->unread($user)]);
    }

    /** POST /notifications/{notification}/read: 404 when it is not yours. */
    public function read(Request $request, string $notification): JsonResponse
    {
        $user = $this->user($request);

        $record = Str::isUuid($notification) ? $this->own($user)->whereKey($notification)->first() : null;
        $record ?? abort(404, 'Not found.');

        if ($record->read_at === null) {
            $record->forceFill(['read_at' => now()])->save();
        }

        return ApiResponse::item(new NotificationResource($record));
    }

    /** POST /notifications/read-all */
    public function readAll(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $updated = $this->own($user)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $updated, 'unread_count' => 0]]);
    }

    /** GET /notification-preferences */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->preferencesOf($this->user($request))]);
    }

    /** PUT /notification-preferences: replaces `email_reminders_enabled` and merges `types`. */
    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $data = $request->validate([
            'email_reminders_enabled' => ['sometimes', 'boolean'],
            // An unknown type is a malformed request.
            'types' => ['sometimes', 'array', function (string $attribute, mixed $value, \Closure $fail): void {
                $unknown = array_diff(array_keys((array) $value), NotificationType::values());

                if ($unknown !== []) {
                    $fail('Unknown notification type: '.implode(', ', $unknown).'.');
                }
            }],
            'types.*' => ['boolean'],
        ]);

        if (array_key_exists('email_reminders_enabled', $data)) {
            $user->email_reminders_enabled = (bool) $data['email_reminders_enabled'];
        }

        if (isset($data['types'])) {
            $user->notification_types = [...($user->notification_types ?? []), ...array_map('boolval', $data['types'])];
        }

        $user->save();

        return response()->json(['data' => $this->preferencesOf($user)]);
    }

    /** @return array{email_reminders_enabled: bool, types: array<string, bool>} every type is listed; one that was never switched is on */
    private function preferencesOf(User $user): array
    {
        $stored = $user->notification_types ?? [];

        return [
            'email_reminders_enabled' => (bool) $user->email_reminders_enabled,
            'types' => collect(NotificationType::values())->mapWithKeys(fn (string $t) => [$t => (bool) ($stored[$t] ?? true)])->all(),
        ];
    }

    /** @return Builder<UserNotification> */
    private function own(User $user): Builder
    {
        return UserNotification::query()->where('user_notifications.user_id', $user->id);
    }

    private function unread(User $user): int
    {
        return $this->own($user)->whereNull('read_at')->count();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}