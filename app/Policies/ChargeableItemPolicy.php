<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\Action;
use App\Domain\Billing\Models\ChargeableItem;
use App\Models\User;
use App\Policies\Concerns\ResolvesFirmRole;

final class ChargeableItemPolicy
{
    use ResolvesFirmRole;

    /** A line already on a bill is part of that bill and can no longer be edited. */
    public function update(User $user, ChargeableItem $item): bool
    {
        return $this->holds($user, Action::BillWrite) && ! $item->isBilled();
    }

    /** A line already on a bill can no longer be removed. */
    public function delete(User $user, ChargeableItem $item): bool
    {
        return $this->holds($user, Action::BillWrite) && ! $item->isBilled();
    }
}