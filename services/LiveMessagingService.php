<?php
/**
 * HARSHVIK GROUP - Authorized Telegram & WhatsApp Business Cloud API Ingestion Service
 * Supports Telegram Private Channel/Group + Telegram Bot + WhatsApp Cloud API webhooks,
 * strict origin validation, deduplication, secure media storage, and opt-in outbound publishing.
 */

declare(strict_types=1);

class LiveMessagingService
{
    private const MAX_MEDIA_BYTES = 12582912; // 12 MB

    public static function ensureSignalsMediaDir(): string
    {
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'signals';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    public static function storeUploadedSignalImage(array $file): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $cfg = hv_config();
        $meta = Security::validateChartUpload($file, (int)$cfg['app']['max_upload_bytes']);
        $dir = self::ensureSignalsMediaDir();
        $rel = 'signals' . DIRECTORY_SEPARATOR . gmdate('Ym') . '_' . bin2hex(random_bytes(10)) . '.' . $meta['ext'];
        $abs = UPLOAD_PATH . DIRECTORY_SEPARATOR . $rel;
        if (!@move_uploaded_file($file['tmp_name'], $abs)) {
            if (!@copy($file['tmp_name'], $abs)) {
                Response::error('Failed to persist uploaded signal chart screenshot.', 500, 'MEDIA_STORE_FAILED');
            }
        }
        return [
            'rel_path' => str_replace('\\', '/', $rel),
            'mime' => $meta['mime'],
        ];
    }

    public static function getTelegramConnectionStatus(): array
    {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $tg = hv_config()['telegram'] ?? [];
        $token = trim((string)($tg['bot_token'] ?? ''));
        $hasToken = ($token !== '');
        $hasWebhookSecret = trim((string)($tg['webhook_secret'] ?? '')) !== '';

        $receivedCount = (int)(Database::fetchOne(
            "SELECT COUNT(*) AS c FROM live_signal_messages WHERE origin_label = 'TELEGRAM'"
        )['c'] ?? 0);
        $lastMsg = Database::fetchOne(
            "SELECT external_timestamp, created_at, source_type, source_name FROM live_signal_messages WHERE origin_label = 'TELEGRAM' ORDER BY id DESC LIMIT 1"
        );
        $sources = Database::fetchAll(
            "SELECT uuid, provider, source_name, external_source_id, is_enabled, last_event_at, last_status, last_error
             FROM signal_sources WHERE provider IN ('telegram_channel', 'telegram_bot') ORDER BY id DESC"
        );

        $botInfo = null;
        $webhookInfo = null;
        $apiReachable = false;
        $apiError = '';
        if ($hasToken) {
            $me = self::telegramApiCall($token, 'getMe');
            if ($me['ok'] && !empty($me['data']['result'])) {
                $apiReachable = true;
                $res = $me['data']['result'];
                $botInfo = [
                    'username' => '@' . (string)($res['username'] ?? ''),
                    'first_name' => (string)($res['first_name'] ?? ''),
                ];
            } else {
                $apiError = $me['error'] ?: 'Unable to verify Telegram bot token.';
            }

            $wh = self::telegramApiCall($token, 'getWebhookInfo');
            if ($wh['ok'] && !empty($wh['data']['result'])) {
                $wr = $wh['data']['result'];
                $webhookInfo = [
                    'url_configured' => trim((string)($wr['url'] ?? '')) !== '',
                    'pending_update_count' => (int)($wr['pending_update_count'] ?? 0),
                    'last_error_message' => (string)($wr['last_error_message'] ?? ''),
                ];
            }
        }

        // Strict honesty rule: ACTIVE_VERIFIED requires at least 1 real received message
        $status = 'NOT_CONFIGURED';
        if ($hasToken && $receivedCount > 0 && $apiReachable) {
            $status = 'ACTIVE_VERIFIED';
        } elseif ($hasToken && $apiReachable) {
            $status = 'AWAITING_TEST_MESSAGE';
        } elseif ($hasToken) {
            $status = 'ERROR';
        }

        return [
            'status' => $status,
            'bot_token_configured' => $hasToken,
            'webhook_secret_configured' => $hasWebhookSecret,
            'api_reachable' => $apiReachable,
            'api_error' => $apiError,
            'bot_info' => $botInfo,
            'webhook_info' => $webhookInfo,
            'messages_received' => $receivedCount,
            'last_received_at' => $lastMsg ? ($lastMsg['external_timestamp'] ?: $lastMsg['created_at']) : null,
            'sources' => $sources,
        ];
    }

