<?php
/**
 * CreatorTrust — Creator Content & Deliverables Submission Portal
 * Clean Creator-only interface to submit live published content URLs and track
 * high-level submission & brand review statuses without internal verification logs.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/ContentVerificationService.php';

$authUser = Auth::requireAuth();
$role = strtolower((string)($authUser['role'] ?? 'creator'));
$baseUrl = BASE_URL;

// Advanced verification tools moved strictly to Brand & Admin portals
if ($role === 'brand') {
    header('Location: ' . $baseUrl . '/brand.php?tab=deliverables');
    exit;
}
if ($role === 'admin') {
    header('Location: ' . $baseUrl . '/admin.php?tab=verification');
    exit;
}

$pageTitle = 'Submit Content & Deliverables — CreatorTrust';
$activePage = 'verification';

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$user = $authUser;
$creatorId = (int)($user['id'] ?? 0);
$csrfToken = Auth::csrfToken();

$actionNotice = null;
$selectedCampaignId = (int)($_GET['campaign_id'] ?? 0);
$selectedPlatform = strtolower(trim((string)($_POST['platform'] ?? $_GET['platform'] ?? '')));
$submittedUrlInput = trim((string)($_POST['content_url'] ?? ''));

$supportedPlatforms = [
    'youtube' => [
        'label' => 'YouTube',
        'hint' => 'YouTube format: https://www.youtube.com/watch?v=VIDEO_ID, https://youtu.be/VIDEO_ID, or /shorts/VIDEO_ID',
        'placeholder' => 'https://www.youtube.com/watch?v=...',
    ],
    'instagram' => [
        'label' => 'Instagram',
        'hint' => 'Instagram format: https://www.instagram.com/reel/SHORTCODE/ or https://www.instagram.com/p/SHORTCODE/',
        'placeholder' => 'https://www.instagram.com/reel/...',
    ],
    'tiktok' => [
        'label' => 'TikTok',
        'hint' => 'TikTok format: https://www.tiktok.com/@username/video/VIDEO_ID',
        'placeholder' => 'https://www.tiktok.com/@username/video/...',
    ],
    'facebook' => [
        'label' => 'Facebook',
        'hint' => 'Facebook format: https://www.facebook.com/username/videos/VIDEO_ID or https://fb.watch/SHORTCODE/',
        'placeholder' => 'https://www.facebook.com/...',
    ],
    'x' => [
        'label' => 'X',
        'hint' => 'X (Twitter) format: https://x.com/username/status/POST_ID',
        'placeholder' => 'https://x.com/username/status/...',
    ],
    'linkedin' => [
        'label' => 'LinkedIn',
        'hint' => 'LinkedIn format: https://www.linkedin.com/posts/username_activity-id',
        'placeholder' => 'https://www.linkedin.com/posts/...',
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_creator_deliverable'])) {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $actionNotice = ['type' => 'error', 'text' => 'Session security token expired. Please reload and try again.'];
    } else {
        $postCampId = (int)($_POST['campaign_id'] ?? 0);
        $postPlat = strtolower(trim((string)($_POST['platform'] ?? '')));
        $postUrl = trim((string)($_POST['content_url'] ?? ''));
        $selectedCampaignId = $postCampId;
        $selectedPlatform = $postPlat;
        $submittedUrlInput = $postUrl;

        $res = DemoDataService::submitCreatorDeliverable($creatorId, $postCampId, $postUrl, $postPlat);
        if (!empty($res['success'])) {
            $actionNotice = ['type' => 'success', 'text' => 'Deliverable submitted successfully! Your content has entered automated verification and brand review.'];
            $submittedUrlInput = '';
        } else {
            $actionNotice = ['type' => 'error', 'text' => $res['error'] ?? 'Unable to submit deliverable URL.'];
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_creator_evidence'])) {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $actionNotice = ['type' => 'error', 'text' => 'Session security token expired. Please reload and try again.'];
    } else {
        $postDelivId = (int)($_POST['deliverable_id'] ?? 0);
        $evRes = DemoDataService::saveDeliverableScreenshotEvidence($postDelivId, $_FILES['screenshot'] ?? [], $creatorId, 'creator');
        if (!empty($evRes['success'])) {
            $actionNotice = ['type' => 'success', 'text' => "Fallback screenshot evidence uploaded ({$evRes['filename']}) for Brand & Admin review."];
        } else {
            $actionNotice = ['type' => 'error', 'text' => $evRes['error'] ?? 'Unable to upload fallback screenshot evidence.'];
        }
    }
}

$eligibleCampaigns = DemoDataService::getCreatorEligibleDeliverableCampaigns($creatorId);
if ($selectedPlatform === '' && !empty($eligibleCampaigns)) {
    foreach ($eligibleCampaigns as $ec) {
        if ($selectedCampaignId > 0 && (int)$ec['id'] === $selectedCampaignId) {
            $selectedPlatform = strtolower((string)($ec['platform'] ?? 'youtube'));
            break;
        }
    }
    if ($selectedPlatform === '') {
        $selectedPlatform = strtolower((string)($eligibleCampaigns[0]['platform'] ?? 'youtube'));
    }
}
if (!isset($supportedPlatforms[$selectedPlatform])) {
    $selectedPlatform = 'youtube';
}

$submittedDeliverables = DemoDataService::getCreatorDeliverablesHistory($creatorId);
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div class="crt-module-header">
            <div>
                <h1 class="crt-module-title">Submit Content &amp; Deliverables</h1>
                <p class="crt-module-sub">Submit your published sponsorship content link for your active campaigns and monitor your submission and brand review status.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-outline">My Collaborations</a>
                <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;section=deliverables#crt-submission-history" class="crt-btn-navy">Submission History</a>
            </div>
        </div>

        <?php if ($actionNotice): ?>
        <div class="crt-alert <?= $actionNotice['type'] === 'success' ? 'success' : 'error' ?>" role="status" style="margin-bottom:20px;">
            <span><?= htmlspecialchars($actionNotice['text']) ?></span>
        </div>
        <?php endif; ?>

        <!-- Section 1: Submit Content & Deliverables Form -->
        <section class="card-panel" style="margin-bottom:24px;border-left:4px solid var(--crt-gold,#F2B705);">
            <div class="panel-header" style="margin-bottom:16px;">
                <div>
                    <h2 style="margin:0;font-size:1.12rem;color:var(--crt-navy);">Submit Content &amp; Deliverables</h2>
                    <p style="margin:4px 0 0;font-size:0.84rem;color:var(--crt-muted);">Select your active campaign, choose the publishing platform, and paste your published content URL.</p>
                </div>
            </div>

            <?php if (empty($eligibleCampaigns)): ?>
            <div class="crt-rich-empty" style="padding:28px 18px;">
                <h3>No Active Campaigns Awaiting Submission</h3>
                <p>You currently have no funded collaborations waiting for a new content submission. Discover open campaigns or check brand invitations to get started.</p>
                <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
                    <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-btn-gold">Brand Invitations</a>
                    <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-navy">Discover Campaigns</a>
                </div>
            </div>
            <?php else: ?>
            <form method="POST" action="<?= $baseUrl ?>/verification.php" id="crtDeliverableSubmitForm" style="display:flex;flex-direction:column;gap:16px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="submit_creator_deliverable" value="1">

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;">
                    <div>
                        <label class="form-label" for="crtSubmitCampaignSelect">Active Collaboration Campaign *</label>
                        <select id="crtSubmitCampaignSelect" name="campaign_id" required class="form-select">
                            <option value="">-- Select an active campaign --</option>
                            <?php foreach ($eligibleCampaigns as $ec):
                                $ecId = (int)$ec['id'];
                                $ecPlat = strtolower((string)($ec['platform'] ?? 'youtube'));
                                $isSelectedCamp = ($selectedCampaignId > 0 && $selectedCampaignId === $ecId) || ($selectedCampaignId <= 0 && count($eligibleCampaigns) === 1);
                            ?>
                            <option value="<?= $ecId ?>" data-platform="<?= htmlspecialchars($ecPlat) ?>" <?= $isSelectedCamp ? 'selected' : '' ?>>
                                <?= htmlspecialchars(crtDisplayTitle((string)$ec['title'])) ?> (<?= htmlspecialchars($supportedPlatforms[$ecPlat]['label'] ?? ucfirst($ecPlat)) ?> &bull; <?= formatINR((float)$ec['budget']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label" for="crtSubmitPlatformSelect">Select Platform *</label>
                        <select id="crtSubmitPlatformSelect" name="platform" required class="form-select">
                            <?php foreach ($supportedPlatforms as $pKey => $pMeta): ?>
                            <option value="<?= htmlspecialchars($pKey) ?>" <?= $selectedPlatform === $pKey ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pMeta['label']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="form-label" for="crtSubmitContentUrl">Content URL *</label>
                    <input id="crtSubmitContentUrl"
                           type="url"
                           name="content_url"
                           required
                           value="<?= htmlspecialchars($submittedUrlInput) ?>"
                           placeholder="Paste your published content URL here"
                           class="form-input"
                           style="font-family:var(--font-mono);font-size:0.88rem;">
                    <div id="crtPlatformUrlHint" style="font-size:0.78rem;color:var(--crt-muted);margin-top:6px;">
                        <?= htmlspecialchars($supportedPlatforms[$selectedPlatform]['hint']) ?>
                    </div>
                </div>

                <div style="display:flex;justify-content:flex-end;gap:10px;align-items:center;">
                    <button type="submit" class="crt-btn-gold" style="padding:10px 22px;">Submit Deliverable</button>
                </div>
            </form>
            <?php endif; ?>
        </section>

        <!-- Section 2: My Submitted Deliverables Table -->
        <section class="card-panel" id="crtSubmittedDeliverablesSection">
            <div class="panel-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;font-size:1.12rem;color:var(--crt-navy);">My Submitted Deliverables</h2>
                    <p style="margin:4px 0 0;font-size:0.83rem;color:var(--crt-muted);">Track your submitted content links alongside high-level verification and brand review progress.</p>
                </div>
                <span class="crt-status-badge accepted"><?= count($submittedDeliverables) ?> Submissions</span>
            </div>

            <?php if (empty($submittedDeliverables)): ?>
            <div class="crt-empty-state">
                <p>No deliverables submitted yet. Use the form above once your sponsored content is published live.</p>
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="data-table" id="crtSubmittedDeliverablesTable">
                    <thead>
                        <tr>
                            <th>Campaign Name</th>
                            <th>Platform</th>
                            <th>Submitted URL</th>
                            <th>Submission Date</th>
                            <th>Submission Status</th>
                            <th>Visual Evidence</th>
                            <th>Brand Review Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submittedDeliverables as $del):
                            $statusMap = DemoDataService::mapCreatorSubmissionStatus($del);
                            $platKey = strtolower((string)($del['platform'] ?? 'youtube'));
                            $platLabel = $supportedPlatforms[$platKey]['label'] ?? ucfirst($platKey);
                            $capMeta = ContentVerificationService::formatCaptureOutcomeBadge(
                                (string)($del['capture_status'] ?? 'PENDING'),
                                $del['capture_outcome'] ?? null,
                                (string)($del['link_status'] ?? 'PENDING'),
                                ((int)($del['captured_snapshots_count'] ?? 0) > 0)
                            );
                            $needsFallback = empty($capMeta['screenshot_captured']) && in_array($capMeta['key'], ['LOGIN_REQUIRED', 'BOT_PROTECTION', 'CAPTURE_UNAVAILABLE', 'FAILED'], true);
                        ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars(crtDisplayTitle((string)($del['campaign_title'] ?? 'Campaign'))) ?></div>
                                <div style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars(crtDisplayBrandName((string)($del['brand_name'] ?? 'Brand Sponsor'))) ?></div>
                            </td>
                            <td>
                                <span class="platform-pill <?= htmlspecialchars($platKey) ?>"><?= htmlspecialchars($platLabel) ?></span>
                            </td>
                            <td style="max-width:260px;word-break:break-all;font-family:var(--font-mono);font-size:0.78rem;">
                                <a href="<?= htmlspecialchars((string)($del['content_url'] ?? '#')) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);">
                                    <?= htmlspecialchars((string)($del['content_url'] ?? '')) ?>
                                </a>
                            </td>
                            <td style="font-size:0.8rem;color:var(--crt-muted);">
                                <?= !empty($del['submitted_at']) ? date('M d, Y H:i', strtotime((string)$del['submitted_at'])) : '—' ?>
                            </td>
                            <td>
                                <span class="crt-status-badge <?= htmlspecialchars($statusMap['submission_badge']) ?>">
                                    <?= htmlspecialchars($statusMap['submission_status']) ?>
                                </span>
                            </td>
                            <td>
                                <span class="crt-status-badge <?= $capMeta['screenshot_captured'] ? 'accepted' : ($capMeta['key'] === 'FAILED' ? 'rejected' : 'pending') ?>">
                                    <?= htmlspecialchars($capMeta['label']) ?>
                                </span>
                                <?php if (!empty($capMeta['url_accessible']) && empty($capMeta['screenshot_captured'])): ?>
                                <div style="font-size:0.71rem;color:var(--crt-muted);margin-top:3px;">URL Accessible (HTTP <?= (int)($del['link_http_code'] ?? 200) ?>) &bull; Not visually captured</div>
                                <?php endif; ?>
                                <?php if ($needsFallback): ?>
                                <form method="POST" action="<?= $baseUrl ?>/verification.php#crtSubmittedDeliverablesSection" enctype="multipart/form-data" style="display:flex;gap:4px;align-items:center;margin-top:6px;flex-wrap:wrap;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="upload_creator_evidence" value="1">
                                    <input type="hidden" name="deliverable_id" value="<?= (int)$del['id'] ?>">
                                    <input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp" required class="form-input" style="font-size:0.72rem;padding:3px 6px;width:165px;">
                                    <button type="submit" class="crt-btn-navy" style="padding:4px 9px;font-size:0.72rem;">Upload Evidence</button>
                                </form>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="crt-status-badge <?= htmlspecialchars($statusMap['brand_review_badge']) ?>">
                                    <?= htmlspecialchars($statusMap['brand_review_status']) ?>
                                </span>
                                <?php if (!empty($del['brand_review_notes']) && strtoupper((string)($del['brand_review_status'] ?? '')) !== 'PENDING'): ?>
                                <div style="font-size:0.74rem;color:var(--crt-muted);margin-top:4px;max-width:220px;">
                                    <?= htmlspecialchars((string)$del['brand_review_notes']) ?>
                                </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</div>

<script>
(function () {
    var hints = <?= json_encode(array_map(fn($m) => ['hint' => $m['hint'], 'placeholder' => $m['placeholder']], $supportedPlatforms)) ?>;
    var campSel = document.getElementById('crtSubmitCampaignSelect');
    var platSel = document.getElementById('crtSubmitPlatformSelect');
    var urlInput = document.getElementById('crtSubmitContentUrl');
    var hintEl = document.getElementById('crtPlatformUrlHint');

    function syncHint() {
        if (!platSel || !hintEl) return;
        var p = platSel.value || 'youtube';
        var info = hints[p] || hints.youtube;
        hintEl.textContent = info.hint;
    }

    if (platSel) {
        platSel.addEventListener('change', syncHint);
    }
    if (campSel && platSel) {
        campSel.addEventListener('change', function () {
            var opt = campSel.options[campSel.selectedIndex];
            var p = opt ? opt.getAttribute('data-platform') : '';
            if (p && hints[p]) {
                platSel.value = p;
                syncHint();
            }
        });
    }
    if (urlInput && platSel) {
        var form = document.getElementById('crtDeliverableSubmitForm');
        if (form) {
            form.addEventListener('submit', function (e) {
                var val = (urlInput.value || '').trim();
                if (!val.toLowerCase().startsWith('https://')) {
                    e.preventDefault();
                    hintEl.style.color = '#B91C1C';
                    hintEl.textContent = 'Please paste a valid published URL starting with https://';
                    urlInput.focus();
                }
            });
        }
    }
    syncHint();
})();
</script>
</body>
</html>
