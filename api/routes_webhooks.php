<?php
/**
 * HARSHVIK GROUP - Verified External Messaging Webhooks
 * Routes:
 * - POST /api/webhooks/telegram
 * - GET|POST /api/webhooks/whatsapp
 */

declare(strict_types=1);

function handle_webhook_routes(string $method, string $route): bool
{
    if (!str_starts_with($route, 'webhooks/')) {
        return false;
    }

    if ($route === 'webhooks/telegram' && $method === 'POST') {
        $headerSecret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null;
        if (!LiveMessagingService::verifyTelegramWebhookSecret(is_string($headerSecret) ? $headerSecret : null)) {
            Response::error('Invalid Telegram webhook secret token.', 403, 'WEBHOOK_FORBIDDEN');
        }
        $body = Security::readJsonBody();
        $res = LiveMessagingService::ingestTelegramUpdate($body);
        if (empty($res['ok']) && !empty($res['unauthorized'])) {
            Response::success(['accepted' => false, 'reason' => $res['reason']]);
        }
        Response::success($res);
    }

    if ($route === 'webhooks/whatsapp' && $method === 'GET') {
        require_once dirname(__DIR__) . '/config/config.php';
        $verifyToken = trim((string)(hv_config()['whatsapp']['verify_token'] ?? ''));
        $mode = (string)($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '');
        $token = (string)($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
        $challenge = (string)($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');

        if ($verifyToken !== '' && $mode === 'subscribe' && hash_equals($verifyToken, $token)) {
            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: text/plain; charset=utf-8');
                header('X-Robots-Tag: noindex, nofollow');
            }
            echo $challenge;
            exit;
        }
        Response::error('WhatsApp webhook verification failed.', 403, 'WEBHOOK_VERIFY_FAILED');
    }

    if ($route === 'webhooks/whatsapp' && $method === 'POST') {
        $rawBody = (string)file_get_contents('php://input');
        $sigHeader = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null;
        if (!LiveMessagingService::verifyWhatsAppSignature($rawBody, is_string($sigHeader) ? $sigHeader : null)) {
            Response::error('Invalid WhatsApp webhook signature.', 403, 'INVALID_SIGNATURE');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            Response::error('Malformed WhatsApp webhook payload.', 400, 'INVALID_JSON');
        }
        $res = LiveMessagingService::ingestWhatsAppWebhook($payload);
        Response::success($res);
    }

    return false;
}
