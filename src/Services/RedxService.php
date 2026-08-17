<?php

namespace Azmolla\FraudCheckerBdCourier\Services;

use Illuminate\Support\Facades\Http;
use Azmolla\FraudCheckerBdCourier\Helpers\CourierDataValidator;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;

/**
 * Class RedxService
 *
 * Handles API interactions with RedX courier to fetch delivery statistics
 * for a given customer phone number.
 *
 * @package Azmolla\FraudCheckerBdCourier\Services
 */
class RedxService implements CourierServiceInterface
{
    protected ?string $phone;
    protected ?string $password;
    protected ?string $token;

    public function __construct()
    {
        $this->phone = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.redx.phone');
        $this->password = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.redx.password');
        $this->token = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.redx.token');
    }


    public function getDeliveryStats(string $phoneNumber): array
    {
        CourierDataValidator::checkBdMobile($phoneNumber);

        $configured = CourierDataValidator::isConfigured([
            'fraud-checker-bd-courier.redx.phone',
            'fraud-checker-bd-courier.redx.password',
        ]) || !empty($this->token);

        if (!$configured) {
            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
                'status' => 'not_configured',
                'message' => 'RedX credentials not configured'
            ];
        }

        try {
            $headers = [];
            if (!empty($this->token)) {
                $headers['Authorization'] = 'Bearer ' . $this->token;
            }

            $response = Http::withHeaders($headers)
                ->timeout(10)
                ->get('https://openapi.redx.com.bd/v1.0.0-beta/parcels/customer-history', [
                    'phone' => $phoneNumber
                ]);

            if ($response->successful()) {
                $json = $response->json();
                $success = (int) ($json['data']['delivered'] ?? $json['delivered'] ?? 0);
                $cancel = (int) ($json['data']['returned'] ?? $json['returned'] ?? 0);
                $total = $success + $cancel;
                $ratio = $total > 0 ? round(($success / $total) * 100, 2) : 0;

                return [
                    'total' => $total,
                    'success' => $success,
                    'cancel' => $cancel,
                    'success_ratio' => $ratio,
                    'frauds' => [],
                ];
            }
        } catch (\Exception $e) {
            // Fall through
        }

        return [
            'total' => 0,
            'success' => 0,
            'cancel' => 0,
            'success_ratio' => 0,
            'frauds' => [],
        ];
    }
}
