<?php

namespace Azmolla\FraudCheckerBdCourier;

use Azmolla\FraudCheckerBdCourier\Contracts\CourierServiceInterface;
use Illuminate\Support\Facades\Log;

/**
 * Class FraudCheckerBdCourierManager
 *
 * Core manager class responsible for fetching delivery and fraud statistics
 * from all major Bangladeshi courier services (Steadfast, Pathao, RedX, Carrybee, Paperfly, Parceldex).
 *
 * @package Azmolla\FraudCheckerBdCourier
 */
class FraudCheckerBdCourierManager
{
    /**
     * @var array<string, CourierServiceInterface>
     */
    protected array $services = [];

    /**
     * FraudCheckerBdCourierManager constructor.
     */
    public function __construct(
        ?CourierServiceInterface $steadfastService = null,
        ?CourierServiceInterface $pathaoService = null,
        ?CourierServiceInterface $redxService = null,
        ?CourierServiceInterface $carrybeeService = null,
        ?CourierServiceInterface $paperflyService = null,
        ?CourierServiceInterface $parceldexService = null,
    ) {
        if ($steadfastService) {
            $this->services['steadfast'] = $steadfastService;
        }
        if ($pathaoService) {
            $this->services['pathao'] = $pathaoService;
        }
        if ($redxService) {
            $this->services['redx'] = $redxService;
        }
        if ($carrybeeService) {
            $this->services['carrybee'] = $carrybeeService;
        }
        if ($paperflyService) {
            $this->services['paperfly'] = $paperflyService;
        }
        if ($parceldexService) {
            $this->services['parceldex'] = $parceldexService;
        }
    }

    /**
     * Register a courier service instance dynamically.
     */
    public function registerCourier(string $name, CourierServiceInterface $service): self
    {
        $this->services[strtolower($name)] = $service;
        return $this;
    }

    /**
     * Fetch delivery statistics from all couriers and calculate unified aggregate metrics.
     *
     * @param string $phoneNumber The Bangladeshi mobile number to check.
     * @return array
     */
    public function check(string $phoneNumber): array
    {
        $couriers = ['steadfast', 'pathao', 'redx', 'carrybee', 'paperfly', 'parceldex'];

        $payload = [
            'aggregate' => [
                'total_success' => 0,
                'total_cancel' => 0,
                'total_deliveries' => 0,
                'success_ratio' => 0,
                'cancel_ratio' => 0,
                'risk_level' => 'No Delivery History',
                'risk_badge_class' => 'neutral',
            ],
            'couriers_count' => count($couriers),
            'breakdown' => [],
        ];

        foreach ($couriers as $courierKey) {
            $payload[$courierKey] = [
                'total' => 0,
                'success' => 0,
                'cancel' => 0,
                'success_ratio' => 0,
                'frauds' => [],
            ];
        }

        $totalSuccessCount = 0;
        $totalCancelCount = 0;
        $hasAnyFraudRecord = false;

        foreach ($couriers as $courierKey) {
            if (isset($this->services[$courierKey])) {
                try {
                    $stats = $this->services[$courierKey]->getDeliveryStats($phoneNumber);
                    $payload[$courierKey] = $stats;

                    $success = (int) ($stats['success'] ?? 0);
                    $cancel = (int) ($stats['cancel'] ?? 0);
                    $total = (int) ($stats['total'] ?? ($success + $cancel));
                    $ratio = isset($stats['success_ratio']) ? (float)$stats['success_ratio'] : ($total > 0 ? round(($success / $total) * 100, 2) : 0);

                    $payload[$courierKey]['total'] = $total;
                    $payload[$courierKey]['success'] = $success;
                    $payload[$courierKey]['cancel'] = $cancel;
                    $payload[$courierKey]['success_ratio'] = $ratio;

                    if (!empty($stats['frauds'])) {
                        $hasAnyFraudRecord = true;
                    }

                    $totalSuccessCount += $success;
                    $totalCancelCount += $cancel;
                } catch (\Throwable $e) {
                    try {
                        if (\Illuminate\Container\Container::getInstance()?->bound('log')) {
                            Log::error("FraudCheckerBdCourier: Courier {$courierKey} failed.", [
                                'message' => $e->getMessage(),
                                'phone' => $phoneNumber,
                            ]);
                        }
                    } catch (\Throwable $logEx) {
                        // ignore log container issues
                    }


                    $payload[$courierKey] = [
                        'total' => 0,
                        'success' => 0,
                        'cancel' => 0,
                        'success_ratio' => 0,
                        'error' => 'Service unavailable or failed to process',
                        'message' => $e->getMessage(),
                        'frauds' => [],
                    ];
                }
            }
        }

        $overallTotal = $totalSuccessCount + $totalCancelCount;
        $payload['aggregate']['total_success'] = $totalSuccessCount;
        $payload['aggregate']['total_cancel'] = $totalCancelCount;
        $payload['aggregate']['total_deliveries'] = $overallTotal;

        if ($overallTotal > 0) {
            $successRatio = round(($totalSuccessCount / $overallTotal) * 100, 2);
            $cancelRatio = round(($totalCancelCount / $overallTotal) * 100, 2);
            $payload['aggregate']['success_ratio'] = $successRatio;
            $payload['aggregate']['cancel_ratio'] = $cancelRatio;

            if ($hasAnyFraudRecord || $successRatio < 50 || $cancelRatio > 50) {
                $payload['aggregate']['risk_level'] = 'High Risk / Scammer Alert';
                $payload['aggregate']['risk_badge_class'] = 'danger';
            } elseif ($successRatio >= 80) {
                $payload['aggregate']['risk_level'] = 'Safe Customer / Trusted';
                $payload['aggregate']['risk_badge_class'] = 'success';
            } else {
                $payload['aggregate']['risk_level'] = 'Moderate Risk / Caution';
                $payload['aggregate']['risk_badge_class'] = 'warning';
            }
        } else {
            $payload['aggregate']['risk_level'] = 'No Delivery History';
            $payload['aggregate']['risk_badge_class'] = 'neutral';
        }

        return $payload;
    }
}
