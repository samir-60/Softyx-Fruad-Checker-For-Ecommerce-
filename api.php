<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-KEY, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/database.php';


use Dotenv\Dotenv;
use Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierServiceProvider;

if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->safeLoad();
}

// Extract API Key
$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? $_POST['api_key'] ?? '';

if (empty($apiKey)) {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(fc_live_[a-f0-9]+)/i', $authHeader, $matches)) {
        $apiKey = $matches[1];
    }
}

if (empty($apiKey)) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized: API Key is missing. Pass X-API-KEY header or api_key query parameter.'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Validate User API Key
$user = AppDatabase::getUserByApiKey($apiKey);

if (!$user) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized: Invalid API Key provided.'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Get phone parameter
$phone = trim($_GET['phone'] ?? $_POST['phone'] ?? '');

if (empty($phone)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'Bad Request: Phone parameter is required. E.g., ?phone=01711111111'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unprocessable Content: Invalid BD phone number format. Must be 11 digits starting with 01.'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $manager = new \Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierManager(
        new \Azmolla\FraudCheckerBdCourier\Services\SteadfastService(),
        new \Azmolla\FraudCheckerBdCourier\Services\PathaoService(),
        new \Azmolla\FraudCheckerBdCourier\Services\RedxService(),
        new \Azmolla\FraudCheckerBdCourier\Services\CarrybeeService(),
        new \Azmolla\FraudCheckerBdCourier\Services\PaperflyService(),
        new \Azmolla\FraudCheckerBdCourier\Services\ParceldexService()
    );
    $result = $manager->check($phone);

    // Fetch Community Reviews
    $communityReviews = AppDatabase::getCommunityReviews($phone);

    // Log request
    AppDatabase::logApiRequest($user['id'], $phone, 'success');

    echo json_encode([
        'status' => 'success',
        'phone' => $phone,
        'data' => [
            'aggregate' => $result['aggregate'] ?? [],
            'couriers' => [
                'steadfast' => $result['steadfast'] ?? null,
                'pathao' => $result['pathao'] ?? null,
                'redx' => $result['redx'] ?? null,
                'carrybee' => $result['carrybee'] ?? null,
                'paperfly' => $result['paperfly'] ?? null,
                'parceldex' => $result['parceldex'] ?? null,
            ],
            'community_reviews' => [
                'total_reviews' => count($communityReviews),
                'reviews' => $communityReviews
            ]
        ]
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} catch (\Exception $e) {
    http_response_code(500);
    AppDatabase::logApiRequest($user['id'], $phone, 'error');

    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