    public static function getWhatsAppConnectionStatus(): array
    {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $wa = hv_config()['whatsapp'] ?? [];
        $hasToken = trim((string)($wa['api_token'] ?? '')) !== '';
        $hasPhoneId = trim((string)($wa['phone_number_id'] ?? '')) !== '';
        $hasVerifyToken = trim((string)($wa['verify_token'] ?? '')) !== '';
        $hasAppSecret = trim((string)($wa['app_secret'] ?? '')) !== '';

        $receivedCount = (int)(Database::fetchOne(
            "SELECT COUNT(*) AS c FROM live_signal_messages WHERE origin_label = 'WHATSAPP'"
        )['c'] ?? 0);
        $lastMsg = Database::fetchOne(
            "SELECT external_timestamp, created_at, source_name FROM live_signal_messages WHERE origin_label = 'WHATSAPP' ORDER BY id DESC LIMIT 1"
        );
        $sources = Database::fetchAll(
            "SELECT uuid, provider, source_name, external_source_id, is_enabled, last_event_at, last_status, last_error
             FROM signal_sources WHERE provider = 'whatsapp' ORDER BY id DESC"
        );

        $status = 'NOT_CONFIGURED';
        if ($hasToken && $hasPhoneId && $hasVerifyToken && $receivedCount > 0) {
            $status = 'ACTIVE_VERIFIED';
        } elseif ($hasVerifyToken && ($hasPhoneId || !empty($sources))) {
            $status = 'AWAITING_TEST_MESSAGE';
        }

        return [
            'status' => $status,
            'api_token_configured' => $hasToken,
            'phone_number_id_configured' => $hasPhoneId,
            'verify_token_configured' => $hasVerifyToken,
            'app_secret_configured' => $hasAppSecret,
            'messages_received' => $receivedCount,
            'last_received_at' => $lastMsg ? ($lastMsg['external_timestamp'] ?: $lastMsg['created_at']) : null,
            'sources' => $sources,
        ];
    }

