<?php
/**
 * HARSHVIK AI - Google OAuth 2.0 Service
 */

declare(strict_types=1);

class GoogleOAuthService
{
    public static function isConfigured(): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];
        return !empty($g['client_id']) && !empty($g['client_secret']) && !empty($g['redirect_uri']);
    }

    public static function getAuthorizationUrl(string $state): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];
        $params = [
            'client_id' => $g['client_id'],
            'redirect_uri' => $g['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'online',
            'prompt' => 'select_account',
            'state' => $state,
        ];
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    public static function exchangeCodeForProfile(string $code): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => $g['client_id'],
                'client_secret' => $g['client_secret'],
                'redirect_uri' => $g['redirect_uri'],
                'grant_type' => 'authorization_code',
            ]),
        ]);
        $tokenResp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || $tokenResp === false) {
            Response::error('Google OAuth token exchange failed.', 502, 'GOOGLE_TOKEN_ERROR');
        }
        $tokenData = json_decode($tokenResp, true);
        if (empty($tokenData['access_token'])) {
            Response::error('Google access token missing.', 502, 'GOOGLE_TOKEN_MISSING');
        }

        // Fetch verified userinfo
        $ch2 = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokenData['access_token']],
        ]);
        $userResp = curl_exec($ch2);
        $httpCode2 = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        curl_close($ch2);

        if ($httpCode2 !== 200 || $userResp === false) {
            Response::error('Unable to fetch Google user profile.', 502, 'GOOGLE_USERINFO_ERROR');
        }

        $profile = json_decode($userResp, true);
        if (empty($profile['sub']) || empty($profile['email']) || empty($profile['email_verified'])) {
            Response::error('Verified Google account email is required.', 403, 'GOOGLE_UNVERIFIED_EMAIL');
        }

        return [
            'sub' => (string)$profile['sub'],
            'email' => strtolower(trim((string)$profile['email'])),
            'name' => Security::sanitizeText($profile['name'] ?? 'HARSHVIK Trader', 120),
            'picture' => filter_var($profile['picture'] ?? '', FILTER_VALIDATE_URL) ?: null,
        ];
    }
}
