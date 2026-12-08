<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Auth\Action;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Rule 3 in block mode, shared by estimate send and bill review (api-contract section 15). A `block` warning in the
 * saved answer stops the action, unless a partner gives a reason. Only the Rule 3 floor can be overridden:
 * Schedule 5 having no scale never can.
 */
final class FloorOverride
{
    /**
     * @param  array<string, mixed>  $snapshot  the saved calculation
     * @param  string  $subject  `estimate` or `bill`: the 422 key when a non-partner is stopped
     * @param  string  $doing  e.g. "send an estimate", for the message
     * @return array<string, string> floor_override_reason and floor_overridden_by_name, or nothing to store
     */
    public static function resolve(array $snapshot, User $user, ?string $reason, string $subject, string $doing): array
    {
        $blocks = array_values(array_filter($snapshot['warnings'] ?? [], fn (array $w) => $w['severity'] === 'block'));

        if ($blocks === []) {
            return [];
        }

        $notFloor = array_values(array_filter($blocks, fn (array $w) => $w['code'] !== 'below_minimum'));

        if ($notFloor !== []) {
            throw ValidationException::withMessages([$subject => [$notFloor[0]['message']]]);
        }

        if (! $user->can(Action::FloorOverride->value)) {
            throw ValidationException::withMessages([$subject => ["This {$subject} is below the scale minimum. A partner can override this with a reason."]]);
        }

        if ($reason === null || mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['override_reason' => ["Give a reason (at least 3 characters) to {$doing} below the scale minimum."]]);
        }

        return ['floor_override_reason' => trim($reason), 'floor_overridden_by_name' => $user->name];
    }
}