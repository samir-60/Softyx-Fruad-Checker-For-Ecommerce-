<?php

namespace Azmolla\FraudCheckerBdCourier\Helpers;

use InvalidArgumentException;

/**
 * Class CourierDataValidator
 *
 * Provides helper methods for environment, configuration, and phone number validation.
 * Centralizes common checks used across different courier service classes.
 *
 * @package Azmolla\FraudCheckerBdCourier\Helpers
 */
class CourierDataValidator
{
    public static function getConfigOrEnv(string $configKey): mixed
    {
        $val = null;
        try {
            if (\Illuminate\Container\Container::getInstance()?->bound('config')) {
                $val = config($configKey);
            }
        } catch (\Throwable $e) {
            $val = null;
        }

        if ($val !== null && $val !== '') {
            return $val;
        }


        // Map config key like 'fraud-checker-bd-courier.steadfast.user' to STEADFAST_USER
        $parts = explode('.', $configKey);
        $courier = $parts[1] ?? '';
        $prop = $parts[2] ?? '';

        $envKey = strtoupper($courier . '_' . $prop);
        if ($prop === 'user') {
            $altKey = strtoupper($courier . '_EMAIL');
            return env($envKey) ?? env($altKey) ?? ($_ENV[$envKey] ?? ($_ENV[$altKey] ?? null));
        }

        return env($envKey) ?? ($_ENV[$envKey] ?? null);
    }

    /**
     * Verifies that the given environment variables exist.
     *
     * @param array $variables
     * @throws InvalidArgumentException
     */
    public static function enforceEnv(array $variables): void
    {
        foreach ($variables as $var) {
            $val = env($var) ?? ($_ENV[$var] ?? null);
            if (empty($val)) {
                throw new InvalidArgumentException(sprintf("The environment variable %s is required but missing.", $var));
            }
        }
    }

    /**
     * Validates whether the given string is a proper Bangladeshi mobile number.
     *
     * @param string $mobileNumber
     * @throws InvalidArgumentException
     */
    public static function checkBdMobile(string $mobileNumber): void
    {
        $clean = preg_replace('/[^0-9]/', '', $mobileNumber);
        if (str_starts_with($clean, '880')) {
            $clean = substr($clean, 2);
        }

        if (empty($clean) || !preg_match('/^01[3-9][0-9]{8}$/', $clean)) {
            throw new InvalidArgumentException('The provided phone number is invalid. Please format it locally (e.g., 01*********) without +88.');
        }
    }

    /**
     * Checks if a config value is empty or set to a placeholder default.
     *
     * @param mixed $val
     * @return bool
     */
    public static function isPlaceholder(mixed $val): bool
    {
        if (empty($val) || !is_string($val)) {
            return true;
        }

        $lowered = strtolower(trim($val));
        return str_starts_with($lowered, 'your_')
            || str_contains($lowered, 'example.com')
            || $lowered === 'your_redx_login_phone_number'
            || $lowered === 'your_carrybee_phone';
    }

    /**
     * Checks if all specified config definitions are populated with non-placeholder values.
     *
     * @param array $configDefinitions
     * @return bool
     */
    public static function isConfigured(array $configDefinitions): bool
    {
        foreach ($configDefinitions as $conf) {
            $val = self::getConfigOrEnv($conf);
            if (self::isPlaceholder($val)) {
                return false;
            }
        }
        return true;
    }
}
