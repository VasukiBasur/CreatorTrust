<?php
/**
 * CreatorTrust — Creator My Contracts View (Directory & Full Contract Detail)
 * Strictly scoped to logged-in creator ($user['id']).
 * Renders inside contracts.php when $role === 'creator'.
 * Read-only escrow visibility: zero escrow release or status mutation controls.
 */

$creatorId = (int)$user['id'];
$baseUrl = BASE_URL;
$requestedContractId = (int)($_GET['id'] ?? $_GET['campaign_id'] ?? 0);

if ($requestedContractId > 0):
    $contract = DemoDataService::getCreatorContractById($creatorId, $requestedContractId);
    if (!$contract):
?>
<div class="crt-module-header">
    <div>
        <h1 class="crt-module-title">Contract Not Found</h1>
        <p class="crt-module-sub">This contract could not be loaded or is not assigned to your creator account.</p>
    </div>
    <a href="<?= $baseUrl ?>/contracts.php" class="crt-btn-navy">&larr; Back to My Contracts</a>
</div>
<div class="crt-rich-empty">
    <div class="crt-rich-empty-illustration">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
        </svg>
    </div>
    <h3>Contract Access Restricted</h3>
    <p>Only contracts belonging to your creator workspace can be inspected in My Contracts.</p>
    <a href="<?= $baseUrl ?>/contracts.php" class="crt-btn-gold">Return to My Contracts</a>
</div>
<?php
        return;
    endif;

    $cCode = (string)($contract['contract_code'] ?? ('CT-CNT-' . str_pad((string)$requestedContractId, 4, '0', STR_PAD_LEFT)));
    $bName = crtDisplayBrandName((string)($contract['brand_name'] ?? 'Brand Partner'));
    $cTitle = crtDisplayTitle((string)($contract['title'] ?? 'Sponsorship Contract'));
    $bAvatar = crtAvatarUrl($contract['brand_avatar'] ?? '', $bName, (int)($contract['brand_id'] ?? $requestedContractId), $baseUrl);
    $bSvg = crtAvatarSvg($bName, (int)($contract['brand_id'] ?? $requestedContractId));
    $cAvatar = crtAvatarUrl($contract['creator_avatar'] ?? $user['avatar_url'] ?? '', (string)($contract['creator_name'] ?? $user['name'] ?? 'Creator'), $creatorId, $baseUrl);
    $cSvg = crtAvatarSvg((string)($contract['creator_name'] ?? $user['name'] ?? 'Creator'), $creatorId);
    $cThumb = crtCampaignThumb($contract, $baseUrl);
    $cDescr = crtDisplayCopy(
        (string)($contract['description'] ?? ''),
        'Collaborate with ' . $bName . ' on a ' . ($contract['deliverable_type'] ?? 'sponsored deliverable') . ' for ' . ($contract['category'] ?? 'brand') . ' audiences.'
    );
    $escrowInfo = $contract['escrow_status_info'] ?? ['key' => 'funds-held', 'label' => 'Funds Held'];
    $delivInfo = $contract['deliverable_status_info'] ?? ['key' => 'pending-submission', 'label' => 'Pending Submission'];
    $cStatInfo = $contract['contract_status_info'] ?? ['key' => 'active', 'label' => 'Active'];
    $escrowRef = str_ireplace('ESC-DEMO-', 'ESC-CT-', (string)($contract['escrow_reference'] ?? ('ESC-2026-' . str_pad((string)$requestedContractId, 6, '0', STR_PAD_LEFT))));
    $startDate = !empty($contract['contract_start_date']) ? date('M d, Y', strtotime((string)$contract['contract_start_date'])) : 'Pending Start';
    $deadlineDate = !empty($contract['deadline']) ? date('M d, Y', strtotime((string)$contract['deadline'])) : 'Flexible';
    $agreedAmount = (float)($contract['agreed_amount'] ?? $contract['budget'] ?? 0);
    $retentionHrs = (int)($contract['retention_hours'] ?? 24);
    $passedChecks = (int)($contract['verified_checks'] ?? 0);
    $totalChecks = max(1, (int)($contract['total_checks'] ?? 3));
    $pct = (int)($contract['progress_percentage'] ?? 0);
    $rawStatus = strtoupper((string)($contract['status'] ?? 'FUNDS_HELD'));
    $delivRevSt = strtoupper((string)($contract['brand_review_status'] ?? ''));
    $hasOpenResubmit = empty($contract['content_url']) || in_array($delivRevSt, ['REJECTED', 'REVISION_REQUESTED'], true);
    $canSubmitDeliverable = ((int)($contract['selected_creator_id'] ?? 0) === $creatorId)
        && in_array($rawStatus, ['FUNDS_HELD', 'REVIEW_REQUIRED', 'VERIFYING'], true)
        && $hasOpenResubmit;
    $isAwaitingPayment = ($rawStatus === 'AWAITING_PAYMENT');
    $canRaiseDispute = ((int)($contract['selected_creator_id'] ?? 0) === $creatorId)
        && in_array($rawStatus, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'REVIEW_REQUIRED'], true);
    $vLogs = $contract['verification_logs'] ?? [];
    $msList = $contract['milestones'] ?? [];
    $msSummary = $contract['milestone_summary'] ?? [];
    $retTracker = $contract['retention_tracker'] ?? [];
    $snapHistory = $contract['verification_snapshots'] ?? [];
    $daysToDeadline = $contract['days_to_deadline'] ?? null;
    $retentionDaysReq = (int)($contract['retention_days'] ?? 0);
    $msReleasedAmt = (float)($msSummary['released_amount'] ?? 0);
    $msPendingAmt = (float)($msSummary['pending_total'] ?? $agreedAmount);
    $msNext = $msSummary['next_milestone'] ?? null;
    $msExpectedDate = !empty($msSummary['expected_release_date']) ? date('M d, Y', strtotime((string)$msSummary['expected_release_date'])) : $deadlineDate;

    $lifecycleStages = [
        'APPROVED' => 'Published',
        'AWAITING_PAYMENT' => 'Awaiting Payment',
        'FUNDS_HELD' => 'Funds Held',
        'CONTENT_SUBMITTED' => 'Content Submitted',
        'VERIFYING' => 'Verifying',
        'READY_FOR_RELEASE' => 'Ready for Release',
        'SETTLED' => 'Settled',
    ];
    $stageKeys = array_keys($lifecycleStages);
    $curStageIdx = array_search($rawStatus, $stageKeys, true);
    if ($rawStatus === 'OFFERED' || $rawStatus === 'ACCEPTED') {
        $curStageIdx = 1;
    } elseif ($curStageIdx === false) {
        $curStageIdx = 2;
    }
