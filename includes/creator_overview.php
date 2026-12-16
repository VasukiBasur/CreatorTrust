<?php
/**
 * CreatorTrust — Creator Overview Module (Step 1)
 * Uses live MySQL PDO metrics via DemoDataService::getCreatorOverviewData().
 */

$ov = DemoDataService::getCreatorOverviewData($userId);
$anSum = DemoDataService::getCreatorAnalyticsSummary($userId);
$rawPeriod = (string)($_GET['period'] ?? 'monthly');
$period = in_array($rawPeriod, ['weekly', 'monthly', 'yearly'], true) ? $rawPeriod : 'monthly';
$chartData = DemoDataService::getCreatorChartsData($userId, $period);
$displayName = trim((string)($user['name'] ?? 'Creator'));
$baseUrl = BASE_URL;

$creatorThumbPool = [
    $baseUrl . '/assets/images/creator-camp-tech.jpg',
    $baseUrl . '/assets/images/creator-camp-podcast.jpg',
    $baseUrl . '/assets/images/creator-camp-lifestyle.jpg',
];
$crtRenderRing = static function (float $pct, string $centerMain, string $centerSub, string $strokeColor, int $size = 62): string {
    $r = 24;
    $circ = 2 * M_PI * $r;
    $clamped = max(0.0, min(100.0, $pct));
    $offset = $circ * (1 - ($clamped / 100.0));
    return '<div class="crt-ring-box" style="width:' . $size . 'px;height:' . $size . 'px;">'
        . '<svg class="crt-ring-svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 60 60" aria-hidden="true">'
        . '<circle class="crt-ring-track" cx="30" cy="30" r="' . $r . '" stroke-width="5.5"></circle>'
        . '<circle class="crt-ring-fill" cx="30" cy="30" r="' . $r . '" stroke-width="5.5" stroke="' . htmlspecialchars($strokeColor) . '" stroke-dasharray="' . number_format($circ, 2, '.', '') . '" stroke-dashoffset="' . number_format($offset, 2, '.', '') . '"></circle>'
        . '</svg>'
        . '<div class="crt-ring-center"><strong>' . htmlspecialchars($centerMain) . '</strong><span>' . htmlspecialchars($centerSub) . '</span></div>'
        . '</div>';
};
$crtCompPct = $anSum['accepted_collaborations'] > 0 ? round(($anSum['completed_collaborations'] / $anSum['accepted_collaborations']) * 100, 1) : 0.0;
$crtTotEsc = $anSum['released_earnings'] + $anSum['secured_escrow_amount'];
$crtRelRatio = $crtTotEsc > 0 ? round(($anSum['released_earnings'] / $crtTotEsc) * 100, 1) : 0.0;
$crtVerifRate = (float)$anSum['verification_success_rate'];
?>

<!-- Welcome Banner -->
<section class="crt-welcome-card">
    <svg class="crt-doodle-float" style="right:215px;top:12px;width:54px;height:54px;" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="M12 20h28a6 6 0 0 1 6 6v14a6 6 0 0 1-6 6H12a6 6 0 0 1-6-6V26a6 6 0 0 1 6-6z"/>
        <circle cx="26" cy="33" r="6"/><path d="M46 29l12-6v20l-12-6"/>
    </svg>
    <svg class="crt-doodle-float gold" style="right:155px;bottom:10px;width:42px;height:42px;" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="M24 5l4 9 9 1-7 6 2 9-8-5-8 5 2-9-7-6 9-1 4-9z"/>
    </svg>
    <div>
        <div class="crt-perspective-pill">
            <span class="crt-perspective-dot"></span>
            <span>✨ CREATOR PERSPECTIVE &bull; 💜 CREATOR COMMUNITY</span>
        </div>
        <h1 class="crt-welcome-title">Welcome back, <?= htmlspecialchars($displayName) ?></h1>
        <p class="crt-welcome-sub">
            Discover verified sponsorships, track escrow-secured collaborations, and monitor your payouts in one place.
        </p>
        <div class="crt-welcome-actions">
            <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">
                <span>🎯 Discover Campaigns</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                    <polyline points="12 5 19 12 12 19"></polyline>
                </svg>
            </a>
            <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-btn-navy-outline">
                <span>🔔 My Invitations (<?= (int)$anSum['pending_invitations'] ?>)</span>
            </a>
            <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-navy-outline">
                <span>🤝 My Collaborations</span>
            </a>
        </div>
    </div>

    <div class="crt-welcome-photo-wrap">
        <img src="<?= $baseUrl ?>/assets/images/creator-workspace.jpg"
             alt="Content creator working at studio desk with camera and laptop"
             class="crt-welcome-photo">
    </div>
