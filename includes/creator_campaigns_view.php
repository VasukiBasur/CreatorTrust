<?php
/**
 * CreatorTrust — Creator Campaigns, Collaborations, Deliverables & Disputes Views
 * Scoped strictly to logged-in creator ($user['id']).
 * Renders inside campaigns/index.php when $role === 'creator'.
 */

$creatorId = (int)$user['id'];
$baseUrl = BASE_URL;
$section = trim((string)($_GET['section'] ?? ''));
if (!in_array($section, ['deliverables', 'disputes', ''], true)) {
    $section = '';
}
if ($view !== 'available' && $view !== 'all' && $view !== 'my') {
    $view = 'my';
}

$allFundedCollaborations = ($section === 'deliverables')
    ? DemoDataService::getCreatorEligibleDeliverableCampaigns($creatorId, true)
    : [];
$eligibleDeliverableCampaigns = array_values(array_filter($allFundedCollaborations, static fn($c) => !empty($c['can_submit'])));
$deliverablesHistory = ($section === 'deliverables')
    ? DemoDataService::getCreatorDeliverablesHistory($creatorId)
    : [];
$creatorDisputes = ($section === 'disputes')
    ? DemoDataService::getCreatorDisputes($creatorId)
    : [];
$creatorCollaborations = ($section === '' && ($view === 'my' || $view === 'all'))
    ? DemoDataService::getCreatorCollaborations($creatorId)
    : [];
$availableCampaigns = ($section === '' && $view === 'available')
    ? array_values(array_filter(DemoDataService::getCampaigns(), fn($c) => ($c['status'] ?? '') === 'APPROVED' && empty($c['selected_creator_id'])))
    : [];

$creatorAppliedMap = [];
$availableCategories = [];
$availablePlatforms = [];
if ($section === '' && $view === 'available') {
    $myApps = DemoDataService::getOffers($creatorId, 'creator', null, 'APPLICATION');
    foreach ($myApps as $ma) {
        $creatorAppliedMap[(int)($ma['campaign_id'] ?? 0)] = strtoupper((string)($ma['status'] ?? 'PENDING'));
    }
    foreach ($availableCampaigns as $ac) {
        $catVal = trim((string)($ac['category'] ?? 'General'));
        if ($catVal !== '') {
            $availableCategories[$catVal] = $catVal;
        }
        $platVal = strtolower(trim((string)($ac['platform'] ?? '')));
        if ($platVal !== '') {
            $availablePlatforms[$platVal] = $platVal === 'x' ? 'X' : ($platVal === 'youtube' ? 'YouTube' : ucfirst($platVal));
        }
    }
    ksort($availableCategories);
    ksort($availablePlatforms);
}
$autoApplyCampId = ($section === '' && $view === 'available') ? (int)($_GET['apply_id'] ?? 0) : 0;

if ($section === 'deliverables') {
    $heading = 'Content & Deliverables';
    $subheading = 'Submit published post links for automated retention verification and track check history.';
} elseif ($section === 'disputes') {
    $heading = 'Creator Disputes';
    $subheading = 'Monitor mediation cases and review resolution timelines for your collaborations.';
} elseif ($view === 'available') {
    $heading = 'Discover Campaigns';
    $subheading = 'Browse published brand sponsorships and apply directly with your custom proposal.';
} else {
    $heading = 'My Collaborations';
    $subheading = 'Manage active brand contracts, verification milestones, deadlines, and deliverable submissions.';
}

$appStatusMeta = function (string $raw): array {
    $up = strtoupper(trim($raw));
    if ($up === 'PENDING') return ['label' => 'Applied – Pending', 'cls' => 'pending'];
    if ($up === 'ACCEPTED') return ['label' => 'Application Accepted', 'cls' => 'accepted'];
    if ($up === 'REJECTED' || $up === 'DECLINED') return ['label' => 'Application Rejected', 'cls' => 'rejected'];
    return ['label' => '', 'cls' => ''];
};
?>

<div class="crt-module-header">
    <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="crt-emoji-badge"><?= $section === 'deliverables' ? '📸 Content Submissions' : ($view === 'available' ? '🎯 Campaign Discovery' : '🤝 Collaborations') ?></span>
            <span class="crt-emoji-badge green">🛡️ Escrow &amp; Retention Protected</span>
        </div>
        <h1 class="crt-module-title"><?= htmlspecialchars($heading) ?></h1>
        <p class="crt-module-sub"><?= htmlspecialchars($subheading) ?></p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="<?= ($section === '' && $view === 'available') ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            🎯 Discover Campaigns
        </a>
        <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-btn-outline">
            🔔 New Invitations
        </a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="<?= ($section === '' && $view !== 'available') ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            🤝 My Collaborations
        </a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&section=deliverables" class="<?= $section === 'deliverables' ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            📸 Content &amp; Deliverables
        </a>
        <?php if ($section === 'deliverables'): ?>
        <button type="button" class="crt-btn-gold" onclick="window.crtOpenModal && window.crtOpenModal('crtSubmitDeliverableModal')">
            Submit Content
        </button>
        <?php else: ?>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&section=disputes" class="<?= $section === 'disputes' ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            🛡️ Disputes
        </a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($creatorActionNotice)): ?>
<div class="crt-alert <?= $creatorActionNotice['type'] === 'error' ? 'error' : 'success' ?>" role="status">
    <span><?= htmlspecialchars(crtDisplayTitle((string)$creatorActionNotice['text'])) ?></span>
</div>
<?php endif; ?>