?>

<div class="crt-module-header crt-no-print">
    <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px;">
            <a href="<?= $baseUrl ?>/contracts.php" class="crt-link-more" style="font-size:0.84rem;">&larr; Back to My Contracts</a>
            <span style="color:#CBD5E1;">|</span>
            <span style="font-family:var(--font-mono);font-size:0.82rem;font-weight:800;color:var(--crt-navy);background:#FEF3C7;padding:3px 10px;border-radius:999px;border:1px solid #FDE68A;">
                <?= htmlspecialchars($cCode) ?>
            </span>
        </div>
        <h1 class="crt-module-title"><?= htmlspecialchars($cTitle) ?></h1>
        <p class="crt-module-sub">
            Formal sponsorship collaboration contract between <?= htmlspecialchars($bName) ?> and <?= htmlspecialchars((string)($contract['creator_name'] ?? $user['name'] ?? 'Creator')) ?>.
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <?php if ($canSubmitDeliverable): ?>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;section=deliverables" class="crt-btn-gold">
            Submit Deliverable
        </a>
        <?php elseif (!empty($isAwaitingPayment)): ?>
        <span class="crt-status-badge pending">Awaiting Brand Escrow Payment</span>
        <?php endif; ?>
        <button type="button" class="crt-btn-outline" onclick="window.print()">
            Print / Save PDF
        </button>
        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$requestedContractId ?>&amp;download=1" class="crt-btn-navy">
            Download Contract
        </a>
    </div>
</div>

<!-- Read-Only Escrow Custody Banner -->
<div class="crt-escrow-readonly-banner crt-no-print">
    <div>
        <strong>Read-Only Escrow Monitoring</strong>
        <p>You can review agreed terms, submit your deliverable link, and monitor verification &amp; escrow status. Fund release is authorized exclusively by the Brand Sponsor or Platform Admin.</p>
    </div>
    <span class="crt-status-badge <?= htmlspecialchars($escrowInfo['key']) ?>">
        Escrow: <?= htmlspecialchars($escrowInfo['label']) ?>
    </span>
</div>

