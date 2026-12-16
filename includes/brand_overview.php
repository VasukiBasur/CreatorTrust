<?php
/**
 * CreatorTrust — Brand Overview Module
 * Rendered inside dashboard.php and brand.php?tab=overview for Brand Sponsors.
 * Backed 100% by live MySQL PDO metrics via DemoDataService::getBrandOverviewData().
 */

$brandId = (int)($user['id'] ?? 0);
$ovRange = strtolower(trim((string)($_GET['ov_range'] ?? 'all')));
$ovFromRaw = trim((string)($_GET['ov_from'] ?? ''));
$ovToRaw = trim((string)($_GET['ov_to'] ?? ''));
$ovDateFrom = null;
$ovDateTo = null;
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ovFromRaw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $ovToRaw)) {
    $ovDateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ovFromRaw) ? $ovFromRaw : null;
    $ovDateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ovToRaw) ? $ovToRaw : null;
    $ovRange = 'custom';
} elseif ($ovRange === '30d') {
    $ovDateFrom = date('Y-m-d', strtotime('-30 days'));
    $ovDateTo = date('Y-m-d');
} elseif ($ovRange === '3m') {
    $ovDateFrom = date('Y-m-d', strtotime('-3 months'));
    $ovDateTo = date('Y-m-d');
} elseif ($ovRange === '6m') {
    $ovDateFrom = date('Y-m-d', strtotime('-6 months'));
    $ovDateTo = date('Y-m-d');
} else {
    $ovRange = 'all';
}
$bov = DemoDataService::getBrandOverviewData($brandId, $ovDateFrom, $ovDateTo);
$brandDisplayName = trim((string)($user['name'] ?? 'Brand Partner'));
$brandHandle = trim((string)($user['handle'] ?? '@brand'));
$brandAvatar = crtAvatarUrl($user['avatar_url'] ?? '', $brandDisplayName, $brandId, BASE_URL);
$brandAvatarSvg = crtAvatarSvg($brandDisplayName, $brandId);
$baseUrl = BASE_URL;

$retTotalItems = (int)$bov['content_retained'] + (int)$bov['content_removed'] + (int)$bov['content_unavailable'] + (int)$bov['content_pending_items'];
$retPct = static function (int $part, int $whole): string {
    return $whole > 0 ? number_format(($part / $whole) * 100, 1) . '%' : '0%';
};
$ovTotalCamps = (int)$bov['total_campaigns'];
$ovCompletedCamps = (int)$bov['completed_collaborations'];
$ovCompPct = $ovTotalCamps > 0 ? round(($ovCompletedCamps / $ovTotalCamps) * 100, 1) : 0.0;
$ovEscTotal = (float)$bov['total_escrow_funds'];
$ovEscRel = (float)$bov['released_escrow_funds'];
$ovEscPct = $ovEscTotal > 0 ? min(100.0, round(($ovEscRel / $ovEscTotal) * 100, 1)) : 0.0;
$ovActiveCamps = (int)$bov['active_campaigns'];
$ovHiredCreators = (int)$bov['hired_creators'];
$ovActiveRatioPct = $ovTotalCamps > 0 ? min(100.0, round(($ovActiveCamps / $ovTotalCamps) * 100, 1)) : 0.0;
$ovRenderRing = static function (float $pct, string $centerMain, string $centerSub, string $strokeColor, int $size = 64): string {
    $r = 25;
    $circ = 2 * M_PI * $r;
    $clamped = max(0.0, min(100.0, $pct));
    $offset = $circ * (1 - ($clamped / 100.0));
    return '<div class="ct-ring-box" style="width:' . $size . 'px;height:' . $size . 'px;">'
        . '<svg class="ct-ring-svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" aria-hidden="true">'
        . '<circle class="ct-ring-track" cx="32" cy="32" r="' . $r . '" stroke-width="6"></circle>'
        . '<circle class="ct-ring-fill" cx="32" cy="32" r="' . $r . '" stroke-width="6" stroke="' . htmlspecialchars($strokeColor) . '" stroke-dasharray="' . number_format($circ, 2, '.', '') . '" stroke-dashoffset="' . number_format($offset, 2, '.', '') . '"></circle>'
        . '</svg>'
        . '<div class="ct-ring-center"><strong>' . htmlspecialchars($centerMain) . '</strong><span>' . htmlspecialchars($centerSub) . '</span></div>'
        . '</div>';
};
$ovPerfSumCommitted = array_sum(array_map('floatval', $bov['monthly_budgets'] ?? []));
$ovPerfSumReleased = array_sum(array_map('floatval', $bov['monthly_released'] ?? []));
?>

