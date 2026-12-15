<?php
/**
 * HARSHVIK GROUP - Notification Management, Automatic Signal Alerts & Push Queue Orchestrator
 */

declare(strict_types=1);

class NotificationService
{
    public const ALLOWED_TYPES = [
        'announcement',
        'system',
        'signal',
        'signal_update',
        'alert',
        'billing',
        'analysis',
    ];

    /**
     * Create an in-app notification campaign for target user(s), enqueue Web Push deliveries,
     * and process the initial batch safely without coupling in-app success to push gateway failures.
     */
    public static function dispatchCampaign(array $params): array
    {
        SchemaHelper::ensureNotificationsSchema();

        $title = Security::sanitizeText((string)($params['title'] ?? ''), 160);
        $message = Security::sanitizeText((string)($params['message'] ?? ''), 2000);
        if ($title === '' || $message === '') {
            throw new InvalidArgumentException('Notification title and message are required.');
        }

        $notifType = strtolower(trim((string)($params['notification_type'] ?? 'announcement')));
        if (!in_array($notifType, self::ALLOWED_TYPES, true)) {
            $notifType = 'announcement';
        }
        $category = self::mapTypeToCategory($notifType);

        $destUrl = self::sanitizeDestinationUrl((string)($params['destination_url'] ?? ''));
        $source = (string)($params['source'] ?? 'admin_manual');
        if (!in_array($source, ['admin_manual', 'signal_published', 'signal_updated', 'signal_closed', 'signal_cancelled'], true)) {
            $source = 'admin_manual';
        }

        $targetType = ($params['target_type'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $targetUserId = isset($params['target_user_id']) && is_numeric($params['target_user_id']) ? (int)$params['target_user_id'] : null;
        if ($targetType === 'selected' && ($targetUserId === null || $targetUserId <= 0)) {
            throw new InvalidArgumentException('Selected user ID is required.');
        }

        $signalUuid = !empty($params['signal_uuid']) ? Security::sanitizeText((string)$params['signal_uuid'], 36) : null;
        $createdBy = isset($params['created_by']) && is_numeric($params['created_by']) ? (int)$params['created_by'] : null;
        $eventKey = trim((string)($params['event_key'] ?? ''));
        if ($eventKey === '') {
            $eventKey = 'manual:' . sha1(strtolower($source . '|' . $targetType . '|' . (string)$targetUserId . '|' . $title . '|' . $message . '|' . ($destUrl ?? '') . '|' . floor(time() / 60)));
        }
        $eventKey = substr($eventKey, 0, 128);

        $existing = Database::fetchOne('SELECT * FROM notification_campaigns WHERE event_key = ? LIMIT 1', [$eventKey]);
        if ($existing !== null) {
            return [
                'duplicate' => true,
                'campaign' => $existing,
            ];
        }

        // Resolve target active users
        if ($targetType === 'selected') {
            $targetUser = Database::fetchOne("SELECT id FROM users WHERE id = ? AND account_status = 'active' LIMIT 1", [$targetUserId]);
            if ($targetUser === null) {
                throw new InvalidArgumentException('Selected user account was not found or is suspended.');
            }
            $userIds = [(int)$targetUser['id']];
        } else {
            $rows = Database::fetchAll("SELECT id FROM users WHERE account_status = 'active' ORDER BY id ASC");
            $userIds = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        }

        $campaignUuid = Security::uuidv4();
        $campaignId = Database::insert(
            'INSERT INTO notification_campaigns (
                uuid, event_key, source, target_type, target_user_id,
                title, message, notification_type, destination_url, signal_uuid,
                in_app_total, created_by
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $campaignUuid,
                $eventKey,
                $source,
                $targetType,
                $targetType === 'selected' ? $targetUserId : null,
                $title,
                $message,
                $notifType,
                $destUrl,
                $signalUuid,
                count($userIds),
                $createdBy,
            ]
        );

        // Insert per-user in-app notifications idempotently
        $inAppSent = 0;
        if ($userIds !== []) {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'INSERT IGNORE INTO notifications (
                    user_id, category, notification_type, title, message,
                    destination_url, signal_uuid, campaign_id, event_key
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($userIds as $uid) {
                $stmt->execute([
                    $uid,
                    $category,
                    $notifType,
                    $title,
                    $message,
                    $destUrl,
                    $signalUuid,
                    $campaignId,
                    $eventKey,
                ]);
                $inAppSent += $stmt->rowCount();
            }
        }

        // Enqueue browser push notifications only for users with active push subscriptions
        $pushTotal = 0;
        if ($userIds !== []) {
            $subs = self::fetchActiveSubscriptionsForUsers($userIds);
            $pushTotal = count($subs);
            if ($subs !== []) {
                $pushPayload = json_encode([
                    'title' => $title,
                    'body' => mb_substr($message, 0, 220),
                    'icon' => '/assets/images/brand-icon.png',
                    'badge' => '/assets/images/favicon-64.png',
                    'url' => $destUrl ?: '/dashboard/#notifications',
                    'tag' => 'hv-' . substr(sha1($eventKey), 0, 18),
                    'notification_type' => $notifType,
                    'signal_uuid' => $signalUuid,
                    'campaign_uuid' => $campaignUuid,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $pdo = Database::getConnection();
                $qStmt = $pdo->prepare(
                    'INSERT IGNORE INTO push_delivery_queue (campaign_id, subscription_id, user_id, payload_json, status, next_retry_at)
                     VALUES (?, ?, ?, ?, "pending", UTC_TIMESTAMP())'
                );
                foreach ($subs as $sub) {
                    $qStmt->execute([$campaignId, (int)$sub['id'], (int)$sub['user_id'], $pushPayload]);
                }
            }
        }

        Database::execute(
            'UPDATE notification_campaigns SET in_app_sent = ?, push_total = ? WHERE id = ?',
            [$inAppSent, $pushTotal, $campaignId]
        );

        // Process pending queue immediately (up to 40 per request) without ever rolling back in-app rows
        if ($pushTotal > 0) {
            self::processPushQueue(40, $campaignId);
        }

        $campaign = Database::fetchOne('SELECT * FROM notification_campaigns WHERE id = ? LIMIT 1', [$campaignId]);
        return [
            'duplicate' => false,
            'campaign' => $campaign ?: ['id' => $campaignId, 'uuid' => $campaignUuid],
        ];
    }

    /**
     * Automatically emit notifications when an administrator publishes, updates, closes, or cancels a trading signal.
     * Never fires for unpublished drafts (status !== 'approved') or rejected signals.
     */
    public static function notifySignalEvent(array $signalRow, string $eventKind, ?int $adminId = null): ?array
    {
        if (($signalRow['status'] ?? '') !== 'approved') {
            return null;
        }
        $uuid = (string)($signalRow['uuid'] ?? '');
        $instrument = strtoupper(trim((string)($signalRow['instrument'] ?? '')));
        if ($uuid === '' || $instrument === '') {
            return null;
        }

        $direction = strtoupper(trim((string)($signalRow['direction'] ?? 'BUY')));
        $tf = strtoupper(trim((string)($signalRow['timeframe'] ?? '')));
        $entry = trim((string)($signalRow['entry_zone'] ?: ($signalRow['entry_price'] ?? '')));
        $sl = trim((string)($signalRow['stop_loss'] ?? ''));
        $tp1 = trim((string)($signalRow['take_profit_1'] ?? ''));

        $levels = [];
        if ($entry !== '') {
            $levels[] = "Entry: {$entry}";
        }
        if ($sl !== '') {
            $levels[] = "SL: {$sl}";
        }
        if ($tp1 !== '') {
            $levels[] = "TP: {$tp1}";
        }
        $levelsText = $levels !== [] ? implode(' | ', $levels) : 'Review full setup details in Trading Signals.';

        $life = strtolower(trim((string)($signalRow['trade_status'] ?? 'active')));

        switch ($eventKind) {
            case 'published':
                $source = 'signal_published';
                $notifType = 'signal';
                $title = "New Trading Signal: {$direction} {$instrument}" . ($tf !== '' ? " ({$tf})" : '');
                $message = $levelsText;
                $eventKey = "signal_published:{$uuid}";
                break;

            case 'closed':
                $source = 'signal_closed';
                $notifType = 'signal_update';
                $statusLabel = match ($life) {
                    'target_hit' => 'Target Hit',
                    'stopped_out' => 'Stopped Out',
                    'invalidated' => 'Invalidated',
                    'expired' => 'Expired',
                    default => 'Closed',
                };
                $title = "Signal {$statusLabel}: {$instrument}" . ($tf !== '' ? " ({$tf})" : '');
                $message = "{$direction} {$instrument} marked as {$statusLabel}. {$levelsText}";
                $eventKey = 'signal_closed:' . $uuid . ':' . $life . ':' . sha1($levelsText);
                break;

            case 'cancelled':
                $source = 'signal_cancelled';
                $notifType = 'signal_update';
                $title = "Signal Cancelled: {$instrument}" . ($tf !== '' ? " ({$tf})" : '');
                $message = "{$direction} {$instrument} setup was cancelled by Admin Desk.";
                $eventKey = 'signal_cancelled:' . $uuid . ':' . sha1($message);
                break;

            default:
                $source = 'signal_updated';
                $notifType = 'signal_update';
                $title = "Signal Updated: {$direction} {$instrument}" . ($tf !== '' ? " ({$tf})" : '');
                $message = "Updated setup parameters — {$levelsText}";
                $sigFingerprint = sha1($direction . '|' . $tf . '|' . $levelsText . '|' . $life . '|' . (string)($signalRow['formatted_message'] ?? ''));
                $eventKey = "signal_updated:{$uuid}:{$sigFingerprint}";
                break;
        }

        return self::dispatchCampaign([
            'title' => $title,
            'message' => $message,
            'notification_type' => $notifType,
            'destination_url' => '/dashboard/#signals?signal=' . $uuid,
            'source' => $source,
            'target_type' => 'all',
            'signal_uuid' => $uuid,
            'event_key' => $eventKey,
            'created_by' => $adminId,
        ]);
    }

    /**
     * Process due pending or retryable failed push deliveries and sync campaign delivery counts.
     */
    public static function processPushQueue(int $limit = 40, ?int $onlyCampaignId = null): array
    {
        SchemaHelper::ensureNotificationsSchema();

        $sql = "SELECT q.*, s.endpoint, s.p256dh, s.auth_key, s.is_active
                FROM push_delivery_queue q
                INNER JOIN push_subscriptions s ON s.id = q.subscription_id
                WHERE (q.status = 'pending' OR (q.status = 'failed' AND q.attempts < q.max_attempts))
                  AND (q.next_retry_at IS NULL OR q.next_retry_at <= UTC_TIMESTAMP())";
        $params = [];
        if ($onlyCampaignId !== null) {
            $sql .= ' AND q.campaign_id = ?';
            $params[] = $onlyCampaignId;
        }
        $sql .= ' ORDER BY q.id ASC LIMIT ' . max(1, min(100, $limit));

        $items = Database::fetchAll($sql, $params);
        $stats = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'expired' => 0];
        $touchedCampaigns = [];

        foreach ($items as $item) {
            $stats['processed']++;
            $qId = (int)$item['id'];
            $subId = (int)$item['subscription_id'];
            $campId = (int)$item['campaign_id'];
            $touchedCampaigns[$campId] = true;
            $attempts = (int)$item['attempts'] + 1;

            if (empty($item['is_active'])) {
                Database::execute(
                    "UPDATE push_delivery_queue SET status = 'expired', attempts = ?, error_message = 'Subscription inactive before send' WHERE id = ?",
                    [$attempts, $qId]
                );
                $stats['expired']++;
                continue;
            }

            $payload = json_decode((string)$item['payload_json'], true);
            if (!is_array($payload)) {
                $payload = ['title' => 'HARSHVIK GROUP', 'body' => 'You have a new notification.', 'url' => '/dashboard/#notifications'];
            }

            $res = WebPushService::sendToSubscription($item, $payload);
            $status = (string)($res['status'] ?? 'failed');
            $httpCode = (int)($res['http_status'] ?? 0);
            $err = substr((string)($res['error'] ?? ''), 0, 250);

            if ($status === 'sent') {
                Database::execute(
                    "UPDATE push_delivery_queue SET status = 'sent', attempts = ?, http_status = ?, error_message = NULL, sent_at = UTC_TIMESTAMP() WHERE id = ?",
                    [$attempts, $httpCode ?: null, $qId]
                );
                Database::execute(
                    'UPDATE push_subscriptions SET failure_count = 0, last_error = NULL, last_success_at = UTC_TIMESTAMP() WHERE id = ?',
                    [$subId]
                );
                $stats['sent']++;
            } elseif ($status === 'expired') {
                Database::execute(
                    "UPDATE push_delivery_queue SET status = 'expired', attempts = ?, http_status = ?, error_message = ? WHERE id = ?",
                    [$attempts, $httpCode ?: null, $err, $qId]
                );
                Database::execute(
                    'UPDATE push_subscriptions SET is_active = 0, failure_count = failure_count + 1, last_error = ? WHERE id = ?',
                    [$err, $subId]
                );
                $stats['expired']++;
            } else {
                $backoffMinutes = $attempts === 1 ? 2 : 10;
                Database::execute(
                    "UPDATE push_delivery_queue SET status = 'failed', attempts = ?, http_status = ?, error_message = ?, next_retry_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE) WHERE id = ?",
                    [$attempts, $httpCode ?: null, $err, $backoffMinutes, $qId]
                );
                Database::execute(
                    'UPDATE push_subscriptions SET failure_count = failure_count + 1, last_error = ? WHERE id = ?',
                    [$err, $subId]
                );
                $stats['failed']++;
            }
        }

        foreach (array_keys($touchedCampaigns) as $campId) {
            self::syncCampaignDeliveryStats((int)$campId);
        }

        return $stats;
    }

    public static function syncCampaignDeliveryStats(int $campaignId): void
    {
        $agg = Database::fetchOne(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_cnt,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_cnt,
                SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) AS expired_cnt
             FROM push_delivery_queue WHERE campaign_id = ?",
            [$campaignId]
        );
        if ($agg !== null) {
            Database::execute(
                'UPDATE notification_campaigns SET push_total = ?, push_sent = ?, push_failed = ?, push_expired = ? WHERE id = ?',
                [
                    (int)($agg['total'] ?? 0),
                    (int)($agg['sent_cnt'] ?? 0),
                    (int)($agg['failed_cnt'] ?? 0),
                    (int)($agg['expired_cnt'] ?? 0),
                    $campaignId,
                ]
            );
        }
    }

    private static function fetchActiveSubscriptionsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        return Database::fetchAll(
            "SELECT * FROM push_subscriptions
             WHERE user_id IN ({$placeholders})
               AND is_active = 1
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
            $userIds
        );
    }

