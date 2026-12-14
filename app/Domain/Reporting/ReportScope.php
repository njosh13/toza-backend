<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Http\Api\Visible;
use App\Models\Bill;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\Taxation;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * What one user may count on the dashboard and in the reports (api-contract sections 2, 16, 17): the ownership scope,
 * plus `?advocate_id=` (or `filter[advocate_id]`) for roles that see everything. Every figure starts from one of these
 * builders, so "a partner filtered to X sees exactly what X sees" holds by construction.
 */
final class ReportScope
{
    public function __construct(public readonly Request $request, public readonly User $user) {}

    public static function from(Request $request): self
    {
        /** @var User $user */
        $user = $request->user();

        return new self($request, $user);
    }

    /** @return Builder<Bill> */
    public function bills(): Builder
    {
        return Visible::scopedList(Bill::class, $this->request, $this->user);
    }

    /** @return Builder<Estimate> */
    public function estimates(): Builder
    {
        return Visible::scopedList(Estimate::class, $this->request, $this->user);
    }

    /** @return Builder<Matter> */
    public function matters(): Builder
    {
        return Visible::scopedList(Matter::class, $this->request, $this->user);
    }

    /** @return Builder<Payment> */
    public function payments(): Builder
    {
        return Visible::scopedList(Payment::class, $this->request, $this->user);
    }

    /** @return Builder<Taxation> */
    public function taxations(): Builder
    {
        return Visible::scopedList(Taxation::class, $this->request, $this->user);
    }

    /** True when the user sees only their own work (an associate). */
    public function seesOnlyOwn(): bool
    {
        $firm = app(CurrentFirm::class)->get();

        return ($firm === null ? null : $this->user->roleIn($firm))?->seesOnlyOwnWork() ?? true;
    }

    /** The advocate whose own work this is, as the API names them (null = the whole firm). */
    public function advocatePublicId(): ?string
    {
        return $this->seesOnlyOwn() ? $this->user->public_id : Visible::advocateParameter($this->request);
    }

    public function ownWork(): bool
    {
        return $this->advocatePublicId() !== null;
    }
}