</section>

<!-- 4 Statistics Cards -->
<section class="crt-kpi-grid" aria-label="Creator Overview Statistics">
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="32" cy="32" r="18"/><circle cx="32" cy="32" r="9"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">🎯 Available Campaigns</span>
            <div class="crt-kpi-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$ov['available_campaigns'] ?>"><?= (int)$ov['available_campaigns'] ?></div>
            <div class="crt-kpi-sub">Open brand opportunities</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polygon points="32 10 54 22 32 34 10 22 32 10"/><polyline points="10 34 32 46 54 34"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">🤝 Active Collaborations</span>
            <div class="crt-kpi-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polygon points="12 2 2 7 12 12 22 7 12 2"></polygon>
                    <polyline points="2 17 12 22 22 17"></polyline>
                    <polyline points="2 12 12 17 22 12"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$ov['active_collaborations'] ?>"><?= (int)$ov['active_collaborations'] ?></div>
            <div class="crt-kpi-sub">Accepted, funded &amp; in review</div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/escrow.php" class="crt-kpi-card gold-accent">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="12" y="20" width="40" height="26" rx="6"/><circle cx="32" cy="33" r="6"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">💰 Total Earnings (₹)</span>
            <div class="crt-kpi-icon gold" style="font-size: 1.15rem;">₹</div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (float)$ov['total_earnings'] ?>" data-crt-currency="1"><?= formatINR((float)$ov['total_earnings']) ?></div>
            <div class="crt-kpi-sub"><?= (int)$ov['settled_count'] ?> settled payout(s) &bull; Wallet: <strong><?= formatINR((float)($user['simulated_balance'] ?? 0)) ?></strong></div>
        </div>
    </a>

    <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;section=deliverables" class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="32" cy="34" r="18"/><polyline points="32 24 32 34 40 38"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">📸 Pending Deliverables</span>
            <div class="crt-kpi-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$ov['pending_deliverables'] ?>"><?= (int)$ov['pending_deliverables'] ?></div>
            <div class="crt-kpi-sub">Awaiting submission or review</div>
        </div>
    </a>
</section>

<!-- Creator Wallet & Withdrawal Section -->
<?php
    $wdSummary = $ov['withdrawal_summary'] ?? DemoDataService::getCreatorWithdrawalSummary($userId);
    $wdPostTarget = $baseUrl . '/dashboard.php#crt-withdrawal-section';
    require __DIR__ . '/creator_withdrawal_section.php';
?>

