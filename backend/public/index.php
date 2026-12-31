<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/Http.php';
require dirname(__DIR__) . '/src/Database.php';
require dirname(__DIR__) . '/src/TelegramBot.php';
require dirname(__DIR__) . '/src/RedPacketService.php';
require dirname(__DIR__) . '/src/AutoRedPacketService.php';

use Airphone\Database;
use Airphone\Http;
use Airphone\TelegramBot;
use Airphone\RedPacketService;

try {
    $db = Database::connect();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    if ($method === 'GET' && $path === '/health/live') {
        Http::json(['status' => 'ok', 'service' => 'airphone-api']);
    }
    if ($method === 'GET' && $path === '/health/ready') {
        $db->query('SELECT 1');
        Http::json(['status' => 'ready', 'database' => 'ok']);
    }

    if ($method === 'POST' && preg_match('#^/telegram/webhook/([A-Za-z0-9_-]{20,128})$#', $path, $m)) {
        $raw = file_get_contents('php://input') ?: '';
        $headerSecret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
        $bot = TelegramBot::authenticateWebhook($db, $m[1], $headerSecret);
        $update = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        (new TelegramBot($db, $bot))->handle($update);
        Http::json(['ok' => true]);
    }

    Http::json(['error' => 'not_found'], 404);
} catch (Throwable $e) {
    error_log((string)$e);
    Http::json(['error' => 'internal_error'], 500);
}
