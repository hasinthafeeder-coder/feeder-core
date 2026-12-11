<?php

namespace Feeder\Core\Contracts\Sms;

use Feeder\Core\Services\Sms\SmsDispatchResult;

interface SmsGatewayInterface
{
    /**
     * @param  non-empty-string  $countryCode  Digits only (e.g. "94")
     * @param  non-empty-string  $nationalNumber  Local number without leading zero / country code
     * @param  non-empty-string  $message
     */
    public function send(string $countryCode, string $nationalNumber, string $message): SmsDispatchResult;
}
