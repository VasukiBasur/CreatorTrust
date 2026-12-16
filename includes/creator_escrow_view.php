<?php
/**
 * CreatorTrust — Creator Earnings & Escrow View
 * Scoped strictly to logged-in creator ($user['id']).
 * Renders inside escrow.php when $role === 'creator'.
 */

$creatorId = (int)$user['id'];
$baseUrl = BASE_URL;
$escrowData = DemoDataService::getCreatorEscrowData($creatorId);
$cMetrics = $escrowData['metrics'];
$cTransactions = $escrowData['transactions'];
?>

<div class="crt-module-header">
    <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="crt-emoji-badge gold">💰 Creator Earnings</span>
            <span class="crt-emoji-badge green">🛡️ Simulated Escrow Ledger</span>
        </div>
        <h1 class="crt-module-title">Earnings &amp; Escrow</h1>
        <p class="crt-module-sub">
            Escrow payouts and held contract milestones strictly scoped to your collaborations.
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/contracts.php" class="crt-btn-outline">My Contracts</a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-outline">🤝 My Collaborations</a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&section=deliverables" class="crt-btn-gold">📸 Submit Deliverables</a>
    </div>
</div>

<!-- Creator Wallet, Withdraw Amount Button, Confirmation Modal & Withdrawal History -->
<?php
    $wdSummary = DemoDataService::getCreatorWithdrawalSummary($creatorId);
    $wdPostTarget = $baseUrl . '/escrow.php#crt-withdrawal-section';
    require __DIR__ . '/creator_withdrawal_section.php';
?>

<!-- Read-Only Escrow Custody Banner -->
<div class="crt-escrow-readonly-banner">
    <div>
        <strong>🛡️ Read-Only Escrow Custody</strong>
        <p>Track agreed amounts, funds held in escrow, pending payments, and released settlements. Escrow release is authorized solely by Brand Sponsors or Platform Administrators.</p>
    </div>
    <a href="<?= $baseUrl ?>/contracts.php" class="crt-btn-navy" style="padding:7px 14px;min-height:34px;font-size:0.78rem;">View My Contracts</a>
</div>

<!-- Creator Earnings & Escrow KPI Strip -->
<section class="crt-kpi-grid" aria-label="Creator Escrow Summary" style="margin-bottom:24px;">
    <div class="crt-kpi-card gold-accent">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="12" y="20" width="40" height="26" rx="6"/><circle cx="32" cy="33" r="6"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">💰 Total Earnings</span>
            <div class="crt-kpi-icon gold" style="font-size:1.1rem;">₹</div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (float)$cMetrics['released_earnings'] ?>" data-crt-currency="1">
                <?= formatINR((float)$cMetrics['released_earnings']) ?>
            </div>
            <div class="crt-kpi-sub">Cumulative verified earnings settled</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="32" cy="34" r="18"/><polyline points="32 24 32 34 40 38"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">⏱️ Pending Payments</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (float)$cMetrics['pending_clearance'] ?>" data-crt-currency="1">
                <?= formatINR((float)$cMetrics['pending_clearance']) ?>
            </div>
            <div class="crt-kpi-sub">Ready for release or awaiting deposit</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M32 10L48 16.5V30.5C48 41.5 41 50.2 32 54C23 50.2 16 41.5 16 30.5V16.5L32 10Z"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">🛡️ Funds Held in Escrow</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (float)$cMetrics['held_in_escrow'] ?>" data-crt-currency="1">
                <?= formatINR((float)$cMetrics['held_in_escrow']) ?>
            </div>
            <div class="crt-kpi-sub">Locked during content production &amp; checks</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <svg class="crt-kpi-doodle-corner" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M32 10l6 12 13 2-9 9 2 13-12-6-12 6 2-13-9-9 13-2 6-12z"/></svg>
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">✨ Released Payments</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)($cMetrics['released_count'] ?? 0) ?>">
                <?= (int)($cMetrics['released_count'] ?? 0) ?>
            </div>
            <div class="crt-kpi-sub">Settled payouts &bull; <?= (int)$cMetrics['transaction_count'] ?> ledger entries</div>
        </div>
    </div>