<!-- Separated 5-Bucket Collaboration & Application Hub -->
<section class="crt-workflow-hub" aria-label="Separated Collaboration Categories">
    <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations&amp;status=pending" class="crt-hub-pill-card">
        <div>
            <div class="crt-hub-pill-title">🔔 New Invitations</div>
            <div class="crt-hub-pill-num"><?= (int)$anSum['pending_invitations'] ?></div>
        </div>
        <span class="crt-emoji-badge gold"><?= (int)$anSum['total_invitations'] ?> Total</span>
    </a>
    <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=applications&amp;status=pending" class="crt-hub-pill-card">
        <div>
            <div class="crt-hub-pill-title">📝 My Applications</div>
            <div class="crt-hub-pill-num"><?= (int)$anSum['pending_applications'] ?></div>
        </div>
        <span class="crt-emoji-badge"><?= (int)$anSum['total_applications'] ?> Sent</span>
    </a>
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;status=active" class="crt-hub-pill-card">
        <div>
            <div class="crt-hub-pill-title">🤝 Active Collaborations</div>
            <div class="crt-hub-pill-num"><?= (int)$anSum['active_collaborations'] ?></div>
        </div>
        <span class="crt-emoji-badge violet">In Progress</span>
    </a>
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;status=completed" class="crt-hub-pill-card">
        <div>
            <div class="crt-hub-pill-title">✨ Completed Collabs</div>
            <div class="crt-hub-pill-num"><?= (int)$anSum['completed_collaborations'] ?></div>
        </div>
        <span class="crt-emoji-badge green">Settled</span>
    </a>
    <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=applications&amp;status=rejected" class="crt-hub-pill-card">
        <div>
            <div class="crt-hub-pill-title">⚠️ Rejected / Expired</div>
            <div class="crt-hub-pill-num"><?= (int)$anSum['rejected_expired_applications'] ?></div>
        </div>
        <span class="crt-emoji-badge">History</span>
    </a>
</section>

<!-- Creator Career & Verification Analytics Rings + Real Metrics -->
<section class="crt-analytics-hub" id="crtAnalyticsPulse" aria-label="Creator Analytics and Verification Performance">
    <article class="crt-panel" style="margin-bottom:0;">
        <div class="crt-panel-head" style="margin-bottom:12px;">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="crt-inline-doodle" aria-hidden="true">🚀</span>
                <div>
                    <h2 style="margin:0;">Creator Analytics &amp; Verification Pulse</h2>
                    <p style="margin:2px 0 0;">Live verification, completion &amp; escrow metrics strictly for your account</p>
                </div>
            </div>
            <span class="crt-emoji-badge green">🛡️ Verified</span>
        </div>
        <div class="crt-an-rings-grid">
            <div class="crt-an-ring-tile">
                <?= $crtRenderRing($crtVerifRate, $anSum['total_deliverables'] > 0 ? (round($crtVerifRate) . '%') : '0%', $anSum['verified_deliverables'] . '/' . $anSum['total_deliverables'], '#16A34A', 60) ?>
                <div>
                    <strong>Verification Rate</strong>
                    <span><?= (int)$anSum['verified_deliverables'] ?> of <?= (int)$anSum['total_deliverables'] ?> posts verified</span>
                </div>
            </div>
            <div class="crt-an-ring-tile">
                <?= $crtRenderRing($crtCompPct, $anSum['accepted_collaborations'] > 0 ? (round($crtCompPct) . '%') : '0%', $anSum['completed_collaborations'] . '/' . $anSum['accepted_collaborations'], '#2563EB', 60) ?>
                <div>
                    <strong>Collab Completion</strong>
                    <span><?= (int)$anSum['completed_collaborations'] ?> settled of <?= (int)$anSum['accepted_collaborations'] ?> accepted</span>
                </div>
            </div>
            <div class="crt-an-ring-tile">
                <?= $crtRenderRing($crtRelRatio, $crtTotEsc > 0 ? (round($crtRelRatio) . '%') : '0%', 'Released', '#F2B705', 60) ?>
                <div>
                    <strong>Escrow Released</strong>
                    <span><?= formatINRCompact($anSum['released_earnings']) ?> released &bull; <?= formatINRCompact($anSum['secured_escrow_amount']) ?> held</span>
                </div>
            </div>
        </div>
    </article>

    <article class="crt-panel" style="margin-bottom:0;">
        <div class="crt-panel-head" style="margin-bottom:10px;">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="crt-inline-doodle" aria-hidden="true">💰</span>
                <div>
                    <h2 style="margin:0;">Career Ledger Breakdown</h2>
                    <p style="margin:2px 0 0;">Direct MySQL counts across invitations, escrow &amp; payouts</p>
                </div>
            </div>
        </div>
        <div class="crt-an-metrics-grid">
            <div class="crt-an-mini-stat"><span>🔔 Total Invitations</span><strong><?= (int)$anSum['total_invitations'] ?></strong></div>
            <div class="crt-an-mini-stat"><span>🤝 Accepted Collabs</span><strong><?= (int)$anSum['accepted_collaborations'] ?></strong></div>
            <div class="crt-an-mini-stat"><span>🛡️ Secured Escrow</span><strong style="color:var(--crt-green);"><?= formatINRCompact($anSum['secured_escrow_amount']) ?></strong></div>
            <div class="crt-an-mini-stat"><span>💰 Released Earnings</span><strong style="color:var(--crt-gold-hover, #B45309);"><?= formatINRCompact($anSum['released_earnings']) ?></strong></div>
        </div>
    </article>
