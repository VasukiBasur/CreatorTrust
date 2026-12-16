<?php
/**
 * CreatorTrust — Brand Dashboard Modules (Part 1: Campaigns, Create, Creators, Applications, Invitations, Collaborations)
 */

$baseUrl = BASE_URL;
$csrfToken = Auth::csrfToken();
$brandName = trim((string)($user['name'] ?? 'Brand Sponsor'));

if ($tab === 'campaigns'):
    $statusFilter = trim((string)($_GET['status'] ?? 'all'));
    $platFilter = trim((string)($_GET['platform'] ?? 'all'));
    $searchQ = trim((string)($_GET['q'] ?? ''));
    $brandCampaigns = DemoDataService::getBrandCampaigns($brandId, [
        'status' => $statusFilter,
        'platform' => $platFilter,
        'search' => $searchQ,
    ]);
    $mapCampaignStatusDisplay = static function (string $st): array {
        $u = strtoupper(trim($st));
        return match ($u) {
            'PENDING_APPROVAL', 'CHANGES_REQUESTED', 'DRAFT' => ['Pending Review', 'pending-approval'],
            'APPROVED' => ['Published / Active', 'approved'],
            'AWAITING_PAYMENT' => ['Awaiting Payment', 'pending'],
            'REJECTED', 'CANCELLED' => [$u === 'CANCELLED' ? 'Cancelled' : 'Rejected', 'rejected'],
            'SETTLED' => ['Completed', 'settled'],
            default => ['Active (' . ucwords(strtolower(str_replace('_', ' ', $u))) . ')', 'active'],
        };
    };
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">My Campaigns</h1>
        <p class="brd-module-sub">Manage your published sponsorship campaigns, review creator pitches, fund collaborations, and edit eligible briefs.</p>
    </div>
    <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold">+ Create New Campaign</a>
</div>

<form method="GET" action="<?= $baseUrl ?>/brand.php" class="brd-filter-bar">
    <input type="hidden" name="tab" value="campaigns">
    <input type="text" name="q" value="<?= htmlspecialchars($searchQ) ?>" placeholder="Search by campaign title, product, creator..." class="brd-input" style="flex:1;min-width:200px;">
    <select name="status" class="brd-select" style="width:auto;min-width:170px;">
        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
        <option value="APPROVED" <?= $statusFilter === 'APPROVED' ? 'selected' : '' ?>>Published / Active</option>
        <option value="AWAITING_PAYMENT" <?= $statusFilter === 'AWAITING_PAYMENT' ? 'selected' : '' ?>>Awaiting Payment</option>
        <option value="ACTIVE_GROUP" <?= $statusFilter === 'ACTIVE_GROUP' ? 'selected' : '' ?>>Active Collaborations</option>
        <option value="SETTLED" <?= $statusFilter === 'SETTLED' ? 'selected' : '' ?>>Completed</option>
        <option value="REJECTED" <?= $statusFilter === 'REJECTED' ? 'selected' : '' ?>>Suspended / Cancelled</option>
    </select>
    <select name="platform" class="brd-select" style="width:auto;min-width:140px;">
        <option value="all" <?= $platFilter === 'all' ? 'selected' : '' ?>>All Platforms</option>
        <option value="youtube" <?= $platFilter === 'youtube' ? 'selected' : '' ?>>YouTube</option>
        <option value="instagram" <?= $platFilter === 'instagram' ? 'selected' : '' ?>>Instagram</option>
        <option value="tiktok" <?= $platFilter === 'tiktok' ? 'selected' : '' ?>>TikTok</option>
        <option value="x" <?= $platFilter === 'x' ? 'selected' : '' ?>>X (Twitter)</option>
        <option value="linkedin" <?= $platFilter === 'linkedin' ? 'selected' : '' ?>>LinkedIn</option>
    </select>
    <button type="submit" class="brd-btn-navy brd-btn-sm">Filter</button>
    <?php if ($statusFilter !== 'all' || $platFilter !== 'all' || $searchQ !== ''): ?>
        <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline brd-btn-sm">Reset</a>
    <?php endif; ?>
</form>

<?php if (empty($brandCampaigns)): ?>
<div class="brd-card" style="text-align:center;padding:40px 20px;">
    <h3 style="margin:0 0 6px;color:var(--brd-navy);">No Campaigns Match Your Filter</h3>
    <p style="margin:0 0 16px;color:var(--brd-muted);font-size:0.86rem;">Create a new sponsorship campaign to reach verified creators on CreatorTrust.</p>
    <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-btn-gold">+ Create New Campaign</a>