<!-- Contract Summary & Parties -->
<section class="crt-contract-sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;border-bottom:1px solid #E2E8F0;padding-bottom:18px;margin-bottom:20px;">
        <div style="display:flex;align-items:center;gap:14px;flex:1;min-width:260px;">
            <img src="<?= htmlspecialchars($cThumb) ?>" alt="<?= htmlspecialchars($cTitle) ?>" style="width:96px;height:56px;object-fit:cover;border-radius:10px;border:1px solid #E2E8F0;flex-shrink:0;">
            <div>
                <div style="font-size:0.74rem;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;color:#64748B;">
                    <?= htmlspecialchars((string)($contract['category'] ?? 'Sponsorship')) ?> &bull; <?= htmlspecialchars(ucfirst((string)($contract['platform'] ?? 'Social'))) ?>
                </div>
                <h2 style="margin:2px 0 6px;font-size:1.25rem;color:var(--crt-navy);"><?= htmlspecialchars($cTitle) ?></h2>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <span class="crt-status-badge <?= htmlspecialchars($cStatInfo['key']) ?>">Contract: <?= htmlspecialchars($cStatInfo['label']) ?></span>
                    <span class="crt-status-badge <?= htmlspecialchars($delivInfo['key']) ?>">Deliverable: <?= htmlspecialchars($delivInfo['label']) ?></span>
                    <span class="crt-status-badge <?= htmlspecialchars($escrowInfo['key']) ?>">Escrow: <?= htmlspecialchars($escrowInfo['label']) ?></span>
                </div>
            </div>
        </div>
        <div style="background:#F4F8FF;border:1px solid #DCE7F7;border-radius:12px;padding:14px 20px;text-align:right;min-width:210px;">
            <div style="font-size:0.7rem;text-transform:uppercase;color:#64748B;font-weight:700;">Agreed Contract Amount</div>
            <div style="font-size:1.65rem;font-weight:800;color:var(--crt-navy);font-family:var(--font-mono);margin:2px 0;">
                <?= formatINR($agreedAmount) ?>
            </div>
            <div style="font-size:0.74rem;color:#475569;font-family:var(--font-mono);">Ref: <?= htmlspecialchars($escrowRef) ?></div>
        </div>
    </div>

    <!-- Brand & Creator Information -->
    <div class="crt-contract-two-col" style="margin-bottom:20px;">
        <div class="crt-party-card">
            <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.05em;color:#64748B;font-weight:800;margin-bottom:10px;">Brand Sponsor Information</div>
            <div style="display:flex;align-items:center;gap:12px;">
                <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo" style="width:46px;height:46px;">
                <div>
                    <div style="font-weight:800;color:var(--crt-navy);font-size:1rem;"><?= htmlspecialchars($bName) ?></div>
                    <?php if (!empty($contract['brand_handle'])): ?>
                    <div style="font-size:0.8rem;color:#475569;"><?= htmlspecialchars((string)$contract['brand_handle']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($contract['brand_email'])): ?>
                    <div style="font-size:0.76rem;color:#64748B;"><?= htmlspecialchars((string)$contract['brand_email']) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="crt-party-card">
            <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.05em;color:#64748B;font-weight:800;margin-bottom:10px;">Assigned Creator Information</div>
            <div style="display:flex;align-items:center;gap:12px;">
                <img src="<?= htmlspecialchars($cAvatar) ?>" data-fallback="<?= htmlspecialchars($cSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars((string)($contract['creator_name'] ?? $user['name'] ?? 'Creator')) ?>" class="crt-avatar-img" style="width:46px;height:46px;">
                <div>
                    <div style="font-weight:800;color:var(--crt-navy);font-size:1rem;"><?= htmlspecialchars((string)($contract['creator_name'] ?? $user['name'] ?? 'Creator')) ?></div>
                    <?php if (!empty($contract['creator_handle']) || !empty($user['handle'])): ?>
                    <div style="font-size:0.8rem;color:#475569;"><?= htmlspecialchars((string)($contract['creator_handle'] ?? $user['handle'])) ?></div>
                    <?php endif; ?>
                    <div style="font-size:0.76rem;color:#64748B;">Primary Channel: <?= htmlspecialchars(ucfirst((string)($contract['creator_platform'] ?? $contract['platform'] ?? 'Social'))) ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Milestones & Timeline Metrics -->
    <div class="crt-contract-meta-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:20px;">
        <div class="crt-contract-meta-cell">
            <small>Contract ID</small>
            <span style="font-family:var(--font-mono);"><?= htmlspecialchars($cCode) ?></span>
        </div>
        <div class="crt-contract-meta-cell">
            <small>Start Date</small>
            <span><?= htmlspecialchars($startDate) ?></span>
        </div>
        <div class="crt-contract-meta-cell">
            <small>Deliverable Deadline</small>
            <span><?= htmlspecialchars($deadlineDate) ?> <?= $daysToDeadline !== null ? ($daysToDeadline >= 0 ? '(' . $daysToDeadline . 'd left)' : '(Past due)') : '' ?></span>
        </div>
        <div class="crt-contract-meta-cell">
            <small>Retention Period</small>
            <span><?= $retentionDaysReq > 0 ? ($retentionDaysReq . ' Days') : ($retentionHrs . ' Hours') ?></span>
        </div>
        <div class="crt-contract-meta-cell">
            <small>Released / Pending</small>
            <span style="font-family:var(--font-mono);"><?= formatINR($msReleasedAmt) ?> / <?= formatINR($msPendingAmt) ?></span>
        </div>
    </div>

    <!-- Collaboration Lifecycle Progress -->
    <div style="margin-bottom:22px;">
        <div style="font-size:0.76rem;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:#64748B;">
            Contract &amp; Escrow Milestones
        </div>
        <div class="crt-lifecycle-steps">
            <?php $stIdx = 0; foreach ($lifecycleStages as $stKey => $stLabel):
                $cls = ($stIdx === $curStageIdx) ? 'current' : ($stIdx < $curStageIdx ? 'done' : '');
                $stIdx++;
            ?>
            <div class="crt-lifecycle-step <?= $cls ?>"><?= htmlspecialchars($stLabel) ?></div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Description, Scope of Work & Deliverables -->
    <div class="crt-contract-two-col">
        <div class="crt-party-card">
            <div style="font-size:0.76rem;font-weight:800;text-transform:uppercase;color:var(--crt-navy);margin-bottom:8px;">
                Campaign Description &amp; Scope of Work
            </div>
            <p style="margin:0 0 12px;font-size:0.86rem;line-height:1.6;color:#334155;">
                <?= nl2br(htmlspecialchars($cDescr)) ?>
            </p>
            <div style="font-size:0.82rem;color:#334155;border-top:1px dashed #CBD5E1;padding-top:10px;">
                <div><strong>Required Deliverable:</strong> <?= htmlspecialchars((string)($contract['deliverable_type'] ?? 'Sponsored Deliverable')) ?></div>
                <div style="margin-top:4px;"><strong>Target Reach Tier:</strong> <?= htmlspecialchars((string)($contract['follower_range'] ?? 'Any')) ?></div>
            </div>
        </div>

        <div class="crt-party-card">
            <div style="font-size:0.76rem;font-weight:800;text-transform:uppercase;color:var(--crt-navy);margin-bottom:8px;">
                Content Requirements &amp; Deliverable Proof
            </div>
            <?php if (!empty($contract['requirements'])): ?>
            <p style="margin:0 0 12px;font-size:0.85rem;line-height:1.55;color:#334155;">
                <?= nl2br(htmlspecialchars((string)$contract['requirements'])) ?>
            </p>
            <?php else: ?>
            <p style="margin:0 0 12px;font-size:0.85rem;line-height:1.55;color:#475569;">
                Publish authentic branded content meeting platform disclosure rules and retain the live post uninterrupted for <?= $retentionHrs ?> hours.
            </p>
            <?php endif; ?>
            <div style="font-size:0.82rem;border-top:1px dashed #CBD5E1;padding-top:10px;">
                <strong>Submitted Deliverable URL:</strong>
                <?php if (!empty($contract['content_url'])): ?>
                    <div style="margin-top:4px;word-break:break-all;">
                        <a href="<?= htmlspecialchars((string)$contract['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);font-weight:700;text-decoration:underline;">
                            <?= htmlspecialchars((string)$contract['content_url']) ?> &nearr;
                        </a>
                    </div>
                <?php else: ?>
                    <span style="color:#64748B;">Not submitted yet</span>
                <?php endif; ?>
                <?php if (in_array($delivRevSt, ['REJECTED', 'REVISION_REQUESTED'], true)): ?>
                <div style="margin-top:10px;padding:10px 12px;border-radius:8px;background:rgba(220,38,38,0.08);border:1px solid rgba(220,38,38,0.28);font-size:0.8rem;">
                    <div style="font-weight:700;color:#DC2626;margin-bottom:3px;"><?= $delivRevSt === 'REJECTED' ? 'Rejected by Brand — Resubmission Required' : 'Corrections Requested by Brand' ?></div>
                    <div><strong>Reason:</strong> <?= htmlspecialchars((string)(($contract['rejection_reason'] ?? '') ?: ($contract['brand_review_notes'] ?? 'Please submit a corrected URL.'))) ?></div>
                    <?php if (!empty($contract['reviewed_at'])): ?>
                    <div style="font-size:0.74rem;color:#64748B;margin-top:2px;">Date: <?= date('M d, Y H:i', strtotime((string)$contract['reviewed_at'])) ?></div>
                    <?php endif; ?>
                    <div style="margin-top:8px;">
                        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$requestedContractId ?>" class="crt-btn-gold" style="padding:6px 12px;font-size:0.76rem;">Submit Corrected URL &rarr;</a>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- Verification Conditions & Read-Only Escrow Status -->