<!-- Brand Welcome Banner (Light Blue + Gold Accent + Subtle Marketing Doodles) -->
<section class="brd-welcome-card brd-ov-card-anim">
    <svg class="brd-ov-doodle" style="right:18px;top:10px;width:72px;height:72px;" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="M10 38V24l28-10v34L10 38z"/><path d="M38 14l10-4v38l-10-4"/><path d="M16 39l3 13h7l-2-11"/><circle cx="54" cy="22" r="2.5"/><path d="M51 31l7 2M51 15l7-3"/>
    </svg>
    <svg class="brd-ov-doodle brd-ov-doodle-gold" style="right:112px;bottom:8px;width:48px;height:48px;" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="M24 5l4 9 9 1-7 6 2 9-8-5-8 5 2-9-7-6 9-1 4-9z"/>
    </svg>
    <div class="brd-welcome-left">
        <img src="<?= htmlspecialchars($brandAvatar) ?>"
             data-fallback="<?= htmlspecialchars($brandAvatarSvg) ?>"
             onerror="this.onerror=null;this.src=this.dataset.fallback;"
             alt="<?= htmlspecialchars($brandDisplayName) ?>"
             class="brd-welcome-logo">
        <div>
            <div class="brd-perspective-pill">
                <span class="brd-perspective-dot"></span>
                <span>🛡️ BRAND PERSPECTIVE &bull; ✨ VERIFIED TRUST</span>
            </div>
            <h1 class="brd-welcome-title">Welcome back, <?= htmlspecialchars($brandDisplayName) ?></h1>
            <p class="brd-welcome-sub">
                <?= htmlspecialchars($brandHandle) ?> &bull; Launch verified creator campaigns, monitor deliverables, and manage escrow payouts.
            </p>
        </div>
    </div>

    <div class="brd-welcome-actions">
        <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <line x1="12" y1="5" x2="12" y2="19"></line>
                <line x1="5" y1="12" x2="19" y2="12"></line>
            </svg>
            <span>Create Campaign</span>
        </a>
        <a href="<?= $baseUrl ?>/brand.php?tab=creators" class="brd-btn-navy">
            <span>Discover Creators</span>
        </a>
        <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline">
            <span>My Campaigns</span>
        </a>
    </div>
</section>

<!-- Action-Oriented Pending Actions Container -->
<div class="action-alert-container" style="margin-bottom: 18px;">
    <?php if ((int)$bov['pending_applications'] > 0): ?>
    <div class="action-alert-card warning">
        <div>
            <strong><?= (int)$bov['pending_applications'] ?> Creator Application(s) Awaiting Review</strong>
            <div class="action-alert-sub">
                Review incoming creator pitches and accept candidates to lock collaboration milestones.
            </div>
        </div>
        <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="action-alert-btn btn-warning">
            Review Applications &rarr;
        </a>
    </div>
    <?php endif; ?>

    <?php if ((int)$bov['pending_deliverable_reviews'] > 0): ?>
    <div class="action-alert-card info">
        <div>
            <strong><?= (int)$bov['pending_deliverable_reviews'] ?> Verified Deliverable(s) Ready for Your Review</strong>
            <div class="action-alert-sub">
                System verification checks passed. Review the submitted post and approve or request revisions.
            </div>
        </div>
        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables" class="action-alert-btn btn-burgundy">
            Review Deliverables &rarr;
        </a>
    </div>
    <?php endif; ?>

    <?php if (!empty($bov['ready_for_release_campaigns'])): ?>
    <div class="action-alert-card success">
        <div>
            <strong><?= count($bov['ready_for_release_campaigns']) ?> Collaboration(s) Ready for Escrow Release</strong>
            <div class="action-alert-sub">
                All retention checks passed. Authorize simulated payout release from your Escrow &amp; Payments tab.
            </div>
        </div>
        <a href="<?= $baseUrl ?>/brand.php?tab=escrow" class="action-alert-btn btn-success">
            Release Escrow &rarr;
        </a>
    </div>
    <?php endif; ?>

    <?php if ((int)$bov['pending_applications'] === 0 && (int)$bov['pending_deliverable_reviews'] === 0 && empty($bov['ready_for_release_campaigns'])): ?>
    <div class="action-alert-card info">
        <div style="display:flex;align-items:center;gap:8px;">
            <span style="color:var(--brd-green);font-weight:800;">&check;</span>
            <span>All brand campaigns, deliverable reviews, and escrow milestones are up to date.</span>
        </div>
        <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold brd-btn-sm">+ Launch Campaign</a>
    </div>
    <?php endif; ?>
</div>

<!-- Date Range Filter Bar (Synchronizes KPI Cards, Escrow Area Chart, Retention Donut & Campaign Growth) -->
<form method="GET" action="<?= $baseUrl ?>/brand.php" class="brd-ov-filter-bar brd-ov-card-anim" id="brdOverviewDateFilterForm">
    <input type="hidden" name="tab" value="overview">
    <div class="brd-ov-preset-group" role="group" aria-label="Dashboard Date Filter Presets">
        <span style="font-size:0.74rem;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;color:var(--brd-muted);margin-right:4px;">Timeline:</span>
        <a href="<?= $baseUrl ?>/brand.php?tab=overview&amp;ov_range=all" class="brd-ov-preset-btn <?= $ovRange === 'all' ? 'active' : '' ?>">All Time</a>
        <a href="<?= $baseUrl ?>/brand.php?tab=overview&amp;ov_range=30d" class="brd-ov-preset-btn <?= $ovRange === '30d' ? 'active' : '' ?>">Last 30D</a>
        <a href="<?= $baseUrl ?>/brand.php?tab=overview&amp;ov_range=3m" class="brd-ov-preset-btn <?= $ovRange === '3m' ? 'active' : '' ?>">3 Months</a>
        <a href="<?= $baseUrl ?>/brand.php?tab=overview&amp;ov_range=6m" class="brd-ov-preset-btn <?= $ovRange === '6m' ? 'active' : '' ?>">6 Months</a>
    </div>
    <div class="brd-ov-date-inputs">
        <input type="date" name="ov_from" value="<?= htmlspecialchars((string)($ovDateFrom ?? '')) ?>" aria-label="Filter from date">
        <span style="font-size:0.75rem;color:var(--brd-muted);">to</span>
        <input type="date" name="ov_to" value="<?= htmlspecialchars((string)($ovDateTo ?? '')) ?>" aria-label="Filter to date">
        <button type="submit" class="brd-btn-navy brd-btn-sm">Apply</button>
        <?php if ($ovRange !== 'all'): ?>
            <a href="<?= $baseUrl ?>/brand.php?tab=overview" class="brd-btn-outline brd-btn-sm">Reset</a>
        <?php endif; ?>
    </div>
</form>

