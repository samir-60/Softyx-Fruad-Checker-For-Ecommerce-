<?php

/**
 * Pure PHP Dependency-Free Database Manager (JSON Storage)
 * Supports User Accounts, API Logs, and Community Fraud Reviews.
 */
class AppDatabase
{
    private static string $filePath = __DIR__ . '/storage/db.json';

    private static function loadData(): array
    {
        $dir = __DIR__ . '/storage';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (!file_exists(self::$filePath)) {
            $initial = [
                'users' => [],
                'api_logs' => [],
                'reviews' => [],
                'auto_id' => 1,
                'review_auto_id' => 1,
            ];
            // Seed a few initial demo reviews
            $initial['reviews'] = [
                [
                    'id' => 1,
                    'phone' => '01725198663',
                    'user_id' => 1,
                    'store_name' => 'Tech BD E-Store',
                    'tag' => 'good_buyer',
                    'rating' => 5,
                    'comment' => 'Regular good customer. Received 3 parcels with 100% COD payment on time.',
                    'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
                ],
                [
                    'id' => 2,
                    'phone' => '01711111111',
                    'user_id' => 1,
                    'store_name' => 'Fashion House Dhaka',
                    'tag' => 'fake_order',
                    'rating' => 1,
                    'comment' => 'Ordered high value apparel via COD but phone was switched off during rider delivery.',
                    'created_at' => date('Y-m-d H:i:s', strtotime('-5 days')),
                ]
            ];
            $initial['review_auto_id'] = 3;
            file_put_contents(self::$filePath, json_encode($initial, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return $initial;
        }

        $content = file_get_contents(self::$filePath);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            $data = ['users' => [], 'api_logs' => [], 'reviews' => [], 'auto_id' => 1, 'review_auto_id' => 1];
        }
        if (!isset($data['reviews'])) {
            $data['reviews'] = [];
            $data['review_auto_id'] = 1;
        }
        return $data;
    }

    private static function saveData(array $data): void
    {
        file_put_contents(self::$filePath, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public static function createUser(string $name, string $email, ?string $password = null, ?string $googleId = null): array
    {
        $data = self::loadData();
        $id = $data['auto_id']++;
        $apiKey = 'fc_live_' . bin2hex(random_bytes(16));
        $passwordHash = $password ? password_hash($password, PASSWORD_BCRYPT) : null;

        $newUser = [
            'id' => $id,
            'name' => $name,
            'email' => strtolower(trim($email)),
            'password_hash' => $passwordHash,
            'google_id' => $googleId,
            'api_key' => $apiKey,
            'created_at' => date('Y-m-d H:i:s')
        ];

        $data['users'][] = $newUser;
        self::saveData($data);

        return $newUser;
    }

    public static function getUserByEmail(string $email): ?array
    {
        $data = self::loadData();
        $cleanEmail = strtolower(trim($email));
        foreach ($data['users'] as $user) {
            if ($user['email'] === $cleanEmail) {
                return $user;
            }
        }
        return null;
    }

    public static function getUserById(int $id): ?array
    {
        $data = self::loadData();
        foreach ($data['users'] as $user) {
            if ((int)$user['id'] === $id) {
                return $user;
            }
        }
        return null;
    }

    public static function getUserByApiKey(string $apiKey): ?array
    {
        $data = self::loadData();
        $cleanKey = trim($apiKey);
        foreach ($data['users'] as $user) {
            if ($user['api_key'] === $cleanKey) {
                return $user;
            }
        }
        return null;
    }

    public static function rotateApiKey(int $userId): string
    {
        $data = self::loadData();
        $newApiKey = 'fc_live_' . bin2hex(random_bytes(16));
        foreach ($data['users'] as &$user) {
            if ((int)$user['id'] === $userId) {
                $user['api_key'] = $newApiKey;
                break;
            }
        }
        self::saveData($data);
        return $newApiKey;
    }

    public static function logApiRequest(int $userId, string $phone, string $status): void
    {
        $data = self::loadData();
        $data['api_logs'][] = [
            'id' => count($data['api_logs']) + 1,
            'user_id' => $userId,
            'phone' => $phone,
            'status' => $status,
            'created_at' => date('Y-m-d H:i:s')
        ];
        self::saveData($data);
    }

    public static function getUserRequestCount(int $userId): int
    {
        $data = self::loadData();
        $count = 0;
        foreach ($data['api_logs'] as $log) {
            if ((int)$log['user_id'] === $userId) {
                $count++;
            }
        }
        return $count;
    }

    public static function addCommunityReview(string $phone, ?int $userId, string $storeName, string $tag, string $comment, int $rating = 5): array
    {
        $data = self::loadData();
        $id = $data['review_auto_id'] ?? (count($data['reviews']) + 1);
        $data['review_auto_id'] = $id + 1;

        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($cleanPhone, '880')) {
            $cleanPhone = substr($cleanPhone, 2);
        }

        $newReview = [
            'id' => $id,
            'phone' => $cleanPhone,
            'user_id' => $userId,
            'store_name' => htmlspecialchars(trim($storeName ?: 'Verified Merchant')),
            'tag' => htmlspecialchars(trim($tag ?: 'general')),
            'rating' => max(1, min(5, (int)$rating)),
            'comment' => htmlspecialchars(trim($comment)),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $data['reviews'][] = $newReview;
        self::saveData($data);

        return $newReview;
    }

    public static function getCommunityReviews(string $phone): array
    {
        $data = self::loadData();
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($cleanPhone, '880')) {
            $cleanPhone = substr($cleanPhone, 2);
        }

        $results = [];
        foreach ($data['reviews'] as $review) {
            if ($review['phone'] === $cleanPhone) {
                $results[] = $review;
            }
        }

        // Return latest first
        usort($results, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
        return $results;
    }

    public static function getAllCommunityReviews(int $limit = 20): array
    {
        $data = self::loadData();
        $results = $data['reviews'];
        usort($results, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
        return array_slice($results, 0, $limit);
    }
}
