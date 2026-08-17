<?php

namespace Azmolla\FraudCheckerBdCourier\Tests\Unit;

use Azmolla\FraudCheckerBdCourier\Tests\TestCase;
use Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierManager;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;
use Mockery;

class FraudCheckerBdCourierManagerTest extends TestCase
{
    public function test_manager_aggregates_successful_stats()
    {
        $phone = '01711111111';

        $steadfastMock = Mockery::mock(CourierServiceInterface::class);
        $steadfastMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 15,
            'cancel' => 0,
            'total' => 15,
            'success_ratio' => 100.0,
            'frauds' => [],
        ]);

        $pathaoMock = Mockery::mock(CourierServiceInterface::class);
        $pathaoMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 7,
            'cancel' => 0,
            'total' => 7,
            'success_ratio' => 100.0,
            'frauds' => [],
        ]);

        $manager = new FraudCheckerBdCourierManager($steadfastMock, $pathaoMock);
        $result = $manager->check($phone);

        $this->assertEquals(22, $result['aggregate']['total_success']);
        $this->assertEquals(0, $result['aggregate']['total_cancel']);
        $this->assertEquals(22, $result['aggregate']['total_deliveries']);
        $this->assertEquals(100.0, $result['aggregate']['success_ratio']);
        $this->assertEquals(0.0, $result['aggregate']['cancel_ratio']);
        $this->assertEquals('Safe Customer / Trusted', $result['aggregate']['risk_level']);

        $this->assertEquals(15, $result['steadfast']['total']);
        $this->assertEquals(15, $result['steadfast']['success']);
        $this->assertEquals(0, $result['steadfast']['cancel']);

        $this->assertEquals(7, $result['pathao']['total']);
        $this->assertEquals(7, $result['pathao']['success']);
        $this->assertEquals(0, $result['pathao']['cancel']);
    }

    public function test_manager_handles_exceptions_gracefully()
    {
        $phone = '01711111111';

        $steadfastMock = Mockery::mock(CourierServiceInterface::class);
        $steadfastMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andThrow(new \Exception('Steadfast API Timeout'));

        $manager = new FraudCheckerBdCourierManager($steadfastMock);
        $result = $manager->check($phone);

        $this->assertEquals(0, $result['aggregate']['total_success']);
        $this->assertEquals(0, $result['aggregate']['total_cancel']);
        $this->assertEquals(0, $result['aggregate']['total_deliveries']);
        $this->assertEquals('Service unavailable or failed to process', $result['steadfast']['error']);
        $this->assertEquals('Steadfast API Timeout', $result['steadfast']['message']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