<!-- 6 Overview KPI Cards -->
<section class="brd-kpi-grid brd-ov-card-anim" aria-label="Brand Overview Metrics">
    <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="34" cy="34" r="20"/><circle cx="34" cy="34" r="10"/><circle cx="34" cy="34" r="3"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🎯</span>Total Campaigns</span>
            <div class="brd-kpi-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/></svg>
            </div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= (int)$bov['total_campaigns'] ?>" data-count-type="int"><?= (int)$bov['total_campaigns'] ?></div>
            <div class="brd-kpi-sub"><?= (int)$bov['active_campaigns'] ?> active &bull; <?= (int)$bov['completed_collaborations'] ?> settled</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/brand.php?tab=campaigns&amp;status=ACTIVE_GROUP" class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M8 44l14-14 10 8 20-22"/><polyline points="42 16 52 16 52 26"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">⚡</span>Active Campaigns</span>
            <div class="brd-kpi-icon blue">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
            </div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= (int)$bov['active_campaigns'] ?>" data-count-type="int"><?= (int)$bov['active_campaigns'] ?></div>
            <div class="brd-kpi-sub">Published &amp; live pipelines</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/brand.php?tab=applications&amp;status=PENDING" class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="16" y="12" width="32" height="42" rx="6"/><line x1="24" y1="26" x2="40" y2="26"/><line x1="24" y1="36" x2="35" y2="36"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">📝</span>Pending Applications</span>
            <div class="brd-kpi-icon gold">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            </div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= (int)$bov['pending_applications'] ?>" data-count-type="int"><?= (int)$bov['pending_applications'] ?></div>
            <div class="brd-kpi-sub">Creator pitches awaiting action</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/brand.php?tab=collaborations" class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="26" cy="24" r="8"/><path d="M12 48c0-8 6-13 14-13s14 5 14 13"/><circle cx="46" cy="26" r="6"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🤝</span>Hired Creators</span>
            <div class="brd-kpi-icon green">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
            </div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= (int)$bov['hired_creators'] ?>" data-count-type="int"><?= (int)$bov['hired_creators'] ?></div>
            <div class="brd-kpi-sub">Accepted collaborations</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/brand.php?tab=escrow" class="brd-kpi-card gold-accent">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="12" y="20" width="40" height="28" rx="6"/><circle cx="32" cy="34" r="6"/><path d="M20 20v-4a12 12 0 0 1 24 0v4"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">💰</span>Total Escrow Funds</span>
            <div class="brd-kpi-icon gold" style="font-weight:800;font-size:1rem;">₹</div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= number_format((float)$bov['total_escrow_funds'], 2, '.', '') ?>" data-count-type="inr"><?= formatINRCompact((float)$bov['total_escrow_funds']) ?></div>
            <div class="brd-kpi-sub">Held: <strong><?= formatINRCompact((float)$bov['held_escrow_funds']) ?></strong> &bull; Released: <strong><?= formatINRCompact((float)$bov['released_escrow_funds']) ?></strong></div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/brand.php?tab=collaborations" class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M32 10l6 12 13 2-9 9 2 13-12-6-12 6 2-13-9-9 13-2 6-12z"/></svg>
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">✨</span>Completed Collaborations</span>
            <div class="brd-kpi-icon green">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            </div>
        </div>
        <div>
            <div class="brd-kpi-value" data-count-target="<?= (int)$bov['completed_collaborations'] ?>" data-count-type="int"><?= (int)$bov['completed_collaborations'] ?></div>
            <div class="brd-kpi-sub">Settled collaborations</div>
        </div>
    </a>
</section>

