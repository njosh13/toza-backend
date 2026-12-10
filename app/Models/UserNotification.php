<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An in-app notification (api-contract section 13). Created only through App\Domain\Notifications\Notifier, which makes
 * `key` unique per user so nothing is sent twice. Never deleted by the UI.
 *
 * @property string $id
 * @property string $firm_id
 * @property int $user_id
 * @property string $key
 * @property string $type
 * @property string $title
 * @property string|null $body
 * @property string|null $link_kind
 * @property string|null $link_id
 * @property array<string, mixed>|null $data
 * @property Carbon|null $read_at
 * @property Carbon|null $emailed_at
 * @property Carbon $created_at
 */
final class UserNotification extends Model
{
    use BelongsToFirm, HasUuids;

    protected $table = 'user_notifications';

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }
}