<?php

namespace Feeder\Core\Tests\Unit\Support;

use Feeder\Core\Support\RegistrationMobileGatewayNumber;
use PHPUnit\Framework\TestCase;

class RegistrationMobileGatewayNumberTest extends TestCase
{
    public function test_maps_sri_lankan_mobile_without_leading_zero(): void
    {
        $this->assertSame(
            ['country_code' => '94', 'numbers' => '771234567'],
            RegistrationMobileGatewayNumber::fromNormalizedPhone('0771234567', 'LK')
        );
    }

    public function test_maps_malaysian_mobile_without_leading_zero(): void
    {
        $this->assertSame(
            ['country_code' => '60', 'numbers' => '123456789'],
            RegistrationMobileGatewayNumber::fromNormalizedPhone('0123456789', 'MY')
        );
    }
}