</section>

<!-- Analytics Charts (Line, Doughnut, Bar) -->
<section class="crt-charts-section" aria-label="Creator Performance Analytics">
    <div class="crt-charts-header">
        <div>
            <h2 style="margin:0;font-size:1.08rem;font-weight:800;color:var(--crt-navy);">Performance &amp; Earnings Insights</h2>
            <p style="margin:3px 0 0;font-size:0.82rem;color:var(--crt-muted);">
                Live MySQL analytics (<strong><?= ucfirst($period) ?></strong> view)
            </p>
        </div>
        <div class="crt-period-pills" role="group" aria-label="Date Range Filter">
            <a href="<?= $baseUrl ?>/dashboard.php?period=weekly" class="crt-period-pill <?= $period === 'weekly' ? 'active' : '' ?>">Weekly</a>
            <a href="<?= $baseUrl ?>/dashboard.php?period=monthly" class="crt-period-pill <?= $period === 'monthly' ? 'active' : '' ?>">Monthly</a>
            <a href="<?= $baseUrl ?>/dashboard.php?period=yearly" class="crt-period-pill <?= $period === 'yearly' ? 'active' : '' ?>">Yearly</a>
        </div>
    </div>

    <div class="crt-charts-grid">
        <article class="crt-chart-card">
            <div>
                <h3>Monthly Earnings</h3>
                <p class="crt-chart-sub">
                    Released: <strong><?= formatINR((float)$chartData['earnings']['total_released']) ?></strong>
                    &bull; Held: <strong><?= formatINR((float)$chartData['earnings']['total_pending']) ?></strong>
                </p>
            </div>
            <div class="crt-chart-canvas-wrap">
                <canvas id="crtEarningsChart" aria-label="Monthly Earnings Line Chart"></canvas>
            </div>
        </article>

        <article class="crt-chart-card">
            <div>
                <h3>Application Status</h3>
                <p class="crt-chart-sub">
                    Total <?= (int)$chartData['applications']['total'] ?> &bull;
                    <?= (int)$chartData['applications']['accepted'] ?> Accepted &bull;
                    <?= (int)$chartData['applications']['pending'] ?> Pending
                </p>
            </div>
            <div class="crt-chart-canvas-wrap">
                <canvas id="crtApplicationsChart" aria-label="Application Status Doughnut Chart"></canvas>
            </div>
        </article>

        <article class="crt-chart-card">
            <div>
                <h3>Collaboration Status</h3>
                <p class="crt-chart-sub">
                    <?= (int)$chartData['collaborations']['active'] ?> Active &bull;
                    <?= (int)$chartData['collaborations']['completed'] ?> Completed &bull;
                    <?= (int)$chartData['collaborations']['pending'] ?> Pending
                </p>
            </div>
            <div class="crt-chart-canvas-wrap">
                <canvas id="crtCollaborationChart" aria-label="Collaboration Status Bar Chart"></canvas>
            </div>
        </article>
    </div>