</div>
<?php else: ?>
<div class="brd-cards-grid">
    <?php foreach ($brandCampaigns as $c):
        [$stLabel, $stCls] = $mapCampaignStatusDisplay((string)($c['status'] ?? 'PENDING_APPROVAL'));
        $acceptedCount = (int)($c['accepted_creators_count'] ?? 0);
        $assocCreators = $c['associated_creators'] ?? [];
        $acceptedCreators = $c['accepted_creators'] ?? [];
        $primaryCreator = $acceptedCreators[0] ?? null;
        $hasSubmittedWork = !empty($c['deliverable_id']) && !empty($c['content_url']);
        $delivStatus = strtoupper((string)($c['deliverable_status'] ?? 'PENDING'));
        $delivStatusCls = strtolower(str_replace('_', '-', $delivStatus));

        $fmtFollowers = static function ($n): string {
            $cnt = (int)$n;
            if ($cnt >= 1000000) return round($cnt / 1000000, 1) . 'M';
            if ($cnt >= 1000) return round($cnt / 1000, 1) . 'K';
            return $cnt > 0 ? (string)$cnt : '—';
        };

        $creatorInitials = static function (string $name): string {
            $parts = preg_split('/\s+/', trim($name)) ?: [];
            $out = '';
            foreach (array_slice($parts, 0, 2) as $p) {
                if ($p !== '') $out .= strtoupper(substr($p, 0, 1));
            }
            return $out !== '' ? $out : 'CR';
        };

        $resolveRealAvatar = static function (?string $rawUrl) use ($baseUrl): ?string {
            $val = trim((string)$rawUrl);
            if ($val === '') return null;
            if (preg_match('/^https?:\/\//i', $val)) return $val;
            $clean = ltrim($val, '/');
            $abs = __DIR__ . '/../' . $clean;
            if (is_file($abs)) {
                return rtrim($baseUrl, '/') . '/' . $clean;
            }
            return null;
        };

        $editPayload = htmlspecialchars(json_encode([
            'id' => (int)$c['id'],
            'title' => (string)($c['title'] ?? ''),
            'product_name' => (string)($c['product_name'] ?? ''),
            'description' => (string)($c['description'] ?? ''),
            'requirements' => (string)($c['requirements'] ?? ''),
            'guidelines' => (string)($c['guidelines'] ?? ''),
            'category' => (string)($c['category'] ?? 'General'),
            'platform' => (string)($c['platform'] ?? 'youtube'),
            'budget' => (float)($c['budget'] ?? 0),
            'creators_required' => (int)($c['creators_required'] ?? 1),
            'follower_range' => (string)($c['follower_range'] ?? 'Any'),
            'target_audience' => (string)($c['target_audience'] ?? ''),
            'min_followers' => (string)($c['min_followers'] ?? ''),
            'engagement_requirement' => (string)($c['engagement_requirement'] ?? ''),
            'deliverable_type' => (string)($c['deliverable_type'] ?? ''),
            'retention_hours' => (int)($c['retention_hours'] ?? 24),
            'start_date' => (string)($c['start_date'] ?? date('Y-m-d')),
            'deadline' => (string)($c['deadline'] ?? date('Y-m-d', strtotime('+14 days'))),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
    ?>
    <article class="brd-camp-card" data-brd-searchable="<?= htmlspecialchars($c['title'] . ' ' . ($c['category'] ?? '') . ' ' . ($c['creator_name'] ?? '')) ?>">
        <div>
            <!-- Compact Header Strip (No Hero/Banner Images) -->
            <div class="brd-camp-head-compact">
                <span class="brd-camp-meta-pill"><?= htmlspecialchars(ucfirst($c['platform'] ?? 'Social')) ?> &bull; <?= htmlspecialchars($c['category'] ?? 'General') ?></span>
                <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;justify-content:flex-end;">
                    <?php if (!empty($c['is_locked'])): ?>
                    <span class="brd-badge cancelled" title="Campaign locked — editing &amp; application changes disabled">Locked</span>
                    <?php endif; ?>
                    <span class="brd-badge <?= htmlspecialchars($stCls) ?>"><?= htmlspecialchars($stLabel) ?></span>
                </div>
            </div>

            <div class="brd-camp-body">
                <div>
                    <h3 style="margin:0;font-size:0.98rem;font-weight:800;color:var(--brd-navy);line-height:1.35;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
                        <?= htmlspecialchars($c['title']) ?>
                    </h3>
                </div>

                <!-- Actual Creator Details Block (Supports Single, Multi-Creator & Empty State) -->
                <?php if ($primaryCreator):
                    $realAvatarUrl = $resolveRealAvatar($primaryCreator['avatar_url'] ?? '');
                    $crPlatform = ucfirst((string)($primaryCreator['platform'] ?? ($c['platform'] ?? 'Social')));
                ?>
                <div class="brd-creator-pill-card">
                    <div class="brd-creator-pill-left">
                        <?php if (count($acceptedCreators) > 1): ?>
                        <div style="display:flex;align-items:center;margin-right:4px;" aria-label="Participating creators">
                            <?php foreach (array_slice($acceptedCreators, 0, 3) as $aIdx => $ac):
                                $acAv = $resolveRealAvatar($ac['avatar_url'] ?? '');
                                $ml = $aIdx > 0 ? '-10px' : '0';
                            ?>
                                <?php if ($acAv): ?>
                                <img src="<?= htmlspecialchars($acAv) ?>" alt="<?= htmlspecialchars($ac['name']) ?>" title="<?= htmlspecialchars($ac['name'] . ' (' . ($ac['handle'] ?: '@' . $crPlatform) . ')') ?>" style="margin-left:<?= $ml ?>;border:2px solid #FFFFFF;">
                                <?php else: ?>
                                <span class="brd-avatar-initials" title="<?= htmlspecialchars($ac['name']) ?>" style="margin-left:<?= $ml ?>;border:2px solid #FFFFFF;"><?= htmlspecialchars($creatorInitials((string)$ac['name'])) ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                            <?php if ($realAvatarUrl): ?>
                            <img src="<?= htmlspecialchars($realAvatarUrl) ?>" alt="<?= htmlspecialchars($primaryCreator['name']) ?>">
                            <?php else: ?>
                            <span class="brd-avatar-initials" aria-hidden="true"><?= htmlspecialchars($creatorInitials((string)$primaryCreator['name'])) ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div style="min-width:0;">
                            <div style="font-size:0.82rem;font-weight:800;color:var(--brd-navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                <?= htmlspecialchars($primaryCreator['name']) ?>
                                <?php if (count($acceptedCreators) > 1): ?>
                                <span style="font-size:0.7rem;color:var(--brd-blue);font-weight:700;">+<?= count($acceptedCreators) - 1 ?> more</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:0.71rem;color:var(--brd-muted);font-family:monospace;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                <?= htmlspecialchars($primaryCreator['handle'] ?: '@creator') ?> &bull; <?= htmlspecialchars($crPlatform) ?>
                            </div>
                            <?php if (count($acceptedCreators) > 1): ?>
                            <div style="font-size:0.69rem;color:#475569;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                Collaborators: <?= htmlspecialchars(implode(', ', array_map(fn($x) => (string)$x['name'], $acceptedCreators))) ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="brd-creator-stats-mini">
                        <div><?= $fmtFollowers($primaryCreator['followers_count'] ?? 0) ?> Followers</div>
                        <?php if (!empty($primaryCreator['engagement_rate'])): ?>
                        <div style="color:var(--brd-green);"><?= number_format((float)$primaryCreator['engagement_rate'], 1) ?>% ER</div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php else: ?>
                <div class="brd-creator-pill-card brd-creator-pill-empty">
                    <div style="font-size:0.79rem;font-weight:600;color:var(--brd-muted);">No creators onboarded yet</div>
                    <?php if (!empty($assocCreators)): ?>
                    <span class="brd-badge pending"><?= count($assocCreators) ?> interested</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Compact Campaign Metrics -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px 10px;padding:4px 0;font-size:0.77rem;color:#475569;">
                    <div>Budget: <strong style="color:var(--brd-navy);font-family:monospace;"><?= formatINR((float)$c['budget']) ?></strong></div>
                    <div>Deadline: <strong><?= !empty($c['deadline']) ? date('M d, Y', strtotime($c['deadline'])) : '—' ?></strong></div>
                    <div>Participating: <strong><?= $acceptedCount ?></strong> creator(s)</div>
                    <div>Applications: <strong><?= (int)($c['application_count'] ?? 0) ?></strong> (<?= (int)($c['pending_application_count'] ?? 0) ?> new)</div>
                </div>

                <!-- Compact Creator Work Status (Always Includes Functional View Work Modal) -->
                <div class="brd-work-box">
                    <div class="brd-work-head">
                        <span class="brd-work-label">Creator Work</span>
                        <?php if ($hasSubmittedWork): ?>
                        <span class="brd-badge <?= htmlspecialchars($delivStatusCls) ?>"><?= htmlspecialchars($delivStatus) ?> (<?= (int)$c['verified_checks'] ?>/<?= (int)$c['total_checks'] ?>)</span>
                        <?php else: ?>
                        <span class="brd-badge muted">No Submission</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($hasSubmittedWork):
                        $urlHost = parse_url((string)$c['content_url'], PHP_URL_HOST) ?: 'external-link';
                    ?>
                    <div class="brd-work-row" style="justify-content:space-between;">
                        <div style="min-width:0;flex:1;">
                            <div style="font-size:0.76rem;font-weight:700;color:var(--brd-navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                <?= htmlspecialchars($urlHost) ?>
                            </div>
                            <div style="font-size:0.7rem;color:var(--brd-muted);">
                                Submitted <?= !empty($c['submitted_at']) ? date('M d, Y', strtotime($c['submitted_at'])) : 'Recently' ?>
                            </div>
                        </div>
                        <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdViewCampaignWork(<?= htmlspecialchars(json_encode($baseUrl), ENT_QUOTES, 'UTF-8') ?>, <?= (int)$c['id'] ?>)">View Work</button>
                    </div>
                    <?php else: ?>
                    <div class="brd-work-row" style="justify-content:space-between;">
                        <div style="font-size:0.77rem;color:var(--brd-muted);padding:2px 0;">
                            Waiting for creator submissions
                        </div>
                        <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdViewCampaignWork(<?= htmlspecialchars(json_encode($baseUrl), ENT_QUOTES, 'UTF-8') ?>, <?= (int)$c['id'] ?>)">View Work</button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="brd-camp-foot">
            <?php
            if (count($acceptedCreators) > 1) {
                $creatorsSummaryPayload = htmlspecialchars(json_encode(array_map(static function ($ac) use ($baseUrl, $fmtFollowers) {
                    $fAv = function_exists('crtAvatarUrl')
                        ? crtAvatarUrl($ac['avatar_url'] ?? '', $ac['name'] ?? 'Creator', (int)($ac['id'] ?? 0), $baseUrl)
                        : '';
                    return [
                        'id' => (int)($ac['id'] ?? 0),
                        'name' => (string)($ac['name'] ?? 'Creator'),
                        'handle' => (string)($ac['handle'] ?? '@creator'),
                        'avatar' => $fAv,
                        'platform' => ucfirst((string)($ac['platform'] ?? 'Social')),
                        'followers' => $fmtFollowers($ac['followers_count'] ?? 0),
                        'engagement' => !empty($ac['engagement_rate']) ? number_format((float)$ac['engagement_rate'], 1) . '%' : '—',
                    ];
                }, $acceptedCreators), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
                $viewDetailsOnclick = "brdViewCampaignCreators(" . htmlspecialchars(json_encode($baseUrl), ENT_QUOTES, 'UTF-8') . ", " . htmlspecialchars(json_encode((string)$c['title']), ENT_QUOTES, 'UTF-8') . ", " . $creatorsSummaryPayload . ")";
            } else {
                $viewCreatorId = $primaryCreator ? (int)$primaryCreator['id'] : 0;
                $viewDetailsOnclick = "brdViewCreatorProfile(" . htmlspecialchars(json_encode($baseUrl), ENT_QUOTES, 'UTF-8') . ", " . $viewCreatorId . ", " . htmlspecialchars(json_encode((string)$c['title']), ENT_QUOTES, 'UTF-8') . ")";
            }
            ?>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                <button type="button" class="brd-btn-navy brd-btn-sm" onclick="brdOpenManageCampaign(<?= htmlspecialchars(json_encode($baseUrl), ENT_QUOTES, 'UTF-8') ?>, <?= (int)$c['id'] ?>, <?= htmlspecialchars(json_encode($csrfToken), ENT_QUOTES, 'UTF-8') ?>)">Manage</button>
                <button type="button" class="brd-btn-outline brd-btn-sm" onclick="<?= $viewDetailsOnclick ?>">View Details</button>
                <?php if (!empty($c['is_editable'])): ?>
                <button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdOpenEditCampaign(<?= $editPayload ?>)">Edit</button>
                <?php endif; ?>
                <?php if (!empty($c['is_locked'])): ?>
                <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Unlock this campaign? Editing and application/offer actions will be restored where permitted." data-brd-confirm-title="Unlock Campaign">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="brand_action" value="toggle_campaign_lock">
                    <input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>">
                    <input type="hidden" name="lock_state" value="0">
                    <input type="hidden" name="redirect_tab" value="campaigns">
                    <button type="submit" class="brd-btn-outline brd-btn-sm" title="Unlock campaign">Unlock</button>
                </form>
                <?php elseif (!empty($c['can_lock_escrow'])): ?>
                <button type="button" class="brd-btn-gold brd-btn-sm"
                    onclick="brdOpenLockEscrowModal(<?= (int)$c['id'] ?>, <?= htmlspecialchars(json_encode((string)$c['title']), ENT_QUOTES, 'UTF-8') ?>, <?= number_format((float)$c['budget'], 2, '.', '') ?>, <?= number_format((float)($user['simulated_balance'] ?? 0), 2, '.', '') ?>)"
                    title="Lock &amp; reserve campaign budget from your simulated balance into escrow">Lock</button>
                <?php else: ?>
                <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Lock this campaign? While locked, campaign edits and application/offer changes are disabled until unlocked." data-brd-confirm-title="Lock Campaign">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="brand_action" value="toggle_campaign_lock">
                    <input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>">
                    <input type="hidden" name="lock_state" value="1">
                    <input type="hidden" name="redirect_tab" value="campaigns">
                    <button type="submit" class="brd-btn-outline brd-btn-sm" title="Lock campaign settings and offers">Lock</button>
                </form>
                <?php endif; ?>
                <?php if (!empty($c['escrow_is_held'])): ?>
                <span class="brd-badge held" title="Escrow funds locked in simulated ledger">Escrow Held</span>
                <?php endif; ?>
            </div>
            <?php if (strtoupper((string)($c['status'] ?? '')) === 'AWAITING_PAYMENT'): ?>
            <button type="button" class="brd-btn-gold brd-btn-sm" data-brd-pay-open="<?= (int)$c['id'] ?>">Pay Now / Fund Escrow</button>
            <?php elseif ((int)($c['pending_application_count'] ?? 0) > 0): ?>
            <a href="<?= $baseUrl ?>/brand.php?tab=applications&amp;campaign_id=<?= (int)$c['id'] ?>" class="brd-btn-gold brd-btn-sm">Applications (<?= (int)$c['pending_application_count'] ?>)</a>
            <?php endif; ?>
        </div>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- View Creator Work Modal -->
<div class="brd-modal-backdrop" id="brdViewWorkModal" role="dialog" aria-modal="true" aria-labelledby="brdViewWorkTitle">
    <div class="brd-modal" style="max-width:680px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdViewWorkTitle">Creator Work &amp; Verification Preview</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdViewWorkModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdViewWorkBody"></div>
    </div>
</div>

<!-- Edit Campaign Modal -->
<div class="brd-modal-backdrop" id="brdEditCampaignModal" role="dialog" aria-modal="true" aria-labelledby="brdEditCampTitle">
    <div class="brd-modal" style="max-width:740px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdEditCampTitle">Edit Sponsorship Campaign</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdEditCampaignModal">&times;</button>
        </div>
        <div class="brd-modal-body">
            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=campaigns" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:14px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="update_campaign">
                <input type="hidden" name="campaign_id" id="edit_camp_id">

                <div class="brd-form-grid-2">
                    <div>
                        <label class="brd-label">Campaign Title *</label>
                        <input type="text" name="title" id="edit_camp_title" required class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Brand / Product Name</label>
                        <input type="text" name="product_name" id="edit_camp_product" class="brd-input">
                    </div>
                </div>

                <div>
                    <label class="brd-label">Campaign Description *</label>
                    <textarea name="description" id="edit_camp_desc" rows="3" required class="brd-textarea"></textarea>
                </div>

                <div class="brd-form-grid-3">
                    <div>
                        <label class="brd-label">Category *</label>
                        <select name="category" id="edit_camp_cat" class="brd-select">
                            <option value="Tech & Gadgets">Tech &amp; Gadgets</option>
                            <option value="Fashion & Lifestyle">Fashion &amp; Lifestyle</option>
                            <option value="Beauty & Personal Care">Beauty &amp; Personal Care</option>
                            <option value="Fitness & Wellness">Fitness &amp; Wellness</option>
                            <option value="Food & Beverage">Food &amp; Beverage</option>
                            <option value="Developer & Open Source">Developer &amp; Open Source</option>
                            <option value="Gaming & Esports">Gaming &amp; Esports</option>
                            <option value="Education & Finance">Education &amp; Finance</option>
                            <option value="General">General</option>
                        </select>
                    </div>
                    <div>
                        <label class="brd-label">Platform *</label>
                        <select name="platform" id="edit_camp_plat" class="brd-select">
                            <option value="youtube">YouTube</option>
                            <option value="instagram">Instagram</option>
                            <option value="tiktok">TikTok</option>
                            <option value="x">X (Twitter)</option>
                            <option value="linkedin">LinkedIn</option>
                        </select>
                    </div>
                    <div>
                        <label class="brd-label">Fixed Budget (INR) *</label>
                        <input type="number" step="100" min="500" name="budget" id="edit_camp_budget" required class="brd-input">
                    </div>
                </div>

                <div class="brd-form-grid-3">
                    <div>
                        <label class="brd-label">Creators Required</label>
                        <input type="number" min="1" max="50" name="creators_required" id="edit_camp_creators_req" class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Minimum Followers</label>
                        <input type="text" name="min_followers" id="edit_camp_min_fol" placeholder="e.g. 25,000+" class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Engagement Requirement</label>
                        <input type="text" name="engagement_requirement" id="edit_camp_eng" placeholder="e.g. 4%+ avg ER" class="brd-input">
                    </div>
                </div>

                <div class="brd-form-grid-3">
                    <div>
                        <label class="brd-label">Deliverables Required *</label>
                        <input type="text" name="deliverable_type" id="edit_camp_deliv" required class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Start Date</label>
                        <input type="date" name="start_date" id="edit_camp_start" class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Submission Deadline *</label>
                        <input type="date" name="deadline" id="edit_camp_deadline" required class="brd-input">
                    </div>
                </div>

                <div class="brd-form-grid-2">
                    <div>
                        <label class="brd-label">Target Audience</label>
                        <input type="text" name="target_audience" id="edit_camp_aud" class="brd-input">
                    </div>
                    <div>
                        <label class="brd-label">Update Banner Image (Optional PNG/JPG/WEBP)</label>
                        <input type="file" name="banner" accept="image/png,image/jpeg,image/webp" class="brd-input">
                    </div>
                </div>

                <div>
                    <label class="brd-label">Campaign Guidelines &amp; Requirements</label>
                    <textarea name="guidelines" id="edit_camp_guidelines" rows="2" class="brd-textarea"></textarea>
                    <input type="hidden" name="requirements" id="edit_camp_req">
                </div>

                <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:6px;">
                    <button type="button" class="brd-btn-outline" data-brd-close-modal="brdEditCampaignModal">Cancel</button>
                    <button type="submit" class="brd-btn-gold">Save Campaign Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Manage Campaign Modal -->
<div class="brd-modal-backdrop" id="brdManageCampaignModal" role="dialog" aria-modal="true" aria-labelledby="brdManageCampTitle">
    <div class="brd-modal" style="max-width:880px;">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title" id="brdManageCampTitle">Manage Campaign</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdManageCampaignModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdManageCampBody"></div>
    </div>
</div>

<!-- Lock Funds into Simulated Escrow Confirmation Modal -->
<div class="brd-modal-backdrop" id="brdLockEscrowModal" role="dialog" aria-modal="true" aria-labelledby="brdLockEscrowTitle">
    <div class="brd-modal" style="max-width:500px;">
        <div class="brd-modal-header">
            <div>
                <h3 class="brd-modal-title" id="brdLockEscrowTitle">Lock Campaign Budget in Escrow</h3>
                <p style="margin:2px 0 0;font-size:0.75rem;color:var(--brd-muted);">Reserves simulated funds from your available Brand balance</p>
            </div>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdLockEscrowModal">&times;</button>
        </div>
        <div class="brd-modal-body">
            <div class="brd-esc-modal-summary">
                <div class="brd-esc-modal-row">
                    <span>Campaign</span>
                    <strong id="brdLockEscCampName">—</strong>
                </div>
                <div class="brd-esc-modal-row">
                    <span>Current Available Balance</span>
                    <strong id="brdLockEscAvailBal" style="font-family:monospace;">—</strong>
                </div>
                <div class="brd-esc-modal-amount-box">
                    <span>Escrow Amount to Lock</span>
                    <strong id="brdLockEscAmt">—</strong>
                </div>
                <div class="brd-esc-modal-row">
                    <span>Projected Balance After Lock</span>
                    <strong id="brdLockEscAfterBal" style="font-family:monospace;">—</strong>
                </div>
            </div>
            <div class="brd-esc-sim-notice">
                <strong>Simulated Escrow Hold &mdash;</strong> Confirming reserves the campaign budget from your Brand simulated balance into escrow and creates an auditable ledger entry. Duplicate holds are blocked server-side.
            </div>
            <div id="brdLockEscError" class="brd-alert error" style="display:none;margin-bottom:12px;"></div>
            <form id="brdLockEscrowForm" method="POST" action="<?= $baseUrl ?>/brand.php?tab=campaigns">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="lock_escrow_funds">
                <input type="hidden" name="campaign_id" id="brdLockEscCampIdInput" value="0">
                <input type="hidden" name="redirect_tab" value="campaigns">
                <div style="display:flex;justify-content:flex-end;gap:10px;">
                    <button type="button" class="brd-btn-outline" data-brd-close-modal="brdLockEscrowModal">Cancel</button>
                    <button type="submit" class="brd-btn-gold" id="brdLockEscConfirmBtn">Confirm &amp; Lock Escrow</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.brdOpenEditCampaign = function (c) {
    document.getElementById('edit_camp_id').value = c.id || '';
    document.getElementById('edit_camp_title').value = c.title || '';
    document.getElementById('edit_camp_product').value = c.product_name || '';
    document.getElementById('edit_camp_desc').value = c.description || '';
    document.getElementById('edit_camp_cat').value = c.category || 'General';
    document.getElementById('edit_camp_plat').value = c.platform || 'youtube';
    document.getElementById('edit_camp_budget').value = c.budget || '';
    document.getElementById('edit_camp_creators_req').value = c.creators_required || 1;
    document.getElementById('edit_camp_min_fol').value = c.min_followers || '';
    document.getElementById('edit_camp_eng').value = c.engagement_requirement || '';
    document.getElementById('edit_camp_deliv').value = c.deliverable_type || '';
    document.getElementById('edit_camp_start').value = c.start_date || '';
    document.getElementById('edit_camp_deadline').value = c.deadline || '';
    document.getElementById('edit_camp_aud').value = c.target_audience || '';
    document.getElementById('edit_camp_guidelines').value = c.guidelines || c.requirements || '';
    document.getElementById('edit_camp_req').value = c.requirements || c.guidelines || '';
    brdOpenModal('brdEditCampaignModal');
};
<?php if (!empty($_GET['manage_id']) && (int)$_GET['manage_id'] > 0): ?>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof window.brdOpenManageCampaign === 'function') {
        window.brdOpenManageCampaign(<?= json_encode($baseUrl) ?>, <?= (int)$_GET['manage_id'] ?>, <?= json_encode($csrfToken) ?>);
    }
});
<?php endif; ?>
</script>

<?php elseif ($tab === 'create'):
    $activeCreators = DemoDataService::getBrandCreatorsDirectory($brandId);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Create New Campaign</h1>
        <p class="brd-module-sub">Set a brand-controlled fixed budget and submit your brief for Admin compliance approval.</p>
    </div>
    <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline">&larr; Back to My Campaigns</a>
</div>

<div class="brd-card" style="max-width:960px;">
    <div style="background:#EFF6FF;border:1px solid #BFDBFE;border-left:4px solid var(--brd-gold);border-radius:10px;padding:12px 14px;margin-bottom:18px;font-size:0.83rem;color:#1E3A8A;">
        <strong>Brand-Controlled Budget &amp; Admin Review:</strong> Your campaign budget is locked by the brand and cannot be edited by creators during application. Submitted campaigns automatically go to <strong>Pending Approval</strong> before appearing in Discover Campaigns.
    </div>

    <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=create" enctype="multipart/form-data" id="brdCreateCampaignForm" style="display:flex;flex-direction:column;gap:16px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="brand_action" value="create_campaign">

        <div class="brd-form-grid-2">
            <div>
                <label class="brd-label">Campaign Title *</label>
                <input type="text" name="title" required placeholder="e.g. Summer Launch — Dedicated Tech Review" class="brd-input">
            </div>
            <div>
                <label class="brd-label">Brand / Product Name *</label>
                <input type="text" name="product_name" required value="<?= htmlspecialchars($brandName) ?>" placeholder="e.g. Kavach ANC Headphones" class="brd-input">
            </div>
        </div>

        <div>
            <label class="brd-label">Campaign Description &amp; Content Requirements *</label>
            <textarea name="description" rows="3" required placeholder="Describe the product story, campaign goals, and key messaging..." class="brd-textarea"></textarea>
        </div>

        <div class="brd-form-grid-3">
            <div>
                <label class="brd-label">Campaign Category *</label>
                <select name="category" required class="brd-select">
                    <option value="Tech & Gadgets">Tech &amp; Gadgets</option>
                    <option value="Fashion & Lifestyle">Fashion &amp; Lifestyle</option>
                    <option value="Beauty & Personal Care">Beauty &amp; Personal Care</option>
                    <option value="Fitness & Wellness">Fitness &amp; Wellness</option>
                    <option value="Food & Beverage">Food &amp; Beverage</option>
                    <option value="Developer & Open Source">Developer &amp; Open Source</option>
                    <option value="Gaming & Esports">Gaming &amp; Esports</option>
                    <option value="Education & Finance">Education &amp; Finance</option>
                </select>
            </div>
            <div>
                <label class="brd-label">Social Media Platform *</label>
                <select name="platform" required class="brd-select">
                    <option value="youtube">YouTube</option>
                    <option value="instagram">Instagram</option>
                    <option value="tiktok">TikTok</option>
                    <option value="x">X (Twitter)</option>
                    <option value="linkedin">LinkedIn</option>
                </select>
            </div>
            <div>
                <label class="brd-label">Required Content Type *</label>
                <input type="text" name="deliverable_type" required list="brdContentTypePresets" value="Instagram Reel" placeholder="Reel, Story, Post, Video..." class="brd-input">
                <datalist id="brdContentTypePresets">
                    <option value="Instagram Reel">
                    <option value="Instagram Story">
                    <option value="Instagram Post">
                    <option value="YouTube Dedicated Video">
                    <option value="YouTube Shorts">
                    <option value="Sponsored Integration">
                    <option value="LinkedIn Post">
                </datalist>
            </div>
        </div>

        <div class="brd-form-grid-3">
            <div>
                <label class="brd-label">Total Campaign Budget (₹ INR) *</label>
                <input type="number" step="100" min="500" name="budget" id="brdCreateBudget" required value="10000" class="brd-input" style="font-family:monospace;font-weight:700;">
            </div>
            <div>
                <label class="brd-label">Preferred Payment Method (Simulated) *</label>
                <select name="preferred_payment_method" required class="brd-select">
                    <option value="SIMULATED_ESCROW" selected>Simulated Escrow Ledger</option>
                    <option value="UPI_SIMULATED">UPI (Simulated Escrow)</option>
                    <option value="BANK_TRANSFER_SIMULATED">Bank Transfer (Simulated Escrow)</option>
                </select>
            </div>
            <div>
                <label class="brd-label">Post Retention Period *</label>
                <select name="retention_days" required class="brd-select">
                    <option value="7">7 Days Retention</option>
                    <option value="15">15 Days Retention</option>
                    <option value="30" selected>30 Days Retention</option>
                    <option value="60">60 Days Retention</option>
                    <option value="90">90 Days Retention</option>
                </select>
            </div>
        </div>

        <div class="brd-form-grid-3">
            <div>
                <label class="brd-label">Campaign Start Date *</label>
                <input type="date" name="start_date" required value="<?= date('Y-m-d') ?>" class="brd-input">
            </div>
            <div>
                <label class="brd-label">Content Submission Deadline *</label>
                <input type="date" name="deadline" required value="<?= date('Y-m-d', strtotime('+14 days')) ?>" class="brd-input">
            </div>
            <div>
                <label class="brd-label">Campaign End Date *</label>
                <input type="date" name="end_date" required value="<?= date('Y-m-d', strtotime('+44 days')) ?>" class="brd-input">
            </div>
        </div>

        <div class="brd-form-grid-3">
            <div>
                <label class="brd-label">Creators Required *</label>
                <input type="number" min="1" max="50" name="creators_required" value="1" required class="brd-input">
            </div>
            <div>
                <label class="brd-label">Minimum Follower Count</label>
                <select name="min_followers" class="brd-select">
                    <option value="Any">Any Follower Count</option>
                    <option value="10,000+">10,000+ (Micro)</option>
                    <option value="50,000+">50,000+ (Mid-Tier)</option>
                    <option value="200,000+">200,000+ (Macro)</option>
                    <option value="1,000,000+">1,000,000+ (Mega)</option>
                </select>
            </div>
            <div>
                <label class="brd-label">Automated Probe Window</label>
                <select name="retention_hours" class="brd-select">
                    <option value="24" selected>24 Hours (Hour 1, 12, 24 probes)</option>
                    <option value="48">48 Hours</option>
                    <option value="72">72 Hours</option>
                </select>
            </div>
        </div>

        <div class="brd-form-grid-2">
            <div>
                <label class="brd-label">Target Audience &amp; Engagement Goal</label>
                <input type="text" name="target_audience" placeholder="e.g. Tech enthusiasts 18–34 | Min 4% ER" class="brd-input">
                <input type="hidden" name="engagement_requirement" value="">
            </div>
            <div>
                <label class="brd-label">Direct Invite Creator (Optional)</label>
                <select name="creator_id" class="brd-select">
                    <option value="">-- Open Marketplace Immediately --</option>
                    <?php foreach ($activeCreators as $ac): ?>
                    <option value="<?= (int)$ac['id'] ?>"><?= htmlspecialchars($ac['name']) ?> (<?= htmlspecialchars($ac['handle'] ?? '') ?> &bull; <?= ucfirst($ac['platform'] ?? 'multi') ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div>
            <label class="brd-label">Campaign Guidelines &amp; Mandatory Talking Points</label>
            <textarea name="guidelines" rows="3" placeholder="Specify disclosure tags (#ad / #sponsored), brand mentions, links, and do's &amp; don'ts..." class="brd-textarea"></textarea>
        </div>

        <!-- Configurable 3-Stage Payment Milestone Schedule -->
        <div style="background:#F4F8FF;border:1px solid #CBDDF7;border-radius:12px;padding:16px;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
                <div>
                    <div style="font-size:0.86rem;font-weight:800;color:var(--brd-navy);">Custom 3-Stage Payment Milestones (Simulated Escrow Ledger)</div>
                    <div style="font-size:0.76rem;color:var(--brd-muted);">Configure percentages per stage — all 3 stages must total exactly <strong>100%</strong>.</div>
                </div>
                <span id="brdMsTotalBadge" class="brd-badge settled">Total: 100%</span>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px;">
                <div class="brd-card" style="padding:11px 12px;">
                    <div class="brd-label">Stage 1: Application &amp; Escrow Funded</div>
                    <input type="hidden" name="milestone_title_1" value="Application Approval & Escrow Funded">
                    <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
                        <input type="number" step="0.5" min="0" max="100" name="milestone_pct_1" id="brdMsPct1" value="10" required class="brd-input brd-ms-pct" style="width:90px;font-family:monospace;font-weight:700;">
                        <span style="font-weight:700;">%</span>
                        <span id="brdMsAmt1" style="margin-left:auto;font-family:monospace;font-weight:800;color:var(--brd-navy);">₹1,000.00</span>
                    </div>
                    <input type="text" name="milestone_cond_1" value="Released after application confirmation & escrow funding" class="brd-input" style="font-size:0.75rem;padding:6px 8px;">
                </div>

                <div class="brd-card" style="padding:11px 12px;">
                    <div class="brd-label">Stage 2: Retention Checkpoint</div>
                    <input type="hidden" name="milestone_title_2" value="Post Retention Checkpoint">
                    <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
                        <input type="number" step="0.5" min="0" max="100" name="milestone_pct_2" id="brdMsPct2" value="50" required class="brd-input brd-ms-pct" style="width:90px;font-family:monospace;font-weight:700;">
                        <span style="font-weight:700;">%</span>
                        <span id="brdMsAmt2" style="margin-left:auto;font-family:monospace;font-weight:800;color:var(--brd-navy);">₹5,000.00</span>
                    </div>
                    <input type="text" name="milestone_cond_2" value="Released after content approval & specified retention checkpoint" class="brd-input" style="font-size:0.75rem;padding:6px 8px;">
                </div>

                <div class="brd-card" style="padding:11px 12px;">
                    <div class="brd-label">Stage 3: Final Verification Complete</div>
                    <input type="hidden" name="milestone_title_3" value="Final Content Verification & Completion">
                    <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
                        <input type="number" step="0.5" min="0" max="100" name="milestone_pct_3" id="brdMsPct3" value="40" required class="brd-input brd-ms-pct" style="width:90px;font-family:monospace;font-weight:700;">
                        <span style="font-weight:700;">%</span>
                        <span id="brdMsAmt3" style="margin-left:auto;font-family:monospace;font-weight:800;color:var(--brd-navy);">₹4,000.00</span>
                    </div>
                    <input type="text" name="milestone_cond_3" value="Released after final content verification & retention completion" class="brd-input" style="font-size:0.75rem;padding:6px 8px;">
                </div>
            </div>
        </div>

        <div style="display:flex;gap:12px;align-items:center;">
            <button type="submit" id="brdCreateSubmitBtn" class="brd-btn-gold" style="padding:11px 24px;">Publish Campaign Now &rarr;</button>
            <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-btn-outline">Cancel</a>
        </div>
    </form>
</div>
<script>
(function () {
    var budgetEl = document.getElementById('brdCreateBudget');
    var p1 = document.getElementById('brdMsPct1');
    var p2 = document.getElementById('brdMsPct2');
    var p3 = document.getElementById('brdMsPct3');
    var badge = document.getElementById('brdMsTotalBadge');
    var form = document.getElementById('brdCreateCampaignForm');
    function recalcMilestones() {
        var b = Math.max(0, parseFloat(budgetEl ? budgetEl.value : 0) || 0);
        var v1 = parseFloat(p1.value) || 0;
        var v2 = parseFloat(p2.value) || 0;
        var v3 = parseFloat(p3.value) || 0;
        var sum = Math.round((v1 + v2 + v3) * 100) / 100;
        var a1 = Math.round(b * v1) / 100;
        var a2 = Math.round(b * v2) / 100;
        var a3 = Math.max(0, Math.round((b - a1 - a2) * 100) / 100);
        document.getElementById('brdMsAmt1').textContent = '₹' + a1.toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2});
        document.getElementById('brdMsAmt2').textContent = '₹' + a2.toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2});
        document.getElementById('brdMsAmt3').textContent = '₹' + a3.toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2});
        badge.textContent = 'Total: ' + sum + '%';
        if (Math.abs(sum - 100) < 0.01) {
            badge.className = 'brd-badge settled';
        } else {
            badge.className = 'brd-badge rejected';
        }
        return Math.abs(sum - 100) < 0.01;
    }
    [budgetEl, p1, p2, p3].forEach(function (el) { if (el) el.addEventListener('input', recalcMilestones); });
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!recalcMilestones()) {
                e.preventDefault();
                if (typeof window.brdToast === 'function') {
                    window.brdToast('Payment milestone percentages must total exactly 100%.', 'error');
                }
            }
        });
    }
    recalcMilestones();
})();
</script>

