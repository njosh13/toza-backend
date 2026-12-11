<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Enums\FirmRole;
use App\Models\Bill;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\Taxation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who hears about something (api-contract section 13, open question Q19): the matter's responsible advocate, else the
 * author of the bill or estimate, else every active partner. The actor is left out of event notifications. Only active
 * members of the firm are ever chosen.
 */
final class Recipients
{
    /** @return Collection<int, User> */
    public function forBill(Bill $bill, ?User $actor = null): Collection
    {
        return $this->resolve($bill->firm_id, $this->matter($bill->matter_id), $bill->created_by, $actor);
    }

    /** @return Collection<int, User> */
    public function forEstimate(Estimate $estimate, ?User $actor = null): Collection
    {
        return $this->resolve($estimate->firm_id, $this->matter($estimate->matter_id), $estimate->created_by, $actor);
    }

    /** @return Collection<int, User> */
    public function forTaxation(Taxation $taxation, ?User $actor = null): Collection
    {
        $createdBy = Bill::withoutGlobalScopes()->whereKey($taxation->bill_id)->value('created_by');

        return $this->resolve($taxation->firm_id, $this->matter($taxation->matter_id), $createdBy === null ? null : (int) $createdBy, $actor);
    }

    /** @return Collection<int, User> */
    public function forMatter(Matter $matter, ?User $actor = null): Collection
    {
        return $this->resolve($matter->firm_id, $matter, null, $actor);
    }

    /** @return Collection<int, User> */
    private function resolve(string $firmId, ?Matter $matter, ?int $authorId, ?User $actor): Collection
    {
        $users = collect();

        if ($matter?->responsible_advocate_id !== null) {
            $users = $this->members($firmId)->whereIn('users.id', [$matter->responsible_advocate_id])->get();
        }

        if ($users->isEmpty() && $authorId !== null) {
            $users = $this->members($firmId)->whereIn('users.id', [$authorId])->get();
        }

        if ($users->isEmpty()) {
            $users = $this->members($firmId)->where('firm_user.role', FirmRole::Partner->value)->get();
        }

        return $actor === null ? $users->values() : $users->reject(fn (User $u) => $u->is($actor))->values();
    }

    /** The matter without tenant scoping: the scheduler runs for every firm, whoever is signed in. */
    private function matter(?string $id): ?Matter
    {
        return $id === null ? null : Matter::withoutGlobalScopes()->find($id);
    }

    /** Active members of the firm, as a query on users. */
    private function members(string $firmId): Builder
    {
        return User::query()
            ->join('firm_user', 'firm_user.user_id', '=', 'users.id')
            ->where('firm_user.firm_id', $firmId)
            ->where('users.active', true)
            ->select('users.*');
    }
}