<?php

namespace App\Providers;

use App\Auth\Action;
use App\Domain\Aro\Models\AroVersion;
use App\Models\User;
use App\Policies\AroVersionPolicy;
use App\Tenancy\CurrentFirm;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use App\Domain\Taxation\Scanning\ClamAvScanner;
use App\Domain\Taxation\Scanning\NullScanner;
use App\Domain\Taxation\Scanning\VoucherScanner;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentFirm::class);
        $this->app->bind(VoucherScanner::class, fn () => config('toza.vouchers.scanner') === 'clamav'
            ? new ClamAvScanner((string) config('toza.vouchers.clamav_address'))
            : new NullScanner);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->defineActionGates();

        Gate::policy(AroVersion::class, AroVersionPolicy::class);
    }

    /**
     * One Gate ability per contract action key ('bill.issue', 'team.manage'...),
     * answered from the role matrix for the user's role in the current firm.
     * A user with no role in the current firm holds none of them.
     */
    protected function defineActionGates(): void
    {
        foreach (Action::cases() as $action) {
            Gate::define($action->value, function (User $user) use ($action): bool {
                $firm = app(CurrentFirm::class)->get();
                $role = $firm === null ? null : $user->roleIn($firm);

                return $role?->allows($action) ?? false;
            });
        }
    }

    /**
     * Limiters for the /api/v1 routes: sign-in attempts per email + IP, and
     * the (CPU-heavy) fee calculation per user.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by(
            Str::lower((string) $request->input('email')).'|'.$request->ip(),
        ));

        RateLimiter::for('calculate', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()?->getAuthIdentifier() ?? $request->ip()),
        ));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}