<?php elseif ($tab === 'creators'):
    $cSearch = trim((string)($_GET['q'] ?? ''));
    $cPlat = trim((string)($_GET['platform'] ?? 'all'));
    $cCat = trim((string)($_GET['category'] ?? 'all'));
    $cMinFol = (int)($_GET['min_followers'] ?? 0);
    $cMinEng = (float)($_GET['min_engagement'] ?? 0);

    $creatorsList = DemoDataService::getBrandCreatorsDirectory($brandId, [
        'search' => $cSearch,
        'platform' => $cPlat,
        'category' => $cCat,
        'min_followers' => $cMinFol,
        'min_engagement' => $cMinEng,
    ]);
    $invitableCampaigns = DemoDataService::getBrandInvitableCampaigns($brandId);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Discover Creators</h1>
        <p class="brd-module-sub">Browse verified creators, inspect real portfolio metrics, and send campaign invitations.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span class="brd-badge approved"><?= count($creatorsList) ?> Verified Creators</span>
        <div class="brd-view-toggle" data-brd-view-switch="creators" role="group" aria-label="Discover Creators View Mode">
            <button type="button" class="brd-view-btn active" data-brd-view="card">Card View</button>
            <button type="button" class="brd-view-btn" data-brd-view="table">Table View</button>
        </div>
    </div>
