<?php
/**
 * CreatorTrust — Creator My Contracts Module
 * Strictly scoped to authenticated creators ($user['role'] === 'creator').
 * Provides contract directory, contract detail view, and clean contract document download.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::requireAuth();
$role = $user['role'] ?? 'brand';
$creatorId = (int)($user['id'] ?? 0);
$requestedId = (int)($_GET['id'] ?? $_GET['campaign_id'] ?? 0);

// Keep Brand and Admin workflows strictly separate
if ($role !== 'creator') {
    if ($role === 'admin') {
        header('Location: ' . BASE_URL . '/admin.php');
    } elseif ($requestedId > 0) {
        header('Location: ' . BASE_URL . '/campaigns/view.php?id=' . $requestedId);
    } else {
        header('Location: ' . BASE_URL . '/campaigns/index.php');
    }
    exit;
}

// Contract Document Download (?id=X&download=1)
if (isset($_GET['download']) && $requestedId > 0) {
    $dlContract = DemoDataService::getCreatorContractById($creatorId, $requestedId);
    if (!$dlContract) {
        http_response_code(403);
        echo 'Access denied or contract not found.';
        exit;
    }

    $dlBrand = crtDisplayBrandName((string)($dlContract['brand_name'] ?? 'Brand Partner'));
    $dlTitle = crtDisplayTitle((string)($dlContract['title'] ?? 'Sponsorship Contract'));
    $dlDescr = crtDisplayCopy(
        (string)($dlContract['description'] ?? ''),
        'Collaborate with ' . $dlBrand . ' on a verified ' . ($dlContract['deliverable_type'] ?? 'sponsored deliverable') . ' campaign under milestone escrow protection.'
    );
    $dlCode = (string)($dlContract['contract_code'] ?? ('CT-CNT-' . str_pad((string)$requestedId, 4, '0', STR_PAD_LEFT)));
    $dlEscrowRef = str_ireplace('ESC-DEMO-', 'ESC-CT-', (string)($dlContract['escrow_reference'] ?? ('ESC-2026-' . str_pad((string)$requestedId, 6, '0', STR_PAD_LEFT))));
    $dlEscrowLabel = (string)($dlContract['escrow_status_info']['label'] ?? 'Funds Held');
    $dlStart = !empty($dlContract['contract_start_date']) ? date('M d, Y', strtotime((string)$dlContract['contract_start_date'])) : 'Upon Acceptance';
    $dlDeadline = !empty($dlContract['deadline']) ? date('M d, Y', strtotime((string)$dlContract['deadline'])) : 'Flexible';
    $dlCreatorName = (string)($dlContract['creator_name'] ?? $user['name'] ?? 'Creator');
    $dlCreatorHandle = (string)($dlContract['creator_handle'] ?? $user['handle'] ?? '');
    $dlSafeFile = preg_replace('/[^A-Za-z0-9\-_]/', '', $dlCode) ?: 'CreatorTrust-Contract';

    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="CreatorTrust-' . $dlSafeFile . '.html"');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($dlCode . ' — ' . $dlTitle) ?></title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; color: #0F172A; margin: 40px auto; max-width: 820px; line-height: 1.6; padding: 0 24px; }
        .doc-head { border-bottom: 3px solid #061A38; padding-bottom: 16px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: flex-end; }
        .doc-brand { font-size: 1.4rem; font-weight: 800; color: #061A38; }
        .doc-code { font-family: Consolas, monospace; font-size: 0.95rem; font-weight: 700; color: #92400E; background: #FEF3C7; padding: 4px 10px; border-radius: 6px; }
        h1 { font-size: 1.45rem; margin: 0 0 6px; color: #061A38; }
        h2 { font-size: 1rem; text-transform: uppercase; letter-spacing: 0.05em; color: #061A38; border-bottom: 1px solid #CBD5E1; padding-bottom: 6px; margin-top: 24px; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 10px; }
        .box { background: #F8FAFC; border: 1px solid #CBD5E1; border-radius: 8px; padding: 14px; }
        .label { font-size: 0.72rem; text-transform: uppercase; color: #64748B; font-weight: 700; }
        .val { font-size: 0.95rem; font-weight: 700; color: #061A38; margin-top: 2px; }
        ul { margin: 8px 0 0 18px; }
        .footer-note { margin-top: 32px; padding-top: 14px; border-top: 1px solid #CBD5E1; font-size: 0.8rem; color: #64748B; }
    </style>
</head>
<body>
    <div class="doc-head">
        <div>
            <div class="doc-brand">CreatorTrust Sponsorship Agreement</div>
            <div style="font-size:0.84rem;color:#475569;">Escrow-Protected Content Collaboration Contract</div>
        </div>
        <div class="doc-code"><?= htmlspecialchars($dlCode) ?></div>
    </div>

    <h1><?= htmlspecialchars($dlTitle) ?></h1>
    <div style="font-size:0.86rem;color:#475569;">
        Category: <strong><?= htmlspecialchars((string)($dlContract['category'] ?? 'General')) ?></strong> &bull;
        Platform: <strong><?= htmlspecialchars(ucfirst((string)($dlContract['platform'] ?? 'Social'))) ?></strong> &bull;
        Escrow Status: <strong><?= htmlspecialchars($dlEscrowLabel) ?></strong>
    </div>

    <h2>1. Contracting Parties</h2>
    <div class="grid">
        <div class="box">
            <div class="label">Brand Sponsor</div>
            <div class="val"><?= htmlspecialchars($dlBrand) ?></div>
            <?php if (!empty($dlContract['brand_handle'])): ?><div>Handle: <?= htmlspecialchars((string)$dlContract['brand_handle']) ?></div><?php endif; ?>
            <?php if (!empty($dlContract['brand_email'])): ?><div>Contact: <?= htmlspecialchars((string)$dlContract['brand_email']) ?></div><?php endif; ?>
        </div>
        <div class="box">
            <div class="label">Assigned Creator</div>
            <div class="val"><?= htmlspecialchars($dlCreatorName) ?></div>
            <?php if ($dlCreatorHandle !== ''): ?><div>Handle: <?= htmlspecialchars($dlCreatorHandle) ?></div><?php endif; ?>
            <div>Primary Platform: <?= htmlspecialchars(ucfirst((string)($dlContract['creator_platform'] ?? $dlContract['platform'] ?? 'Multi'))) ?></div>
        </div>
    </div>

    <h2>2. Campaign Description &amp; Scope of Work</h2>
    <div class="box">
        <p style="margin:0 0 8px;"><?= nl2br(htmlspecialchars($dlDescr)) ?></p>
        <div><strong>Deliverable Format:</strong> <?= htmlspecialchars((string)($dlContract['deliverable_type'] ?? 'Sponsored Deliverable')) ?></div>
        <div><strong>Audience Tier:</strong> <?= htmlspecialchars((string)($dlContract['follower_range'] ?? 'Any')) ?></div>
        <?php if (!empty($dlContract['requirements'])): ?>
        <div style="margin-top:8px;"><strong>Mandatory Requirements:</strong><br><?= nl2br(htmlspecialchars((string)$dlContract['requirements'])) ?></div>
        <?php endif; ?>
    </div>

    <h2>3. Agreed Compensation, Timeline &amp; Escrow</h2>
    <div class="grid">
        <div class="box">
            <div class="label">Agreed Payment Amount</div>
            <div class="val"><?= htmlspecialchars(formatINR((float)($dlContract['agreed_amount'] ?? $dlContract['budget'] ?? 0))) ?></div>
            <div>Escrow Reference: <?= htmlspecialchars($dlEscrowRef) ?></div>
            <div>Escrow Status: <?= htmlspecialchars($dlEscrowLabel) ?></div>
        </div>
        <div class="box">
            <div class="label">Milestones &amp; Retention</div>
            <div>Contract Start Date: <strong><?= htmlspecialchars($dlStart) ?></strong></div>
            <div>Submission Deadline: <strong><?= htmlspecialchars($dlDeadline) ?></strong></div>
            <div>Retention Period: <strong><?= (int)($dlContract['retention_hours'] ?? 24) ?> Hours</strong></div>
            <div>Verification Probes: <strong><?= (int)($dlContract['verified_checks'] ?? 0) ?> / <?= (int)($dlContract['total_checks'] ?? 3) ?> passed</strong></div>
        </div>
    </div>

    <h2>4. Verification Conditions &amp; Terms</h2>
    <ul>
        <li><strong>Deliverable Submission:</strong> Creator must submit a live HTTPS URL on an approved social media domain before <?= htmlspecialchars($dlDeadline) ?>.</li>
        <li><strong>Automated Retention Monitoring:</strong> CreatorTrust verifies live HTTP 200 status across scheduled retention checks covering <?= (int)($dlContract['retention_hours'] ?? 24) ?> hours.</li>
        <li><strong>Escrow Custody &amp; Settlement Authorization:</strong> Funds held in escrow are read-only for the creator; payout settlement is authorized solely by the Brand Sponsor or Platform Administrator once retention criteria are satisfied.</li>
        <li><strong>Dispute Mediation:</strong> Either party may submit evidence for administrative mediation under CreatorTrust platform governance before settlement.</li>
    </ul>

    <div class="footer-note">
        Generated from CreatorTrust Contract Registry &bull; Contract <?= htmlspecialchars($dlCode) ?> &bull; Read-only verifiable record.
    </div>
</body>
</html>
    <?php
    exit;
}

$pageTitle = ($requestedId > 0)
    ? 'Contract Details #CT-CNT-' . str_pad((string)$requestedId, 4, '0', STR_PAD_LEFT) . ' — CreatorTrust'
    : 'My Contracts — CreatorTrust';
$activePage = 'contracts';

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <?php require __DIR__ . '/includes/creator_contracts_view.php'; ?>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</div>
