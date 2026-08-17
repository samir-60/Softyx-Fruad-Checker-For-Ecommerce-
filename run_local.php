<?php

session_start();

if (php_sapi_name() === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path !== '/' && $path !== '/run_local.php' && file_exists(__DIR__ . $path) && !is_dir(__DIR__ . $path)) {
        return false;
    }
}

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/database.php';


use Dotenv\Dotenv;
use Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierServiceProvider;

if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->safeLoad();
}

// Handle Auth Actions & Review Actions
$authError = null;
$authSuccess = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'register') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($name) || empty($email) || empty($password)) {
            $authError = 'All fields (Name, Email, Password) are required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $authError = 'Please provide a valid email address.';
        } elseif (AppDatabase::getUserByEmail($email)) {
            $authError = 'An account with this email already exists. Please login.';
        } else {
            $user = AppDatabase::createUser($name, $email, $password);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['flash_msg'] = 'Account created successfully!';
            header('Location: run_local.php?tab=api_keys');
            exit;
        }
    } elseif ($action === 'login') {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $user = AppDatabase::getUserByEmail($email);
        if ($user && $user['password_hash'] && password_verify($password, $user['password_hash'])) {
            $_SESSION['user_id'] = $user['id'];
            header('Location: run_local.php');
            exit;
        } else {
            $authError = 'Invalid email or password credentials.';
        }
    } elseif ($action === 'google_auth') {
        $googleEmail = $_POST['google_email'] ?? 'demo_user_' . rand(100, 999) . '@gmail.com';
        $googleName = $_POST['google_name'] ?? 'Google Merchant';
        $googleId = 'goog_' . md5($googleEmail);

        $user = AppDatabase::getUserByEmail($googleEmail);
        if (!$user) {
            $user = AppDatabase::createUser($googleName, $googleEmail, null, $googleId);
        }
        $_SESSION['user_id'] = $user['id'];
        header('Location: run_local.php');
        exit;
    } elseif ($action === 'rotate_api_key' && isset($_SESSION['user_id'])) {
        AppDatabase::rotateApiKey($_SESSION['user_id']);
        $_SESSION['flash_msg'] = 'API Key rotated successfully!';
        header('Location: run_local.php?tab=api_keys');
        exit;
    } elseif ($action === 'add_review') {
        $phone = trim($_POST['phone'] ?? '');
        $storeName = trim($_POST['store_name'] ?? '');
        $tag = trim($_POST['tag'] ?? 'good_buyer');
        $rating = (int)($_POST['rating'] ?? 5);
        $comment = trim($_POST['comment'] ?? '');

        if (!empty($phone) && !empty($comment)) {
            $userId = $_SESSION['user_id'] ?? null;
            AppDatabase::addCommunityReview($phone, $userId, $storeName, $tag, $comment, $rating);
            $_SESSION['flash_msg'] = 'Community review / fraud report submitted successfully!';
            header('Location: run_local.php?phone=' . urlencode($phone) . '&tab=checker');
            exit;
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['user_id']);
        session_destroy();
        header('Location: run_local.php');
        exit;
    }
}

// Current User State
$currentUser = null;
if (isset($_SESSION['user_id'])) {
    $currentUser = AppDatabase::getUserById($_SESSION['user_id']);
}

// Auto-login default demo user if DB is fresh and not logged in
if (!$currentUser) {
    $demoEmail = 'merchant@example.com';
    $currentUser = AppDatabase::getUserByEmail($demoEmail);
    if (!$currentUser) {
        $currentUser = AppDatabase::createUser('Demo Merchant', $demoEmail, 'password123');
    }
    $_SESSION['user_id'] = $currentUser['id'];
}

$apiCount = AppDatabase::getUserRequestCount($currentUser['id']);
$userApiKey = $currentUser['api_key'];