<div class="crt-contract-two-col" style="margin-bottom:22px;">
    <section class="crt-contract-sheet" style="margin-bottom:0;">
        <h3 style="margin:0 0 8px;font-size:1.05rem;color:var(--crt-navy);">Verification Conditions</h3>
        <p style="margin:0 0 14px;font-size:0.83rem;color:var(--crt-muted);line-height:1.5;">
            Deliverable URLs must remain publicly accessible via HTTPS on approved platforms across all scheduled retention checks (<?= $retentionHrs ?>-hour retention window).
        </p>
        <div class="crt-progress-wrap" style="margin-bottom:14px;">
            <div class="crt-progress-meta">
                <span>Retention Verification Progress</span>
                <span><?= $passedChecks ?> / <?= $totalChecks ?> Checks Passed</span>
            </div>
            <div class="crt-progress-track">
                <div class="crt-progress-fill" style="width:<?= $pct ?>%;"></div>
            </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;" class="crt-no-print">
            <?php if ($canSubmitDeliverable): ?>
            <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;section=deliverables" class="crt-btn-gold">Submit Deliverable Link</a>
            <?php endif; ?>
            <a href="<?= $baseUrl ?>/verification.php?campaign_id=<?= (int)$requestedContractId ?>" class="crt-btn-outline">Monitor Verification Center</a>
        </div>
    </section>

    <section class="crt-contract-sheet" style="margin-bottom:0;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;">
            <h3 style="margin:0;font-size:1.05rem;color:var(--crt-navy);">Escrow &amp; Settlement Status</h3>
            <span class="crt-status-badge <?= htmlspecialchars($escrowInfo['key']) ?>"><?= htmlspecialchars($escrowInfo['label']) ?></span>
        </div>
        <div style="display:flex;flex-direction:column;gap:10px;font-size:0.84rem;">
            <div class="crt-detail-box" style="display:flex;justify-content:space-between;padding:10px 12px;border-radius:9px;">
                <span style="color:var(--crt-muted);">Escrow Reference</span>
                <strong style="font-family:var(--font-mono);color:var(--crt-navy);"><?= htmlspecialchars($escrowRef) ?></strong>
            </div>
            <div class="crt-detail-box" style="display:flex;justify-content:space-between;padding:10px 12px;border-radius:9px;">
                <span style="color:var(--crt-muted);">Budget / Released / Pending</span>
                <strong style="font-family:var(--font-mono);color:var(--crt-navy);"><?= formatINR($agreedAmount) ?> / <?= formatINR($msReleasedAmt) ?> / <?= formatINR($msPendingAmt) ?></strong>
            </div>
            <div class="crt-detail-box" style="display:flex;justify-content:space-between;padding:10px 12px;border-radius:9px;">
                <span style="color:var(--crt-muted);">Next Milestone (Expected Release)</span>
                <strong style="color:var(--crt-navy);"><?= $msNext ? htmlspecialchars($msNext['title'] . ' — ' . $msExpectedDate) : 'All Milestones Settled' ?></strong>
            </div>
            <div class="crt-detail-box" style="display:flex;justify-content:space-between;padding:10px 12px;border-radius:9px;">
                <span style="color:var(--crt-muted);">Settlement Authority</span>
                <strong style="color:var(--crt-navy);">Brand Sponsor / Admin Only</strong>
            </div>
        </div>
        <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;" class="crt-no-print">
            <a href="<?= $baseUrl ?>/escrow.php" class="crt-btn-outline">View Transaction History</a>
            <?php if ($canRaiseDispute): ?>
            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$requestedContractId ?>#dispute" class="crt-btn-danger-outline">Raise / View Dispute</a>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Agreed Payment Milestones & Post Retention Tracker -->