</div>

<form method="GET" action="<?= $baseUrl ?>/brand.php" class="brd-filter-bar">
    <input type="hidden" name="tab" value="creators">
    <input type="text" name="q" value="<?= htmlspecialchars($cSearch) ?>" placeholder="Search name, @handle, niche..." class="brd-input" style="flex:1;min-width:190px;">
    <select name="platform" class="brd-select" style="width:auto;min-width:130px;">
        <option value="all" <?= $cPlat === 'all' ? 'selected' : '' ?>>All Platforms</option>
        <option value="youtube" <?= $cPlat === 'youtube' ? 'selected' : '' ?>>YouTube</option>
        <option value="instagram" <?= $cPlat === 'instagram' ? 'selected' : '' ?>>Instagram</option>
        <option value="tiktok" <?= $cPlat === 'tiktok' ? 'selected' : '' ?>>TikTok</option>
        <option value="facebook" <?= $cPlat === 'facebook' ? 'selected' : '' ?>>Facebook</option>
        <option value="x" <?= $cPlat === 'x' ? 'selected' : '' ?>>X (Twitter)</option>
        <option value="linkedin" <?= $cPlat === 'linkedin' ? 'selected' : '' ?>>LinkedIn</option>
    </select>
    <select name="category" class="brd-select" style="width:auto;min-width:150px;">
        <option value="all" <?= $cCat === 'all' ? 'selected' : '' ?>>All Categories</option>
        <option value="Tech & Gadgets" <?= $cCat === 'Tech & Gadgets' ? 'selected' : '' ?>>Tech &amp; Gadgets</option>
        <option value="Fashion & Lifestyle" <?= $cCat === 'Fashion & Lifestyle' ? 'selected' : '' ?>>Fashion &amp; Lifestyle</option>
        <option value="Beauty & Skincare" <?= $cCat === 'Beauty & Skincare' ? 'selected' : '' ?>>Beauty &amp; Skincare</option>
        <option value="Fitness & Wellness" <?= $cCat === 'Fitness & Wellness' ? 'selected' : '' ?>>Fitness &amp; Wellness</option>
        <option value="Developer & Open Source" <?= $cCat === 'Developer & Open Source' ? 'selected' : '' ?>>Developer &amp; Open Source</option>
    </select>
    <select name="min_followers" class="brd-select" style="width:auto;min-width:130px;">
        <option value="0" <?= $cMinFol === 0 ? 'selected' : '' ?>>Any Followers</option>
        <option value="50000" <?= $cMinFol === 50000 ? 'selected' : '' ?>>50K+ Followers</option>
        <option value="100000" <?= $cMinFol === 100000 ? 'selected' : '' ?>>100K+ Followers</option>
        <option value="150000" <?= $cMinFol === 150000 ? 'selected' : '' ?>>150K+ Followers</option>
    </select>
    <select name="min_engagement" class="brd-select" style="width:auto;min-width:130px;">
        <option value="0" <?= $cMinEng == 0 ? 'selected' : '' ?>>Any Engagement</option>
        <option value="5" <?= $cMinEng == 5 ? 'selected' : '' ?>>5%+ ER</option>
        <option value="6" <?= $cMinEng == 6 ? 'selected' : '' ?>>6%+ ER</option>
    </select>
    <button type="submit" class="brd-btn-navy brd-btn-sm">Apply Filters</button>
    <?php if ($cSearch !== '' || $cPlat !== 'all' || $cCat !== 'all' || $cMinFol > 0 || $cMinEng > 0): ?>
        <a href="<?= $baseUrl ?>/brand.php?tab=creators" class="brd-btn-outline brd-btn-sm">Reset</a>
    <?php endif; ?>
