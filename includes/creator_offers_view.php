<?php
/**
 * CreatorTrust — Creator Offers Module (My Applications & Brand Invitations)
 * Scoped strictly to logged-in creator ($user['id']).
 * Renders inside campaigns/offers.php when $role === 'creator'.
 */

$creatorId = (int)$user['id'];
$baseUrl = BASE_URL;
$tab = ($tab === 'applications') ? 'applications' : 'invitations';
$pageSubtitle = $tab === 'applications'
    ? 'Campaigns you have applied to, ordered newest first with brand and category details.'
    : 'Direct sponsorship invitations received from brands — accept or decline securely.';

$creatorAvatarSrc = crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'Creator', $creatorId, $baseUrl);
$creatorAvatarSvg = crtAvatarSvg($user['name'] ?? 'Creator', $creatorId);
$totalOfferRecords = count($offers);

$formatOfferBadge = function (string $rawStatus, bool $isApplication): string {
    $st = strtoupper($rawStatus);
    if ($isApplication) {
        if ($st === 'PENDING') return 'Applied – Pending';
        if ($st === 'ACCEPTED') return 'Application Approved';
        if ($st === 'REJECTED' || $st === 'DECLINED') return 'Application Rejected';
        if ($st === 'EXPIRED') return 'Application Expired';
    }
    if ($st === 'DECLINED' || $st === 'REJECTED') return 'Rejected';
    if ($st === 'EXPIRED') return 'Expired';
    if ($st === 'ACCEPTED') return 'Accepted';
    return ucfirst(strtolower($st));
};
$offerStatusCounts = ['all' => $totalOfferRecords, 'pending' => 0, 'accepted' => 0, 'rejected_expired' => 0];
foreach ($offers as $ofRow) {
    $ost = strtoupper((string)($ofRow['status'] ?? 'PENDING'));
    if ($ost === 'PENDING') $offerStatusCounts['pending']++;
    elseif ($ost === 'ACCEPTED') $offerStatusCounts['accepted']++;
    elseif (in_array($ost, ['REJECTED', 'DECLINED', 'EXPIRED'], true)) $offerStatusCounts['rejected_expired']++;
}
?>

<div class="crt-module-header">
    <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="crt-emoji-badge gold"><?= $tab === 'applications' ? '📝 My Applications' : '🔔 New &amp; Active Invitations' ?></span>
            <span class="crt-emoji-badge green">🛡️ Brand-Verified Escrow</span>
        </div>
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <h1 class="crt-module-title"><?= $tab === 'applications' ? 'My Applications' : 'My Invitations' ?></h1>
            <span class="crt-creator-chip" title="Logged-in creator profile">
                <img src="<?= htmlspecialchars($creatorAvatarSrc) ?>"
                     data-fallback="<?= htmlspecialchars($creatorAvatarSvg) ?>"
                     onerror="this.onerror=null;this.src=this.dataset.fallback;"
                     alt="<?= htmlspecialchars($user['name'] ?? 'Creator') ?>">
                <span><?= htmlspecialchars($user['name'] ?? 'Creator') ?></span>
            </span>
        </div>
        <p class="crt-module-sub"><?= htmlspecialchars($pageSubtitle) ?></p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="<?= $tab === 'invitations' ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            🔔 My Invitations (<?= (int)$invitationCount ?>)
        </a>
        <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=applications" class="<?= $tab === 'applications' ? 'crt-btn-navy' : 'crt-btn-outline' ?>">
            📝 My Applications (<?= (int)$applicationCount ?>)
        </a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-btn-outline">
            🤝 Collaborations
        </a>
        <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">
            🎯 Discover Campaigns
        </a>
    </div>
</div>

<?php if (!empty($notice)): ?>
<div class="crt-alert <?= $noticeType === 'error' ? 'error' : 'success' ?>" role="status">
    <span><?= htmlspecialchars(crtDisplayTitle((string)$notice)) ?></span>