<div class="crt-contract-two-col" style="margin-bottom:22px;">
    <section class="crt-contract-sheet" style="margin-bottom:0;">
        <h3 style="margin:0 0 10px;font-size:1.05rem;color:var(--crt-navy);">Agreed Payment Milestones</h3>
        <?php if (empty($msList)): ?>
            <p style="font-size:0.83rem;color:var(--crt-muted);margin:0;">Standard full-payout settlement applies upon verification completion.</p>
        <?php else: ?>
            <div class="crt-table-scroll">
                <table class="crt-data-table" style="font-size:0.8rem;">
                    <thead><tr><th>Milestone</th><th>%</th><th>Amount</th><th>Status</th><th>Expected / Released</th></tr></thead>
                    <tbody>
                        <?php foreach ($msList as $mRow):
                            $mst = strtoupper((string)($mRow['status'] ?? 'PENDING'));
                            $mKey = $mst === 'RELEASED' ? 'accepted' : ($mst === 'ELIGIBLE' ? 'verifying' : ($mst === 'CANCELLED' ? 'rejected' : 'pending'));
                        ?>
                        <tr>
                            <td>
                                <strong style="color:var(--crt-navy);"><?= htmlspecialchars((string)$mRow['title']) ?></strong>
                                <div style="font-size:0.73rem;color:var(--crt-muted);"><?= htmlspecialchars((string)($mRow['condition_label'] ?? '')) ?></div>
                            </td>
                            <td style="font-family:var(--font-mono);"><?= number_format((float)$mRow['percentage'], 0) ?>%</td>
                            <td style="font-family:var(--font-mono);font-weight:700;"><?= formatINR((float)$mRow['amount']) ?></td>
                            <td><span class="crt-status-badge <?= $mKey ?>"><?= htmlspecialchars($mst) ?></span></td>
                            <td style="font-size:0.76rem;color:var(--crt-muted);"><?= htmlspecialchars((string)($mRow['released_at_formatted'] ?? $mRow['expected_release_formatted'] ?? '—')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="crt-contract-sheet" style="margin-bottom:0;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;">
            <h3 style="margin:0;font-size:1.05rem;color:var(--crt-navy);">Post Retention Tracker</h3>
            <span class="crt-status-badge <?= htmlspecialchars(($retTracker['badge_class'] ?? '') === 'settled' ? 'accepted' : (($retTracker['badge_class'] ?? '') === 'rejected' ? 'rejected' : 'pending')) ?>">
                <?= htmlspecialchars($retTracker['status_label'] ?? 'Not Started') ?>
            </span>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:0.82rem;margin-bottom:12px;">
            <div class="crt-detail-box"><div class="crt-detail-label">Publication Date</div><div class="crt-detail-val"><?= htmlspecialchars((string)($retTracker['publication_date_formatted'] ?? 'Pending')) ?></div></div>
            <div class="crt-detail-box"><div class="crt-detail-label">Required Retention</div><div class="crt-detail-val"><?= (int)($retTracker['required_days'] ?? 0) ?> Days</div></div>
            <div class="crt-detail-box"><div class="crt-detail-label">Days Completed</div><div class="crt-detail-val"><?= (int)($retTracker['days_completed'] ?? 0) ?> Days</div></div>
            <div class="crt-detail-box"><div class="crt-detail-label">Days Remaining</div><div class="crt-detail-val"><?= (int)($retTracker['days_remaining'] ?? 0) ?> Days</div></div>
        </div>
        <div class="crt-progress-wrap">
            <div class="crt-progress-meta"><span>Retention Completion</span><span><?= (int)($retTracker['completion_pct'] ?? 0) ?>%</span></div>
            <div class="crt-progress-track"><div class="crt-progress-fill" style="width:<?= (int)($retTracker['completion_pct'] ?? 0) ?>%;"></div></div>
        </div>
    </section>
</div>

<!-- Verification History & Snapshots (8 Fields) -->
<?php if (!empty($snapHistory)): ?>
<section class="crt-contract-sheet">
    <h3 style="margin:0 0 12px;font-size:1.05rem;color:var(--crt-navy);">Verification History &amp; Snapshots</h3>
    <div class="crt-table-scroll">
        <table class="crt-data-table" style="font-size:0.79rem;">
            <thead>
                <tr>
                    <th>Campaign / Creator ID</th>
                    <th>Post URL</th>
                    <th>Checkpoint</th>
                    <th>Timestamp</th>
                    <th>Availability</th>
                    <th>Screenshot Path</th>
                    <th>Result</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($snapHistory as $sh): ?>
                <tr>
                    <td style="font-family:var(--font-mono);">#<?= (int)$sh['campaign_id'] ?> / #<?= (int)$sh['creator_id'] ?></td>
                    <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($sh['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);"><?= htmlspecialchars($sh['post_url']) ?></a></td>
                    <td style="font-weight:700;"><?= htmlspecialchars($sh['checkpoint']) ?></td>
                    <td style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($sh['verified_at_formatted']) ?></td>
                    <td><span class="crt-status-badge <?= $sh['availability_key'] === 'retained' ? 'accepted' : ($sh['availability_key'] === 'removed' ? 'rejected' : 'pending') ?>"><?= htmlspecialchars($sh['availability_status']) ?></span></td>
                    <td style="font-family:var(--font-mono);font-size:0.73rem;"><?= $sh['screenshot_path'] ? htmlspecialchars($sh['screenshot_path']) : 'No file' ?></td>
                    <td style="font-size:0.76rem;color:#334155;"><?= htmlspecialchars($sh['verification_result']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<!-- Verification Logs Audit Table if present -->
<?php if (!empty($vLogs)): ?>
<section class="crt-contract-sheet">
    <h3 style="margin:0 0 12px;font-size:1.05rem;color:var(--crt-navy);">Retention Verification Audit Trail</h3>
    <div class="crt-table-scroll">
        <table class="crt-data-table">
            <thead>
                <tr>
                    <th>Check Interval</th>
                    <th>Status</th>
                    <th>HTTP Code</th>
                    <th>Timestamp</th>
                    <th>Summary</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vLogs as $lg): ?>
                <tr>
                    <td style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars((string)($lg['scheduled_interval'] ?? ('Check #' . ($lg['check_number'] ?? 1)))) ?></td>
                    <td><span class="crt-status-badge <?= htmlspecialchars(strtolower((string)($lg['status'] ?? 'pending'))) ?>"><?= htmlspecialchars((string)($lg['status'] ?? 'PENDING')) ?></span></td>
                    <td style="font-family:var(--font-mono);"><?= !empty($lg['http_status_code']) ? (int)$lg['http_status_code'] : '&mdash;' ?></td>
                    <td style="font-size:0.8rem;color:var(--crt-muted);"><?= !empty($lg['executed_at']) ? date('M d, Y H:i', strtotime((string)$lg['executed_at'])) : 'Scheduled' ?></td>
                    <td style="font-size:0.82rem;color:#334155;"><?= htmlspecialchars((string)($lg['summary'] ?? $lg['response_summary'] ?? 'Retention check')) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<!-- Terms and Conditions -->
<section class="crt-contract-sheet">
    <h3 style="margin:0 0 10px;font-size:1.05rem;color:var(--crt-navy);">Contract Terms &amp; Conditions</h3>
    <ol style="margin:0;padding-left:18px;font-size:0.85rem;color:#334155;line-height:1.7;">
        <li><strong>Deliverable Quality &amp; Originality:</strong> Creator agrees to publish original branded content matching the agreed format (<?= htmlspecialchars((string)($contract['deliverable_type'] ?? 'Sponsored Deliverable')) ?>) and brand guidelines prior to <?= htmlspecialchars($deadlineDate) ?>.</li>
        <li><strong>Retention Compliance:</strong> Content must remain live, public, and unaltered for at least <strong><?= $retentionHrs ?> hours</strong> following deliverable submission while automated verification probes run.</li>
        <li><strong>Escrow Protection &amp; Read-Only Custody:</strong> The agreed sum of <strong><?= formatINR($agreedAmount) ?></strong> is tracked in CreatorTrust's escrow ledger (Ref: <?= htmlspecialchars($escrowRef) ?>). Payout release is authorized strictly by the Brand Sponsor or Platform Administrator upon successful retention verification.</li>
        <li><strong>Dispute Resolution:</strong> Should disagreements occur regarding deliverable compliance or payout settlement, either party may escalate the contract for administrative mediation before escrow settlement.</li>
    </ol>
</section>

<?php else:
    $contractsBundle = DemoDataService::getCreatorContractsData($creatorId);
    $cMetrics = $contractsBundle['metrics'];
    $contractsList = $contractsBundle['contracts'];
?>

<div class="crt-module-header">
    <div>
        <h1 class="crt-module-title">My Contracts</h1>
        <p class="crt-module-sub">
            Review formal sponsorship agreements, deliverables, verification conditions, and read-only escrow status.
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-outline">My Collaborations</a>
        <a href="<?= $baseUrl ?>/escrow.php" class="crt-btn-gold">Earnings &amp; Escrow</a>
    </div>
</div>

<!-- Summary Cards -->
<section class="crt-kpi-grid" aria-label="Contract Summary" style="margin-bottom:24px;">
    <div class="crt-kpi-card gold-accent">
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">Total Contracts</span>
            <div class="crt-kpi-icon gold">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$cMetrics['total_contracts'] ?>"><?= (int)$cMetrics['total_contracts'] ?></div>
            <div class="crt-kpi-sub">All sponsorship agreements</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">Active Contracts</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$cMetrics['active_contracts'] ?>"><?= (int)$cMetrics['active_contracts'] ?></div>
            <div class="crt-kpi-sub">In progress &amp; escrow held</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">Pending Verification</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$cMetrics['pending_verification'] ?>"><?= (int)$cMetrics['pending_verification'] ?></div>
            <div class="crt-kpi-sub">Awaiting retention or approval</div>
        </div>
    </div>

    <div class="crt-kpi-card">
        <div class="crt-kpi-top">
            <span class="crt-kpi-label">Completed Contracts</span>
            <div class="crt-kpi-icon">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
            </div>
        </div>
        <div>
            <div class="crt-kpi-value" data-crt-count="<?= (int)$cMetrics['completed_contracts'] ?>"><?= (int)$cMetrics['completed_contracts'] ?></div>
            <div class="crt-kpi-sub">Verified &amp; settled payouts</div>
        </div>
    </div>
</section>

<?php if (empty($contractsList)): ?>
<div class="crt-rich-empty">
    <div class="crt-rich-empty-illustration">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
        </svg>
    </div>
    <h3>No Sponsorship Contracts Yet</h3>
    <p>When a brand approves your application or you accept an invitation, your formal escrow-protected contract will appear here.</p>
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">Discover Campaigns</a>
</div>
<?php else: ?>
<div data-crt-collection="creator_contracts" data-crt-per-page="12" data-crt-total-db="<?= count($contractsList) ?>">
    <div class="crt-view-toolbar" style="flex-direction:column;align-items:stretch;gap:12px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div class="crt-toolbar-left" style="flex:1;min-width:260px;">
                <div class="crt-search-field">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" data-crt-search placeholder="Search contracts by brand, campaign title, or contract ID...">
                </div>
                <select data-crt-status-filter class="crt-filter-select" aria-label="Filter contracts by status">
                    <option value="all">All Contracts</option>
                    <option value="active">Active</option>
                    <option value="pending">Pending Verification</option>
                    <option value="completed">Completed</option>
                    <option value="disputed">Disputed</option>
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
        <div class="crt-filter-pills" role="group" aria-label="Contract status filter pills">
            <button type="button" class="crt-filter-pill active" data-crt-filter-pill="all" aria-pressed="true">All Contracts</button>
            <button type="button" class="crt-filter-pill" data-crt-filter-pill="active" aria-pressed="false">Active</button>
            <button type="button" class="crt-filter-pill" data-crt-filter-pill="pending" aria-pressed="false">Pending</button>
            <button type="button" class="crt-filter-pill" data-crt-filter-pill="completed" aria-pressed="false">Completed</button>
            <button type="button" class="crt-filter-pill" data-crt-filter-pill="disputed" aria-pressed="false">Disputed</button>
        </div>
    </div>

    <div data-crt-filtered-empty hidden class="crt-rich-empty" style="margin-bottom:18px;">
        <h3>No Contracts Match Filter</h3>
        <p>Try a different contract status or clear your search term.</p>
    </div>

    <!-- CARD VIEW -->
    <div class="crt-view-pane" data-crt-pane="card">
        <div class="crt-cards-grid">
            <?php foreach ($contractsList as $ct):
                $bName = crtDisplayBrandName((string)($ct['brand_name'] ?? 'Brand Partner'));
                $cTitle = crtDisplayTitle((string)($ct['title'] ?? 'Sponsorship Contract'));
                $cCode = (string)($ct['contract_code'] ?? ('CT-CNT-' . str_pad((string)$ct['id'], 4, '0', STR_PAD_LEFT)));
                $bAvatar = crtAvatarUrl($ct['brand_avatar'] ?? '', $bName, (int)($ct['brand_id'] ?? $ct['id']), $baseUrl);
                $bSvg = crtAvatarSvg($bName, (int)($ct['brand_id'] ?? $ct['id']));
                $thumb = crtCampaignThumb($ct, $baseUrl);
                $cStatInfo = $ct['contract_status_info'] ?? ['key' => 'active', 'label' => 'Active'];
                $dStatInfo = $ct['deliverable_status_info'] ?? ['key' => 'pending-submission', 'label' => 'Pending Submission'];
                $eStatInfo = $ct['escrow_status_info'] ?? ['key' => 'funds-held', 'label' => 'Funds Held'];
                $startDate = !empty($ct['contract_start_date']) ? date('M d, Y', strtotime((string)$ct['contract_start_date'])) : 'Recent';
                $deadlineDate = !empty($ct['deadline']) ? date('M d, Y', strtotime((string)$ct['deadline'])) : 'Flexible';
                $filterTokens = (string)($ct['filter_tags'] ?? 'active');
                $searchBlob = strtolower($cCode . ' ' . $bName . ' ' . $cTitle . ' ' . ($ct['category'] ?? '') . ' ' . $cStatInfo['label'] . ' ' . $eStatInfo['label']);
            ?>
            <article class="crt-entity-card" data-crt-item data-status="<?= htmlspecialchars($filterTokens) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                <div>
                    <div class="crt-camp-thumb-wrap" style="border-radius:11px;margin-bottom:12px;">
                        <img src="<?= htmlspecialchars($thumb) ?>" alt="<?= htmlspecialchars($cTitle) ?>" class="crt-camp-thumb">
                        <span class="crt-camp-platform"><?= htmlspecialchars($cCode) ?></span>
                    </div>
                    <div class="crt-entity-head">
                        <div class="crt-entity-identity">
                            <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo">
                            <div>
                                <div style="font-size:0.76rem;font-weight:700;color:#475569;"><?= htmlspecialchars($bName) ?></div>
                                <h3 class="crt-entity-title"><?= htmlspecialchars($cTitle) ?></h3>
                                <p class="crt-entity-sub">Contract ID: <strong style="font-family:var(--font-mono);color:var(--crt-navy);"><?= htmlspecialchars($cCode) ?></strong></p>
                            </div>
                        </div>
                        <span class="crt-status-badge <?= htmlspecialchars($cStatInfo['key']) ?>"><?= htmlspecialchars($cStatInfo['label']) ?></span>
                    </div>

                    <div class="crt-contract-meta-grid">
                        <div class="crt-contract-meta-cell">
                            <small>Start Date</small>
                            <span><?= htmlspecialchars($startDate) ?></span>
                        </div>
                        <div class="crt-contract-meta-cell">
                            <small>Deadline</small>
                            <span><?= htmlspecialchars($deadlineDate) ?></span>
                        </div>
                        <div class="crt-contract-meta-cell">
                            <small>Deliverable</small>
                            <span><?= htmlspecialchars($dStatInfo['label']) ?></span>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="crt-entity-metrics" style="margin-bottom:12px;">
                        <div>
                            <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Contract Amount</div>
                            <div class="crt-money-val"><?= formatINR((float)($ct['agreed_amount'] ?? $ct['budget'] ?? 0)) ?></div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Escrow Status</div>
                            <span class="crt-status-badge <?= htmlspecialchars($eStatInfo['key']) ?>" style="margin-top:3px;"><?= htmlspecialchars($eStatInfo['label']) ?></span>
                        </div>
                    </div>

                    <div class="crt-entity-actions">
                        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$ct['id'] ?>&amp;download=1" class="crt-btn-outline">
                            Download
                        </a>
                        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$ct['id'] ?>" class="crt-btn-gold" style="margin-left:auto;">
                            View Full Contract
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
                            <th>Contract ID</th>
                            <th>Brand</th>
                            <th>Campaign Title</th>
                            <th>Amount</th>
                            <th>Start Date</th>
                            <th>Deadline</th>
                            <th>Contract Status</th>
                            <th>Deliverable Status</th>
                            <th>Escrow Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($contractsList as $ct):
                            $bName = crtDisplayBrandName((string)($ct['brand_name'] ?? 'Brand Partner'));
                            $cTitle = crtDisplayTitle((string)($ct['title'] ?? 'Sponsorship Contract'));
                            $cCode = (string)($ct['contract_code'] ?? ('CT-CNT-' . str_pad((string)$ct['id'], 4, '0', STR_PAD_LEFT)));
                            $bAvatar = crtAvatarUrl($ct['brand_avatar'] ?? '', $bName, (int)($ct['brand_id'] ?? $ct['id']), $baseUrl);
                            $bSvg = crtAvatarSvg($bName, (int)($ct['brand_id'] ?? $ct['id']));
                            $cStatInfo = $ct['contract_status_info'] ?? ['key' => 'active', 'label' => 'Active'];
                            $dStatInfo = $ct['deliverable_status_info'] ?? ['key' => 'pending-submission', 'label' => 'Pending Submission'];
                            $eStatInfo = $ct['escrow_status_info'] ?? ['key' => 'funds-held', 'label' => 'Funds Held'];
                            $startDate = !empty($ct['contract_start_date']) ? date('M d, Y', strtotime((string)$ct['contract_start_date'])) : 'Recent';
                            $deadlineDate = !empty($ct['deadline']) ? date('M d, Y', strtotime((string)$ct['deadline'])) : 'Flexible';
                            $filterTokens = (string)($ct['filter_tags'] ?? 'active');
                            $searchBlob = strtolower($cCode . ' ' . $bName . ' ' . $cTitle . ' ' . ($ct['category'] ?? '') . ' ' . $cStatInfo['label'] . ' ' . $eStatInfo['label']);
                        ?>
                        <tr data-crt-item data-status="<?= htmlspecialchars($filterTokens) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                            <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);white-space:nowrap;"><?= htmlspecialchars($cCode) ?></td>
                            <td>
                                <div style="display:flex;align-items:center;gap:8px;">
                                    <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo" style="width:30px;height:30px;">
                                    <span><?= htmlspecialchars($bName) ?></span>
                                </div>
                            </td>
                            <td style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($cTitle) ?></td>
                            <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);white-space:nowrap;"><?= formatINR((float)($ct['agreed_amount'] ?? $ct['budget'] ?? 0)) ?></td>
                            <td style="font-size:0.8rem;color:var(--crt-muted);white-space:nowrap;"><?= htmlspecialchars($startDate) ?></td>
                            <td style="font-size:0.8rem;color:var(--crt-muted);white-space:nowrap;"><?= htmlspecialchars($deadlineDate) ?></td>
                            <td><span class="crt-status-badge <?= htmlspecialchars($cStatInfo['key']) ?>"><?= htmlspecialchars($cStatInfo['label']) ?></span></td>
                            <td><span class="crt-status-badge <?= htmlspecialchars($dStatInfo['key']) ?>"><?= htmlspecialchars($dStatInfo['label']) ?></span></td>
                            <td><span class="crt-status-badge <?= htmlspecialchars($eStatInfo['key']) ?>"><?= htmlspecialchars($eStatInfo['label']) ?></span></td>
                            <td>
                                <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$ct['id'] ?>" class="crt-btn-gold" style="padding:6px 12px;min-height:32px;font-size:0.76rem;white-space:nowrap;">
                                    View Full Contract
                                </a>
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
<?php endif; ?>