</section>

<!-- Payment Milestones & Retention Schedule (Creator Read-Only) -->
<?php $campMilestones = $cMetrics['campaign_milestones'] ?? []; if (!empty($campMilestones)): ?>
<section class="crt-table-card" style="margin-bottom:24px;padding:18px 20px;">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
        <div>
            <h2 style="margin:0;font-size:1.05rem;color:var(--crt-navy);">Agreed Payment Milestones &amp; Expected Release Dates</h2>
            <p style="margin:2px 0 0;font-size:0.82rem;color:var(--crt-muted);">
                Track stage-by-stage simulated escrow payouts and required post retention progress per campaign.
                <?php if (!empty($cMetrics['next_milestone'])): ?>
                    <strong style="color:var(--crt-navy);">Next Milestone:</strong> <?= htmlspecialchars((string)$cMetrics['next_milestone']['title']) ?>
                    (<?= formatINR((float)$cMetrics['next_milestone']['amount']) ?>)
                <?php endif; ?>
            </p>
        </div>
        <span class="crt-status-badge held"><?= count($campMilestones) ?> Collaborations</span>
    </div>
    <div class="crt-table-scroll">
        <table class="crt-data-table" style="font-size:0.8rem;">
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Total / Released / Pending</th>
                    <th>Stage 1 / Stage 2 / Stage 3 Milestones</th>
                    <th>Retention Progress</th>
                    <th>Next Expected Date</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($campMilestones as $cm):
                    $cObj = $cm['campaign'] ?? [];
                    $rt = $cm['retention_tracker'] ?? [];
                    $msRows = $cm['milestones'] ?? [];
                ?>
                <tr>
                    <td>
                        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)($cObj['id'] ?? 0) ?>" style="font-weight:700;color:var(--crt-navy);text-decoration:none;"><?= htmlspecialchars(crtDisplayTitle((string)($cObj['title'] ?? 'Campaign'))) ?></a>
                        <div style="font-size:0.73rem;color:var(--crt-muted);"><?= htmlspecialchars(ucfirst((string)($cObj['platform'] ?? 'Social'))) ?></div>
                    </td>
                    <td style="font-family:var(--font-mono);">
                        <div>Gross: <strong><?= formatINR((float)($cm['total_budget'] ?? 0)) ?></strong></div>
                        <div style="font-size:0.72rem;color:#64748B;">Net Payout (<?= number_format(100 - (float)($cm['commission_pct'] ?? 10), 0) ?>%): <strong><?= formatINR((float)($cm['net_creator_payout'] ?? 0)) ?></strong></div>
                        <div style="color:#15803D;">Released Net: <strong><?= formatINR((float)($cm['released_net_amount'] ?? $cm['released_amount'] ?? 0)) ?></strong></div>
                    </td>
                    <td>
                        <?php foreach ($msRows as $mItem):
                            $mst = strtoupper((string)($mItem['status'] ?? 'PENDING'));
                        ?>
                        <div style="font-size:0.74rem;margin-bottom:3px;">
                            S<?= (int)$mItem['milestone_order'] ?> (<?= number_format((float)$mItem['percentage'], 0) ?>%):
                            <strong style="font-family:var(--font-mono);"><?= formatINR((float)$mItem['amount']) ?></strong>
                            &ndash; <span style="font-weight:700;color:<?= $mst === 'RELEASED' ? '#15803D' : ($mst === 'ELIGIBLE' ? '#1D4ED8' : '#92400E') ?>;"><?= htmlspecialchars($mst) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </td>
                    <td style="font-size:0.75rem;">
                        <?= (int)($rt['days_completed'] ?? 0) ?> / <?= (int)($rt['required_days'] ?? 0) ?> days
                        <div style="color:var(--crt-muted);"><?= htmlspecialchars((string)($rt['status_label'] ?? 'Pending')) ?></div>
                    </td>
                    <td style="font-size:0.77rem;font-family:var(--font-mono);">
                        <?= !empty($cm['expected_release_date']) ? date('M d, Y', strtotime((string)$cm['expected_release_date'])) : '—' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<!-- Transactions Section -->