    public static function verifyTelegramWebhookSecret(?string $headerSecret): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $expected = trim((string)(hv_config()['telegram']['webhook_secret'] ?? ''));
        if ($expected === '') {
            return true;
        }
        return is_string($headerSecret) && hash_equals($expected, trim($headerSecret));
    }

    public static function ingestTelegramUpdate(array $update): array
    {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $tgCfg = hv_config()['telegram'] ?? [];
        $token = trim((string)($tgCfg['bot_token'] ?? ''));

        $post = $update['channel_post']
            ?? $update['edited_channel_post']
            ?? $update['message']
            ?? $update['edited_message']
            ?? null;

        if (!is_array($post) || empty($post['chat']) || !isset($post['message_id'])) {
            return ['ok' => true, 'ignored' => true, 'reason' => 'Unsupported or empty Telegram update type.'];
        }

        $chat = $post['chat'];
        $chatId = (string)($chat['id'] ?? '');
        $chatType = strtolower((string)($chat['type'] ?? 'private'));
        $chatUsername = !empty($chat['username']) ? ('@' . ltrim((string)$chat['username'], '@')) : '';
        $messageId = (string)$post['message_id'];

        $sourceType = in_array($chatType, ['channel', 'group', 'supergroup'], true)
            ? 'telegram_channel'
            : 'telegram_bot';

        $matchedSource = self::authorizeTelegramSource($sourceType, $chatId, $chatUsername, (string)($tgCfg['allowed_chat_ids'] ?? ''));
        if ($matchedSource === false) {
            self::logIntegrationEvent('live_signals_telegram', 'telegram', 'unauthorized_chat_' . $chatId);
            return ['ok' => false, 'unauthorized' => true, 'reason' => 'Telegram source is not authorized in Admin Source Manager.'];
        }

        $dedupeKey = 'tg:' . $chatId . ':' . $messageId;
        $dup = Database::fetchOne('SELECT id, uuid FROM live_signal_messages WHERE dedupe_key = ? LIMIT 1', [$dedupeKey]);
        if ($dup !== null) {
            return ['ok' => true, 'duplicate' => true, 'uuid' => $dup['uuid']];
        }

        $text = (string)($post['text'] ?? '');
        $caption = (string)($post['caption'] ?? '');
        if ($text === '' && $caption === '' && empty($post['photo']) && empty($post['document']) && empty($post['video']) && empty($post['audio'])) {
            return ['ok' => true, 'ignored' => true, 'reason' => 'Service event without displayable content.'];
        }

        $from = is_array($post['from'] ?? null) ? $post['from'] : [];
        $senderName = trim((string)(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')));
        if ($senderName === '') {
            $senderName = trim((string)($post['author_signature'] ?? $chat['title'] ?? ($from['username'] ?? 'Telegram')));
        }
        $senderHandle = !empty($from['username']) ? ('@' . $from['username']) : ($chatUsername ?: $chatId);
        $sourceName = is_array($matchedSource) && !empty($matchedSource['source_name'])
            ? (string)$matchedSource['source_name']
            : (string)($chat['title'] ?? ($sourceType === 'telegram_bot' ? 'Telegram Bot Direct' : 'Telegram Channel'));

        $media = self::extractTelegramMedia($post, $token);
        $extTs = isset($post['date']) ? gmdate('Y-m-d H:i:s', (int)$post['date']) : gmdate('Y-m-d H:i:s');

        $uuid = Security::uuidv4();
        Database::insert(
            'INSERT INTO live_signal_messages (
                uuid, source_type, origin_label, source_id, source_name, external_chat_id, external_message_id,
                dedupe_key, sender_name, sender_handle, message_text, caption_text,
                media_type, media_mime, media_filename, media_local_path, external_timestamp, raw_payload_json
            ) VALUES (?, ?, "TELEGRAM", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $sourceType,
                is_array($matchedSource) ? (int)$matchedSource['id'] : null,
                Security::sanitizeText($sourceName, 120),
                $chatId,
                $messageId,
                $dedupeKey,
                Security::sanitizeText($senderName, 120),
                Security::sanitizeText($senderHandle, 120),
                $text !== '' ? $text : null,
                $caption !== '' ? $caption : null,
                $media['media_type'],
                $media['media_mime'],
                $media['media_filename'],
                $media['media_local_path'],
                $extTs,
                json_encode($post, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]
        );

        if (is_array($matchedSource) && !empty($matchedSource['id'])) {
            Database::execute(
                'UPDATE signal_sources SET last_event_at = ?, last_status = "active", last_error = NULL WHERE id = ?',
                [$extTs, (int)$matchedSource['id']]
            );
        }

        return ['ok' => true, 'uuid' => $uuid, 'source_type' => $sourceType];
    }

    public static function syncTelegramUpdates(): array
    {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $token = trim((string)(hv_config()['telegram']['bot_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'message' => 'TELEGRAM_BOT_TOKEN is not configured in server .env.'];
        }

        $offsetRow = Database::fetchOne(
            'SELECT setting_value FROM website_settings WHERE setting_key = "telegram_last_update_id" LIMIT 1'
        );
        $offset = isset($offsetRow['setting_value']) && is_numeric($offsetRow['setting_value'])
            ? ((int)$offsetRow['setting_value'] + 1)
            : 0;

        $params = [
            'limit' => 50,
            'timeout' => 0,
            'allowed_updates' => json_encode(['message', 'edited_message', 'channel_post', 'edited_channel_post']),
        ];
        if ($offset > 0) {
            $params['offset'] = $offset;
        }

        $res = self::telegramApiCall($token, 'getUpdates', $params);
        if (!$res['ok']) {
            self::logIntegrationEvent('live_signals_telegram', 'telegram', $res['error']);
            return ['ok' => false, 'message' => $res['error'] ?: 'Telegram getUpdates failed.'];
        }

        $updates = is_array($res['data']['result'] ?? null) ? $res['data']['result'] : [];
        $ingested = 0;
        $duplicates = 0;
        $ignored = 0;
        $maxUpdateId = $offset > 0 ? ($offset - 1) : 0;

        // First-time sync rule: never backfill ancient unrequested backlog (>24h old) when offset=0
        $cutoff = time() - 86400;
        foreach ($updates as $u) {
            if (!is_array($u) || !isset($u['update_id'])) {
                continue;
            }
            $uid = (int)$u['update_id'];
            if ($uid > $maxUpdateId) {
                $maxUpdateId = $uid;
            }
            $post = $u['channel_post'] ?? $u['edited_channel_post'] ?? $u['message'] ?? $u['edited_message'] ?? null;
            if ($offset === 0 && is_array($post) && isset($post['date']) && (int)$post['date'] < $cutoff) {
                $ignored++;
                continue;
            }
            $r = self::ingestTelegramUpdate($u);
            if (!empty($r['duplicate'])) {
                $duplicates++;
            } elseif (!empty($r['ignored']) || empty($r['ok'])) {
                $ignored++;
            } else {
                $ingested++;
            }
        }

        if ($maxUpdateId > 0) {
            Database::execute(
                'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES ("telegram_last_update_id", ?, "signals")
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [(string)$maxUpdateId]
            );
        }

        return [
            'ok' => true,
            'updates_fetched' => count($updates),
            'ingested' => $ingested,
            'duplicates' => $duplicates,
            'ignored' => $ignored,
        ];
    }

    public static function verifyWhatsAppSignature(string $rawBody, ?string $signatureHeader): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $appSecret = trim((string)(hv_config()['whatsapp']['app_secret'] ?? ''));
        if ($appSecret === '') {
            return true;
        }
        if (!is_string($signatureHeader) || !str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);
        return hash_equals($expected, trim($signatureHeader));
    }

    public static function ingestWhatsAppWebhook(array $payload): array
    {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $waCfg = hv_config()['whatsapp'] ?? [];
        $token = trim((string)($waCfg['api_token'] ?? ''));
        $cfgPhoneId = trim((string)($waCfg['phone_number_id'] ?? ''));
        $graphVer = trim((string)($waCfg['graph_version'] ?? 'v21.0')) ?: 'v21.0';

        $ingested = 0;
        $duplicates = 0;
        $unauthorized = 0;

        foreach ((array)($payload['entry'] ?? []) as $entry) {
            foreach ((array)($entry['changes'] ?? []) as $change) {
                $val = $change['value'] ?? null;
                if (!is_array($val) || empty($val['messages']) || !is_array($val['messages'])) {
                    continue;
                }
                $metaPhoneId = (string)($val['metadata']['phone_number_id'] ?? '');
                $displayPhone = (string)($val['metadata']['display_phone_number'] ?? '');

                $matchedSource = self::authorizeWhatsAppSource($metaPhoneId, $cfgPhoneId);
                if ($matchedSource === false) {
                    $unauthorized++;
                    self::logIntegrationEvent('live_signals_whatsapp', 'whatsapp', 'unauthorized_phone_id_' . $metaPhoneId);
                    continue;
                }

                $contactsMap = [];
                foreach ((array)($val['contacts'] ?? []) as $c) {
                    if (!empty($c['wa_id'])) {
                        $contactsMap[(string)$c['wa_id']] = (string)($c['profile']['name'] ?? '');
                    }
                }

                foreach ($val['messages'] as $msg) {
                    if (!is_array($msg) || empty($msg['id'])) {
                        continue;
                    }
                    $wamid = (string)$msg['id'];
                    $from = (string)($msg['from'] ?? '');
                    $dedupeKey = 'wa:' . ($metaPhoneId ?: 'default') . ':' . $wamid;

                    $dup = Database::fetchOne('SELECT id FROM live_signal_messages WHERE dedupe_key = ? LIMIT 1', [$dedupeKey]);
                    if ($dup !== null) {
                        $duplicates++;
                        continue;
                    }

                    $msgType = strtolower((string)($msg['type'] ?? 'text'));
                    $textBody = '';
                    $caption = '';
                    $mediaType = 'none';
                    $mediaMime = null;
                    $mediaFilename = null;
                    $mediaLocalPath = null;

                    if ($msgType === 'text') {
                        $textBody = (string)($msg['text']['body'] ?? '');
                    } elseif (in_array($msgType, ['image', 'document', 'video', 'audio'], true)) {
                        $mediaObj = is_array($msg[$msgType] ?? null) ? $msg[$msgType] : [];
                        $caption = (string)($mediaObj['caption'] ?? '');
                        $mediaType = $msgType;
                        $mediaMime = isset($mediaObj['mime_type']) ? Security::sanitizeText((string)$mediaObj['mime_type'], 96) : null;
                        $mediaFilename = isset($mediaObj['filename']) ? Security::sanitizeText((string)$mediaObj['filename'], 180) : null;
                        if (!empty($mediaObj['id']) && $token !== '') {
                            $dl = self::downloadWhatsAppMedia((string)$mediaObj['id'], $token, $graphVer, $mediaMime);
                            if ($dl !== null) {
                                $mediaLocalPath = $dl['rel_path'];
                                $mediaMime = $dl['mime'] ?: $mediaMime;
                            }
                        }
                    } else {
                        $textBody = '[' . strtoupper($msgType) . ' message received]';
                    }

                    $senderName = $contactsMap[$from] ?? ($from ?: 'WhatsApp Sender');
                    $senderHandle = $from !== '' ? ('+' . ltrim($from, '+')) : $displayPhone;
                    $sourceName = is_array($matchedSource) && !empty($matchedSource['source_name'])
                        ? (string)$matchedSource['source_name']
                        : ($displayPhone !== '' ? ('WhatsApp ' . $displayPhone) : 'WhatsApp Business Cloud');
                    $extTs = isset($msg['timestamp']) ? gmdate('Y-m-d H:i:s', (int)$msg['timestamp']) : gmdate('Y-m-d H:i:s');

                    Database::insert(
                        'INSERT INTO live_signal_messages (
                            uuid, source_type, origin_label, source_id, source_name, external_chat_id, external_message_id,
                            dedupe_key, sender_name, sender_handle, message_text, caption_text,
                            media_type, media_mime, media_filename, media_local_path, external_timestamp, raw_payload_json
                        ) VALUES (?, "whatsapp", "WHATSAPP", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            Security::uuidv4(),
                            is_array($matchedSource) ? (int)$matchedSource['id'] : null,
                            Security::sanitizeText($sourceName, 120),
                            $metaPhoneId ?: $from,
                            $wamid,
                            $dedupeKey,
                            Security::sanitizeText($senderName, 120),
                            Security::sanitizeText($senderHandle, 120),
                            $textBody !== '' ? $textBody : null,
                            $caption !== '' ? $caption : null,
                            $mediaType,
                            $mediaMime,
                            $mediaFilename,
                            $mediaLocalPath,
                            $extTs,
                            json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ]
                    );

                    if (is_array($matchedSource) && !empty($matchedSource['id'])) {
                        Database::execute(
                            'UPDATE signal_sources SET last_event_at = ?, last_status = "active", last_error = NULL WHERE id = ?',
                            [$extTs, (int)$matchedSource['id']]
                        );
                    }
                    $ingested++;
                }
            }
        }

        return [
            'ok' => true,
            'ingested' => $ingested,
            'duplicates' => $duplicates,
            'unauthorized' => $unauthorized,
        ];
    }

    /**
     * Future-ready opt-in external publishing when an admin explicitly selects destinations.
     * Never fires unless targets['telegram'] or targets['whatsapp'] is explicitly true.
     */
    public static function broadcastAdminSignal(array $signalRow, array $targets): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $results = [];
        $dir = strtoupper((string)($signalRow['signal_classification'] ?? $signalRow['direction'] ?? 'BUY'));
        $tps = array_values(array_filter([
            $signalRow['take_profit_1'] ?? null,
            $signalRow['take_profit_2'] ?? null,
            $signalRow['take_profit_3'] ?? null,
        ]));
        $text = sprintf(
            "HARSHVIK GROUP SIGNAL (ADMIN)\n%s %s (%s)\nEntry: %s\nStop Loss: %s\nTake Profit: %s%s%s",
            $signalRow['instrument'],
            $dir,
            $signalRow['timeframe'],
            $signalRow['entry_zone'] ?: ($signalRow['entry_price'] ?: '—'),
            $signalRow['stop_loss'] ?: '—',
            !empty($tps) ? implode(' / ', $tps) : '—',
            !empty($signalRow['formatted_message']) ? ("\n\nAnalysis: " . $signalRow['formatted_message']) : '',
            !empty($signalRow['risk_note']) ? ("\nRisk Note: " . $signalRow['risk_note']) : ''
        );

        if (!empty($targets['telegram'])) {
            $token = trim((string)(hv_config()['telegram']['bot_token'] ?? ''));
            $chatRow = Database::fetchOne(
                "SELECT external_source_id FROM signal_sources WHERE provider = 'telegram_channel' AND is_enabled = 1 ORDER BY id ASC LIMIT 1"
            );
            $destChat = $chatRow ? (string)$chatRow['external_source_id'] : '';
            if ($destChat === '') {
                $setRow = Database::fetchOne("SELECT setting_value FROM website_settings WHERE setting_key = 'telegram_channel_id' LIMIT 1");
                $destChat = trim((string)($setRow['setting_value'] ?? ''));
            }
            if ($token === '' || $destChat === '') {
                $results['telegram'] = ['sent' => false, 'status' => 'not_configured', 'reason' => 'Telegram bot token or destination channel ID not configured.'];
            } else {
                $call = self::telegramApiCall($token, 'sendMessage', ['chat_id' => $destChat, 'text' => $text]);
                $results['telegram'] = ['sent' => $call['ok'], 'status' => $call['ok'] ? 'sent' : 'failed', 'reason' => $call['error'] ?: ''];
            }
        }

        if (!empty($targets['whatsapp'])) {
            $wa = hv_config()['whatsapp'] ?? [];
            $waToken = trim((string)($wa['api_token'] ?? ''));
            $phoneId = trim((string)($wa['phone_number_id'] ?? ''));
            $toNumber = trim((string)($targets['whatsapp_recipient'] ?? ''));
            if ($waToken === '' || $phoneId === '' || $toNumber === '') {
                $results['whatsapp'] = ['sent' => false, 'status' => 'not_configured', 'reason' => 'WhatsApp Business Cloud credentials or recipient number missing.'];
            } else {
                $url = 'https://graph.facebook.com/' . rawurlencode((string)($wa['graph_version'] ?? 'v21.0')) . '/' . rawurlencode($phoneId) . '/messages';
                $resp = self::httpRequest('POST', $url, ['Authorization: Bearer ' . $waToken, 'Content-Type: application/json'], json_encode([
                    'messaging_product' => 'whatsapp',
                    'to' => ltrim($toNumber, '+'),
                    'type' => 'text',
                    'text' => ['body' => $text],
                ]));
                $results['whatsapp'] = ['sent' => $resp['ok'], 'status' => $resp['ok'] ? 'sent' : 'failed', 'reason' => $resp['ok'] ? '' : 'WhatsApp API delivery error.'];
            }
        }

        return $results;
    }

    private static function authorizeTelegramSource(string $sourceType, string $chatId, string $chatUsername, string $envAllowed): array|bool
    {
        $rows = Database::fetchAll(
            'SELECT * FROM signal_sources WHERE provider = ? ORDER BY id ASC',
            [$sourceType]
        );
        foreach ($rows as $r) {
            if ((int)$r['is_enabled'] !== 1) {
                continue;
            }
            $ext = strtolower(trim((string)$r['external_source_id']));
            if ($ext === strtolower($chatId) || ($chatUsername !== '' && $ext === strtolower($chatUsername)) || ($sourceType === 'telegram_bot' && in_array($ext, ['*', 'all', 'bot'], true))) {
                return $r;
            }
        }

        // Check settings telegram_channel_id or .env TELEGRAM_ALLOWED_CHAT_IDS
        $allowedList = array_filter(array_map('trim', explode(',', $envAllowed)));
        try {
            $s = Database::fetchOne("SELECT setting_value FROM website_settings WHERE setting_key = 'telegram_channel_id' LIMIT 1");
            if (!empty($s['setting_value'])) {
                $allowedList[] = trim((string)$s['setting_value']);
            }
        } catch (Throwable) {
        }
        foreach ($allowedList as $item) {
            if (strtolower($item) === strtolower($chatId) || ($chatUsername !== '' && strtolower($item) === strtolower($chatUsername))) {
                return true;
            }
        }

        // For direct messages to the authorized Telegram bot itself when no restrictive row disables it
        if ($sourceType === 'telegram_bot') {
            $disabledBot = false;
            foreach ($rows as $r) {
                if ((int)$r['is_enabled'] === 0 && in_array(strtolower(trim((string)$r['external_source_id'])), ['*', 'all', 'bot', strtolower($chatId)], true)) {
                    $disabledBot = true;
                }
            }
            if (!$disabledBot) {
                return true;
            }
        }

        return false;
    }

    private static function authorizeWhatsAppSource(string $phoneNumberId, string $cfgPhoneId): array|bool
    {
        $rows = Database::fetchAll("SELECT * FROM signal_sources WHERE provider = 'whatsapp' ORDER BY id ASC");
        foreach ($rows as $r) {
            if ((int)$r['is_enabled'] !== 1) {
                continue;
            }
            $ext = trim((string)$r['external_source_id']);
            if ($ext === $phoneNumberId || $ext === '*' || $ext === 'all') {
                return $r;
            }
        }
        if ($cfgPhoneId !== '' && ($phoneNumberId === '' || $phoneNumberId === $cfgPhoneId)) {
            return true;
        }
        return false;
    }

    private static function extractTelegramMedia(array $post, string $token): array
    {
        $out = [
            'media_type' => 'none',
            'media_mime' => null,
            'media_filename' => null,
            'media_local_path' => null,
        ];
        $fileId = null;
        if (!empty($post['photo']) && is_array($post['photo'])) {
            $lastPhoto = $post['photo'][count($post['photo']) - 1];
            $fileId = (string)($lastPhoto['file_id'] ?? '');
            $out['media_type'] = 'image';
            $out['media_mime'] = 'image/jpeg';
        } elseif (!empty($post['document']) && is_array($post['document'])) {
            $fileId = (string)($post['document']['file_id'] ?? '');
            $out['media_mime'] = Security::sanitizeText((string)($post['document']['mime_type'] ?? 'application/octet-stream'), 96);
            $out['media_filename'] = Security::sanitizeText((string)($post['document']['file_name'] ?? 'document'), 180);
            $out['media_type'] = str_starts_with((string)$out['media_mime'], 'image/') ? 'image' : 'document';
        } elseif (!empty($post['video']) && is_array($post['video'])) {
            $out['media_type'] = 'video';
            $out['media_mime'] = Security::sanitizeText((string)($post['video']['mime_type'] ?? 'video/mp4'), 96);
        } elseif (!empty($post['audio']) && is_array($post['audio'])) {
            $out['media_type'] = 'audio';
            $out['media_mime'] = Security::sanitizeText((string)($post['audio']['mime_type'] ?? 'audio/mpeg'), 96);
        }

        if ($fileId !== null && $fileId !== '' && $token !== '' && in_array($out['media_type'], ['image', 'document'], true)) {
            $gf = self::telegramApiCall($token, 'getFile', ['file_id' => $fileId]);
            $filePath = (string)($gf['data']['result']['file_path'] ?? '');
            if ($gf['ok'] && $filePath !== '') {
                $dlUrl = 'https://api.telegram.org/file/bot' . rawurlencode($token) . '/' . ltrim($filePath, '/');
                $bin = self::httpRequest('GET', $dlUrl);
                if ($bin['ok'] && strlen($bin['body']) > 0 && strlen($bin['body']) <= self::MAX_MEDIA_BYTES) {
                    $saved = self::saveDownloadedBinary($bin['body'], $out['media_mime'], pathinfo($filePath, PATHINFO_EXTENSION));
                    if ($saved !== null) {
                        $out['media_local_path'] = $saved['rel_path'];
                        $out['media_mime'] = $saved['mime'];
                    }
                }
            }
        }
        return $out;
    }

    private static function downloadWhatsAppMedia(string $mediaId, string $token, string $graphVer, ?string $hintMime): ?array
    {
        $metaUrl = 'https://graph.facebook.com/' . rawurlencode($graphVer) . '/' . rawurlencode($mediaId);
        $meta = self::httpRequest('GET', $metaUrl, ['Authorization: Bearer ' . $token]);
        if (!$meta['ok']) {
            return null;
        }
        $decoded = json_decode($meta['body'], true);
        $mediaUrl = (string)($decoded['url'] ?? '');
        if ($mediaUrl === '') {
            return null;
        }
        $bin = self::httpRequest('GET', $mediaUrl, ['Authorization: Bearer ' . $token]);
        if (!$bin['ok'] || strlen($bin['body']) === 0 || strlen($bin['body']) > self::MAX_MEDIA_BYTES) {
            return null;
        }
        return self::saveDownloadedBinary($bin['body'], $hintMime, '');
    }

    private static function saveDownloadedBinary(string $bytes, ?string $hintMime, string $fallbackExt): ?array
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($bytes) ?: ($hintMime ?: 'application/octet-stream');
        $extMap = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];
        $ext = $extMap[$detected] ?? (preg_match('/^[a-z0-9]{2,5}$/i', $fallbackExt) ? strtolower($fallbackExt) : 'bin');
        if (!isset($extMap[$detected]) && !in_array($ext, ['txt', 'csv', 'pdf', 'png', 'jpg', 'webp'], true)) {
            return null;
        }
        self::ensureSignalsMediaDir();
        $rel = 'signals' . DIRECTORY_SEPARATOR . gmdate('Ym') . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
        $abs = UPLOAD_PATH . DIRECTORY_SEPARATOR . $rel;
        if (@file_put_contents($abs, $bytes) === false) {
            return null;
        }
        return [
            'rel_path' => str_replace('\\', '/', $rel),
            'mime' => $detected,
        ];
    }

    private static function telegramApiCall(string $token, string $method, array $params = []): array
    {
        $url = 'https://api.telegram.org/bot' . rawurlencode($token) . '/' . $method;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        $resp = self::httpRequest('GET', $url);
        $decoded = json_decode($resp['body'], true);
        if (!$resp['ok'] || !is_array($decoded) || empty($decoded['ok'])) {
            $desc = is_array($decoded) ? (string)($decoded['description'] ?? 'Telegram API call failed.') : 'Network timeout reaching Telegram Bot API.';
            return ['ok' => false, 'data' => $decoded, 'error' => $desc];
        }
        return ['ok' => true, 'data' => $decoded, 'error' => ''];
    }

    private static function httpRequest(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'HARSHVIK-GROUP-Signals/1.0',
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body ?? '';
        }
        if (!empty($headers)) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => $code >= 200 && $code < 300 && $res !== false, 'code' => $code, 'body' => (string)$res];
    }

    private static function logIntegrationEvent(string $featureKey, string $provider, string $modelLabel): void
    {
        try {
            Database::execute(
                'INSERT INTO api_usage_logs (user_id, feature_key, provider, model, tokens_input, tokens_output, cost_usd, latency_ms, status, is_test_record)
                 VALUES (NULL, ?, ?, ?, 0, 0, 0, 0, "error", 0)',
                [$featureKey, $provider, substr($modelLabel, 0, 64)]
            );
        } catch (Throwable) {
        }
    }
}
