<?php
/**
 * HARSHVIK AI - REST API Front Controller
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once ROOT_PATH . '/core/Database.php';
require_once ROOT_PATH . '/core/Response.php';
require_once ROOT_PATH . '/core/Security.php';
require_once ROOT_PATH . '/core/AuditLogger.php';
require_once ROOT_PATH . '/core/Auth.php';
require_once ROOT_PATH . '/core/AccessControlService.php';
require_once ROOT_PATH . '/core/EntitlementService.php';
require_once ROOT_PATH . '/core/SchemaHelper.php';

require_once ROOT_PATH . '/services/SmsOtpService.php';
require_once ROOT_PATH . '/services/GoogleOAuthService.php';
require_once ROOT_PATH . '/services/RazorpayService.php';
require_once ROOT_PATH . '/services/GeminiService.php';
require_once ROOT_PATH . '/services/OpenAIService.php';
require_once ROOT_PATH . '/services/MarketDataService.php';
require_once ROOT_PATH . '/services/SignalEngineService.php';
require_once ROOT_PATH . '/services/LiveMessagingService.php';
require_once ROOT_PATH . '/services/WebPushService.php';
require_once ROOT_PATH . '/services/NotificationService.php';
require_once ROOT_PATH . '/services/BrokerAdapterInterface.php';
require_once ROOT_PATH . '/services/InternalDemoBrokerAdapter.php';
require_once ROOT_PATH . '/services/DemoTradingService.php';

require_once __DIR__ . '/routes_auth.php';
require_once __DIR__ . '/routes_billing.php';
require_once __DIR__ . '/routes_ai.php';
require_once __DIR__ . '/routes_trading.php';
require_once __DIR__ . '/routes_admin.php';
require_once __DIR__ . '/routes_webhooks.php';
require_once __DIR__ . '/routes_terminal.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === '') {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $route = trim(preg_replace('#^/api/?#', '', $uri), '/');
}

try {
    if ($route === 'health') {
        Response::success(['status' => 'healthy', 'platform' => 'HARSHVIK GROUP', 'time' => gmdate('c')]);
    }

    if (handle_auth_routes($method, $route)) {
        exit;
    }
    if (handle_billing_routes($method, $route)) {
        exit;
    }
    if (handle_ai_routes($method, $route)) {
        exit;
    }
    if (handle_trading_routes($method, $route)) {
        exit;
    }
    if (handle_admin_routes($method, $route)) {
        exit;
    }
    if (handle_webhook_routes($method, $route)) {
        exit;
    }
    if (handle_terminal_routes($method, $route)) {
        exit;
    }

    Response::error("API endpoint '/api/{$route}' not found.", 404, 'ROUTE_NOT_FOUND');
} catch (PDOException $e) {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $driverCode = isset($e->errorInfo[1]) ? (string)$e->errorInfo[1] : 'unknown';
    error_log(sprintf('HARSHVIK DB error SQLSTATE[%s] code=%s', $sqlState, $driverCode));
    Response::error('Database connection or query error. Verify .env database configuration and schema installation.', 503, 'DB_ERROR');
} catch (Throwable $e) {
    error_log('HARSHVIK API error [' . get_class($e) . ']');
    $isProd = (hv_config()['app']['env'] ?? 'production') === 'production';
    $msg = $isProd ? 'Internal server error.' : ('Internal server error: ' . $e->getMessage());
    Response::error($msg, 500, 'SERVER_ERROR');
}
