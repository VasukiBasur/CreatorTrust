<?php
/**
 * CreatorTrust — Notifications Center
 */

$pageTitle = 'Notifications — CreatorTrust';
$activePage = 'notifications';

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

$isAjaxReq = !empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
if ($isAjaxReq && !Auth::check()) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Authentication required.']);
    exit;
}

$user = Auth::requireAuth();
$role = $user['role'] ?? 'creator';
$csrfToken = Auth::csrfToken();

$notice = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        if ($isAjaxReq) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Session security token expired.']);
            exit;
        }
        $notice = "Session security token expired.";
    } elseif (isset($_POST['mark_all_read'])) {
        DemoDataService::markAllNotificationsRead($user['id']);
        $freshUnread = DemoDataService::getUnreadNotificationCount((int)$user['id']);
        if ($isAjaxReq) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'unread_count' => $freshUnread, 'message' => 'All notifications marked as read.']);
            exit;
        }
        $notice = "All notifications marked as read.";
    } elseif (isset($_POST['mark_read_id'])) {
        $nid = (int)$_POST['mark_read_id'];
        $didMark = false;
        if ($nid > 0) {
            $didMark = DemoDataService::markNotificationRead($nid, (int)$user['id']);
            if ($didMark) {
                $notice = "Notification marked as read.";
            }
        }
        $freshUnread = DemoDataService::getUnreadNotificationCount((int)$user['id']);
        if ($isAjaxReq) {
            header('Content-Type: application/json; charset=utf-8');
            if (!$didMark) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Notification not found or access denied.', 'unread_count' => $freshUnread]);
                exit;
            }
            echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => $freshUnread, 'message' => 'Notification marked as read.']);
            exit;
        }
        if (!$didMark && $nid > 0) {
            $notice = "Notification not found or access denied.";
        }
    } elseif (isset($_POST['dismiss_notif_id'])) {
        $nid = (int)$_POST['dismiss_notif_id'];
        if ($nid > 0) {
            DemoDataService::dismissNotification($nid, (int)$user['id']);
            $notice = "Notification dismissed.";
        }
        $freshUnread = DemoDataService::getUnreadNotificationCount((int)$user['id']);
        if ($isAjaxReq) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => $freshUnread, 'message' => 'Notification dismissed.']);
            exit;
        }
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$notifications = DemoDataService::getNotifications($user['id']);
$nFilter = strtolower(trim((string)($_GET['ntype'] ?? 'all')));
$nUnreadCnt = 0;
$nCounts = ['all' => count($notifications), 'unread' => 0, 'offer' => 0, 'escrow' => 0, 'verification' => 0, 'campaign' => 0];
foreach ($notifications as $nItem) {
    if (empty($nItem['is_read'])) {
        $nUnreadCnt++;
        $nCounts['unread']++;
    }
    $nt = strtolower((string)($nItem['type'] ?? 'system'));
    if ($nt === 'offer') $nCounts['offer']++;
    elseif (in_array($nt, ['escrow', 'settlement'], true)) $nCounts['escrow']++;
    elseif (in_array($nt, ['verification', 'deliverable'], true)) $nCounts['verification']++;
    elseif ($nt === 'campaign') $nCounts['campaign']++;
}
$filteredNotifications = array_values(array_filter($notifications, function ($n) use ($nFilter) {
    $nt = strtolower((string)($n['type'] ?? 'system'));
    if ($nFilter === 'all') return true;
    if ($nFilter === 'unread') return empty($n['is_read']);
    if ($nFilter === 'escrow') return in_array($nt, ['escrow', 'settlement'], true);
    if ($nFilter === 'verification') return in_array($nt, ['verification', 'deliverable'], true);
    return $nt === $nFilter;
}));
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div class="section-header-row" style="margin-bottom: 18px;">
            <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                    <span class="crt-emoji-badge gold">🔔 Live Alerts</span>
                    <span class="crt-emoji-badge"><?= $nUnreadCnt ?> Unread</span>
                </div>
                <h2>System &amp; Campaign Notifications</h2>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                    Real-time alerts for invitations, campaign updates, verification checks, and simulated escrow settlements.
                </p>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="mark_all_read" value="1">
                <button type="submit" class="<?= $role === 'creator' ? 'crt-btn-outline' : 'btn-card-details' ?>" style="font-size: 0.82rem;" <?= $nUnreadCnt === 0 ? 'disabled' : '' ?>>
                    &check; Mark All as Read (<?= $nUnreadCnt ?>)
                </button>
            </form>
        </div>

        <div class="crt-seg-bar" role="navigation" aria-label="Filter notifications">
            <?php foreach ([
                'all' => 'All',
                'unread' => 'Unread',
                'offer' => '🔔 Invitations & Apps',
                'escrow' => '💰 Escrow & Payouts',
                'verification' => '🛡️ Verification',
                'campaign' => '🎯 Campaigns',
            ] as $fk => $fl): ?>
            <a href="<?= BASE_URL ?>/notifications.php?ntype=<?= $fk ?>" class="crt-seg-pill <?= $nFilter === $fk ? 'active' : '' ?>">
                <?= $fl ?> <span class="crt-seg-count"><?= (int)($nCounts[$fk] ?? 0) ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <?php if ($notice): ?>
        <div style="padding: 12px 16px; border-radius: var(--radius-md); margin-bottom: 20px; font-size: 0.84rem; background: var(--status-success-bg); color: var(--status-success); border: 1px solid rgba(40,108,56,0.3);">
            <?= htmlspecialchars($notice) ?>
        </div>
        <?php endif; ?>

        <?php if (empty($filteredNotifications)): ?>
            <?php if ($role === 'creator'): ?>
            <div class="crt-rich-empty">
                <div class="crt-rich-empty-illustration">
                    <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                </div>
                <h3><?= $nFilter === 'unread' ? '✨ Zero Unread Notifications' : '🔔 You\'re All Caught Up' ?></h3>
                <p><?= $nFilter === 'unread' ? 'Every alert has been reviewed.' : 'Invitations, deliverable verifications, and escrow payouts will alert you here.' ?></p>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="crt-btn-gold">🎯 Discover Campaigns &rarr;</a>
            </div>
            <?php else: ?>
            <div class="card-panel" style="text-align: center; padding: 48px; color: var(--text-muted);">
                No notifications to display in this filter.
            </div>
            <?php endif; ?>
        <?php else: ?>
        <?php
            $unreadList = array_values(array_filter($filteredNotifications, fn($item) => empty($item['is_read'])));
            $readList = array_values(array_filter($filteredNotifications, fn($item) => !empty($item['is_read'])));

            $renderNotifCard = static function (array $n) use ($role, $csrfToken): void {
                $isUnread = empty($n['is_read']);
                $hasLink = !empty($n['link']) && trim((string)$n['link']) !== '#';
                $rawLink = (string)($n['link'] ?? '');
                $link = $hasLink ? (str_starts_with($rawLink, 'http') ? $rawLink : BASE_URL . '/' . ltrim($rawLink, '/')) : '';
                $isCampaignAction = str_contains($rawLink, 'campaigns/view.php') || str_contains($rawLink, 'contracts.php');
                $ctaLabel = $isCampaignAction ? 'View Campaign →' : 'Open Details →';
                ?>
            <div class="card-panel crt-notif-page-card <?= $isUnread ? 'is-unread' : 'is-read' ?>" style="padding: 18px 22px; display: flex; align-items: flex-start; gap: 16px; border-left: 4px solid <?= $isUnread ? ($role === 'creator' ? 'var(--crt-gold)' : 'var(--color-burgundy)') : 'var(--border-card)' ?>;">
                <div class="crt-notif-page-icon <?= $isUnread ? 'is-unread' : '' ?>" style="width: 38px; height: 38px; border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-top: 2px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                </div>
                <div style="flex: 1;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px; gap: 10px; flex-wrap: wrap;">
                        <h3 style="font-size: 0.95rem; font-weight: 700; color: var(--text-main); margin: 0;">
                            <?= htmlspecialchars($role === 'creator' ? crtDisplayTitle($n['title']) : $n['title']) ?>
                            <?php if ($isUnread): ?>
                                <span style="display: inline-block; margin-left: 8px; padding: 2px 8px; border-radius: 999px; font-size: 0.68rem; font-weight: 700; background: #FEF3C7; color: #92400E;">UNREAD</span>
                            <?php endif; ?>
                        </h3>
                        <span style="font-size: 0.74rem; color: var(--text-muted); font-family: var(--font-mono);">
                            <?= !empty($n['created_at']) ? date('M d, H:i', strtotime($n['created_at'])) : htmlspecialchars($n['time'] ?? 'Recent') ?>
                        </span>
                    </div>
                    <p style="font-size: 0.84rem; color: var(--text-secondary); line-height: 1.5; margin: 0 0 10px;">
                        <?= nl2br(htmlspecialchars($role === 'creator' ? crtDisplayTitle($n['message']) : $n['message'])) ?>
                    </p>
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <?php if ($hasLink): ?>
                            <a href="<?= htmlspecialchars($link) ?>" class="<?= $role === 'creator' ? 'crt-btn-navy' : 'action-btn-primary' ?>" style="padding: 6px 12px; font-size: 0.76rem;" data-crt-mark-read="<?= (int)$n['id'] ?>">
                                <?= htmlspecialchars($ctaLabel) ?>
                            </a>
                        <?php endif; ?>
                        <?php if ($isUnread): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="mark_read_id" value="<?= (int)$n['id'] ?>">
                                <button type="submit" class="<?= $role === 'creator' ? 'crt-btn-outline' : 'btn-card-details' ?>" style="padding: 6px 12px; font-size: 0.76rem;">
                                    Mark Read
                                </button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" action="" style="display: inline; margin-left: auto;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="dismiss_notif_id" value="<?= (int)$n['id'] ?>">
                            <button type="submit" class="<?= $role === 'creator' ? 'crt-btn-outline' : 'btn-card-details' ?>" style="padding: 6px 12px; font-size: 0.76rem; color: var(--text-muted);">
                                Dismiss
                            </button>
                        </form>
                    </div>
                </div>
            </div>
                <?php
            };
        ?>
        <div style="display: flex; flex-direction: column; gap: 20px; max-width: 860px;">
            <?php if (!empty($unreadList)): ?>
            <section id="ctUnreadNotifsSection" style="display: flex; flex-direction: column; gap: 12px;">
                <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-secondary);">
                    Unread Notifications (<?= count($unreadList) ?>)
                </div>
                <?php foreach ($unreadList as $n) { $renderNotifCard($n); } ?>
            </section>
            <?php endif; ?>

            <?php if (!empty($readList)): ?>
            <section id="ctReadNotifsSection" style="display: flex; flex-direction: column; gap: 12px;">
                <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted);">
                    Read Notifications (<?= count($readList) ?>)
                </div>
                <?php foreach ($readList as $n) { $renderNotifCard($n); } ?>
            </section>
            <?php endif; ?>
        </div>
        <script>
        document.querySelectorAll('[data-crt-mark-read]').forEach(function (link) {
            link.addEventListener('click', function () {
                const nid = link.getAttribute('data-crt-mark-read');
                if (!nid) return;
                const fd = new FormData();
                fd.append('csrf_token', <?= json_encode($csrfToken) ?>);
                fd.append('mark_read_id', nid);
                if (navigator.sendBeacon) {
                    navigator.sendBeacon('<?= BASE_URL ?>/notifications.php', fd);
                }
            });
        });
        </script>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