<!-- Campaign Completion Rings & Collaboration Pipeline Visual Strip -->
<section class="brd-ov-pulse-grid brd-ov-card-anim" aria-label="Campaign Completion Progress and Pipeline Breakdown">
    <article class="brd-card">
        <div class="brd-card-header" style="margin-bottom:12px;">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🎯</span>
                <div>
                    <h2 class="brd-card-title">Campaign Completion &amp; Escrow Pulse</h2>
                    <p class="brd-card-sub">Live completion indicators calculated from campaign &amp; escrow ledger records</p>
                </div>
            </div>
            <span class="ct-emoji-pill gold">✨ Live DB</span>
        </div>
        <div class="brd-ov-rings-row">
            <div class="brd-ov-ring-tile">
                <?= $ovRenderRing($ovCompPct, $ovTotalCamps > 0 ? (round($ovCompPct) . '%') : '0%', $ovCompletedCamps . '/' . $ovTotalCamps, '#16A34A', 66) ?>
                <div class="brd-ov-ring-meta">
                    <strong>Completion Rate</strong>
                    <span><?= $ovCompletedCamps ?> of <?= $ovTotalCamps ?> campaigns settled cleanly</span>
                </div>
            </div>
            <div class="brd-ov-ring-tile">
                <?= $ovRenderRing($ovEscPct, $ovEscTotal > 0 ? (round($ovEscPct) . '%') : '0%', 'Paid', '#F2B705', 66) ?>
                <div class="brd-ov-ring-meta">
                    <strong>Escrow Released</strong>
                    <span><?= formatINRCompact($ovEscRel) ?> released of <?= formatINRCompact($ovEscTotal) ?></span>
                </div>
            </div>
            <div class="brd-ov-ring-tile">
                <?= $ovRenderRing($ovActiveRatioPct, $ovTotalCamps > 0 ? (round($ovActiveRatioPct) . '%') : '0%', $ovActiveCamps . ' Live', '#2563EB', 66) ?>
                <div class="brd-ov-ring-meta">
                    <strong>Creator Activity</strong>
                    <span><?= $ovHiredCreators ?> hired across <?= $ovActiveCamps ?> active campaign(s)</span>
                </div>
            </div>
        </div>
    </article>

    <article class="brd-card">
        <div class="brd-card-header" style="margin-bottom:10px;">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🤝</span>
                <div>
                    <h2 class="brd-card-title">Campaign Pipeline Status</h2>
                    <p class="brd-card-sub">Real-time stage mix across your campaigns</p>
                </div>
            </div>
        </div>
        <?php if ($ovTotalCamps === 0 || empty($bov['status_breakdown'])): ?>
            <div class="brd-chart-empty" style="min-height:110px;padding:18px;">
                <p style="margin:0;">No campaigns in this timeline yet. Launch a campaign or reset date filters.</p>
            </div>
        <?php else:
            $stColorMap = [
                'SETTLED' => ['label' => 'Settled', 'color' => '#16A34A'],
                'READY_FOR_RELEASE' => ['label' => 'Ready Release', 'color' => '#10B981'],
                'FUNDS_HELD' => ['label' => 'Funds Held', 'color' => '#2563EB'],
                'CONTENT_SUBMITTED' => ['label' => 'Content Submitted', 'color' => '#7C3AED'],
                'VERIFYING' => ['label' => 'Verifying', 'color' => '#0284C7'],
                'AWAITING_PAYMENT' => ['label' => 'Awaiting Deposit', 'color' => '#F2B705'],
                'APPROVED' => ['label' => 'Published', 'color' => '#1D4ED8'],
                'OFFERED' => ['label' => 'Offered', 'color' => '#6366F1'],
                'ACCEPTED' => ['label' => 'Accepted', 'color' => '#0EA5E9'],
            ];
        ?>
            <div class="brd-ov-pipeline-bar" role="img" aria-label="Campaign pipeline stage proportions">
                <?php foreach ($bov['status_breakdown'] as $stCode => $stCnt):
                    $segPct = $ovTotalCamps > 0 ? round(((int)$stCnt / $ovTotalCamps) * 100, 2) : 0;
                    $stMeta = $stColorMap[$stCode] ?? ['label' => ucwords(strtolower(str_replace('_', ' ', (string)$stCode))), 'color' => '#64748B'];
                ?>
                <div class="brd-ov-pipeline-seg" style="width:<?= $segPct ?>%;background:<?= htmlspecialchars($stMeta['color']) ?>;" title="<?= htmlspecialchars($stMeta['label'] . ': ' . (int)$stCnt) ?>"></div>
                <?php endforeach; ?>
            </div>
            <div class="brd-ov-status-pills">
                <?php foreach ($bov['status_breakdown'] as $stCode => $stCnt):
                    $stMeta = $stColorMap[$stCode] ?? ['label' => ucwords(strtolower(str_replace('_', ' ', (string)$stCode))), 'color' => '#64748B'];
                ?>
                <span class="brd-ov-stat-pill">
                    <span class="brd-ov-stat-dot" style="background:<?= htmlspecialchars($stMeta['color']) ?>;"></span>
                    <?= htmlspecialchars($stMeta['label']) ?>: <strong><?= (int)$stCnt ?></strong>
                </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
</section>

<?php
    $ovPerfMonthLabels = $bov['monthly_labels'] ?? [];
    $ovPerfMonthBudgets = array_map('floatval', $bov['monthly_budgets'] ?? []);
    $ovPerfMonthReleased = array_map('floatval', $bov['monthly_released'] ?? []);
    $ovPerfSingleMode = count($ovPerfMonthLabels) === 1;
    $ovPerfCommittedSingle = $ovPerfSingleMode ? (float)($ovPerfMonthBudgets[0] ?? 0) : $ovPerfSumCommitted;
    $ovPerfReleasedSingle = $ovPerfSingleMode ? (float)($ovPerfMonthReleased[0] ?? 0) : $ovPerfSumReleased;
    $ovPerfRemainingAccurate = max(0.0, (float)($bov['held_escrow_funds'] ?? 0));
    $ovPerfSingleLabel = $ovPerfSingleMode ? (string)($ovPerfMonthLabels[0] ?? '') : '';