</div>
<?php endif; ?>

<?php if (empty($offers)): ?>
<div class="crt-rich-empty">
    <div class="crt-rich-empty-illustration">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
            <polyline points="22,6 12,13 2,6"></polyline>
        </svg>
    </div>
    <h3><?= $tab === 'applications' ? '✨ No Applications Submitted Yet' : '🔔 No Brand Invitations Yet' ?></h3>
    <p>
        <?= $tab === 'applications'
            ? 'You have not applied to any brand sponsorships yet. Browse approved campaigns and submit your pitch.'
            : 'Brands have not sent direct invitations yet. Apply to open sponsorships to build your CreatorTrust track record.' ?>
    </p>
    <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-btn-gold">🎯 Discover Campaigns</a>
</div>
<?php else: ?>
<div data-crt-collection="offers_<?= htmlspecialchars($tab) ?>" data-crt-per-page="15" data-crt-total-db="<?= $totalOfferRecords ?>">
    <div class="crt-seg-bar" role="group" aria-label="<?= $tab === 'applications' ? 'Application Segments' : 'Invitation Segments' ?>">
        <button type="button" class="crt-seg-pill active" data-crt-filter-pill="all" aria-pressed="true">
            All <span class="crt-seg-count"><?= $offerStatusCounts['all'] ?></span>
        </button>
        <button type="button" class="crt-seg-pill" data-crt-filter-pill="pending" aria-pressed="false">
            <?= $tab === 'applications' ? '⏳ Pending Review' : '🔔 New Invitations' ?> <span class="crt-seg-count"><?= $offerStatusCounts['pending'] ?></span>
        </button>
        <button type="button" class="crt-seg-pill" data-crt-filter-pill="accepted" aria-pressed="false">
            ✅ <?= $tab === 'applications' ? 'Accepted Applications' : 'Accepted Invitations' ?> <span class="crt-seg-count"><?= $offerStatusCounts['accepted'] ?></span>
        </button>
        <button type="button" class="crt-seg-pill" data-crt-filter-pill="rejected_expired" aria-pressed="false">
            ⚠️ <?= $tab === 'applications' ? 'Rejected / Expired Applications' : 'Rejected / Expired' ?> <span class="crt-seg-count"><?= $offerStatusCounts['rejected_expired'] ?></span>
        </button>
    </div>

    <!-- Toolbar: Search + Status Filter + Card/Table Toggle -->
    <div class="crt-view-toolbar">
        <div class="crt-toolbar-left">
            <div class="crt-search-field">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="text" data-crt-search placeholder="Search brand, campaign title, or category..." aria-label="Search offers">
            </div>
            <select data-crt-status-filter class="crt-filter-select" aria-label="Filter by status">
                <option value="all">All Statuses (<?= $totalOfferRecords ?>)</option>
                <option value="pending"><?= $tab === 'applications' ? 'Applied – Pending' : 'New / Pending' ?></option>
                <option value="accepted"><?= $tab === 'applications' ? 'Application Approved' : 'Accepted' ?></option>
                <option value="rejected_expired">Rejected / Expired (<?= $offerStatusCounts['rejected_expired'] ?>)</option>
                <option value="rejected"><?= $tab === 'applications' ? 'Application Rejected' : 'Rejected' ?></option>
                <option value="expired">Expired</option>
            </select>
        </div>
        <div class="crt-toolbar-right">
            <span data-crt-count-label style="font-size:0.8rem;color:var(--crt-muted);font-weight:600;"></span>
            <div class="crt-view-switcher" role="group" aria-label="Switch View">
                <button type="button" class="crt-view-btn active" data-crt-view-btn="card" aria-pressed="true">Card View</button>
                <button type="button" class="crt-view-btn" data-crt-view-btn="table" aria-pressed="false">Table View</button>
            </div>
        </div>
    </div>

    <div data-crt-filtered-empty hidden class="crt-rich-empty" style="margin-bottom:18px;">
        <h3>No Matching Records</h3>
        <p>Try clearing your search term or switching the status filter above.</p>
    </div>

    <!-- CARD VIEW -->
    <div class="crt-view-pane" data-crt-pane="card">
        <div class="crt-cards-grid">
            <?php foreach ($offers as $offer):
                $isApplication = (($offer['offer_type'] ?? 'INVITATION') === 'APPLICATION');
                $status = strtoupper((string)($offer['status'] ?? 'PENDING'));
                $statusKey = ($status === 'DECLINED') ? 'rejected' : strtolower($status);
                $statusLabel = $formatOfferBadge($status, $isApplication);
                $campTitle = crtDisplayTitle((string)($offer['title'] ?? $offer['campaign_title'] ?? 'Campaign'));
                $brandName = crtDisplayBrandName((string)($offer['brand_name'] ?? 'Brand Partner'));
                $brandId = (int)($offer['brand_id'] ?? $offer['campaign_id'] ?? 1);
                $category = trim((string)($offer['category'] ?? 'General'));
                $brandLogoSrc = crtAvatarUrl($offer['brand_avatar'] ?? '', $brandName, $brandId, $baseUrl);
                $brandFallbackSvg = crtAvatarSvg($brandName, $brandId);
                $campThumbSrc = crtCampaignThumb($offer, $baseUrl);
                $dateLabel = !empty($offer['created_at']) ? date('M d, Y', strtotime($offer['created_at'])) : 'Recent';
                $deadlineLabel = !empty($offer['deadline']) ? date('M d, Y', strtotime($offer['deadline'])) : 'Flexible';
                $delivReq = trim((string)($offer['deliverable_type'] ?? 'Sponsored Content'));
                $reqReach = trim((string)($offer['min_followers'] ?? ($offer['follower_range'] ?? 'Any')));
                $retDays = (int)($offer['retention_days'] ?? 0);
                $retHours = (int)($offer['retention_hours'] ?? 24);
                $retentionLabel = $retDays > 0 ? ($retDays . ' Days') : ($retHours . ' Hours');
                $campDesc = trim((string)($offer['description'] ?? ''));
                $campReqs = trim((string)($offer['requirements'] ?? ''));
                $campStatusUpper = strtoupper((string)($offer['campaign_status'] ?? ''));
                $escrowSt = strtoupper((string)($offer['escrow_status'] ?? ''));
                $offerEscSt = strtoupper((string)($offer['offer_escrow_status'] ?? ''));
                $isEscrowFunded = ($offerEscSt === 'FUNDED')
                    || in_array($escrowSt, ['HELD', 'RELEASED'], true)
                    || in_array($campStatusUpper, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'], true);
                $securedAmtFormatted = formatINR((float)($offer['offered_amount'] ?? $offer['budget'] ?? 0));
                if ($status === 'ACCEPTED') {
                    $escrowFundingLabel = $isEscrowFunded ? "Brand has secured {$securedAmtFormatted} in escrow" : 'Invitation Accepted – Awaiting Brand Escrow Deposit (Awaiting Brand Funding)';
                    $escrowBadgeTone = $isEscrowFunded ? 'accepted' : 'pending';
                } elseif (in_array($status, ['REJECTED', 'DECLINED', 'EXPIRED'], true)) {
                    $escrowFundingLabel = 'No Escrow Locked';
                    $escrowBadgeTone = 'rejected';
                } else {
                    $escrowFundingLabel = $isEscrowFunded ? "Brand has secured {$securedAmtFormatted} in escrow" : 'Awaiting Creator Acceptance';
                    $escrowBadgeTone = $isEscrowFunded ? 'accepted' : 'pending';
                }
                $parsedOfferMeta = crtParseApplicationDetails((string)($offer['message'] ?? ''));
                $searchBlob = strtolower($campTitle . ' ' . $brandName . ' ' . $category . ' ' . $delivReq . ' ' . ($offer['platform'] ?? '') . ' ' . $statusLabel . ' ' . $escrowFundingLabel);
                $modalPayload = json_encode([
                    'id' => (int)$offer['id'],
                    'campaign_id' => (int)$offer['campaign_id'],
                    'type' => $isApplication ? 'Application' : 'Brand Invitation',
                    'title' => $campTitle,
                    'brand' => $brandName,
                    'brand_logo' => $brandLogoSrc,
                    'campaign_thumb' => $campThumbSrc,
                    'category' => $category,
                    'description' => $campDesc,
                    'deliverable_type' => $delivReq,
                    'requirements' => $campReqs,
                    'follower_reach' => $reqReach,
                    'retention_period' => $retentionLabel,
                    'deadline' => $deadlineLabel,
                    'escrow_funding_status' => $escrowFundingLabel,
                    'creator' => (string)($user['name'] ?? 'Creator') . (!empty($user['handle']) ? ' (' . $user['handle'] . ')' : ''),
                    'platform' => ucfirst((string)($offer['platform'] ?? 'Social')),
                    'amount' => formatINR((float)($offer['offered_amount'] ?? 0)),
                    'status' => $status,
                    'status_label' => $statusLabel,
                    'date' => $dateLabel,
                    'message' => crtDisplayTitle($parsedOfferMeta['pitch']),
                    'experience' => $parsedOfferMeta['experience'],
                    'portfolio_url' => $parsedOfferMeta['portfolio_url'],
                    'instagram_url' => $parsedOfferMeta['instagram_url'],
                    'youtube_url' => $parsedOfferMeta['youtube_url'],
                    'follower_count' => $parsedOfferMeta['follower_count'],
                    'engagement_rate' => $parsedOfferMeta['engagement_rate'],
                    'additional_message' => $parsedOfferMeta['additional_message'],
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <article class="crt-entity-card<?= $isApplication ? ' crt-discover-card' : '' ?>" data-crt-item data-status="<?= htmlspecialchars($statusKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                <div>
                    <div class="crt-app-thumb-wrap">
                        <img src="<?= htmlspecialchars($campThumbSrc) ?>" alt="<?= htmlspecialchars($isApplication ? $brandName : $campTitle) ?>">
                        <div class="crt-thumb-badges">
                            <span class="platform-pill <?= htmlspecialchars(strtolower((string)($offer['platform'] ?? 'instagram'))) ?>">
                                <?= htmlspecialchars(ucfirst((string)($offer['platform'] ?? 'Social'))) ?>
                            </span>
                        </div>
                    </div>

                    <div class="crt-entity-head">
                        <div class="crt-entity-identity">
                            <img src="<?= htmlspecialchars($brandLogoSrc) ?>"
                                 data-fallback="<?= htmlspecialchars($brandFallbackSvg) ?>"
                                 onerror="this.onerror=null;this.src=this.dataset.fallback;"
                                 alt="<?= htmlspecialchars($brandName) ?>"
                                 class="crt-avatar-img brand-logo">
                            <?php if ($isApplication): ?>
                            <div class="crt-discover-identity-text">
                                <h3 class="crt-discover-brand-title" title="<?= htmlspecialchars($brandName) ?>"><?= htmlspecialchars($brandName) ?></h3>
                                <p class="crt-entity-sub"><?= htmlspecialchars($category) ?> &bull; Applied <?= htmlspecialchars($dateLabel) ?></p>
                            </div>
                            <?php else: ?>
                            <div>
                                <div style="font-size:0.76rem;font-weight:700;color:var(--crt-muted);"><?= htmlspecialchars($brandName) ?></div>
                                <h3 class="crt-entity-title"><?= htmlspecialchars($campTitle) ?></h3>
                                <p class="crt-entity-sub">
                                    <?= htmlspecialchars($category) ?> &bull;
                                    Invited <?= htmlspecialchars($dateLabel) ?>
                                </p>
                            </div>
                            <?php endif; ?>
                        </div>
                        <span class="crt-status-badge <?= htmlspecialchars($statusKey) ?>"><?= htmlspecialchars($statusLabel) ?></span>
                    </div>
                </div>

                <div>
                    <?php if (!$isApplication && $campDesc !== ''): ?>
                    <p style="margin:6px 0 10px;font-size:0.8rem;line-height:1.45;color:var(--crt-muted);display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
                        <?= htmlspecialchars($campDesc) ?>
                    </p>
                    <?php endif; ?>

                    <div class="crt-entity-metrics" style="margin-bottom:10px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;">
                        <div>
                            <div style="font-size:0.68rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">
                                <?= $isApplication ? 'Campaign Budget' : 'Contract Amount' ?>
                            </div>
                            <div class="crt-money-val"><?= formatINR((float)($offer['offered_amount'] ?? 0)) ?></div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.68rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Deliverable</div>
                            <div style="font-size:0.78rem;font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($delivReq) ?></div>
                        </div>
                        <?php if (!$isApplication): ?>
                        <div>
                            <div style="font-size:0.68rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Retention &amp; Reach</div>
                            <div style="font-size:0.78rem;font-weight:600;color:var(--crt-text);"><?= htmlspecialchars($retentionLabel) ?> &bull; <?= htmlspecialchars($reqReach ?: 'Any') ?></div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.68rem;text-transform:uppercase;color:var(--crt-muted);font-weight:700;">Deadline</div>
                            <div style="font-size:0.78rem;font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($deadlineLabel) ?></div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!$isApplication || $status === 'ACCEPTED'): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:7px 10px;border-radius:8px;background:var(--crt-surface-2, rgba(15,23,42,0.04));border:1px solid var(--crt-border);margin-bottom:10px;font-size:0.74rem;flex-wrap:wrap;">
                        <span style="color:var(--crt-muted);font-weight:600;"><?= $isEscrowFunded ? 'Escrow Funded & Active:' : 'Escrow Funding:' ?></span>
                        <span class="crt-status-badge <?= htmlspecialchars($escrowBadgeTone) ?>" style="font-size:0.7rem;padding:2px 8px;"><?= htmlspecialchars($escrowFundingLabel) ?></span>
                    </div>
                    <?php endif; ?>

                    <div class="crt-entity-actions">
                        <?php if (!$isApplication && $status === 'PENDING'): ?>
                        <form method="POST" action="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="offer_id" value="<?= (int)$offer['id'] ?>">
                            <input type="hidden" name="action" value="accept">
                            <button type="submit" class="crt-btn-gold">Accept Invitation</button>
                        </form>
                        <form method="POST" action="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="offer_id" value="<?= (int)$offer['id'] ?>">
                            <input type="hidden" name="action" value="reject">
                            <button type="submit" class="crt-btn-danger-outline">Reject Invitation</button>
                        </form>
                        <?php endif; ?>
                        <button type="button" class="crt-btn-outline" data-crt-offer-detail='<?= htmlspecialchars($modalPayload, ENT_QUOTES, 'UTF-8') ?>'>
                            View Details
                        </button>
                        <?php if (!in_array($status, ['REJECTED', 'DECLINED', 'EXPIRED'], true)): ?>
                        <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$offer['campaign_id'] ?>" class="crt-btn-navy" style="margin-left:auto;">
                            View Contract
                        </a>
                        <?php endif; ?>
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
                            <th>Brand</th>
                            <th><?= $tab === 'applications' ? 'Category &amp; Platform' : 'Campaign &amp; Category' ?></th>
                            <th><?= $tab === 'applications' ? 'Campaign Budget' : 'Offered Budget' ?></th>
                            <th><?= $tab === 'applications' ? 'Date Applied' : 'Invitation Date' ?></th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($offers as $offer):
                            $isApplication = (($offer['offer_type'] ?? 'INVITATION') === 'APPLICATION');
                            $status = strtoupper((string)($offer['status'] ?? 'PENDING'));
                            $statusKey = ($status === 'DECLINED') ? 'rejected' : strtolower($status);
                            $statusLabel = $formatOfferBadge($status, $isApplication);
                            $campTitle = crtDisplayTitle((string)($offer['title'] ?? $offer['campaign_title'] ?? 'Campaign'));
                            $brandName = crtDisplayBrandName((string)($offer['brand_name'] ?? 'Brand Partner'));
                            $brandId = (int)($offer['brand_id'] ?? $offer['campaign_id'] ?? 1);
                            $category = trim((string)($offer['category'] ?? 'General'));
                            $brandLogoSrc = crtAvatarUrl($offer['brand_avatar'] ?? '', $brandName, $brandId, $baseUrl);
                            $brandFallbackSvg = crtAvatarSvg($brandName, $brandId);
                            $campThumbSrc = crtCampaignThumb($offer, $baseUrl);
                            $dateLabel = !empty($offer['created_at']) ? date('M d, Y', strtotime($offer['created_at'])) : 'Recent';
                            $deadlineLabel = !empty($offer['deadline']) ? date('M d, Y', strtotime($offer['deadline'])) : 'Flexible';
                            $delivReq = trim((string)($offer['deliverable_type'] ?? 'Sponsored Content'));
                            $reqReach = trim((string)($offer['min_followers'] ?? ($offer['follower_range'] ?? 'Any')));
                            $retDays = (int)($offer['retention_days'] ?? 0);
                            $retHours = (int)($offer['retention_hours'] ?? 24);
                            $retentionLabel = $retDays > 0 ? ($retDays . ' Days') : ($retHours . ' Hours');
                            $campDesc = trim((string)($offer['description'] ?? ''));
                            $campReqs = trim((string)($offer['requirements'] ?? ''));
                            $campStatusUpper = strtoupper((string)($offer['campaign_status'] ?? ''));
                            $escrowSt = strtoupper((string)($offer['escrow_status'] ?? ''));
                            $offerEscSt = strtoupper((string)($offer['offer_escrow_status'] ?? ''));
                            $isEscrowFunded = ($offerEscSt === 'FUNDED')
                                || in_array($escrowSt, ['HELD', 'RELEASED'], true)
                                || in_array($campStatusUpper, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'], true);
                            $securedAmtFormatted = formatINR((float)($offer['offered_amount'] ?? $offer['budget'] ?? 0));
                            $escrowFundingLabel = $status === 'ACCEPTED'
                                ? ($isEscrowFunded ? "Brand has secured {$securedAmtFormatted} in escrow" : 'Invitation Accepted – Awaiting Brand Escrow Deposit (Awaiting Brand Funding)')
                                : (in_array($status, ['REJECTED', 'DECLINED', 'EXPIRED'], true) ? 'No Escrow Locked' : ($isEscrowFunded ? "Brand has secured {$securedAmtFormatted} in escrow" : 'Awaiting Creator Acceptance'));
                            $parsedOfferMeta = crtParseApplicationDetails((string)($offer['message'] ?? ''));
                            $searchBlob = strtolower($campTitle . ' ' . $brandName . ' ' . $category . ' ' . $delivReq . ' ' . ($offer['platform'] ?? '') . ' ' . $statusLabel . ' ' . $escrowFundingLabel);
                            $modalPayload = json_encode([
                                'id' => (int)$offer['id'],
                                'campaign_id' => (int)$offer['campaign_id'],
                                'type' => $isApplication ? 'Application' : 'Brand Invitation',
                                'title' => $campTitle,
                                'brand' => $brandName,
                                'brand_logo' => $brandLogoSrc,
                                'campaign_thumb' => $campThumbSrc,
                                'category' => $category,
                                'description' => $campDesc,
                                'deliverable_type' => $delivReq,
                                'requirements' => $campReqs,
                                'follower_reach' => $reqReach,
                                'retention_period' => $retentionLabel,
                                'deadline' => $deadlineLabel,
                                'escrow_funding_status' => $escrowFundingLabel,
                                'creator' => (string)($user['name'] ?? 'Creator') . (!empty($user['handle']) ? ' (' . $user['handle'] . ')' : ''),
                                'platform' => ucfirst((string)($offer['platform'] ?? 'Social')),
                                'amount' => formatINR((float)($offer['offered_amount'] ?? 0)),
                                'status' => $status,
                                'status_label' => $statusLabel,
                                'date' => $dateLabel,
                                'message' => crtDisplayTitle($parsedOfferMeta['pitch']),
                                'experience' => $parsedOfferMeta['experience'],
                                'portfolio_url' => $parsedOfferMeta['portfolio_url'],
                                'instagram_url' => $parsedOfferMeta['instagram_url'],
                                'youtube_url' => $parsedOfferMeta['youtube_url'],
                                'follower_count' => $parsedOfferMeta['follower_count'],
                                'engagement_rate' => $parsedOfferMeta['engagement_rate'],
                                'additional_message' => $parsedOfferMeta['additional_message'],
                            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                        ?>
                        <tr data-crt-item data-status="<?= htmlspecialchars($statusKey) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                            <td>
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <img src="<?= htmlspecialchars($brandLogoSrc) ?>"
                                         data-fallback="<?= htmlspecialchars($brandFallbackSvg) ?>"
                                         onerror="this.onerror=null;this.src=this.dataset.fallback;"
                                         alt="<?= htmlspecialchars($brandName) ?>"
                                         class="crt-avatar-img brand-logo" style="width:38px;height:38px;">
                                    <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($brandName) ?></div>
                                </div>
                            </td>
                            <td>
                                <?php if ($isApplication): ?>
                                <div style="font-weight:600;color:var(--crt-navy);"><?= htmlspecialchars($category) ?></div>
                                <div style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars(ucfirst((string)($offer['platform'] ?? 'Social'))) ?> &bull; <?= htmlspecialchars($delivReq) ?></div>
                                <?php else: ?>
                                <div style="font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($campTitle) ?></div>
                                <div style="font-size:0.75rem;color:var(--crt-muted);"><?= htmlspecialchars($category) ?> &bull; <?= htmlspecialchars(ucfirst((string)($offer['platform'] ?? 'Social'))) ?> &bull; <?= htmlspecialchars($delivReq) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($offer['offered_amount'] ?? 0)) ?></td>
                            <td style="font-size:0.8rem;color:var(--crt-muted);"><?= htmlspecialchars($dateLabel) ?><?php if (!$isApplication): ?><br><span style="font-size:0.72rem;">Due <?= htmlspecialchars($deadlineLabel) ?></span><?php endif; ?></td>
                            <td>
                                <span class="crt-status-badge <?= htmlspecialchars($statusKey) ?>"><?= htmlspecialchars($statusLabel) ?></span>
                                <?php if ($status === 'ACCEPTED'): ?>
                                <div style="font-size:0.7rem;margin-top:4px;font-weight:600;color:<?= $isEscrowFunded ? '#15803d' : '#b45309' ?>;"><?= htmlspecialchars($escrowFundingLabel) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <?php if (!$isApplication && $status === 'PENDING'): ?>
                                    <form method="POST" action="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int)$offer['id'] ?>">
                                        <input type="hidden" name="action" value="accept">
                                        <button type="submit" class="crt-btn-gold" style="padding:6px 12px;min-height:32px;font-size:0.76rem;">Accept Invitation</button>
                                    </form>
                                    <form method="POST" action="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int)$offer['id'] ?>">
                                        <input type="hidden" name="action" value="reject">
                                        <button type="submit" class="crt-btn-danger-outline" style="padding:6px 10px;min-height:32px;font-size:0.76rem;">Reject Invitation</button>
                                    </form>
                                    <?php endif; ?>
                                    <button type="button" class="crt-btn-outline" style="padding:6px 10px;min-height:32px;font-size:0.76rem;" data-crt-offer-detail='<?= htmlspecialchars($modalPayload, ENT_QUOTES, 'UTF-8') ?>'>View Details</button>
                                    <?php if (!in_array($status, ['REJECTED', 'DECLINED', 'EXPIRED'], true)): ?>
                                    <a href="<?= $baseUrl ?>/contracts.php?id=<?= (int)$offer['campaign_id'] ?>" class="crt-btn-navy" style="padding:6px 10px;min-height:32px;font-size:0.76rem;">Contract</a>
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
<?php endif; ?>

<!-- Offer / Application Details Modal -->
<div id="crtOfferDetailModal" data-base-url="<?= htmlspecialchars($baseUrl) ?>" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtOfferModalTitle">
    <div class="crt-modal">
        <div class="crt-modal-head">
            <h3 id="crtOfferModalTitle">Offer Details</h3>
            <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close modal">&times;</button>
        </div>
        <div class="crt-modal-body">
            <div class="crt-app-thumb-wrap" style="margin-bottom:4px;">
                <img id="crtOmThumb" src="<?= htmlspecialchars(crtAvatarSvg('Campaign', 0)) ?>" alt="Campaign preview">
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:10px;">
                    <img id="crtOmBrandLogo" src="<?= htmlspecialchars(crtAvatarSvg('Brand', 1)) ?>" alt="Brand" class="crt-avatar-img brand-logo" style="width:40px;height:40px;">
                    <div>
                        <div id="crtOmBrand" style="font-size:0.78rem;font-weight:700;color:var(--crt-muted);"></div>
                        <h4 id="crtOmCampaignTitle" style="margin:0;font-size:1.05rem;color:var(--crt-navy);"></h4>
                    </div>
                </div>
                <span id="crtOmStatus" class="crt-status-badge pending"></span>
            </div>
            <div class="crt-detail-grid">
                <div class="crt-detail-box"><div class="crt-detail-label">Category</div><div class="crt-detail-val" id="crtOmCategory"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Contract Amount</div><div class="crt-detail-val" id="crtOmAmount"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Deliverable</div><div class="crt-detail-val" id="crtOmDeliverable">—</div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Platform &amp; Invited</div><div class="crt-detail-val" id="crtOmMeta"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Required Reach</div><div class="crt-detail-val" id="crtOmReach">—</div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Retention &amp; Deadline</div><div class="crt-detail-val" id="crtOmRetention">—</div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Creator</div><div class="crt-detail-val" id="crtOmCreator"></div></div>
                <div class="crt-detail-box"><div class="crt-detail-label">Escrow Funding Status</div><div class="crt-detail-val" id="crtOmEscrowStatus">—</div></div>
            </div>
            <div id="crtOmDescWrap" class="crt-detail-box" hidden>
                <div class="crt-detail-label">Campaign Description &amp; Requirements</div>
                <p id="crtOmDesc" style="margin:4px 0 0;font-size:0.84rem;line-height:1.5;color:var(--crt-text);"></p>
            </div>
            <div class="crt-detail-box">
                <div class="crt-detail-label">Invitation Note / Proposal</div>
                <p id="crtOmMessage" style="margin:4px 0 0;font-size:0.86rem;line-height:1.5;color:var(--crt-text);"></p>
            </div>
            <div id="crtOmExtraWrap" class="crt-detail-box" hidden>
                <div class="crt-detail-label">Submitted Creator Metrics &amp; Portfolio</div>
                <div id="crtOmExtra" style="margin:4px 0 0;font-size:0.82rem;line-height:1.55;color:var(--crt-text);"></div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="crt-btn-outline" data-crt-close-modal>Close</button>
                <a id="crtOmContractLink" href="<?= $baseUrl ?>/contracts.php" class="crt-btn-navy">View Contract</a>
            </div>
        </div>
    </div>
</div>