</form>

<?php if (empty($creatorsList)): ?>
<div class="brd-card" style="text-align:center;padding:34px;">
    <h3 style="margin:0 0 6px;color:var(--brd-navy);">No Creators Match Your Filters</h3>
    <p style="margin:0 0 12px;color:var(--brd-muted);font-size:0.85rem;">Reset filters or adjust follower/engagement criteria to see verified creators.</p>
    <a href="<?= $baseUrl ?>/brand.php?tab=creators" class="brd-btn-navy brd-btn-sm">Reset Filters</a>
</div>
<?php else: ?>
<div class="brd-cards-grid" data-brd-view-pane="creators:card">
    <?php foreach ($creatorsList as $cr):
        $crAvatar = crtAvatarUrl($cr['avatar_url'] ?? '', $cr['name'] ?? 'Creator', (int)$cr['id'], $baseUrl);
        $crFallback = crtAvatarSvg($cr['name'] ?? 'Creator', (int)$cr['id']);
        $folCount = (int)($cr['followers_count'] ?? 0);
        $folFmt = $folCount >= 1000000 ? round($folCount / 1000000, 1) . 'M' : ($folCount >= 1000 ? round($folCount / 1000, 1) . 'K' : (string)$folCount);
        $invSt = strtoupper((string)($cr['latest_invite_status'] ?? ''));
        $invBadgeCls = $invSt === 'ACCEPTED' ? 'accepted' : ($invSt === 'DECLINED' || $invSt === 'REJECTED' ? 'rejected' : 'pending');
        $crOffersJson = htmlspecialchars(json_encode($cr['brand_offers_all'] ?? []), ENT_QUOTES, 'UTF-8');
    ?>
    <article class="brd-card" style="display:flex;flex-direction:column;justify-content:space-between;gap:12px;" data-brd-searchable="<?= htmlspecialchars($cr['name'] . ' ' . ($cr['handle'] ?? '') . ' ' . ($cr['niche'] ?? '') . ' ' . ($cr['platform'] ?? '')) ?>">
        <div>
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">
                <img src="<?= htmlspecialchars($crAvatar) ?>" data-fallback="<?= htmlspecialchars($crFallback) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($cr['name']) ?>" style="width:52px;height:52px;border-radius:12px;object-fit:cover;border:2px solid var(--brd-gold);">
                <div style="min-width:0;flex:1;">
                    <h3 style="margin:0;font-size:0.98rem;font-weight:800;color:var(--brd-navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                        <?= htmlspecialchars($cr['name']) ?>
                    </h3>
                    <div style="font-size:0.78rem;color:var(--brd-muted);font-family:monospace;"><?= htmlspecialchars($cr['handle'] ?? '@creator') ?></div>
                </div>
                <span class="brd-badge approved"><?= htmlspecialchars(ucfirst($cr['platform'] ?? 'Multi')) ?></span>
            </div>
            <div style="margin-bottom:8px;display:flex;flex-wrap:wrap;gap:4px;align-items:center;">
                <span class="brd-badge muted"><?= htmlspecialchars($cr['niche'] ?? 'General') ?></span>
                <?php if ($cr['rating'] !== null): ?>
                    <span class="brd-badge settled">&#9733; <?= htmlspecialchars($cr['rating']) ?></span>
                <?php endif; ?>
                <?php if ($invSt !== ''): ?>
                    <span class="brd-badge <?= htmlspecialchars($invBadgeCls) ?>" data-brd-creator-inv-badge="<?= (int)$cr['id'] ?>">Invite: <?= htmlspecialchars(ucfirst(strtolower($invSt))) ?></span>
                <?php else: ?>
                    <span class="brd-badge muted" data-brd-creator-inv-badge="<?= (int)$cr['id'] ?>" hidden></span>
                <?php endif; ?>
            </div>
            <p style="margin:0 0 12px;font-size:0.81rem;color:#475569;line-height:1.45;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
                <?= htmlspecialchars($cr['bio'] ?: 'Verified sponsorship creator on CreatorTrust.') ?>
            </p>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;background:#F4F8FF;border:1px solid var(--brd-border-soft);border-radius:10px;padding:9px;text-align:center;">
                <div>
                    <div style="font-size:0.66rem;color:var(--brd-muted);font-weight:700;text-transform:uppercase;">Followers</div>
                    <div style="font-weight:800;font-size:0.9rem;color:var(--brd-navy);"><?= $folFmt ?: '—' ?></div>
                </div>
                <div>
                    <div style="font-size:0.66rem;color:var(--brd-muted);font-weight:700;text-transform:uppercase;">Engagement</div>
                    <div style="font-weight:800;font-size:0.9rem;color:var(--brd-green);"><?= !empty($cr['engagement_rate']) ? number_format((float)$cr['engagement_rate'], 1) . '%' : '—' ?></div>
                </div>
                <div>
                    <div style="font-size:0.66rem;color:var(--brd-muted);font-weight:700;text-transform:uppercase;">Past Deals</div>
                    <div style="font-weight:800;font-size:0.9rem;color:var(--brd-navy);"><?= (int)$cr['completed_collabs'] ?></div>
                </div>
            </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="brd-btn-outline brd-btn-sm" style="flex:1;" data-brd-view-profile="<?= (int)$cr['id'] ?>" data-brd-base-url="<?= htmlspecialchars($baseUrl) ?>">View Profile</button>
            <button type="button" class="brd-btn-gold brd-btn-sm" style="flex:1;" data-brd-invite-creator="<?= (int)$cr['id'] ?>" data-brd-invite-name="<?= htmlspecialchars($cr['name']) ?>" data-brd-invite-handle="<?= htmlspecialchars($cr['handle'] ?? '') ?>" data-brd-invite-offers="<?= $crOffersJson ?>">Invite to Campaign</button>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<div class="brd-card" style="padding:0;overflow:hidden;" data-brd-view-pane="creators:table" hidden>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Creator</th>
                    <th>Platform</th>
                    <th>Category</th>
                    <th>Followers</th>
                    <th>Engagement Rate</th>
                    <th>Past Collaborations</th>
                    <th>Invite Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($creatorsList as $cr):
                    $crAvatar = crtAvatarUrl($cr['avatar_url'] ?? '', $cr['name'] ?? 'Creator', (int)$cr['id'], $baseUrl);
                    $crFallback = crtAvatarSvg($cr['name'] ?? 'Creator', (int)$cr['id']);
                    $folCount = (int)($cr['followers_count'] ?? 0);
                    $folFmt = $folCount >= 1000000 ? round($folCount / 1000000, 1) . 'M' : ($folCount >= 1000 ? round($folCount / 1000, 1) . 'K' : (string)$folCount);
                    $invSt = strtoupper((string)($cr['latest_invite_status'] ?? ''));
                    $invBadgeCls = $invSt === 'ACCEPTED' ? 'accepted' : ($invSt === 'DECLINED' || $invSt === 'REJECTED' ? 'rejected' : 'pending');
                    $crOffersJson = htmlspecialchars(json_encode($cr['brand_offers_all'] ?? []), ENT_QUOTES, 'UTF-8');
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($cr['name'] . ' ' . ($cr['handle'] ?? '') . ' ' . ($cr['niche'] ?? '') . ' ' . ($cr['platform'] ?? '')) ?>">
                    <td>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <img src="<?= htmlspecialchars($crAvatar) ?>" data-fallback="<?= htmlspecialchars($crFallback) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($cr['name']) ?>" style="width:38px;height:38px;border-radius:10px;object-fit:cover;border:1.5px solid var(--brd-gold);">
                            <div>
                                <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($cr['name']) ?></div>
                                <div style="font-size:0.74rem;color:var(--brd-muted);font-family:monospace;"><?= htmlspecialchars($cr['handle'] ?? '@creator') ?></div>
                            </div>
                        </div>
                    </td>
                    <td><span class="brd-badge approved"><?= htmlspecialchars(ucfirst($cr['platform'] ?? 'Multi')) ?></span></td>
                    <td><span class="brd-badge muted"><?= htmlspecialchars($cr['niche'] ?? 'General') ?></span></td>
                    <td style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($folFmt ?: '—') ?></td>
                    <td style="font-weight:700;color:var(--brd-green);"><?= !empty($cr['engagement_rate']) ? number_format((float)$cr['engagement_rate'], 1) . '%' : '—' ?></td>
                    <td style="font-weight:700;color:var(--brd-navy);"><?= (int)$cr['completed_collabs'] ?></td>
                    <td>
                        <?php if ($invSt !== ''): ?>
                            <span class="brd-badge <?= htmlspecialchars($invBadgeCls) ?>" data-brd-creator-inv-badge="<?= (int)$cr['id'] ?>"><?= htmlspecialchars(ucfirst(strtolower($invSt))) ?></span>
                        <?php else: ?>
                            <span class="brd-badge muted" data-brd-creator-inv-badge="<?= (int)$cr['id'] ?>">Not Invited</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-profile="<?= (int)$cr['id'] ?>" data-brd-base-url="<?= htmlspecialchars($baseUrl) ?>">View Profile</button>
                            <button type="button" class="brd-btn-gold brd-btn-sm" data-brd-invite-creator="<?= (int)$cr['id'] ?>" data-brd-invite-name="<?= htmlspecialchars($cr['name']) ?>" data-brd-invite-handle="<?= htmlspecialchars($cr['handle'] ?? '') ?>" data-brd-invite-offers="<?= $crOffersJson ?>">Invite to Campaign</button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'applications'):
    $appCampFilter = (int)($_GET['campaign_id'] ?? 0);
    $appStatusFilter = trim((string)($_GET['status'] ?? 'all'));
    $appSearch = trim((string)($_GET['q'] ?? ''));
    $apps = DemoDataService::getBrandApplications($brandId, [
        'campaign_id' => $appCampFilter,
        'status' => $appStatusFilter,
        'search' => $appSearch,
    ]);
    $myBrandCamps = DemoDataService::getBrandCampaigns($brandId);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Creator Applications Received</h1>
        <p class="brd-module-sub">Review pitches submitted by creators. Accepting an application moves the collaboration to Awaiting Payment so you can fund escrow.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/brand.php?tab=invitations" class="brd-btn-outline brd-btn-sm">My Invitations &rarr;</a>
        <span class="brd-badge approved"><?= count($apps) ?> Applications</span>
        <div class="brd-view-toggle" data-brd-view-switch="applications" role="group" aria-label="Creator Applications View Mode">
            <button type="button" class="brd-view-btn active" data-brd-view="card">Card View</button>
            <button type="button" class="brd-view-btn" data-brd-view="table">Table View</button>
        </div>
    </div>
