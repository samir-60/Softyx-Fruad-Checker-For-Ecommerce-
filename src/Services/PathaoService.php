<?php

namespace Azmolla\FraudCheckerBdCourier\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Azmolla\FraudCheckerBdCourier\Helpers\CourierDataValidator;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;

/**
 * Class PathaoService
 *
 * Handles API interactions with Pathao courier to fetch delivery statistics
 * for a given customer phone number.
 *
 * @package Azmolla\FraudCheckerBdCourier\Services
 */
class PathaoService implements CourierServiceInterface
{
    protected ?string $clientId;
    protected ?string $clientSecret;
    protected ?string $username;
    protected ?string $password;

    public function __construct()
    {
        $this->clientId = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.pathao.client_id');
        $this->clientSecret = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.pathao.client_secret');
        $this->username = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.pathao.username');
        $this->password = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.pathao.password');
    }


    /**
     * Get customer delivery statistics based on their phone number.
     *
     * @param string $phoneNumber The customer phone number.
     * @return array
     */
    public function getDeliveryStats(string $phoneNumber): array
    {
        CourierDataValidator::checkBdMobile($phoneNumber);

        $configured = CourierDataValidator::isConfigured([
            'fraud-checker-bd-courier.pathao.username',
            'fraud-checker-bd-courier.pathao.password',
        ]);

        if (!$configured) {
            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
                'status' => 'not_configured',
                'message' => 'Pathao credentials not configured'
            ];
        }

        try {
            // Attempt to query Pathao Merchant API or Web Session
            $accessToken = $this->getAccessToken();

            if ($accessToken) {
                $response = Http::withToken($accessToken)
                    ->timeout(10)
                    ->get('https://api-hermes.pathao.com/aladdin/api/v1/user/search', [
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
            }
        } catch (\Exception $e) {
            // Fall through to fallback
        }

        return [
            'total' => 0,
            'success' => 0,
            'cancel' => 0,
            'success_ratio' => 0,
            'frauds' => [],
        ];
    }

    protected function getAccessToken(): ?string
    {
        if (empty($this->username) || empty($this->password)) {
            return null;
        }

        $cacheKey = 'pathao_access_token_' . md5($this->username);
        try {
            if (\Illuminate\Container\Container::getInstance()?->bound('cache')) {
                $cached = Cache::get($cacheKey);
                if ($cached) {
                    return $cached;
                }
            }
        } catch (\Throwable $e) {}

        try {
            $response = Http::asJson()->post('https://api-hermes.pathao.com/aladdin/api/v1/issue-token', [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'username' => $this->username,
                'password' => $this->password,
                'grant_type' => 'password',
            ]);

            if ($response->successful()) {
                $token = $response->json()['access_token'] ?? null;
                $expiresIn = (int) ($response->json()['expires_in'] ?? 3600);
                if ($token) {
                    try {
                        if (\Illuminate\Container\Container::getInstance()?->bound('cache')) {
                            Cache::put($cacheKey, $token, max(60, $expiresIn - 60));
                        }
                    } catch (\Throwable $e) {}
                    return $token;
                }
            }
        } catch (\Exception $e) {
            return null;
        }

        return null;
    }

}