// CLI Check
if (php_sapi_name() === 'cli') {
    $phoneNumber = $argv[1] ?? null;
    if (!$phoneNumber) {
        echo "======================================================\n";
        echo "  FraudShield BD - Courier Fraud Checker CLI\n";
        echo "======================================================\n";
        echo "Usage: php run_local.php <phone_number>\n\n";
        exit(0);
    }
    $manager = new \Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierManager(
        new \Azmolla\FraudCheckerBdCourier\Services\SteadfastService(),
        new \Azmolla\FraudCheckerBdCourier\Services\PathaoService(),
        new \Azmolla\FraudCheckerBdCourier\Services\RedxService(),
        new \Azmolla\FraudCheckerBdCourier\Services\CarrybeeService(),
        new \Azmolla\FraudCheckerBdCourier\Services\PaperflyService(),
        new \Azmolla\FraudCheckerBdCourier\Services\ParceldexService()
    );
    $result = $manager->check(trim($phoneNumber));
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

// Web Logic
$phoneNumber = $_GET['phone'] ?? $_POST['phone'] ?? '';
$activeTab = $_GET['tab'] ?? 'checker';
$result = null;
$searchError = null;
$communityReviews = [];

if (!empty($phoneNumber)) {
    try {
        $manager = new \Azmolla\FraudCheckerBdCourier\FraudCheckerBdCourierManager(
            new \Azmolla\FraudCheckerBdCourier\Services\SteadfastService(),
            new \Azmolla\FraudCheckerBdCourier\Services\PathaoService(),
            new \Azmolla\FraudCheckerBdCourier\Services\RedxService(),
            new \Azmolla\FraudCheckerBdCourier\Services\CarrybeeService(),
            new \Azmolla\FraudCheckerBdCourier\Services\PaperflyService(),
            new \Azmolla\FraudCheckerBdCourier\Services\ParceldexService()
        );
        $result = $manager->check(trim($phoneNumber));
        $communityReviews = AppDatabase::getCommunityReviews(trim($phoneNumber));

        AppDatabase::logApiRequest($currentUser['id'], trim($phoneNumber), 'success');
        $apiCount = AppDatabase::getUserRequestCount($currentUser['id']);
    } catch (\Exception $e) {
        $searchError = $e->getMessage();
    }
}


$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
$host = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
$apiBaseUrl = "{$protocol}://{$host}/api.php";

$courierMetadata = [
    'steadfast' => [
        'name' => 'Steadfast',
        'badge' => '#00b894',
        'logo_bg' => '#0e2b26',
        'icon' => '🟢'
    ],
    'pathao' => [
        'name' => 'Pathao',
        'badge' => '#e11d48',
        'logo_bg' => '#2b1118',
        'icon' => '🔴'
    ],
    'redx' => [
        'name' => 'Redx',
        'badge' => '#ef4444',
        'logo_bg' => '#261215',
        'icon' => '📦'
    ],
    'carrybee' => [
        'name' => 'Carrybee',
        'badge' => '#eab308',
        'logo_bg' => '#2a220e',
        'icon' => '🐝'
    ],
    'paperfly' => [
        'name' => 'Paperfly',
        'badge' => '#0284c7',
        'logo_bg' => '#0f2233',
        'icon' => '✈️'
    ],
    'parceldex' => [
        'name' => 'Parceldex',
        'badge' => '#8b5cf6',
        'logo_bg' => '#1e1633',
        'icon' => '📫'
    ],
];
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FraudShield BD - কুরিয়ার ফ্রড চেকার ও পার্সেল হিস্ট্রি</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Outfit:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #0e1222;
            --surface: #151b30;
            --card-bg: #1c233f;
            --card-border: #283356;
            --accent: #6366f1;
            --accent-glow: rgba(99, 102, 241, 0.35);
            --primary-btn: #4f46e5;
            --text-main: #f1f5f9;
            --text-sub: #94a3b8;
            --green: #10b981;
            --green-glow: rgba(16, 185, 129, 0.25);
            --red: #ef4444;
            --red-glow: rgba(239, 68, 68, 0.25);
            --yellow: #f59e0b;
            --font-bn: 'Hind Siliguri', 'Outfit', sans-serif;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: var(--font-bn);
            background-color: var(--bg);
            color: var(--text-main);
            min-height: 100vh;
            padding-bottom: 4rem;
            background-image: 
                radial-gradient(circle at 20% 15%, rgba(99, 102, 241, 0.08) 0%, transparent 40%),
                radial-gradient(circle at 80% 80%, rgba(16, 185, 129, 0.06) 0%, transparent 40%);
        }

        /* Top Navigation */
        .navbar {
            background: rgba(21, 27, 48, 0.85);
            backdrop-filter: blur(14px);
            border-bottom: 1px solid var(--card-border);
            padding: 0.85rem 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .brand-container {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            text-decoration: none;
        }

        .brand-icon {
            width: 38px;
            height: 38px;
            background: linear-gradient(135deg, #6366f1 0%, #a855f7 100%);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            box-shadow: 0 4px 12px var(--accent-glow);
        }

        .brand-title {
            font-family: 'Outfit', sans-serif;
            font-size: 1.25rem;
            font-weight: 700;
            color: #fff;
            letter-spacing: -0.02em;
        }

        .brand-badge {
            font-size: 0.7rem;
            background: rgba(99, 102, 241, 0.2);
            color: #a5b4fc;
            border: 1px solid rgba(99, 102, 241, 0.4);
            padding: 0.15rem 0.5rem;
            border-radius: 12px;
            font-weight: 600;
        }

        .user-nav {
            display: flex;
            align-items: center;
            gap: 0.85rem;
        }

        .user-badge {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid var(--card-border);
            padding: 0.4rem 0.85rem;
            border-radius: 20px;
            font-size: 0.85rem;
            color: var(--text-sub);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .user-badge strong { color: #fff; }

        .btn-logout {
            background: transparent;
            border: 1px solid var(--card-border);
            color: var(--text-sub);
            padding: 0.4rem 0.85rem;
            border-radius: 8px;
            font-size: 0.85rem;
            cursor: pointer;
            transition: all 0.2s;
        }

        .btn-logout:hover {
            background: rgba(239, 68, 68, 0.15);
            border-color: var(--red);
            color: #fff;
        }

        /* Container & Tabs */
        .container {
            width: 100%;
            max-width: 960px;
            margin: 2rem auto;
            padding: 0 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 1.5rem;
        }

        .tabs {
            display: flex;
            gap: 0.5rem;
            border-bottom: 1px solid var(--card-border);
            padding-bottom: 0.5rem;
        }

        .tab-link {
            padding: 0.65rem 1.25rem;
            border-radius: 10px;
            color: var(--text-sub);
            text-decoration: none;
            font-weight: 600;
            font-size: 0.95rem;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .tab-link:hover {
            background: rgba(255, 255, 255, 0.05);
            color: #fff;
        }

        .tab-link.active {
            background: var(--primary-btn);
            color: #fff;
            box-shadow: 0 4px 14px var(--accent-glow);
        }

        /* Search Header Card */
        .search-card {
            background: var(--surface);
            border: 1px solid var(--card-border);
            border-radius: 20px;
            padding: 2rem;
            box-shadow: 0 12px 30px -10px rgba(0, 0, 0, 0.5);
            text-align: center;
        }

        .search-title {
            font-size: 1.65rem;
            font-weight: 700;
            color: #fff;
            margin-bottom: 0.4rem;
        }

        .search-sub {
            color: var(--text-sub);
            font-size: 0.95rem;
            margin-bottom: 1.5rem;
        }

        .search-form {
            display: flex;
            gap: 0.75rem;
            max-width: 640px;
            margin: 0 auto;
        }

        .search-input-wrapper {
            position: relative;
            flex: 1;
        }

        .search-input-wrapper input {
            width: 100%;
            background: #1c233f;
            border: 1px solid var(--card-border);
            border-radius: 12px;
            padding: 0.95rem 1.25rem 0.95rem 3rem;
            font-size: 1.15rem;
            color: #fff;
            font-family: 'Outfit', var(--font-bn);
            outline: none;
            transition: all 0.2s;
        }

        .search-input-wrapper input:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px var(--accent-glow);
        }

        .search-input-icon {
            position: absolute;
            left: 1.1rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-sub);
            font-size: 1.1rem;
        }

        .btn-search {
            background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
            color: #fff;
            border: none;
            border-radius: 12px;
            padding: 0.95rem 2rem;
            font-size: 1.05rem;
            font-weight: 600;
            font-family: var(--font-bn);
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            box-shadow: 0 4px 15px var(--accent-glow);
        }

        .btn-search:hover {
            opacity: 0.95;
            transform: translateY(-1px);
        }

        /* Result Overview Section */
        .risk-banner {
            border-radius: 16px;
            padding: 1.5rem 1.75rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border: 1px solid transparent;
            animation: fadeIn 0.3s ease;
        }

        .risk-banner.success {
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.15) 0%, rgba(6, 78, 59, 0.25) 100%);
            border-color: rgba(16, 185, 129, 0.4);
        }

        .risk-banner.danger {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.18) 0%, rgba(127, 29, 29, 0.3) 100%);
            border-color: rgba(239, 68, 68, 0.45);
        }

        .risk-banner.warning {
            background: linear-gradient(135deg, rgba(245, 158, 11, 0.15) 0%, rgba(120, 53, 15, 0.25) 100%);
            border-color: rgba(245, 158, 11, 0.4);
        }

        .risk-banner.neutral {
            background: var(--surface);
            border-color: var(--card-border);
        }

        .risk-info h3 {
            font-size: 1.35rem;
            font-weight: 700;
            color: #fff;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .risk-info p {
            color: var(--text-sub);
            font-size: 0.95rem;
            margin-top: 0.35rem;
        }

        .risk-score-badge {
            text-align: right;
        }

        .risk-score-badge .score-val {
            font-size: 2.2rem;
            font-weight: 800;
            font-family: 'Outfit', sans-serif;
        }

        .risk-banner.success .score-val { color: var(--green); }
        .risk-banner.danger .score-val { color: var(--red); }
        .risk-banner.warning .score-val { color: var(--yellow); }
        .risk-banner.neutral .score-val { color: var(--text-sub); }

        .risk-score-badge .score-lbl {
            font-size: 0.8rem;
            color: var(--text-sub);
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        /* Courier Breakdown Card - Matching FraudShield Screenshot */
        .courier-section {
            background: var(--surface);
            border: 1px solid var(--card-border);
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.4);
        }

        .section-header {
            padding: 1.15rem 1.5rem;
            border-bottom: 1px solid var(--card-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .section-title {
            font-size: 1.15rem;
            font-weight: 700;
            color: #f1f5f9;
            display: flex;
            align-items: center;
            gap: 0.6rem;
        }

        .count-pill {
            background: #3730a3;
            color: #c7d2fe;
            font-size: 0.8rem;
            font-weight: 700;
            padding: 0.2rem 0.65rem;
            border-radius: 20px;
        }

        /* Courier Row Item */
        .courier-list {
            display: flex;
            flex-direction: column;
        }

        .courier-row {
            display: grid;
            grid-template-columns: 200px 70px 70px 70px 1fr;
            align-items: center;
            padding: 1.1rem 1.5rem;
            border-bottom: 1px solid rgba(40, 51, 86, 0.6);
            transition: background 0.15s ease;
        }

        .courier-row:last-child {
            border-bottom: none;
        }

        .courier-row:hover {
            background: rgba(255, 255, 255, 0.02);
        }

        .courier-brand {
            display: flex;
            align-items: center;
            gap: 0.85rem;
        }

        .courier-logo-box {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            background: #1c233f;
            border: 1px solid var(--card-border);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            flex-shrink: 0;
        }

        .courier-name {
            font-weight: 700;
            font-size: 1.05rem;
            color: #f1f5f9;
            font-family: 'Outfit', sans-serif;
        }

        .stat-col {
            text-align: center;
            font-family: 'Outfit', sans-serif;
            font-size: 1.1rem;
            font-weight: 700;
        }

        .stat-col.total {
            color: #cbd5e1;
        }

        .stat-pill {
            display: inline-block;
            min-width: 36px;
            padding: 0.25rem 0.5rem;
            border-radius: 6px;
            font-size: 0.95rem;
            font-weight: 700;
        }

        .stat-pill.success {
            background: rgba(16, 185, 129, 0.18);
            color: #10b981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .stat-pill.cancel {
            background: rgba(239, 68, 68, 0.18);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .stat-pill.zero {
            background: rgba(255, 255, 255, 0.04);
            color: #64748b;
            border: 1px solid rgba(255, 255, 255, 0.05);
        }

        /* Progress Bar Column */
        .progress-col {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding-left: 1.5rem;
        }

        .progress-track {
            flex: 1;
            height: 7px;
            background: #232c4b;
            border-radius: 10px;
            overflow: hidden;
            position: relative;
        }

        .progress-fill {
            height: 100%;
            border-radius: 10px;
            transition: width 0.6s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .progress-fill.green {
            background: linear-gradient(90deg, #10b981 0%, #34d399 100%);
            box-shadow: 0 0 8px rgba(16, 185, 129, 0.6);
        }

        .progress-fill.empty {
            background: transparent;
        }

        .progress-pct {
            font-family: 'Outfit', sans-serif;
            font-weight: 700;
            font-size: 0.95rem;
            min-width: 48px;
            text-align: right;
        }

        .progress-pct.green { color: #10b981; }
        .progress-pct.zero { color: #64748b; }

        /* Community Reviews Section */
        .review-section {
            background: var(--surface);
            border: 1px solid var(--card-border);
            border-radius: 18px;
            padding: 1.5rem;
        }

        .review-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.25rem;
        }

        .btn-add-review {
            background: rgba(99, 102, 241, 0.15);
            border: 1px solid rgba(99, 102, 241, 0.4);
            color: #a5b4fc;
            padding: 0.45rem 1rem;
            border-radius: 8px;
            font-size: 0.9rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .btn-add-review:hover {
            background: var(--primary-btn);
            color: #fff;
        }

        .review-card {
            background: #1c233f;
            border: 1px solid var(--card-border);
            border-radius: 12px;
            padding: 1.15rem 1.25rem;
            margin-bottom: 0.85rem;
            transition: border-color 0.2s;
        }

        .review-card:hover {
            border-color: rgba(99, 102, 241, 0.4);
        }

        .review-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.5rem;
        }

        .reviewer-info {
            display: flex;
            align-items: center;
            gap: 0.6rem;
        }

        .reviewer-store {
            font-weight: 700;
            color: #f1f5f9;
            font-size: 0.95rem;
        }

        .tag-badge {
            font-size: 0.75rem;
            padding: 0.2rem 0.55rem;
            border-radius: 12px;
            font-weight: 600;
        }

        .tag-good_buyer { background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.3); }
        .tag-fake_order { background: rgba(239, 68, 68, 0.15); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.3); }
        .tag-return_fraud { background: rgba(245, 158, 11, 0.15); color: #f59e0b; border: 1px solid rgba(245, 158, 11, 0.3); }

        .review-date {
            font-size: 0.8rem;
            color: var(--text-sub);
        }

        .review-text {
            color: #cbd5e1;
            font-size: 0.92rem;
            line-height: 1.5;
        }

        /* Modal */
        .modal-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.7);
            backdrop-filter: blur(8px);
            z-index: 200;
            align-items: center;
            justify-content: center;
        }

        .modal-card {
            background: var(--surface);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            width: 90%;
            max-width: 500px;
            padding: 1.75rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.6);
        }

        .modal-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: #fff;
            margin-bottom: 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .btn-close {
            background: transparent;
            border: none;
            color: var(--text-sub);
            font-size: 1.4rem;
            cursor: pointer;
        }

        .form-label {
            font-size: 0.85rem;
            color: var(--text-sub);
            display: block;
            margin-bottom: 0.35rem;
            font-weight: 600;
        }

        .form-control {
            width: 100%;
            background: #1c233f;
            border: 1px solid var(--card-border);
            border-radius: 8px;
            padding: 0.65rem 0.85rem;
            color: #fff;
            font-size: 0.95rem;
            margin-bottom: 1rem;
            outline: none;
            font-family: inherit;
        }

        .form-control:focus {
            border-color: var(--accent);
        }

        /* API & Code Generator Tabs */
        .card {
            background: var(--surface);
            border: 1px solid var(--card-border);
            border-radius: 18px;
            padding: 1.75rem;
        }

        .code-box {
            position: relative;
            background: #090d18;
            border: 1px solid var(--card-border);
            border-radius: 12px;
            padding: 1.25rem;
            margin-top: 1rem;
        }

        pre {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.85rem;
            color: #38bdf8;
            overflow-x: auto;
            white-space: pre-wrap;
        }

        .btn-copy {
            position: absolute;
            top: 0.75rem;
            right: 0.75rem;
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            color: #fff;
            padding: 0.35rem 0.75rem;
            border-radius: 6px;
            font-size: 0.75rem;
            cursor: pointer;
            transition: all 0.2s;
        }

        .btn-copy:hover { background: rgba(255, 255, 255, 0.25); }

        .code-nav {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 0.75rem;
        }

        .code-tab {
            background: #1c233f;
            border: 1px solid var(--card-border);
            color: var(--text-sub);
            padding: 0.4rem 0.8rem;
            border-radius: 6px;
            font-size: 0.85rem;
            cursor: pointer;
        }

        .code-tab.active {
            background: var(--primary-btn);
            color: #fff;
            border-color: var(--accent);
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(6px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 768px) {
            .courier-row {
                grid-template-columns: 140px 50px 50px 50px 1fr;
                padding: 0.85rem 1rem;
                font-size: 0.85rem;
            }
            .progress-col {
                padding-left: 0.5rem;
            }
            .search-form {
                flex-direction: column;
            }
            .btn-search {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="run_local.php" class="brand-container">
        <div class="brand-icon">🛡️</div>
        <span class="brand-title">FraudShield BD</span>
        <span class="brand-badge">Courier Analytics</span>
    </a>
    <div class="user-nav">
        <div class="user-badge">
            👤 <strong><?= htmlspecialchars($currentUser['name']) ?></strong>
        </div>
        <form method="POST" style="margin: 0;">
            <input type="hidden" name="action" value="logout">
            <button type="submit" class="btn-logout">Logout</button>
        </form>
    </div>
</nav>

<div class="container">

    <div class="tabs">
        <a href="?tab=checker<?= !empty($phoneNumber) ? '&phone=' . urlencode($phoneNumber) : '' ?>" class="tab-link <?= $activeTab === 'checker' ? 'active' : '' ?>">
            🔍 পার্সেল সার্চ (Search Checker)
        </a>
        <a href="?tab=api_keys" class="tab-link <?= $activeTab === 'api_keys' ? 'active' : '' ?>">
            🔑 API Keys & Auth
        </a>
        <a href="?tab=code_gen" class="tab-link <?= $activeTab === 'code_gen' ? 'active' : '' ?>">
            💻 Integration Code
        </a>
    </div>

    <?php if (isset($_SESSION['flash_msg'])): ?>
        <div style="background: rgba(16, 185, 129, 0.15); border: 1px solid rgba(16, 185, 129, 0.4); color: #10b981; padding: 0.85rem 1.25rem; border-radius: 12px; font-weight: 500;">
            ✅ <?= htmlspecialchars($_SESSION['flash_msg']) ?>
        </div>
        <?php unset($_SESSION['flash_msg']); ?>
    <?php endif; ?>

    <?php if ($activeTab === 'checker'): ?>
        <!-- SEARCH CARD -->
        <div class="search-card">
            <h1 class="search-title">কাস্টমার ফ্রড ও পার্সেল ডেলিভারি হিস্ট্রি</h1>
            <p class="search-sub">Steadfast, Pathao, Redx, Carrybee, Paperfly ও Parceldex কুরিয়ার থেকে এক ক্লিকে ডেলিভারি তথ্য ও ফ্রড স্কোর জানুন</p>
            
            <form method="GET" action="" class="search-form">
                <input type="hidden" name="tab" value="checker">
                <div class="search-input-wrapper">
                    <span class="search-input-icon">📱</span>
                    <input type="text" name="phone" placeholder="01XXXXXXXXX" value="<?= htmlspecialchars($phoneNumber) ?>" required pattern="^01[3-9][0-9]{8}$" title="11-digit BD number starting with 01" autofocus>
                </div>
                <button type="submit" class="btn-search">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    যাচাই করুন
                </button>
            </form>
        </div>

        <?php if ($searchError): ?>
            <div style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.35); color: #ef4444; padding: 1rem 1.25rem; border-radius: 12px;">
                ⚠️ <?= htmlspecialchars($searchError) ?>
            </div>
        <?php endif; ?>

        <?php if ($result): ?>
            <!-- RISK & SUMMARY BANNER -->
            <?php 
                $riskClass = $result['aggregate']['risk_badge_class'] ?? 'neutral';
                $riskTitle = $result['aggregate']['risk_level'] ?? 'ডেলিভারি তথ্য প্রাপ্ত হয়নি';
            ?>
            <div class="risk-banner <?= $riskClass ?>">
                <div class="risk-info">
                    <h3>
                        <?php if ($riskClass === 'success'): ?>
                            🛡️ <?= $riskTitle ?>
                        <?php elseif ($riskClass === 'danger'): ?>
                            🚨 <?= $riskTitle ?>
                        <?php elseif ($riskClass === 'warning'): ?>
                            ⚠️ <?= $riskTitle ?>
                        <?php else: ?>
                            ℹ️ <?= $riskTitle ?>
                        <?php endif; ?>
                    </h3>
                    <p>
                        নম্বর: <strong style="color: #fff; font-family: 'Outfit', sans-serif;"><?= htmlspecialchars($phoneNumber) ?></strong> | 
                        মোট পার্সেল: <strong style="color: #fff;"><?= $result['aggregate']['total_deliveries'] ?> টি</strong> (সফল: <?= $result['aggregate']['total_success'] ?>, রিটার্ন/বাতিল: <?= $result['aggregate']['total_cancel'] ?>)
                    </p>
                </div>
                <div class="risk-score-badge">
                    <div class="score-val"><?= $result['aggregate']['success_ratio'] ?>%</div>
                    <div class="score-lbl">Success Rate</div>
                </div>
            </div>

            <!-- COURIER PARCEL BREAKDOWN (MATCHING FRAUDSHIELD SCREENSHOT) -->
            <div class="courier-section">
                <div class="section-header">
                    <div class="section-title">
                        <span>🚚</span> কুরিয়ার অনুযায়ী পার্সেল
                        <span class="count-pill">6 টি</span>
                    </div>
                    <div style="font-size: 0.82rem; color: var(--text-sub);">
                        Total / Success / Return
                    </div>
                </div>

                <div class="courier-list">
                    <?php 
                    $courierKeys = ['steadfast', 'pathao', 'redx', 'carrybee', 'paperfly', 'parceldex'];
                    foreach ($courierKeys as $key):
                        $cMeta = $courierMetadata[$key];
                        $cData = $result[$key] ?? ['total' => 0, 'success' => 0, 'cancel' => 0, 'success_ratio' => 0];
                        $total = (int)($cData['total'] ?? 0);
                        $success = (int)($cData['success'] ?? 0);
                        $cancel = (int)($cData['cancel'] ?? 0);
                        $ratio = (float)($cData['success_ratio'] ?? 0);
                    ?>
                        <div class="courier-row">
                            <div class="courier-brand">
                                <div class="courier-logo-box" style="background: <?= $cMeta['logo_bg'] ?>;">
                                    <?= $cMeta['icon'] ?>
                                </div>
                                <span class="courier-name"><?= $cMeta['name'] ?></span>
                            </div>

                            <div class="stat-col total">
                                <?= $total ?>
                            </div>

                            <div class="stat-col">
                                <span class="stat-pill <?= $success > 0 ? 'success' : 'zero' ?>">
                                    <?= $success ?>
                                </span>
                            </div>

                            <div class="stat-col">
                                <span class="stat-pill <?= $cancel > 0 ? 'cancel' : 'zero' ?>">
                                    <?= $cancel ?>
                                </span>
                            </div>

                            <div class="progress-col">
                                <div class="progress-track">
                                    <div class="progress-fill <?= $ratio > 0 ? 'green' : 'empty' ?>" style="width: <?= $ratio ?>%;"></div>
                                </div>
                                <span class="progress-pct <?= $ratio > 0 ? 'green' : 'zero' ?>">
                                    <?= $ratio ?>%
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- COMMUNITY REVIEWS SECTION ("কমিউনিটি রিভিউ") -->
            <div class="review-section">
                <div class="review-header">
                    <div class="section-title">
                        <span>💬</span> কমিউনিটি রিভিউ 
                        <span class="count-pill"><?= count($communityReviews) ?> টি</span>
                    </div>
                    <button type="button" class="btn-add-review" onclick="openReviewModal()">
                        ✍️ রিপোর্ট / রিভিউ দিন
                    </button>
                </div>

                <?php if (empty($communityReviews)): ?>
                    <div style="text-align: center; padding: 2rem 1rem; color: var(--text-sub);">
                        <p style="font-size: 1.1rem; margin-bottom: 0.5rem;">এই নম্বরের জন্য এখনো কোনো কমিউনিটি রিভিউ নেই।</p>
                        <p style="font-size: 0.9rem;">আপনার কোনো ডেলিভারি অভিজ্ঞতা বা ফ্রড অভিযোগ থাকলে প্রথম রিপোর্টটি করুন।</p>
                    </div>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column;">
                        <?php foreach ($communityReviews as $rev): ?>
                            <div class="review-card">
                                <div class="review-top">
                                    <div class="reviewer-info">
                                        <span class="reviewer-store">🏪 <?= htmlspecialchars($rev['store_name']) ?></span>
                                        <?php 
                                            $tag = $rev['tag'] ?? 'general';
                                            $tagLabels = [
                                                'good_buyer' => '✅ সফল ক্রেতা',
                                                'fake_order' => '🚨 ফেক অর্ডার',
                                                'return_fraud' => '⚠️ পার্সেল গ্রহণ করেনি',
                                                'abusive' => '❌ দুর্ব্যবহার',
                                            ];
                                            $tagLabel = $tagLabels[$tag] ?? '📝 রিভিউ';
                                        ?>
                                        <span class="tag-badge tag-<?= htmlspecialchars($tag) ?>"><?= $tagLabel ?></span>
                                    </div>
                                    <span class="review-date"><?= date('d M Y, h:i A', strtotime($rev['created_at'])) ?></span>
                                </div>
                                <p class="review-text"><?= nl2br(htmlspecialchars($rev['comment'])) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- STEADFAST LIVE FRAUD COMPLAINTS IF ANY -->
            <?php if (!empty($result['steadfast']['frauds'])): ?>
                <div class="review-section" style="border-color: rgba(245, 158, 11, 0.4);">
                    <div class="section-title" style="color: var(--yellow); margin-bottom: 1rem;">
                        <span>🚨</span> Steadfast অফিসিয়াল ফ্রড রিপোর্ট (<?= count($result['steadfast']['frauds']) ?> টি রেকর্ড)
                    </div>
                    <?php foreach ($result['steadfast']['frauds'] as $fraud): ?>
                        <div class="review-card" style="border-left: 3px solid var(--yellow);">
                            <div class="review-top">
                                <strong style="color: #fff;"><?= htmlspecialchars($fraud['name'] ?? 'Unknown Buyer') ?></strong>
                                <span class="review-date"><?= htmlspecialchars($fraud['created_at'] ?? '') ?></span>
                            </div>
                            <p class="review-text"><?= htmlspecialchars($fraud['details'] ?? 'Details not provided') ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- RAW JSON OUTPUT -->
            <div class="card">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <h3 style="font-size: 1rem; color: var(--text-sub);">Raw API JSON Payload</h3>
                    <button type="button" class="btn-copy" onclick="copySnippet('raw_json')">📋 Copy JSON</button>
                </div>
                <div class="code-box">
                    <pre id="raw_json"><?= htmlspecialchars(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                </div>
            </div>
        <?php endif; ?>

        <!-- REVIEW SUBMISSION MODAL -->
        <div id="reviewModal" class="modal-overlay" onclick="if(event.target === this) closeReviewModal()">
            <div class="modal-card">
                <div class="modal-title">
                    <span>✍️ কমিউনিটি রিভিউ / রিপোর্ট যুক্ত করুন</span>
                    <button type="button" class="btn-close" onclick="closeReviewModal()">&times;</button>
                </div>
                <form method="POST">
                    <input type="hidden" name="action" value="add_review">
                    <input type="hidden" name="phone" value="<?= htmlspecialchars($phoneNumber) ?>">

                    <label class="form-label">ফোন নম্বর</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($phoneNumber) ?>" readonly style="background: rgba(0,0,0,0.3);">

                    <label class="form-label">আপনার শপ / পেইজ এর নাম</label>
                    <input type="text" name="store_name" class="form-control" placeholder="যেমন: BD Fashion Store" required value="<?= htmlspecialchars($currentUser['name']) ?>">

                    <label class="form-label">অভিযোগ বা রিভিউ ক্যাটাগরি</label>
                    <select name="tag" class="form-control" style="cursor: pointer;">
                        <option value="good_buyer">✅ সফল ও বিশ্বস্ত ক্রেতা (Good Buyer)</option>
                        <option value="fake_order">🚨 ফেক অর্ডার / ভুয়া অর্ডার (Fake Order)</option>
                        <option value="return_fraud">⚠️ ডেলিভারি ম্যানকে ঘোরানো / পার্সেল না নেওয়া</option>
                        <option value="abusive">❌ দুর্ব্যবহার / কল রিসিভ না করা</option>
                    </select>

                    <label class="form-label">রেটিং</label>
                    <select name="rating" class="form-control" style="cursor: pointer;">
                        <option value="5">⭐⭐⭐⭐⭐ 5 Star (খুব ভালো)</option>
                        <option value="4">⭐⭐⭐⭐ 4 Star (ভালো)</option>
                        <option value="3">⭐⭐⭐ 3 Star (সাধারণ)</option>
                        <option value="2">⭐⭐ 2 Star (ঝুঁকিপূর্ণ)</option>
                        <option value="1">⭐ 1 Star (মারাত্মক ফ্রড / স্ক্যামার)</option>
                    </select>

                    <label class="form-label">বিস্তারিত মন্তব্য বা ডেলিভারি অভিজ্ঞতা</label>
                    <textarea name="comment" class="form-control" rows="3" placeholder="ডেলিভারি সংক্রান্ত বিস্তারিত তথ্য লিখুন..." required></textarea>

                    <button type="submit" class="btn-search" style="width: 100%; justify-content: center;">
                        রিভিউ সাবমিট করুন
                    </button>
                </form>
            </div>
        </div>

    <?php elseif ($activeTab === 'api_keys'): ?>
        <!-- TAB 2: API KEYS & AUTH -->
        <div class="card">
            <h2 style="font-size: 1.3rem; margin-bottom: 0.5rem; color: #fff;">মার্চেন্ট API Credentials</h2>
            <p style="color: var(--text-sub); font-size: 0.95rem; margin-bottom: 1.5rem;">
                আপনার ওয়েবসাইট বা ই-কমার্স স্টোর (WooCommerce, Shopify, Laravel, Next.js) থেকে স্বয়ংক্রিয়ভাবে ফ্রড চেক করতে নিচের API Key ব্যবহার করুন।
            </p>

            <div style="display: flex; flex-direction: column; gap: 1rem;">
                <div>
                    <label style="font-size: 0.85rem; color: var(--text-sub); display: block; margin-bottom: 0.5rem;">ACTIVE API KEY</label>
                    <div style="display: flex; gap: 0.75rem;">
                        <input type="text" id="user_api_key" value="<?= htmlspecialchars($userApiKey) ?>" readonly style="font-family: 'JetBrains Mono', monospace; font-size: 1.1rem; color: #818cf8; flex: 1; background: #1c233f; border: 1px solid var(--card-border); border-radius: 8px; padding: 0.75rem 1rem;">
                        <button type="button" onclick="copyToClipboard('user_api_key')" class="btn-search" style="padding: 0.75rem 1.25rem;">📋 Copy Key</button>
                    </div>
                </div>

                <div style="display: flex; gap: 1.5rem; margin-top: 1rem;">
                    <form method="POST">
                        <input type="hidden" name="action" value="rotate_api_key">
                        <button type="submit" class="btn-search" style="background: #dc2626;" onclick="return confirm('Are you sure you want to rotate your API Key? Existing integrations will need the new key.')">
                            🔄 Rotate API Key
                        </button>
                    </form>
                </div>

                <div style="margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid var(--card-border);">
                    <h3 style="font-size: 1.1rem; color: #fff; margin-bottom: 0.5rem;">API Usage Metrics</h3>
                    <p style="color: var(--text-sub); font-size: 0.9rem;">মোট রিকোয়েস্ট সম্পন্ন: <strong style="color: #fff; font-size: 1.2rem;"><?= $apiCount ?></strong></p>
                    <p style="color: var(--text-sub); font-size: 0.9rem; margin-top: 0.25rem;">API Endpoint URL: <code style="color: #38bdf8; font-family: 'JetBrains Mono', monospace;"><?= htmlspecialchars($apiBaseUrl) ?></code></p>
                </div>
            </div>
        </div>

        <div class="card" style="margin-top: 1.5rem;">
            <h3 style="font-size: 1.1rem; color: #fff; margin-bottom: 1rem;">নতুন মার্চেন্ট একাউন্ট বা লগইন</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.25rem;">
                <div style="background: #1c233f; padding: 1.25rem; border-radius: 12px; border: 1px solid var(--card-border);">
                    <h4 style="color: #e0e7ff; margin-bottom: 0.75rem;">রেজিস্টার করুন</h4>
                    <form method="POST">
                        <input type="hidden" name="action" value="register">
                        <input type="text" name="name" placeholder="নাম" required class="form-control">
                        <input type="email" name="email" placeholder="ইমেইল" required class="form-control">
                        <input type="password" name="password" placeholder="পাসওয়ার্ড" required class="form-control">
                        <button type="submit" class="btn-search" style="width: 100%; justify-content: center;">একাউন্ট তৈরি করুন</button>
                    </form>
                </div>

                <div style="background: #1c233f; padding: 1.25rem; border-radius: 12px; border: 1px solid var(--card-border);">
                    <h4 style="color: #e0e7ff; margin-bottom: 0.75rem;">Google Auth Integration</h4>
                    <p style="font-size: 0.85rem; color: var(--text-sub); margin-bottom: 1rem;">
                        Google একাউন্ট দিয়ে এক ক্লিকে ইনস্ট্যান্ট লগইন করুন।
                    </p>
                    <form method="POST">
                        <input type="hidden" name="action" value="google_auth">
                        <input type="hidden" name="google_name" value="Google Merchant">
                        <input type="hidden" name="google_email" value="google.merchant@gmail.com">
                        <button type="submit" class="btn-search" style="background: #4285F4; width: 100%; justify-content: center;">
                            <svg width="18" height="18" viewBox="0 0 24 24"><path fill="#ffffff" d="M12.24 10.285V13.4h6.887c-.58 3.407-3.41 5.86-6.887 5.86-4.14 0-7.5-3.36-7.5-7.5s3.36-7.5 7.5-7.5c1.84 0 3.51.67 4.81 1.77l2.4-2.4C17.44 1.93 15.01 1 12.24 1 6.14 1 1.2 5.94 1.2 12s4.94 11 11.04 11c6.34 0 10.54-4.46 10.54-10.74 0-.72-.08-1.42-.23-1.975H12.24z"/></svg>
                            Continue with Google
                        </button>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($activeTab === 'code_gen'): ?>
        <!-- TAB 3: CODE SNIPPETS -->
        <div class="card">
            <h2 style="font-size: 1.3rem; margin-bottom: 0.5rem; color: #fff;">Website Integration Code Snippets</h2>
            <p style="color: var(--text-sub); font-size: 0.95rem; margin-bottom: 1.25rem;">
                আপনার এক্টিভ API Key (<code style="color: #818cf8; font-family: 'JetBrains Mono', monospace;"><?= htmlspecialchars($userApiKey) ?></code>) সহ ইন্টিগ্রেশন কোড কপি করুন।
            </p>

            <div class="code-nav">
                <button type="button" class="code-tab active" onclick="showCode('php', event)">PHP / cURL</button>
                <button type="button" class="code-tab" onclick="showCode('laravel', event)">Laravel Http</button>
                <button type="button" class="code-tab" onclick="showCode('js', event)">JavaScript / Fetch</button>
                <button type="button" class="code-tab" onclick="showCode('python', event)">Python</button>
                <button type="button" class="code-tab" onclick="showCode('curl', event)">cURL</button>
            </div>

            <!-- PHP Snippet -->
            <div id="code_php" class="code-box">
                <button type="button" class="btn-copy" onclick="copySnippet('snippet_php')">📋 Copy PHP Code</button>
                <pre id="snippet_php"><?php echo htmlspecialchars(<<<PHP
<?php

\$apiKey = "{$userApiKey}";
\$phone = "01711111111";

\$url = "{$apiBaseUrl}?phone=" . urlencode(\$phone);

\$ch = curl_init();
curl_setopt(\$ch, CURLOPT_URL, \$url);
curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt(\$ch, CURLOPT_HTTPHEADER, [
    "X-API-KEY: " . \$apiKey,
    "Accept: application/json"
]);

\$response = curl_exec(\$ch);
curl_close(\$ch);

\$data = json_decode(\$response, true);
print_r(\$data);
PHP
); ?></pre>
            </div>

            <!-- Laravel Snippet -->
            <div id="code_laravel" class="code-box" style="display: none;">
                <button type="button" class="btn-copy" onclick="copySnippet('snippet_laravel')">📋 Copy Laravel Code</button>
                <pre id="snippet_laravel"><?php echo htmlspecialchars(<<<LARAVEL
use Illuminate\Support\Facades\Http;

\$response = Http::withHeaders([
    'X-API-KEY' => '{$userApiKey}',
])->get('{$apiBaseUrl}', [
    'phone' => '01711111111'
]);

\$result = \$response->json();

if (\$response->successful() && \$result['status'] === 'success') {
    \$couriers = \$result['data']['couriers'];
    \$aggregate = \$result['data']['aggregate'];
    \$reviews = \$result['data']['community_reviews'];
    
    // Process delivery statistics across all 6 couriers
}
LARAVEL
); ?></pre>
            </div>

            <!-- JS Snippet -->
            <div id="code_js" class="code-box" style="display: none;">
                <button type="button" class="btn-copy" onclick="copySnippet('snippet_js')">📋 Copy JS Code</button>
                <pre id="snippet_js"><?php echo htmlspecialchars(<<<JS
async function checkCourierFraud(phoneNumber) {
    const response = await fetch(`{$apiBaseUrl}?phone=\${phoneNumber}`, {
        method: 'GET',
        headers: {
            'X-API-KEY': '{$userApiKey}',
            'Accept': 'application/json'
        }
    });

    const result = await response.json();
    console.log('FraudShield Result:', result);
    return result;
}

// Usage
checkCourierFraud('01711111111');
JS
); ?></pre>
            </div>

            <!-- Python Snippet -->
            <div id="code_python" class="code-box" style="display: none;">
                <button type="button" class="btn-copy" onclick="copySnippet('snippet_python')">📋 Copy Python Code</button>
                <pre id="snippet_python"><?php echo htmlspecialchars(<<<PY
import requests

api_url = "{$apiBaseUrl}"
headers = {
    "X-API-KEY": "{$userApiKey}",
    "Accept": "application/json"
}
params = {
    "phone": "01711111111"
}

response = requests.get(api_url, headers=headers, params=params)
data = response.json()

print(data)
PY
); ?></pre>
            </div>

            <!-- cURL Snippet -->
            <div id="code_curl" class="code-box" style="display: none;">
                <button type="button" class="btn-copy" onclick="copySnippet('snippet_curl')">📋 Copy cURL Code</button>
                <pre id="snippet_curl"><?php echo htmlspecialchars(<<<CURL
curl -X GET "{$apiBaseUrl}?phone=01711111111" \
  -H "X-API-KEY: {$userApiKey}" \
  -H "Accept: application/json"
CURL
); ?></pre>
            </div>
        </div>
    <?php endif; ?>

</div>

<script>
function copyToClipboard(elementId) {
    const el = document.getElementById(elementId);
    el.select();
    document.execCommand('copy');
    alert('API Key copied to clipboard!');
}

function copySnippet(elementId) {
    const text = document.getElementById(elementId).innerText;
    navigator.clipboard.writeText(text).then(() => {
        alert('Code snippet copied to clipboard!');
    });
}

function showCode(lang, evt) {
    const langs = ['php', 'laravel', 'js', 'python', 'curl'];
    langs.forEach(l => {
        const box = document.getElementById('code_' + l);
        if (box) box.style.display = (l === lang) ? 'block' : 'none';
    });

    const tabs = document.querySelectorAll('.code-tab');
    tabs.forEach(t => t.classList.remove('active'));
    if (evt && evt.target) {
        evt.target.classList.add('active');
    }
}

function openReviewModal() {
    document.getElementById('reviewModal').style.display = 'flex';
}

function closeReviewModal() {
    document.getElementById('reviewModal').style.display = 'none';
}
</script>

</body>
</html>
