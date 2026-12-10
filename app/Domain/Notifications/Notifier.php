<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Mail\NotificationMail;
use App\Models\Firm;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Creates in-app notifications (api-contract section 13). In-app notifications are always created; an email is queued
 * only when the user switched email reminders on AND that type is on. `key` is unique per user, so a repeated or
 * missed-and-caught-up run never notifies twice.
 */
final class Notifier
{
    /**
     * @param  iterable<User>  $users
     * @param  array{kind: string, id: string}|null  $link  kind is bill, matter, estimate or taxation
     * @param  array<string, mixed>  $data
     * @return int how many notifications were created (a repeat of an existing key creates none)
     */
    public function notify(Firm $firm, iterable $users, NotificationType $type, string $key, string $title, ?string $body = null, ?array $link = null, array $data = []): int
    {
        $created = 0;
        $seen = [];

        foreach ($users as $user) {
            if (isset($seen[$user->id])) {
                continue;
            }

            $seen[$user->id] = true;
            $id = (string) Str::uuid();

            $inserted = DB::table('user_notifications')->insertOrIgnore([
                'id' => $id,
                'firm_id' => $firm->id,
                'user_id' => $user->id,
                'key' => $key,
                'type' => $type->value,
                'title' => $title,
                'body' => $body,
                'link_kind' => $link['kind'] ?? null,
                'link_id' => $link['id'] ?? null,
                'data' => $data === [] ? null : json_encode($data),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                continue;
            }

            $created++;
            $this->email($firm, $user, $type, $id, $title, $body, $link);
        }

        return $created;
    }

    /** Whether this user wants email for this type: opted in, and the type is not switched off. */
    public function wantsEmail(User $user, NotificationType $type): bool
    {
        return (bool) $user->email_reminders_enabled && (($user->notification_types ?? [])[$type->value] ?? true) === true;
    }

    /** @param  array{kind: string, id: string}|null  $link */
    private function email(Firm $firm, User $user, NotificationType $type, string $id, string $title, ?string $body, ?array $link): void
    {
        if (! $this->wantsEmail($user, $type)) {
            return;
        }

        Mail::to($user->email)->queue(new NotificationMail($firm->name, $title, $body, $this->url($link)));

        DB::table('user_notifications')->where('id', $id)->update(['emailed_at' => now()]);
    }

    /** @param  array{kind: string, id: string}|null  $link */
    private function url(?array $link): ?string
    {
        if ($link === null) {
            return null;
        }

        $base = rtrim((string) (config('toza.frontend_url') ?? ''), '/');

        return $base === '' ? null : "{$base}/{$link['kind']}s/{$link['id']}";
    }
}