    private static function mapTypeToCategory(string $notifType): string
    {
        return match ($notifType) {
            'signal', 'signal_update', 'alert' => 'alert',
            'billing' => 'billing',
            'analysis' => 'analysis',
            default => 'system',
        };
    }

    private static function sanitizeDestinationUrl(string $raw): ?string
    {
        $url = trim($raw);
        if ($url === '') {
            return null;
        }
        // Only allow internal relative routes or matching app domain to prevent open-redirect phishing
        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '//')) {
                return null;
            }
            return substr($url, 0, 255);
        }
        $parsed = parse_url($url);
        $appHost = strtolower((string)(parse_url((string)(hv_config()['app']['url'] ?? ''), PHP_URL_HOST) ?: 'harshvikgroup.com'));
        $host = strtolower((string)($parsed['host'] ?? ''));
        if ($host !== '' && ($host === $appHost || $host === 'www.' . $appHost || $host === 'harshvikgroup.com')) {
            $path = (string)($parsed['path'] ?? '/dashboard/');
            $query = isset($parsed['query']) ? ('?' . $parsed['query']) : '';
            $frag = isset($parsed['fragment']) ? ('#' . $parsed['fragment']) : '';
            return substr($path . $query . $frag, 0, 255);
        }
        return null;
    }

    /**
     * Evaluate active user price/percent alerts against fetched live market quotes and fire notifications.
     */
    public static function evaluatePriceAlertsForUser(int $userId, array $liveQuotes): int
    {
        if ($userId <= 0 || $liveQuotes === []) {
            return 0;
        }
        $quoteIndex = [];
        foreach ($liveQuotes as $q) {
            $sym = strtoupper(str_replace(['/', '-', '_'], '', (string)($q['symbol'] ?? '')));
            if ($sym !== '') {
                $quoteIndex[$sym] = $q;
            }
        }
        if ($quoteIndex === []) {
            return 0;
        }

        $alerts = Database::fetchAll(
            "SELECT * FROM market_alerts WHERE user_id = ? AND status = 'active' AND alert_type IN ('price_above', 'price_below', 'pct_change')",
            [$userId]
        );
        $fired = 0;
        foreach ($alerts as $al) {
            $sym = strtoupper(str_replace(['/', '-', '_'], '', (string)($al['instrument'] ?? '')));
            $q = $quoteIndex[$sym] ?? null;
            if ($q === null || $al['threshold_value'] === null) {
                continue;
            }
            $px = (float)($q['price'] ?? 0);
            $pct = (float)($q['percent_change'] ?? 0);
            $thresh = (float)$al['threshold_value'];
            $type = (string)$al['alert_type'];

            $hit = ($type === 'price_above' && $px > 0 && $px >= $thresh)
                || ($type === 'price_below' && $px > 0 && $px <= $thresh)
                || ($type === 'pct_change' && abs($pct) >= abs($thresh));

            if (!$hit) {
                continue;
            }

            $rows = Database::execute(
                "UPDATE market_alerts SET status = 'triggered', last_triggered_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'active'",
                [(int)$al['id']]
            );
            if ($rows === 0) {
                continue;
            }
            $fired++;
            try {
                self::dispatchCampaign([
                    'title' => "Price Alert Triggered: {$al['instrument']}",
                    'message' => "{$al['instrument']} ({$type}) crossed {$thresh}. Live price: {$px}.",
                    'notification_type' => 'alert',
                    'destination_url' => '/dashboard/#watchlist',
                    'source' => 'admin_manual',
                    'target_type' => 'selected',
                    'target_user_id' => $userId,
                    'event_key' => 'market_alert:' . $al['id'] . ':' . gmdate('YmdH'),
                    'created_by' => null,
                ]);
            } catch (Throwable $e) {
                error_log('[HARSHVIK_ALERT] Trigger notification failed: ' . $e->getMessage());
            }
        }
        return $fired;
    }
}
