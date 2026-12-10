<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Enums\FirmRole;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\UserNotification;

/**
 * The contract's user (api-contract section 2). `role` is the user's role in
 * the current firm.
 *
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /**
     * The session user (login, /auth/me, PATCH /auth/me) also carries the
     * notification badge count; users in lists and team responses do not.
     */
    public static function session(User $user): self
    {
        $resource = new self($user);
        $resource->withUnreadCount = true;

        return $resource;
    }

    private bool $withUnreadCount = false;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        $data = [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $this->role($user),
            'avatar_url' => $user->avatar_url,
            'is_advocate' => (bool) $user->is_advocate,
            'active' => (bool) ($user->active ?? true),
            'last_login_at' => $user->last_login_at?->toIso8601ZuluString(),
            'created_at' => $user->created_at?->toIso8601ZuluString(),
            'updated_at' => $user->updated_at?->toIso8601ZuluString(),
        ];

        if ($this->withUnreadCount) {
            $data['unread_notifications_count'] = UserNotification::query()->where('user_id', $user->id)->whereNull('read_at')->count();
        }

        return $data;
    }

    private function role(User $user): ?string
    {
        $joined = $user->getAttribute('membership_role');

        if (is_string($joined)) {
            return FirmRole::tryFrom($joined)?->value;
        }

        $firm = app(CurrentFirm::class)->get();

        return $firm === null ? null : $user->roleIn($firm)?->value;
    }
}
