<?php

namespace Feeder\Core\Contracts\Courier;

use Feeder\Core\Models\Courier;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\Tracking\CourierTrackingResult;

interface CourierTrackingAdapter
{
    /**
     * Retrieve normalized live tracking information for a dispatched shipment.
     */
    public function track(Shipment $shipment, Courier $courier): CourierTrackingResult;
}
