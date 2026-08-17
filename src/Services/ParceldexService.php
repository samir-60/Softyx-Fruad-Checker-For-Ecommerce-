<?php

namespace Azmolla\FraudCheckerBdCourier\Services;

use Illuminate\Support\Facades\Http;
use Azmolla\FraudCheckerBdCourier\Helpers\CourierDataValidator;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;

/**
 * Class ParceldexService
 *
 * Handles API interactions with Parceldex courier to fetch delivery statistics
 * for a given customer phone number.
 *
 * @package Azmolla\FraudCheckerBdCourier\Services
 */
class ParceldexService implements CourierServiceInterface
{
    protected ?string $user;
    protected ?string $password;
    protected ?string $apiKey;

    public function __construct()
    {
        $this->user = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.parceldex.user');
        $this->password = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.parceldex.password');
        $this->apiKey = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.parceldex.api_key');
    }


    public function getDeliveryStats(string $phoneNumber): array
    {
        CourierDataValidator::checkBdMobile($phoneNumber);

        $configured = CourierDataValidator::isConfigured([
            'fraud-checker-bd-courier.parceldex.user',
            'fraud-checker-bd-courier.parceldex.password',
        ]) || !empty($this->apiKey);

        if (!$configured) {
            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
                'status' => 'not_configured',
                'message' => 'Parceldex credentials not configured'
            ];
        }

        try {
            $headers = [];
            if (!empty($this->apiKey)) {
                $headers['Authorization'] = 'Bearer ' . $this->apiKey;
            }

            $response = Http::withHeaders($headers)
                ->timeout(10)
                ->get('https://api.parceldex.com/api/v1/fraud-check', [
                    'phone' => $phoneNumber
                ]);

            if ($response->successful()) {
                $json = $response->json();
                $success = (int) ($json['delivered'] ?? $json['data']['delivered'] ?? 0);
                $cancel = (int) ($json['returned'] ?? $json['data']['returned'] ?? 0);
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