?>
<!-- Campaign & Escrow Performance + Campaign Growth Trajectory (Balanced Side-by-Side) -->
<section class="brd-two-col-split brd-ov-card-anim" style="margin-bottom: 18px;">
    <article class="brd-card" data-ct-perf-mode="<?= empty($ovPerfMonthLabels) ? 'empty' : ($ovPerfSingleMode ? 'single-bar' : 'multi-trend') ?>">
        <div class="brd-card-header" style="margin-bottom:10px;">
            <div style="display:flex;align-items:flex-start;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">💰</span>
                <div>
                    <h2 class="brd-card-title">Campaign &amp; Escrow Performance</h2>
                    <p class="brd-card-sub">
                        <?= $ovPerfSingleMode
                            ? (htmlspecialchars($ovPerfSingleLabel) . ' snapshot &bull; Committed escrow, released payouts &amp; remaining held balance')
                            : 'Monthly committed simulated escrow vs. creator payouts released' ?>
                    </p>
                </div>
            </div>
            <div class="brd-chart-header-metrics">
                <?php if ($ovPerfSingleMode): ?>
                <span class="ct-emoji-pill"><?= htmlspecialchars($ovPerfSingleLabel) ?></span>
                <?php elseif (!empty($ovPerfMonthLabels)): ?>
                <span class="ct-emoji-pill">Committed: <?= formatINRCompact($ovPerfSumCommitted) ?></span>
                <span class="ct-emoji-pill gold">Released: <?= formatINRCompact($ovPerfSumReleased) ?></span>
                <?php endif; ?>
                <a href="<?= $baseUrl ?>/brand.php?tab=analytics" class="brd-btn-outline brd-btn-sm">Full Analytics &rarr;</a>
            </div>
        </div>
        <?php if (empty($ovPerfMonthLabels)): ?>
            <div class="brd-chart-empty" style="min-height:210px;">
                <svg width="68" height="54" viewBox="0 0 80 64" fill="none" aria-hidden="true">
                    <rect x="10" y="14" width="60" height="40" rx="8" fill="#EFF6FF" stroke="#93C5FD" stroke-width="1.8"/>
                    <path d="M18 42l12-10 10 6 18-16" stroke="#1D4ED8" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                    <circle cx="58" cy="22" r="4" fill="#F2B705"/>
                </svg>
                <h3>✨ No Escrow Activity in Timeline</h3>
                <p>No simulated escrow deposits or milestone releases fall inside this selected date range.</p>
                <?php if ($ovRange !== 'all'): ?>
                <a href="<?= $baseUrl ?>/brand.php?tab=overview" class="brd-btn-outline brd-btn-sm">Show All Time</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php if ($ovPerfSingleMode): ?>
            <div class="brd-ov-single-legend" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:8px;font-size:0.74rem;font-weight:700;color:var(--brd-muted);">
                <span style="display:inline-flex;align-items:center;gap:5px;"><span class="brd-perf-dot-navy" style="width:10px;height:10px;border-radius:3px;"></span>Committed Escrow: <strong style="color:var(--brd-navy);"><?= formatINRCompact($ovPerfCommittedSingle) ?></strong></span>
                <span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:10px;height:10px;border-radius:3px;background:#F2B705;"></span>Released Payouts: <strong style="color:var(--brd-navy);"><?= formatINRCompact($ovPerfReleasedSingle) ?></strong></span>
                <span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:10px;height:10px;border-radius:3px;background:#2563EB;"></span>Remaining Unreleased: <strong style="color:var(--brd-navy);"><?= formatINRCompact($ovPerfRemainingAccurate) ?></strong></span>
            </div>
            <?php endif; ?>
            <div class="brd-chart-box" style="height:<?= $ovPerfSingleMode ? '235px' : '265px' ?>;">
                <canvas id="brdOverviewPerfChart"></canvas>
            </div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:flex-start;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">📊</span>
                <div>
                    <h2 class="brd-card-title">Campaign Growth Trajectory</h2>
                    <p class="brd-card-sub">Monthly campaigns created, active pipelines, and completed collaborations</p>
                </div>
            </div>
            <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline brd-btn-sm">Manage Campaigns &rarr;</a>
        </div>
        <?php if (empty($bov['growth_labels'])): ?>
            <div class="brd-chart-empty">
                <svg width="68" height="54" viewBox="0 0 80 64" fill="none" aria-hidden="true">
                    <circle cx="40" cy="32" r="22" fill="#FFFBEB" stroke="#FCD34D" stroke-width="1.8" stroke-dasharray="4 3"/>
                    <path d="M28 38V28M40 38V22M52 38V31" stroke="#061A38" stroke-width="3" stroke-linecap="round"/>
                </svg>
                <h3>🎯 No Campaigns Created Here</h3>
                <p>No campaigns were created within the selected filter dates. Try expanding the timeline.</p>
                <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold brd-btn-sm">+ Create Campaign</a>
            </div>
        <?php else: ?>
            <div class="brd-chart-box" style="height:265px;">
                <canvas id="brdCampaignGrowthChart"></canvas>
            </div>
        <?php endif; ?>
    </article>
</section>

<!-- Upcoming Campaign Deadlines -->
<section style="margin-bottom: 18px;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">⏱️</span>
                <div>
                    <h2 class="brd-card-title">Upcoming Campaign Deadlines</h2>
                    <p class="brd-card-sub">Active &amp; scheduled campaign delivery dates</p>
                </div>
            </div>
            <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline brd-btn-sm">All Campaigns</a>
        </div>
        <?php if (empty($bov['upcoming_deadlines'])): ?>
            <p style="font-size:0.84rem;color:var(--brd-muted);margin:12px 0 0;">No upcoming active deadlines. Create a new campaign to get started.</p>
        <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:10px;">
                <?php foreach ($bov['upcoming_deadlines'] as $dl):
                    $dlStatus = (string)($dl['status'] ?? 'PENDING_APPROVAL');
                    $dlKey = strtolower(str_replace('_', '-', $dlStatus));
                ?>
                <div class="brd-ov-list-row" style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;border:1px solid var(--brd-border-soft);border-radius:10px;" data-brd-searchable="<?= htmlspecialchars($dl['title'] . ' ' . ($dl['creator_name'] ?? '')) ?>">
                    <div style="min-width:0;">
                        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$dl['id'] ?>" style="font-weight:700;font-size:0.85rem;color:var(--brd-navy);text-decoration:none;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <?= htmlspecialchars($dl['title']) ?>
                        </a>
                        <div style="font-size:0.75rem;color:var(--brd-muted);margin-top:2px;">
                            <?= htmlspecialchars(ucfirst($dl['platform'] ?? 'Social')) ?> &bull;
                            <?= !empty($dl['creator_name']) ? htmlspecialchars($dl['creator_name']) : 'Open for creators' ?> &bull;
                            <strong><?= formatINR((float)$dl['budget']) ?></strong>
                        </div>
                    </div>
                    <div style="text-align:right;flex-shrink:0;">
                        <span class="brd-badge <?= htmlspecialchars($dlKey) ?>"><?= htmlspecialchars(str_replace('_', ' ', $dlStatus)) ?></span>
                        <div style="font-size:0.72rem;color:var(--brd-muted);margin-top:4px;font-family:monospace;">
                            Due <?= !empty($dl['deadline']) ? date('M d, Y', strtotime($dl['deadline'])) : '—' ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
