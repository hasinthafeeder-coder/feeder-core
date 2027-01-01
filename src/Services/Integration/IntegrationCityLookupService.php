<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\CourierCity;
use Illuminate\Validation\ValidationException;

/**
 * Read-only courier city lookup for Integration API consumers.
 *
 * Cities are global courier locations, not reseller catalog rows.
 * Callers must still authenticate with a grant.
 */
class IntegrationCityLookupService
{
    /**
     * @return array{query: string, matched: bool, city_name: string|null, district_name: string|null}
     */
    public function match(string $name): array
    {
        $query = trim($name);
        if ($query === '' || mb_strlen($query) > 120) {
            throw ValidationException::withMessages([
                'name' => ['City name is required and must be at most 120 characters.'],
            ]);
        }

        $normalized = mb_strtolower($query);

        $city = CourierCity::query()
            ->active()
            ->where(function ($builder) use ($normalized): void {
                $builder->whereRaw('LOWER(city_name) = ?', [$normalized])
                    ->orWhereRaw('LOWER(name) = ?', [$normalized]);
            })
            ->orderBy('id')
            ->first();

        if ($city === null) {
            return [
                'query' => $query,
                'matched' => false,
                'city_name' => null,
                'district_name' => null,
            ];
        }

        $canonical = trim((string) ($city->city_name ?: $city->name));

        return [
            'query' => $query,
            'matched' => $canonical !== '',
            'city_name' => $canonical !== '' ? $canonical : null,
            'district_name' => $city->district_name !== null && trim((string) $city->district_name) !== ''
                ? trim((string) $city->district_name)
                : null,
        ];
    }
}
