<?php
/**
 * CreatorTrust — Campaign Pipeline & Contract Listing
 */

$pageTitle = 'Campaign Pipeline & Contracts — CreatorTrust';
$activePage = 'campaigns';

require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

// Authenticated creator-scoped snapshot preview / download streamer
if (!empty($_GET['snapshot_file'])) {
    $authUser = Auth::requireAuth();
    $authRole = strtolower((string)($authUser['role'] ?? 'creator'));
    $authId = (int)($authUser['id'] ?? 0);
    $fname = basename((string)$_GET['snapshot_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid snapshot filename.');
    }
    $ownsSnap = false;
    if (Database::isConnected()) {
        $csRow = Database::fetch(
            "SELECT cs.id FROM content_snapshots cs WHERE cs.file_name = ? AND (cs.creator_id = ? OR ? = 'admin') LIMIT 1",
            [$fname, $authId, $authRole]
        );
        if (!$csRow) {
            $csRow = Database::fetch(
                "SELECT vl.id FROM verification_logs vl INNER JOIN deliverables d ON vl.deliverable_id = d.id WHERE vl.raw_headers LIKE ? AND (d.creator_id = ? OR ? = 'admin') LIMIT 1",
                ['%Evidence-File: ' . $fname . '%', $authId, $authRole]
            );
        }
        $ownsSnap = (bool)$csRow;
    }
    if (!$ownsSnap) {
        http_response_code(403);
        exit('Unauthorized snapshot access.');
    }
    $baseDir = realpath(__DIR__ . '/../uploads/evidence');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Snapshot image not found.');
    }
    $info = @getimagesize($targetPath);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Forbidden file type.');
    }
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="' . $fname . '"');
    }
    readfile($targetPath);
    exit;
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$creatorActionNotice = null;

if ($role === 'creator' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creator_submit_deliverable'])) {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $creatorActionNotice = ['type' => 'error', 'text' => 'Session security token expired. Please try again.'];
    } else {
        $submitCampId = (int)($_POST['campaign_id'] ?? 0);
        $submitPlat = trim((string)($_POST['platform'] ?? ''));
        $submitUrl = trim((string)($_POST['content_url'] ?? ''));
        $submitNote = trim((string)($_POST['submission_note'] ?? ''));
        $uploadMedia = $_FILES['uploaded_media'] ?? null;
        $res = DemoDataService::submitCreatorDeliverable((int)$user['id'], $submitCampId, $submitUrl, $submitPlat, $submitNote, is_array($uploadMedia) ? $uploadMedia : null);
        if (!empty($res['success'])) {
            $creatorActionNotice = ['type' => 'success', 'text' => 'Content Submitted — Awaiting Brand Review. Live evidence capture has been queued for brand inspection.'];
        } else {
            $creatorActionNotice = ['type' => 'error', 'text' => $res['error'] ?? 'Unable to submit deliverable URL.'];
        }
    }
}

if ($role === 'creator' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creator_upload_evidence'])) {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $creatorActionNotice = ['type' => 'error', 'text' => 'Session security token expired. Please try again.'];
    } else {
        $evDelivId = (int)($_POST['deliverable_id'] ?? 0);
        $res = DemoDataService::saveDeliverableScreenshotEvidence($evDelivId, $_FILES['screenshot'] ?? [], (int)$user['id'], 'creator');
        if (!empty($res['success'])) {
            $creatorActionNotice = ['type' => 'success', 'text' => "Verification evidence screenshot uploaded ({$res['filename']})."];
        } else {
            $creatorActionNotice = ['type' => 'error', 'text' => $res['error'] ?? 'Unable to upload verification evidence screenshot.'];
        }
    }
}

