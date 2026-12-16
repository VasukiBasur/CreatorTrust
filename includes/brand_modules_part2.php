<?php
/**
 * CreatorTrust — Brand Dashboard Modules (Part 2: Deliverables, Escrow, Disputes, Analytics, Notifications, Profile)
 */

$baseUrl = BASE_URL;
$csrfToken = Auth::csrfToken();

if ($tab === 'deliverables'):
    $filterCampId = (int)($_GET['campaign_id'] ?? 0);
    $filterCreatorId = (int)($_GET['creator_id'] ?? 0);
    $filterDelivId = (int)($_GET['deliverable_id'] ?? 0);
    $isVerifFiltered = ($filterCampId > 0 || $filterCreatorId > 0 || $filterDelivId > 0);
    $filteredCampObj = ($filterCampId > 0 && Database::isConnected())
        ? Database::fetch("SELECT id, title, selected_creator_id FROM campaigns WHERE id = ? AND brand_id = ? LIMIT 1", [$filterCampId, $brandId])
        : null;
    if ($filterCampId > 0 && !$filteredCampObj) {
        // Unauthorized or missing campaign filter falls back safely to empty result set
        $filterCampId = -1;
    }
    $filteredDelivObj = ($filterDelivId > 0 && Database::isConnected())
        ? Database::fetch(
            "SELECT d.id, d.campaign_id, c.title AS campaign_title FROM deliverables d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE d.id = ? AND c.brand_id = ? LIMIT 1",
            [$filterDelivId, $brandId]
        )
        : null;
    if ($filterDelivId > 0 && !$filteredDelivObj) {
        $filterDelivId = -1;
    } elseif ($filteredDelivObj && $filterCampId === 0) {
        $filterCampId = (int)$filteredDelivObj['campaign_id'];
        $filteredCampObj = Database::fetch("SELECT id, title, selected_creator_id FROM campaigns WHERE id = ? AND brand_id = ? LIMIT 1", [$filterCampId, $brandId]);
    }
    $filteredCreatorObj = ($filterCreatorId > 0 && Database::isConnected())
        ? Database::fetch("SELECT id, name, handle FROM users WHERE id = ? LIMIT 1", [$filterCreatorId])
        : null;

    $delivs = DemoDataService::getBrandDeliverables(
        $brandId,
        $filterCampId !== 0 ? $filterCampId : null,
        $filterCreatorId > 0 ? $filterCreatorId : null
    );
    if ($filterDelivId > 0) {
        $delivs = array_values(array_filter($delivs, fn($dRow) => (int)($dRow['id'] ?? 0) === $filterDelivId));
    } elseif ($filterDelivId < 0) {
        $delivs = [];
    }
    $linkVerifsAll = ContentVerificationService::getLinkVerifications($brandId, $filterCreatorId > 0 ? $filterCreatorId : null);
    $linkVerifs = $filterCampId > 0
        ? array_values(array_filter($linkVerifsAll, fn($lvItem) => (int)($lvItem['campaign_id'] ?? 0) === $filterCampId))
        : ($filterCampId < 0 ? [] : $linkVerifsAll);
    if ($filterDelivId > 0) {
        $linkVerifs = array_values(array_filter($linkVerifs, fn($lvItem) => (int)($lvItem['deliverable_id'] ?? 0) === $filterDelivId));
    } elseif ($filterDelivId < 0) {
        $linkVerifs = [];
    }
    $autoSnapData = ContentVerificationService::getContentSnapshotsOverview($brandId, $filterCreatorId > 0 ? $filterCreatorId : null, $baseUrl);
    if ($filterCampId > 0 || $filterCreatorId > 0 || $filterDelivId !== 0) {
        $allowedDelivIdsMap = [];
        foreach ($delivs as $dlFilt) {
            $allowedDelivIdsMap[(int)($dlFilt['id'] ?? 0)] = true;
        }
        $autoSnapData['items'] = array_values(array_filter($autoSnapData['items'], fn($it) => isset($allowedDelivIdsMap[(int)($it['deliverable_id'] ?? 0)])));
        $autoSnapData['summary']['total_captured'] = count(array_filter($autoSnapData['items'], fn($it) => strtoupper((string)($it['capture_status'] ?? '')) === 'CAPTURED'));
        $autoSnapData['summary']['total_unavailable'] = count(array_filter($autoSnapData['items'], fn($it) => strtoupper((string)($it['capture_status'] ?? '')) !== 'CAPTURED'));
    }
    $snapData = DemoDataService::getBrandSnapshotsData($brandId, ['campaign_id' => $filterCampId, 'creator_id' => $filterCreatorId], $baseUrl);
    $retData = DemoDataService::getBrandRetentionChecksData($brandId, ['campaign_id' => $filterCampId, 'creator_id' => $filterCreatorId], $baseUrl);
    if ($filterDelivId > 0) {
        $snapData['items'] = array_values(array_filter($snapData['items'], fn($it) => (int)($it['deliverable_id'] ?? 0) === $filterDelivId));
        $snapData['summary']['total_snapshots'] = array_sum(array_map(fn($it) => (int)($it['snapshot_count'] ?? 0), $snapData['items']));
        $retData['items'] = array_values(array_filter($retData['items'], fn($it) => (int)($it['deliverable_id'] ?? 0) === $filterDelivId));
        $retData['summary']['total_items'] = count($retData['items']);
    } elseif ($filterDelivId < 0) {
        $snapData['items'] = [];
        $snapData['summary']['total_snapshots'] = 0;
        $retData['items'] = [];
        $retData['summary']['total_items'] = 0;
    }
    $snapSummary = $snapData['summary'];
    $snapItems = $snapData['items'];
    $autoSnapSummary = $autoSnapData['summary'];
    $autoSnapByDeliv = [];
    foreach ($autoSnapData['items'] as $asItem) {
        $autoSnapByDeliv[(int)$asItem['deliverable_id']] = $asItem;
    }
    $retSummary = $retData['summary'];
    $retItems = $retData['items'];
    $activeDelivSec = strtolower(trim((string)($_GET['section'] ?? 'all')));
    $vhWhere = "c.brand_id = ?";
    $vhParams = [$brandId];
    if ($filterCampId !== 0) {
        $vhWhere .= " AND c.id = ?";
        $vhParams[] = $filterCampId;
    }
    if ($filterCreatorId > 0) {
        $vhWhere .= " AND COALESCE(d.creator_id, c.selected_creator_id) = ?";
        $vhParams[] = $filterCreatorId;
    }
    if ($filterDelivId !== 0) {
        $vhWhere .= " AND vl.deliverable_id = ?";
        $vhParams[] = $filterDelivId;
    }
    $vhSummaryRow = Database::isConnected() ? Database::fetch(
        "SELECT
            COUNT(*) AS total_cnt,
            COALESCE(SUM(CASE WHEN vl.status = 'VERIFIED' THEN 1 ELSE 0 END), 0) AS verified_cnt,
            COALESCE(SUM(CASE WHEN vl.status IN ('FAILED','INCONCLUSIVE') THEN 1 ELSE 0 END), 0) AS failed_cnt,
            COALESCE(SUM(CASE WHEN vl.status = 'PENDING' THEN 1 ELSE 0 END), 0) AS pending_cnt
         FROM verification_logs vl
         INNER JOIN campaigns c ON vl.campaign_id = c.id
         LEFT JOIN deliverables d ON vl.deliverable_id = d.id
         WHERE {$vhWhere}",
        $vhParams
    ) : null;
    $vhTotals = [
        'total' => (int)($vhSummaryRow['total_cnt'] ?? 0),
        'verified' => (int)($vhSummaryRow['verified_cnt'] ?? 0),
        'failed' => (int)($vhSummaryRow['failed_cnt'] ?? 0),
        'pending' => (int)($vhSummaryRow['pending_cnt'] ?? 0),
    ];
    $cpStageRows = Database::isConnected() ? Database::query(
        "SELECT vl.check_number, vl.status, COUNT(*) AS cnt
         FROM verification_logs vl
         INNER JOIN campaigns c ON vl.campaign_id = c.id
         LEFT JOIN deliverables d ON vl.deliverable_id = d.id
         WHERE {$vhWhere}
         GROUP BY vl.check_number, vl.status",
        $vhParams
    ) : [];
    $cpStats = [
        'hour_1' => ['label' => 'Hour 1 Check', 'sub' => 'Initial publish verification', 'verified' => 0, 'failed' => 0, 'pending' => 0, 'total' => 0],
        'hour_12' => ['label' => 'Hour 12 Check', 'sub' => 'Mid-window availability', 'verified' => 0, 'failed' => 0, 'pending' => 0, 'total' => 0],
        'hour_24' => ['label' => 'Hour 24 Check', 'sub' => '24h live persistence', 'verified' => 0, 'failed' => 0, 'pending' => 0, 'total' => 0],
        'retention' => ['label' => 'Extended Retention', 'sub' => 'Long-term stay checks', 'verified' => 0, 'failed' => 0, 'pending' => 0, 'total' => 0],
    ];
    foreach ($cpStageRows as $csr) {
        $cn = (int)($csr['check_number'] ?? 1);
        $ck = $cn === 1 ? 'hour_1' : ($cn === 2 ? 'hour_12' : ($cn === 3 ? 'hour_24' : 'retention'));
        $stUp = strtoupper((string)($csr['status'] ?? 'PENDING'));
        $cntN = (int)($csr['cnt'] ?? 0);
        if ($stUp === 'VERIFIED') $cpStats[$ck]['verified'] += $cntN;
        elseif (in_array($stUp, ['FAILED', 'INCONCLUSIVE'], true)) $cpStats[$ck]['failed'] += $cntN;
        else $cpStats[$ck]['pending'] += $cntN;
        $cpStats[$ck]['total'] += $cntN;
    }
    $brandVerifHist = Database::isConnected() ? Database::query(
        "SELECT vl.*, c.title AS campaign_title, c.platform AS campaign_platform, c.retention_days,
                d.content_url, d.platform AS deliverable_platform,
                COALESCE(cr.name, 'Assigned Creator') AS creator_name,
                COALESCE(cr.handle, '') AS creator_handle
         FROM verification_logs vl
         INNER JOIN campaigns c ON vl.campaign_id = c.id
         LEFT JOIN deliverables d ON vl.deliverable_id = d.id
         LEFT JOIN users cr ON COALESCE(d.creator_id, c.selected_creator_id) = cr.id
         WHERE {$vhWhere}
         ORDER BY COALESCE(vl.executed_at, vl.scheduled_at) DESC, vl.id DESC LIMIT 120",
        $vhParams
    ) : [];
    $ssrfProbeResult = $_SESSION['brd_ssrf_probe_result'] ?? null;
    unset($_SESSION['brd_ssrf_probe_result']);
    $verifMetrics = DemoDataService::getBrandOverviewData($brandId);
    if ($isVerifFiltered) {
        $verifMetrics['total_submissions'] = count($delivs);
        $verifMetrics['total_snapshots'] = max((int)($snapSummary['total_snapshots'] ?? 0), (int)($autoSnapSummary['total_captured'] ?? 0));
        $verifMetrics['verified_content'] = (int)($retSummary['verified_deliverables'] ?? 0);
        $verifMetrics['content_retained'] = (int)($retSummary['retained'] ?? 0);
        $verifMetrics['content_removed'] = (int)($retSummary['removed'] ?? 0);
        $verifMetrics['content_unavailable'] = (int)($retSummary['unavailable'] ?? 0);
        $verifMetrics['content_pending_items'] = (int)($retSummary['pending_items'] ?? 0);
        $verifMetrics['pending_retention_checks'] = (int)($retSummary['pending_checks'] ?? 0);
    }
    $retTotalItems = (int)$verifMetrics['content_retained'] + (int)$verifMetrics['content_removed'] + (int)$verifMetrics['content_unavailable'] + (int)$verifMetrics['content_pending_items'];
    $retPct = static function (int $part, int $whole): string {
        return $whole > 0 ? number_format(($part / $whole) * 100, 1) . '%' : '0%';
    };
    $retPctNum = static function (int $part, int $whole): float {
        return $whole > 0 ? min(100.0, round(($part / $whole) * 100, 1)) : 0.0;
    };
    $verifRenderRing = static function (float $pct, string $centerLabel, string $strokeColor, int $size = 56): string {
        $r = 22;
        $circ = 2 * M_PI * $r;
        $clamped = max(0.0, min(100.0, $pct));
        $offset = $circ * (1 - ($clamped / 100.0));
        return '<div class="ct-ring-box" style="width:' . $size . 'px;height:' . $size . 'px;">'
            . '<svg class="ct-ring-svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 56 56" aria-hidden="true">'
            . '<circle class="ct-ring-track" cx="28" cy="28" r="' . $r . '" stroke-width="5.5"></circle>'
            . '<circle class="ct-ring-fill" cx="28" cy="28" r="' . $r . '" stroke-width="5.5" stroke="' . htmlspecialchars($strokeColor) . '" stroke-dasharray="' . number_format($circ, 2, '.', '') . '" stroke-dashoffset="' . number_format($offset, 2, '.', '') . '"></circle>'
            . '</svg>'
            . '<div class="ct-ring-center"><strong style="font-size:0.74rem;">' . htmlspecialchars($centerLabel) . '</strong></div>'
            . '</div>';
    };
    $totalSubsCount = (int)$verifMetrics['total_submissions'];
    $snapRingPct = $totalSubsCount > 0 ? min(100.0, round(((int)$verifMetrics['total_snapshots'] / $totalSubsCount) * 100, 1)) : 0.0;
    $verifiedRingPct = $retPctNum((int)$verifMetrics['verified_content'], $totalSubsCount);
    $retainedRingPct = $retPctNum((int)$verifMetrics['content_retained'], $retTotalItems);
    $removedRingPct = $retPctNum((int)$verifMetrics['content_removed'], $retTotalItems);
    $pendingRingPct = $retPctNum((int)$verifMetrics['content_pending_items'], $retTotalItems);
?>
<div class="brd-module-header">
    <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="ct-emoji-pill">🛡️ Trust &amp; Verification</span>
            <span class="ct-emoji-pill gold">⏱️ Hour 1 / 12 / 24 Monitoring</span>
        </div>
        <h1 class="brd-module-title">Deliverables &amp; Automated Content Verification Center</h1>
        <p class="brd-module-sub">Live SSRF &amp; URL verification probe, automated Playwright page snapshots, active Hour 1/12/24 retention monitoring queue, and verification audit history.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <a href="#brd-section-deliverables" class="brd-btn-outline brd-btn-sm">1. Deliverable Submissions (<?= count($delivs) ?>)</a>
        <a href="#brd-section-link-verification" class="brd-btn-outline brd-btn-sm">🔗 2. Link Verification (<?= count($linkVerifs) ?>)</a>
        <a href="#brd-section-snapshots" class="brd-btn-outline brd-btn-sm">📷 3. Content Snapshots (<?= max((int)$snapSummary['total_snapshots'], (int)$autoSnapSummary['total_captured']) ?>)</a>
        <a href="#brd-section-retention" class="brd-btn-outline brd-btn-sm">⏱️ 4. Retention Queue (<?= (int)$retSummary['total_items'] ?>)</a>
        <a href="#brd-section-ssrf-tester" class="brd-btn-outline brd-btn-sm">5. Live SSRF Probe</a>
        <a href="#brd-section-history" class="brd-btn-navy brd-btn-sm">6. Verification History (<?= count($brandVerifHist) ?>)</a>
    </div>
</div>

<div class="brd-verif-engine-banner">
    <strong>🛡️ Automatic Verification Engine:</strong> CreatorTrust automatically validates submitted HTTPS URLs, checks public reachability, attempts headless Playwright browser screenshot capture, and runs scheduled retention checks. Login walls, anti-bot gates, or temporary errors are honestly labeled <em>Capture Unavailable</em> or <em>Inaccessible</em> without fabricating evidence.
</div>
<?php if ($isVerifFiltered): ?>
<div class="brd-card" style="margin-bottom:16px;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;border-left:4px solid #FFB800;">
    <div style="font-size:0.84rem;color:var(--brd-navy);">
        <strong>Filtered Verification View:</strong>
        <?php if ($filteredCampObj): ?>
            Campaign <strong><?= htmlspecialchars((string)$filteredCampObj['title']) ?></strong>
        <?php else: ?>
            Campaign #<?= (int)$filterCampId ?>
        <?php endif; ?>
        <?php if ($filteredDelivObj): ?>
            &bull; Deliverable <strong>#<?= (int)$filteredDelivObj['id'] ?></strong>
        <?php elseif ($filterDelivId > 0): ?>
            &bull; Deliverable #<?= (int)$filterDelivId ?>
        <?php endif; ?>
        <?php if ($filteredCreatorObj): ?>
            &bull; Creator: <strong><?= htmlspecialchars((string)$filteredCreatorObj['name']) ?></strong> (<?= htmlspecialchars((string)($filteredCreatorObj['handle'] ?? '')) ?>)
        <?php endif; ?>
        <span style="color:var(--brd-muted);margin-left:6px;">Showing matching records only.</span>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ($filteredCampObj): ?>
        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$filteredCampObj['id'] ?>" class="brd-btn-outline brd-btn-sm">&larr; Back to Campaign</a>
        <?php endif; ?>
        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables" class="brd-btn-navy brd-btn-sm">Show All Verification Records</a>
    </div>
</div>
<?php endif; ?>

<!-- Verification Statistics with Circular SVG Progress Rings -->
<section class="brd-kpi-grid-5" id="brdVerificationStatsRow" style="margin-bottom:18px;" aria-label="Content Verification and Retention Metrics">
    <a href="#brd-section-snapshots" class="brd-kpi-card">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">📷</span>Total Snapshots</span>
        </div>
        <div class="brd-verif-kpi-body">
            <div>
                <div class="brd-kpi-value"><?= (int)$verifMetrics['total_snapshots'] ?></div>
                <div class="brd-kpi-sub"><?= $totalSubsCount ?> content submission(s)</div>
            </div>
            <?= $verifRenderRing($snapRingPct, $totalSubsCount > 0 ? (round($snapRingPct) . '%') : '0%', '#1D4ED8', 54) ?>
        </div>
    </a>
    <a href="#brd-section-link-verification" class="brd-kpi-card">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🛡️</span>Verified Content</span>
        </div>
        <div class="brd-verif-kpi-body">
            <div>
                <div class="brd-kpi-value"><?= (int)$verifMetrics['verified_content'] ?></div>
                <div class="brd-kpi-sub">Of <?= $totalSubsCount ?> submission(s)</div>
            </div>
            <?= $verifRenderRing($verifiedRingPct, $totalSubsCount > 0 ? (round($verifiedRingPct) . '%') : '0%', '#2563EB', 54) ?>
        </div>
    </a>
    <a href="#brd-section-retention" class="brd-kpi-card">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">✨</span>Content Retained</span>
        </div>
        <div class="brd-verif-kpi-body">
            <div>
                <div class="brd-kpi-value" style="color:var(--brd-green);"><?= (int)$verifMetrics['content_retained'] ?></div>
                <div class="brd-kpi-sub"><?= $retPct((int)$verifMetrics['content_retained'], $retTotalItems) ?> of submissions</div>
            </div>
            <?= $verifRenderRing($retainedRingPct, $retTotalItems > 0 ? (round($retainedRingPct) . '%') : '0%', '#16A34A', 54) ?>
        </div>
    </a>
    <a href="#brd-section-retention" class="brd-kpi-card">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🚫</span>Content Removed</span>
        </div>
        <div class="brd-verif-kpi-body">
            <div>
                <div class="brd-kpi-value" style="color:var(--brd-red);"><?= (int)$verifMetrics['content_removed'] ?></div>
                <div class="brd-kpi-sub"><?= (int)$verifMetrics['content_unavailable'] ?> unavailable</div>
            </div>
            <?= $verifRenderRing($removedRingPct, $retTotalItems > 0 ? (round($removedRingPct) . '%') : '0%', '#DC2626', 54) ?>
        </div>
    </a>
    <a href="#brd-section-retention" class="brd-kpi-card gold-accent">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">⏱️</span>Pending Retention</span>
        </div>
        <div class="brd-verif-kpi-body">
            <div>
                <div class="brd-kpi-value"><?= (int)$verifMetrics['pending_retention_checks'] ?></div>
                <div class="brd-kpi-sub"><?= (int)$verifMetrics['content_pending_items'] ?> pending submission(s)</div>
            </div>
            <?= $verifRenderRing($pendingRingPct, $retTotalItems > 0 ? (round($pendingRingPct) . '%') : '0%', '#3B82F6', 54) ?>
        </div>
    </a>