</section>

<!-- Recent Applications & Recent Activities -->
<section class="brd-grid-2">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🤝</span>
                <div>
                    <h2 class="brd-card-title">Recent Applications</h2>
                    <p class="brd-card-sub">Latest creator pitches submitted to your campaigns</p>
                </div>
            </div>
            <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="brd-btn-outline brd-btn-sm">Manage All &rarr;</a>
        </div>
        <?php if (empty($bov['recent_applications'])): ?>
            <p style="font-size:0.84rem;color:var(--brd-muted);margin:8px 0 0;">No creator applications received yet.</p>
        <?php else: ?>
            <div class="brd-table-wrap">
                <table class="brd-table">
                    <thead>
                        <tr>
                            <th>Creator</th>
                            <th>Campaign</th>
                            <th>Budget</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bov['recent_applications'] as $ra):
                            $raStatus = strtoupper((string)($ra['status'] ?? 'PENDING'));
                            $raCls = strtolower($raStatus);
                        ?>
                        <tr data-brd-searchable="<?= htmlspecialchars($ra['creator_name'] . ' ' . $ra['campaign_title']) ?>">
                            <td>
                                <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($ra['creator_name']) ?></div>
                                <div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($ra['creator_handle'] ?? '') ?></div>
                            </td>
                            <td style="max-width:190px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                                <?= htmlspecialchars($ra['campaign_title']) ?>
                            </td>
                            <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)($ra['budget'] ?? $ra['offered_amount'])) ?></td>
                            <td><span class="brd-badge <?= htmlspecialchars($raCls) ?>"><?= htmlspecialchars($raStatus) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🛡️</span>
                <div>
                    <h2 class="brd-card-title">Recent Activities</h2>
                    <p class="brd-card-sub">Live audit events across campaigns, offers, and escrow</p>
                </div>
            </div>
            <a href="<?= $baseUrl ?>/brand.php?tab=notifications" class="brd-btn-outline brd-btn-sm">Notifications</a>
        </div>
        <?php if (empty($bov['recent_activities'])): ?>
            <p style="font-size:0.84rem;color:var(--brd-muted);margin:8px 0 0;">No recent activity entries found yet.</p>
        <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:9px;">
                <?php foreach (array_slice($bov['recent_activities'], 0, 6) as $act): ?>
                <div class="brd-ov-list-row" style="display:flex;align-items:flex-start;justify-content:space-between;gap:10px;padding:9px 11px;border-radius:10px;border:1px solid var(--brd-border-soft);">
                    <div style="min-width:0;">
                        <div style="font-size:0.83rem;font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($act['title']) ?></div>
                        <div style="font-size:0.75rem;color:var(--brd-muted);margin-top:2px;word-break:break-word;"><?= htmlspecialchars($act['meta']) ?></div>
                    </div>
                    <div style="text-align:right;flex-shrink:0;">
                        <span class="brd-badge <?= $act['badge_class'] === 'green' ? 'settled' : ($act['badge_class'] === 'amber' ? 'pending' : ($act['badge_class'] === 'red' ? 'rejected' : 'approved')) ?>">
                            <?= htmlspecialchars($act['badge']) ?>
                        </span>
                        <div style="font-size:0.7rem;color:var(--brd-muted);margin-top:3px;font-family:monospace;"><?= htmlspecialchars($act['time']) ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : {
        text: '#0F172A', muted: '#64748B', grid: 'rgba(148,163,184,0.2)', border: '#FFFFFF'
    };

    // Animated KPI Counters (preserves compact INR formatting & integers)
    if (!reducedMotion) {
        var fmtCompactInr = function (n) {
            if (n >= 10000000) return '₹' + (n / 10000000).toFixed(2) + 'Cr';
            if (n >= 100000) return '₹' + (n / 100000).toFixed(2) + 'L';
            return '₹' + Math.round(n).toLocaleString('en-IN');
        };
        document.querySelectorAll('.brd-kpi-value[data-count-target]').forEach(function (el) {
            var raw = parseFloat(el.getAttribute('data-count-target') || '0');
            var kind = el.getAttribute('data-count-type') || 'int';
            if (!isFinite(raw) || raw <= 0) return;
            var finalTxt = el.textContent;
            var dur = 680;
            var start = null;
            var step = function (ts) {
                if (!start) start = ts;
                var p = Math.min(1, (ts - start) / dur);
                var ease = 1 - Math.pow(1 - p, 3);
                var cur = raw * ease;
                if (p >= 1) {
                    el.textContent = finalTxt;
                } else if (kind === 'inr') {
                    el.textContent = fmtCompactInr(cur);
                } else {
                    el.textContent = String(Math.round(cur));
                }
                if (p < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        });
    }

    // 1. Campaign & Escrow Performance: Grouped Horizontal Comparison Bar for 1 month, Smooth Gradient Trend Area for multi-month
    var perfCanvas = document.getElementById('brdOverviewPerfChart');
    if (perfCanvas && typeof Chart !== 'undefined') {
        var pCtx = perfCanvas.getContext('2d');
        var perfMonthLabels = <?= json_encode($ovPerfMonthLabels) ?>;
        var perfMonthBudgets = <?= json_encode($ovPerfMonthBudgets) ?>;
        var perfMonthReleased = <?= json_encode($ovPerfMonthReleased) ?>;
        var perfSingleMode = <?= $ovPerfSingleMode ? 'true' : 'false' ?>;

        if (perfSingleMode) {
            var committedVal = Number(perfMonthBudgets[0] || 0);
            var releasedVal = Number(perfMonthReleased[0] || 0);
            var remainingVal = <?= json_encode(round($ovPerfRemainingAccurate, 2)) ?>;
            var maxBarVal = Math.max(committedVal, releasedVal, remainingVal, 1000);

            var buildSingleBarColors = function (dark) {
                var gNavy = pCtx.createLinearGradient(0, 0, 420, 0);
                gNavy.addColorStop(0, dark ? '#1E40AF' : '#061A38');
                gNavy.addColorStop(1, dark ? '#60A5FA' : '#1D4ED8');
                var gGold = pCtx.createLinearGradient(0, 0, 420, 0);
                gGold.addColorStop(0, '#D97706');
                gGold.addColorStop(1, '#F2B705');
                var gRem = pCtx.createLinearGradient(0, 0, 420, 0);
                gRem.addColorStop(0, dark ? '#0284C7' : '#2563EB');
                gRem.addColorStop(1, dark ? '#38BDF8' : '#60A5FA');
                return [gNavy, gGold, gRem];
            };

            var inrBarLabelPlugin = {
                id: 'ctInrBarEndLabels',
                afterDatasetsDraw: function (chart) {
                    var meta = chart.getDatasetMeta(0);
                    if (!meta || !meta.data) return;
                    var ctx = chart.ctx;
                    var curPal = window.ctGetChartPalette ? window.ctGetChartPalette() : pal;
                    ctx.save();
                    ctx.font = '700 12px Inter, system-ui, sans-serif';
                    ctx.fillStyle = curPal.text;
                    ctx.textAlign = 'left';
                    ctx.textBaseline = 'middle';
                    meta.data.forEach(function (bar, i) {
                        var rawVal = Number(chart.data.datasets[0].data[i] || 0);
                        var txt = '₹' + rawVal.toLocaleString('en-IN');
                        ctx.fillText(txt, bar.x + 8, bar.y);
                    });
                    ctx.restore();
                }
            };

            var singlePerfChart = new Chart(pCtx, {
                type: 'bar',
                data: {
                    labels: ['Committed Escrow', 'Released Payouts', 'Remaining Unreleased'],
                    datasets: [{
                        label: <?= json_encode($ovPerfSingleLabel . ' Escrow Breakdown (INR)') ?>,
                        data: [committedVal, releasedVal, remainingVal],
                        backgroundColor: buildSingleBarColors(document.documentElement.getAttribute('data-theme') === 'dark'),
                        borderRadius: 10,
                        borderSkipped: false,
                        barThickness: 28
                    }]
                },
                plugins: [inrBarLabelPlugin],
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    layout: { padding: { right: 64, top: 4, bottom: 2 } },
                    animation: reducedMotion ? false : { duration: 760, easing: 'easeOutCubic' },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            padding: 10,
                            cornerRadius: 10,
                            callbacks: {
                                label: function (ctx) {
                                    return ' ' + ctx.label + ': ₹' + Number(ctx.parsed.x || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            suggestedMax: Math.ceil(maxBarVal * 1.18),
                            border: { display: false },
                            grid: { color: pal.grid },
                            ticks: {
                                color: pal.muted,
                                font: { size: 11 },
                                callback: function (v) { return '₹' + Number(v).toLocaleString('en-IN'); }
                            }
                        },
                        y: {
                            grid: { display: false },
                            ticks: { color: pal.text, font: { size: 12, weight: '700' } }
                        }
                    }
                }
            });
            singlePerfChart.$ctRefreshTheme = function (newPal) {
                singlePerfChart.data.datasets[0].backgroundColor = buildSingleBarColors(newPal.isDark);
                if (singlePerfChart.options.scales && singlePerfChart.options.scales.y && singlePerfChart.options.scales.y.ticks) {
                    singlePerfChart.options.scales.y.ticks.color = newPal.text;
                }
            };
        } else {
            var buildPerfGrads = function (dark) {
                var g1 = pCtx.createLinearGradient(0, 0, 0, 240);
                g1.addColorStop(0, dark ? 'rgba(96, 165, 250, 0.36)' : 'rgba(6, 26, 56, 0.28)');
                g1.addColorStop(1, dark ? 'rgba(96, 165, 250, 0.02)' : 'rgba(6, 26, 56, 0.01)');
                var g2 = pCtx.createLinearGradient(0, 0, 0, 240);
                g2.addColorStop(0, dark ? 'rgba(255, 184, 0, 0.38)' : 'rgba(242, 183, 5, 0.36)');
                g2.addColorStop(1, dark ? 'rgba(255, 184, 0, 0.02)' : 'rgba(242, 183, 5, 0.01)');
                return { g1: g1, g2: g2 };
            };
            var pGrads = buildPerfGrads(document.documentElement.getAttribute('data-theme') === 'dark');

            var perfChart = new Chart(pCtx, {
                type: 'line',
                data: {
                    labels: perfMonthLabels,
                    datasets: [
                        {
                            label: 'Committed Escrow (INR)',
                            data: perfMonthBudgets,
                            borderColor: pal.isDark ? '#60A5FA' : '#061A38',
                            backgroundColor: pGrads.g1,
                            dataCtThemeNavy: true,
                            fill: true,
                            tension: 0.42,
                            borderWidth: 2.8,
                            pointRadius: 5,
                            pointHoverRadius: 7.5,
                            pointBorderWidth: 2.5,
                            pointBorderColor: pal.borderColor || '#FFFFFF',
                            pointBackgroundColor: pal.isDark ? '#60A5FA' : '#061A38'
                        },
                        {
                            label: 'Released Payouts (INR)',
                            data: perfMonthReleased,
                            borderColor: '#F59E0B',
                            backgroundColor: pGrads.g2,
                            fill: true,
                            tension: 0.42,
                            borderWidth: 2.8,
                            pointRadius: 5,
                            pointHoverRadius: 7.5,
                            pointBorderWidth: 2.5,
                            pointBorderColor: pal.borderColor || '#FFFFFF',
                            pointBackgroundColor: '#F2B705'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    animation: reducedMotion ? false : { duration: 820, easing: 'easeOutCubic' },
                    plugins: {
                        legend: { position: 'top', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 9, color: pal.text, font: { size: 11.5, weight: '600' }, padding: 14 } },
                        tooltip: {
                            padding: 10,
                            cornerRadius: 10,
                            callbacks: {
                                label: function (ctx) {
                                    return ' ' + ctx.dataset.label + ': ₹' + Number(ctx.parsed.y || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                                }
                            }
                        }
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { color: pal.muted, font: { size: 11, weight: '600' } } },
                        y: {
                            beginAtZero: true,
                            border: { display: false, dash: [4, 4] },
                            grid: { color: pal.grid, tickLength: 0 },
                            ticks: {
                                color: pal.muted,
                                font: { size: 11 },
                                callback: function (v) { return '₹' + Number(v).toLocaleString('en-IN'); }
                            }
                        }
                    }
                }
            });
            perfChart.$ctRefreshTheme = function (newPal) {
                var nextG = buildPerfGrads(newPal.isDark);
                perfChart.data.datasets[0].backgroundColor = nextG.g1;
                perfChart.data.datasets[1].backgroundColor = nextG.g2;
                perfChart.data.datasets[0].pointBorderColor = newPal.borderColor;
                perfChart.data.datasets[1].pointBorderColor = newPal.borderColor;
            };
        }
    }

    // 3. Campaign Growth Smooth Multi-Line Area Chart (Created vs Active vs Completed)
    var isDarkTheme = document.documentElement.getAttribute('data-theme') === 'dark';
    var growthCanvas = document.getElementById('brdCampaignGrowthChart');
    if (growthCanvas && typeof Chart !== 'undefined') {
        var gCtx = growthCanvas.getContext('2d');
        var buildGrowthGrads = function (dark) {
            var ga = gCtx.createLinearGradient(0, 0, 0, 265);
            ga.addColorStop(0, dark ? 'rgba(147, 197, 253, 0.24)' : 'rgba(6, 26, 56, 0.16)');
            ga.addColorStop(1, 'rgba(6, 26, 56, 0.01)');
            var gb = gCtx.createLinearGradient(0, 0, 0, 265);
            gb.addColorStop(0, 'rgba(37, 99, 235, 0.22)');
            gb.addColorStop(1, 'rgba(37, 99, 235, 0.01)');
            var gc = gCtx.createLinearGradient(0, 0, 0, 265);
            gc.addColorStop(0, 'rgba(22, 163, 74, 0.22)');
            gc.addColorStop(1, 'rgba(22, 163, 74, 0.01)');
            return { ga: ga, gb: gb, gc: gc };
        };
        var gGrads = buildGrowthGrads(isDarkTheme);
        var growthChart = new Chart(gCtx, {
            type: 'line',
            data: {
                labels: <?= json_encode($bov['growth_labels']) ?>,
                datasets: [
                    {
                        label: 'Campaigns Created',
                        data: <?= json_encode($bov['growth_created']) ?>,
                        borderColor: isDarkTheme ? '#93C5FD' : '#061A38',
                        backgroundColor: gGrads.ga,
                        dataCtThemeNavy: true,
                        tension: 0.4,
                        borderWidth: 2.7,
                        pointRadius: 5,
                        pointHoverRadius: 7.5,
                        pointBorderWidth: 2.2,
                        pointBorderColor: pal.borderColor || '#FFFFFF',
                        pointBackgroundColor: isDarkTheme ? '#93C5FD' : '#061A38',
                        fill: true
                    },
                    {
                        label: 'Active Campaigns',
                        data: <?= json_encode($bov['growth_active']) ?>,
                        borderColor: '#2563EB',
                        backgroundColor: gGrads.gb,
                        tension: 0.4,
                        borderWidth: 2.7,
                        pointRadius: 5,
                        pointHoverRadius: 7.5,
                        pointBorderWidth: 2.2,
                        pointBorderColor: pal.borderColor || '#FFFFFF',
                        pointBackgroundColor: '#2563EB',
                        fill: true
                    },
                    {
                        label: 'Completed Collaborations',
                        data: <?= json_encode($bov['growth_completed']) ?>,
                        borderColor: '#16A34A',
                        backgroundColor: gGrads.gc,
                        tension: 0.4,
                        borderWidth: 2.7,
                        pointRadius: 5,
                        pointHoverRadius: 7.5,
                        pointBorderWidth: 2.2,
                        pointBorderColor: pal.borderColor || '#FFFFFF',
                        pointBackgroundColor: '#16A34A',
                        fill: true
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                animation: reducedMotion ? false : { duration: 820, easing: 'easeOutCubic' },
                plugins: {
                    legend: { position: 'top', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 9, color: pal.text, font: { size: 11.5, weight: '600' }, padding: 14 } },
                    tooltip: { padding: 10, cornerRadius: 10 }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { color: pal.muted, font: { size: 11, weight: '600' } } },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        ticks: { stepSize: 1, precision: 0, color: pal.muted, font: { size: 11 } },
                        grid: { color: pal.grid }
                    }
                }
            }
        });
        growthChart.$ctRefreshTheme = function (newPal) {
            var nextG = buildGrowthGrads(newPal.isDark);
            growthChart.data.datasets[0].backgroundColor = nextG.ga;
            growthChart.data.datasets[1].backgroundColor = nextG.gb;
            growthChart.data.datasets[2].backgroundColor = nextG.gc;
            growthChart.data.datasets.forEach(function (d) { d.pointBorderColor = newPal.borderColor; });
        };
    }
});
</script>
