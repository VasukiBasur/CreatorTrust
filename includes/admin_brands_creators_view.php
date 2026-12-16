<?php
/**
 * CreatorTrust — Admin Brand Management (?tab=brands) & Creator Management (?tab=creators)
 * Connected live to users, campaigns, campaign_offers, deliverables, verification_logs & disputes.
 */

if ($tab === 'brands'):
    $brStatusFilter = strtoupper(trim((string)($_GET['status_filter'] ?? '')));
    if (!in_array($brStatusFilter, ['ACTIVE', 'SUSPENDED'], true)) {
        $brStatusFilter = '';
    }
    $brReportedOnly = !empty($_GET['reported_only']);
    $brSearch = trim((string)($_GET['brand_search'] ?? ''));

    $allBrandsRaw = DemoDataService::getAdminBrandsDirectory();
    $filteredBrands = DemoDataService::getAdminBrandsDirectory([
        'status' => $brStatusFilter,
        'reported_only' => $brReportedOnly,
        'search' => $brSearch,
    ]);
    $brPage = admPaginate($filteredBrands, 'page', 10);
    $activeBrandsCnt = count(array_filter($allBrandsRaw, fn($b) => strtoupper((string)($b['status'] ?? 'ACTIVE')) === 'ACTIVE'));
    $suspBrandsCnt = count($allBrandsRaw) - $activeBrandsCnt;
    $reportedBrandsCnt = count(array_filter($allBrandsRaw, fn($b) => ((int)($b['open_reports_against'] ?? 0) + (int)($b['flagged_campaigns_count'] ?? 0)) > 0));