</section>
<script>
window.__CRT_OVERVIEW_CHART_DATA = <?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<!-- Streamlined Overview Sections: Recent Campaigns & Pending Tasks -->
<section class="crt-sections-grid">
    <div class="crt-panel">
        <div class="crt-panel-head">
            <div>
                <h2>Recent Campaigns</h2>
                <p>Open approved sponsorships</p>
            </div>
            <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-link-more">Discover All &rarr;</a>
        </div>

        <?php if (empty($ov['recent_campaigns'])): ?>
            <div class="crt-empty-state">
                <p>No open approved campaigns are waiting right now.</p>
                <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-btn-gold">Check Invitations</a>
            </div>
        <?php else: ?>
            <div class="crt-campaign-list">
                <?php foreach ($ov['recent_campaigns'] as $rc):
                    $thumbSrc = crtCampaignThumb($rc, $baseUrl);
                    $cleanTitle = crtDisplayTitle($rc['title'] ?? '');
                    $cleanBrand = crtDisplayBrandName($rc['brand_name'] ?? 'Brand Partner');
                ?>
                <article class="crt-camp-card">
                    <div class="crt-camp-thumb-wrap">
                        <img src="<?= htmlspecialchars($thumbSrc) ?>" alt="<?= htmlspecialchars($cleanTitle) ?>" class="crt-camp-thumb">
                        <span class="crt-camp-platform"><?= htmlspecialchars(ucfirst($rc['platform'] ?? 'Social')) ?></span>
                    </div>
                    <div class="crt-camp-body">
                        <h3 class="crt-camp-title"><?= htmlspecialchars($cleanTitle) ?></h3>
                        <div class="crt-camp-brand">
                            By <strong><?= htmlspecialchars($cleanBrand) ?></strong>
                            &bull; <?= htmlspecialchars($rc['category'] ?? 'Sponsorship') ?>
                        </div>
                        <div class="crt-camp-foot">
                            <span class="crt-camp-budget"><?= formatINR((float)$rc['budget']) ?></span>
                            <a href="<?= $baseUrl ?>/campaigns/index.php?view=available&amp;apply_id=<?= (int)$rc['id'] ?>" class="crt-camp-cta">Apply Now</a>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="crt-panel">
        <div class="crt-panel-head">
            <div>
                <h2>Pending Tasks</h2>
                <p>Actionable creator items</p>
            </div>
            <span class="crt-badge <?= empty($ov['pending_tasks']) ? 'green' : 'amber' ?>">
                <?= count($ov['pending_tasks']) ?> Task(s)
            </span>
        </div>

        <?php if (empty($ov['pending_tasks'])): ?>
            <div class="crt-empty-state">
                <p>0 pending deliverables or unreviewed invitations.</p>
                <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-navy-outline">Browse Campaigns</a>
            </div>
        <?php else: ?>
            <div class="crt-feed-list">
                <?php foreach ($ov['pending_tasks'] as $task): ?>
                <div class="crt-feed-item" style="align-items: center;">
                    <div>
                        <div class="crt-feed-title">
                            <?= htmlspecialchars(crtDisplayTitle($task['title'])) ?>
                            <span class="crt-badge <?= htmlspecialchars($task['badge_class']) ?>" style="margin-left: 6px;">
                                <?= htmlspecialchars($task['badge']) ?>
                            </span>
                        </div>
                        <div class="crt-feed-meta"><?= htmlspecialchars(crtDisplayTitle($task['subtitle'])) ?></div>
                    </div>
                    <a href="<?= $baseUrl . '/' . ltrim($task['link'], '/') ?>" class="crt-camp-cta" style="white-space: nowrap;">
                        <?= htmlspecialchars($task['cta']) ?>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var inp = document.getElementById('dashboardSearchInput');
    if (!inp) return;
    inp.addEventListener('input', function () {
        var q = inp.value.trim().toLowerCase();
        document.querySelectorAll('.crt-camp-card').forEach(function (card) {
            card.style.display = (!q || card.textContent.toLowerCase().indexOf(q) !== -1) ? '' : 'none';
        });
    });
});
</script>