if ($role === 'creator' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creator_apply_campaign'])) {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $creatorActionNotice = ['type' => 'error', 'text' => 'Session security token expired. Please try again.'];
    } else {
        $applyCampId = (int)($_POST['campaign_id'] ?? 0);
        $applyCamp = ($applyCampId > 0) ? DemoDataService::getCampaignById($applyCampId) : null;
        $pitchMsg = trim((string)($_POST['proposal_message'] ?? ''));
        $instaRaw = trim((string)($_POST['instagram_url'] ?? ''));
        $ytRaw = trim((string)($_POST['youtube_url'] ?? ''));
        $portRaw = trim((string)($_POST['portfolio_url'] ?? ''));
        $followers = trim((string)($_POST['follower_count'] ?? ''));
        $engRate = trim((string)($_POST['engagement_rate'] ?? ''));
        $expMsg = trim((string)($_POST['relevant_experience'] ?? ''));
        $addMsg = trim((string)($_POST['additional_message'] ?? ''));
        $delivOk = !empty($_POST['deliverables_confirmed']);

        $submittedFee = $_POST['proposed_fee'] ?? ($_POST['bid_amount'] ?? null);
        $brandBudget = $applyCamp ? (float)($applyCamp['budget'] ?? 0) : 0.0;

        $instaUrl = ($instaRaw !== '') ? crtSanitizeOptionalUrl($instaRaw) : '';
        $ytUrl = ($ytRaw !== '') ? crtSanitizeOptionalUrl($ytRaw) : '';
        $portUrl = ($portRaw !== '') ? crtSanitizeOptionalUrl($portRaw) : '';

        if ($applyCampId <= 0 || !$applyCamp) {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Invalid campaign selected for application.'];
        } elseif ($submittedFee !== null && $submittedFee !== '' && abs((float)$submittedFee - $brandBudget) > 0.01) {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Campaign budget is fixed by the brand and cannot be modified.'];
        } elseif ($pitchMsg === '') {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Please enter your Content Idea / Campaign Pitch before applying.'];
        } elseif (!$delivOk) {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Please confirm the expected deliverables and retention requirements.'];
        } elseif ($instaRaw !== '' && $instaUrl === '') {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Please enter a valid Instagram Profile URL.'];
        } elseif ($ytRaw !== '' && $ytUrl === '') {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Please enter a valid YouTube Channel URL.'];
        } elseif ($portRaw !== '' && $portUrl === '') {
            $creatorActionNotice = ['type' => 'error', 'text' => 'Please enter a valid Portfolio URL.'];
        } else {
            $existingApp = Database::isConnected()
                ? Database::fetch(
                    "SELECT id, status FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND offer_type = 'APPLICATION' LIMIT 1",
                    [$applyCampId, (int)$user['id']]
                )
                : null;
            if ($existingApp) {
                $creatorActionNotice = ['type' => 'error', 'text' => 'You have already applied to this campaign (Status: ' . $existingApp['status'] . ').'];
            } else {
                $delivSummary = trim((string)($applyCamp['deliverable_type'] ?? 'Sponsored Deliverable'))
                    . (!empty($applyCamp['retention_hours']) ? ' (' . (int)$applyCamp['retention_hours'] . 'h retention)' : '');
                $encodedProposal = crtEncodeApplicationDetails([
                    'creator_name' => (string)($user['name'] ?? ''),
                    'creator_email' => (string)($user['email'] ?? ''),
                    'instagram_url' => $instaUrl,
                    'youtube_url' => $ytUrl,
                    'portfolio_url' => $portUrl,
                    'follower_count' => $followers,
                    'engagement_rate' => $engRate,
                    'pitch' => $pitchMsg,
                    'experience' => $expMsg,
                    'deliverables_confirmed' => true,
                    'deliverables_summary' => $delivSummary,
                    'additional_message' => $addMsg,
                ]);
                $res = DemoDataService::applyToCampaign($applyCampId, (int)$user['id'], $encodedProposal, null);
                if (!empty($res['success'])) {
                    $creatorActionNotice = ['type' => 'success', 'text' => 'Application submitted successfully! Your proposal is now tracked in My Applications.'];
                } else {
                    $creatorActionNotice = ['type' => 'error', 'text' => $res['error'] ?? 'Unable to submit application.'];
                }
            }
        }
    }
}

$defaultView = ($role === 'creator') ? 'available' : (($role === 'brand') ? 'my' : 'all');
$view = $_GET['view'] ?? $defaultView;
$filter = $_GET['filter'] ?? 'all';

// Fetch campaigns
$allCampaigns = DemoDataService::getCampaigns();

// Apply filtering by view
$campaigns = $allCampaigns;
if ($role === 'creator') {
    if ($view === 'my') {
        $campaigns = array_filter($campaigns, fn($c) => (int)($c['selected_creator_id'] ?? 0) === (int)$user['id']);
    } elseif ($view === 'available') {
        // Strictly only approved and active campaigns without assigned creator
        $campaigns = array_filter($campaigns, fn($c) => ($c['status'] ?? '') === 'APPROVED' && empty($c['selected_creator_id']));
    }
} elseif ($role === 'brand') {
    if ($view === 'my') {
        $campaigns = array_filter($campaigns, fn($c) => (int)($c['brand_id'] ?? 0) === (int)$user['id']);
    }
}