<?php if ($section === 'deliverables'): ?>
    <!-- ===============================================================
         SECTION: CONTENT & DELIVERABLES
         =============================================================== -->
    <?php if (!empty($allFundedCollaborations)): ?>
    <section class="crt-table-card" style="padding:18px 20px;margin-bottom:20px;" aria-label="Active Funded Collaborations Ready for Content">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
            <div>
                <h2 style="margin:0;font-size:1.05rem;font-weight:800;color:var(--crt-navy);">Active Escrow-Funded Collaborations</h2>
                <p style="margin:2px 0 0;font-size:0.82rem;color:var(--crt-muted);">Enter your live published URL cleanly for each funded campaign (never prefilled).</p>
            </div>
            <?php if (!empty($eligibleDeliverableCampaigns)): ?>
            <button type="button" class="crt-btn-gold" onclick="window.crtPrefillSubmitModal && window.crtPrefillSubmitModal(<?= (int)$eligibleDeliverableCampaigns[0]['id'] ?>)">Submit Content URL</button>
            <?php endif; ?>
        </div>
        <div class="crt-cards-grid" style="grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:14px;">
            <?php foreach ($allFundedCollaborations as $fc):
                $fcCid = (int)$fc['id'];
                $fcBrand = crtDisplayBrandName((string)($fc['brand_name'] ?? 'Brand Partner'));
                $fcTitle = crtDisplayTitle((string)($fc['title'] ?? 'Campaign'));
                $fcPlat = strtolower((string)($fc['platform'] ?? 'youtube'));
                $fcPlatLabel = $fcPlat === 'x' ? 'X' : ($fcPlat === 'youtube' ? 'YouTube' : ($fcPlat === 'tiktok' ? 'TikTok' : ($fcPlat === 'linkedin' ? 'LinkedIn' : ucfirst($fcPlat))));
                $fcRetDays = (int)($fc['retention_days'] ?? 0);
                $fcRevSt = strtoupper((string)($fc['existing_review_status'] ?? ''));
            ?>
            <div class="crt-detail-box" style="padding:14px;border-radius:12px;display:flex;flex-direction:column;justify-content:space-between;gap:10px;">
                <div>
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
                        <div>
                            <div style="font-size:0.74rem;font-weight:700;color:var(--crt-muted);"><?= htmlspecialchars($fcBrand) ?> &bull; <?= htmlspecialchars($fcPlatLabel) ?></div>
                            <h3 style="margin:2px 0 4px;font-size:0.95rem;font-weight:800;color:var(--crt-navy);"><?= htmlspecialchars($fcTitle) ?></h3>
                        </div>
                        <span style="font-family:var(--font-mono);font-weight:800;font-size:0.86rem;color:var(--crt-navy);"><?= formatINR((float)($fc['budget'] ?? 0)) ?></span>
                    </div>
                    <div style="font-size:0.76rem;color:var(--crt-muted);line-height:1.45;">
                        <div>Deliverable: <strong><?= htmlspecialchars((string)($fc['deliverable_type'] ?? 'Sponsored Content')) ?></strong> &bull; Retention: <strong><?= $fcRetDays > 0 ? ($fcRetDays . ' days') : '3-Check Verification' ?></strong></div>
                        <div>Current Milestone: <strong><?= htmlspecialchars((string)($fc['current_milestone_label'] ?? 'Stage 2')) ?></strong></div>
                    </div>
                    <?php if (!empty($fc['needs_resubmit']) && (!empty($fc['existing_rejection_reason']) || !empty($fc['existing_review_notes']))): ?>
                    <div style="margin-top:8px;padding:8px 10px;border-radius:8px;background:#FEF2F2;border:1px solid #FCA5A5;color:#991B1B;font-size:0.75rem;">
                        <strong><?= $fcRevSt === 'REJECTED' ? 'Rejected Reason:' : 'Feedback:' ?></strong>
                        <?= htmlspecialchars((string)($fc['existing_rejection_reason'] ?: $fc['existing_review_notes'])) ?>
                    </div>
                    <?php elseif (empty($fc['can_submit']) && !empty($fc['existing_content_url'])): ?>
                    <div style="margin-top:8px;padding:8px 10px;border-radius:8px;background:#EFF6FF;border:1px solid #BFDBFE;color:#1E40AF;font-size:0.75rem;">
                        <strong><?= $fcRevSt === 'APPROVED' ? 'Approved by Brand' : 'Content Submitted — Awaiting Brand Review' ?></strong>
                        <div style="word-break:break-all;font-family:var(--font-mono);font-size:0.72rem;margin-top:2px;">
                            <a href="<?= htmlspecialchars((string)$fc['existing_content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:inherit;text-decoration:underline;"><?= htmlspecialchars((string)$fc['existing_content_url']) ?></a>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;">
                    <?php if (!empty($fc['can_submit'])): ?>
                    <button type="button" class="crt-btn-gold" onclick="window.crtPrefillSubmitModal && window.crtPrefillSubmitModal(<?= $fcCid ?>)">
                        <?= !empty($fc['needs_resubmit']) ? 'Resubmit Content URL' : 'Submit Content URL' ?>
                    </button>
                    <?php else: ?>
                    <a href="<?= $baseUrl ?>/contracts.php?id=<?= $fcCid ?>" class="crt-btn-outline">View Contract</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if (empty($deliverablesHistory)): ?>
    <div class="crt-rich-empty">
        <div class="crt-rich-empty-illustration">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                <polyline points="17 8 12 3 7 8"></polyline>
                <line x1="12" y1="3" x2="12" y2="15"></line>
            </svg>
        </div>
        <h3>No Submitted Deliverables Yet</h3>
        <p>Once your brand invitation or application is funded in escrow, submit your live social content link here to start retention verification.</p>
        <?php if (!empty($eligibleDeliverableCampaigns)): ?>
            <button type="button" class="crt-btn-gold" onclick="window.crtOpenModal && window.crtOpenModal('crtSubmitDeliverableModal')">Submit Content Now</button>
        <?php else: ?>
            <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">Discover Campaigns</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div data-crt-collection="creator_deliverables" data-crt-per-page="15" data-crt-total-db="<?= count($deliverablesHistory) ?>">
        <div class="crt-view-toolbar">
            <div class="crt-toolbar-left">
                <div class="crt-search-field">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" data-crt-search placeholder="Search campaign, brand, platform, or URL...">
                </div>
                <select data-crt-status-filter class="crt-filter-select">
                    <option value="all">All Statuses</option>
                    <option value="submitted">Submitted</option>
                    <option value="verifying">Under Verification</option>
                    <option value="verified">Verified</option>
                    <option value="failed">Verification Failed</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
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
            <h3>No Deliverables Match Filter</h3>
            <p>Adjust your search text or deliverable status filter.</p>
        </div>

        <div class="crt-view-pane" data-crt-pane="card">
            <div class="crt-cards-grid">
                <?php foreach ($deliverablesHistory as $del):
                    $statusMap = DemoDataService::mapCreatorSubmissionStatus($del);
                    $dStatusKey = $statusMap['submission_filter'];
                    $brandName = crtDisplayBrandName((string)($del['brand_name'] ?? 'Brand Partner'));
                    $campTitle = crtDisplayTitle((string)($del['campaign_title'] ?? 'Campaign'));
                    $bAvatar = crtAvatarUrl($del['brand_avatar'] ?? '', $brandName, (int)($del['campaign_id'] ?? 1), $baseUrl);
                    $bSvg = crtAvatarSvg($brandName, (int)($del['campaign_id'] ?? 1));
                    $delThumb = crtCampaignThumb(['brand_name' => $brandName, 'title' => $campTitle, 'id' => $del['campaign_id'] ?? 1], $baseUrl);
                    $platKey = strtolower((string)($del['platform'] ?? 'youtube'));
                    $platLabel = $platKey === 'x' ? 'X' : ($platKey === 'youtube' ? 'YouTube' : ($platKey === 'tiktok' ? 'TikTok' : ($platKey === 'linkedin' ? 'LinkedIn' : ucfirst($platKey))));
                    $searchBlob = strtolower($campTitle . ' ' . $brandName . ' ' . $platLabel . ' ' . ($del['content_url'] ?? '') . ' ' . $statusMap['submission_status'] . ' ' . $statusMap['brand_review_status']);
                ?>
                <article class="crt-entity-card" data-crt-item data-status="<?= htmlspecialchars($dStatusKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                    <div>
                        <div class="crt-app-thumb-wrap">
                            <img src="<?= htmlspecialchars($delThumb) ?>" alt="<?= htmlspecialchars($campTitle) ?>">
                            <div class="crt-thumb-badges">
                                <span class="platform-pill <?= htmlspecialchars($platKey) ?>">
                                    <?= htmlspecialchars($platLabel) ?>
                                </span>
                            </div>
                        </div>
                        <div class="crt-entity-head">
                            <div class="crt-entity-identity">
                                <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($brandName) ?>" class="crt-avatar-img brand-logo">
                                <div>
                                    <div style="font-size:0.75rem;font-weight:700;color:var(--crt-muted);"><?= htmlspecialchars($brandName) ?></div>
                                    <h3 class="crt-entity-title"><?= htmlspecialchars($campTitle) ?></h3>
                                    <p class="crt-entity-sub"><?= !empty($del['submitted_at']) ? date('M d, Y H:i', strtotime($del['submitted_at'])) : 'Submitted' ?></p>
                                </div>
                            </div>
                            <span class="crt-status-badge <?= htmlspecialchars($statusMap['submission_badge']) ?>"><?= htmlspecialchars($statusMap['submission_status']) ?></span>
                        </div>
                        <div class="crt-detail-box" style="margin-top:12px;padding:10px 12px;border-radius:10px;">
                            <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;margin-bottom:4px;">Submitted URL</div>
                            <a href="<?= htmlspecialchars($del['content_url'] ?? '#') ?>" target="_blank" rel="noopener noreferrer" style="font-family:var(--font-mono);font-size:0.8rem;color:var(--crt-navy);word-break:break-all;font-weight:600;">
                                <?= htmlspecialchars($del['content_url'] ?? '') ?>
                            </a>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center;">
                                <span style="font-size:0.74rem;color:var(--crt-muted);font-weight:600;">Brand Review:</span>
                                <span class="crt-status-badge <?= htmlspecialchars($statusMap['brand_review_badge']) ?>"><?= htmlspecialchars($statusMap['brand_review_status']) ?></span>
                            </div>
                            <?php if ((!empty($del['rejection_reason']) || !empty($del['brand_review_notes'])) && strtoupper((string)($del['brand_review_status'] ?? '')) !== 'PENDING'): ?>
                            <div style="font-size:0.74rem;color:<?= strtoupper((string)($del['brand_review_status'] ?? '')) === 'REJECTED' ? '#B91C1C' : '#475569' ?>;margin-top:6px;">
                                <?= strtoupper((string)($del['brand_review_status'] ?? '')) === 'REJECTED' ? 'Rejection Reason: ' : 'Feedback: ' ?>
                                <?= htmlspecialchars((string)(!empty($del['rejection_reason']) ? $del['rejection_reason'] . (!empty($del['brand_review_notes']) && $del['brand_review_notes'] !== $del['rejection_reason'] ? ' — ' . $del['brand_review_notes'] : '') : $del['brand_review_notes'])) ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div>
                        <div class="crt-entity-actions" style="margin-top:14px;">
                            <span style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($del['budget'] ?? 0)) ?></span>
                            <?php if (in_array(strtoupper((string)($del['brand_review_status'] ?? '')), ['REJECTED', 'REVISION_REQUESTED'], true)): ?>
                            <button type="button" class="crt-btn-gold" style="margin-left:auto;" onclick="window.crtPrefillSubmitModal && window.crtPrefillSubmitModal(<?= (int)$del['campaign_id'] ?>)">Resubmit</button>
                            <?php endif; ?>
                            <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$del['campaign_id'] ?>" class="crt-btn-navy" style="<?= in_array(strtoupper((string)($del['brand_review_status'] ?? '')), ['REJECTED', 'REVISION_REQUESTED'], true) ? '' : 'margin-left:auto;' ?>">Open Contract</a>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="crt-view-pane" id="crt-submission-history" data-crt-pane="table" hidden>
            <div class="crt-table-card">
                <div class="crt-table-scroll">
                    <table class="crt-data-table" id="crtSubmissionHistoryTable">
                        <thead>
                            <tr>
                                <th>Campaign Name</th>
                                <th>Platform</th>
                                <th>Submitted URL</th>
                                <th>Submission Date</th>
                                <th>Submission Status</th>
                                <th>Brand Review Status</th>
                                <th>Contract</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($deliverablesHistory as $del):
                                $statusMap = DemoDataService::mapCreatorSubmissionStatus($del);
                                $dStatusKey = $statusMap['submission_filter'];
                                $brandName = crtDisplayBrandName((string)($del['brand_name'] ?? 'Brand Partner'));
                                $campTitle = crtDisplayTitle((string)($del['campaign_title'] ?? 'Campaign'));
                                $platKey = strtolower((string)($del['platform'] ?? 'youtube'));
                                $platLabel = $platKey === 'x' ? 'X' : ($platKey === 'youtube' ? 'YouTube' : ($platKey === 'tiktok' ? 'TikTok' : ($platKey === 'linkedin' ? 'LinkedIn' : ucfirst($platKey))));
                                $searchBlob = strtolower($campTitle . ' ' . $brandName . ' ' . $platLabel . ' ' . ($del['content_url'] ?? '') . ' ' . $statusMap['submission_status'] . ' ' . $statusMap['brand_review_status']);
                            ?>
                            <tr data-crt-item data-status="<?= htmlspecialchars($dStatusKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                                <td>
                                    <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($campTitle) ?></div>
                                    <div style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($brandName) ?></div>
                                </td>
                                <td><span class="platform-pill <?= htmlspecialchars($platKey) ?>"><?= htmlspecialchars($platLabel) ?></span></td>
                                <td style="max-width:240px;word-break:break-all;font-family:var(--font-mono);font-size:0.78rem;">
                                    <a href="<?= htmlspecialchars($del['content_url'] ?? '#') ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);"><?= htmlspecialchars($del['content_url'] ?? '') ?></a>
                                </td>
                                <td style="font-size:0.8rem;color:var(--crt-muted);"><?= !empty($del['submitted_at']) ? date('M d, Y', strtotime($del['submitted_at'])) : 'Recent' ?></td>
                                <td><span class="crt-status-badge <?= htmlspecialchars($statusMap['submission_badge']) ?>"><?= htmlspecialchars($statusMap['submission_status']) ?></span></td>
                                <td><span class="crt-status-badge <?= htmlspecialchars($statusMap['brand_review_badge']) ?>"><?= htmlspecialchars($statusMap['brand_review_status']) ?></span></td>
                                <td><a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$del['campaign_id'] ?>" class="crt-btn-navy" style="padding:6px 12px;min-height:32px;font-size:0.76rem;">View</a></td>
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

    <!-- Submit Content Modal -->
    <div id="crtSubmitDeliverableModal" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtSubmitModalTitle">
        <div class="crt-modal">
            <div class="crt-modal-head">
                <h3 id="crtSubmitModalTitle">Submit Content &amp; Deliverables</h3>
                <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="crt-modal-body">
                <?php if (empty($eligibleDeliverableCampaigns)): ?>
                <div class="crt-rich-empty" style="padding:24px 16px;">
                    <h3>No Funded Collaborations Ready</h3>
                    <p>You currently have no active collaborations awaiting a new deliverable URL.</p>
                    <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-btn-gold">Check Brand Invitations</a>
                </div>
                <?php else: ?>
                <form method="POST" action="<?= $baseUrl ?>/campaigns/index.php?view=my&section=deliverables" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:14px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="creator_submit_deliverable" value="1">
                    <div>
                        <label class="form-label" for="crtDelCampaign">Select Collaboration Campaign *</label>
                        <select id="crtDelCampaign" name="campaign_id" required class="form-select">
                            <option value="">-- Choose an active collaboration --</option>
                            <?php foreach ($eligibleDeliverableCampaigns as $ec):
                                $ecRetLbl = ((int)($ec['retention_days'] ?? 0) > 0) ? ((int)$ec['retention_days'] . ' days retention') : '3-checkpoint verification';
                            ?>
                            <option value="<?= (int)$ec['id'] ?>"
                                    data-platform="<?= htmlspecialchars(strtolower((string)($ec['platform'] ?? 'youtube'))) ?>"
                                    data-brand="<?= htmlspecialchars(crtDisplayBrandName((string)($ec['brand_name'] ?? 'Brand'))) ?>"
                                    data-deliv="<?= htmlspecialchars((string)($ec['deliverable_type'] ?? 'Sponsored Content')) ?>"
                                    data-retention="<?= htmlspecialchars($ecRetLbl) ?>"
                                    data-milestone="<?= htmlspecialchars((string)($ec['current_milestone_label'] ?? 'Stage 2')) ?>"
                                    data-budget="<?= htmlspecialchars(formatINR((float)($ec['budget'] ?? 0))) ?>">
                                <?= htmlspecialchars(crtDisplayTitle((string)$ec['title'])) ?> (<?= htmlspecialchars(ucfirst((string)$ec['platform'])) ?> &bull; <?= formatINR((float)$ec['budget']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="crtModalCampMeta" class="crt-detail-box" style="padding:10px 12px;border-radius:10px;font-size:0.78rem;display:none;">
                        <div><strong>Brand:</strong> <span id="crtMetaBrand">-</span> &bull; <strong>Budget:</strong> <span id="crtMetaBudget">-</span></div>
                        <div><strong>Required Deliverable:</strong> <span id="crtMetaDeliv">-</span> &bull; <strong>Retention:</strong> <span id="crtMetaRetention">-</span></div>
                        <div><strong>Current Milestone:</strong> <span id="crtMetaMilestone">-</span></div>
                    </div>
                    <div>
                        <label class="form-label" for="crtDelPlatform">Select Platform *</label>
                        <select id="crtDelPlatform" name="platform" required class="form-select">
                            <option value="youtube">YouTube</option>
                            <option value="instagram">Instagram</option>
                            <option value="tiktok">TikTok</option>
                            <option value="facebook">Facebook</option>
                            <option value="x">X</option>
                            <option value="linkedin">LinkedIn</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="crtDelUrl">Content URL *</label>
                        <input id="crtDelUrl" type="url" name="content_url" value="" required placeholder="Paste your published content URL here" class="form-input" style="font-family:var(--font-mono);" autocomplete="off">
                        <div id="crtModalPlatHint" style="font-size:0.75rem;color:var(--crt-muted);margin-top:5px;">
                            YouTube format: https://www.youtube.com/watch?v=VIDEO_ID or https://youtu.be/VIDEO_ID
                        </div>
                    </div>
                    <div>
                        <label class="form-label" for="crtDelNote">Optional Note for Brand</label>
                        <textarea id="crtDelNote" name="submission_note" rows="2" placeholder="Optional context about your published post, captions, or timestamps..." class="form-textarea"></textarea>
                    </div>
                    <div>
                        <label class="form-label" for="crtDelMedia">Upload Creative Media (Optional Image/Video Backup &bull; Max 15 MB)</label>
                        <input id="crtDelMedia" type="file" name="uploaded_media" accept=".png,.jpg,.jpeg,.webp,.mp4,.webm" class="form-input" style="padding:8px 10px;font-size:0.8rem;">
                        <div style="font-size:0.73rem;color:var(--crt-muted);margin-top:4px;">Supports PNG, JPG, WEBP, MP4, or WEBM. Preserved safely alongside your submitted URL.</div>
                    </div>
                    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px;">
                        <button type="button" class="crt-btn-outline" data-crt-close-modal>Cancel</button>
                        <button type="submit" class="crt-btn-gold">Submit Deliverable</button>
                    </div>
                </form>
                <script>
                (function () {
                    var hints = {
                        youtube: 'YouTube format: https://www.youtube.com/watch?v=VIDEO_ID or https://youtu.be/VIDEO_ID',
                        instagram: 'Instagram format: https://www.instagram.com/reel/SHORTCODE/ or /p/SHORTCODE/',
                        tiktok: 'TikTok format: https://www.tiktok.com/@username/video/VIDEO_ID',
                        facebook: 'Facebook format: https://www.facebook.com/username/videos/VIDEO_ID or https://fb.watch/SHORTCODE/',
                        x: 'X (Twitter) format: https://x.com/username/status/POST_ID',
                        linkedin: 'LinkedIn format: https://www.linkedin.com/posts/username_activity-id'
                    };
                    var cSel = document.getElementById('crtDelCampaign');
                    var pSel = document.getElementById('crtDelPlatform');
                    var hEl = document.getElementById('crtModalPlatHint');
                    var uEl = document.getElementById('crtDelUrl');
                    var metaBox = document.getElementById('crtModalCampMeta');
                    function syncMeta() {
                        if (!cSel) return;
                        var opt = cSel.options[cSel.selectedIndex];
                        if (!opt || !opt.value) {
                            if (metaBox) metaBox.style.display = 'none';
                            return;
                        }
                        if (metaBox) {
                            metaBox.style.display = 'block';
                            document.getElementById('crtMetaBrand').textContent = opt.getAttribute('data-brand') || '-';
                            document.getElementById('crtMetaBudget').textContent = opt.getAttribute('data-budget') || '-';
                            document.getElementById('crtMetaDeliv').textContent = opt.getAttribute('data-deliv') || '-';
                            document.getElementById('crtMetaRetention').textContent = opt.getAttribute('data-retention') || '-';
                            document.getElementById('crtMetaMilestone').textContent = opt.getAttribute('data-milestone') || '-';
                        }
                        var p = opt.getAttribute('data-platform') || '';
                        if (p && pSel && hints[p]) {
                            pSel.value = p;
                            if (hEl) hEl.textContent = hints[p];
                        }
                    }
                    if (pSel && hEl) {
                        pSel.addEventListener('change', function () {
                            hEl.textContent = hints[pSel.value] || hints.youtube;
                        });
                    }
                    if (cSel) {
                        cSel.addEventListener('change', syncMeta);
                    }
                    window.crtPrefillSubmitModal = function (campId) {
                        if (uEl) uEl.value = '';
                        if (cSel && campId) {
                            cSel.value = String(campId);
                            syncMeta();
                        }
                        if (window.crtOpenModal) window.crtOpenModal('crtSubmitDeliverableModal');
                    };
                })();
                </script>
                <?php endif; ?>
            </div>
        </div>
    </div>

<?php elseif ($section === 'disputes'): ?>
    <!-- ===============================================================
         SECTION: CREATOR DISPUTES
         =============================================================== -->
    <?php if (empty($creatorDisputes)): ?>
    <div class="crt-rich-empty">
        <div class="crt-rich-empty-illustration">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
        </div>
        <h3>No Active Disputes</h3>
        <p>All of your sponsorship collaborations are running smoothly without escrow disputes or mediation holds.</p>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-navy">Back to Collaborations</a>
    </div>
    <?php else: ?>
    <div data-crt-collection="creator_disputes" data-crt-per-page="15" data-crt-total-db="<?= count($creatorDisputes) ?>">
        <div class="crt-view-toolbar">
            <div class="crt-toolbar-left">
                <div class="crt-search-field">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" data-crt-search placeholder="Search dispute campaign, reason, or brand...">
                </div>
                <select data-crt-status-filter class="crt-filter-select">
                    <option value="all">All Statuses</option>
                    <option value="open">Open</option>
                    <option value="under-review">Under Review</option>
                    <option value="resolved">Resolved</option>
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
            <h3>No Matching Disputes</h3>
            <p>Adjust your search term or status filter.</p>
        </div>
        <div class="crt-view-pane" data-crt-pane="card">
            <div class="crt-cards-grid">
                <?php foreach ($creatorDisputes as $dsp):
                    $st = strtoupper((string)($dsp['status'] ?? 'OPEN'));
                    $stKey = strtolower(str_replace('_', '-', $st));
                    $bName = crtDisplayBrandName((string)($dsp['brand_name'] ?? 'Brand Partner'));
                    $cTitle = crtDisplayTitle((string)($dsp['campaign_title'] ?? ('Campaign #' . $dsp['campaign_id'])));
                    $bAvatar = crtAvatarUrl($dsp['brand_avatar'] ?? '', $bName, (int)($dsp['campaign_id'] ?? 1), $baseUrl);
                    $bSvg = crtAvatarSvg($bName, (int)($dsp['campaign_id'] ?? 1));
                    $searchBlob = strtolower($cTitle . ' ' . $bName . ' ' . ($dsp['reason'] ?? '') . ' ' . $st);
                ?>
                <article class="crt-entity-card" data-crt-item data-status="<?= htmlspecialchars($stKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                    <div>
                        <div class="crt-entity-head">
                            <div class="crt-entity-identity">
                                <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo">
                                <div>
                                    <div style="font-size:0.75rem;font-weight:700;color:#475569;"><?= htmlspecialchars($bName) ?></div>
                                    <h3 class="crt-entity-title"><?= htmlspecialchars($cTitle) ?></h3>
                                    <p class="crt-entity-sub">Raised by <?= htmlspecialchars($dsp['raised_by_name'] ?? 'Party') ?></p>
                                </div>
                            </div>
                            <span class="crt-status-badge <?= htmlspecialchars($stKey) ?>"><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $st)))) ?></span>
                        </div>
                        <p class="crt-entity-quote" style="margin-top:12px;">
                            <strong>Reason:</strong> <?= htmlspecialchars($dsp['reason'] ?? '') ?><br>
                            <?= htmlspecialchars($dsp['details'] ?? '') ?>
                        </p>
                    </div>
                    <div class="crt-entity-actions">
                        <span style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($dsp['budget'] ?? 0)) ?></span>
                        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$dsp['campaign_id'] ?>" class="crt-btn-navy" style="margin-left:auto;">Open Case</a>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="crt-view-pane" data-crt-pane="table" hidden>
            <div class="crt-table-card">
                <div class="crt-table-scroll">
                    <table class="crt-data-table">
                        <thead><tr><th>Campaign</th><th>Brand</th><th>Reason</th><th>Budget</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($creatorDisputes as $dsp):
                                $st = strtoupper((string)($dsp['status'] ?? 'OPEN'));
                                $stKey = strtolower(str_replace('_', '-', $st));
                                $bName = crtDisplayBrandName((string)($dsp['brand_name'] ?? 'Brand Partner'));
                                $cTitle = crtDisplayTitle((string)($dsp['campaign_title'] ?? ('Campaign #' . $dsp['campaign_id'])));
                                $searchBlob = strtolower($cTitle . ' ' . $bName . ' ' . ($dsp['reason'] ?? '') . ' ' . $st);
                            ?>
                            <tr data-crt-item data-status="<?= htmlspecialchars($stKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                                <td style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($cTitle) ?></td>
                                <td><?= htmlspecialchars($bName) ?></td>
                                <td><?= htmlspecialchars($dsp['reason'] ?? '') ?></td>
                                <td style="font-family:var(--font-mono);font-weight:700;"><?= formatINR((float)($dsp['budget'] ?? 0)) ?></td>
                                <td><span class="crt-status-badge <?= htmlspecialchars($stKey) ?>"><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $st)))) ?></span></td>
                                <td><a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$dsp['campaign_id'] ?>" class="crt-btn-navy" style="padding:6px 12px;min-height:32px;font-size:0.76rem;">View</a></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="crt-pagination" data-crt-pagination hidden></div>
    </div>

    <?php
        $creatorSnapshotsList = DemoDataService::getDetailedVerificationSnapshots(null, null, $creatorId, $baseUrl);
        if (!empty($creatorSnapshotsList)):
    ?>
    <section id="crt-verification-history" class="crt-table-card" style="margin-top:22px;padding:18px 20px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
                <h2 style="margin:0;font-size:1.08rem;color:var(--crt-navy);">Verification History &amp; Snapshots</h2>
                <p style="margin:2px 0 0;font-size:0.82rem;color:var(--crt-muted);">Scheduled Hour 1, 12, and 24 checkpoints plus uploaded evidence paths</p>
            </div>
            <span class="crt-status-badge accepted"><?= count($creatorSnapshotsList) ?> Records</span>
        </div>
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
                        <th>Verification Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($creatorSnapshotsList, 0, 25) as $cs): ?>
                    <tr>
                        <td style="font-family:var(--font-mono);">#<?= (int)$cs['campaign_id'] ?> / #<?= (int)$cs['creator_id'] ?></td>
                        <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($cs['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);"><?= htmlspecialchars($cs['post_url']) ?></a></td>
                        <td style="font-weight:700;"><?= htmlspecialchars($cs['checkpoint']) ?></td>
                        <td style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($cs['verified_at_formatted']) ?></td>
                        <td><span class="crt-status-badge <?= $cs['availability_key'] === 'retained' ? 'accepted' : ($cs['availability_key'] === 'removed' ? 'rejected' : 'pending') ?>"><?= htmlspecialchars($cs['availability_status']) ?></span></td>
                        <td style="font-family:var(--font-mono);font-size:0.73rem;"><?= $cs['screenshot_path'] ? htmlspecialchars($cs['screenshot_path']) : 'No file' ?></td>
                        <td style="font-size:0.76rem;color:#334155;"><?= htmlspecialchars($cs['verification_result']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>

<?php else:
    $items = ($view === 'available') ? $availableCampaigns : $creatorCollaborations;
?>
    <!-- ===============================================================
         SECTION: DISCOVER CAMPAIGNS OR MY COLLABORATIONS
         =============================================================== -->
    <?php if (empty($items)): ?>
    <div class="crt-rich-empty">
        <div class="crt-rich-empty-illustration">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
        </div>
        <h3><?= $view === 'available' ? 'No Open Opportunities Right Now' : 'No Active Collaborations Yet' ?></h3>
        <p>
            <?= $view === 'available'
                ? 'New published brand sponsorships will appear here shortly. Check Brand Invitations for direct offers.'
                : 'Accept a Brand Invitation or apply to an open campaign to begin your first escrow-protected collaboration.' ?>
        </p>
        <a href="<?= $baseUrl ?>/campaigns/<?= $view === 'available' ? 'offers.php?tab=invitations' : 'index.php?view=available' ?>" class="crt-btn-gold">
            <?= $view === 'available' ? 'View Brand Invitations' : 'Discover Campaigns' ?>
        </a>
    </div>
    <?php else:
        $collabActiveCnt = 0;
        $collabCompletedCnt = 0;
        if ($view !== 'available') {
            foreach ($items as $cItemCheck) {
                $cstUp = strtoupper((string)($cItemCheck['status'] ?? ''));
                if ($cstUp === 'SETTLED') $collabCompletedCnt++;
                elseif (!in_array($cstUp, ['CANCELLED', 'REJECTED', 'EXPIRED'], true)) $collabActiveCnt++;
            }
        }
    ?>
    <div data-crt-collection="creator_campaigns_<?= htmlspecialchars($view) ?>" data-crt-per-page="15" data-crt-total-db="<?= count($items) ?>">
        <?php if ($view !== 'available'): ?>
        <div class="crt-seg-bar" role="group" aria-label="Separate Active and Completed Collaborations">
            <button type="button" class="crt-seg-pill active" data-crt-filter-pill="all" aria-pressed="true">
                All Collaborations <span class="crt-seg-count"><?= count($items) ?></span>
            </button>
            <button type="button" class="crt-seg-pill" data-crt-filter-pill="active_group" aria-pressed="false">
                🤝 Active Collaborations <span class="crt-seg-count"><?= $collabActiveCnt ?></span>
            </button>
            <button type="button" class="crt-seg-pill" data-crt-filter-pill="settled" aria-pressed="false">
                ✨ Completed Collaborations <span class="crt-seg-count"><?= $collabCompletedCnt ?></span>
            </button>
        </div>
        <?php endif; ?>
        <div class="crt-view-toolbar">
            <div class="crt-toolbar-left">
                <div class="crt-search-field">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" data-crt-search placeholder="Search campaign title, brand, or category...">
                </div>
                <?php if ($view === 'available' && !empty($availableCategories)): ?>
                <select data-crt-category-filter class="crt-filter-select" aria-label="Filter by category">
                    <option value="all">All Categories</option>
                    <?php foreach ($availableCategories as $catName): ?>
                        <option value="<?= htmlspecialchars(strtolower($catName)) ?>"><?= htmlspecialchars($catName) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <?php if ($view === 'available' && !empty($availablePlatforms)): ?>
                <select data-crt-platform-filter class="crt-filter-select" aria-label="Filter by platform">
                    <option value="all">All Platforms</option>
                    <?php foreach ($availablePlatforms as $pKey => $pLbl): ?>
                        <option value="<?= htmlspecialchars($pKey) ?>"><?= htmlspecialchars($pLbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <select data-crt-status-filter class="crt-filter-select" aria-label="Filter by status">
                    <option value="all">All Statuses</option>
                    <?php if ($view === 'available'): ?>
                        <option value="app:not-applied">Open – Eligible to Apply</option>
                        <option value="app:pending">Applied – Pending</option>
                        <option value="app:accepted">Application Accepted</option>
                        <option value="app:rejected">Application Rejected</option>
                    <?php else: ?>
                        <option value="active_group">Active Collaborations (<?= $collabActiveCnt ?>)</option>
                        <option value="settled">Completed Collaborations (<?= $collabCompletedCnt ?>)</option>
                        <option value="awaiting-payment">Awaiting Deposit</option>
                        <option value="funds-held">Funds Held</option>
                        <option value="verifying">Verifying</option>
                        <option value="ready-for-release">Ready For Release</option>
                    <?php endif; ?>
                </select>
                <?php if ($view === 'available'): ?>
                <select data-crt-sort class="crt-filter-select" aria-label="Sort campaigns">
                    <option value="newest">Sort: Newest First</option>
                    <option value="budget_desc">Budget: High to Low</option>
                    <option value="budget_asc">Budget: Low to High</option>
                    <option value="deadline_asc">Deadline: Earliest</option>
                    <option value="brand_asc">Brand: A–Z</option>
                </select>
                <?php endif; ?>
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
            <h3>No Campaigns Match Your Search</h3>
            <p>Try a different keyword or reset the filters above.</p>
        </div>

        <div class="crt-view-pane" data-crt-pane="card">
            <div class="crt-cards-grid">
                <?php foreach ($items as $camp):
                    $st = strtoupper((string)($camp['status'] ?? 'APPROVED'));
                    $stKey = strtolower(str_replace('_', '-', $st));
                    $bName = crtDisplayBrandName((string)($camp['brand_name'] ?? 'Brand Partner'));
                    $cTitle = crtDisplayTitle((string)($camp['title'] ?? 'Campaign'));
                    $bAvatar = crtAvatarUrl($camp['brand_avatar'] ?? '', $bName, (int)($camp['brand_id'] ?? $camp['id']), $baseUrl);
                    $bSvg = crtAvatarSvg($bName, (int)($camp['brand_id'] ?? $camp['id']));
                    $thumb = crtCampaignThumb($camp, $baseUrl);
                    $pct = (int)($camp['progress_percentage'] ?? 0);
                    $deadlineStr = !empty($camp['deadline']) ? date('M d, Y', strtotime($camp['deadline'])) : 'Flexible';
                    $catRaw = trim((string)($camp['category'] ?? 'General'));
                    $appStatRaw = ($view === 'available') ? ($creatorAppliedMap[(int)$camp['id']] ?? '') : '';
                    $appStatKey = $appStatRaw !== '' ? strtolower($appStatRaw) : 'not-applied';
                    $badgeMeta = $appStatRaw !== '' ? $appStatusMeta($appStatRaw) : null;
                    $searchBlob = strtolower($cTitle . ' ' . $bName . ' ' . ($camp['platform'] ?? '') . ' ' . $catRaw . ' ' . $st);
                    $cleanDescr = crtDisplayCopy(
                        (string)($camp['description'] ?? ''),
                        'Collaborate with ' . $bName . ' on a ' . ($camp['deliverable_type'] ?? 'sponsored deliverable') . ' for ' . $catRaw . ' audiences.'
                    );
                    $collabPayload = json_encode([
                        'id' => (int)$camp['id'],
                        'title' => $cTitle,
                        'brand' => $bName,
                        'brand_logo' => $bAvatar,
                        'thumb' => $thumb,
                        'category' => $catRaw,
                        'deliverable_type' => (string)($camp['deliverable_type'] ?? 'Sponsored Deliverable'),
                        'platform' => ucfirst((string)($camp['platform'] ?? 'Social')),
                        'budget' => formatINR((float)($camp['budget'] ?? 0)),
                        'budget_num' => (float)($camp['budget'] ?? 0),
                        'status' => ucwords(strtolower(str_replace('_', ' ', $st))),
                        'statusKey' => $stKey,
                        'app_status' => $appStatRaw,
                        'deadline' => $deadlineStr,
                        'retention' => (int)($camp['retention_hours'] ?? 24) . ' Hours',
                        'description' => $cleanDescr,
                        'requirements' => (string)($camp['requirements'] ?? ''),
                        'progress' => $pct,
                        'content_url' => (string)($camp['content_url'] ?? ''),
                        'is_available' => ($view === 'available'),
                    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    $platSortVal = strtolower(trim((string)($camp['platform'] ?? '')));
                    $deadSortVal = !empty($camp['deadline']) ? (int)strtotime($camp['deadline']) : 9999999999;
                    $budSortVal = number_format((float)($camp['budget'] ?? 0), 2, '.', '');
                ?>
                <article class="crt-entity-card<?= ($view === 'available') ? ' crt-discover-card' : '' ?>" data-crt-item data-status="<?= htmlspecialchars($stKey) ?>" data-category="<?= htmlspecialchars(strtolower($catRaw)) ?>" data-platform="<?= htmlspecialchars($platSortVal) ?>" data-app-status="<?= htmlspecialchars($appStatKey) ?>" data-sort-id="<?= (int)$camp['id'] ?>" data-sort-budget="<?= $budSortVal ?>" data-sort-deadline="<?= $deadSortVal ?>" data-sort-brand="<?= htmlspecialchars(strtolower($bName)) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                    <div>
                        <div class="crt-camp-thumb-wrap"<?= ($view === 'available') ? '' : ' style="border-radius:11px;margin-bottom:12px;"' ?>>
                            <img src="<?= htmlspecialchars($thumb) ?>" alt="<?= htmlspecialchars($view === 'available' ? $bName : $cTitle) ?>" class="crt-camp-thumb">
                            <span class="crt-camp-platform"><?= htmlspecialchars(ucfirst((string)($camp['platform'] ?? 'Social'))) ?></span>
                        </div>
                        <div class="crt-entity-head">
                            <div class="crt-entity-identity">
                                <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo">
                                <?php if ($view === 'available'): ?>
                                <div class="crt-discover-identity-text">
                                    <h3 class="crt-discover-brand-title" title="<?= htmlspecialchars($bName) ?>"><?= htmlspecialchars($bName) ?></h3>
                                    <p class="crt-entity-sub"><?= htmlspecialchars($catRaw) ?> &bull; <?= htmlspecialchars($deadlineStr) ?></p>
                                </div>
                                <?php else: ?>
                                <div>
                                    <div style="font-size:0.76rem;font-weight:700;color:#475569;"><?= htmlspecialchars($bName) ?></div>
                                    <h3 class="crt-entity-title"><?= htmlspecialchars($cTitle) ?></h3>
                                    <p class="crt-entity-sub"><?= htmlspecialchars($catRaw) ?> &bull; Deadline: <?= htmlspecialchars($deadlineStr) ?></p>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($badgeMeta): ?>
                                <span class="crt-status-badge <?= htmlspecialchars($badgeMeta['cls']) ?>"><?= htmlspecialchars($badgeMeta['label']) ?></span>
                            <?php else: ?>
                                <span class="crt-status-badge <?= htmlspecialchars($stKey) ?>"><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $st)))) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($view === 'available'): ?>
                        <div class="crt-discover-camp-title" title="<?= htmlspecialchars($cTitle) ?>"><?= htmlspecialchars($cTitle) ?></div>
                        <?php endif; ?>
                        <p class="<?= ($view === 'available') ? 'crt-discover-desc' : '' ?>"<?= ($view === 'available') ? '' : ' style="margin:10px 0 0;font-size:0.83rem;color:var(--crt-muted);line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;"' ?>>
                            <?= htmlspecialchars($cleanDescr) ?>
                        </p>
                    </div>
                    <div>
                        <div class="crt-entity-metrics"<?= ($view === 'available') ? '' : ' style="margin-bottom:12px;"' ?>>
                            <div>
                                <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Contract Value</div>
                                <div class="crt-money-val"><?= formatINR((float)($camp['budget'] ?? 0)) ?></div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-size:0.7rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Retention Window</div>
                                <div style="font-weight:700;color:var(--crt-navy);font-size:0.86rem;"><?= (int)($camp['retention_hours'] ?? 24) ?> Hours</div>
                            </div>
                        </div>
                        <?php if ($view !== 'available'):
                            $msInfoC = $camp['milestone_summary'] ?? null;
                            $retTrC = $camp['retention_tracker'] ?? null;
                            $relC = (float)($msInfoC['released_amount'] ?? 0);
                            $penC = (float)($msInfoC['pending_total'] ?? (float)($camp['budget'] ?? 0));
                            $nextC = $msInfoC['next_milestone'] ?? null;
                            $expDateC = !empty($msInfoC['expected_release_date']) ? date('M d, Y', strtotime((string)$msInfoC['expected_release_date'])) : $deadlineStr;
                            $daysLeftC = $camp['days_to_deadline'] ?? null;
                            $retDaysC = (int)($camp['retention_days'] ?? 0);
                        ?>
                        <div class="crt-detail-box" style="display:grid;grid-template-columns:1fr 1fr;gap:6px 10px;padding:8px 10px;margin-bottom:10px;border-radius:9px;font-size:0.74rem;color:var(--crt-text);">
                            <?php
                                $hasLedgerDeposit = !array_key_exists('has_escrow_ledger_deposit', $camp) || !empty($camp['has_escrow_ledger_deposit']);
                                $campSecuredInEscrow = $hasLedgerDeposit && in_array($st, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'REVIEW_REQUIRED', 'READY_FOR_RELEASE', 'SETTLED'], true);
                            ?>
                            <div style="grid-column:1 / -1;font-size:0.73rem;font-weight:700;color:<?= $campSecuredInEscrow ? 'var(--crt-green)' : '#b45309' ?>;">
                                <?= $campSecuredInEscrow
                                    ? ('&check; Brand has secured ' . formatINR((float)($camp['budget'] ?? 0)) . ' in escrow')
                                    : 'Invitation Accepted – Awaiting Brand Escrow Deposit (Deliverable upload locked until funded)' ?>
                            </div>
                            <div>Released: <strong style="color:var(--crt-green);font-family:monospace;"><?= formatINR($relC) ?></strong></div>
                            <div>Pending: <strong style="color:var(--crt-navy);font-family:monospace;"><?= formatINR($penC) ?></strong></div>
                            <div>Retention: <strong><?= $retDaysC > 0 ? ($retDaysC . 'd (' . (int)($retTrC['days_completed'] ?? 0) . '/' . $retDaysC . 'd)') : ((int)($camp['retention_hours'] ?? 24) . 'h') ?></strong></div>
                            <div>Deadline: <strong><?= $daysLeftC !== null ? ($daysLeftC >= 0 ? $daysLeftC . 'd left' : 'Past due') : $deadlineStr ?></strong></div>
                            <?php if ($nextC): ?>
                            <div style="grid-column:1 / -1;font-size:0.72rem;color:var(--crt-muted);">Next Milestone: <strong><?= htmlspecialchars((string)$nextC['title']) ?></strong> (Est. <?= htmlspecialchars($expDateC) ?>)</div>
                            <?php endif; ?>
                        </div>
                        <div class="crt-progress-wrap" style="margin-bottom:12px;">
                            <div class="crt-progress-meta">
                                <span>Collaboration Progress</span>
                                <span><?= $pct ?>%</span>
                            </div>
                            <div class="crt-progress-track">
                                <div class="crt-progress-fill" style="width:<?= $pct ?>%;"></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="crt-entity-actions">
                            <button type="button" class="crt-btn-outline" data-crt-collab-detail='<?= htmlspecialchars($collabPayload, ENT_QUOTES, 'UTF-8') ?>'>
                                View Details
                            </button>
                            <?php if ($view === 'available'): ?>
                                <?php if ($badgeMeta): ?>
                                    <span class="crt-status-badge <?= htmlspecialchars($badgeMeta['cls']) ?>" style="margin-left:auto;cursor:default;user-select:none;">
                                        <?= htmlspecialchars($badgeMeta['label']) ?>
                                    </span>
                                <?php else: ?>
                                    <button type="button" class="crt-btn-gold" style="margin-left:auto;" data-crt-open-apply='<?= htmlspecialchars($collabPayload, ENT_QUOTES, 'UTF-8') ?>' data-crt-camp-id="<?= (int)$camp['id'] ?>">
                                        Apply Now
                                    </button>
                                <?php endif; ?>
                            <?php else: ?>
                                <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$camp['id'] ?>" class="crt-btn-navy" style="margin-left:auto;">
                                    View Contract
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="crt-view-pane" data-crt-pane="table" hidden>
            <div class="crt-table-card">
                <div class="crt-table-scroll">
                    <table class="crt-data-table">
                        <thead>
                            <tr>
                                <?php if ($view === 'available'): ?>
                                <th>Brand</th>
                                <th>Deliverable</th>
                                <?php else: ?>
                                <th>Campaign</th>
                                <th>Brand</th>
                                <?php endif; ?>
                                <th>Platform</th>
                                <th>Budget</th>
                                <th>Deadline</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $camp):
                                $st = strtoupper((string)($camp['status'] ?? 'APPROVED'));
                                $stKey = strtolower(str_replace('_', '-', $st));
                                $bName = crtDisplayBrandName((string)($camp['brand_name'] ?? 'Brand Partner'));
                                $cTitle = crtDisplayTitle((string)($camp['title'] ?? 'Campaign'));
                                $bAvatar = crtAvatarUrl($camp['brand_avatar'] ?? '', $bName, (int)($camp['brand_id'] ?? $camp['id']), $baseUrl);
                                $bSvg = crtAvatarSvg($bName, (int)($camp['brand_id'] ?? $camp['id']));
                                $pct = (int)($camp['progress_percentage'] ?? 0);
                                $deadlineStr = !empty($camp['deadline']) ? date('M d, Y', strtotime($camp['deadline'])) : 'Flexible';
                                $catRaw = trim((string)($camp['category'] ?? 'General'));
                                $appStatRaw = ($view === 'available') ? ($creatorAppliedMap[(int)$camp['id']] ?? '') : '';
                                $appStatKey = $appStatRaw !== '' ? strtolower($appStatRaw) : 'not-applied';
                                $badgeMeta = $appStatRaw !== '' ? $appStatusMeta($appStatRaw) : null;
                                $thumb = crtCampaignThumb($camp, $baseUrl);
                                $searchBlob = strtolower($cTitle . ' ' . $bName . ' ' . ($camp['platform'] ?? '') . ' ' . $catRaw . ' ' . $st);
                                $collabPayload = json_encode([
                                    'id' => (int)$camp['id'],
                                    'title' => $cTitle,
                                    'brand' => $bName,
                                    'brand_logo' => $bAvatar,
                                    'thumb' => $thumb,
                                    'category' => $catRaw,
                                    'deliverable_type' => (string)($camp['deliverable_type'] ?? 'Sponsored Deliverable'),
                                    'platform' => ucfirst((string)($camp['platform'] ?? 'Social')),
                                    'budget' => formatINR((float)($camp['budget'] ?? 0)),
                                    'budget_num' => (float)($camp['budget'] ?? 0),
                                    'status' => ucwords(strtolower(str_replace('_', ' ', $st))),
                                    'statusKey' => $stKey,
                                    'app_status' => $appStatRaw,
                                    'deadline' => $deadlineStr,
                                    'retention' => (int)($camp['retention_hours'] ?? 24) . ' Hours',
                                    'description' => crtDisplayCopy(
                                        (string)($camp['description'] ?? ''),
                                        'Collaborate with ' . $bName . ' on a ' . ($camp['deliverable_type'] ?? 'sponsored deliverable') . ' for ' . $catRaw . ' audiences.'
                                    ),
                                    'requirements' => (string)($camp['requirements'] ?? ''),
                                    'progress' => $pct,
                                    'content_url' => (string)($camp['content_url'] ?? ''),
                                    'is_available' => ($view === 'available'),
                                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                                $platSortVal = strtolower(trim((string)($camp['platform'] ?? '')));
                                $deadSortVal = !empty($camp['deadline']) ? (int)strtotime($camp['deadline']) : 9999999999;
                                $budSortVal = number_format((float)($camp['budget'] ?? 0), 2, '.', '');
                            ?>
                            <tr data-crt-item data-status="<?= htmlspecialchars($stKey) ?>" data-category="<?= htmlspecialchars(strtolower($catRaw)) ?>" data-platform="<?= htmlspecialchars($platSortVal) ?>" data-app-status="<?= htmlspecialchars($appStatKey) ?>" data-sort-id="<?= (int)$camp['id'] ?>" data-sort-budget="<?= $budSortVal ?>" data-sort-deadline="<?= $deadSortVal ?>" data-sort-brand="<?= htmlspecialchars(strtolower($bName)) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                                <?php if ($view === 'available'): ?>
                                <td>
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo" style="width:34px;height:34px;">
                                        <div>
                                            <div style="font-weight:600;font-size:0.95rem;color:var(--crt-navy);"><?= htmlspecialchars($bName) ?></div>
                                            <div style="font-size:0.74rem;color:var(--crt-muted);"><?= htmlspecialchars($catRaw) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td style="font-size:0.82rem;color:var(--crt-text);font-weight:600;">
                                    <?= htmlspecialchars((string)($camp['deliverable_type'] ?? 'Sponsored Deliverable')) ?>
                                </td>
                                <?php else: ?>
                                <td>
                                    <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($cTitle) ?></div>
                                    <div style="font-size:0.74rem;color:var(--crt-muted);"><?= htmlspecialchars($catRaw) ?></div>
                                </td>
                                <td>
                                    <div style="display:flex;align-items:center;gap:8px;">
                                        <img src="<?= htmlspecialchars($bAvatar) ?>" data-fallback="<?= htmlspecialchars($bSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($bName) ?>" class="crt-avatar-img brand-logo" style="width:32px;height:32px;">
                                        <span><?= htmlspecialchars($bName) ?></span>
                                    </div>
                                </td>
                                <?php endif; ?>
                                <td><span class="platform-pill <?= htmlspecialchars(strtolower((string)($camp['platform'] ?? 'youtube'))) ?>"><?= htmlspecialchars(ucfirst((string)($camp['platform'] ?? 'Social'))) ?></span></td>
                                <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($camp['budget'] ?? 0)) ?></td>
                                <td style="font-size:0.8rem;color:var(--crt-muted);"><?= htmlspecialchars($deadlineStr) ?></td>
                                <td>
                                    <?php if ($badgeMeta): ?>
                                        <span class="crt-status-badge <?= htmlspecialchars($badgeMeta['cls']) ?>"><?= htmlspecialchars($badgeMeta['label']) ?></span>
                                    <?php else: ?>
                                        <span class="crt-status-badge <?= htmlspecialchars($stKey) ?>"><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $st)))) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;">
                                        <button type="button" class="crt-btn-outline" style="padding:6px 10px;min-height:32px;font-size:0.76rem;" data-crt-collab-detail='<?= htmlspecialchars($collabPayload, ENT_QUOTES, 'UTF-8') ?>'>View Details</button>
                                        <?php if ($view === 'available'): ?>
                                            <?php if ($badgeMeta): ?>
                                                <span class="crt-status-badge <?= htmlspecialchars($badgeMeta['cls']) ?>" style="cursor:default;user-select:none;"><?= htmlspecialchars($badgeMeta['label']) ?></span>
                                            <?php else: ?>
                                                <button type="button" class="crt-btn-gold" style="padding:6px 12px;min-height:32px;font-size:0.76rem;" data-crt-open-apply='<?= htmlspecialchars($collabPayload, ENT_QUOTES, 'UTF-8') ?>'>Apply Now</button>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$camp['id'] ?>" class="crt-btn-navy" style="padding:6px 10px;min-height:32px;font-size:0.76rem;">Contract</a>
                                        <?php endif; ?>
                                    </div>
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

    <?php
        $creatorSnapshotsList = DemoDataService::getDetailedVerificationSnapshots(null, null, $creatorId, $baseUrl);
        if (!empty($creatorSnapshotsList)):
    ?>
    <section id="crt-verification-history" class="crt-table-card" style="margin-top:22px;padding:18px 20px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
                <h2 style="margin:0;font-size:1.08rem;color:var(--crt-navy);">Verification History &amp; Snapshots</h2>
                <p style="margin:2px 0 0;font-size:0.82rem;color:var(--crt-muted);">Scheduled Hour 1, 12, and 24 checkpoints plus uploaded evidence paths</p>
            </div>
            <span class="crt-status-badge accepted"><?= count($creatorSnapshotsList) ?> Records</span>
        </div>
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
                        <th>Verification Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($creatorSnapshotsList, 0, 25) as $cs): ?>
                    <tr>
                        <td style="font-family:var(--font-mono);">#<?= (int)$cs['campaign_id'] ?> / #<?= (int)$cs['creator_id'] ?></td>
                        <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($cs['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--crt-navy);"><?= htmlspecialchars($cs['post_url']) ?></a></td>
                        <td style="font-weight:700;"><?= htmlspecialchars($cs['checkpoint']) ?></td>
                        <td style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($cs['verified_at_formatted']) ?></td>
                        <td><span class="crt-status-badge <?= $cs['availability_key'] === 'retained' ? 'accepted' : ($cs['availability_key'] === 'removed' ? 'rejected' : 'pending') ?>"><?= htmlspecialchars($cs['availability_status']) ?></span></td>
                        <td style="font-family:var(--font-mono);font-size:0.73rem;"><?= $cs['screenshot_path'] ? htmlspecialchars($cs['screenshot_path']) : 'No file' ?></td>
                        <td style="font-size:0.76rem;color:#334155;"><?= htmlspecialchars($cs['verification_result']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <!-- Collaboration / Campaign Details Modal -->
    <div id="crtCollabDetailModal" data-base-url="<?= htmlspecialchars($baseUrl) ?>" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtCollabModalTitle">
        <div class="crt-modal">
            <div class="crt-modal-head">
                <h3 id="crtCollabModalTitle">Campaign Details</h3>
                <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="crt-modal-body">
                <div id="crtCmThumbWrap" class="crt-app-thumb-wrap" style="margin-bottom:4px;">
                    <img id="crtCmThumb" src="<?= htmlspecialchars(crtAvatarSvg('Campaign', 0)) ?>" alt="Campaign preview">
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                    <div style="display:flex;align-items:center;gap:10px;">
                        <img id="crtCmBrandLogo" src="<?= htmlspecialchars(crtAvatarSvg('Brand', 1)) ?>" alt="Brand" class="crt-avatar-img brand-logo" style="width:40px;height:40px;">
                        <div>
                            <div id="crtCmCategory" style="font-size:0.74rem;font-weight:700;color:var(--crt-muted);"></div>
                            <h4 id="crtCmTitle" style="margin:0;font-size:1.06rem;color:var(--crt-navy);"></h4>
                        </div>
                    </div>
                    <span id="crtCmStatus" class="crt-status-badge held"></span>
                </div>
                <div class="crt-detail-grid">
                    <div class="crt-detail-box"><div class="crt-detail-label">Brand Sponsor</div><div class="crt-detail-val" id="crtCmBrand"></div></div>
                    <div class="crt-detail-box"><div class="crt-detail-label">Contract Budget</div><div class="crt-detail-val" id="crtCmBudget"></div></div>
                    <div class="crt-detail-box"><div class="crt-detail-label">Deliverables</div><div class="crt-detail-val" id="crtCmDeliverable"></div></div>
                    <div class="crt-detail-box"><div class="crt-detail-label">Deadline</div><div class="crt-detail-val" id="crtCmDeadline"></div></div>
                    <div class="crt-detail-box" style="grid-column:1 / -1;"><div class="crt-detail-label">Platform &amp; Retention Window</div><div class="crt-detail-val" id="crtCmPlatform"></div></div>
                </div>
                <div class="crt-detail-box">
                    <div class="crt-detail-label">Campaign Description</div>
                    <p id="crtCmDesc" style="margin:4px 0 0;font-size:0.86rem;line-height:1.5;color:var(--crt-text);"></p>
                </div>
                <div id="crtCmReqWrap" class="crt-detail-box" hidden>
                    <div class="crt-detail-label">Requirements</div>
                    <p id="crtCmReq" style="margin:4px 0 0;font-size:0.84rem;line-height:1.5;color:var(--crt-text);"></p>
                </div>
                <div id="crtCmUrlWrap" class="crt-detail-box" hidden>
                    <div class="crt-detail-label">Submitted Deliverable Link</div>
                    <a id="crtCmUrl" href="#" target="_blank" rel="noopener noreferrer" style="font-family:var(--font-mono);font-size:0.82rem;color:var(--crt-navy);word-break:break-all;"></a>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;">
                    <a id="crtCmVerifyLink" href="<?= $baseUrl ?>/verification.php" class="crt-btn-outline">Submit Deliverables</a>
                    <a id="crtCmDisputeLink" href="<?= $baseUrl ?>/campaigns/index.php?view=my&section=disputes" class="crt-btn-outline">Disputes</a>
                    <button type="button" class="crt-btn-outline" data-crt-close-modal>Close</button>
                    <button type="button" id="crtCmApplyBtn" class="crt-btn-gold" hidden>Apply Now</button>
                    <a id="crtCmContractLink" href="<?= $baseUrl ?>/contracts.php" class="crt-btn-navy">Open Full Contract</a>
                </div>
            </div>
        </div>
    </div>

    <?php
        $creatorApplyDefaults = DemoDataService::getCreatorApplicationDefaults($creatorId);
    ?>
    <!-- In-Page Creator Application Form Modal -->
    <div id="crtApplyModal" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtApplyModalTitle">
        <div class="crt-modal crt-modal-wide">
            <div class="crt-modal-head">
                <h3 id="crtApplyModalTitle">Apply to Sponsorship Campaign</h3>
                <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="crt-modal-body">
                <form method="POST" action="<?= $baseUrl ?>/campaigns/index.php?view=available" style="display:flex;flex-direction:column;gap:16px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="creator_apply_campaign" value="1">
                    <input type="hidden" name="campaign_id" id="crtApplyCampId" value="">

                    <!-- Section A: Campaign Information -->
                    <section class="crt-apply-section" aria-label="Campaign Information">
                        <div class="crt-apply-sec-head">
                            <h4>Section A &ndash; Campaign Information</h4>
                            <span class="crt-apply-sec-tag">Verified Brand Terms</span>
                        </div>
                        <div class="crt-detail-box" style="display:flex;align-items:center;gap:12px;padding:10px 12px;border-radius:10px;margin-bottom:12px;">
                            <img id="crtApplyBrandLogo" src="<?= htmlspecialchars(crtAvatarSvg('Brand', 1)) ?>" alt="Brand" class="crt-avatar-img brand-logo" style="width:44px;height:44px;">
                            <div style="min-width:0;flex:1;">
                                <div id="crtApplyBrandName" style="font-size:0.78rem;font-weight:700;color:var(--crt-muted);"></div>
                                <div id="crtApplyCampaignTitle" style="font-size:1rem;font-weight:800;color:var(--crt-navy);line-height:1.3;"></div>
                            </div>
                        </div>
                        <div class="crt-apply-form-grid">
                            <div class="crt-detail-box"><div class="crt-detail-label">Campaign Category</div><div class="crt-detail-val" id="crtApplyCategory">-</div></div>
                            <div class="crt-detail-box"><div class="crt-detail-label">Campaign Deadline</div><div class="crt-detail-val" id="crtApplyDeadline">-</div></div>
                            <div class="crt-detail-box"><div class="crt-detail-label">Required Platform</div><div class="crt-detail-val" id="crtApplyPlatform">-</div></div>
                            <div class="crt-apply-budget-box">
                                <div class="crt-detail-label">Campaign Budget (INR)</div>
                                <div class="crt-apply-budget-val" id="crtApplyBudgetDisplay">₹0.00</div>
                                <div class="crt-apply-budget-note">Brand-approved fixed amount</div>
                            </div>
                        </div>
                    </section>

                    <!-- Section B: Creator Information -->
                    <section class="crt-apply-section" aria-label="Creator Information">
                        <div class="crt-apply-sec-head">
                            <h4>Section B &ndash; Creator Information</h4>
                            <span class="crt-apply-sec-tag">Profile Prefilled</span>
                        </div>
                        <div class="crt-apply-form-grid">
                            <div>
                                <label class="form-label" for="crtApplyCreatorName">Creator Name <span class="crt-req-star">*</span></label>
                                <input id="crtApplyCreatorName" type="text" value="<?= htmlspecialchars($creatorApplyDefaults['creator_name']) ?>" readonly class="form-input crt-apply-readonly-input">
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyCreatorEmail">Email Address <span class="crt-req-star">*</span></label>
                                <input id="crtApplyCreatorEmail" type="email" value="<?= htmlspecialchars($creatorApplyDefaults['creator_email']) ?>" readonly class="form-input crt-apply-readonly-input">
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyInstaUrl">Instagram Profile URL</label>
                                <input id="crtApplyInstaUrl" type="text" name="instagram_url" value="<?= htmlspecialchars($creatorApplyDefaults['instagram_url']) ?>" placeholder="https://instagram.com/yourhandle" class="form-input">
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyYtUrl">YouTube Channel URL <span style="font-weight:500;color:var(--crt-muted);">(Optional)</span></label>
                                <input id="crtApplyYtUrl" type="text" name="youtube_url" value="<?= htmlspecialchars($creatorApplyDefaults['youtube_url']) ?>" placeholder="https://youtube.com/@yourchannel" class="form-input">
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyPortfolioUrl">Portfolio URL</label>
                                <input id="crtApplyPortfolioUrl" type="text" name="portfolio_url" value="<?= htmlspecialchars($creatorApplyDefaults['portfolio_url']) ?>" placeholder="https://yourportfolio.com" class="form-input">
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyFollowers">Follower Count <span style="font-weight:500;color:var(--crt-muted);">(Optional)</span></label>
                                <input id="crtApplyFollowers" type="text" name="follower_count" value="<?= htmlspecialchars($creatorApplyDefaults['follower_count']) ?>" placeholder="e.g. 50,000" class="form-input">
                            </div>
                            <div style="grid-column: 1 / -1;">
                                <label class="form-label" for="crtApplyEngagement">Average Engagement Rate <span style="font-weight:500;color:var(--crt-muted);">(Optional)</span></label>
                                <input id="crtApplyEngagement" type="text" name="engagement_rate" value="<?= htmlspecialchars($creatorApplyDefaults['engagement_rate']) ?>" placeholder="e.g. 4.8% average reel engagement" class="form-input">
                            </div>
                        </div>
                    </section>

                    <!-- Section C: Collaboration Proposal -->
                    <section class="crt-apply-section" aria-label="Collaboration Proposal">
                        <div class="crt-apply-sec-head">
                            <h4>Section C &ndash; Collaboration Proposal</h4>
                            <span class="crt-apply-sec-tag">Pitch &amp; Deliverables</span>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:12px;">
                            <div>
                                <label class="form-label" for="crtApplyMsg">Content Idea / Campaign Pitch <span class="crt-req-star">*</span></label>
                                <textarea id="crtApplyMsg" name="proposal_message" rows="5" required placeholder="Describe your creative hook, storytelling flow, call-to-action, and how you will showcase the brand authentically..." class="form-textarea"></textarea>
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyExp">Relevant Experience <span style="font-weight:500;color:var(--crt-muted);">(Optional)</span></label>
                                <textarea id="crtApplyExp" name="relevant_experience" rows="3" placeholder="Share past brand sponsorships, product reviews, or campaign results in this niche..." class="form-textarea"><?= htmlspecialchars($creatorApplyDefaults['experience']) ?></textarea>
                            </div>
                            <div class="crt-detail-box">
                                <div class="crt-detail-label">Expected Deliverables</div>
                                <div class="crt-detail-val" id="crtApplyDelivText" style="margin-top:2px;">-</div>
                                <p id="crtApplyReqText" style="margin:6px 0 0;font-size:0.8rem;color:var(--crt-muted);line-height:1.45;"></p>
                                <label class="crt-deliverables-confirm">
                                    <input type="checkbox" name="deliverables_confirmed" id="crtApplyDelivConfirm" value="1" required>
                                    <span>I confirm I will fulfill the required deliverables and maintain the live content through the brand's retention period. <span class="crt-req-star">*</span></span>
                                </label>
                            </div>
                            <div>
                                <label class="form-label" for="crtApplyAddMsg">Additional Message <span style="font-weight:500;color:var(--crt-muted);">(Optional)</span></label>
                                <textarea id="crtApplyAddMsg" name="additional_message" rows="2" placeholder="Any production notes, turnaround expectations, or questions..." class="form-textarea"></textarea>
                            </div>
                        </div>
                    </section>

                    <div style="display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;">
                        <button type="button" class="crt-btn-outline" data-crt-close-modal>Cancel</button>
                        <button type="submit" class="crt-btn-gold">Apply Now</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php if ($autoApplyCampId > 0): ?>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const autoBtn = document.querySelector('[data-crt-camp-id="<?= $autoApplyCampId ?>"]');
        if (autoBtn) autoBtn.click();
    });
    </script>
    <?php endif; ?>
<?php endif; ?>