</section>

<!-- Retention Monitoring Multi-Colour Doughnut & Hour 1 / Hour 12 / Hour 24 Checkpoint Timeline -->
<section class="brd-two-col-split" style="margin-bottom:18px;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🛡️</span>
                <div>
                    <h2 class="brd-card-title">Retention Monitoring Distribution</h2>
                    <p class="brd-card-sub"><?= $totalSubsCount ?> unique submissions &bull; <?= (int)$verifMetrics['total_snapshots'] ?> screenshot captures</p>
                </div>
            </div>
        </div>
        <?php if ($retTotalItems === 0): ?>
            <div class="brd-chart-empty" style="min-height:200px;">
                <svg width="64" height="64" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                    <path d="M32 10L48 16.5V30.5C48 41.5 41 50.2 32 54C23 50.2 16 41.5 16 30.5V16.5L32 10Z" fill="#EFF6FF" stroke="#2563EB" stroke-width="2"/>
                    <path d="M25.5 32L30 36.5L39 27.5" stroke="#F2B705" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <h3>🛡️ No Retention Data Yet</h3>
                <p>Once creators submit content links, live retained, removed, unavailable, and pending counts will chart here automatically.</p>
            </div>
        <?php else:
            $retLegendRows = [
                ['label' => 'Retained', 'count' => (int)$verifMetrics['content_retained'], 'color' => '#16A34A'],
                ['label' => 'Removed', 'count' => (int)$verifMetrics['content_removed'], 'color' => '#DC2626'],
                ['label' => 'Unavailable', 'count' => (int)$verifMetrics['content_unavailable'], 'color' => '#F97316'],
                ['label' => 'Pending', 'count' => (int)$verifMetrics['content_pending_items'], 'color' => '#3B82F6'],
            ];
        ?>
            <div class="brd-ret-split">
                <div class="brd-donut-wrap" style="height:215px;">
                    <canvas id="brdRetentionMonitorChart"></canvas>
                    <div class="brd-donut-center" style="top:50%;">
                        <strong><?= $retTotalItems ?></strong>
                        <span>Submissions</span>
                    </div>
                </div>
                <div class="brd-ret-legend">
                    <?php foreach ($retLegendRows as $rl):
                        $rlPct = $retPctNum($rl['count'], $retTotalItems);
                    ?>
                    <div class="brd-ret-legend-item">
                        <div class="brd-ret-legend-top">
                            <span style="display:inline-flex;align-items:center;gap:6px;">
                                <span style="width:9px;height:9px;border-radius:3px;background:<?= $rl['color'] ?>;"></span>
                                <?= htmlspecialchars($rl['label']) ?>
                            </span>
                            <span><?= $rl['count'] ?> (<?= number_format($rlPct, 1) ?>%)</span>
                        </div>
                        <div class="brd-ret-legend-bar">
                            <span style="width:<?= $rlPct ?>%;background:<?= $rl['color'] ?>;"></span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">⏱️</span>
                <div>
                    <h2 class="brd-card-title">Retention Check Timeline (Hour 1 / 12 / 24)</h2>
                    <p class="brd-card-sub">Automated verification probe milestones across submitted campaign links</p>
                </div>
            </div>
            <span class="ct-emoji-pill">🔗 <?= (int)$vhTotals['total'] ?> Checks Logged</span>
        </div>
        <div class="brd-ret-timeline-steps">
            <?php foreach ($cpStats as $cpKey => $cp):
                $cpState = 'state-idle';
                $cpIcon = '⏱️';
                if ($cp['failed'] > 0) {
                    $cpState = 'state-fail';
                    $cpIcon = '⚠️';
                } elseif ($cp['pending'] > 0) {
                    $cpState = 'state-pending';
                    $cpIcon = '⏱️';
                } elseif ($cp['verified'] > 0) {
                    $cpState = 'state-pass';
                    $cpIcon = '✅';
                }
                $cpPassPct = $retPctNum($cp['verified'], $cp['total']);
            ?>
            <div class="brd-ret-tl-step <?= $cpState ?>">
                <div class="brd-ret-tl-head">
                    <span class="brd-ret-tl-stage"><?= htmlspecialchars($cp['label']) ?></span>
                    <span aria-hidden="true"><?= $cpIcon ?></span>
                </div>
                <div style="font-size:0.71rem;color:var(--brd-muted);"><?= htmlspecialchars($cp['sub']) ?></div>
                <div class="brd-ret-tl-counts">
                    <span style="color:var(--brd-green);"><?= (int)$cp['verified'] ?> Passed</span>
                    <?php if ($cp['failed'] > 0): ?><span style="color:var(--brd-red);"><?= (int)$cp['failed'] ?> Failed</span><?php endif; ?>
                    <?php if ($cp['pending'] > 0): ?><span style="color:var(--brd-amber);"><?= (int)$cp['pending'] ?> Pending</span><?php endif; ?>
                </div>
                <div class="brd-prog-bar-track" style="margin-top:8px;height:6px;">
                    <div class="brd-prog-bar-fill" style="width:<?= $cpPassPct ?>%;background:<?= $cp['failed'] > 0 ? '#DC2626' : '#16A34A' ?>;"></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </article>
