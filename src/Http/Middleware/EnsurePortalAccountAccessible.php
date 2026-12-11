<?php

namespace Feeder\Core\Http\Middleware;

use Closure;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mid-session gate for portal users whose account or company is no longer active.
 *
 * Admin portal users (SUPER_ADMIN / Admin employees) may have null company_id.
 * Supplier / Reseller-style portals require an active company matching the portal.
 */
class EnsurePortalAccountAccessible
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $portalCode): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $user->loadMissing(['company.portal', 'role.portal']);

        $userStatus = $user->status instanceof UserStatus
            ? $user->status
            : UserStatus::tryFrom((string) $user->status);

        if ($userStatus !== UserStatus::ACTIVE) {
            return $this->reject($request, 'Your account has been suspended.');
        }

        $normalizedPortal = strtoupper(trim($portalCode));

        if ($normalizedPortal === PortalCode::ADMIN->value) {
            if (! $this->isAdminPortalUser($user)) {
                return $this->reject($request, 'Your account cannot access this portal.');
            }

            return $next($request);
        }

        $company = $user->company;

        if ($company === null) {
            return $this->reject($request, 'Your account is not linked to a company.');
        }

        $companyStatus = $company->status instanceof CompanyStatus
            ? $company->status
            : CompanyStatus::tryFrom((string) $company->status);

        if ($companyStatus !== CompanyStatus::ACTIVE) {
            return $this->reject($request, 'Your company has been suspended.');
        }

        $companyPortal = $company->portal?->code;
        $companyPortalValue = $companyPortal instanceof PortalCode
            ? $companyPortal->value
            : (string) $companyPortal;

        if ($companyPortalValue !== $normalizedPortal) {
            return $this->reject($request, 'You cannot access this portal.');
        }

        return $next($request);
    }

    protected function isAdminPortalUser(User $user): bool
    {
        $userType = $user->user_type instanceof UserType
            ? $user->user_type->value
            : (string) $user->user_type;

        if ($userType === UserType::SUPER_ADMIN->value) {
            return true;
        }

        $rolePortal = $user->role?->portal?->code;
        $rolePortalValue = $rolePortal instanceof PortalCode
            ? $rolePortal->value
            : (string) $rolePortal;

        return $rolePortalValue === PortalCode::ADMIN->value;
    }

    protected function reject(Request $request, string $message): Response
    {
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => $message,
            'identifier' => $message,
        ]);
    }
}
