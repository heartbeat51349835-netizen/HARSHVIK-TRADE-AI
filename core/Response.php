<?php
/**
 * HARSHVIK AI - JSON Response Helper
 */

declare(strict_types=1);

class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Robots-Tag: noindex, nofollow');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function success(mixed $data = null, string $message = 'OK', int $status = 200): never
    {
        self::json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    public static function error(string $message, int $status = 400, string $code = 'ERROR', mixed $details = null): never
    {
        self::json([
            'success' => false,
            'error_code' => $code,
            'message' => $message,
            'details' => $details,
        ], $status);
    }
}
