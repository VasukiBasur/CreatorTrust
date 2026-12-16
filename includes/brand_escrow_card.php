<?php
/**
 * CreatorTrust — Brand Escrow Campaign Card Renderer
 * Shared between initial SSR in Brand Dashboard (tab=escrow) and live AJAX responses.
 */

if (!function_exists('brdEscrowPlatformIcon')) {
    function brdEscrowPlatformIcon(string $platform): string {
        $p = strtolower(trim($platform));
        if ($p === 'youtube') {
            return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>';
        }
        if ($p === 'instagram') {
            return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path></svg>';
        }
        if ($p === 'linkedin') {
            return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-4 0v7h-4v-7a6 6 0 0 1 6-6z"></path><rect x="2" y="9" width="4" height="12"></rect><circle cx="4" cy="4" r="2"></circle></svg>';
        }
        return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><path d="M8 14s1.5 2 4 2 4-2 4-2"></path><line x1="9" y1="9" x2="9.01" y2="9"></line><line x1="15" y1="9" x2="15.01" y2="9"></line></svg>';
    }
}

if (!function_exists('brdRenderEscrowCampaignCard')) {
    function brdRenderEscrowCampaignCard(array $ce, string $baseUrl, string $csrfToken, int $cardIndex = 0): string {
        $cid = (int)($ce['id'] ?? 0);
        $cSt = strtoupper((string)($ce['status'] ?? 'PENDING_APPROVAL'));
        $eSt = strtoupper((string)($ce['escrow_status'] ?? 'UNFUNDED'));
        $dSt = strtoupper((string)($ce['deliverable_status'] ?? 'NOT_SUBMITTED'));
        $budget = (float)($ce['budget'] ?? 0);
        $relAmt = (float)($ce['released_amount'] ?? 0);
        $remAmt = (float)($ce['remaining_escrow_balance'] ?? max(0.0, $budget - $relAmt));
        $progressPct = $budget > 0 ? min(100, max(0, round(($relAmt / $budget) * 100, 1))) : 0;

        $retTracker = $ce['retention_tracker'] ?? null;
        $retDays = (int)($ce['retention_days'] ?? 0);
        $brandApprovedFlag = !empty($retTracker['started']) || $cSt === 'READY_FOR_RELEASE' || $cSt === 'SETTLED';
        $allThreePassed = !empty($retTracker['all_three_passed']);
        $retOk = $brandApprovedFlag && $allThreePassed && !empty($retTracker['retention_completed']) && empty($retTracker['has_violation']);
        $canFund = empty($ce['escrow_status']) || !in_array($eSt, ['HELD', 'RELEASED'], true);
        if (in_array($cSt, ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
            $canFund = false;
        }
        $ceMilestones = $ce['milestones'] ?? [];
        $hasEligibleFinalMs = false;
        foreach ($ceMilestones as $mChk0) {
            $mcCond = strtoupper((string)($mChk0['condition_code'] ?? ''));
            if (strtoupper((string)($mChk0['status'] ?? '')) === 'ELIGIBLE' && in_array($mcCond, ['RETENTION_COMPLETED', 'CUSTOM'], true)) {
                $hasEligibleFinalMs = true;
                break;
            }
        }
        $canReleaseAll = !empty($ce['selected_creator_id'])
            && $cSt !== 'SETTLED'
            && $eSt === 'HELD'
            && $retOk
            && $remAmt > 0
            && !$hasEligibleFinalMs;
        $canRefund = !in_array($cSt, ['SETTLED', 'CANCELLED', 'READY_FOR_RELEASE', 'REJECTED'], true)
            && empty($ce['refund_requested'])
            && $eSt === 'HELD'
            && $remAmt > 0;

        $ceMilestones = $ce['milestones'] ?? [];
        $hasEligibleMilestone = false;
        foreach ($ceMilestones as $mChk) {
            if (strtoupper((string)($mChk['status'] ?? '')) === 'ELIGIBLE' && $eSt === 'HELD') {
                $hasEligibleMilestone = true;
                break;
            }
        }

        $creatorId = (int)($ce['selected_creator_id'] ?? 0);
        $creatorName = trim((string)($ce['creator_name'] ?? ''));
        $creatorHandle = trim((string)($ce['creator_handle'] ?? ''));
        $creatorAvatar = $creatorName !== ''
            ? crtAvatarUrl($ce['creator_avatar'] ?? '', $creatorName, $creatorId > 0 ? $creatorId : $cid, $baseUrl)
            : crtAvatarSvg('NA', $cid);
        $creatorFallbackSvg = crtAvatarSvg($creatorName !== '' ? $creatorName : 'NA', $creatorId > 0 ? $creatorId : $cid);

        $escRef = !empty($ce['escrow_reference'])
            ? (string)$ce['escrow_reference']
            : ('ESC-2026-' . str_pad((string)$cid, 6, '0', STR_PAD_LEFT));
        $campCode = '#CT-CMP-' . str_pad((string)$cid, 4, '0', STR_PAD_LEFT);
        $payMethodLabel = str_replace(
            '_SIMULATED',
            ' (Simulated)',
            str_replace('SIMULATED_ESCROW', 'Simulated Escrow', (string)($ce['preferred_payment_method'] ?? 'SIMULATED_ESCROW'))
        );
        $platRaw = strtolower((string)($ce['platform'] ?? 'youtube'));
        $platLabel = ucfirst($platRaw);

        // Card accent identity based on state
        $accentClass = 'accent-amber';
        $paymentOrder = 2; // 0: Eligible, 1: Held/Pending, 2: Settled, 3: Cancelled/Blocked
        if ($cSt === 'SETTLED' || $eSt === 'RELEASED') {
            $accentClass = 'accent-green';
            $paymentOrder = 2;
        } elseif ($hasEligibleMilestone || $canReleaseAll) {
            $accentClass = 'accent-blue';
            $paymentOrder = 0;
        } elseif ($dSt === 'FAILED' || $cSt === 'REVIEW_REQUIRED' || !empty($retTracker['has_violation'])) {
            $accentClass = 'accent-red';
            $paymentOrder = 1;
        } elseif (in_array($cSt, ['CANCELLED', 'REJECTED'], true) || $eSt === 'REFUNDED') {
            $accentClass = 'accent-slate';
            $paymentOrder = 3;
        } elseif ($eSt === 'HELD') {
            $accentClass = 'accent-amber';
            $paymentOrder = 1;
        }

        $verifFilterKey = match ($dSt) {
            'VERIFIED' => 'verified',
            'FAILED', 'FLAGGED' => 'failed',
            'VERIFYING' => 'verifying',
            default => 'pending',
        };
        $campFilterKey = strtolower($cSt);
        $escFilterKey = strtolower($eSt);
        $createdTs = !empty($ce['created_at']) ? (int)strtotime((string)$ce['created_at']) : $cid;
        $searchBlob = strtolower(trim($ce['title'] . ' ' . $creatorName . ' ' . $creatorHandle . ' ' . $escRef . ' ' . $campCode . ' ' . $platLabel));
        $delayMs = min(300, $cardIndex * 40);

        ob_start();
        ?>
        <article
            class="brd-escrow-card <?= $accentClass ?>"
            id="brd-escrow-card-<?= $cid ?>"
            style="animation-delay: <?= $delayMs ?>ms;"
            data-brd-escrow-card
            data-brd-searchable="<?= htmlspecialchars($searchBlob) ?>"
            data-camp-id="<?= $cid ?>"
            data-created-ts="<?= $createdTs ?>"
            data-budget="<?= $budget ?>"
            data-payment-order="<?= $paymentOrder ?>"
            data-campaign-status="<?= htmlspecialchars($campFilterKey) ?>"
            data-escrow-status="<?= htmlspecialchars($escFilterKey) ?>"
            data-verif-status="<?= htmlspecialchars($verifFilterKey) ?>">

            <div class="brd-esc-card-top">
                <div class="brd-esc-card-heading">
                    <div class="brd-esc-meta-row">
                        <span class="brd-esc-id-tag"><?= htmlspecialchars($campCode) ?></span>
                        <span class="brd-esc-ref-tag" title="Escrow Ledger Reference"><?= htmlspecialchars($escRef) ?></span>
                        <span class="brd-esc-plat-tag"><?= brdEscrowPlatformIcon($platRaw) ?> <?= htmlspecialchars($platLabel) ?></span>
                        <span class="brd-esc-method-tag"><?= htmlspecialchars($payMethodLabel) ?></span>
                    </div>
                    <h3 class="brd-esc-camp-title">
                        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= $cid ?>"><?= htmlspecialchars((string)$ce['title']) ?></a>
                    </h3>
                </div>
                <div class="brd-esc-status-stack">
                    <span class="brd-badge <?= htmlspecialchars(strtolower(str_replace('_', '-', $cSt))) ?>" title="Campaign Status"><?= htmlspecialchars(str_replace('_', ' ', $cSt)) ?></span>
                    <span class="brd-esc-mini-pill esc-<?= htmlspecialchars($escFilterKey) ?>" title="Escrow Status">Escrow: <?= htmlspecialchars($eSt) ?></span>
                </div>
            </div>

            <!-- Creator Row & Verification Indicator -->
            <div class="brd-esc-creator-bar">
                <div class="brd-esc-creator-info">
                    <img src="<?= htmlspecialchars($creatorAvatar) ?>"
                         data-fallback="<?= htmlspecialchars($creatorFallbackSvg) ?>"
                         onerror="this.onerror=null;this.src=this.dataset.fallback;"
                         alt="<?= htmlspecialchars($creatorName !== '' ? $creatorName : 'Creator') ?>"
                         class="brd-esc-avatar">
                    <div>
                        <?php if ($creatorName !== ''): ?>
                            <div class="brd-esc-creator-name"><?= htmlspecialchars($creatorName) ?></div>
                            <div class="brd-esc-creator-sub"><?= htmlspecialchars($creatorHandle !== '' ? $creatorHandle : 'Verified Creator Partner') ?></div>
                        <?php else: ?>
                            <div class="brd-esc-creator-name muted">Awaiting Creator Assignment</div>
                            <div class="brd-esc-creator-sub">No creator onboarded yet</div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="brd-esc-verif-chip status-<?= htmlspecialchars($verifFilterKey) ?>">
                    <span class="brd-esc-verif-label">Verification</span>
                    <strong><?= htmlspecialchars(str_replace('_', ' ', $dSt)) ?> (<?= (int)($ce['verified_checks'] ?? 0) ?>/3)</strong>
                </div>
            </div>

            <!-- Financial Summary Strip -->
            <div class="brd-esc-money-grid">
                <div class="brd-esc-money-cell">
                    <span class="brd-esc-money-lbl">Total Budget</span>
                    <span class="brd-esc-money-val navy"><?= formatINR($budget) ?></span>
                </div>
                <div class="brd-esc-money-cell">
                    <span class="brd-esc-money-lbl">Released</span>
                    <span class="brd-esc-money-val green"><?= formatINR($relAmt) ?></span>
                </div>
                <div class="brd-esc-money-cell">
                    <span class="brd-esc-money-lbl">Remaining Escrow</span>
                    <span class="brd-esc-money-val <?= $remAmt > 0 ? 'amber' : 'muted' ?>"><?= formatINR($remAmt) ?></span>
                </div>
            </div>

            <!-- Release Progress Indicator -->
            <div class="brd-esc-progress-wrap">
                <div class="brd-esc-progress-meta">
                    <span>Budget Release Progress</span>
                    <strong><?= number_format($progressPct, 0) ?>% Released</strong>
                </div>
                <div class="brd-esc-progress-track" role="progressbar" aria-valuenow="<?= (int)round($progressPct) ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="brd-esc-progress-fill <?= $progressPct >= 100 ? 'complete' : ($progressPct > 0 ? 'partial' : 'empty') ?>" style="width: <?= $progressPct ?>%;"></div>
                </div>
                <?php
                    $chkMap = $retTracker['checkpoint_statuses'] ?? [1 => 'PENDING', 2 => 'PENDING', 3 => 'PENDING'];
                    $chkLabels = [1 => 'Hour 1', 2 => 'Hour 12', 3 => 'Hour 24'];
                    $stageSummaryRows = [];
                    foreach ($ceMilestones as $msRowSum) {
                        $stageSummaryRows[] = [
                            'order' => (int)($msRowSum['milestone_order'] ?? 1),
                            'title' => (string)($msRowSum['title'] ?? 'Stage'),
                            'pct' => (float)($msRowSum['percentage'] ?? 0),
                            'amount_formatted' => formatINR((float)($msRowSum['amount'] ?? 0)),
                            'status' => strtoupper((string)($msRowSum['status'] ?? 'PENDING')),
                        ];
                    }
                    $checkpointSummaryList = [];
                    foreach ($chkLabels as $ckNum => $ckLbl) {
                        $checkpointSummaryList[] = $ckLbl . ': ' . strtoupper((string)($chkMap[$ckNum] ?? 'PENDING'));
                    }
                ?>
                <div class="brd-esc-retention-line" style="flex-wrap:wrap;gap:6px;">
                    <span>Post Retention: <strong><?= $retDays > 0 ? "{$retDays} Days" : '3-Check Window' ?></strong></span>
                    <span>
                        <?php foreach ($chkLabels as $ckNum => $ckLbl):
                            $ckSt = strtoupper((string)($chkMap[$ckNum] ?? 'PENDING'));
                            $ckColor = $ckSt === 'VERIFIED' ? '#15803D' : ($ckSt === 'FAILED' ? '#B91C1C' : '#92400E');
                        ?>
                        <strong style="color:<?= $ckColor ?>;margin-left:6px;"><?= $ckLbl ?>: <?= htmlspecialchars($ckSt) ?></strong>
                        <?php endforeach; ?>
                    </span>
                </div>
            </div>

            <!-- Milestones Breakdown -->
            <div class="brd-esc-milestones-wrap">
                <div class="brd-esc-ms-section-title">
                    <span>Payment Milestones</span>
                    <span><?= count($ceMilestones) ?> Stages</span>
                </div>
                <?php if (empty($ceMilestones)): ?>
                    <div class="brd-esc-ms-empty">No milestone schedule configured for this campaign.</div>
                <?php else: ?>
                <div class="brd-esc-ms-list">
                    <?php foreach ($ceMilestones as $ms):
                        $msId = (int)($ms['id'] ?? 0);
                        $msOrder = (int)($ms['milestone_order'] ?? 1);
                        $msPct = (float)($ms['percentage'] ?? 0);
                        $msAmt = (float)($ms['amount'] ?? 0);
                        $msRawSt = strtoupper((string)($ms['status'] ?? 'PENDING'));
                        $msTitle = (string)($ms['title'] ?? ('Stage ' . $msOrder));
                        $msDesc = (string)($ms['condition_label'] ?? '');

                        // Determine 4-state UI pill: released (green), eligible (blue), blocked (red), pending (amber)
                        $uiState = 'pending';
                        $uiLabel = 'Pending';
                        $eligNote = 'Awaiting previous condition';

                        if ($msRawSt === 'RELEASED') {
                            $uiState = 'released';
                            $uiLabel = 'Released';
                            $eligNote = !empty($ms['released_at'])
                                ? ('Simulated release on ' . date('M d, Y H:i', strtotime((string)$ms['released_at'])))
                                : 'Released to creator wallet';
                        } elseif ($msRawSt === 'ELIGIBLE' && $eSt === 'HELD' && !in_array($cSt, ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                            $uiState = 'eligible';
                            $uiLabel = 'Eligible';
                            $eligNote = 'Ready for simulated payout release';
                        } elseif ($msRawSt === 'CANCELLED' || in_array($cSt, ['CANCELLED', 'REJECTED'], true)) {
                            $uiState = 'blocked';
                            $uiLabel = 'Blocked';
                            $eligNote = 'Campaign cancelled / refunded';
                        } elseif ($cSt === 'REVIEW_REQUIRED' || $dSt === 'FAILED' || !empty($retTracker['has_violation'])) {
                            $uiState = 'blocked';
                            $uiLabel = 'Blocked';
                            $eligNote = !empty($retTracker['has_violation'])
                                ? 'Blocked — content retention violation'
                                : 'Blocked — verification failed or under dispute';
                        } elseif ($msOrder === 3 && $retDays > 0 && $dSt === 'VERIFIED' && empty($retTracker['retention_completed'])) {
                            $uiState = 'blocked';
                            $uiLabel = 'Blocked';
                            $eligNote = 'Locked — ' . (int)($retTracker['days_remaining'] ?? $retDays) . ' day(s) of retention remaining';
                        } else {
                            $uiState = 'pending';
                            $uiLabel = 'Pending';
                            if ($eSt !== 'HELD' && $eSt !== 'RELEASED') {
                                $eligNote = 'Fund simulated escrow to enable releases';
                            } elseif ($msOrder === 1) {
                                $eligNote = 'Waiting for creator assignment / acceptance';
                            } elseif ($msOrder === 2) {
                                $eligNote = 'Waiting for verified deliverable & brand approval';
                            } else {
                                $eligNote = 'Waiting for ' . ($retDays > 0 ? "{$retDays}-day retention" : '24h verification') . ' completion';
                            }
                        }

                        $msCondCode = strtoupper((string)($ms['condition_code'] ?? 'CUSTOM'));
                        $isFinalMs = ($msOrder === 3) || in_array($msCondCode, ['RETENTION_COMPLETED', 'CUSTOM'], true);
                        $releaseModalPayload = json_encode([
                            'type' => 'milestone',
                            'is_final' => $isFinalMs,
                            'campaign_id' => $cid,
                            'milestone_id' => $msId,
                            'campaign_title' => (string)$ce['title'],
                            'creator_name' => $creatorName !== '' ? $creatorName : 'Assigned Creator',
                            'milestone_title' => "Stage {$msOrder} – {$msTitle} (" . number_format($msPct, 0) . "%)",
                            'milestone_desc' => $msDesc,
                            'amount' => $msAmt,
                            'amount_formatted' => formatINR($msAmt),
                            'total_budget_formatted' => formatINR($budget),
                            'released_formatted' => formatINR($relAmt),
                            'remaining_formatted' => formatINR($remAmt),
                            'stages' => $stageSummaryRows,
                            'checkpoints' => $checkpointSummaryList,
                            'escrow_status' => $eSt,
                            'escrow_ref' => $escRef,
                            'payment_method' => $payMethodLabel,
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                    <div class="brd-esc-ms-item state-<?= $uiState ?>">
                        <div class="brd-esc-ms-head">
                            <div class="brd-esc-ms-title-wrap">
                                <span class="brd-esc-ms-stage">Stage <?= $msOrder ?> &ndash; <?= htmlspecialchars($msTitle) ?> (<?= number_format($msPct, 0) ?>%)</span>
                                <?php if ($msDesc !== ''): ?>
                                <div class="brd-esc-ms-desc"><?= htmlspecialchars($msDesc) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="brd-esc-ms-right">
                                <span class="brd-esc-ms-amount"><?= formatINR($msAmt) ?></span>
                                <span class="brd-esc-ms-pill state-<?= $uiState ?>"><?= htmlspecialchars($uiLabel) ?></span>
                            </div>
                        </div>
                        <div class="brd-esc-ms-foot">
                            <span class="brd-esc-ms-elig"><?= htmlspecialchars($eligNote) ?></span>
                            <?php if ($uiState === 'eligible'): ?>
                            <button type="button"
                                    class="<?= $isFinalMs ? 'brd-btn-success' : 'brd-btn-navy' ?> brd-btn-sm brd-esc-release-btn"
                                    data-brd-release-payload='<?= htmlspecialchars($releaseModalPayload, ENT_QUOTES, 'UTF-8') ?>'>
                                <?= $isFinalMs ? 'Release Final Escrow' : 'Release Payment' ?>
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Card Action Footer -->
            <div class="brd-esc-card-footer">
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= $cid ?>" class="brd-btn-outline brd-btn-sm">View Contract</a>
                    <?php if (!empty($ce['invoice_number'])): ?>
                    <a href="<?= $baseUrl ?>/invoice.php?campaign_id=<?= $cid ?>" class="brd-btn-outline brd-btn-sm" title="<?= htmlspecialchars((string)$ce['invoice_number']) ?>">Invoice</a>
                    <?php endif; ?>
                </div>
                <div class="brd-esc-footer-actions">
                    <?php if ($canFund): ?>
                    <button type="button"
                            class="brd-btn-gold brd-btn-sm"
                            data-brd-pay-open="<?= $cid ?>">
                        <?= $cSt === 'AWAITING_PAYMENT' ? 'Pay Now / Fund Escrow' : 'Fund Escrow' ?>
                    </button>
                    <?php endif; ?>

                    <?php if ($canReleaseAll):
                        $fullReleasePayload = json_encode([
                            'type' => 'full',
                            'is_final' => true,
                            'campaign_id' => $cid,
                            'milestone_id' => 0,
                            'campaign_title' => (string)$ce['title'],
                            'creator_name' => $creatorName !== '' ? $creatorName : 'Assigned Creator',
                            'milestone_title' => 'Final Remaining Verified Escrow Balance',
                            'milestone_desc' => 'Releases remaining verified escrow balance after Brand approval and all 3 retention verification checks.',
                            'amount' => $remAmt,
                            'amount_formatted' => formatINR($remAmt),
                            'total_budget_formatted' => formatINR($budget),
                            'released_formatted' => formatINR($relAmt),
                            'remaining_formatted' => formatINR($remAmt),
                            'stages' => $stageSummaryRows,
                            'checkpoints' => $checkpointSummaryList,
                            'escrow_status' => $eSt,
                            'escrow_ref' => $escRef,
                            'payment_method' => $payMethodLabel,
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                    <button type="button"
                            class="brd-btn-success brd-btn-sm"
                            data-brd-release-payload='<?= htmlspecialchars($fullReleasePayload, ENT_QUOTES, 'UTF-8') ?>'>
                        Release Final Escrow (<?= formatINR($remAmt) ?>)
                    </button>
                    <?php endif; ?>

                    <?php if (!empty($ce['refund_requested'])): ?>
                    <span class="brd-badge warning" title="<?= htmlspecialchars((string)($ce['refund_reason'] ?? 'Pending Admin Review')) ?>">Refund Pending Review</span>
                    <?php elseif ($canRefund):
                        $refundPayload = json_encode([
                            'campaign_id' => $cid,
                            'campaign_title' => (string)$ce['title'],
                            'creator_name' => $creatorName !== '' ? $creatorName : 'Unassigned',
                            'campaign_status' => str_replace('_', ' ', $cSt),
                            'escrow_status' => $eSt,
                            'escrow_ref' => $escRef,
                            'refundable_amount' => $remAmt,
                            'refundable_formatted' => formatINR($remAmt),
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                    <button type="button"
                            class="brd-btn-danger brd-btn-sm"
                            data-brd-refund-payload='<?= htmlspecialchars($refundPayload, ENT_QUOTES, 'UTF-8') ?>'>
                        Request Refund
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </article>
        <?php
        return ob_get_clean();
    }
}