if ($filter !== 'all') {
    $statusMap = [
        'verifying' => 'VERIFYING',
        'held' => 'FUNDS_HELD',
        'ready' => 'READY_FOR_RELEASE',
        'settled' => 'SETTLED',
        'pending' => 'PENDING_APPROVAL',
        'approved' => 'APPROVED',
        'draft' => 'DRAFT',
    ];
    if (isset($statusMap[$filter])) {
        $targetStatus = $statusMap[$filter];
        $campaigns = array_filter($campaigns, fn($c) => $c['status'] === $targetStatus);
    }
}
$campaigns = array_values($campaigns);
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="content-area">
        <?php if ($role === 'creator'):
            $csrfToken = Auth::csrfToken();
            require __DIR__ . '/../includes/creator_campaigns_view.php';
        else: ?>
        <div class="section-header-row" style="margin-bottom: 24px;">
            <div>
                <h2>
                    <?php if ($role === 'creator' && $view === 'my'): ?>
                        My Active Collaborations
                    <?php elseif ($role === 'creator' && $view === 'available'): ?>
                        Available Sponsorship Opportunities
                    <?php elseif ($role === 'brand' && $view === 'my'): ?>
                        My Brand Campaigns
                    <?php else: ?>
                        Sponsorship Campaigns Pipeline
                    <?php endif; ?>
                </h2>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                    Monitor deliverables, verified retention windows, and simulated escrow commitments.
                </p>
            </div>
            <?php if ($role === 'brand' || $role === 'admin'): ?>
            <a href="<?= BASE_URL ?>/campaigns/create.php" class="action-btn-primary">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                    <line x1="12" y1="5" x2="12" y2="19"></line>
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                </svg>
                <span>New Campaign</span>
            </a>
            <?php endif; ?>
        </div>

        <!-- Role View Toggles -->
        <div style="display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap;">
            <?php if ($role === 'creator'): ?>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="btn-card-details <?= $view === 'available' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    Available Opportunities (<?= count(array_filter($allCampaigns, fn($c) => ($c['status'] ?? '') === 'APPROVED' && empty($c['selected_creator_id']))) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=my" class="btn-card-details <?= $view === 'my' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    My Active Campaigns (<?= count(array_filter($allCampaigns, fn($c) => (int)($c['selected_creator_id'] ?? 0) === (int)$user['id'])) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=all" class="btn-card-details <?= $view === 'all' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    All Platform Campaigns (<?= count($allCampaigns) ?>)
                </a>
            <?php elseif ($role === 'brand'): ?>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=my" class="btn-card-details <?= $view === 'my' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    My Campaigns (<?= count(array_filter($allCampaigns, fn($c) => (int)($c['brand_id'] ?? 0) === (int)$user['id'])) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=all" class="btn-card-details <?= $view === 'all' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    All Platform Campaigns (<?= count($allCampaigns) ?>)
                </a>
            <?php endif; ?>
        </div>

        <!-- Filter Bar -->
        <div style="display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap; align-items: center; justify-content: space-between;">
            <div class="filter-pills">
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=<?= $view ?>&filter=all" class="filter-pill-btn <?= $filter === 'all' ? 'active' : '' ?>">All (<?= count($allCampaigns) ?>)</a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=<?= $view ?>&filter=verifying" class="filter-pill-btn <?= $filter === 'verifying' ? 'active' : '' ?>">Verifying</a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=<?= $view ?>&filter=held" class="filter-pill-btn <?= $filter === 'held' ? 'active' : '' ?>">Funds Held</a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=<?= $view ?>&filter=ready" class="filter-pill-btn <?= $filter === 'ready' ? 'active' : '' ?>">Ready For Release</a>
                <a href="<?= BASE_URL ?>/campaigns/index.php?view=<?= $view ?>&filter=settled" class="filter-pill-btn <?= $filter === 'settled' ? 'active' : '' ?>">Settled</a>
            </div>
            <div style="font-size: 0.82rem; color: var(--text-muted);">
                Showing <strong><?= count($campaigns) ?></strong> contracts
            </div>
        </div>

        <?php if (empty($campaigns)): ?>
            <div class="card-panel" style="text-align: center; padding: 48px 24px;">
                <h3 style="font-size: 1.2rem; color: var(--color-burgundy); margin-bottom: 8px;">No Campaigns Found</h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 20px;">
                    No contracts match the selected status or role filter.
                </p>
                <a href="<?= BASE_URL ?>/campaigns/index.php" class="btn-card-details">Clear Filters</a>
            </div>
        <?php else: ?>
            <!-- Grid of Campaigns -->
            <div class="campaigns-grid">
                <?php 
                $campaignVisuals = [
                    1 => 'https://images.unsplash.com/photo-1593697821252-0c9137d9fc45?auto=format&fit=crop&w=600&q=80',
                    2 => 'https://images.unsplash.com/photo-1512496015851-a90fb38ba796?auto=format&fit=crop&w=600&q=80',
                    3 => 'https://images.unsplash.com/photo-1574717024653-61fd2cf4d44d?auto=format&fit=crop&w=600&q=80',
                    4 => 'https://images.unsplash.com/photo-1516257984-b1b4d707412e?auto=format&fit=crop&w=600&q=80',
                    5 => 'https://images.unsplash.com/photo-1544717305-2782549b5136?auto=format&fit=crop&w=600&q=80'
                ];
                foreach ($campaigns as $camp): 
                    $statusClass = strtolower(str_replace('_', '-', $camp['status']));
                    $platformClass = strtolower($camp['platform']);
                    $campImg = $campaignVisuals[$camp['id']] ?? $campaignVisuals[1];
                ?>
                <div class="campaign-card">
                    <div class="campaign-card-thumb-wrap">
                        <img src="<?= htmlspecialchars($campImg) ?>" alt="<?= htmlspecialchars($camp['title']) ?>" class="campaign-card-thumb" loading="lazy">
                        <div class="campaign-thumb-overlay">
                            <span class="platform-pill <?= $platformClass ?>">
                                <?= htmlspecialchars(ucfirst($camp['platform'])) ?>
                            </span>
                            <span class="status-pill <?= $statusClass ?>">
                                <?= htmlspecialchars(str_replace('_', ' ', $camp['status'])) ?>
                            </span>
                        </div>
                    </div>

                    <div class="campaign-card-body">
                        <div>
                            <h3 class="campaign-card-title"><?= htmlspecialchars($camp['title']) ?></h3>

                            <div class="campaign-party-row">
                                <img src="<?= htmlspecialchars($camp['brand_avatar']) ?>" alt="Brand" class="party-avatar">
                                <div class="party-names">
                                    <strong><?= htmlspecialchars($camp['brand_name']) ?></strong>
                                    <?php if ($camp['creator_name'] !== 'Unassigned'): ?>
                                        &rarr; <?= htmlspecialchars($camp['creator_name']) ?>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted);">&bull; <?= htmlspecialchars($camp['category'] ?? 'General') ?> &bull; Open</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <p style="font-size: 0.82rem; color: var(--text-secondary); margin-bottom: 14px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; line-height: 1.5;">
                                <?= htmlspecialchars($camp['description']) ?>
                            </p>

                            <div class="campaign-budget-row">
                                <div>
                                    <div class="budget-amount"><?= formatINR($camp['budget']) ?></div>
                                    <div class="budget-escrow-tag">Simulated Escrow</div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-size: 0.72rem; color: var(--text-muted);">Retention Period</div>
                                    <div style="font-size: 0.82rem; color: var(--text-main); font-weight: 600;"><?= $camp['retention_hours'] ?> Hours</div>
                                </div>
                            </div>

                            <div class="verification-progress-wrap">
                                <div class="progress-labels">
                                    <span>Verification Window</span>
                                    <span><strong><?= $camp['verified_checks'] ?></strong> of <?= $camp['total_checks'] ?> checks</span>
                                </div>
                                <div class="progress-track">
                                    <div class="progress-fill <?= $camp['progress_percentage'] === 100 ? 'complete' : '' ?>" style="width: <?= $camp['progress_percentage'] ?>%;"></div>
                                </div>
                            </div>
                        </div>

                        <div style="display: flex; gap: 8px; margin-top: 10px;">
                            <?php if ($role === 'creator' && $camp['status'] === 'APPROVED' && empty($camp['selected_creator_id'])): ?>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $camp['id'] ?>#apply" class="action-btn-primary" style="flex: 1; justify-content: center; font-size: 0.82rem;">
                                    Apply to Campaign &rarr;
                                </a>
                            <?php else: ?>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $camp['id'] ?>" class="action-btn-primary" style="flex: 1; justify-content: center; font-size: 0.82rem;">
                                    View Contract & Actions &rarr;
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