</div>

<form method="GET" action="<?= $baseUrl ?>/brand.php" class="brd-filter-bar">
    <input type="hidden" name="tab" value="applications">
    <input type="text" name="q" value="<?= htmlspecialchars($appSearch) ?>" placeholder="Search creator, @handle, campaign, deliverable..." class="brd-input" style="flex:1;min-width:190px;">
    <select name="campaign_id" class="brd-select" style="width:auto;min-width:200px;">
        <option value="0">All Brand Campaigns</option>
        <?php foreach ($myBrandCamps as $mc): ?>
        <option value="<?= (int)$mc['id'] ?>" <?= $appCampFilter === (int)$mc['id'] ? 'selected' : '' ?>><?= htmlspecialchars($mc['title']) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="status" class="brd-select" style="width:auto;min-width:150px;">
        <option value="all" <?= $appStatusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
        <option value="PENDING" <?= $appStatusFilter === 'PENDING' ? 'selected' : '' ?>>Pending</option>
        <option value="ACCEPTED" <?= $appStatusFilter === 'ACCEPTED' ? 'selected' : '' ?>>Accepted</option>
        <option value="REJECTED" <?= $appStatusFilter === 'REJECTED' ? 'selected' : '' ?>>Rejected</option>
    </select>
    <button type="submit" class="brd-btn-navy brd-btn-sm">Filter</button>
    <?php if ($appCampFilter > 0 || $appStatusFilter !== 'all' || $appSearch !== ''): ?>
        <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="brd-btn-outline brd-btn-sm">Reset</a>
    <?php endif; ?>
</form>

<?php if (empty($apps)): ?>
<div class="brd-card" style="text-align:center;padding:38px;">
    <h3 style="margin:0 0 6px;color:var(--brd-navy);">No Applications Match Filter</h3>
    <p style="margin:0;color:var(--brd-muted);font-size:0.85rem;">Creators can apply to your published campaigns directly from Discover Campaigns.</p>
</div>
<?php else: ?>
<div class="brd-cards-grid" data-brd-view-pane="applications:card">
    <?php foreach ($apps as $ap):
        $aSt = strtoupper((string)($ap['status'] ?? 'PENDING'));
        $aCls = strtolower($aSt);
        $meta = $ap['parsed_meta'] ?? [];
        $cAv = crtAvatarUrl($ap['creator_avatar'] ?? '', $ap['creator_name'] ?? 'Creator', (int)$ap['creator_id'], $baseUrl);
        $cAvSvg = crtAvatarSvg($ap['creator_name'] ?? 'Creator', (int)$ap['creator_id']);
        $delivSummary = $meta['deliverables_summary'] ?: ($ap['deliverable_type'] ?? 'Standard Deliverable');
        $pitchSummary = $meta['pitch'] ?: ($ap['message'] ?? 'Creator application submitted.');
        $appliedDate = !empty($ap['created_at']) ? date('M d, Y', strtotime($ap['created_at'])) : '—';
    ?>
    <article class="brd-card brd-app-card" style="display:flex;flex-direction:column;justify-content:space-between;gap:10px;" data-brd-searchable="<?= htmlspecialchars($ap['creator_name'] . ' ' . ($ap['creator_handle'] ?? '') . ' ' . $ap['campaign_title'] . ' ' . $delivSummary) ?>">
        <div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px;">
                <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                    <img src="<?= htmlspecialchars($cAv) ?>" data-fallback="<?= htmlspecialchars($cAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($ap['creator_name']) ?>" style="width:44px;height:44px;border-radius:11px;object-fit:cover;border:2px solid var(--brd-gold);flex-shrink:0;">
                    <div style="min-width:0;">
                        <h3 style="margin:0;font-size:0.95rem;font-weight:800;color:var(--brd-navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <?= htmlspecialchars($ap['creator_name']) ?>
                        </h3>
                        <div style="font-size:0.76rem;color:var(--brd-muted);font-family:monospace;"><?= htmlspecialchars($ap['creator_handle'] ?? '@creator') ?></div>
                    </div>
                </div>
                <span class="brd-badge <?= htmlspecialchars($aCls) ?>" aria-label="Application status <?= htmlspecialchars($aSt) ?>">
                    <?= htmlspecialchars(ucwords(strtolower($aSt))) ?>
                </span>
            </div>

            <div style="background:#F4F8FF;border:1px solid var(--brd-border-soft);border-radius:10px;padding:10px 12px;margin-bottom:10px;">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;flex-wrap:wrap;">
                    <div style="font-size:0.84rem;font-weight:800;color:var(--brd-navy);"><?= htmlspecialchars($ap['campaign_title']) ?></div>
                    <div style="font-family:monospace;font-weight:800;font-size:0.84rem;color:var(--brd-navy);"><?= formatINR((float)($ap['budget'] ?? $ap['offered_amount'])) ?></div>
                </div>
                <div style="font-size:0.76rem;color:#334155;margin-top:4px;font-weight:600;">Deliverable: <?= htmlspecialchars($delivSummary) ?></div>
            </div>

            <p style="margin:0 0 8px;font-size:0.8rem;color:#475569;line-height:1.45;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
                <?= htmlspecialchars($pitchSummary) ?>
            </p>
            <div style="font-size:0.74rem;color:var(--brd-muted);">Applied: <strong><?= htmlspecialchars($appliedDate) ?></strong></div>
        </div>

        <div style="display:flex;gap:6px;flex-wrap:wrap;padding-top:8px;border-top:1px solid var(--brd-border-soft);">
            <button type="button" class="brd-btn-outline brd-btn-sm" style="flex:1;" data-brd-view-app="<?= (int)$ap['id'] ?>" data-brd-base-url="<?= htmlspecialchars($baseUrl) ?>">View Application</button>
            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-creator="<?= (int)$ap['creator_id'] ?>">Profile</button>
            <?php if ($aSt === 'PENDING'): ?>
            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=applications" style="display:inline;" data-brd-confirm="Accept this creator application? Collaboration will enter Awaiting Payment so you can review and fund escrow." data-brd-confirm-title="Accept Application">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="accept_application">
                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                <button type="submit" class="brd-btn-success brd-btn-sm">Accept</button>
            </form>
            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=applications" style="display:inline;" data-brd-confirm="Reject this creator application?" data-brd-confirm-title="Reject Application">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="brand_action" value="reject_application">
                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                <button type="submit" class="brd-btn-danger brd-btn-sm">Reject</button>
            </form>
            <?php elseif ($aSt === 'ACCEPTED' && strtoupper((string)($ap['campaign_status'] ?? '')) === 'AWAITING_PAYMENT'): ?>
            <button type="button" class="brd-btn-gold brd-btn-sm" data-brd-pay-open="<?= (int)$ap['campaign_id'] ?>">Fund Escrow</button>
            <?php endif; ?>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<div class="brd-card" style="padding:0;overflow:hidden;" data-brd-view-pane="applications:table" hidden>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Creator</th>
                    <th>Campaign &amp; Budget</th>
                    <th>Proposed Deliverables</th>
                    <th>Applied Date</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($apps as $ap):
                    $aSt = strtoupper((string)($ap['status'] ?? 'PENDING'));
                    $aCls = strtolower($aSt);
                    $meta = $ap['parsed_meta'] ?? [];
                    $cAv = crtAvatarUrl($ap['creator_avatar'] ?? '', $ap['creator_name'] ?? 'Creator', (int)$ap['creator_id'], $baseUrl);
                    $cAvSvg = crtAvatarSvg($ap['creator_name'] ?? 'Creator', (int)$ap['creator_id']);
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($ap['creator_name'] . ' ' . ($ap['creator_handle'] ?? '') . ' ' . $ap['campaign_title']) ?>">
                    <td>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <img src="<?= htmlspecialchars($cAv) ?>" data-fallback="<?= htmlspecialchars($cAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="" style="width:36px;height:36px;border-radius:10px;object-fit:cover;">
                            <div>
                                <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($ap['creator_name']) ?></div>
                                <div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($ap['creator_handle'] ?? '') ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($ap['campaign_title']) ?></div>
                        <div style="font-size:0.75rem;color:var(--brd-muted);font-family:monospace;">Budget: <?= formatINR((float)($ap['budget'] ?? $ap['offered_amount'])) ?></div>
                    </td>
                    <td style="max-width:220px;">
                        <div style="font-size:0.8rem;font-weight:600;color:var(--brd-text);"><?= htmlspecialchars($meta['deliverables_summary'] ?: ($ap['deliverable_type'] ?? 'Standard Deliverable')) ?></div>
                        <div style="font-size:0.74rem;color:var(--brd-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($meta['pitch'] ?: ($ap['message'] ?? '')) ?></div>
                    </td>
                    <td style="font-size:0.78rem;color:var(--brd-muted);white-space:nowrap;"><?= !empty($ap['created_at']) ? date('M d, Y', strtotime($ap['created_at'])) : '—' ?></td>
                    <td>
                        <span class="brd-badge <?= htmlspecialchars($aCls) ?>" aria-label="Application status <?= htmlspecialchars($aSt) ?>">
                            <?= htmlspecialchars(ucwords(strtolower($aSt))) ?>
                        </span>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-app="<?= (int)$ap['id'] ?>" data-brd-base-url="<?= htmlspecialchars($baseUrl) ?>">View Application</button>
                            <?php if ($aSt === 'PENDING'): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=applications" style="display:inline;" data-brd-confirm="Accept this creator application? Collaboration will enter Awaiting Payment so you can review and fund escrow." data-brd-confirm-title="Accept Application">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="accept_application">
                                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                                <button type="submit" class="brd-btn-success brd-btn-sm">Accept</button>
                            </form>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=applications" style="display:inline;" data-brd-confirm="Reject this creator application?" data-brd-confirm-title="Reject Application">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="reject_application">
                                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                                <button type="submit" class="brd-btn-danger brd-btn-sm">Reject</button>
                            </form>
                            <?php elseif ($aSt === 'ACCEPTED' && strtoupper((string)($ap['campaign_status'] ?? '')) === 'AWAITING_PAYMENT'): ?>
                            <button type="button" class="brd-btn-gold brd-btn-sm" data-brd-pay-open="<?= (int)$ap['campaign_id'] ?>">Fund Collaboration</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="brd-modal-backdrop" id="brdApplicationDetailModal" role="dialog" aria-modal="true">
    <div class="brd-modal">
        <div class="brd-modal-header">
            <h3 class="brd-modal-title">Creator Application Details</h3>
            <button type="button" class="brd-modal-close" data-brd-close-modal="brdApplicationDetailModal">&times;</button>
        </div>
        <div class="brd-modal-body" id="brdApplicationDetailBody"></div>
    </div>
</div>

