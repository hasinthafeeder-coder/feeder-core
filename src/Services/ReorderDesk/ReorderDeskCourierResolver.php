<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Services\Order\OrderCourierLookupService;
use Illuminate\Validation\ValidationException;

/**
 * Resolves a bookable courier selection for Manufacturer Reorder Desk orders.
 *
 * Eligibility follows OrderCourierLookupService: active courier, active supplier
 * courier account, and active market pricing. Couriers are not reseller-owned.
 *
 * Historical courier/service/city values are reused only when they remain
 * eligible for the destination. Otherwise a unique remaining candidate is
 * accepted. Multiple remaining candidates fail closed.
 */
class ReorderDeskCourierResolver
{
    public function __construct(
        private readonly OrderCourierLookupService $courierLookupService,
    ) {}

    /**
     * @return array{
     *     draft_courier_id: int,
     *     draft_courier_service_id: int,
     *     draft_courier_city_id: int,
     *     district_name: string,
     *     city_name: string
     * }
     */
    public function resolve(
        int $supplierId,
        int $marketId,
        ?string $districtName,
        ?string $cityName,
        ?Order $original = null,
    ): array {
        $districtName = $districtName !== null ? trim($districtName) : '';
        $cityName = $cityName !== null ? trim($cityName) : '';

        if ($districtName === '' || $cityName === '') {
            throw ValidationException::withMessages([
                'city_name' => ['A district and city that match an eligible courier city are required before booking.'],
            ]);
        }

        $preferred = $this->historicalSelection($original);
        $candidates = [];

        foreach ($this->courierLookupService->eligibleCouriersForSupplierMarket($supplierId, $marketId) as $courier) {
            $candidate = $this->candidateForCourier(
                courierId: (int) $courier['id'],
                districtName: $districtName,
                cityName: $cityName,
                preferred: $preferred,
            );

            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        if ($candidates === []) {
            throw ValidationException::withMessages([
                'courier_id' => ['No eligible courier can service this destination for the assigned supplier and market. The order was not created.'],
            ]);
        }

        if ($preferred !== null) {
            foreach ($candidates as $candidate) {
                if ($candidate['draft_courier_id'] === $preferred['courier_id']) {
                    return $candidate;
                }
            }
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        throw ValidationException::withMessages([
            'courier_id' => ['More than one eligible courier can service this destination, and no unique historical courier could be reused. The order was not created.'],
        ]);
    }

    /**
     * @return array{courier_id: int, service_id: int|null, city_id: int|null}|null
     */
    private function historicalSelection(?Order $original): ?array
    {
        if ($original === null) {
            return null;
        }

        $original->loadMissing('shipment');

        if ($original->shipment !== null) {
            return [
                'courier_id' => (int) $original->shipment->courier_id,
                'service_id' => $original->shipment->courier_service_id !== null
                    ? (int) $original->shipment->courier_service_id
                    : null,
                'city_id' => $original->shipment->courier_city_id !== null
                    ? (int) $original->shipment->courier_city_id
                    : null,
            ];
        }

        if ($original->draft_courier_id === null) {
            return null;
        }

        return [
            'courier_id' => (int) $original->draft_courier_id,
            'service_id' => $original->draft_courier_service_id !== null
                ? (int) $original->draft_courier_service_id
                : null,
            'city_id' => $original->draft_courier_city_id !== null
                ? (int) $original->draft_courier_city_id
                : null,
        ];
    }

    /**
     * @param  array{courier_id: int, service_id: int|null, city_id: int|null}|null  $preferred
     * @return array{
     *     draft_courier_id: int,
     *     draft_courier_service_id: int,
     *     draft_courier_city_id: int,
     *     district_name: string,
     *     city_name: string
     * }|null
     */
    private function candidateForCourier(
        int $courierId,
        string $districtName,
        string $cityName,
        ?array $preferred,
    ): ?array {
        $service = $this->resolveService($courierId, $preferred);

        if ($service === null) {
            return null;
        }

        $city = $this->resolveCity($courierId, $districtName, $cityName, $preferred);

        if ($city === null) {
            return null;
        }

        return [
            'draft_courier_id' => $courierId,
            'draft_courier_service_id' => (int) $service->id,
            'draft_courier_city_id' => (int) $city->id,
            'district_name' => (string) $city->district_name,
            'city_name' => (string) ($city->city_name ?: $city->name),
        ];
    }

    /**
     * @param  array{courier_id: int, service_id: int|null, city_id: int|null}|null  $preferred
     */
    private function resolveService(int $courierId, ?array $preferred): ?CourierService
    {
        if (
            $preferred !== null
            && $preferred['courier_id'] === $courierId
            && $preferred['service_id'] !== null
        ) {
            $preferredService = CourierService::query()
                ->where('courier_id', $courierId)
                ->active()
                ->find($preferred['service_id']);

            if ($preferredService !== null) {
                return $preferredService;
            }
        }

        return $this->courierLookupService->firstActiveServiceForCourier($courierId);
    }

    /**
     * @param  array{courier_id: int, service_id: int|null, city_id: int|null}|null  $preferred
     */
    private function resolveCity(
        int $courierId,
        string $districtName,
        string $cityName,
        ?array $preferred,
    ): ?CourierCity {
        if (
            $preferred !== null
            && $preferred['courier_id'] === $courierId
            && $preferred['city_id'] !== null
        ) {
            $preferredCity = CourierCity::query()
                ->where('courier_id', $courierId)
                ->active()
                ->find($preferred['city_id']);

            if (
                $preferredCity !== null
                && strcasecmp((string) $preferredCity->district_name, $districtName) === 0
                && strcasecmp((string) ($preferredCity->city_name ?: $preferredCity->name), $cityName) === 0
            ) {
                return $preferredCity;
            }
        }

        return $this->courierLookupService->findCityForCourierDistrictAndName(
            $courierId,
            $districtName,
            $cityName,
        );
    }
}
