<?php

namespace Azmolla\FraudCheckerBdCourier\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Azmolla\FraudCheckerBdCourier\Helpers\CourierDataValidator;
use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;

/**
 * Class SteadfastService
 *
 * Handles API and web interactions with Steadfast courier to fetch delivery statistics
 * for a given customer phone number.
 *
 * @package Azmolla\FraudCheckerBdCourier\Services
 */
readonly class SteadfastService implements CourierServiceInterface
{
    /**
     * @var string The email address for Steadfast authentication.
     */
    protected string $email;

    /**
     * @var string The password for Steadfast authentication.
     */
    protected string $password;

    /**
     * @var string|null
     */
    protected ?string $apiKey;

    /**
     * @var string|null
     */
    protected ?string $secretKey;

    /**
     * SteadfastService constructor.
     */
    public function __construct()
    {
        $this->email = (string) (CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.user') ?? '');
        $this->password = (string) (CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.password') ?? '');
        $this->apiKey = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.api_key');
        $this->secretKey = CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.secret_key');
    }

    protected function getEmail(): string
    {
        return (string) (CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.user') ?: $this->email);
    }

    protected function getPassword(): string
    {
        return (string) (CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.password') ?: $this->password);
    }

    protected function getApiKey(): ?string
    {
        return CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.api_key') ?: $this->apiKey;
    }

    protected function getSecretKey(): ?string
    {
        return CourierDataValidator::getConfigOrEnv('fraud-checker-bd-courier.steadfast.secret_key') ?: $this->secretKey;
    }


    /**
     * File path helper for disk-persisted session storage.
     */
    protected function getSessionFilePath(): string
    {
        $dir = __DIR__ . '/../../storage';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir . '/steadfast_session_' . md5($this->getEmail()) . '.json';
    }

    /**
     * File path helper for disk-persisted query response cache.
     */
    protected function getPhoneCacheFilePath(string $phoneNumber): string
    {
        $dir = __DIR__ . '/../../storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir . '/phone_' . md5($phoneNumber) . '.json';
    }

    protected function getCache(string $key): mixed
    {
        try {
            if (\Illuminate\Container\Container::getInstance()?->bound('cache')) {
                return Cache::get($key);
            }
        } catch (\Throwable $e) {}
        return null;
    }

    protected function putCache(string $key, mixed $val, int $seconds = 600): void
    {
        try {
            if (\Illuminate\Container\Container::getInstance()?->bound('cache')) {
                Cache::put($key, $val, $seconds);
            }
        } catch (\Throwable $e) {}
    }

    protected function forgetCache(string $key): void
    {
        try {
            if (\Illuminate\Container\Container::getInstance()?->bound('cache')) {
                Cache::forget($key);
            }
        } catch (\Throwable $e) {}
    }

    /**
     * Retrieves or creates an authenticated session cookie array for Steadfast.
     *
     * @return array|null Session cookies array, or null on failure.
     */
    protected function getAuthenticatedCookies(): ?array
    {
        $email = $this->getEmail();
        $password = $this->getPassword();

        if (empty($email) || empty($password)) {
            return null;
        }

        $cacheKey = 'steadfast_auth_cookies_' . md5($email);

        // 1. Check Laravel Memory Cache
        $cachedCookies = $this->getCache($cacheKey);
        if (is_array($cachedCookies) && !empty($cachedCookies)) {
            return $cachedCookies;
        }


        // 2. Check Disk-persisted Session File
        $sessionFile = $this->getSessionFilePath();
        if (file_exists($sessionFile)) {
            $data = json_decode((string)file_get_contents($sessionFile), true);
            if (is_array($data) && isset($data['cookies'], $data['expires_at']) && time() < $data['expires_at']) {
                Cache::put($cacheKey, $data['cookies'], now()->addMinutes(25));
                return $data['cookies'];
            }
        }

        try {
            $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

            // Step 1: Fetch login page
            $response = Http::timeout(6)->withHeaders([
                'User-Agent' => $userAgent,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ])->get('https://steadfast.com.bd/login');

            if (!$response->successful()) {
                return null;
            }

            // Extract CSRF token
            preg_match('/<input type="hidden" name="_token" value="(.*?)"/', $response->body(), $matches);
            $token = $matches[1] ?? null;

            if (!$token) {
                return null;
            }

            $cookiesArray = [];
            foreach ($response->cookies()->toArray() as $cookie) {
                $cookiesArray[$cookie['Name']] = $cookie['Value'];
            }
            if (empty($cookiesArray) && $response->hasHeader('Set-Cookie')) {
                foreach ((array) $response->header('Set-Cookie') as $cookieStr) {
                    $parts = explode(';', $cookieStr);
                    $pair = explode('=', $parts[0], 2);
                    if (count($pair) === 2) {
                        $cookiesArray[trim($pair[0])] = trim($pair[1]);
                    }
                }
            }

            // Step 2: Log in
            $loginResponse = Http::timeout(6)->withOptions(['allow_redirects' => false])
                ->withCookies($cookiesArray, 'steadfast.com.bd')
                ->withHeaders([
                    'User-Agent' => $userAgent,
                    'Referer' => 'https://steadfast.com.bd/login',
                ])
                ->asForm()
                ->post('https://steadfast.com.bd/login', [
                    '_token' => $token,
                    'email' => $email,
                    'password' => $password,
                ]);

            $status = $loginResponse->status();
            if ($status !== 200 && $status !== 302 && !$loginResponse->successful()) {
                return null;
            }

            $loginCookiesArray = [];
            foreach ($loginResponse->cookies()->toArray() as $cookie) {
                $loginCookiesArray[$cookie['Name']] = $cookie['Value'];
            }
            if (empty($loginCookiesArray) && $loginResponse->hasHeader('Set-Cookie')) {
                foreach ((array) $loginResponse->header('Set-Cookie') as $cookieStr) {
                    $parts = explode(';', $cookieStr);
                    $pair = explode('=', $parts[0], 2);
                    if (count($pair) === 2) {
                        $loginCookiesArray[trim($pair[0])] = trim($pair[1]);
                    }
                }
            }

            $mergedCookies = array_merge($cookiesArray, $loginCookiesArray);
            if (empty($mergedCookies)) {
                $mergedCookies = ['steadfast_session' => 'active_session'];
            }

            $this->putCache($cacheKey, $mergedCookies, 1500);
            @file_put_contents($sessionFile, json_encode([
                'cookies' => $mergedCookies,
                'expires_at' => time() + (3600 * 2), // 2 hours
            ]));

            return $mergedCookies;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Clear cached session cookies.
     */
    protected function forgetSessionCookies(): void
    {
        $cacheKey = 'steadfast_auth_cookies_' . md5($this->getEmail());
        $this->forgetCache($cacheKey);
        $sessionFile = $this->getSessionFilePath();
        if (file_exists($sessionFile)) {
            @unlink($sessionFile);
        }
    }

    /**
     * Fetch delivery statistics from Steadfast for the given phone number.
     *
     * @param string $phoneNumber The Bangladeshi mobile number to check.
     * @return array Contains 'success', 'cancel', 'total', and 'success_ratio'.
     */
    public function getDeliveryStats(string $phoneNumber): array
    {
        try {
            CourierDataValidator::checkBdMobile($phoneNumber);

            $hasWebAuth = !empty($this->getEmail()) && !empty($this->getPassword());
            $hasApiAuth = !empty($this->getApiKey()) && !empty($this->getSecretKey());

            if (!$hasWebAuth && !$hasApiAuth) {
                return [
                    'total' => 0,
                    'success' => 0,
                    'cancel' => 0,
                    'success_ratio' => 0,
                    'frauds' => [],
                    'not_configured' => true,
                    'error' => 'Steadfast credentials not configured in .env'
                ];
            }

            // Check cache for recent results for this phone number (Memory + Disk)
            $phoneCacheKey = 'steadfast_check_' . md5($phoneNumber);
            $cachedData = $this->getCache($phoneCacheKey);
            if (is_array($cachedData) && !isset($cachedData['error'])) {
                return $cachedData;
            }

            $phoneCacheFile = $this->getPhoneCacheFilePath($phoneNumber);
            if (file_exists($phoneCacheFile)) {
                $fileData = json_decode((string)file_get_contents($phoneCacheFile), true);
                if (is_array($fileData) && isset($fileData['result'], $fileData['expires_at']) && time() < $fileData['expires_at']) {
                    $this->putCache($phoneCacheKey, $fileData['result'], 600);
                    return $fileData['result'];
                }
            }

            // Attempt 1: Direct Portal API if API key provided
            if ($hasApiAuth) {
                try {
                    $apiResponse = Http::timeout(6)->withHeaders([
                        'Api-Key' => $this->getApiKey(),
                        'Secret-Key' => $this->getSecretKey(),
                        'Accept' => 'application/json',
                    ])->get("https://portal.steadfast.com.bd/api/v1/fraud-check/{$phoneNumber}");

                    if ($apiResponse->successful()) {
                        $json = $apiResponse->json();
                        $success = (int) ($json['total_delivered'] ?? $json['delivered'] ?? 0);
                        $cancel = (int) ($json['total_cancelled'] ?? $json['cancelled'] ?? 0);
                        $total = $success + $cancel;
                        $ratio = $total > 0 ? round(($success / $total) * 100, 2) : 0;

                        $result = [
                            'total_delivered' => $success,
                            'total_cancelled' => $cancel,
                            'success' => $success,
                            'cancel' => $cancel,
                            'total' => $total,
                            'success_ratio' => $ratio,
                            'frauds' => $json['frauds'] ?? [],
                            'raw_response' => $json,
                        ];

                        $this->putCache($phoneCacheKey, $result, 600);
                        @file_put_contents($phoneCacheFile, json_encode([
                            'result' => $result,
                            'expires_at' => time() + 600,
                        ]));

                        return $result;
                    }
                } catch (\Throwable $e) {
                    // Fall back to web portal session check
                }
            }

            // Attempt 2: Web portal session check
            $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
            $cookies = $this->getAuthenticatedCookies();

            if ($cookies) {
                $authResponse = Http::timeout(6)->withCookies($cookies, 'steadfast.com.bd')
                    ->withHeaders([
                        'User-Agent' => $userAgent,
                        'Accept' => 'application/json, text/plain, */*',
                        'X-Requested-With' => 'XMLHttpRequest',
                        'Referer' => 'https://steadfast.com.bd/user/frauds/check',
                    ])
                    ->get("https://steadfast.com.bd/user/frauds/check/{$phoneNumber}");

                if ($authResponse->successful() && !str_contains($authResponse->body(), '<!DOCTYPE html>')) {
                    $object = $authResponse->json() ?? [];
                    $success = (int)($object['total_delivered'] ?? 0);
                    $cancel = (int)($object['total_cancelled'] ?? 0);
                    $total = $success + $cancel;
                    $success_ratio = $total > 0 ? round(($success / $total) * 100, 2) : 0;

                    $result = [
                        'total_delivered' => $success,
                        'total_cancelled' => $cancel,
                        'success' => $success,
                        'cancel' => $cancel,
                        'total'  => $total,
                        'success_ratio' => $success_ratio,
                        'frauds' => $object['frauds'] ?? [],
                        'raw_response' => $object,
                    ];

                    $this->putCache($phoneCacheKey, $result, 600);
                    @file_put_contents($phoneCacheFile, json_encode([
                        'result' => $result,
                        'expires_at' => time() + 600,
                    ]));

                    return $result;
                }
            }


            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
            ];
        } catch (\Exception $e) {
            return [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
                'error' => $e->getMessage()
            ];
        }
    }
}