<?php if (empty($cTransactions)): ?>
<div class="crt-rich-empty">
    <div class="crt-rich-empty-illustration">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <rect x="2" y="5" width="20" height="14" rx="2"></rect><line x1="2" y1="10" x2="22" y2="10"></line>
        </svg>
    </div>
    <h3>No Escrow Transactions Recorded</h3>
    <p>When a brand funds a sponsorship collaboration assigned to you, every escrow deposit and payout will appear here.</p>
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">Discover Campaigns</a>
</div>
<?php else: ?>
<div data-crt-collection="creator_escrow_transactions" data-crt-per-page="15" data-crt-total-db="<?= count($cTransactions) ?>">
    <div class="crt-view-toolbar">
        <div class="crt-toolbar-left">
            <div class="crt-search-field">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                <input type="text" data-crt-search placeholder="Search reference ID, campaign, brand, or type...">
            </div>
            <select data-crt-status-filter class="crt-filter-select">
                <option value="all">All Statuses</option>
                <option value="awaiting-payment">Awaiting Brand Payment</option>
                <option value="approved">Published</option>
                <option value="funds-held">Funds Held</option>
                <option value="content-submitted">Content Submitted</option>
                <option value="verifying">Verifying</option>
                <option value="ready-for-release">Ready for Release</option>
                <option value="settled">Settled</option>
                <option value="failed">Payment Failed</option>
                <option value="refunded">Refunded</option>
            </select>
        </div>
        <div class="crt-toolbar-right">
            <span data-crt-count-label style="font-size:0.8rem;color:var(--crt-muted);font-weight:600;"></span>
            <div class="crt-view-switcher">
                <button type="button" class="crt-view-btn active" data-crt-view-btn="card">Card View</button>
                <button type="button" class="crt-view-btn" data-crt-view-btn="table">Table View</button>
            </div>
        </div>
    </div>

    <div data-crt-filtered-empty hidden class="crt-rich-empty" style="margin-bottom:18px;">
        <h3>No Transactions Match Filter</h3>
        <p>Clear your search query or select All Statuses.</p>
    </div>

    <!-- CARD VIEW -->
    <div class="crt-view-pane" data-crt-pane="card">
        <div class="crt-cards-grid">
            <?php foreach ($cTransactions as $tx):
                $tStatus = strtoupper((string)($tx['status'] ?? 'HELD'));
                $eInfo = $tx['escrow_status_info'] ?? DemoDataService::mapCreatorEscrowStatus((string)($tx['campaign_status'] ?? ''), $tStatus, (string)($tx['transaction_type'] ?? ''));
                $tStatusKey = (string)($eInfo['key'] ?? strtolower($tStatus));
                $tStatusLabel = (string)($eInfo['label'] ?? ucfirst(strtolower($tStatus)));
                $filterTokens = trim($tStatusKey . ' ' . strtolower($tStatus));
                $bName = crtDisplayBrandName((string)($tx['brand_name'] ?? 'Brand Partner'));
                $cTitle = crtDisplayTitle((string)($tx['campaign_title'] ?? 'Sponsorship Escrow'));
                $bAvatar = crtAvatarUrl($tx['brand_avatar'] ?? '', $bName, (int)($tx['brand_id'] ?? $tx['campaign_id'] ?? 1), $baseUrl);
                $bSvg = crtAvatarSvg($bName, (int)($tx['brand_id'] ?? $tx['campaign_id'] ?? 1));
                $txTypeLabel = ucwords(strtolower(str_replace('_', ' ', (string)($tx['transaction_type'] ?? 'Escrow'))));
                $dateStr = !empty($tx['created_at']) ? date('M d, Y H:i', strtotime($tx['created_at'])) : 'Recent';
                $notesClean = crtDisplayCopy((string)($tx['notes'] ?? 'Escrow ledger record.'), 'CreatorTrust milestone escrow ledger entry.');
                $refClean = str_ireplace('ESC-DEMO-', 'ESC-CT-', (string)($tx['reference_code'] ?? ('TX-' . $tx['id'])));
                $searchBlob = strtolower($refClean . ' ' . $cTitle . ' ' . $bName . ' ' . $txTypeLabel . ' ' . $tStatusLabel);
                $txPayload = json_encode([
                    'id' => (int)$tx['id'],
                    'campaign_id' => (int)$tx['campaign_id'],
                    'reference' => $refClean,
                    'campaign' => $cTitle,
                    'brand' => $bName,
                    'type' => $txTypeLabel,
                    'amount' => formatINR((float)($tx['amount'] ?? 0)),
                    'status' => $tStatusLabel,
                    'statusKey' => $tStatusKey,
                    'date' => $dateStr,
                    'notes' => $notesClean,
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <article class="crt-entity-card" data-crt-item data-status="<?= htmlspecialchars($filterTokens) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                <div>
                    <div class="crt-entity-head">
                        <div class="crt-entity-identity">
                            <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo">
                            <div>
                                <div style="font-size:0.75rem;font-weight:700;color:#475569;"><?= htmlspecialchars($bName) ?></div>
                                <h3 class="crt-entity-title"><?= htmlspecialchars($cTitle) ?></h3>
                                <p class="crt-entity-sub">
                                    Ref: <strong><?= htmlspecialchars($refClean) ?></strong>
                                </p>
                            </div>
                        </div>
                        <span class="crt-status-badge <?= htmlspecialchars($tStatusKey) ?>"><?= htmlspecialchars($tStatusLabel) ?></span>
                    </div>
                    <p class="crt-entity-quote" style="margin-top:12px;">
                        <strong><?= htmlspecialchars($txTypeLabel) ?>:</strong> <?= htmlspecialchars($notesClean) ?>
                    </p>
                </div>
                <div>
                    <div class="crt-entity-metrics" style="margin-bottom:12px;">
                        <div>
                            <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Amount</div>
                            <div class="crt-money-val"><?= formatINR((float)($tx['amount'] ?? 0)) ?></div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Timestamp</div>
                            <div style="font-size:0.78rem;font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($dateStr) ?></div>
                        </div>
                    </div>
                    <div class="crt-entity-actions">
                        <button type="button" class="crt-btn-outline" data-crt-tx-detail='<?= htmlspecialchars($txPayload, ENT_QUOTES, 'UTF-8') ?>'>
                            Transaction Details
                        </button>
                        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$tx['campaign_id'] ?>" class="crt-btn-navy" style="margin-left:auto;">
                            View Contract
                        </a>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- TABLE VIEW -->
    <div class="crt-view-pane" data-crt-pane="table" hidden>
        <div class="crt-table-card">
            <div class="crt-table-scroll">
                <table class="crt-data-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Campaign &amp; Brand</th>
                            <th>Type</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cTransactions as $tx):
                            $tStatus = strtoupper((string)($tx['status'] ?? 'HELD'));
                            $eInfo = $tx['escrow_status_info'] ?? DemoDataService::mapCreatorEscrowStatus((string)($tx['campaign_status'] ?? ''), $tStatus, (string)($tx['transaction_type'] ?? ''));
                            $tStatusKey = (string)($eInfo['key'] ?? strtolower($tStatus));
                            $tStatusLabel = (string)($eInfo['label'] ?? ucfirst(strtolower($tStatus)));
                            $filterTokens = trim($tStatusKey . ' ' . strtolower($tStatus));
                            $bName = crtDisplayBrandName((string)($tx['brand_name'] ?? 'Brand Partner'));
                            $cTitle = crtDisplayTitle((string)($tx['campaign_title'] ?? 'Sponsorship Escrow'));
                            $txTypeLabel = ucwords(strtolower(str_replace('_', ' ', (string)($tx['transaction_type'] ?? 'Escrow'))));
                            $dateStr = !empty($tx['created_at']) ? date('M d, Y H:i', strtotime($tx['created_at'])) : 'Recent';
                            $notesClean = crtDisplayCopy((string)($tx['notes'] ?? 'Escrow ledger record.'), 'CreatorTrust milestone escrow ledger entry.');
                            $refClean = str_ireplace('ESC-DEMO-', 'ESC-CT-', (string)($tx['reference_code'] ?? ('TX-' . $tx['id'])));
                            $searchBlob = strtolower($refClean . ' ' . $cTitle . ' ' . $bName . ' ' . $txTypeLabel . ' ' . $tStatusLabel);
                            $txPayload = json_encode([
                                'id' => (int)$tx['id'],
                                'campaign_id' => (int)$tx['campaign_id'],
                                'reference' => $refClean,
                                'campaign' => $cTitle,
                                'brand' => $bName,
                                'type' => $txTypeLabel,
                                'amount' => formatINR((float)($tx['amount'] ?? 0)),
                                'status' => $tStatusLabel,
                                'statusKey' => $tStatusKey,
                                'date' => $dateStr,
                                'notes' => $notesClean,
                            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                        ?>
                        <tr data-crt-item data-status="<?= htmlspecialchars($filterTokens) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                            <td style="font-family:var(--font-mono);font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($refClean) ?></td>
                            <td>
                                <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($cTitle) ?></div>
                                <div style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($bName) ?></div>
                            </td>
                            <td style="font-size:0.8rem;"><?= htmlspecialchars($txTypeLabel) ?></td>
                            <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($tx['amount'] ?? 0)) ?></td>
                            <td><span class="crt-status-badge <?= htmlspecialchars($tStatusKey) ?>"><?= htmlspecialchars($tStatusLabel) ?></span></td>
                            <td style="font-size:0.78rem;color:var(--crt-muted);"><?= htmlspecialchars($dateStr) ?></td>
                            <td>
                                <button type="button" class="crt-btn-outline" style="padding:6px 10px;min-height:32px;font-size:0.76rem;" data-crt-tx-detail='<?= htmlspecialchars($txPayload, ENT_QUOTES, 'UTF-8') ?>'>Transaction Details</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="crt-pagination" data-crt-pagination hidden></div>
</div>
<?php endif; ?>

<!-- Transaction Details Modal -->
<div id="crtTxDetailModal" data-base-url="<?= htmlspecialchars($baseUrl) ?>" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtTxModalTitle">
    <div class="crt-modal">
        <div class="crt-modal-head">
            <h3 id="crtTxModalTitle">Escrow Transaction Details</h3>
            <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="crt-modal-body">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                <h4 id="crtTxCampaign" style="margin:0;font-size:1.08rem;color:var(--crt-navy);"></h4>
                <span id="crtTxStatus" class="crt-status-badge held"></span>
            </div>
            <div class="crt-detail-grid">
                <div class="crt-detail-box"><div class="crt-detail-label">Reference Code</div><div class="crt-detail-val" id="crtTxRef" style="font-family:var(--font-mono);"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Amount</div><div class="crt-detail-val" id="crtTxAmount" style="font-family:var(--font-mono);"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Brand Counterparty</div><div class="crt-detail-val" id="crtTxBrand"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Transaction Type</div><div class="crt-detail-val" id="crtTxType"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Recorded Date</div><div class="crt-detail-val" id="crtTxDate"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Ledger Entry ID</div><div class="crt-detail-val" id="crtTxId"></div></div>
            </div>
            <div class="crt-detail-box">
                <div class="crt-detail-label">Escrow Ledger Notes</div>
                <p id="crtTxNotes" style="margin:4px 0 0;font-size:0.86rem;line-height:1.5;color:var(--crt-text);"></p>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="crt-btn-outline" data-crt-close-modal>Close</button>
                <a id="crtTxContractLink" href="<?= $baseUrl ?>/contracts.php" class="crt-btn-navy">View Campaign Contract</a>
            </div>
        </div>
    </div>
</div>
