<?php

namespace Azmolla\FraudCheckerBdCourier\Tests\Unit;

use Azmolla\FraudCheckerBdCourier\Tests\TestCase;
use Azmolla\FraudCheckerBdCourier\Services\SteadfastService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class SteadfastServiceTest extends TestCase
{
    public function test_steadfast_successful_fetch()
    {
        Cache::flush();
        $phone = '01711111111';

        config([
            'fraud-checker-bd-courier.steadfast.user' => 'test_user_email@gmail.com',
            'fraud-checker-bd-courier.steadfast.password' => 'test_password',
        ]);

        Http::fake([
            'https://steadfast.com.bd/login' => Http::response(
                '<input type="hidden" name="_token" value="fake_csrf_123">',
                200,
                ['Set-Cookie' => 'steadfast_session=fake_cookie_123']
            ),

            "https://steadfast.com.bd/user/frauds/check/{$phone}" => Http::response([
                'total_delivered' => 5,
                'total_cancelled' => 2,
            ], 200),
        ]);

        $service = new SteadfastService();
        $result = $service->getDeliveryStats($phone);

        $this->assertEquals([
            'total_delivered' => 5,
            'total_cancelled' => 2,
            'success' => 5,
            'cancel' => 2,
            'total' => 7,
            'success_ratio' => 71.43,
            'frauds' => [],
            'raw_response' => [
                'total_delivered' => 5,
                'total_cancelled' => 2,
            ],
        ], $result);
    }
}
