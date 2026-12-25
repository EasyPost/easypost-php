<?php

namespace EasyPost\Test;

use EasyPost\Rate;
use EasyPost\Util\Util;
use PHPUnit\Framework\TestCase;

class UtilTest extends TestCase
{
    /**
     * Test converting an EasyPost object to an array.
     */
    public function testConvertEasyPostObjectToArray(): void
    {
        $object = Util::convertEasyPostObjectToArray(Fixture::caAddress1());

        $this->assertEquals('Jack Sparrow', $object['name']);
    }

    /**
     * Test that `getLowestSmartRate` applies the delivery accuracy regardless of its casing.
     */
    public function testGetLowestSmartRateDeliveryAccuracyCasing(): void
    {
        $smartRates = [
            Rate::constructFrom(null, [
                'service' => 'Slow',
                'rate' => 5.00,
                'time_in_transit' => ['percentile_90' => 7],
            ], Rate::class),
            Rate::constructFrom(null, [
                'service' => 'Fast',
                'rate' => 10.00,
                'time_in_transit' => ['percentile_90' => 2],
            ], Rate::class),
        ];

        foreach (['percentile_90', 'PERCENTILE_90'] as $deliveryAccuracy) {
            $lowestSmartRate = Util::getLowestSmartRate($smartRates, 3, $deliveryAccuracy);

            $this->assertEquals('Fast', $lowestSmartRate['service'], $deliveryAccuracy);
        }
    }
}