</section>
<?php if ($retTotalItems > 0): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var retCanvas = document.getElementById('brdRetentionMonitorChart');
    if (retCanvas && typeof Chart !== 'undefined') {
        var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : { text: '#0F172A', borderColor: '#FFFFFF' };
        var retCounts = [<?= (int)$verifMetrics['content_retained'] ?>, <?= (int)$verifMetrics['content_removed'] ?>, <?= (int)$verifMetrics['content_unavailable'] ?>, <?= (int)$verifMetrics['content_pending_items'] ?>];
        var retTotal = retCounts.reduce(function (a, b) { return a + Number(b || 0); }, 0);
        new Chart(retCanvas, {
            type: 'doughnut',
            data: {
                labels: ['Retained', 'Removed', 'Unavailable', 'Pending'],
                datasets: [{
                    data: retCounts,
                    backgroundColor: ['#16A34A', '#DC2626', '#F97316', '#3B82F6'],
                    borderWidth: 3,
                    borderRadius: 6,
                    hoverOffset: 7,
                    borderColor: pal.borderColor || '#FFFFFF'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        padding: 10,
                        cornerRadius: 10,
                        callbacks: {
                            label: function (ctx) {
                                var v = Number(ctx.parsed || 0);
                                var pct = retTotal > 0 ? ((v / retTotal) * 100).toFixed(1) : '0.0';
                                return ' ' + ctx.label + ': ' + v + ' submission(s) (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });
    }
});
</script>
<?php endif; ?>

<!-- Subsection 1: Content Review & Deliverables -->
<section id="brd-section-deliverables" style="margin-bottom:24px;">
    <div id="brd-section-content-review" style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px;flex-wrap:wrap;">
        <h2 class="brd-card-title" style="margin:0;">Content Review &amp; Submitted Deliverables</h2>
        <span class="brd-badge approved"><?= count($delivs) ?> Submitted Deliverables</span>
    </div>

    <?php if (empty($delivs)): ?>
    <div class="brd-card" style="text-align:center;padding:34px;">
        <h3 style="margin:0 0 6px;color:var(--brd-navy);">No Deliverables Submitted Yet</h3>
        <p style="margin:0;color:var(--brd-muted);font-size:0.85rem;">When assigned creators publish sponsored content and submit live HTTPS URLs, they will appear here for Content Review.</p>
    </div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:14px;">
        <?php foreach ($delivs as $dl):
            $sysSt = strtoupper((string)($dl['status'] ?? 'PENDING'));
            $linkSt = strtoupper((string)($dl['link_status'] ?? 'PENDING'));
            $sysCls = strtolower(str_replace('_', '-', $sysSt));
            $brSt = strtoupper((string)($dl['brand_review_status'] ?? 'PENDING'));
            $brCls = strtolower(str_replace('_', '-', $brSt));
            $campSt = strtoupper((string)($dl['campaign_status'] ?? 'VERIFYING'));
            $logs = $dl['verification_logs'] ?? [];
            $revHist = $dl['revision_history_list'] ?? [];
            $linkBlocked = ($sysSt === 'FAILED' || in_array($linkSt, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true));
            $creatorAv = crtAvatarUrl((string)($dl['creator_avatar'] ?? ''), (string)($dl['creator_name'] ?? 'Creator'), (int)($dl['creator_id'] ?? 1), $baseUrl);
            $creatorAvFallback = crtAvatarSvg((string)($dl['creator_name'] ?? 'Creator'), (int)($dl['creator_id'] ?? 1));
        ?>
        <article class="brd-card" data-brd-searchable="<?= htmlspecialchars($dl['campaign_title'] . ' ' . $dl['creator_name'] . ' ' . $dl['content_url']) ?>">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;padding-bottom:12px;border-bottom:1px solid var(--brd-border-soft);">
                <div style="display:flex;align-items:center;gap:12px;">
                    <img src="<?= htmlspecialchars($creatorAv) ?>" data-fallback="<?= htmlspecialchars($creatorAvFallback) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($dl['creator_name']) ?>" style="width:42px;height:42px;border-radius:999px;object-fit:cover;border:1px solid var(--brd-border);">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                            <h3 style="margin:0;font-size:1.0rem;font-weight:800;color:var(--brd-navy);"><?= htmlspecialchars($dl['campaign_title']) ?></h3>
                            <span class="brd-badge <?= htmlspecialchars($sysCls) ?>">System: <?= htmlspecialchars($sysSt) ?></span>
                            <span class="brd-badge <?= htmlspecialchars($brCls) ?>">Brand Review: <?= htmlspecialchars(str_replace('_', ' ', $brSt)) ?></span>
                        </div>
                        <div style="font-size:0.8rem;color:var(--brd-muted);">
                            Creator: <strong style="color:var(--brd-navy);"><?= htmlspecialchars($dl['creator_name']) ?></strong> (<?= htmlspecialchars($dl['creator_handle'] ?? '') ?>) &bull;
                            Platform: <strong><?= htmlspecialchars(ucfirst((string)($dl['platform'] ?? 'Social'))) ?></strong> &bull;
                            Submitted: <strong><?= !empty($dl['submitted_at']) ? date('M d, Y H:i', strtotime($dl['submitted_at'])) : '—' ?></strong> &bull;
                            Checks: <strong><?= (int)$dl['current_check_count'] ?> / <?= (int)$dl['required_check_count'] ?></strong>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <a href="<?= htmlspecialchars($dl['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="brd-btn-outline brd-btn-sm">Open Original &nearr;</a>
                    <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$dl['campaign_id'] ?>" class="brd-btn-navy brd-btn-sm">Campaign Contract</a>
                </div>
            </div>

            <?php
                $latestSnap = $dl['latest_captured_snapshot'] ?? null;
                $delivSnaps = $dl['snapshots'] ?? [];
                $snapsByChkMap = [];
                foreach ($delivSnaps as $dsItem) {
                    $snapsByChkMap[(int)($dsItem['check_number'] ?? 0)] = $dsItem;
                }
                $latestAttemptFail = null;
                foreach ($delivSnaps as $dsFail) {
                    if (($dsFail['capture_status'] ?? '') !== 'CAPTURED' && !empty($dsFail['failure_reason'])) {
                        $latestAttemptFail = $dsFail;
                        break;
                    }
                }
                $curCapSt = strtoupper((string)($dl['capture_status'] ?? 'PENDING'));
                $mediaUrl = $dl['uploaded_media_url'] ?? null;
                $mediaMime = strtolower((string)($dl['uploaded_media_mime'] ?? ''));
            ?>
            <div class="brd-deliv-split" style="margin-top:14px;">
                <!-- LEFT COLUMN: Submitted URL & Compact Captured Webpage Evidence -->
                <div class="brd-deliv-col">
                    <div style="padding:10px 12px;background:var(--brd-surface-soft, #F4F8FF);border:1px solid var(--brd-border);border-radius:10px;font-size:0.81rem;">
                        <div style="font-weight:700;color:var(--brd-navy);margin-bottom:3px;">Submitted Content URL</div>
                        <a href="<?= htmlspecialchars($dl['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--brd-blue);word-break:break-all;font-family:var(--font-mono);"><?= htmlspecialchars($dl['content_url']) ?></a>
                        <?php if (!empty($dl['notes']) && stripos((string)$dl['notes'], 'Creator note:') !== false): ?>
                        <div style="margin-top:6px;font-size:0.77rem;color:var(--brd-muted);"><?= htmlspecialchars((string)$dl['notes']) ?></div>
                        <?php endif; ?>
                    </div>

                    <div style="padding:12px 14px;border:1px solid var(--brd-border-soft);border-radius:10px;background:var(--brd-surface-soft, #FAFBFD);">
                        <?php
                            $dlCapMeta = ContentVerificationService::formatCaptureOutcomeBadge(
                                $curCapSt,
                                $dl['capture_outcome'] ?? ($latestAttemptFail['capture_outcome'] ?? null),
                                (string)($dl['link_status'] ?? 'PENDING'),
                                $latestSnap !== null
                            );
                        ?>
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;flex-wrap:wrap;">
                            <span style="font-size:0.82rem;font-weight:700;color:var(--brd-navy);">Captured Webpage Evidence</span>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                            <?php if (!empty($dlCapMeta['url_accessible']) && empty($dlCapMeta['screenshot_captured'])): ?>
                            <span class="brd-badge pending">URL Accessible<?= !empty($dl['link_http_code']) ? (' (HTTP ' . (int)$dl['link_http_code'] . ')') : '' ?></span>
                            <?php endif; ?>
                            <?php if ($latestSnap && !empty($latestSnap['comparison_status'])):
                                $cSt = strtoupper((string)$latestSnap['comparison_status']);
                                $cCls = match ($cSt) {
                                    'VISUALLY_MODIFIED' => 'failed',
                                    'MINOR_CHANGE' => 'pending',
                                    default => 'approved',
                                };
                            ?>
                            <span class="brd-badge approved">Screenshot Captured</span>
                            <span class="brd-badge <?= $cCls ?>">
                                <?= htmlspecialchars(str_replace('_', ' ', $cSt)) ?><?= $latestSnap['similarity_pct'] !== null ? (' • ' . number_format((float)$latestSnap['similarity_pct'], 1) . '%') : '' ?>
                            </span>
                            <?php elseif ($latestSnap): ?>
                            <span class="brd-badge approved">Screenshot Captured</span>
                            <?php elseif ($curCapSt !== 'PENDING'): ?>
                            <span class="brd-badge <?= htmlspecialchars($dlCapMeta['badge']) ?>"><?= htmlspecialchars($dlCapMeta['label']) ?></span>
                            <?php else: ?>
                            <span class="brd-badge pending">Capture Queued</span>
                            <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($latestSnap && !empty($latestSnap['image_url'])):
                            $viewTitle = $dl['campaign_title'] . ' — ' . ($latestSnap['checkpoint_label'] ?: 'Captured Webpage Evidence');
                            $viewCapturedAt = !empty($latestSnap['captured_at']) ? date('M d, Y H:i', strtotime((string)$latestSnap['captured_at'])) : 'Captured';
                            $viewRecId = (int)($latestSnap['id'] ?? 0);
                            $viewDlUrl = (string)($latestSnap['download_url'] ?? ($latestSnap['image_url'] . '&download=1'));
                        ?>
                        <div style="font-size:0.76rem;color:var(--brd-muted);margin-bottom:10px;line-height:1.45;">
                            <span><?= htmlspecialchars((string)($latestSnap['checkpoint_label'] ?: 'Snapshot')) ?></span>
                            &bull; <span><?= htmlspecialchars($viewCapturedAt) ?></span>
                            <?php if (!empty($latestSnap['http_code'])): ?>
                            &bull; <span style="font-family:monospace;">HTTP <?= (int)$latestSnap['http_code'] ?></span>
                            <?php endif; ?>
                            <?php if (!empty($latestSnap['comparison_notes'])): ?>
                            <div style="margin-top:4px;font-size:0.74rem;"><?= htmlspecialchars((string)$latestSnap['comparison_notes']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            <button type="button"
                                    class="brd-btn-navy brd-btn-sm brd-view-image-btn"
                                    onclick="brdOpenSnapshotPreview(<?= htmlspecialchars(json_encode($latestSnap['image_url']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($viewTitle), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($viewCapturedAt), ENT_QUOTES, 'UTF-8') ?>, <?= $viewRecId ?>, <?= htmlspecialchars(json_encode($viewDlUrl), ENT_QUOTES, 'UTF-8') ?>)">
                                View Image
                            </button>
                            <a href="<?= htmlspecialchars($viewDlUrl) ?>" download class="brd-btn-outline brd-btn-sm">Download</a>
                        </div>
                        <?php elseif ($latestAttemptFail || ($curCapSt !== 'PENDING' && !empty($dl['capture_reason']))): ?>
                        <div style="padding:10px 12px;border-radius:8px;background:#FEF2F2;border:1px solid #FCA5A5;color:#991B1B;font-size:0.78rem;">
                            <div>
                                <strong><?= htmlspecialchars($dlCapMeta['label']) ?>:</strong>
                                <?= htmlspecialchars((string)($latestAttemptFail['failure_reason'] ?? ($dl['capture_reason'] ?? 'Target webpage blocked automated capture or required login.'))) ?>
                            </div>
                            <div style="margin-top:6px;color:#7F1D1D;font-size:0.73rem;">
                                HTTP reachability alone is never treated as visual capture. Upload a manual fallback screenshot below or use <strong>Flag for Admin Review</strong>.
                            </div>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" enctype="multipart/form-data" style="display:flex;gap:6px;align-items:center;margin-top:8px;flex-wrap:wrap;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="upload_deliverable_screenshot">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                <input type="hidden" name="redirect_tab" value="deliverables">
                                <input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp" required class="brd-input" style="font-size:0.72rem;padding:4px 6px;width:190px;background:#fff;">
                                <button type="submit" class="brd-btn-navy brd-btn-sm">Upload Fallback Evidence</button>
                            </form>
                        </div>
                        <?php else: ?>
                        <div style="padding:10px;border-radius:8px;border:1px dashed var(--brd-border);font-size:0.77rem;color:var(--brd-muted);">
                            Automated full-page screenshot capture is queued and will appear here as soon as the worker completes.
                        </div>
                        <?php endif; ?>

                        <?php if ($mediaUrl): ?>
                        <div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--brd-border-soft);">
                            <div style="font-size:0.78rem;font-weight:700;color:var(--brd-navy);margin-bottom:6px;">Creator Uploaded Creative Media (Preserved)</div>
                            <?php if (str_starts_with($mediaMime, 'video/')): ?>
                            <video controls preload="metadata" style="width:100%;max-height:180px;border-radius:8px;background:#0F172A;border:1px solid var(--brd-border);">
                                <source src="<?= htmlspecialchars($mediaUrl) ?>" type="<?= htmlspecialchars($mediaMime) ?>">
                            </video>
                            <?php else: ?>
                            <a href="<?= htmlspecialchars($mediaUrl) ?>" target="_blank" rel="noopener noreferrer" style="display:block;border-radius:8px;overflow:hidden;border:1px solid var(--brd-border);">
                                <img src="<?= htmlspecialchars($mediaUrl) ?>" alt="Creator uploaded deliverable media" style="width:100%;max-height:160px;object-fit:cover;display:block;">
                            </a>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Brand Content Review & History + Controls on LEFT COLUMN below Evidence -->
                    <div style="padding:12px 14px;border:1px solid var(--brd-border-soft);border-radius:10px;background:var(--brd-surface, #fff);">
                        <div style="font-size:0.8rem;font-weight:700;color:var(--brd-navy);margin-bottom:6px;">Brand Content Review &amp; History</div>
                        <?php if (!empty($dl['rejection_reason']) || !empty($dl['brand_review_notes'])): ?>
                            <div style="padding:8px 10px;border-radius:8px;background:<?= $brSt === 'REJECTED' ? '#FEF2F2' : '#FAFBFD' ?>;border:1px solid <?= $brSt === 'REJECTED' ? '#FCA5A5' : 'var(--brd-border-soft)' ?>;font-size:0.78rem;margin-bottom:8px;">
                                <strong><?= $brSt === 'REJECTED' ? 'Latest Rejection Reason:' : 'Latest Brand Feedback:' ?></strong>
                                <?= htmlspecialchars((string)(!empty($dl['rejection_reason']) ? $dl['rejection_reason'] . (!empty($dl['brand_review_notes']) && $dl['brand_review_notes'] !== $dl['rejection_reason'] ? ' — ' . $dl['brand_review_notes'] : '') : $dl['brand_review_notes'])) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (empty($revHist)): ?>
                            <p style="font-size:0.77rem;color:var(--brd-muted);margin:0;">No review actions recorded yet.</p>
                        <?php else: ?>
                            <div style="display:flex;flex-direction:column;gap:5px;max-height:135px;overflow-y:auto;">
                                <?php foreach (array_reverse($revHist) as $rh): ?>
                                <div style="padding:7px 9px;border-radius:7px;background:#F8FAFC;border:1px solid var(--brd-border-soft);font-size:0.75rem;">
                                    <div style="display:flex;justify-content:space-between;font-weight:700;color:var(--brd-navy);">
                                        <span><?= htmlspecialchars(str_replace('_', ' ', (string)($rh['event'] ?? 'EVENT'))) ?></span>
                                        <span style="color:var(--brd-muted);font-family:monospace;"><?= htmlspecialchars((string)($rh['at'] ?? '')) ?></span>
                                    </div>
                                    <div style="color:#475569;margin-top:2px;"><?= htmlspecialchars((string)($rh['note'] ?? ($rh['reason'] ?? ''))) ?></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!in_array($campSt, ['SETTLED', 'CANCELLED'], true)): ?>
                        <div style="border-top:1px solid var(--brd-border-soft);margin-top:10px;padding-top:10px;display:flex;flex-direction:column;gap:8px;">
                            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                                <?php if ($brSt !== 'APPROVED' && !$linkBlocked): ?>
                                <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="brand_action" value="review_deliverable">
                                    <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                    <input type="hidden" name="decision" value="APPROVED">
                                    <input type="hidden" name="review_notes" value="Content approved by Brand Sponsor — Stage 2 milestone eligible.">
                                    <button type="submit" class="brd-btn-success brd-btn-sm">&check; Approve Work</button>
                                </form>
                                <?php elseif ($brSt === 'APPROVED'): ?>
                                <span class="brd-badge settled">&check; Content Approved &mdash; <a href="<?= $baseUrl ?>/brand.php?tab=escrow" style="color:inherit;text-decoration:underline;margin-left:4px;">Manage Escrow Release</a></span>
                                <?php else: ?>
                                <span class="brd-badge failed">Link Verification Failed &mdash; Awaiting Valid Resubmission</span>
                                <?php endif; ?>
                            </div>

                            <?php if ($brSt !== 'APPROVED'): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="review_deliverable">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                <input type="hidden" name="decision" value="REJECTED">
                                <select name="rejection_reason" required class="brd-select" style="min-width:170px;flex:1;">
                                    <option value="">Select rejection reason...</option>
                                    <option value="Broken or inaccessible link">Broken / inaccessible link</option>
                                    <option value="Missing brand mention">Missing brand mention</option>
                                    <option value="Missing required disclosure or hashtag">Missing required disclosure / hashtag</option>
                                    <option value="Incorrect product details">Incorrect product details</option>
                                    <option value="Low content quality">Low content quality</option>
                                    <option value="Other">Other</option>
                                </select>
                                <input type="text" name="review_notes" placeholder="Optional explanation..." class="brd-input" style="flex:1;min-width:140px;">
                                <button type="submit" class="brd-btn-danger brd-btn-sm" style="white-space:nowrap;">Reject Work</button>
                            </form>
                            <?php endif; ?>

                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" style="display:flex;gap:6px;align-items:center;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="review_deliverable">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                <input type="hidden" name="decision" value="REVISION_REQUESTED">
                                <input type="text" name="review_notes" required placeholder="Request minor corrections (optional alternative to reject)..." class="brd-input" style="flex:1;">
                                <button type="submit" class="brd-btn-outline brd-btn-sm" style="white-space:nowrap;">Request Corrections</button>
                            </form>

                            <?php if ($sysSt !== 'FLAGGED'): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" style="display:flex;gap:6px;align-items:center;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="flag_deliverable_admin">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                <input type="text" name="flag_reason" required minlength="5" placeholder="Escalate concern to Admin (min 5 chars)..." class="brd-input" style="flex:1;">
                                <button type="submit" class="brd-btn-gold brd-btn-sm" style="white-space:nowrap;">Flag for Admin Review</button>
                            </form>
                            <?php else: ?>
                            <span class="brd-badge failed" style="align-self:flex-start;">Flagged for Admin Review &mdash; Final Payout Paused</span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- RIGHT COLUMN: Compact Retention Checkpoints & Visual Comparison -->
                <div class="brd-deliv-col">
                    <?php
                        $schedByChk = [];
                        $extraLogs = [];
                        foreach ($logs as $vlItem) {
                            $cn = (int)($vlItem['check_number'] ?? 0);
                            if (in_array($cn, [1, 2, 3], true) && !isset($schedByChk[$cn])) {
                                $schedByChk[$cn] = $vlItem;
                            } else {
                                $extraLogs[] = $vlItem;
                            }
                        }
                        $schedSpecs = [
                            1 => 'Hour 1 – Initial',
                            2 => 'Hour 12 – Mid-window',
                            3 => 'Hour 24 – Final',
                        ];
                    ?>
                    <div style="padding:12px 14px;border:1px solid var(--brd-border-soft);border-radius:10px;background:var(--brd-surface, #fff);">
                        <div style="font-size:0.82rem;font-weight:700;color:var(--brd-navy);margin-bottom:8px;">
                            Retention Checkpoints &amp; Visual Comparison (Hour 1, Hour 12, Hour 24)
                        </div>
                        <div class="brd-deliv-retention-stack">
                            <?php foreach ($schedSpecs as $ckN => $ckLbl):
                                $vlRow = $schedByChk[$ckN] ?? null;
                                $vlStatus = strtoupper((string)($vlRow['status'] ?? 'PENDING'));
                                $vlBadgeCls = strtolower($vlStatus);
                                $vlHttp = !empty($vlRow['http_status_code']) ? ('HTTP ' . (int)$vlRow['http_status_code']) : 'Pending';
                                $vlExec = !empty($vlRow['executed_at']) ? date('M d, H:i', strtotime((string)$vlRow['executed_at'])) : 'Scheduled';
                                $chkSnap = $snapsByChkMap[$ckN] ?? null;
                                $visText = ($chkSnap && !empty($chkSnap['comparison_status']))
                                    ? (str_replace('_', ' ', (string)$chkSnap['comparison_status']) . ($chkSnap['similarity_pct'] !== null ? (' (' . number_format((float)$chkSnap['similarity_pct'], 1) . '%)') : ''))
                                    : ($chkSnap && ($chkSnap['capture_status'] ?? '') === 'CAPTURED' ? 'Screenshot Captured' : ($vlStatus === 'PENDING' ? 'Awaiting Check' : 'No Visual Capture'));
                            ?>
                            <div class="brd-deliv-ret-card">
                                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                                    <strong style="font-size:0.78rem;color:var(--brd-navy);"><?= htmlspecialchars($ckLbl) ?></strong>
                                    <span class="brd-badge <?= htmlspecialchars($vlBadgeCls) ?>"><?= htmlspecialchars($vlStatus) ?></span>
                                </div>
                                <div class="brd-deliv-ret-meta">
                                    <span>HTTP: <strong style="font-family:monospace;color:var(--brd-navy);"><?= htmlspecialchars($vlHttp) ?></strong></span>
                                    <span>Visual: <strong style="color:var(--brd-navy);"><?= htmlspecialchars($visText) ?></strong></span>
                                    <span style="text-align:right;">Time: <strong style="font-family:monospace;color:var(--brd-navy);"><?= htmlspecialchars($vlExec) ?></strong></span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!empty($extraLogs)): ?>
                        <details style="margin-top:8px;">
                            <summary style="cursor:pointer;font-size:0.75rem;font-weight:700;color:var(--brd-blue);">
                                Additional Retention Checks (<?= count($extraLogs) ?>)
                            </summary>
                            <div class="brd-deliv-retention-stack" style="margin-top:6px;">
                                <?php foreach ($extraLogs as $exVl):
                                    $exN = (int)($exVl['check_number'] ?? 0);
                                    $exLbl = $exN === 99 ? 'Manual Fallback Check' : ($exN > 0 ? "Additional Check #{$exN}" : 'Extra Probe');
                                    $exSt = strtoupper((string)($exVl['status'] ?? 'PENDING'));
                                    $exHttp = !empty($exVl['http_status_code']) ? ('HTTP ' . (int)$exVl['http_status_code']) : '—';
                                    $exExec = !empty($exVl['executed_at']) ? date('M d, H:i', strtotime((string)$exVl['executed_at'])) : 'Scheduled';
                                    $exSnap = $snapsByChkMap[$exN] ?? null;
                                    $exVis = ($exSnap && !empty($exSnap['comparison_status']))
                                        ? str_replace('_', ' ', (string)$exSnap['comparison_status'])
                                        : ($exSnap && ($exSnap['capture_status'] ?? '') === 'CAPTURED' ? 'Screenshot Captured' : 'No Visual Capture');
                                ?>
                                <div class="brd-deliv-ret-card">
                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                                        <strong style="font-size:0.76rem;color:var(--brd-navy);"><?= htmlspecialchars($exLbl) ?></strong>
                                        <span class="brd-badge <?= htmlspecialchars(strtolower($exSt)) ?>"><?= htmlspecialchars($exSt) ?></span>
                                    </div>
                                    <div class="brd-deliv-ret-meta">
                                        <span>HTTP: <strong style="font-family:monospace;color:var(--brd-navy);"><?= htmlspecialchars($exHttp) ?></strong></span>
                                        <span>Visual: <strong style="color:var(--brd-navy);"><?= htmlspecialchars($exVis) ?></strong></span>
                                        <span style="text-align:right;">Time: <strong style="font-family:monospace;color:var(--brd-navy);"><?= htmlspecialchars($exExec) ?></strong></span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php endif; ?>

                        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px;padding-top:10px;border-top:1px solid var(--brd-border-soft);">
                            <a href="#brd-section-snapshots" class="brd-btn-outline brd-btn-sm">View Snapshots &rarr;</a>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-deliverables" style="margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="run_auto_verify_capture">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$dl['id'] ?>">
                                <button type="submit" class="brd-btn-navy brd-btn-sm">Run Check</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- Subsection 2: Automatic Link Verification -->
<section id="brd-section-link-verification" class="brd-card" style="margin-bottom:24px;">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Link Verification</h2>
            <p class="brd-card-sub">Automated HTTPS format validation, platform identification, SSRF safety guard, redirect tracking, and public reachability status</p>
        </div>
        <span class="brd-badge approved"><?= count($linkVerifs) ?> Submitted Links</span>
    </div>
    <?php if (empty($linkVerifs)): ?>
    <div style="padding:24px;text-align:center;color:var(--brd-muted);font-size:0.84rem;background:#FAFBFD;border-radius:10px;border:1px dashed var(--brd-border);">
        No submitted content links to verify yet. Automatic verification runs as soon as a creator submits a URL.
    </div>
    <?php else: ?>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Campaign &amp; Creator</th>
                    <th>Submitted Content URL</th>
                    <th>Platform</th>
                    <th>Link Status</th>
                    <th>HTTP</th>
                    <th>Last Checked</th>
                    <th>Verification Result</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($linkVerifs as $lv):
                    $lvBadge = ContentVerificationService::formatLinkStatusBadge((string)($lv['link_status'] ?? 'PENDING'));
                    $lvHistJson = htmlspecialchars(json_encode([
                        'campaign_title' => (string)$lv['campaign_title'],
                        'creator_name' => (string)$lv['creator_name'],
                        'platform' => ucfirst((string)$lv['platform']),
                        'submitted_url' => (string)$lv['content_url'],
                        'final_url' => (string)($lv['final_url'] ?: $lv['content_url']),
                        'link_status_label' => $lvBadge['label'],
                        'http_code' => $lv['link_http_code'] ? (int)$lv['link_http_code'] : null,
                        'ip_resolved' => (string)($lv['ip_resolved'] ?? '—'),
                        'latency_ms' => !empty($lv['latency_ms']) ? (int)$lv['latency_ms'] : null,
                        'capture_status' => (string)($lv['capture_status'] ?? 'PENDING'),
                        'capture_reason' => (string)($lv['capture_reason'] ?? ''),
                        'history' => array_map(function ($h) {
                            $b = ContentVerificationService::formatLinkStatusBadge((string)($h['link_status'] ?? 'PENDING'));
                            return [
                                'checked_at' => !empty($h['checked_at']) ? date('M d, Y H:i:s', strtotime((string)$h['checked_at'])) : '—',
                                'source' => (string)($h['verification_source'] ?? 'SYSTEM_PROBE'),
                                'status_label' => $b['label'],
                                'badge' => $b['badge'],
                                'http_code' => !empty($h['http_status_code']) ? (int)$h['http_status_code'] : null,
                                'latency_ms' => !empty($h['latency_ms']) ? (int)$h['latency_ms'] : null,
                                'summary' => (string)($h['summary'] ?? ''),
                            ];
                        }, $lv['link_history'] ?? []),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($lv['campaign_title'] . ' ' . $lv['creator_name'] . ' ' . $lv['content_url'] . ' ' . $lvBadge['label']) ?>">
                    <td>
                        <div style="font-weight:800;color:var(--brd-navy);">
                            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$lv['campaign_id'] ?>" style="color:inherit;text-decoration:none;"><?= htmlspecialchars($lv['campaign_title']) ?></a>
                        </div>
                        <div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($lv['creator_name']) ?></div>
                    </td>
                    <td style="max-width:210px;font-size:0.76rem;word-break:break-all;">
                        <a href="<?= htmlspecialchars($lv['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--brd-blue);"><?= htmlspecialchars($lv['content_url']) ?></a>
                    </td>
                    <td><span class="brd-badge muted"><?= htmlspecialchars(ucfirst((string)$lv['platform'])) ?></span></td>
                    <td><span class="brd-badge <?= htmlspecialchars($lvBadge['badge']) ?>"><?= htmlspecialchars($lvBadge['label']) ?></span></td>
                    <td style="font-family:monospace;font-weight:700;"><?= !empty($lv['link_http_code']) ? ('HTTP ' . (int)$lv['link_http_code']) : '—' ?></td>
                    <td style="font-family:monospace;font-size:0.76rem;color:var(--brd-muted);"><?= !empty($lv['link_last_checked_at']) ? date('M d, Y H:i', strtotime((string)$lv['link_last_checked_at'])) : 'Pending' ?></td>
                    <td style="font-size:0.76rem;color:#334155;max-width:220px;"><?= htmlspecialchars((string)($lv['link_verification_summary'] ?: 'Pending initial accessibility probe.')) ?></td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdOpenLinkDetails(<?= $lvHistJson ?>)">View Details</button>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-link-verification" style="display:inline;margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="run_auto_verify_capture">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$lv['deliverable_id'] ?>">
                                <button type="submit" class="brd-btn-navy brd-btn-sm">Re-Verify &amp; Capture</button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Subsection 3: Content Snapshots (Automated Playwright + History + Secondary Fallback) -->
<section id="brd-section-snapshots" class="brd-card" style="margin-bottom:24px;">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Content Snapshots</h2>
            <p class="brd-card-sub">Automated headless Playwright screenshots of public creator pages, honest capture availability, and full capture history</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <span class="brd-badge approved"><?= max((int)$snapSummary['total_snapshots'], (int)$autoSnapSummary['total_captured']) ?> Captured Snapshot(s)</span>
            <?php if ((int)$autoSnapSummary['capture_unavailable'] > 0): ?>
            <span class="brd-badge warning"><?= (int)$autoSnapSummary['capture_unavailable'] ?> Capture Unavailable</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if (empty($snapItems) && empty($autoSnapData['items'])): ?>
    <div style="padding:26px;text-align:center;color:var(--brd-muted);font-size:0.85rem;background:#FAFBFD;border-radius:10px;border:1px dashed var(--brd-border);">
        No deliverables or verification snapshots have been recorded yet.
    </div>
    <?php else: ?>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Campaign &amp; Creator</th>
                    <th>Platform &amp; Original URL</th>
                    <th>Screenshot Preview</th>
                    <th>Capture Date &amp; Time</th>
                    <th>Capture Status</th>
                    <th>Record ID</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($snapItems as $sn):
                    $did = (int)$sn['deliverable_id'];
                    $autoItem = $autoSnapByDeliv[$did] ?? null;
                    $autoLatestCap = $autoItem['latest_snapshot'] ?? null;
                    $autoLatestAtt = $autoItem['latest_attempt'] ?? null;
                    $latestSnap = $autoLatestCap ?: ($sn['latest_snapshot'] ?? null);

                    // Merge unique capture history entries cleanly (Playwright content_snapshots + legacy probes)
                    $mergedHist = !empty($autoItem['capture_history']) ? $autoItem['capture_history'] : ($sn['capture_history'] ?? []);
                    $histCount = count($mergedHist);
                    $capStatRaw = $autoItem ? strtoupper((string)$autoItem['capture_status']) : ($latestSnap ? 'CAPTURED' : 'PENDING');
                    $capOutcomeRaw = $autoItem ? strtoupper((string)($autoItem['capture_outcome'] ?? '')) : ($latestSnap ? 'CAPTURED' : '');
                    $capStateMeta = ContentVerificationService::formatCaptureOutcomeBadge(
                        $capStatRaw,
                        $capOutcomeRaw,
                        (string)($autoItem['link_status'] ?? ($sn['link_status'] ?? 'PENDING')),
                        ($latestSnap !== null && !empty($latestSnap['image_url']))
                    );
                    $capStatLabel = $capStateMeta['label'];
                    $capBadgeCls = ($capStateMeta['screenshot_captured']) ? 'settled' : ($capStateMeta['key'] === 'FAILED' ? 'rejected' : 'warning');
                    $capReason = trim((string)($autoItem['capture_reason'] ?? ($autoLatestAtt['failure_reason'] ?? '')));

                    $histPayload = htmlspecialchars(json_encode([
                        'campaign_title' => $sn['campaign_title'],
                        'creator_name' => $sn['creator_name'],
                        'creator_handle' => $sn['creator_handle'],
                        'platform' => ucfirst($sn['platform']),
                        'content_url' => $sn['content_url'],
                        'history' => $mergedHist,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($sn['campaign_title'] . ' ' . $sn['creator_name'] . ' ' . $sn['content_url'] . ' ' . $capStatLabel) ?>">
                    <td>
                        <div style="font-weight:800;color:var(--brd-navy);">
                            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$sn['campaign_id'] ?>" style="color:inherit;text-decoration:none;"><?= htmlspecialchars($sn['campaign_title']) ?></a>
                        </div>
                        <div style="font-size:0.75rem;color:var(--brd-muted);margin-top:2px;">
                            <?= htmlspecialchars($sn['creator_name']) ?> <span style="font-family:monospace;"><?= htmlspecialchars($sn['creator_handle'] ?: '@creator') ?></span>
                        </div>
                    </td>
                    <td>
                        <div><span class="brd-badge muted"><?= htmlspecialchars(ucfirst($sn['platform'])) ?></span></div>
                        <div style="font-size:0.74rem;margin-top:4px;max-width:210px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <a href="<?= htmlspecialchars($sn['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--brd-blue);"><?= htmlspecialchars($sn['content_url']) ?></a>
                        </div>
                    </td>
                    <td>
                        <?php if ($latestSnap && !empty($latestSnap['image_url'])): ?>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <img src="<?= htmlspecialchars($latestSnap['image_url']) ?>" alt="Snapshot Evidence" style="width:82px;height:50px;object-fit:cover;border-radius:6px;border:1px solid var(--brd-border);cursor:pointer;" onclick="brdOpenSnapshotPreview(<?= htmlspecialchars(json_encode($latestSnap['image_url']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($sn['campaign_title'] . ' — ' . ($latestSnap['stage'] ?? 'Snapshot')), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($latestSnap['captured_at_formatted']), ENT_QUOTES, 'UTF-8') ?>, <?= (int)$latestSnap['record_id'] ?>, <?= htmlspecialchars(json_encode($latestSnap['download_url'] ?? ($latestSnap['image_url'] . '&download=1')), ENT_QUOTES, 'UTF-8') ?>)">
                            <div style="font-size:0.71rem;color:var(--brd-muted);">
                                <div><?= htmlspecialchars($latestSnap['stage'] ?? 'Auto Capture') ?></div>
                                <?php if (!empty($latestSnap['capture_source'])): ?>
                                <div style="font-family:monospace;font-size:0.67rem;"><?= htmlspecialchars($latestSnap['capture_source']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php else: ?>
                        <div style="font-size:0.76rem;color:#B45309;font-weight:600;"><?= htmlspecialchars($capStatLabel) ?></div>
                        <?php if ($capReason !== ''): ?>
                        <div style="font-size:0.71rem;color:var(--brd-muted);max-width:210px;margin-top:2px;"><?= htmlspecialchars($capReason) ?></div>
                        <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:0.79rem;font-family:monospace;">
                        <?= $latestSnap ? htmlspecialchars($latestSnap['captured_at_formatted']) : ($autoLatestAtt ? htmlspecialchars($autoLatestAtt['captured_at_formatted']) : '—') ?>
                    </td>
                    <td>
                        <span class="brd-badge <?= htmlspecialchars($capBadgeCls) ?>"><?= htmlspecialchars($capStatLabel) ?></span>
                        <?php if (!empty($capStateMeta['url_accessible']) && empty($capStateMeta['screenshot_captured'])): ?>
                        <div style="margin-top:4px;"><span class="brd-badge pending" style="font-size:0.68rem;">URL Accessible (No Visual Capture)</span></div>
                        <?php endif; ?>
                        <?php if ($latestSnap && $capReason !== '' && $capStatRaw !== 'CAPTURED'): ?>
                        <div style="font-size:0.69rem;color:var(--brd-muted);margin-top:3px;"><?= htmlspecialchars($capReason) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="font-family:monospace;font-size:0.79rem;">
                        <?= $latestSnap ? ('#' . (int)$latestSnap['record_id']) : ($autoLatestAtt ? ('#' . (int)$autoLatestAtt['record_id']) : '—') ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                            <?php if ($latestSnap && !empty($latestSnap['image_url'])): ?>
                            <button type="button" class="brd-btn-navy brd-btn-sm" onclick="brdOpenSnapshotPreview(<?= htmlspecialchars(json_encode($latestSnap['image_url']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($sn['campaign_title'] . ' — ' . ($latestSnap['stage'] ?? 'Snapshot')), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($latestSnap['captured_at_formatted']), ENT_QUOTES, 'UTF-8') ?>, <?= (int)$latestSnap['record_id'] ?>, <?= htmlspecialchars(json_encode($latestSnap['download_url'] ?? ($latestSnap['image_url'] . '&download=1')), ENT_QUOTES, 'UTF-8') ?>)">View Snapshot</button>
                            <a href="<?= htmlspecialchars($latestSnap['download_url'] ?? ($latestSnap['image_url'] . '&download=1')) ?>" class="brd-btn-outline brd-btn-sm">Download Evidence</a>
                            <?php endif; ?>
                            <?php if ($histCount > 0): ?>
                            <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdOpenSnapshotHistory(<?= $histPayload ?>)">History (<?= $histCount ?>)</button>
                            <?php endif; ?>
                            <?php if (!$latestSnap || $capStatRaw === 'CAPTURE_UNAVAILABLE'): ?>
                            <details style="display:inline-block;">
                                <summary class="brd-btn-outline brd-btn-sm" style="cursor:pointer;list-style:none;">Fallback Upload</summary>
                                <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-snapshots" enctype="multipart/form-data" style="display:flex;gap:4px;align-items:center;margin-top:6px;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="brand_action" value="upload_deliverable_screenshot">
                                    <input type="hidden" name="deliverable_id" value="<?= $did ?>">
                                    <input type="hidden" name="redirect_tab" value="deliverables">
                                    <input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp" required class="brd-input" style="font-size:0.72rem;padding:4px 6px;width:160px;">
                                    <button type="submit" class="brd-btn-navy brd-btn-sm">Upload</button>
                                </form>
                            </details>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Subsection 3: Retention Checks -->
<section id="brd-section-retention" class="brd-card">
    <div class="brd-card-header">
        <div style="display:flex;align-items:center;gap:10px;">
            <span class="ct-header-doodle-badge" aria-hidden="true" style="padding:6px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                    <circle cx="12" cy="12" r="9" stroke="#061A38" stroke-width="1.7" fill="#FFFBEB"/>
                    <path d="M12 7v5l3.5 2" stroke="#F2B705" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </span>
            <div>
                <h2 class="brd-card-title">Retention Checks</h2>
                <p class="brd-card-sub">Live &amp; historical online availability tracking across submitted deliverables</p>
            </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <span class="brd-badge settled">Retained: <?= (int)$retSummary['retained'] ?></span>
            <span class="brd-badge rejected">Removed: <?= (int)$retSummary['removed'] ?></span>
            <span class="brd-badge warning">Unavailable: <?= (int)$retSummary['unavailable'] ?></span>
            <span class="brd-badge pending">Pending Checks: <?= (int)$retSummary['pending_checks'] ?></span>
        </div>
    </div>

    <?php if (empty($retItems)): ?>
    <div style="padding:26px;text-align:center;color:var(--brd-muted);font-size:0.85rem;background:#FAFBFD;border-radius:10px;border:1px dashed var(--brd-border);">
        No submitted deliverables to monitor for retention yet.
    </div>
    <?php else: ?>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Campaign &amp; Creator</th>
                    <th>Platform &amp; Content URL</th>
                    <th>Initial Check Date</th>
                    <th>Latest Check Date</th>
                    <th>Availability Status</th>
                    <th>Checks Performed</th>
                    <th>History &amp; Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($retItems as $rt):
                    $rtHistJson = htmlspecialchars(json_encode([
                        'campaign_title' => $rt['campaign_title'],
                        'creator_name' => $rt['creator_name'],
                        'platform' => ucfirst($rt['platform']),
                        'content_url' => $rt['content_url'],
                        'availability_label' => $rt['availability_label'],
                        'change_summary' => $rt['change_summary'],
                        'history' => $rt['history'],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($rt['campaign_title'] . ' ' . $rt['creator_name'] . ' ' . $rt['availability_label']) ?>">
                    <td>
                        <div style="font-weight:800;color:var(--brd-navy);">
                            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$rt['campaign_id'] ?>" style="color:inherit;text-decoration:none;"><?= htmlspecialchars($rt['campaign_title']) ?></a>
                        </div>
                        <div style="font-size:0.75rem;color:var(--brd-muted);margin-top:2px;">
                            <?= htmlspecialchars($rt['creator_name']) ?> <span style="font-family:monospace;"><?= htmlspecialchars($rt['creator_handle'] ?: '@creator') ?></span>
                        </div>
                    </td>
                    <td>
                        <div><span class="brd-badge muted"><?= htmlspecialchars(ucfirst($rt['platform'])) ?></span></div>
                        <div style="font-size:0.74rem;margin-top:4px;max-width:210px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <a href="<?= htmlspecialchars($rt['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--brd-blue);"><?= htmlspecialchars($rt['content_url']) ?></a>
                        </div>
                    </td>
                    <td style="font-size:0.78rem;font-family:monospace;"><?= htmlspecialchars($rt['initial_snapshot_at']) ?></td>
                    <td style="font-size:0.78rem;font-family:monospace;"><?= htmlspecialchars($rt['latest_check_at']) ?></td>
                    <td>
                        <span class="brd-badge <?= htmlspecialchars($rt['badge_class']) ?>"><?= htmlspecialchars($rt['availability_label']) ?></span>
                        <div style="font-size:0.71rem;color:var(--brd-muted);margin-top:3px;"><?= htmlspecialchars($rt['change_summary']) ?></div>
                    </td>
                    <td style="font-family:monospace;font-weight:700;">
                        <?= (int)$rt['checks_performed'] ?> performed
                        <?php if ((int)$rt['pending_checks_count'] > 0): ?>
                        <div style="font-size:0.7rem;color:var(--brd-amber);font-weight:600;"><?= (int)$rt['pending_checks_count'] ?> pending</div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdOpenRetentionHistory(<?= $rtHistJson ?>)">History (<?= count($rt['history']) ?>)</button>
                            <?php if (!empty($rt['can_run_check'])): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables" style="display:inline;margin:0;" data-brd-confirm="Run a live server-side HTTP retention check on this deliverable now?" data-brd-confirm-title="Run Retention Check">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="run_retention_check">
                                <input type="hidden" name="deliverable_id" value="<?= (int)$rt['deliverable_id'] ?>">
                                <input type="hidden" name="redirect_tab" value="deliverables">
                                <button type="submit" class="brd-btn-navy brd-btn-sm">Run Check</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Subsection 5: Live SSRF & Verification Tester (Brand & Admin Verification Center) -->
<section id="brd-section-ssrf-tester" class="brd-card" style="margin-top:24px;border-left:4px solid var(--brd-navy);">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Live SSRF &amp; Verification Tester</h2>
            <p class="brd-card-sub">Inspect any submitted or external social media URL for SSRF compliance, DNS IP resolution, HTTP reachability, and latency before approving escrow release</p>
        </div>
        <span class="brd-badge approved">Verification Engine Online</span>
    </div>

    <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-ssrf-tester" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="brand_action" value="run_ssrf_probe">
        <input type="hidden" name="redirect_tab" value="deliverables">
        <input type="url" name="test_url" required
               value="<?= htmlspecialchars((string)($ssrfProbeResult['url'] ?? ($delivs[0]['content_url'] ?? 'https://www.youtube.com/watch?v=aqWaHVynmcQ'))) ?>"
               placeholder="https://www.youtube.com/watch?v=..."
               class="brd-input" style="flex:1;min-width:260px;font-family:monospace;font-size:0.84rem;">
        <button type="submit" class="brd-btn-gold">Run Verification Probe &rarr;</button>
    </form>

    <div style="font-size:0.75rem;color:var(--brd-muted);display:flex;gap:12px;flex-wrap:wrap;">
        <span><strong>Approved Hosts:</strong> YouTube, Instagram, TikTok, Facebook, X, LinkedIn</span>
        <span>&bull;</span>
        <span><strong>SSRF Guard:</strong> Private IP &amp; Loopback Blocking Active</span>
    </div>

    <?php if (!empty($ssrfProbeResult)):
        $prSt = strtoupper((string)$ssrfProbeResult['link_status']);
        $prOk = in_array($prSt, ['VERIFIED', 'INACCESSIBLE'], true);
        $prBadge = $prSt === 'VERIFIED' ? 'settled' : ($prSt === 'INACCESSIBLE' ? 'warning' : 'rejected');
    ?>
    <div style="margin-top:14px;padding:14px 16px;border-radius:10px;background:<?= $prSt === 'VERIFIED' ? '#F0FDF4' : ($prSt === 'INACCESSIBLE' ? '#FFFBEB' : '#FEF2F2') ?>;border:1px solid <?= $prSt === 'VERIFIED' ? '#BBF7D0' : ($prSt === 'INACCESSIBLE' ? '#FDE68A' : '#FECACA') ?>;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <span class="brd-badge <?= $prBadge ?>"><?= htmlspecialchars($prSt) ?></span>
                <strong style="font-size:0.86rem;color:var(--brd-navy);">HTTP <?= (int)$ssrfProbeResult['http_status_code'] ?></strong>
                <span style="font-size:0.76rem;color:var(--brd-muted);">Platform: <strong><?= htmlspecialchars(ucfirst((string)$ssrfProbeResult['platform'])) ?></strong></span>
            </div>
            <div style="font-family:monospace;font-size:0.76rem;color:#334155;">
                Resolved IP: <strong><?= htmlspecialchars((string)($ssrfProbeResult['ip_resolved'] ?: 'Blocked / N/A')) ?></strong> &bull;
                Latency: <strong><?= (int)$ssrfProbeResult['latency_ms'] ?>ms</strong>
            </div>
        </div>
        <div style="font-size:0.82rem;color:#0F172A;"><?= htmlspecialchars((string)$ssrfProbeResult['summary']) ?></div>
    </div>
    <?php endif; ?>
</section>

<!-- Subsection 6: Modern Verification Activity & History Dashboard -->
<section id="brd-section-history" class="brd-card brd-vh-section" style="margin-top:24px;">
    <div class="brd-vh-header">
        <div class="brd-vh-header-copy">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <h2 class="brd-card-title" style="margin:0;">Verification History</h2>
                <span class="brd-badge muted" id="brdVhResultCount">Showing <?= count($brandVerifHist) ?> of <?= $vhTotals['total'] ?> records</span>
            </div>
            <p class="brd-card-sub" style="margin-top:4px;">Live audit trail of URL probes, HTTP responses, resolved IPs, and Hour 1 / 12 / 24 &amp; retention checks.</p>
        </div>

        <div class="brd-vh-header-right">
            <!-- Subtle Security Line Doodles (Shield+Check, Link, Retention Clock) -->
            <div class="brd-vh-doodle-strip" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 28 28" fill="none">
                    <path d="M14 3.5L22.5 6.8V13.4C22.5 18.6 18.8 22.8 14 24.5C9.2 22.8 5.5 18.6 5.5 13.4V6.8L14 3.5Z" stroke="#061A38" stroke-width="1.7" fill="#EFF6FF"/>
                    <path d="M10.4 13.8L13 16.4L18 11.2" stroke="#F2B705" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
                    <path d="M10 13a4.5 4.5 0 0 0 6.5.4l2.5-2.5a4.5 4.5 0 0 0-6.4-6.4L11 6" stroke="#2563EB" stroke-width="1.7" stroke-linecap="round"/>
                    <path d="M14 11a4.5 4.5 0 0 0-6.5-.4L5 13.1a4.5 4.5 0 0 0 6.4 6.4L13 18" stroke="#061A38" stroke-width="1.7" stroke-linecap="round"/>
                </svg>
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
                    <circle cx="12" cy="12" r="8.5" stroke="#061A38" stroke-width="1.7" fill="#FFFBEB"/>
                    <path d="M12 7.5V12L15 14" stroke="#F2B705" stroke-width="1.9" stroke-linecap="round"/>
                </svg>
            </div>

            <div class="brd-view-toggle" data-brd-view-switch="verif_history" role="group" aria-label="Verification History View Mode">
                <button type="button" class="brd-view-btn active" data-brd-view="card">Card View</button>
                <button type="button" class="brd-view-btn" data-brd-view="table">Table View</button>
            </div>
        </div>
    </div>

    <!-- Compact Verification Summary Cards (Real MySQL Aggregates) -->
    <div class="brd-vh-summary-grid">
        <div class="brd-vh-kpi kpi-total">
            <div class="brd-vh-kpi-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                </svg>
            </div>
            <div>
                <div class="brd-vh-kpi-val"><?= $vhTotals['total'] ?></div>
                <div class="brd-vh-kpi-lbl">Total Verification Logs</div>
            </div>
        </div>
        <div class="brd-vh-kpi kpi-verified">
            <div class="brd-vh-kpi-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <circle cx="12" cy="12" r="9"/><path d="m9 12 2 2 4-4"/>
                </svg>
            </div>
            <div>
                <div class="brd-vh-kpi-val"><?= $vhTotals['verified'] ?></div>
                <div class="brd-vh-kpi-lbl">Verified</div>
            </div>
        </div>
        <div class="brd-vh-kpi kpi-failed">
            <div class="brd-vh-kpi-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>
                </svg>
            </div>
            <div>
                <div class="brd-vh-kpi-val"><?= $vhTotals['failed'] ?></div>
                <div class="brd-vh-kpi-lbl">Failed / Inconclusive</div>
            </div>
        </div>
        <div class="brd-vh-kpi kpi-pending">
            <div class="brd-vh-kpi-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
                </svg>
            </div>
            <div>
                <div class="brd-vh-kpi-val"><?= $vhTotals['pending'] ?></div>
                <div class="brd-vh-kpi-lbl">Pending</div>
            </div>
        </div>
    </div>

    <!-- Horizontal Verification Activity & Checkpoint Visualization -->
    <?php
        $vhTotSafe = max(1, (int)$vhTotals['total']);
        $vhVerPct = (int)$vhTotals['total'] > 0 ? round(((int)$vhTotals['verified'] / $vhTotSafe) * 100, 1) : 0;
        $vhFailPct = (int)$vhTotals['total'] > 0 ? round(((int)$vhTotals['failed'] / $vhTotSafe) * 100, 1) : 0;
        $vhPendPct = (int)$vhTotals['total'] > 0 ? round(((int)$vhTotals['pending'] / $vhTotSafe) * 100, 1) : 0;
    ?>
    <div class="brd-vh-activity-viz" aria-label="Verification Activity Timeline Summary">
        <div class="brd-vh-activity-top">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:0.78rem;font-weight:700;color:var(--brd-navy);">
                <span>🛡️ Verification Activity Overview:</span>
                <span class="ct-emoji-pill green">✅ <?= (int)$vhTotals['verified'] ?> Verified (<?= $vhVerPct ?>%)</span>
                <span class="ct-emoji-pill">🔗 <?= count($linkVerifs) ?> Links</span>
                <span class="ct-emoji-pill">📷 <?= max((int)$snapSummary['total_snapshots'], (int)$autoSnapSummary['total_captured']) ?> Snapshots</span>
                <span class="ct-emoji-pill gold">⏱️ <?= (int)$vhTotals['pending'] ?> Pending</span>
            </div>
            <?php if ((int)$vhTotals['failed'] > 0): ?>
            <span class="brd-badge rejected"><?= (int)$vhTotals['failed'] ?> Failed / Inconclusive (<?= $vhFailPct ?>%)</span>
            <?php endif; ?>
        </div>
        <div class="brd-vh-activity-track" role="img" aria-label="Verification pass, fail, pending distribution">
            <?php if ((int)$vhTotals['total'] > 0): ?>
            <div class="brd-vh-activity-seg" style="width:<?= $vhVerPct ?>%;background:#16A34A;" title="Verified: <?= (int)$vhTotals['verified'] ?>"></div>
            <div class="brd-vh-activity-seg" style="width:<?= $vhFailPct ?>%;background:#DC2626;" title="Failed: <?= (int)$vhTotals['failed'] ?>"></div>
            <div class="brd-vh-activity-seg" style="width:<?= $vhPendPct ?>%;background:#F59E0B;" title="Pending: <?= (int)$vhTotals['pending'] ?>"></div>
            <?php endif; ?>
        </div>
        <div class="brd-vh-cp-bars">
            <?php foreach ($cpStats as $cpB):
                $cpBarW = (int)$vhTotals['total'] > 0 ? round(($cpB['total'] / $vhTotSafe) * 100, 1) : 0;
            ?>
            <div class="brd-vh-cp-item">
                <div class="brd-vh-cp-row">
                    <span>⏱️ <?= htmlspecialchars($cpB['label']) ?></span>
                    <span><?= (int)$cpB['total'] ?> logs</span>
                </div>
                <div class="brd-vh-cp-mini-track">
                    <div class="brd-vh-cp-mini-fill" style="width:<?= $cpBarW ?>%;"></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Search & Multi-Faceted Filters -->
    <div class="brd-vh-filter-bar">
        <div class="brd-vh-search-wrap">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input type="search" id="brdVhSearchInput" class="brd-input" placeholder="Search campaign or creator name..." autocomplete="off">
        </div>
        <select id="brdVhStatusFilter" class="brd-select" aria-label="Filter Verification Status">
            <option value="all">All Statuses</option>
            <option value="verified">Verified</option>
            <option value="failed">Failed</option>
            <option value="pending">Pending</option>
        </select>
        <select id="brdVhCheckpointFilter" class="brd-select" aria-label="Filter Verification Checkpoint">
            <option value="all">All Checkpoints</option>
            <option value="hour_1">Hour 1</option>
            <option value="hour_12">Hour 12</option>
            <option value="hour_24">Hour 24</option>
            <option value="retention">Retention</option>
        </select>
        <input type="date" id="brdVhDateFilter" class="brd-input brd-vh-date-input" aria-label="Filter Verification Date">
        <button type="button" class="brd-btn-outline brd-btn-sm" id="brdVhResetFilters">Reset Filters</button>
    </div>

    <?php if (empty($brandVerifHist)): ?>
    <div class="brd-vh-empty-state">
        <svg width="68" height="68" viewBox="0 0 72 72" fill="none" aria-hidden="true">
            <circle cx="36" cy="36" r="30" fill="#EFF6FF" stroke="#BFDBFE" stroke-width="1.5" stroke-dasharray="4 4"/>
            <path d="M36 16L50 21.5V33C50 42 43.8 49.5 36 52.5C28.2 49.5 22 42 22 33V21.5L36 16Z" fill="#FFFFFF" stroke="#061A38" stroke-width="2"/>
            <path d="M30.5 34.5L34.2 38.2L42 30.2" stroke="#F2B705" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <h3>No Verification Activity Yet</h3>
        <p>Automated link checks, HTTP responses, and Hour 1 / 12 / 24 retention logs will appear here once creators submit campaign deliverables.</p>
    </div>
    <?php else: ?>
    <!-- Card View (Default) -->
    <div class="brd-vh-cards-grid" id="brdVhCardsGrid" data-brd-view-pane="verif_history:card">
        <?php foreach ($brandVerifHist as $bvh):
            $vhId = (int)($bvh['id'] ?? 0);
            $chkN = (int)($bvh['check_number'] ?? 1);
            $chkStage = $chkN === 1 ? 'Hour 1' : ($chkN === 2 ? 'Hour 12' : ($chkN === 3 ? 'Hour 24' : ($chkN === 99 ? 'Retention Fallback' : 'Retention')));
            $chkKey = $chkN === 1 ? 'hour_1' : ($chkN === 2 ? 'hour_12' : ($chkN === 3 ? 'hour_24' : 'retention'));
            $bvStRaw = strtoupper((string)($bvh['status'] ?? 'PENDING'));
            $bvFilterKey = $bvStRaw === 'VERIFIED' ? 'verified' : (in_array($bvStRaw, ['FAILED', 'INCONCLUSIVE'], true) ? 'failed' : 'pending');
            $bvLabel = $bvStRaw === 'VERIFIED' ? 'Verified' : ($bvStRaw === 'FAILED' ? 'Failed' : ($bvStRaw === 'INCONCLUSIVE' ? 'Inconclusive' : 'Pending'));
            $bvCls = $bvStRaw === 'VERIFIED' ? 'settled' : ($bvStRaw === 'FAILED' ? 'rejected' : ($bvStRaw === 'INCONCLUSIVE' ? 'warning' : 'pending'));
            $rawTs = (string)(!empty($bvh['executed_at']) ? $bvh['executed_at'] : ($bvh['scheduled_at'] ?? ''));
            $isoDate = $rawTs !== '' ? date('Y-m-d', strtotime($rawTs)) : '';
            $dispTs = !empty($bvh['executed_at']) ? date('M d, Y H:i', strtotime((string)$bvh['executed_at'])) : (!empty($bvh['scheduled_at']) ? ('Scheduled: ' . date('M d, H:i', strtotime((string)$bvh['scheduled_at']))) : 'Scheduled');
            $httpBadge = !empty($bvh['http_status_code']) ? ('HTTP ' . (int)$bvh['http_status_code']) : ($bvStRaw === 'PENDING' ? 'Pending Check' : 'No HTTP Code');
            $summaryTxt = trim((string)($bvh['response_summary'] ?? ''));
            if ($summaryTxt === '') {
                $summaryTxt = $bvStRaw === 'PENDING' ? 'Scheduled automated retention check queued.' : 'Automated verification check recorded.';
            }
            $platTxt = ucfirst((string)($bvh['deliverable_platform'] ?: ($bvh['campaign_platform'] ?? 'Social')));
            $searchBlob = strtolower(trim(($bvh['campaign_title'] ?? '') . ' ' . ($bvh['creator_name'] ?? '') . ' ' . ($bvh['creator_handle'] ?? '') . ' ' . $chkStage . ' ' . $summaryTxt));
        ?>
        <article class="brd-vh-card state-<?= htmlspecialchars($bvFilterKey) ?>"
                 data-brd-vh-card
                 data-search="<?= htmlspecialchars($searchBlob) ?>"
                 data-status="<?= htmlspecialchars($bvFilterKey) ?>"
                 data-checkpoint="<?= htmlspecialchars($chkKey) ?>"
                 data-date="<?= htmlspecialchars($isoDate) ?>">
            <div class="brd-vh-card-top">
                <div style="min-width:0;">
                    <div class="brd-vh-badges-row">
                        <span class="brd-vh-cp-pill"><?= htmlspecialchars($chkStage) ?></span>
                        <span class="brd-badge <?= $bvCls ?>"><?= htmlspecialchars($bvLabel) ?></span>
                        <span class="brd-vh-http-pill"><?= htmlspecialchars($httpBadge) ?></span>
                    </div>
                    <h3 class="brd-vh-camp-title"><?= htmlspecialchars((string)$bvh['campaign_title']) ?></h3>
                    <div class="brd-vh-creator-line">
                        <strong><?= htmlspecialchars((string)$bvh['creator_name']) ?></strong>
                        <?php if (!empty($bvh['creator_handle'])): ?>
                        <span><?= htmlspecialchars((string)$bvh['creator_handle']) ?></span>
                        <?php endif; ?>
                        <span>&bull; <?= htmlspecialchars($platTxt) ?></span>
                    </div>
                </div>
            </div>

            <p class="brd-vh-summary-text"><?= htmlspecialchars($summaryTxt) ?></p>

            <div class="brd-vh-card-foot">
                <span class="brd-vh-ts"><?= htmlspecialchars($dispTs) ?></span>
                <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-vh-toggle="vh-det-card-<?= $vhId ?>" aria-expanded="false">View Details</button>
            </div>

            <div class="brd-vh-expanded" id="vh-det-card-<?= $vhId ?>" hidden>
                <div class="brd-vh-exp-grid">
                    <div>
                        <span class="brd-vh-exp-lbl">Verification Timestamp</span>
                        <strong><?= htmlspecialchars($dispTs) ?></strong>
                    </div>
                    <div>
                        <span class="brd-vh-exp-lbl">HTTP Response &amp; Latency</span>
                        <strong><?= htmlspecialchars($httpBadge) ?><?= !empty($bvh['response_time_ms']) ? (' (' . (int)$bvh['response_time_ms'] . ' ms)') : '' ?></strong>
                    </div>
                    <div>
                        <span class="brd-vh-exp-lbl">Resolved IP</span>
                        <strong><?= htmlspecialchars((string)($bvh['ip_resolved'] ?: 'Not captured / N/A')) ?></strong>
                    </div>
                    <div>
                        <span class="brd-vh-exp-lbl">Checkpoint &amp; Retention Policy</span>
                        <strong><?= htmlspecialchars($chkStage) ?> (Check #<?= $chkN ?><?= !empty($bvh['retention_days']) ? (' &bull; ' . (int)$bvh['retention_days'] . 'd retention') : '' ?>)</strong>
                    </div>
                    <div>
                        <span class="brd-vh-exp-lbl">Audit Reference</span>
                        <strong>Log #<?= $vhId ?> &bull; Campaign #<?= (int)$bvh['campaign_id'] ?><?= !empty($bvh['deliverable_id']) ? (' &bull; Deliverable #' . (int)$bvh['deliverable_id']) : '' ?></strong>
                    </div>
                    <?php if (!empty($bvh['content_url'])): ?>
                    <div>
                        <span class="brd-vh-exp-lbl">Verified URL</span>
                        <a href="<?= htmlspecialchars((string)$bvh['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="brd-vh-url-link"><?= htmlspecialchars((string)$bvh['content_url']) ?></a>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="brd-vh-exp-fullmsg">
                    <span class="brd-vh-exp-lbl">Full Result Summary</span>
                    <p><?= htmlspecialchars($summaryTxt) ?></p>
                    <?php if (!empty($bvh['error_details'])): ?>
                    <p style="color:var(--brd-red);margin-top:4px;"><strong>Details:</strong> <?= htmlspecialchars((string)$bvh['error_details']) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div>

    <!-- Table View -->
    <div class="brd-table-wrap" id="brdVhTableWrap" data-brd-view-pane="verif_history:table" hidden>
        <table class="brd-table brd-vh-table" style="font-size:0.8rem;">
            <thead>
                <tr>
                    <th>Campaign &amp; Creator</th>
                    <th>Checkpoint</th>
                    <th>Status</th>
                    <th>HTTP Response</th>
                    <th>Timestamp</th>
                    <th>Result Summary</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($brandVerifHist as $bvh):
                    $vhId = (int)($bvh['id'] ?? 0);
                    $chkN = (int)($bvh['check_number'] ?? 1);
                    $chkStage = $chkN === 1 ? 'Hour 1' : ($chkN === 2 ? 'Hour 12' : ($chkN === 3 ? 'Hour 24' : ($chkN === 99 ? 'Retention Fallback' : 'Retention')));
                    $chkKey = $chkN === 1 ? 'hour_1' : ($chkN === 2 ? 'hour_12' : ($chkN === 3 ? 'hour_24' : 'retention'));
                    $bvStRaw = strtoupper((string)($bvh['status'] ?? 'PENDING'));
                    $bvFilterKey = $bvStRaw === 'VERIFIED' ? 'verified' : (in_array($bvStRaw, ['FAILED', 'INCONCLUSIVE'], true) ? 'failed' : 'pending');
                    $bvLabel = $bvStRaw === 'VERIFIED' ? 'Verified' : ($bvStRaw === 'FAILED' ? 'Failed' : ($bvStRaw === 'INCONCLUSIVE' ? 'Inconclusive' : 'Pending'));
                    $bvCls = $bvStRaw === 'VERIFIED' ? 'settled' : ($bvStRaw === 'FAILED' ? 'rejected' : ($bvStRaw === 'INCONCLUSIVE' ? 'warning' : 'pending'));
                    $rawTs = (string)(!empty($bvh['executed_at']) ? $bvh['executed_at'] : ($bvh['scheduled_at'] ?? ''));
                    $isoDate = $rawTs !== '' ? date('Y-m-d', strtotime($rawTs)) : '';
                    $dispTs = !empty($bvh['executed_at']) ? date('M d, Y H:i', strtotime((string)$bvh['executed_at'])) : (!empty($bvh['scheduled_at']) ? date('M d, H:i', strtotime((string)$bvh['scheduled_at'])) . ' (Sched)' : 'Scheduled');
                    $httpBadge = !empty($bvh['http_status_code']) ? ('HTTP ' . (int)$bvh['http_status_code']) : ($bvStRaw === 'PENDING' ? 'Pending' : '—');
                    $summaryTxt = trim((string)($bvh['response_summary'] ?? '')) ?: 'Automated check recorded.';
                    $searchBlob = strtolower(trim(($bvh['campaign_title'] ?? '') . ' ' . ($bvh['creator_name'] ?? '') . ' ' . ($bvh['creator_handle'] ?? '') . ' ' . $chkStage . ' ' . $summaryTxt));
                ?>
                <tr data-brd-vh-row
                    data-search="<?= htmlspecialchars($searchBlob) ?>"
                    data-status="<?= htmlspecialchars($bvFilterKey) ?>"
                    data-checkpoint="<?= htmlspecialchars($chkKey) ?>"
                    data-date="<?= htmlspecialchars($isoDate) ?>">
                    <td>
                        <strong style="color:var(--brd-navy);"><?= htmlspecialchars((string)$bvh['campaign_title']) ?></strong>
                        <div style="font-size:0.73rem;color:var(--brd-muted);"><?= htmlspecialchars((string)$bvh['creator_name']) ?></div>
                    </td>
                    <td><span class="brd-vh-cp-pill"><?= htmlspecialchars($chkStage) ?></span></td>
                    <td><span class="brd-badge <?= $bvCls ?>"><?= htmlspecialchars($bvLabel) ?></span></td>
                    <td style="font-family:monospace;white-space:nowrap;"><?= htmlspecialchars($httpBadge) ?></td>
                    <td style="font-family:monospace;color:var(--brd-muted);white-space:nowrap;"><?= htmlspecialchars($dispTs) ?></td>
                    <td style="max-width:290px;"><div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= htmlspecialchars($summaryTxt) ?>"><?= htmlspecialchars($summaryTxt) ?></div></td>
                    <td><button type="button" class="brd-btn-outline brd-btn-sm" data-brd-vh-toggle="vh-det-row-<?= $vhId ?>" aria-expanded="false">View Details</button></td>
                </tr>
                <tr class="brd-vh-table-detail-row" id="vh-det-row-<?= $vhId ?>" hidden data-brd-vh-detail-for="<?= $vhId ?>">
                    <td colspan="7">
                        <div class="brd-vh-exp-grid">
                            <div><span class="brd-vh-exp-lbl">Full Summary</span><strong><?= htmlspecialchars($summaryTxt) ?></strong></div>
                            <div><span class="brd-vh-exp-lbl">HTTP &amp; Latency</span><strong><?= htmlspecialchars($httpBadge) ?><?= !empty($bvh['response_time_ms']) ? (' • ' . (int)$bvh['response_time_ms'] . ' ms') : '' ?></strong></div>
                            <div><span class="brd-vh-exp-lbl">Resolved IP</span><strong><?= htmlspecialchars((string)($bvh['ip_resolved'] ?: 'N/A')) ?></strong></div>
                            <div><span class="brd-vh-exp-lbl">Audit Info</span><strong>Log #<?= $vhId ?> &bull; Campaign #<?= (int)$bvh['campaign_id'] ?> &bull; Check #<?= $chkN ?></strong></div>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="brd-vh-empty-state" id="brdVhFilteredEmpty" hidden>
        <svg width="56" height="56" viewBox="0 0 64 64" fill="none" aria-hidden="true">
            <circle cx="28" cy="28" r="18" fill="#EFF6FF" stroke="#061A38" stroke-width="2"/>
            <line x1="41" y1="41" x2="54" y2="54" stroke="#F2B705" stroke-width="3" stroke-linecap="round"/>
            <path d="M22 28h12" stroke="#2563EB" stroke-width="2" stroke-linecap="round"/>
        </svg>
        <h3>No Matching Verification Logs</h3>
        <p>No records match your search query or filters. Try resetting filters to view all verification checks.</p>
    </div>
    <?php endif; ?>
</section>

<!-- Link Verification Details Modal -->
<div class="brd-modal-backdrop" id="brdLinkDetailModal" role="dialog" aria-modal="true" aria-labelledby="brdLinkDetTitle">
    <div class="brd-modal" style="max-width:740px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdLinkDetTitle">Link Verification Details</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdLinkDetailModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdLinkDetBody"></div>
    </div>
</div>

<!-- Snapshot Larger Preview Modal -->
<div class="brd-modal-backdrop" id="brdSnapshotPreviewModal" role="dialog" aria-modal="true" aria-labelledby="brdSnapPrevTitle">
    <div class="brd-modal" style="max-width:920px;width:95vw;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdSnapPrevTitle">Snapshot Evidence Preview</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdSnapshotPreviewModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdSnapPrevBody"></div>
    </div>
</div>

<!-- Snapshot Capture History Modal -->
<div class="brd-modal-backdrop" id="brdSnapshotHistoryModal" role="dialog" aria-modal="true" aria-labelledby="brdSnapHistTitle">
    <div class="brd-modal" style="max-width:760px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdSnapHistTitle">Snapshot Capture History</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdSnapshotHistoryModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdSnapHistBody"></div>
    </div>
</div>

<!-- Retention Check History Modal -->
<div class="brd-modal-backdrop" id="brdRetentionHistoryModal" role="dialog" aria-modal="true" aria-labelledby="brdRetHistTitle">
    <div class="brd-modal" style="max-width:800px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdRetHistTitle">Retention Check History</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdRetentionHistoryModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdRetHistBody"></div>
    </div>
</div>

<?php elseif ($tab === 'escrow'):
    $escFilter = trim((string)($_GET['status'] ?? 'all'));
    $escData = DemoDataService::getBrandEscrowData($brandId, $escFilter);
    $escMetrics = $escData['metrics'];
    $txList = $escData['transactions'];
    $campEscrows = $escData['campaign_escrows'];
    $creatorPayments = $escData['creator_payments'];
    $walletLive = (float)($user['simulated_balance'] ?? 0);
    if (Database::isConnected()) {
        $wRow = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$brandId]);
        if ($wRow) {
            $walletLive = (float)$wRow['simulated_balance'];
        }
    }
    $finOverview = DemoDataService::getBrandFinanceOverview($brandId);
    $finMonths = $finOverview['monthly_activity'] ?? [];
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Escrow &amp; Payments</h1>
        <p class="brd-module-sub">Track collaboration escrow holdings, platform service fees, milestone payouts, and monthly cashflow.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span class="ct-header-doodle-badge" aria-hidden="true">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                <rect x="2.5" y="6" width="16" height="12" rx="3" stroke="#061A38" stroke-width="1.7" fill="#EFF6FF"/>
                <path d="M14.5 12h4.5v3h-4.5a1.5 1.5 0 0 1 0-3z" fill="#F2B705" stroke="#061A38" stroke-width="1.4"/>
                <circle cx="19.5" cy="6.5" r="3" fill="#FFFBEB" stroke="#F2B705" stroke-width="1.6"/>
            </svg>
            Escrow &amp; Commission Ledger
        </span>
        <span class="brd-esc-ledger-badge">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
            Simulated MySQL Escrow Ledger
        </span>
    </div>
</div>

<!-- Compact Financial Overview Bar (Real SQL Aggregates) -->
<section class="brd-fin-overview-grid" aria-label="Brand Financial Overview">
    <div class="brd-fin-stat-card accent-navy">
        <span class="brd-fin-stat-lbl">Total Funded</span>
        <strong class="brd-fin-stat-val"><?= formatINR((float)$finOverview['total_funded']) ?></strong>
        <span class="brd-fin-stat-sub">Creator escrow funded</span>
    </div>
    <div class="brd-fin-stat-card accent-green">
        <span class="brd-fin-stat-lbl">Total Released</span>
        <strong class="brd-fin-stat-val" style="color:var(--brd-green);"><?= formatINR((float)$finOverview['total_released']) ?></strong>
        <span class="brd-fin-stat-sub">Paid out to creators</span>
    </div>
    <div class="brd-fin-stat-card accent-blue">
        <span class="brd-fin-stat-lbl">Remaining Escrow</span>
        <strong class="brd-fin-stat-val" style="color:var(--brd-blue);"><?= formatINR((float)$finOverview['remaining_escrow']) ?></strong>
        <span class="brd-fin-stat-sub">Locked in active holds</span>
    </div>
    <div class="brd-fin-stat-card accent-gold">
        <span class="brd-fin-stat-lbl">Platform Commission</span>
        <strong class="brd-fin-stat-val"><?= formatINR((float)$finOverview['platform_commission']) ?></strong>
        <span class="brd-fin-stat-sub">5% service fee (net)</span>
    </div>
    <div class="brd-fin-stat-card accent-amber">
        <span class="brd-fin-stat-lbl">Refunds Returned</span>
        <strong class="brd-fin-stat-val" style="color:var(--brd-amber);"><?= formatINR((float)($finOverview['total_refunded'] ?? 0)) ?></strong>
        <span class="brd-fin-stat-sub">Returned to brand wallet</span>
    </div>
    <div class="brd-fin-stat-card accent-slate">
        <span class="brd-fin-stat-lbl">Pending Payments</span>
        <strong class="brd-fin-stat-val"><?= (int)$finOverview['pending_count'] ?> Due</strong>
        <span class="brd-fin-stat-sub"><?= formatINR((float)$finOverview['pending_amount']) ?> awaiting funding</span>
    </div>
</section>

<!-- Financial Summary KPIs -->
<section class="brd-kpi-grid-4 brd-esc-kpi-grid">
    <div class="brd-kpi-card brd-esc-kpi wallet">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label">Brand Wallet Balance</span>
            <div class="brd-kpi-icon gold">&#8377;</div>
        </div>
        <div>
            <div class="brd-kpi-value" data-brd-kpi="wallet" data-brd-count-inr="<?= $walletLive ?>"><?= formatINR($walletLive) ?></div>
            <div class="brd-kpi-sub" style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                <span>Available simulated brand funds</span>
                <a href="<?= $baseUrl ?>/wallet.php" style="font-weight:700;color:var(--brd-blue);text-decoration:none;">+ Add Money / Wallet &rarr;</a>
            </div>
        </div>
    </div>
    <div class="brd-kpi-card brd-esc-kpi held">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label">Funds Currently Held</span>
            <div class="brd-kpi-icon blue">&#9711;</div>
        </div>
        <div>
            <div class="brd-kpi-value" data-brd-kpi="held" style="color:#1D4ED8;" data-brd-count-inr="<?= (float)$escData['total_held'] ?>"><?= formatINR((float)$escData['total_held']) ?></div>
            <div class="brd-kpi-sub">Protected across active milestones</div>
        </div>
    </div>
    <div class="brd-kpi-card brd-esc-kpi released">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label">Amount Released</span>
            <div class="brd-kpi-icon green">&check;</div>
        </div>
        <div>
            <div class="brd-kpi-value" data-brd-kpi="released" style="color:var(--brd-green);" data-brd-count-inr="<?= (float)$escData['total_released'] ?>"><?= formatINR((float)$escData['total_released']) ?></div>
            <div class="brd-kpi-sub">Settled to verified creators</div>
        </div>
    </div>
    <div class="brd-kpi-card brd-esc-kpi refunded">
        <div class="brd-kpi-top">
            <span class="brd-kpi-label">Refunds Returned</span>
            <div class="brd-kpi-icon amber">&#8634;</div>
        </div>
        <div>
            <div class="brd-kpi-value" data-brd-kpi="refunded" style="color:#B45309;" data-brd-count-inr="<?= (float)$escData['total_refunded'] ?>"><?= formatINR((float)$escData['total_refunded']) ?></div>
            <div class="brd-kpi-sub">Returned to simulated brand wallet</div>
        </div>
    </div>
</section>

<!-- Campaign-Wise Separate Cards + Search/Filter/Sort Controls -->
<section class="brd-card brd-esc-control-wrap" style="margin-bottom:20px;">
    <div class="brd-card-header" style="margin-bottom:14px;">
        <div>
            <h2 class="brd-card-title">Campaign-Wise Escrow Control</h2>
            <p class="brd-card-sub">Inspect individual campaign escrow balances, milestone release eligibility, retention locks, and simulated payouts.</p>
        </div>
        <span class="brd-esc-count-pill" id="brdEscResultCount">Showing <?= count($campEscrows) ?> of <?= count($campEscrows) ?> campaigns</span>
    </div>

    <div class="brd-esc-filter-bar" id="brdEscFilterBar">
        <div class="brd-esc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            <input type="search" id="brdEscSearchInput" class="brd-input" placeholder="Search campaign, creator, #CT-CMP, or escrow ref..." autocomplete="off">
        </div>
        <select id="brdEscCampFilter" class="brd-select" aria-label="Filter by Campaign Status">
            <option value="all">All Campaign Statuses</option>
            <option value="awaiting_payment">Awaiting Payment</option>
            <option value="funds_held">Funds Held</option>
            <option value="content_submitted">Content Submitted</option>
            <option value="verifying">Verifying</option>
            <option value="ready_for_release">Ready For Release</option>
            <option value="settled">Settled</option>
            <option value="approved">Published / Active</option>
            <option value="cancelled">Cancelled</option>
        </select>
        <select id="brdEscStatusFilter" class="brd-select" aria-label="Filter by Escrow Status">
            <option value="all">All Escrow States</option>
            <option value="held">Held</option>
            <option value="initiated">Initiated</option>
            <option value="failed">Payment Failed</option>
            <option value="released">Released</option>
            <option value="refunded">Refunded</option>
            <option value="unfunded">Unfunded</option>
        </select>
        <select id="brdEscVerifFilter" class="brd-select" aria-label="Filter by Verification Status">
            <option value="all">All Verification States</option>
            <option value="verified">Verified</option>
            <option value="verifying">Verifying</option>
            <option value="pending">Pending / Not Submitted</option>
            <option value="failed">Failed / Flagged</option>
        </select>
        <select id="brdEscSortSelect" class="brd-select" aria-label="Sort campaigns">
            <option value="newest">Sort: Newest First</option>
            <option value="oldest">Sort: Oldest First</option>
            <option value="payment_status">Sort: Payment Status (Eligible First)</option>
            <option value="budget_desc">Sort: Highest Budget</option>
        </select>
        <button type="button" class="brd-btn-outline brd-btn-sm" id="brdEscResetFilters" style="white-space:nowrap;">Reset</button>
    </div>

    <?php if (empty($campEscrows)): ?>
        <div class="brd-esc-empty-state">
            <div style="font-weight:700;color:var(--brd-navy);font-size:0.95rem;margin-bottom:4px;">No brand campaigns found</div>
            <p style="margin:0 0 12px;font-size:0.82rem;color:var(--brd-muted);">Launch a campaign to allocate simulated escrow milestones.</p>
            <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold brd-btn-sm">Create Campaign</a>
        </div>
    <?php else: ?>
        <div class="brd-esc-cards-grid" id="brdEscrowCardsGrid">
            <?php foreach ($campEscrows as $idx => $ce): ?>
                <?= brdRenderEscrowCampaignCard($ce, $baseUrl, $csrfToken, $idx) ?>
            <?php endforeach; ?>
        </div>
        <div class="brd-esc-empty-state" id="brdEscNoMatches" hidden>
            <div style="font-weight:700;color:var(--brd-navy);font-size:0.92rem;margin-bottom:4px;">No matching campaigns found</div>
            <p style="margin:0;font-size:0.8rem;color:var(--brd-muted);">Try clearing your search query or adjusting the status filters.</p>
        </div>
    <?php endif; ?>
</section>

<!-- Creator-Wise Payment Details, Transaction History & Monthly Payment Chart -->
<div class="brd-fin-balanced-grid">
    <article class="brd-card">
        <div class="brd-card-header">
            <div>
                <h2 class="brd-card-title">Creator-Wise Payment Summary</h2>
                <p class="brd-card-sub">Cumulative simulated payouts and active escrow commitments per partner</p>
            </div>
        </div>
        <div class="brd-table-wrap">
            <table class="brd-table">
                <thead><tr><th>Creator</th><th>Deals</th><th>Held</th><th>Paid</th></tr></thead>
                <tbody id="brdEscCreatorBody">
                    <?php if (empty($creatorPayments)): ?>
                    <tr><td colspan="4" style="text-align:center;color:var(--brd-muted);padding:20px;">No creator payments yet.</td></tr>
                    <?php else: foreach ($creatorPayments as $cp): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($cp['creator_name']) ?></strong><div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($cp['creator_handle'] ?? '') ?></div></td>
                        <td><?= (int)$cp['total_campaigns'] ?></td>
                        <td style="font-family:monospace;"><?= formatINR((float)$cp['total_held']) ?></td>
                        <td style="font-family:monospace;font-weight:800;color:var(--brd-green);"><?= formatINR((float)$cp['total_paid']) ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div>
                <h2 class="brd-card-title">Monthly Payment Activity</h2>
                <p class="brd-card-sub">Real escrow deposits, creator payouts &amp; refunds grouped by month</p>
            </div>
        </div>
        <?php if (empty($finMonths)): ?>
        <div class="brd-esc-empty-state" style="padding:28px;">
            <div style="font-weight:700;color:var(--brd-navy);margin-bottom:4px;">No Monthly Payment Activity Yet</div>
            <p style="margin:0;font-size:0.8rem;color:var(--brd-muted);">Fund your first collaboration escrow to populate monthly cashflow metrics.</p>
        </div>
        <?php else: ?>
        <div style="position:relative;height:250px;width:100%;">
            <canvas id="chartBrandMonthlyFinance"></canvas>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var canvas = document.getElementById('chartBrandMonthlyFinance');
            if (!canvas || typeof Chart === 'undefined') return;
            var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : { text: '#142B49', muted: '#64748B', grid: 'rgba(148,163,184,0.22)' };
            new Chart(canvas.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: <?= json_encode(array_column($finMonths, 'month_label')) ?>,
                    datasets: [
                        { label: 'Funded (₹)', data: <?= json_encode(array_map(fn($r) => round((float)$r['funded'], 2), $finMonths)) ?>, backgroundColor: '#1D4ED8', borderRadius: 6 },
                        { label: 'Released (₹)', data: <?= json_encode(array_map(fn($r) => round((float)$r['released'], 2), $finMonths)) ?>, backgroundColor: '#15803D', borderRadius: 6 },
                        { label: 'Refunded (₹)', data: <?= json_encode(array_map(fn($r) => round((float)$r['refunded'], 2), $finMonths)) ?>, backgroundColor: '#F2B705', borderRadius: 6 }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'bottom', labels: { color: pal.text } } },
                    scales: {
                        x: { ticks: { color: pal.muted }, grid: { color: pal.grid } },
                        y: { beginAtZero: true, ticks: { color: pal.muted }, grid: { color: pal.grid } }
                    }
                }
            });
        });
        </script>
        <?php endif; ?>
    </article>
</div>

<article class="brd-card" style="margin-top:18px;">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Transaction History</h2>
            <p class="brd-card-sub">Simulated ledger entries for your brand account</p>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <?php foreach (['all' => 'All', 'held' => 'Held', 'released' => 'Released', 'refunded' => 'Refunded', 'initiated' => 'Initiated', 'failed' => 'Failed'] as $k => $lbl): ?>
            <a href="<?= $baseUrl ?>/brand.php?tab=escrow&amp;status=<?= $k ?>" class="<?= $escFilter === $k ? 'brd-btn-navy' : 'brd-btn-outline' ?> brd-btn-sm"><?= $lbl ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead><tr><th>Ref &amp; Type</th><th>Campaign</th><th>Amount</th><th>Status</th></tr></thead>
            <tbody id="brdEscTxBody">
                <?php if (empty($txList)): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--brd-muted);padding:20px;">No transactions match filter.</td></tr>
                <?php else: foreach ($txList as $tx): ?>
                <tr data-brd-searchable="<?= htmlspecialchars(($tx['reference_code'] ?? '') . ' ' . ($tx['campaign_title'] ?? '')) ?>">
                    <td>
                        <div style="font-family:monospace;font-weight:700;font-size:0.78rem;color:var(--brd-navy);"><?= htmlspecialchars($tx['reference_code']) ?></div>
                        <div style="font-size:0.72rem;color:var(--brd-muted);"><?= htmlspecialchars($tx['transaction_type']) ?> &bull; <?= date('M d, H:i', strtotime($tx['created_at'])) ?></div>
                    </td>
                    <td style="font-size:0.8rem;"><?= htmlspecialchars($tx['campaign_title'] ?? 'Campaign') ?></td>
                    <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)$tx['amount']) ?></td>
                    <td><span class="brd-badge <?= strtolower((string)$tx['status']) ?>"><?= htmlspecialchars($tx['status']) ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</article>

<?php elseif ($tab === 'disputes'):
    $dispList = DemoDataService::getBrandDisputes($brandId);
    $disputableCamps = array_values(array_filter(
        DemoDataService::getBrandCollaborations($brandId),
        fn($c) => !in_array($c['status'] ?? '', ['SETTLED', 'CANCELLED', 'REJECTED'], true)
    ));
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Disputes &amp; Mediation</h1>
        <p class="brd-module-sub">Raise disputes with supporting evidence and track Admin arbitration outcomes.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span class="ct-header-doodle-badge" aria-hidden="true">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                <path d="M7 3h7l5 5v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" stroke="#061A38" stroke-width="1.7" fill="#EFF6FF"/>
                <path d="M14 3v5h5" stroke="#061A38" stroke-width="1.7"/>
                <path d="M9.5 13.5l2 2 3.5-3.5" stroke="#F2B705" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            Evidence &amp; Arbitration
        </span>
        <span class="brd-badge approved"><?= count($dispList) ?> Dispute Cases</span>
    </div>
</div>

<div class="brd-two-col-split" style="align-items:start;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div>
                <h2 class="brd-card-title">Ongoing &amp; Resolved Disputes</h2>
                <p class="brd-card-sub">Final dispute rulings remain strictly under Admin authority.</p>
            </div>
        </div>
        <?php if (empty($dispList)): ?>
            <div class="brd-vh-empty-state" style="padding:28px 16px;">
                <svg width="56" height="56" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                    <rect x="16" y="10" width="32" height="42" rx="6" fill="#EFF6FF" stroke="#061A38" stroke-width="1.8"/>
                    <path d="M24 24h16M24 32h12" stroke="#2563EB" stroke-width="1.8" stroke-linecap="round"/>
                    <circle cx="44" cy="44" r="9" fill="#FFFBEB" stroke="#F2B705" stroke-width="2"/>
                    <path d="M40.5 44l2.5 2.5 4.5-4.5" stroke="#061A38" stroke-width="1.8" stroke-linecap="round"/>
                </svg>
                <h3>No Disputes Raised</h3>
                <p>All active creator collaborations are running smoothly without open arbitration cases.</p>
            </div>
        <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:12px;">
                <?php foreach ($dispList as $dsp):
                    $ds = strtoupper((string)($dsp['status'] ?? 'OPEN'));
                    $dsCls = strtolower(str_replace('_', '-', $ds));
                ?>
                <div style="border:1px solid var(--brd-border);border-radius:12px;padding:14px;background:#FAFBFD;" data-brd-searchable="<?= htmlspecialchars($dsp['campaign_title'] . ' ' . $dsp['reason']) ?>">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                        <strong style="color:var(--brd-navy);font-size:0.92rem;">#CT-DSP-<?= (int)$dsp['id'] ?> &mdash; <?= htmlspecialchars($dsp['campaign_title']) ?></strong>
                        <span class="brd-badge <?= htmlspecialchars($dsCls) ?>"><?= htmlspecialchars(str_replace('_', ' ', $ds)) ?></span>
                    </div>
                    <div style="font-size:0.78rem;color:var(--brd-muted);margin-bottom:6px;">
                        Creator: <strong><?= htmlspecialchars($dsp['creator_name'] ?? 'Creator') ?></strong> &bull;
                        Amount: <strong><?= formatINR((float)($dsp['budget'] ?? 0)) ?></strong> &bull;
                        Opened: <?= date('M d, Y', strtotime($dsp['created_at'])) ?>
                    </div>
                    <div style="font-size:0.83rem;font-weight:700;color:var(--brd-red);margin-bottom:4px;">Reason: <?= htmlspecialchars($dsp['reason']) ?></div>
                    <p style="margin:0 0 8px;font-size:0.81rem;color:#334155;"><?= htmlspecialchars($dsp['details']) ?></p>
                    <?php if (!empty($dsp['evidence_file'])): ?>
                    <div style="margin-bottom:8px;">
                        <a href="<?= $baseUrl ?>/brand.php?tab=disputes&amp;evidence_file=<?= urlencode($dsp['evidence_file']) ?>" target="_blank" class="brd-btn-outline brd-btn-sm">View Uploaded Evidence &nearr;</a>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($dsp['resolution_notes'])): ?>
                    <div style="background:var(--brd-green-bg);color:var(--brd-green);padding:9px 12px;border-radius:8px;font-size:0.8rem;">
                        <strong>Admin Resolution<?= !empty($dsp['resolved_by_name']) ? ' (' . htmlspecialchars($dsp['resolved_by_name']) . ')' : '' ?>:</strong>
                        <?= htmlspecialchars($dsp['resolution_notes']) ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div>
                <h2 class="brd-card-title">Raise New Dispute</h2>
                <p class="brd-card-sub">Submit evidence for Admin compliance arbitration</p>
            </div>
        </div>
        <?php if (empty($disputableCamps)): ?>
            <p style="font-size:0.84rem;color:var(--brd-muted);margin:0;">No active creator collaborations eligible for dispute.</p>
        <?php else: ?>
        <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=disputes" enctype="multipart/form-data" class="brd-dispute-form" style="display:flex;flex-direction:column;gap:14px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="brand_action" value="raise_dispute">

            <div>
                <label class="brd-label">Select Collaboration *</label>
                <select name="campaign_id" required class="brd-select brd-input-round">
                    <?php foreach ($disputableCamps as $dc): ?>
                    <option value="<?= (int)$dc['id'] ?>"><?= htmlspecialchars($dc['title']) ?> (<?= htmlspecialchars($dc['creator_name']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="brd-label">Dispute Reason *</label>
                <select name="reason" required class="brd-select brd-input-round">
                    <option value="Content Removed Early Before Retention Window">Content Removed Early Before Retention Window</option>
                    <option value="Missing Mandatory Brand Guidelines / Disclosure">Missing Mandatory Brand Guidelines / Disclosure</option>
                    <option value="Deliverable Deadline Missed">Deliverable Deadline Missed</option>
                    <option value="Quality Standards Discrepancy">Quality Standards Discrepancy</option>
                    <option value="Other Contract Issue">Other Contract Issue</option>
                </select>
            </div>

            <div>
                <label class="brd-label">Detailed Explanation *</label>
                <textarea name="details" rows="4" required placeholder="Explain the issue clearly with dates and guideline references..." class="brd-textarea brd-input-round"></textarea>
            </div>

            <div>
                <label class="brd-label" for="brdDisputeEvidenceInput">Supporting Screenshot Evidence (PNG, JPG or WEBP, max 5 MB)</label>
                <div class="brd-dropzone" id="brdDisputeDropzone">
                    <input type="file" id="brdDisputeEvidenceInput" name="evidence" accept="image/png,image/jpeg,image/webp" class="brd-dropzone-native">
                    <div class="brd-dropzone-empty" id="brdDisputeDropEmpty">
                        <div class="brd-dropzone-icon" aria-hidden="true">
                            <svg width="36" height="36" viewBox="0 0 24 24" fill="none">
                                <path d="M16.5 19H7a4.5 4.5 0 0 1-.5-8.97A5.5 5.5 0 0 1 17.2 8.8 3.8 3.8 0 0 1 16.5 19Z" stroke="#061A38" stroke-width="1.7" fill="#EFF6FF"/>
                                <path d="M12 16V10.5M12 10.5L9.5 13M12 10.5L14.5 13" stroke="#F2B705" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="brd-dropzone-title">Drag &amp; Drop your screenshot here</div>
                        <div class="brd-dropzone-sub">Supported formats: PNG, JPG, WEBP &bull; Maximum file size: 5 MB</div>
                        <button type="button" class="brd-btn-outline brd-btn-sm" id="brdDisputeBrowseBtn">Browse Files</button>
                    </div>
                    <div class="brd-dropzone-preview" id="brdDisputeDropPreview" hidden>
                        <img id="brdDisputeThumb" src="" alt="Selected evidence preview" class="brd-dropzone-thumb">
                        <div class="brd-dropzone-meta">
                            <strong id="brdDisputeFileName">—</strong>
                            <span id="brdDisputeFileSize">—</span>
                        </div>
                        <div class="brd-dropzone-actions">
                            <button type="button" class="brd-btn-outline brd-btn-sm" id="brdDisputeReplaceBtn">Replace</button>
                            <button type="button" class="brd-btn-danger brd-btn-sm" id="brdDisputeRemoveBtn">Remove</button>
                        </div>
                    </div>
                </div>
                <div class="brd-dropzone-error" id="brdDisputeDropError" hidden></div>
            </div>

            <button type="submit" class="brd-btn-danger" style="border-radius:12px;padding:11px 18px;font-weight:700;">Submit Dispute to Admin Mediation</button>
        </form>
        <?php endif; ?>
    </article>
</div>

<?php elseif ($tab === 'analytics'):
    $an = DemoDataService::getBrandAnalyticsData($brandId);
    $anov = $an['overview'];
    $catLabels = array_keys($an['category_breakdown']);
    $catBudgets = array_map(fn($x) => round($x['budget'], 2), array_values($an['category_breakdown']));
    $totalCatBudget = array_sum($catBudgets);
    $anColors = ['#061A38', '#F2B705', '#2563EB', '#16A34A', '#7C3AED', '#EA580C', '#0891B2'];
    $spendSumCommitted = array_sum(array_map('floatval', $anov['monthly_budgets'] ?? []));
    $spendSumReleased = array_sum(array_map('floatval', $anov['monthly_released'] ?? []));
?>
<div class="brd-module-header">
    <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="ct-emoji-pill">📊 Analytics &amp; Insights</span>
            <span class="ct-emoji-pill gold">💰 Escrow &amp; Spend Intelligence</span>
        </div>
        <h1 class="brd-module-title">Analytics &amp; Reports</h1>
        <p class="brd-module-sub">Campaign performance comparisons, spending insights, category allocation, and CSV exports from live MySQL records.</p>
    </div>
    <a href="<?= $baseUrl ?>/brand.php?tab=analytics&amp;export=csv" class="brd-btn-gold">Export CSV Report &darr;</a>
</div>

<section class="brd-kpi-grid-4">
    <div class="brd-kpi-card gold-accent">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="12" y="20" width="40" height="28" rx="6"/><circle cx="32" cy="34" r="6"/></svg>
        <div class="brd-kpi-top"><span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">💰</span>Total Spending (Released)</span><div class="brd-kpi-icon gold">₹</div></div>
        <div><div class="brd-kpi-value"><?= formatINR((float)$anov['released_escrow_funds']) ?></div><div class="brd-kpi-sub">Escrow committed: <?= formatINRCompact((float)$anov['total_escrow_funds']) ?></div></div>
    </div>
    <div class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M32 10l6 12 13 2-9 9 2 13-12-6-12 6 2-13-9-9 13-2 6-12z"/></svg>
        <div class="brd-kpi-top"><span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">✨</span>Successful Collabs</span><div class="brd-kpi-icon green">&check;</div></div>
        <div><div class="brd-kpi-value"><?= (int)$anov['completed_collaborations'] ?></div><div class="brd-kpi-sub">Out of <?= (int)$anov['total_campaigns'] ?> total campaigns</div></div>
    </div>
    <div class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="34" cy="34" r="18"/><circle cx="34" cy="34" r="8"/></svg>
        <div class="brd-kpi-top"><span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🎯</span>Deliverable Pass Rate</span><div class="brd-kpi-icon blue">%</div></div>
        <div><div class="brd-kpi-value"><?= number_format((float)$an['deliverable_completion_rate'], 1) ?>%</div><div class="brd-kpi-sub"><?= (int)$an['verified_deliverables'] ?> of <?= (int)$an['total_deliverables'] ?> verified</div></div>
    </div>
    <div class="brd-kpi-card">
        <svg class="brd-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="26" cy="24" r="8"/><path d="M12 48c0-8 6-13 14-13s14 5 14 13"/></svg>
        <div class="brd-kpi-top"><span class="brd-kpi-label"><span class="brd-kpi-emoji-tag" aria-hidden="true">🤝</span>Hired Creators</span><div class="brd-kpi-icon">#</div></div>
        <div><div class="brd-kpi-value"><?= (int)$anov['hired_creators'] ?></div><div class="brd-kpi-sub"><?= (int)$anov['pending_applications'] ?> pending applications</div></div>
    </div>
</section>

<section class="brd-two-col-split" style="margin-bottom:18px;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">📊</span>
                <div>
                    <h2 class="brd-card-title">Monthly Spending Graph</h2>
                    <p class="brd-card-sub">Committed budget (rounded bars) vs. released spend (smooth gold area)</p>
                </div>
            </div>
            <?php if (!empty($anov['monthly_labels'])): ?>
            <div class="brd-chart-header-metrics">
                <span class="ct-emoji-pill">Budget: <?= formatINRCompact($spendSumCommitted) ?></span>
                <span class="ct-emoji-pill gold">Released: <?= formatINRCompact($spendSumReleased) ?></span>
            </div>
            <?php endif; ?>
        </div>
        <?php if (empty($anov['monthly_labels'])): ?>
            <div class="brd-chart-empty" style="height:265px;">
                <svg width="68" height="54" viewBox="0 0 80 64" fill="none" aria-hidden="true">
                    <rect x="14" y="28" width="12" height="22" rx="4" fill="#BFDBFE"/>
                    <rect x="34" y="18" width="12" height="32" rx="4" fill="#1D4ED8"/>
                    <rect x="54" y="24" width="12" height="26" rx="4" fill="#F2B705"/>
                </svg>
                <h3>💰 No Monthly Spend Recorded Yet</h3>
                <p>Simulated escrow funding and milestone releases will populate your combo spend graph once campaigns are funded.</p>
            </div>
        <?php else: ?>
            <div class="brd-chart-box" style="height:265px;"><canvas id="brdAnalyticsSpendChart"></canvas></div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🎯</span>
                <div>
                    <h2 class="brd-card-title">Budget Allocation by Category</h2>
                    <p class="brd-card-sub">Campaign budget share across creator niches</p>
                </div>
            </div>
            <span class="ct-emoji-pill"><?= count($an['category_breakdown']) ?> Niche(s)</span>
        </div>
        <?php if (empty($an['category_breakdown']) || $totalCatBudget <= 0): ?>
            <div class="brd-chart-empty" style="height:265px;">
                <svg width="64" height="64" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                    <circle cx="32" cy="32" r="22" stroke="#CBD5E1" stroke-width="8" stroke-dasharray="42 20"/>
                    <circle cx="32" cy="32" r="22" stroke="#F2B705" stroke-width="8" stroke-dasharray="18 120"/>
                </svg>
                <h3>📊 No Category Allocations Yet</h3>
                <p>Create your first campaign with a niche category and budget to view allocation proportions.</p>
            </div>
        <?php else: ?>
            <div class="brd-an-donut-grid">
                <div class="brd-donut-wrap" style="height:225px;">
                    <canvas id="brdAnalyticsCategoryChart"></canvas>
                    <div class="brd-donut-center" style="top:50%;">
                        <strong style="font-size:1.15rem;"><?= formatINRCompact($totalCatBudget) ?></strong>
                        <span>Total Budget</span>
                    </div>
                </div>
                <div class="brd-an-legend-list">
                    <?php $ci = 0; foreach ($an['category_breakdown'] as $catName => $catMeta):
                        $cCol = $anColors[$ci % count($anColors)];
                        $cPct = $totalCatBudget > 0 ? round(($catMeta['budget'] / $totalCatBudget) * 100, 1) : 0;
                        $ci++;
                    ?>
                    <div class="brd-an-legend-row">
                        <div class="brd-an-legend-left">
                            <span class="brd-an-legend-dot" style="background:<?= $cCol ?>;"></span>
                            <div>
                                <strong style="color:var(--brd-navy);display:block;font-size:0.79rem;"><?= htmlspecialchars((string)$catName) ?></strong>
                                <span style="font-size:0.7rem;color:var(--brd-muted);"><?= (int)$catMeta['count'] ?> campaign(s)</span>
                            </div>
                        </div>
                        <div style="text-align:right;flex-shrink:0;">
                            <strong style="font-family:monospace;color:var(--brd-navy);"><?= formatINRCompact((float)$catMeta['budget']) ?></strong>
                            <div style="font-size:0.7rem;color:var(--brd-muted);font-weight:700;"><?= number_format($cPct, 1) ?>%</div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </article>
</section>

<!-- Additional Analytics: Campaign Performance Comparisons & Creator Collaboration Completion Progress -->
<section class="brd-two-col-split" style="margin-bottom:18px;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">✨</span>
                <div>
                    <h2 class="brd-card-title">Campaign Performance Comparison</h2>
                    <p class="brd-card-sub">Budget scale, verification check rate, and payout progress per campaign</p>
                </div>
            </div>
        </div>
        <?php if (empty($an['campaigns'])): ?>
            <div class="brd-chart-empty" style="min-height:150px;"><p style="margin:0;">No campaigns available to compare yet.</p></div>
        <?php else:
            $maxCampBud = max(array_map(fn($x) => (float)($x['budget'] ?? 0), $an['campaigns']) ?: [1.0]);
            if ($maxCampBud <= 0) $maxCampBud = 1.0;
        ?>
            <div class="brd-an-prog-list">
                <?php foreach (array_slice($an['campaigns'], 0, 6) as $ac):
                    $cBud = (float)($ac['budget'] ?? 0);
                    $cRel = (float)($ac['released_amount'] ?? 0);
                    $cScale = round(($cBud / $maxCampBud) * 100, 1);
                    $vChk = (int)($ac['verified_checks'] ?? 0);
                    $tChk = max(1, (int)($ac['total_checks'] ?? 3));
                    $chkRatio = !empty($ac['deliverable_id']) ? min(100, round(($vChk / $tChk) * 100)) : 0;
                ?>
                <div class="brd-an-prog-item">
                    <div class="brd-an-prog-top">
                        <div style="min-width:0;">
                            <strong style="font-size:0.82rem;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars((string)$ac['title']) ?></strong>
                            <span style="font-size:0.71rem;color:var(--brd-muted);"><?= htmlspecialchars((string)($ac['category'] ?? 'General')) ?> &bull; Budget <?= formatINRCompact($cBud) ?> &bull; Released <?= formatINRCompact($cRel) ?></span>
                        </div>
                        <span class="brd-badge <?= strtolower(str_replace('_', '-', (string)$ac['status'])) ?>"><?= htmlspecialchars(str_replace('_', ' ', (string)$ac['status'])) ?></span>
                    </div>
                    <div class="brd-prog-bar-track" title="Relative campaign budget share">
                        <div class="brd-prog-bar-fill" style="width:<?= $cScale ?>%;background:linear-gradient(90deg, #1D4ED8 0%, #F2B705 100%);"></div>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:0.7rem;color:var(--brd-muted);margin-top:5px;">
                        <span>Apps: <?= (int)($ac['application_count'] ?? 0) ?></span>
                        <span>Verification: <?= !empty($ac['deliverable_id']) ? ($vChk . '/' . $tChk . ' (' . $chkRatio . '%)') : 'Awaiting Deliverable' ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:10px;">
                <span class="brd-ov-inline-doodle" aria-hidden="true">🤝</span>
                <div>
                    <h2 class="brd-card-title">Creator Collaboration Completion Progress</h2>
                    <p class="brd-card-sub">Milestone completion &amp; verified payout readiness per collaboration</p>
                </div>
            </div>
        </div>
        <?php
            $collabCamps = array_values(array_filter($an['campaigns'], fn($x) => !empty($x['creator_name'])));
        ?>
        <?php if (empty($collabCamps)): ?>
            <div class="brd-chart-empty" style="min-height:150px;"><p style="margin:0;">No creator collaborations assigned yet.</p></div>
        <?php else: ?>
            <div class="brd-an-prog-list">
                <?php foreach (array_slice($collabCamps, 0, 6) as $cc):
                    $msTot = max(0, (int)($cc['total_milestones'] ?? 0));
                    $msRel = max(0, (int)($cc['released_milestones'] ?? 0));
                    $msPct = $msTot > 0 ? round(($msRel / $msTot) * 100) : (strtoupper((string)$cc['status']) === 'SETTLED' ? 100 : 0);
                    $crAv = crtAvatarUrl($cc['creator_avatar'] ?? '', (string)$cc['creator_name'], (int)($cc['selected_creator_id'] ?? 0), $baseUrl);
                    $crAvFallback = crtAvatarSvg((string)$cc['creator_name'], (int)($cc['selected_creator_id'] ?? 0));
                ?>
                <div class="brd-an-prog-item">
                    <div class="brd-an-prog-top">
                        <div style="display:flex;align-items:center;gap:9px;min-width:0;">
                            <img src="<?= htmlspecialchars($crAv) ?>" data-fallback="<?= htmlspecialchars($crAvFallback) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars((string)$cc['creator_name']) ?>" style="width:30px;height:30px;border-radius:50%;object-fit:cover;flex-shrink:0;border:1.5px solid var(--brd-border);">
                            <div style="min-width:0;">
                                <strong style="font-size:0.81rem;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars((string)$cc['creator_name']) ?></strong>
                                <span style="font-size:0.7rem;color:var(--brd-muted);display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars((string)$cc['title']) ?></span>
                            </div>
                        </div>
                        <strong style="font-size:0.78rem;color:var(--brd-navy);font-family:monospace;flex-shrink:0;"><?= $msPct ?>%</strong>
                    </div>
                    <div class="brd-prog-bar-track">
                        <div class="brd-prog-bar-fill" style="width:<?= $msPct ?>%;background:<?= $msPct >= 100 ? '#16A34A' : ($msPct > 0 ? '#2563EB' : '#94A3B8') ?>;"></div>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:0.7rem;color:var(--brd-muted);margin-top:5px;">
                        <span>Milestones: <?= $msTot > 0 ? ($msRel . ' / ' . $msTot . ' released') : 'Standard Escrow' ?></span>
                        <span>Paid: <?= formatINRCompact((float)($cc['released_amount'] ?? 0)) ?> / <?= formatINRCompact((float)($cc['budget'] ?? 0)) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
</section>

<div class="brd-card">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Campaign-Wise Budget Utilization</h2>
            <p class="brd-card-sub">Live financial and deliverable status across your campaigns</p>
        </div>
    </div>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr><th>Campaign</th><th>Category</th><th>Budget</th><th>Apps</th><th>Deliverable Checks</th><th>Status</th></tr>
            </thead>
            <tbody>
                <?php if (empty($an['campaigns'])): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--brd-muted);padding:20px;">No campaign data available.</td></tr>
                <?php else: foreach ($an['campaigns'] as $ac): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($ac['title']) ?></strong></td>
                    <td><?= htmlspecialchars($ac['category'] ?? 'General') ?></td>
                    <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)$ac['budget']) ?></td>
                    <td><?= (int)($ac['application_count'] ?? 0) ?></td>
                    <td><?= (int)($ac['verified_checks'] ?? 0) ?> / <?= (int)($ac['total_checks'] ?? 3) ?></td>
                    <td><span class="brd-badge <?= strtolower(str_replace('_', '-', (string)$ac['status'])) ?>"><?= htmlspecialchars(str_replace('_', ' ', (string)$ac['status'])) ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') return;
    var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : {
        isDark: false, text: '#142B49', muted: '#64748B', grid: 'rgba(148,163,184,0.22)', borderColor: '#FFFFFF'
    };
    var c1 = document.getElementById('brdAnalyticsSpendChart');
    if (c1) {
        var sCtx = c1.getContext('2d');
        var buildSpendGrads = function (dark) {
            var barG = sCtx.createLinearGradient(0, 0, 0, 265);
            barG.addColorStop(0, dark ? 'rgba(96, 165, 250, 0.90)' : 'rgba(6, 26, 56, 0.88)');
            barG.addColorStop(1, dark ? 'rgba(37, 99, 235, 0.45)' : 'rgba(29, 78, 216, 0.58)');
            var areaG = sCtx.createLinearGradient(0, 0, 0, 265);
            areaG.addColorStop(0, dark ? 'rgba(255, 184, 0, 0.40)' : 'rgba(242, 183, 5, 0.36)');
            areaG.addColorStop(1, 'rgba(242, 183, 5, 0.02)');
            return { barG: barG, areaG: areaG };
        };
        var sGrads = buildSpendGrads(pal.isDark);
        var spendChart = new Chart(sCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($anov['monthly_labels']) ?>,
                datasets: [
                    {
                        type: 'bar',
                        label: 'Committed Budget (INR)',
                        data: <?= json_encode($anov['monthly_budgets']) ?>,
                        backgroundColor: sGrads.barG,
                        borderColor: pal.isDark ? '#60A5FA' : '#061A38',
                        borderWidth: 1.5,
                        borderRadius: 10,
                        maxBarThickness: 54,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Released Spend (INR)',
                        data: <?= json_encode($anov['monthly_released']) ?>,
                        borderColor: '#F59E0B',
                        backgroundColor: sGrads.areaG,
                        borderWidth: 3,
                        tension: 0.4,
                        fill: true,
                        pointRadius: 5.5,
                        pointHoverRadius: 8,
                        pointBackgroundColor: '#F2B705',
                        pointBorderColor: pal.borderColor || '#FFFFFF',
                        pointBorderWidth: 2.5,
                        order: 1
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'top', labels: { usePointStyle: true, boxWidth: 10, color: pal.text, font: { size: 11.5, weight: '600' }, padding: 14 } },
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
                        border: { display: false },
                        grid: { color: pal.grid },
                        ticks: {
                            color: pal.muted,
                            font: { size: 11 },
                            callback: function (v) { return '₹' + Number(v).toLocaleString('en-IN'); }
                        }
                    }
                }
            }
        });
        spendChart.$ctRefreshTheme = function (newPal) {
            var nextS = buildSpendGrads(newPal.isDark);
            spendChart.data.datasets[0].backgroundColor = nextS.barG;
            spendChart.data.datasets[0].borderColor = newPal.isDark ? '#60A5FA' : '#061A38';
            spendChart.data.datasets[1].backgroundColor = nextS.areaG;
            spendChart.data.datasets[1].pointBorderColor = newPal.borderColor;
        };
    }

    var c2 = document.getElementById('brdAnalyticsCategoryChart');
    if (c2) {
        var catB = <?= json_encode($catBudgets) ?>;
        var catTotal = catB.reduce(function (a, b) { return a + Number(b || 0); }, 0);
        new Chart(c2, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode($catLabels) ?>,
                datasets: [{
                    data: catB,
                    backgroundColor: <?= json_encode($anColors) ?>,
                    borderColor: pal.borderColor || '#FFFFFF',
                    borderWidth: 3,
                    borderRadius: 6,
                    hoverOffset: 7
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        padding: 10,
                        cornerRadius: 10,
                        callbacks: {
                            label: function (ctx) {
                                var v = Number(ctx.parsed || 0);
                                var pct = catTotal > 0 ? ((v / catTotal) * 100).toFixed(1) : '0.0';
                                return ' ' + ctx.label + ': ₹' + v.toLocaleString('en-IN') + ' (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });
    }
});
</script>

<?php elseif ($tab === 'notifications'):
    $nTypeFilter = strtolower(trim((string)($_GET['ntype'] ?? 'all')));
    $allNotifs = DemoDataService::getNotifications($brandId);
    $unreadNotifCnt = 0;
    $typeCounts = ['all' => count($allNotifs), 'unread' => 0, 'campaign' => 0, 'offer' => 0, 'verification' => 0, 'escrow' => 0, 'dispute' => 0];
    foreach ($allNotifs as $nfRow) {
        $isUn = empty($nfRow['is_read']);
        if ($isUn) {
            $unreadNotifCnt++;
            $typeCounts['unread']++;
        }
        $nt = strtolower((string)($nfRow['type'] ?? 'system'));
        if ($nt === 'campaign') $typeCounts['campaign']++;
        elseif ($nt === 'offer') $typeCounts['offer']++;
        elseif (in_array($nt, ['verification', 'deliverable'], true)) $typeCounts['verification']++;
        elseif (in_array($nt, ['escrow', 'settlement'], true)) $typeCounts['escrow']++;
        elseif ($nt === 'dispute') $typeCounts['dispute']++;
    }

    $filteredNotifs = array_values(array_filter($allNotifs, function ($n) use ($nTypeFilter) {
        $nt = strtolower((string)($n['type'] ?? 'system'));
        if ($nTypeFilter === 'all') return true;
        if ($nTypeFilter === 'unread') return empty($n['is_read']);
        if ($nTypeFilter === 'verification') return in_array($nt, ['verification', 'deliverable'], true);
        if ($nTypeFilter === 'escrow') return in_array($nt, ['escrow', 'settlement'], true);
        return $nt === $nTypeFilter;
    }));
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Notifications</h1>
        <p class="brd-module-sub">Real-time updates on creator applications, escrow payments, deliverables, verification results, and disputes.</p>
    </div>
    <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=notifications" id="brdMarkAllReadForm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="brand_action" value="mark_all_notifications_read">
        <input type="hidden" name="redirect_ntype" value="<?= htmlspecialchars($nTypeFilter) ?>">
        <button type="submit" class="brd-btn-outline" id="brdMarkAllReadBtn" <?= $unreadNotifCnt === 0 ? 'disabled' : '' ?>>&check; Mark All Read (<span id="brdNotifUnreadPill"><?= $unreadNotifCnt ?></span>)</button>
    </form>
</div>

<div class="brd-filter-bar" id="brdNotifFilterBar">
    <?php foreach (['all' => 'All', 'unread' => 'Unread', 'campaign' => 'Campaigns', 'offer' => 'Applications & Invites', 'verification' => 'Deliverables', 'escrow' => 'Escrow', 'dispute' => 'Disputes'] as $nk => $nl): ?>
    <a href="<?= $baseUrl ?>/brand.php?tab=notifications&amp;ntype=<?= $nk ?>" class="<?= $nTypeFilter === $nk ? 'brd-btn-navy' : 'brd-btn-outline' ?> brd-btn-sm">
        <?= $nl ?> (<?= (int)($typeCounts[$nk] ?? 0) ?>)
    </a>
    <?php endforeach; ?>
</div>

<?php if (empty($filteredNotifs)): ?>
<div class="brd-card" id="brdNotifEmpty" style="text-align:center;padding:38px;color:var(--brd-muted);">No notifications in this filter.</div>
<?php else: ?>
<div id="brdNotifListWrap" style="display:flex;flex-direction:column;gap:10px;max-width:920px;">
    <?php foreach ($filteredNotifs as $nf):
        $unread = empty($nf['is_read']);
        $nLink = !empty($nf['link']) && trim((string)$nf['link']) !== '#' ? ($baseUrl . '/' . ltrim((string)$nf['link'], '/')) : '';
    ?>
    <div class="brd-card" data-brd-notif-card data-notif-id="<?= (int)$nf['id'] ?>" data-unread="<?= $unread ? '1' : '0' ?>" style="padding:14px 18px;border-left:4px solid <?= $unread ? 'var(--brd-gold)' : 'var(--brd-border)' ?>;background:<?= $unread ? '#FFFFFF' : '#F8FAFC' ?>;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:4px;">
            <div style="font-weight:800;color:var(--brd-navy);font-size:0.92rem;">
                <?= htmlspecialchars($nf['title']) ?>
                <?php if ($unread): ?><span class="brd-badge pending" data-brd-notif-new style="margin-left:6px;">NEW</span><?php endif; ?>
                <span class="brd-badge muted" style="margin-left:4px;"><?= htmlspecialchars(strtoupper((string)($nf['type'] ?? 'system'))) ?></span>
            </div>
            <span style="font-size:0.74rem;color:var(--brd-muted);font-family:monospace;"><?= !empty($nf['created_at']) ? date('M d, H:i', strtotime($nf['created_at'])) : 'Recent' ?></span>
        </div>
        <p style="margin:0 0 10px;font-size:0.84rem;color:#475569;"><?= htmlspecialchars($nf['message']) ?></p>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <?php if ($nLink !== ''): ?>
            <a href="<?= htmlspecialchars($nLink) ?>" class="brd-btn-navy brd-btn-sm">Open Details &rarr;</a>
            <?php endif; ?>
            <?php if ($unread): ?>
            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=notifications" class="brd-mark-read-form" style="display:inline;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="mark_notification_read">
                <input type="hidden" name="notif_id" value="<?= (int)$nf['id'] ?>">
                <input type="hidden" name="redirect_ntype" value="<?= htmlspecialchars($nTypeFilter) ?>">
                <button type="submit" class="brd-btn-outline brd-btn-sm">Mark Read</button>
            </form>
            <?php else: ?>
            <span style="font-size:0.74rem;color:var(--brd-muted);font-weight:600;">Read</span>
            <?php endif; ?>
            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=notifications" class="brd-dismiss-notif-form" style="display:inline;margin-left:auto;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="dismiss_notification">
                <input type="hidden" name="notif_id" value="<?= (int)$nf['id'] ?>">
                <input type="hidden" name="redirect_ntype" value="<?= htmlspecialchars($nTypeFilter) ?>">
                <button type="submit" class="brd-btn-outline brd-btn-sm" style="color:var(--brd-muted);">Dismiss</button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php elseif ($tab === 'profile'):
    $socials = json_decode((string)($user['social_links'] ?? '{}'), true);
    if (!is_array($socials)) $socials = [];
    $bLogo = crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'Brand', $brandId, $baseUrl);
    $bLogoSvg = crtAvatarSvg($user['name'] ?? 'Brand', $brandId);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Brand Profile &amp; Settings</h1>
        <p class="brd-module-sub">Manage your company identity, linked bank accounts, theme preference, brand logo, contact details, and password.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <a href="#ct-bank-accounts-section" class="brd-btn-navy brd-btn-sm" id="brdProfileBankAccountsBtn">Bank Accounts</a>
        <a href="<?= $baseUrl ?>/wallet.php" class="brd-btn-gold brd-btn-sm">Wallet</a>
        <span class="brd-badge settled">Account Status: <?= htmlspecialchars($user['status'] ?? 'ACTIVE') ?></span>
    </div>
</div>

<?php
$brdCkTh = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
$brdThemeCur = in_array($brdCkTh, ['light', 'dark'], true) ? $brdCkTh : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');
?>
<section class="ct-theme-card">
    <div>
        <h2 class="brd-card-title" style="margin:0;">Interface Theme Preference</h2>
        <p class="brd-card-sub" style="margin:3px 0 0;">Switch between Light Mode and Dark Mode across all Brand Dashboard pages (saved to your account).</p>
    </div>
    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;">
        <div class="ct-theme-picker" data-ct-theme-picker data-endpoint="<?= $baseUrl ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-status-target="brdThemeStatusText" role="group" aria-label="Theme Switch">
            <button type="button" class="ct-theme-option <?= $brdThemeCur === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $brdThemeCur === 'light' ? 'true' : 'false' ?>">&#9728; Light Mode</button>
            <button type="button" class="ct-theme-option <?= $brdThemeCur === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $brdThemeCur === 'dark' ? 'true' : 'false' ?>">&#9790; Dark Mode</button>
        </div>
        <div class="ct-theme-status-note" id="brdThemeStatusText">Active: <?= ucfirst($brdThemeCur) ?> Mode</div>
    </div>
</section>

<div class="brd-two-col-split" style="align-items:start;">
    <article class="brd-card">
        <div class="brd-card-header">
            <div style="display:flex;align-items:center;gap:14px;">
                <img src="<?= htmlspecialchars($bLogo) ?>" data-fallback="<?= htmlspecialchars($bLogoSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="Brand Logo" style="width:62px;height:62px;border-radius:14px;object-fit:cover;border:2px solid var(--brd-gold);">
                <div>
                    <h2 class="brd-card-title"><?= htmlspecialchars($user['name'] ?? 'Brand Partner') ?></h2>
                    <p class="brd-card-sub"><?= htmlspecialchars($user['email'] ?? '') ?> &bull; <?= htmlspecialchars($user['handle'] ?? '') ?></p>
                </div>
            </div>
        </div>

        <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=profile" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:14px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="brand_action" value="update_profile">

            <div class="brd-form-grid-2">
                <div>
                    <label class="brd-label">Brand / Company Name *</label>
                    <input type="text" name="name" required value="<?= htmlspecialchars($user['name'] ?? '') ?>" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">Brand Handle</label>
                    <input type="text" name="handle" value="<?= htmlspecialchars($user['handle'] ?? '') ?>" class="brd-input">
                </div>
            </div>

            <div class="brd-form-grid-2">
                <div>
                    <label class="brd-label">Industry</label>
                    <input type="text" name="industry" value="<?= htmlspecialchars($user['industry'] ?? '') ?>" placeholder="e.g. Consumer Electronics & Audio" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">Primary Platform</label>
                    <select name="platform" class="brd-select">
                        <?php foreach (['multi' => 'Multi-Platform', 'youtube' => 'YouTube', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'linkedin' => 'LinkedIn'] as $pk => $pl): ?>
                        <option value="<?= $pk ?>" <?= ($user['platform'] ?? 'multi') === $pk ? 'selected' : '' ?>><?= $pl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="brd-form-grid-2">
                <div>
                    <label class="brd-label">Company Website</label>
                    <input type="text" name="website" value="<?= htmlspecialchars($user['website'] ?? '') ?>" placeholder="https://yourbrand.com" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">Contact Phone / Desk</label>
                    <input type="text" name="contact_phone" value="<?= htmlspecialchars($user['contact_phone'] ?? '') ?>" placeholder="+91 80 0000 0000" class="brd-input">
                </div>
            </div>

            <div>
                <label class="brd-label">Company Description</label>
                <textarea name="bio" rows="3" class="brd-textarea"><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
            </div>

            <div>
                <label class="brd-label">Upload New Brand Logo (PNG/JPG/WEBP)</label>
                <input type="file" name="brand_logo" accept="image/png,image/jpeg,image/webp" class="brd-input">
            </div>

            <div class="brd-form-grid-2">
                <div>
                    <label class="brd-label">Instagram URL</label>
                    <input type="text" name="social_instagram" value="<?= htmlspecialchars($socials['instagram'] ?? '') ?>" placeholder="https://instagram.com/brand" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">YouTube URL</label>
                    <input type="text" name="social_youtube" value="<?= htmlspecialchars($socials['youtube'] ?? '') ?>" placeholder="https://youtube.com/@brand" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">X (Twitter) URL</label>
                    <input type="text" name="social_x" value="<?= htmlspecialchars($socials['x'] ?? '') ?>" placeholder="https://x.com/brand" class="brd-input">
                </div>
                <div>
                    <label class="brd-label">LinkedIn URL</label>
                    <input type="text" name="social_linkedin" value="<?= htmlspecialchars($socials['linkedin'] ?? '') ?>" placeholder="https://linkedin.com/company/brand" class="brd-input">
                </div>
            </div>

            <button type="submit" class="brd-btn-gold" style="align-self:flex-start;padding:10px 22px;">Save Brand Profile</button>
        </form>
    </article>

    <article class="brd-card">
        <div class="brd-card-header">
            <div>
                <h2 class="brd-card-title">Security &amp; Change Password</h2>
                <p class="brd-card-sub">Update credentials for <?= htmlspecialchars($user['email'] ?? '') ?></p>
            </div>
        </div>
        <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=profile" style="display:flex;flex-direction:column;gap:12px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="brand_action" value="change_password">
            <div>
                <label class="brd-label">Current Password *</label>
                <input type="password" name="current_password" required class="brd-input">
            </div>
            <div>
                <label class="brd-label">New Password (min 6 characters) *</label>
                <input type="password" name="new_password" required minlength="6" class="brd-input">
            </div>
            <div>
                <label class="brd-label">Confirm New Password *</label>
                <input type="password" name="confirm_password" required minlength="6" class="brd-input">
            </div>
            <button type="submit" class="brd-btn-navy">Update Account Password</button>
        </form>
    </article>
</div>
<?php require __DIR__ . '/bank_accounts_section.php'; ?>
<?php endif; ?>
