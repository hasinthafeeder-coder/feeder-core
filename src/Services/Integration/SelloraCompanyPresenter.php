<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\IntegrationGrant;

class SelloraCompanyPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(IntegrationGrant $grant): array
    {
        $grant->loadMissing(['company.portal', 'company.address', 'company.allowedMarkets.currency']);

        /** @var Company $company */
        $company = $grant->company;

        $status = $company->status instanceof CompanyStatus
            ? $company->status->value
            : (string) $company->status;

        $markets = $company->allowedMarkets->map(static function ($market) {
            return [
                'market_uuid' => $market->uuid,
                'code' => $market->code,
                'currency_code' => $market->currency?->iso_code,
            ];
        })->values()->all();

        return [
            'environment_namespace' => $grant->environment_namespace,
            'company_uuid' => $company->uuid,
            'external_business_id' => $grant->environment_namespace.':'.$company->uuid,
            'name' => $company->name,
            'status' => $status,
            'portal' => $company->portal?->code,
            'email' => $company->email,
            'phone' => $company->phone,
            'customer_care_phone' => $company->customer_care_phone,
            'address' => $company->address?->address,
            'markets' => $markets,
        ];
    }
}