<?php elseif ($tab === 'invitations'):
    $invSubTab = ($_GET['subtab'] ?? 'sent') === 'received' ? 'received' : 'sent';
    $invList = DemoDataService::getBrandInvitations($brandId);
    $invApps = DemoDataService::getBrandApplications($brandId, ['campaign_id' => 0, 'status' => 'all', 'search' => '']);
    $invCampaigns = DemoDataService::getBrandInvitableCampaigns($brandId);
    $invCreators = DemoDataService::getBrandCreatorsDirectory($brandId);
    $invDepositHistory = DemoDataService::getBrandInvitationDepositHistory($brandId, 15);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">My Invitations &amp; Applications</h1>
        <p class="brd-module-sub">Track outbound creator invitations alongside incoming creator applications, responses, and escrow funding.</p>
    </div>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <a href="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=sent" class="<?= $invSubTab === 'sent' ? 'brd-btn-navy' : 'brd-btn-outline' ?> brd-btn-sm">
            Invitations Sent (<?= count($invList) ?>)
        </a>
        <a href="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=received" class="<?= $invSubTab === 'received' ? 'brd-btn-navy' : 'brd-btn-outline' ?> brd-btn-sm">
            Creator Applications Received (<?= count($invApps) ?>)
        </a>
    </div>
</div>

<?php if ($invSubTab === 'sent'): ?>
<div class="brd-card" style="margin-bottom:18px;">
    <div class="brd-card-header">
        <div>
            <h2 class="brd-card-title">Send Direct Invitation</h2>
            <p class="brd-card-sub">Duplicate invitations for the same creator and campaign are automatically blocked.</p>
        </div>
    </div>
    <?php if (empty($invCampaigns)): ?>
        <p style="font-size:0.84rem;color:var(--brd-muted);margin:0;">Create an open campaign to invite creators. <a href="<?= $baseUrl ?>/brand.php?tab=create" style="color:var(--brd-navy);font-weight:700;">Create Campaign &rarr;</a></p>
    <?php else: ?>
    <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=sent" class="brd-form-grid-3" style="align-items:end;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="brand_action" value="send_invitation">
        <input type="hidden" name="redirect_tab" value="invitations">
        <div>
            <label class="brd-label">Select Campaign *</label>
            <select name="campaign_id" required class="brd-select">
                <?php foreach ($invCampaigns as $ic):
                    $pLabel = trim((string)($ic['product_name'] ?? ''));
                    $tLabel = trim((string)($ic['title'] ?? ''));
                    $optTitle = ($pLabel !== '' && stripos($tLabel, $pLabel) === false) ? ($pLabel . ' — ' . $tLabel) : $tLabel;
                    $catLbl = trim((string)($ic['category'] ?? 'General'));
                    $stLbl = str_replace('_', ' ', strtoupper((string)($ic['status'] ?? 'APPROVED')));
                ?>
                <option value="<?= (int)$ic['id'] ?>"><?= htmlspecialchars($optTitle) ?> (<?= formatINR((float)$ic['budget']) ?> &bull; <?= htmlspecialchars($catLbl) ?> &bull; <?= htmlspecialchars($stLbl) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="brd-label">Select Verified Creator *</label>
            <select name="creator_id" required class="brd-select">
                <?php foreach ($invCreators as $icr): ?>
                <option value="<?= (int)$icr['id'] ?>"><?= htmlspecialchars($icr['name']) ?> (<?= htmlspecialchars($icr['handle'] ?? '') ?> &bull; <?= ucfirst($icr['platform'] ?? 'multi') ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="brd-label">Custom Note</label>
            <div style="display:flex;gap:8px;">
                <input type="text" name="message" placeholder="Brief collaboration pitch..." class="brd-input">
                <button type="submit" class="brd-btn-gold" style="white-space:nowrap;">Send Invite</button>
            </div>
        </div>
    </form>
    <?php endif; ?>
</div>

<div class="brd-card" style="padding:0;overflow:hidden;">
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Creator</th>
                    <th>Campaign &amp; Offer</th>
                    <th>Invitation Date</th>
                    <th>Invitation Status</th>
                    <th>Creator Response</th>
                    <th>Funding Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invList)): ?>
                <tr><td colspan="7" style="text-align:center;color:var(--brd-muted);padding:26px;">No invitations sent yet.</td></tr>
                <?php else: foreach ($invList as $inv):
                    $iSt = strtoupper((string)($inv['status'] ?? 'PENDING'));
                    $iCls = $iSt === 'EXPIRED' ? 'muted' : ($iSt === 'DECLINED' ? 'rejected' : strtolower($iSt));
                    $iLabel = $iSt === 'EXPIRED' ? 'Cancelled' : (($iSt === 'DECLINED' || $iSt === 'REJECTED') ? 'Rejected' : ucwords(strtolower($iSt)));
                    $cAv = crtAvatarUrl($inv['creator_avatar'] ?? '', $inv['creator_name'] ?? 'Creator', (int)$inv['creator_id'], $baseUrl);
                    $cAvSvg = crtAvatarSvg($inv['creator_name'] ?? 'Creator', (int)$inv['creator_id']);
                    $campStUpper = strtoupper((string)($inv['campaign_status'] ?? ''));
                    $escStUpper = strtoupper((string)($inv['escrow_status'] ?? ''));
                    $offerEscUpper = strtoupper((string)($inv['offer_escrow_status'] ?? ''));
                    $latestOrdUpper = strtoupper((string)($inv['latest_order_status'] ?? ''));
                    $isFunded = ($offerEscUpper === 'FUNDED')
                        || in_array($escStUpper, ['HELD', 'RELEASED'], true)
                        || in_array($campStUpper, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'], true);
                    $isFailedDeposit = (!$isFunded && ($offerEscUpper === 'FAILED' || $latestOrdUpper === 'FAILED'));
                    $needsFunding = ($iSt === 'ACCEPTED' && !$isFunded && !in_array($campStUpper, ['CANCELLED', 'REJECTED'], true));
                    $responseSummary = $iSt === 'ACCEPTED'
                        ? ('Accepted' . (!empty($inv['responded_at']) ? ' on ' . date('M d', strtotime($inv['responded_at'])) : ''))
                        : (($iSt === 'REJECTED' || $iSt === 'DECLINED')
                            ? ('Rejected' . (!empty($inv['responded_at']) ? ' on ' . date('M d', strtotime($inv['responded_at'])) : ''))
                            : ($iSt === 'EXPIRED' ? 'Cancelled / Expired' : 'Awaiting response'));
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($inv['creator_name'] . ' ' . $inv['campaign_title'] . ' ' . $iLabel) ?>">
                    <td>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <img src="<?= htmlspecialchars($cAv) ?>" data-fallback="<?= htmlspecialchars($cAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="" style="width:36px;height:36px;border-radius:10px;object-fit:cover;">
                            <div>
                                <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($inv['creator_name']) ?></div>
                                <div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($inv['creator_handle'] ?? '') ?> &bull; <?= ucfirst($inv['creator_platform'] ?? '') ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$inv['campaign_id'] ?>" style="font-weight:700;color:var(--brd-navy);text-decoration:none;"><?= htmlspecialchars($inv['campaign_title']) ?></a>
                        <div style="font-size:0.75rem;font-family:monospace;font-weight:700;color:var(--brd-muted);"><?= formatINR((float)($inv['offered_amount'] ?? $inv['budget'])) ?> <span style="font-family:inherit;font-size:0.68rem;">(Fixed)</span></div>
                    </td>
                    <td style="font-size:0.78rem;color:var(--brd-muted);white-space:nowrap;"><?= !empty($inv['created_at']) ? date('M d, Y', strtotime($inv['created_at'])) : '—' ?></td>
                    <td><span class="brd-badge <?= htmlspecialchars($iCls) ?>"><?= htmlspecialchars($iLabel) ?></span></td>
                    <td style="font-size:0.78rem;color:var(--brd-text);"><?= htmlspecialchars($responseSummary) ?></td>
                    <td>
                        <?php if ($iSt === 'ACCEPTED'): ?>
                            <?php if ($isFunded): ?>
                                <span class="brd-badge approved">&check; Amount Secured</span>
                                <?php if (!empty($inv['latest_tx_reference'])): ?>
                                    <div style="font-size:0.68rem;font-family:monospace;color:var(--brd-muted);margin-top:3px;"><?= htmlspecialchars((string)$inv['latest_tx_reference']) ?></div>
                                <?php endif; ?>
                            <?php elseif ($isFailedDeposit): ?>
                                <span class="brd-badge rejected">Payment Failed</span>
                                <div style="font-size:0.68rem;color:var(--brd-muted);margin-top:3px;">Awaiting Deposit retry</div>
                            <?php else: ?>
                                <span class="brd-badge pending">Awaiting Deposit</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="font-size:0.76rem;color:var(--brd-muted);">Not Required</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-creator="<?= (int)$inv['creator_id'] ?>">View Profile</button>
                            <?php if ($needsFunding): ?>
                            <button type="button" class="brd-btn-deposit brd-btn-sm" data-brd-pay-open="<?= (int)$inv['campaign_id'] ?>">Fund Escrow &middot; Deposit to Escrow</button>
                            <?php elseif ($iSt === 'PENDING'): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=sent" style="display:inline;" data-brd-confirm="Withdraw this pending invitation?" data-brd-confirm-title="Withdraw Invitation">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="cancel_invitation">
                                <input type="hidden" name="offer_id" value="<?= (int)$inv['id'] ?>">
                                <button type="submit" class="brd-btn-danger brd-btn-sm">Withdraw Invitation</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$inv['campaign_id'] ?>" class="brd-btn-outline brd-btn-sm">Campaign</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Simulated Escrow Deposit Transaction History -->
<div class="brd-card" id="brdInvDepositHistoryCard" style="margin-top:18px;padding:0;overflow:hidden;">
    <div style="padding:14px 18px;border-bottom:1px solid var(--brd-border-soft);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div>
            <h2 class="brd-card-title" style="margin:0;">Simulated Escrow Deposit History</h2>
            <p class="brd-card-sub" style="margin:2px 0 0;">Transaction ID, checkout method, date, fixed campaign amount, and deposit verification status.</p>
        </div>
        <span class="brd-badge held">SIMULATED LEDGER</span>
    </div>
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Transaction ID</th>
                    <th>Campaign &amp; Creator</th>
                    <th>Payment Method</th>
                    <th>Date</th>
                    <th>Amount</th>
                    <th>Deposit Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invDepositHistory)): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--brd-muted);padding:22px;">No escrow deposits recorded yet. Accepted invitations show a Deposit to Escrow button above.</td></tr>
                <?php else: foreach ($invDepositHistory as $dtx):
                    $oSt = strtoupper((string)($dtx['order_status'] ?? 'INITIATED'));
                    $dBadgeCls = $oSt === 'SUCCESS' ? 'approved' : ($oSt === 'FAILED' ? 'rejected' : 'pending');
                    $dBadgeText = $oSt === 'SUCCESS' ? 'Amount Secured' : ($oSt === 'FAILED' ? 'Payment Failed' : 'Awaiting Deposit');
                ?>
                <tr>
                    <td style="font-family:monospace;font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars((string)$dtx['tx_reference']) ?></td>
                    <td>
                        <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars((string)$dtx['campaign_title']) ?></div>
                        <div style="font-size:0.73rem;color:var(--brd-muted);"><?= htmlspecialchars((string)($dtx['creator_name'] ?: 'Assigned Creator')) ?></div>
                    </td>
                    <td style="font-size:0.78rem;"><?= htmlspecialchars((string)($dtx['payment_method'] ?: 'Simulated Escrow')) ?></td>
                    <td style="font-size:0.76rem;color:var(--brd-muted);white-space:nowrap;"><?= !empty($dtx['tx_date']) ? date('M d, Y H:i', strtotime((string)$dtx['tx_date'])) : '—' ?></td>
                    <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)($dtx['base_amount'] > 0 ? $dtx['base_amount'] : $dtx['amount'])) ?></td>
                    <td><span class="brd-badge <?= htmlspecialchars($dBadgeCls) ?>"><?= htmlspecialchars($dBadgeText) ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="brd-card" style="padding:0;overflow:hidden;">
    <div class="brd-table-wrap">
        <table class="brd-table">
            <thead>
                <tr>
                    <th>Creator</th>
                    <th>Campaign Applied</th>
                    <th>Applied Date</th>
                    <th>Proposal &amp; Deliverables</th>
                    <th>Fixed Budget</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invApps)): ?>
                <tr><td colspan="7" style="text-align:center;color:var(--brd-muted);padding:26px;">No creator applications received yet.</td></tr>
                <?php else: foreach ($invApps as $ap):
                    $aSt = strtoupper((string)($ap['status'] ?? 'PENDING'));
                    $aCls = strtolower($aSt);
                    $meta = $ap['parsed_meta'] ?? [];
                    $cAv = crtAvatarUrl($ap['creator_avatar'] ?? '', $ap['creator_name'] ?? 'Creator', (int)$ap['creator_id'], $baseUrl);
                    $cAvSvg = crtAvatarSvg($ap['creator_name'] ?? 'Creator', (int)$ap['creator_id']);
                ?>
                <tr data-brd-searchable="<?= htmlspecialchars($ap['creator_name'] . ' ' . ($ap['creator_handle'] ?? '') . ' ' . $ap['campaign_title']) ?>">
                    <td>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <img src="<?= htmlspecialchars($cAv) ?>" data-fallback="<?= htmlspecialchars($cAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="" style="width:36px;height:36px;border-radius:10px;object-fit:cover;">
                            <div>
                                <div style="font-weight:700;color:var(--brd-navy);"><?= htmlspecialchars($ap['creator_name']) ?></div>
                                <div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($ap['creator_handle'] ?? '') ?></div>
                            </div>
                        </div>
                    </td>
                    <td><a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$ap['campaign_id'] ?>" style="font-weight:700;color:var(--brd-navy);text-decoration:none;"><?= htmlspecialchars($ap['campaign_title']) ?></a></td>
                    <td style="font-size:0.78rem;color:var(--brd-muted);white-space:nowrap;"><?= !empty($ap['created_at']) ? date('M d, Y', strtotime($ap['created_at'])) : '—' ?></td>
                    <td style="max-width:240px;">
                        <div style="font-size:0.8rem;font-weight:600;color:var(--brd-text);"><?= htmlspecialchars($meta['deliverables_summary'] ?: ($ap['deliverable_type'] ?? 'Standard Deliverable')) ?></div>
                        <div style="font-size:0.74rem;color:var(--brd-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($meta['pitch'] ?: ($ap['message'] ?? '')) ?></div>
                    </td>
                    <td style="font-family:monospace;font-weight:700;color:var(--brd-navy);"><?= formatINR((float)($ap['budget'] ?? $ap['offered_amount'])) ?></td>
                    <td><span class="brd-badge <?= htmlspecialchars($aCls) ?>"><?= htmlspecialchars(ucwords(strtolower($aSt))) ?></span></td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-app="<?= (int)$ap['id'] ?>" data-brd-base-url="<?= htmlspecialchars($baseUrl) ?>">View Application</button>
                            <button type="button" class="brd-btn-outline brd-btn-sm" data-brd-view-creator="<?= (int)$ap['creator_id'] ?>">Profile</button>
                            <?php if ($aSt === 'PENDING'): ?>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=received" style="display:inline;" data-brd-confirm="Accept this creator application? Collaboration will enter Awaiting Payment so you can fund escrow." data-brd-confirm-title="Accept Application">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="accept_application">
                                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                                <button type="submit" class="brd-btn-success brd-btn-sm">Accept</button>
                            </form>
                            <form method="POST" action="<?= $baseUrl ?>/brand.php?tab=invitations&amp;subtab=received" style="display:inline;" data-brd-confirm="Reject this creator application?" data-brd-confirm-title="Reject Application">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="brand_action" value="reject_application">
                                <input type="hidden" name="offer_id" value="<?= (int)$ap['id'] ?>">
                                <button type="submit" class="brd-btn-danger brd-btn-sm">Reject</button>
                            </form>
                            <?php elseif ($aSt === 'ACCEPTED' && strtoupper((string)($ap['campaign_status'] ?? '')) === 'AWAITING_PAYMENT'): ?>
                            <button type="button" class="brd-btn-deposit brd-btn-sm" data-brd-pay-open="<?= (int)$ap['campaign_id'] ?>">Deposit to Escrow</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'collaborations'):
    $collabs = DemoDataService::getBrandCollaborations($brandId);
    $highlightCampId = (int)($_GET['campaign_id'] ?? 0);
