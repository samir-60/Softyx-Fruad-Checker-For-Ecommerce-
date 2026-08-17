<?php

namespace Azmolla\FraudCheckerBdCourier\Services;

use Illuminate\Support\Facades\Http;
use Azmolla\FraudCheckerBdCourier\Helpers\CourierDataValidator;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;

/**
 * Class PaperflyService
 *
 * Handles API interactions with Paperfly courier to fetch delivery statistics
 * for a given customer phone number.
 *
 * @package Azmolla\FraudCheckerBdCourier\Services
 */
class PaperflyService implements CourierServiceInterface
{
    protected ?string $user;
    protected ?string $password;
    protected ?string $apiKey;

    public function __construct()
    {
        $this->user = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.paperfly.user');
        $this->password = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.paperfly.password');
        $this->apiKey = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.paperfly.api_key');
    }


    public function getDeliveryStats(string $phoneNumber): array
    {
        CourierDataValidator::checkBdMobile($phoneNumber);

        $configured = CourierDataValidator::isConfigured([
            'fraud-checker-bd-courier.paperfly.user',
            'fraud-checker-bd-courier.paperfly.password',
        ]) || !empty($this->apiKey);

        if (!$configured) {
            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
                'status' => 'not_configured',
                'message' => 'Paperfly credentials not configured'
            ];
        }

        try {
            $authHeader = base64_encode(($this->user ?? '') . ':' . ($this->password ?? ''));
            $response = Http::withHeaders([
                'Authorization' => 'Basic ' . $authHeader,
                'paperfly-key' => $this->apiKey ?? '',
            ])
                ->timeout(10)
                ->get('https://api.paperfly.com.bd/wings/api/v1/customer-check', [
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
