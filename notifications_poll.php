<?php
/**
 * CreatorTrust — Scoped Live Notifications & Collaboration State Poll Endpoint
 * Authenticated JSON feed strictly scoped to the logged-in user ID.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required.']);
    exit;
}

$user = Auth::requireAuth();
$userId = (int)($user['id'] ?? 0);
$role = strtolower((string)($user['role'] ?? 'creator'));
$baseUrl = BASE_URL;

$unreadCount = DemoDataService::getUnreadNotificationCount($userId);
$latestNotifs = $role === 'creator'
    ? DemoDataService::getLatestHeaderNotifications($userId, 10, true)
    : DemoDataService::getLatestHeaderNotifications($userId, 6);

$items = [];
foreach ($latestNotifs as $hn) {
    $rawLink = trim((string)($hn['link'] ?? ''));
    $resolvedLink = ($rawLink !== '' && $rawLink !== '#')
        ? (str_starts_with($rawLink, 'http') ? $rawLink : ($baseUrl . '/' . ltrim($rawLink, '/')))
        : ($role === 'admin' ? ($baseUrl . '/admin.php?tab=notifications') : ($role === 'brand' ? ($baseUrl . '/brand.php?tab=notifications') : ($baseUrl . '/notifications.php')));
    $rawTitle = $role === 'creator' ? crtDisplayTitle((string)($hn['title'] ?? 'Update')) : (string)($hn['title'] ?? 'Update');
    $rawMsg = $role === 'creator' ? crtDisplayTitle((string)($hn['message'] ?? '')) : (string)($hn['message'] ?? '');
    if (function_exists('mb_convert_encoding')) {
        $rawTitle = mb_convert_encoding($rawTitle, 'UTF-8', 'UTF-8');
        $rawMsg = mb_convert_encoding($rawMsg, 'UTF-8', 'UTF-8');
    }
    $items[] = [
        'id' => (int)($hn['id'] ?? 0),
        'title' => $rawTitle,
        'message' => $rawMsg,
        'type' => (string)($hn['type'] ?? 'system'),
        'link' => $resolvedLink,
        'related_campaign_id' => !empty($hn['related_campaign_id']) ? (int)$hn['related_campaign_id'] : null,
        'related_invitation_id' => !empty($hn['related_invitation_id']) ? (int)$hn['related_invitation_id'] : null,
        'is_read' => !empty($hn['is_read']),
        'created_at_formatted' => !empty($hn['created_at']) ? date('M d, H:i', strtotime((string)$hn['created_at'])) : 'Recent',
    ];
}

$collabStates = [];
$pendingBadge = 0;
if (Database::isConnected() && $userId > 0) {
    if ($role === 'brand') {
        $pendingBadge = (int)(Database::fetch(
            "SELECT COUNT(*) AS c FROM campaign_offers co INNER JOIN campaigns c ON co.campaign_id = c.id WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION' AND co.status = 'PENDING'",
            [$userId]
        )['c'] ?? 0);
        $collabStates = Database::query(
            "SELECT c.id, c.status, c.selected_creator_id,
                    EXISTS(SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status IN ('HELD','RELEASED')) AS is_funded
             FROM campaigns c WHERE c.brand_id = ? ORDER BY c.id DESC LIMIT 20",
            [$userId]
        );
    } elseif ($role === 'creator') {
        $pendingBadge = (int)(Database::fetch(
            "SELECT COUNT(*) AS c FROM campaign_offers WHERE creator_id = ? AND offer_type = 'INVITATION' AND status = 'PENDING'",
            [$userId]
        )['c'] ?? 0);
        $collabStates = Database::query(
            "SELECT c.id, c.status, c.selected_creator_id,
                    EXISTS(SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status IN ('HELD','RELEASED')) AS is_funded
             FROM campaigns c
             WHERE c.selected_creator_id = ?
                OR EXISTS(SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ?)
             ORDER BY c.id DESC LIMIT 20",
            [$userId, $userId]
        );
    }
}

echo json_encode([
    'success' => true,
    'user_id' => $userId,
    'role' => $role,
    'unread_count' => $unreadCount,
    'pending_count' => $pendingBadge,
    'notifications' => $items,
    'collaboration_states' => $collabStates,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