?>
    <div class="adm-module-banner">
        <div class="adm-module-banner-left">
            <div class="adm-doodle-badge" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><path d="M8 13h8"/></svg>
            </div>
            <div>
                <h2>Brand Management</h2>
                <p>Inspect registered brand sponsors, review brand campaigns &amp; collaborations, and enforce account governance</p>
            </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <span class="adm-pill navy"><?= count($allBrandsRaw) ?> Total Brands</span>
            <span class="adm-pill green"><?= $activeBrandsCnt ?> Active</span>
            <?php if ($suspBrandsCnt > 0): ?><span class="adm-pill red"><?= $suspBrandsCnt ?> Suspended</span><?php endif; ?>
            <?php if ($reportedBrandsCnt > 0): ?><span class="adm-pill amber"><?= $reportedBrandsCnt ?> Reported / Flagged</span><?php endif; ?>
        </div>
    </div>

    <div class="adm-card">
        <form method="GET" action="" class="adm-filter-bar">
            <input type="hidden" name="tab" value="brands">
            <input type="text" name="brand_search" value="<?= htmlspecialchars($brSearch) ?>" placeholder="Search brands by name, email, @handle, industry..." class="adm-input" style="flex:1;min-width:220px;">
            <select name="status_filter" class="adm-select">
                <option value="">All Statuses</option>
                <option value="ACTIVE" <?= $brStatusFilter === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                <option value="SUSPENDED" <?= $brStatusFilter === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
            </select>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.8rem;font-weight:600;color:var(--adm-text);cursor:pointer;">
                <input type="checkbox" name="reported_only" value="1" <?= $brReportedOnly ? 'checked' : '' ?>>
                <span>Reported / Flagged Only</span>
            </label>
            <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
            <?php if ($brSearch !== '' || $brStatusFilter !== '' || $brReportedOnly): ?>
                <a href="<?= BASE_URL ?>/admin.php?tab=brands" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (empty($brPage['items'])): ?>
            <div class="adm-empty">
                <h3>No Registered Brands Match Filter</h3>
                <p>Adjust your search or status filters to inspect brand accounts.</p>
            </div>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead>
                    <tr>
                        <th>Brand &amp; Email</th>
                        <th>Industry &amp; Joined</th>
                        <th>Campaigns</th>
                        <th>Collaborations</th>
                        <th>Account Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($brPage['items'] as $br):
                        $bId = (int)$br['id'];
                        $bSt = strtoupper((string)($br['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
                        $repCnt = (int)($br['open_reports_against'] ?? 0) + (int)($br['flagged_campaigns_count'] ?? 0);
                    ?>
                    <tr id="adm-brand-row-<?= $bId ?>">
                        <td>
                            <div class="adm-user-cell">
                                <img src="<?= htmlspecialchars(admAvatarUrl($br)) ?>" alt="<?= htmlspecialchars((string)$br['name']) ?>" class="adm-avatar">
                                <div>
                                    <div style="font-weight:700;color:var(--adm-navy);"><?= htmlspecialchars((string)$br['name']) ?></div>
                                    <div style="font-size:0.76rem;color:var(--adm-muted);"><?= htmlspecialchars((string)$br['email']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:600;font-size:0.82rem;"><?= htmlspecialchars((string)($br['industry'] ?: 'Brand Sponsor')) ?></div>
                            <div style="font-size:0.74rem;color:var(--adm-muted);font-family:'JetBrains Mono',monospace;">
                                Joined <?= !empty($br['created_at']) ? date('M d, Y', strtotime((string)$br['created_at'])) : 'Seed' ?>
                            </div>
                        </td>
                        <td>
                            <span class="adm-pill navy"><?= (int)$br['campaigns_count'] ?> campaigns</span>
                        </td>
                        <td>
                            <span class="adm-pill gold"><?= (int)$br['collaborations_count'] ?> collaborations</span>
                        </td>
                        <td>
                            <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-status-wrap="<?= $bId ?>">
                                <span class="adm-pill <?= $bSt === 'SUSPENDED' ? 'red' : 'green' ?>" data-user-status-pill="<?= $bId ?>"><?= $bSt === 'SUSPENDED' ? 'Suspended' : 'Active' ?></span>
                                <?php if ($repCnt > 0): ?>
                                    <span class="adm-pill amber"><?= $repCnt ?> Flagged</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-actions="<?= $bId ?>">
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenUserProfile(<?= $bId ?>)">Profile</button>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenBrandScope(<?= $bId ?>, 'campaigns')">Campaigns</button>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenBrandScope(<?= $bId ?>, 'collaborations')">Collaborations</button>
                                <?php if ($repCnt > 0): ?>
                                    <button type="button" class="adm-btn adm-btn-amber adm-btn-xs" onclick="admOpenBrandScope(<?= $bId ?>, 'reports')">Review Reports</button>
                                <?php endif; ?>
                                <?php if ($bSt === 'SUSPENDED'): ?>
                                    <button type="button" class="adm-btn adm-btn-success adm-btn-xs" onclick="admOpenUserActionModal(<?= $bId ?>, <?= htmlspecialchars(json_encode($br['name'] ?? ''), ENT_QUOTES) ?>, 'ACTIVE', 'SUSPENDED', 'reactivate')">Activate</button>
                                <?php else: ?>
                                    <button type="button" class="adm-btn adm-btn-danger adm-btn-xs" onclick="admOpenUserActionModal(<?= $bId ?>, <?= htmlspecialchars(json_encode($br['name'] ?? ''), ENT_QUOTES) ?>, 'SUSPENDED', 'ACTIVE', 'suspend')">Suspend</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($brPage['totalPages'] > 1): ?>
        <div class="adm-pagination">
            <span>Showing page <?= $brPage['page'] ?> of <?= $brPage['totalPages'] ?> (<?= $brPage['total'] ?> brands)</span>
            <div class="adm-page-btns">
                <?php for ($p = 1; $p <= $brPage['totalPages']; $p++): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=brands&amp;status_filter=<?= urlencode($brStatusFilter) ?>&amp;brand_search=<?= urlencode($brSearch) ?><?= $brReportedOnly ? '&amp;reported_only=1' : '' ?>&amp;page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $brPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'creators'):
    $crStatusFilter = strtoupper(trim((string)($_GET['status_filter'] ?? '')));
    if (!in_array($crStatusFilter, ['ACTIVE', 'SUSPENDED'], true)) {
        $crStatusFilter = '';
    }
    $crPlatFilter = strtolower(trim((string)($_GET['platform_filter'] ?? 'all')));
    $crReportedOnly = !empty($_GET['reported_only']);
    $crSearch = trim((string)($_GET['creator_search'] ?? ''));

    $allCreatorsRaw = DemoDataService::getAdminCreatorsDirectory();
    $filteredCreators = DemoDataService::getAdminCreatorsDirectory([
        'status' => $crStatusFilter,
        'platform' => $crPlatFilter,
        'reported_only' => $crReportedOnly,
        'search' => $crSearch,
    ]);
    $crPage = admPaginate($filteredCreators, 'page', 10);
    $activeCrCnt = count(array_filter($allCreatorsRaw, fn($c) => strtoupper((string)($c['status'] ?? 'ACTIVE')) === 'ACTIVE'));
    $suspCrCnt = count($allCreatorsRaw) - $activeCrCnt;
    $reportedCrCnt = count(array_filter($allCreatorsRaw, fn($c) => (int)($c['open_reports_against'] ?? 0) > 0));
    $fmtFol = static function ($n): string {
        $cnt = (int)$n;
        if ($cnt >= 1000000) return round($cnt / 1000000, 1) . 'M';
        if ($cnt >= 1000) return round($cnt / 1000, 1) . 'K';
        return $cnt > 0 ? (string)$cnt : '—';
    };
?>
    <div class="adm-module-banner">
        <div class="adm-module-banner-left">
            <div class="adm-doodle-badge gold" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>
            </div>
            <div>
                <h2>Creator Management</h2>
                <p>Inspect creator reach, deliverable content verification track record, collaborations, and account moderation</p>
            </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <span class="adm-pill navy"><?= count($allCreatorsRaw) ?> Creators</span>
            <span class="adm-pill green"><?= $activeCrCnt ?> Active</span>
            <?php if ($suspCrCnt > 0): ?><span class="adm-pill red"><?= $suspCrCnt ?> Suspended</span><?php endif; ?>
            <?php if ($reportedCrCnt > 0): ?><span class="adm-pill amber"><?= $reportedCrCnt ?> Reported</span><?php endif; ?>
        </div>
    </div>

    <div class="adm-card">
        <form method="GET" action="" class="adm-filter-bar">
            <input type="hidden" name="tab" value="creators">
            <input type="text" name="creator_search" value="<?= htmlspecialchars($crSearch) ?>" placeholder="Search creators by name, @handle, email, niche..." class="adm-input" style="flex:1;min-width:210px;">
            <select name="platform_filter" class="adm-select">
                <option value="all" <?= $crPlatFilter === 'all' ? 'selected' : '' ?>>All Platforms</option>
                <?php foreach (['youtube', 'instagram', 'tiktok', 'x', 'linkedin', 'facebook'] as $plOpt): ?>
                    <option value="<?= $plOpt ?>" <?= $crPlatFilter === $plOpt ? 'selected' : '' ?>><?= ucfirst($plOpt) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status_filter" class="adm-select">
                <option value="">All Statuses</option>
                <option value="ACTIVE" <?= $crStatusFilter === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                <option value="SUSPENDED" <?= $crStatusFilter === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
            </select>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.8rem;font-weight:600;color:var(--adm-text);cursor:pointer;">
                <input type="checkbox" name="reported_only" value="1" <?= $crReportedOnly ? 'checked' : '' ?>>
                <span>Reported Only</span>
            </label>
            <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
            <?php if ($crSearch !== '' || $crPlatFilter !== 'all' || $crStatusFilter !== '' || $crReportedOnly): ?>
                <a href="<?= BASE_URL ?>/admin.php?tab=creators" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (empty($crPage['items'])): ?>
            <div class="adm-empty">
                <h3>No Registered Creators Match Filter</h3>
                <p>Adjust your search, platform, or status filter to inspect creator records.</p>
            </div>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead>
                    <tr>
                        <th>Creator</th>
                        <th>Platform &amp; Username</th>
                        <th>Followers</th>
                        <th>Content Verification</th>
                        <th>Active Collabs</th>
                        <th>Account Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($crPage['items'] as $cr):
                        $cId = (int)$cr['id'];
                        $cSt = strtoupper((string)($cr['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
                        $verCnt = (int)($cr['verified_deliverables'] ?? 0);
                        $pendCnt = (int)($cr['pending_deliverables'] ?? 0);
                        $failCnt = (int)($cr['failed_deliverables'] ?? 0);
                        $totDeliv = (int)($cr['total_deliverables'] ?? 0);
                        $repCrCnt = (int)($cr['open_reports_against'] ?? 0);
                        if ($totDeliv === 0) {
                            $verLabel = 'No Submissions';
                            $verCls = 'gray';
                        } elseif ($failCnt > 0) {
                            $verLabel = "{$failCnt} Attention Needed";
                            $verCls = 'red';
                        } elseif ($pendCnt > 0) {
                            $verLabel = "{$pendCnt} Pending • {$verCnt} Verified";
                            $verCls = 'amber';
                        } else {
                            $verLabel = "{$verCnt} Verified";
                            $verCls = 'green';
                        }
                    ?>
                    <tr id="adm-creator-row-<?= $cId ?>">
                        <td>
                            <div class="adm-user-cell">
                                <img src="<?= htmlspecialchars(admAvatarUrl($cr)) ?>" alt="<?= htmlspecialchars((string)$cr['name']) ?>" class="adm-avatar">
                                <div>
                                    <div style="font-weight:700;color:var(--adm-navy);"><?= htmlspecialchars((string)$cr['name']) ?></div>
                                    <div style="font-size:0.75rem;color:var(--adm-muted);"><?= htmlspecialchars((string)($cr['niche'] ?: $cr['email'])) ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:600;"><?= ucfirst(htmlspecialchars((string)($cr['platform'] ?? 'Multi'))) ?></div>
                            <div style="font-size:0.76rem;color:var(--adm-muted);font-family:'JetBrains Mono',monospace;"><?= htmlspecialchars((string)($cr['handle'] ?: '—')) ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700;font-family:'JetBrains Mono',monospace;"><?= $fmtFol($cr['followers_count'] ?? 0) ?></div>
                            <div style="font-size:0.72rem;color:var(--adm-muted);"><?= !empty($cr['engagement_rate']) ? number_format((float)$cr['engagement_rate'], 1) . '% ER' : '—' ?></div>
                        </td>
                        <td>
                            <span class="adm-pill <?= $verCls ?>"><?= htmlspecialchars($verLabel) ?></span>
                        </td>
                        <td>
                            <div style="font-weight:700;"><?= (int)$cr['active_collaborations'] ?> active</div>
                            <div style="font-size:0.72rem;color:var(--adm-muted);"><?= (int)$cr['completed_collaborations'] ?> settled</div>
                        </td>
                        <td>
                            <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-status-wrap="<?= $cId ?>">
                                <span class="adm-pill <?= $cSt === 'SUSPENDED' ? 'red' : 'green' ?>" data-user-status-pill="<?= $cId ?>"><?= $cSt === 'SUSPENDED' ? 'Suspended' : 'Active' ?></span>
                                <?php if ($repCrCnt > 0): ?>
                                    <span class="adm-pill amber"><?= $repCrCnt ?> Reported</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-actions="<?= $cId ?>">
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenUserProfile(<?= $cId ?>)">Profile</button>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenCreatorScope(<?= $cId ?>, 'verification')">Verification</button>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenCreatorScope(<?= $cId ?>, 'content')">Content</button>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenCreatorScope(<?= $cId ?>, 'collaborations')">History</button>
                                <?php if ($repCrCnt > 0): ?>
                                    <button type="button" class="adm-btn adm-btn-amber adm-btn-xs" onclick="admOpenCreatorScope(<?= $cId ?>, 'reports')">Review Reports</button>
                                <?php endif; ?>
                                <?php if ($cSt === 'SUSPENDED'): ?>
                                    <button type="button" class="adm-btn adm-btn-success adm-btn-xs" onclick="admOpenUserActionModal(<?= $cId ?>, <?= htmlspecialchars(json_encode($cr['name'] ?? ''), ENT_QUOTES) ?>, 'ACTIVE', 'SUSPENDED', 'reactivate')">Reactivate</button>
                                <?php else: ?>
                                    <button type="button" class="adm-btn adm-btn-danger adm-btn-xs" onclick="admOpenUserActionModal(<?= $cId ?>, <?= htmlspecialchars(json_encode($cr['name'] ?? ''), ENT_QUOTES) ?>, 'SUSPENDED', 'ACTIVE', 'suspend')">Suspend</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($crPage['totalPages'] > 1): ?>
        <div class="adm-pagination">
            <span>Showing page <?= $crPage['page'] ?> of <?= $crPage['totalPages'] ?> (<?= $crPage['total'] ?> creators)</span>
            <div class="adm-page-btns">
                <?php for ($p = 1; $p <= $crPage['totalPages']; $p++): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=creators&amp;platform_filter=<?= urlencode($crPlatFilter) ?>&amp;status_filter=<?= urlencode($crStatusFilter) ?>&amp;creator_search=<?= urlencode($crSearch) ?><?= $crReportedOnly ? '&amp;reported_only=1' : '' ?>&amp;page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $crPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
