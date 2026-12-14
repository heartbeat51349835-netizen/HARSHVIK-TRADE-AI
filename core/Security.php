<?php
/**
 * HARSHVIK AI - Security, Validation, CSRF, Rate Limiting & File Guard
 */

declare(strict_types=1);

class Security
{
    public static function getClientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
            return $_SERVER['HTTP_CF_CONNECTING_IP'];
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function uuidv4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function sanitizeText(?string $input, int $maxLen = 1000): string
    {
        $clean = trim((string)$input);
        $clean = strip_tags($clean);
        if (mb_strlen($clean) > $maxLen) {
            $clean = mb_substr($clean, 0, $maxLen);
        }
        return $clean;
    }

    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function normalizePhoneE164(string $phone): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', trim($phone));
        if ($digits === null || $digits === '') {
            return null;
        }
        if (str_starts_with($digits, '+910') && strlen($digits) === 14) {
            $digits = '+91' . substr($digits, 4);
        } elseif (!str_starts_with($digits, '+')) {
            if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                $digits = '+91' . substr($digits, 1);
            } elseif (strlen($digits) === 10) {
                $digits = '+91' . $digits; // Default India E.164 normalization
            } else {
                $digits = '+' . ltrim($digits, '0');
            }
        }
        return preg_match('/^\+[1-9]\d{7,14}$/', $digits) ? $digits : null;
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Sliding-window rate limiter backed by MySQL.
     */
    public static function enforceRateLimit(string $rateKey, int $maxHits, int $windowSeconds): void
    {
        $now = date('Y-m-d H:i:s');
        $row = Database::fetchOne(
            'SELECT id, hit_count, window_expires_at FROM rate_limits WHERE rate_key = ?',
            [$rateKey]
        );

        if ($row === null || $row['window_expires_at'] <= $now) {
            $expires = date('Y-m-d H:i:s', time() + $windowSeconds);
            if ($row === null) {
                Database::execute(
                    'INSERT INTO rate_limits (rate_key, hit_count, window_expires_at) VALUES (?, 1, ?)',
                    [$rateKey, $expires]
                );
            } else {
                Database::execute(
                    'UPDATE rate_limits SET hit_count = 1, window_expires_at = ? WHERE id = ?',
                    [$expires, $row['id']]
                );
            }
            return;
        }

        if ((int)$row['hit_count'] >= $maxHits) {
            Response::error('Too many requests. Please wait before trying again.', 429, 'RATE_LIMITED');
        }

        Database::execute('UPDATE rate_limits SET hit_count = hit_count + 1 WHERE id = ?', [$row['id']]);
    }

    /**
     * Validate uploaded chart screenshot securely (PNG, JPG, JPEG, WEBP).
     * Verifies MIME via finfo + getimagesize + size limit.
     */
    public static function validateChartUpload(array $file, int $maxBytes = 8388608): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            Response::error('Invalid or failed file upload.', 400, 'UPLOAD_FAILED');
        }
        if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
            Response::error('Chart image exceeds maximum allowed size (8 MB).', 400, 'FILE_TOO_LARGE');
        }

        $tmpPath = $file['tmp_name'];
        if (!is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            Response::error('Uploaded file missing.', 400, 'UPLOAD_MISSING');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        $allowedMimes = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];
        if (!isset($allowedMimes[$mime])) {
            Response::error('Unsupported image format. Only PNG, JPG, JPEG, and WEBP are allowed.', 415, 'INVALID_IMAGE_TYPE');
        }

        $imgInfo = @getimagesize($tmpPath);
        if ($imgInfo === false || $imgInfo[0] < 120 || $imgInfo[1] < 120) {
            Response::error('Chart screenshot resolution is too low or unreadable. Upload a clear chart image.', 422, 'LOW_RESOLUTION');
        }

        return [
            'mime' => $mime,
            'ext' => $allowedMimes[$mime],
            'width' => (int)$imgInfo[0],
            'height' => (int)$imgInfo[1],
            'size' => (int)$file['size'],
            'sha256' => hash_file('sha256', $tmpPath),
        ];
    }

    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Response::error('Malformed JSON request body.', 400, 'INVALID_JSON');
        }
        return $decoded;
    }
}