?>
<div class="brd-module-header">
    <div>
        <h1 class="brd-module-title">Active Collaborations</h1>
        <p class="brd-module-sub">Track accepted creator contracts, awaiting escrow deposits, deliverables progress, and deadlines.</p>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span class="ct-header-doodle-badge" aria-hidden="true">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                <path d="M8 13l3.5 3.5a2 2 0 0 0 2.8 0L18 13l2-2-3.5-3.5-3 3-2-2L8 12v1z" fill="#EFF6FF" stroke="#061A38" stroke-width="1.6" stroke-linejoin="round"/>
                <path d="M3 10l4-4 3 3-4 4-3-3zm18 0l-4-4-3 3 4 4 3-3z" stroke="#F2B705" stroke-width="1.6" stroke-linejoin="round"/>
            </svg>
            Brand &times; Creator Sync
        </span>
        <span class="brd-badge approved"><?= count($collabs) ?> Assigned Collaborations</span>
    </div>
</div>

<?php if (empty($collabs)): ?>
<div class="brd-card" style="text-align:center;padding:38px;">
    <h3 style="margin:0 0 6px;color:var(--brd-navy);">No Active Collaborations Yet</h3>
    <p style="margin:0 0 14px;color:var(--brd-muted);font-size:0.85rem;">Accept an application or invite a creator to begin a tracked collaboration.</p>
    <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="brd-btn-gold">Review Applications</a>
</div>
<?php else: ?>
<div class="brd-cards-grid">
    <?php foreach ($collabs as $col):
        $st = strtoupper((string)($col['status'] ?? 'FUNDS_HELD'));
        $isAwaitDep = in_array($st, ['AWAITING_PAYMENT', 'ACCEPTED'], true);
        $stKey = $isAwaitDep ? 'pending' : strtolower(str_replace('_', '-', $st));
        $stLabel = $isAwaitDep ? 'Accepted – Awaiting Deposit' : str_replace('_', ' ', $st);
        $prog = (int)($col['progress_percentage'] ?? 25);
        $crAv = crtAvatarUrl($col['creator_avatar'] ?? '', $col['creator_name'] ?? 'Creator', (int)$col['selected_creator_id'], $baseUrl);
        $crAvSvg = crtAvatarSvg($col['creator_name'] ?? 'Creator', (int)$col['selected_creator_id']);
        $acceptedDateStr = !empty($col['accepted_at']) ? date('M d, Y', strtotime((string)$col['accepted_at'])) : 'Recently';
        $isHl = ($highlightCampId > 0 && (int)$col['id'] === $highlightCampId);
    ?>
    <article class="brd-card" style="display:flex;flex-direction:column;justify-content:space-between;gap:12px;<?= $isHl ? 'border:2px solid var(--brd-gold);box-shadow:0 8px 24px rgba(242,183,5,0.2);' : '' ?>" data-brd-searchable="<?= htmlspecialchars($col['title'] . ' ' . $col['creator_name'] . ' ' . $stLabel) ?>">
        <div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;">
                <span class="brd-badge approved"><?= htmlspecialchars(ucfirst($col['platform'] ?? 'Social')) ?></span>
                <span class="brd-badge <?= htmlspecialchars($stKey) ?>"><?= htmlspecialchars($stLabel) ?></span>
            </div>
            <h3 style="margin:0 0 8px;font-size:1.0rem;font-weight:800;color:var(--brd-navy);"><?= htmlspecialchars($col['title']) ?></h3>
            <div style="display:flex;align-items:center;gap:10px;background:#F4F8FF;border-radius:10px;padding:9px 11px;margin-bottom:10px;">
                <img src="<?= htmlspecialchars($crAv) ?>" data-fallback="<?= htmlspecialchars($crAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="" style="width:36px;height:36px;border-radius:10px;object-fit:cover;">
                <div style="min-width:0;">
                    <div style="font-weight:700;font-size:0.84rem;color:var(--brd-navy);"><?= htmlspecialchars($col['creator_name']) ?></div>
                    <div style="font-size:0.74rem;color:var(--brd-muted);font-family:monospace;"><?= htmlspecialchars($col['creator_handle'] ?? '') ?></div>
                </div>
            </div>
            <div style="font-size:0.79rem;color:#475569;display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:10px;">
                <div>Campaign Amount: <strong style="color:var(--brd-navy);font-family:monospace;"><?= formatINR((float)$col['budget']) ?></strong></div>
                <div>Accepted: <strong><?= htmlspecialchars($acceptedDateStr) ?></strong></div>
                <div>Due: <strong><?= !empty($col['deadline']) ? date('M d, Y', strtotime($col['deadline'])) : '—' ?></strong></div>
                <div>Deliverable: <strong><?= htmlspecialchars($col['deliverable_type'] ?? 'Sponsored Post') ?></strong></div>
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;font-size:0.74rem;font-weight:700;color:var(--brd-muted);margin-bottom:4px;">
                    <span>Collaboration Progress</span>
                    <span style="color:var(--brd-navy);"><?= $prog ?>%</span>
                </div>
                <div class="brd-progress-track"><div class="brd-progress-fill" style="width:<?= $prog ?>%;"></div></div>
            </div>
        </div>
        <div style="display:flex;gap:8px;justify-content:space-between;padding-top:10px;border-top:1px solid var(--brd-border-soft);flex-wrap:wrap;">
            <?php if ($isAwaitDep): ?>
            <button type="button" class="brd-btn-gold brd-btn-sm" style="flex:1;" data-brd-pay-open="<?= (int)$col['id'] ?>">Fund Escrow</button>
            <?php endif; ?>
            <a href="<?= $baseUrl ?>/campaigns/view.php?id=<?= (int)$col['id'] ?>" class="brd-btn-navy brd-btn-sm" style="flex:1;">Open Collaboration View</a>
            <?php if (!empty($col['deliverable_id'])): ?>
            <a href="<?= $baseUrl ?>/brand.php?tab=deliverables" class="brd-btn-outline brd-btn-sm">Deliverable</a>
            <?php endif; ?>
        </div>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; endif; ?>
