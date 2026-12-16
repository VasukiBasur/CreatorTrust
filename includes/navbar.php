<?php
/**
 * CreatorTrust — Sticky Top Header Navbar Component
 */

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$baseUrl = BASE_URL;

$unreadCount = DemoDataService::getUnreadNotificationCount((int)($user['id'] ?? 0));
?>

<?php if ($role === 'creator'):
    $creatorAvatar = crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'Creator', (int)($user['id'] ?? 1), $baseUrl);
    $creatorAvatarSvg = crtAvatarSvg($user['name'] ?? 'Creator', (int)($user['id'] ?? 1));
    $creatorIdNav = (int)($user['id'] ?? 0);
    $crtScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $crtView = strtolower(trim((string)($_GET['view'] ?? '')));
    $crtSection = strtolower(trim((string)($_GET['section'] ?? '')));
    $crtTab = strtolower(trim((string)($_GET['tab'] ?? '')));

    $crtIsOverview = str_ends_with($crtScript, '/dashboard.php') || ($activePage ?? '') === 'overview';
    $crtIsDiscover = (str_ends_with($crtScript, '/campaigns/index.php') && $crtView === 'available') || ($activePage ?? '') === 'discover_campaigns';
    $crtIsApps = (str_ends_with($crtScript, '/campaigns/offers.php') && $crtTab === 'applications') || ($activePage ?? '') === 'applications';
    $crtIsInvites = (str_ends_with($crtScript, '/campaigns/offers.php') && $crtTab !== 'applications') || ($activePage ?? '') === 'invitations';
    $crtIsDelivSubmit = str_ends_with($crtScript, '/verification.php') || ($activePage ?? '') === 'verification';
    $crtIsDelivHist = (str_ends_with($crtScript, '/campaigns/index.php') && $crtSection === 'deliverables') || ($activePage ?? '') === 'deliverables';
    $crtIsEscrow = str_ends_with($crtScript, '/escrow.php') || str_ends_with($crtScript, '/wallet.php') || ($activePage ?? '') === 'escrow' || ($activePage ?? '') === 'wallet';
    $crtIsProfile = str_ends_with($crtScript, '/profile.php') || str_ends_with($crtScript, '/settings.php') || str_ends_with($crtScript, '/bank_accounts.php') || ($activePage ?? '') === 'profile' || ($activePage ?? '') === 'settings' || ($activePage ?? '') === 'bank_accounts';
    $crtIsContracts = str_ends_with($crtScript, '/contracts.php') || ($activePage ?? '') === 'contracts';
    $crtIsCollabs = (str_ends_with($crtScript, '/campaigns/index.php') && $crtView !== 'available' && $crtSection !== 'deliverables' && $crtSection !== 'disputes')
        || str_ends_with($crtScript, '/campaigns/view.php')
        || ($activePage ?? '') === 'collaborations';

    $crtPendingInvites = 0;
    if (Database::isConnected() && $creatorIdNav > 0) {
        $crtPendingInvites = (int)(Database::fetch(
            "SELECT COUNT(*) AS c FROM campaign_offers WHERE creator_id = ? AND offer_type = 'INVITATION' AND status = 'PENDING'",
            [$creatorIdNav]
        )['c'] ?? 0);
    }

    // Mutually exclusive top-level active indicator so two tabs never highlight simultaneously
    $crtActiveNavKey = '';
    if ($crtIsOverview) {
        $crtActiveNavKey = 'overview';
    } elseif ($crtIsDiscover || $crtIsApps) {
        $crtActiveNavKey = 'campaigns';
    } elseif ($crtIsDelivSubmit || $crtIsDelivHist) {
        $crtActiveNavKey = 'deliverables';
    } elseif ($crtIsEscrow) {
        $crtActiveNavKey = 'finance';
    } elseif ($crtIsProfile) {
        $crtActiveNavKey = 'profile';
    } elseif ($crtIsInvites || $crtIsCollabs || $crtIsContracts) {
        $crtActiveNavKey = 'collaborations';
    }

    $crtNavOverviewActive = ($crtActiveNavKey === 'overview');
    $crtNavCampaignsActive = ($crtActiveNavKey === 'campaigns');
    $crtNavCollabsActive = ($crtActiveNavKey === 'collaborations');
    $crtNavDeliverablesActive = ($crtActiveNavKey === 'deliverables');
    $crtNavFinanceActive = ($crtActiveNavKey === 'finance');
    $crtNavProfileActive = ($crtActiveNavKey === 'profile');
?>
<div class="crt-top-shell">
    <header class="crt-topbar">
        <div class="crt-topbar-left">
            <button type="button" class="crt-mobile-toggle" id="crtHorizNavToggle" aria-expanded="false" aria-controls="crtHorizNav" aria-label="Toggle navigation">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="3" y1="12" x2="21" y2="12"></line>
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <line x1="3" y1="18" x2="21" y2="18"></line>
                </svg>
            </button>

            <a href="<?= $baseUrl ?>/dashboard.php" class="crt-brand">
                <div class="crt-brand-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <path d="m9 12 2 2 4-4"/>
                    </svg>
                </div>
                <span class="crt-brand-text">Creator<span>Trust</span></span>
            </a>
            <span class="crt-console-tag">Creator Studio</span>
        </div>

        <div class="crt-topbar-search">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <input type="text" id="dashboardSearchInput" placeholder="Search campaigns, brands, collaborations..." autocomplete="off">
        </div>

        <div class="crt-topbar-right">
            <a href="<?= $baseUrl ?>/wallet.php" class="ct-nav-wallet-btn" id="crtTopWalletBtn" title="Creator Wallet &amp; Bank Withdrawals">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="14" rx="2"/><path d="M16 12h6v4h-6a2 2 0 0 1 0-4z"/><path d="M6 6V4a2 2 0 0 1 2-2h10v4"/></svg>
                <span>Wallet</span>
            </a>
            <?php
            $crtCookieTh = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
            $crtNavTheme = in_array($crtCookieTh, ['light', 'dark'], true) ? $crtCookieTh : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');
            $crtNavCsrf = Auth::csrfToken();
            $crtHeaderNotifs = DemoDataService::getLatestHeaderNotifications($creatorIdNav, 10, true);
            ?>
            <div class="ct-nav-theme-switch" data-ct-theme-picker data-endpoint="<?= $baseUrl ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($crtNavCsrf) ?>" role="group" aria-label="Color theme switcher">
                <button type="button" class="ct-nav-theme-btn <?= $crtNavTheme === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $crtNavTheme === 'light' ? 'true' : 'false' ?>" title="Light Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                </button>
                <button type="button" class="ct-nav-theme-btn <?= $crtNavTheme === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $crtNavTheme === 'dark' ? 'true' : 'false' ?>" title="Dark Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                </button>
            </div>
            <div class="crt-notif-dropdown-wrap" id="crtNotifDropdownWrap">
                <button type="button" class="crt-bell-btn" id="crtNotifBellToggle" aria-expanded="false" aria-haspopup="true" title="Notifications">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                    <?php if ($unreadCount > 0): ?>
                        <span class="crt-bell-count" id="crtHeaderNotifBadge"><?= $unreadCount ?></span>
                    <?php else: ?>
                        <span class="crt-bell-count" id="crtHeaderNotifBadge" style="display:none;">0</span>
                    <?php endif; ?>
                </button>
                <div class="crt-notif-dropdown" id="crtNotifDropdown" hidden data-csrf="<?= htmlspecialchars($crtNavCsrf) ?>" data-endpoint="<?= $baseUrl ?>/notifications.php">
                    <div class="crt-notif-drop-head">
                        <span>Notifications (<span id="crtDropUnreadCount"><?= $unreadCount ?></span>)</span>
                        <button type="button" class="crt-notif-drop-action" id="crtDropMarkAllRead" <?= $unreadCount === 0 ? 'disabled' : '' ?>>Mark All Read</button>
                    </div>
                    <div class="crt-notif-drop-list" id="crtNotifDropList">
                        <?php if (empty($crtHeaderNotifs)): ?>
                        <div class="crt-notif-drop-empty">You're all caught up!</div>
                        <?php else: foreach ($crtHeaderNotifs as $hn):
                            $hUnread = empty($hn['is_read']);
                            $hRawLink = trim((string)($hn['link'] ?? ''));
                            $hLink = ($hRawLink !== '' && $hRawLink !== '#') ? (str_starts_with($hRawLink, 'http') ? $hRawLink : $baseUrl . '/' . ltrim($hRawLink, '/')) : ($baseUrl . '/notifications.php');
                        ?>
                        <div class="crt-notif-drop-item <?= $hUnread ? 'unread' : '' ?>" data-notif-item="<?= (int)$hn['id'] ?>">
                            <a href="<?= htmlspecialchars($hLink) ?>" class="crt-notif-drop-link" data-notif-open="<?= (int)$hn['id'] ?>">
                                <div class="crt-notif-drop-title"><?= htmlspecialchars(crtDisplayTitle((string)($hn['title'] ?? 'Update'))) ?></div>
                                <div class="crt-notif-drop-msg"><?= htmlspecialchars(crtDisplayTitle((string)($hn['message'] ?? ''))) ?></div>
                                <div class="crt-notif-drop-time"><?= !empty($hn['created_at']) ? date('M d, H:i', strtotime($hn['created_at'])) : 'Recent' ?></div>
                            </a>
                            <div class="crt-notif-drop-btns">
                                <?php if ($hUnread): ?>
                                <button type="button" class="crt-notif-mini-btn" data-crt-drop-read="<?= (int)$hn['id'] ?>" title="Mark Read">&check;</button>
                                <?php endif; ?>
                                <button type="button" class="crt-notif-mini-btn" data-crt-drop-dismiss="<?= (int)$hn['id'] ?>" title="Dismiss">&times;</button>
                            </div>
                        </div>
                        <?php endforeach; endif; ?>
                    </div>
                    <a href="<?= $baseUrl ?>/notifications.php" class="crt-notif-drop-foot">View All Notifications &rarr;</a>
                </div>
            </div>

            <div class="crt-profile-dropdown-wrap" id="crtProfileDropdownWrap">
                <button type="button" class="crt-account-menu" id="crtProfileMenuToggle" aria-expanded="false" aria-haspopup="true" title="Account &amp; Settings">
                    <img src="<?= htmlspecialchars($creatorAvatar) ?>" data-fallback="<?= htmlspecialchars($creatorAvatarSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($user['name'] ?? 'Creator') ?>" class="crt-account-avatar">
                    <div class="crt-account-meta">
                        <span class="crt-account-name"><?= htmlspecialchars(explode(' ', $user['name'] ?? 'Creator')[0]) ?></span>
                        <span class="crt-account-role">Creator &#9662;</span>
                    </div>
                </button>
                <div class="crt-profile-dropdown" id="crtProfileDropdown" hidden>
                    <a href="<?= $baseUrl ?>/profile.php" class="crt-dropdown-item">My Profile &amp; Portfolio</a>
                    <a href="<?= $baseUrl ?>/wallet.php" class="crt-dropdown-item">Wallet</a>
                    <a href="<?= $baseUrl ?>/bank_accounts.php" class="crt-dropdown-item">Bank Accounts</a>
                    <a href="<?= $baseUrl ?>/settings.php" class="crt-dropdown-item">Settings</a>
                    <a href="<?= $baseUrl ?>/auth/logout.php" class="crt-dropdown-item danger">Sign Out</a>
                </div>
            </div>
        </div>
    </header>

    <!-- Horizontal Primary Navigation Bar -->
    <nav class="crt-subnav" id="crtHorizNav" aria-label="Creator Primary Navigation">
        <div class="crt-subnav-inner">
            <ul class="crt-nav-list">
                <li class="crt-nav-item-wrap">
                    <a href="<?= $baseUrl ?>/dashboard.php" class="crt-nav-link <?= $crtNavOverviewActive ? 'active' : '' ?>">Overview</a>
                </li>

                <li class="crt-nav-item-wrap crt-has-dropdown" data-crt-nav-dropdown>
                    <button type="button" class="crt-nav-link crt-nav-trigger <?= $crtNavCampaignsActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Campaigns</span>
                        <svg class="crt-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="crt-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="crt-nav-subitem <?= $crtIsDiscover ? 'active' : '' ?>">Discover Campaigns</a>
                        <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=applications" class="crt-nav-subitem <?= $crtIsApps ? 'active' : '' ?>">My Applications</a>
                    </div>
                </li>

                <li class="crt-nav-item-wrap crt-has-dropdown" data-crt-nav-dropdown>
                    <button type="button" class="crt-nav-link crt-nav-trigger <?= $crtNavCollabsActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Collaborations</span>
                        <?php if ($crtPendingInvites > 0): ?><span class="crt-nav-mini-badge"><?= $crtPendingInvites ?></span><?php endif; ?>
                        <svg class="crt-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="crt-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="crt-nav-subitem <?= $crtIsInvites ? 'active' : '' ?>">
                            <span>My Invitations</span>
                            <?php if ($crtPendingInvites > 0): ?><span class="crt-nav-drop-pill"><?= $crtPendingInvites ?></span><?php endif; ?>
                        </a>
                        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="crt-nav-subitem <?= $crtIsCollabs ? 'active' : '' ?>">My Collaborations</a>
                        <a href="<?= $baseUrl ?>/contracts.php" class="crt-nav-subitem <?= $crtIsContracts ? 'active' : '' ?>">My Contracts</a>
                    </div>
                </li>

                <li class="crt-nav-item-wrap crt-has-dropdown" data-crt-nav-dropdown>
                    <button type="button" class="crt-nav-link crt-nav-trigger <?= $crtNavDeliverablesActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Deliverables</span>
                        <svg class="crt-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="crt-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/verification.php" class="crt-nav-subitem <?= $crtIsDelivSubmit ? 'active' : '' ?>">Content &amp; Deliverables</a>
                        <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&amp;section=deliverables#crt-submission-history" class="crt-nav-subitem <?= $crtIsDelivHist ? 'active' : '' ?>">Submission History</a>
                    </div>
                </li>

                <li class="crt-nav-item-wrap crt-has-dropdown" data-crt-nav-dropdown>
                    <button type="button" class="crt-nav-link crt-nav-trigger <?= $crtNavFinanceActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Finance</span>
                        <svg class="crt-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="crt-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/wallet.php" class="crt-nav-subitem <?= ($activePage ?? '') === 'wallet' ? 'active' : '' ?>">Wallet &amp; Bank Payouts</a>
                        <a href="<?= $baseUrl ?>/escrow.php" class="crt-nav-subitem <?= str_ends_with($crtScript, '/escrow.php') ? 'active' : '' ?>">Earnings &amp; Escrow</a>
                        <a href="<?= $baseUrl ?>/escrow.php#crt-withdrawal-section" class="crt-nav-subitem">Withdrawals</a>
                    </div>
                </li>

                <li class="crt-nav-item-wrap">
                    <a href="<?= $baseUrl ?>/profile.php" class="crt-nav-link <?= $crtNavProfileActive ? 'active' : '' ?>">Profile</a>
                </li>
            </ul>
        </div>
    </nav>
</div>
<?php elseif ($role === 'brand'):
    $brandAvatar = crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'Brand', (int)($user['id'] ?? 2), $baseUrl);
    $brandAvatarSvg = crtAvatarSvg($user['name'] ?? 'Brand', (int)($user['id'] ?? 2));
    $brandIdNav = (int)($user['id'] ?? 0);
    $brandTab = strtolower(trim((string)($_GET['tab'] ?? '')));
    if ($brandTab === '') {
        $reqScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (str_ends_with($reqScript, '/campaigns/create.php')) {
            $brandTab = 'create';
        } elseif (str_ends_with($reqScript, '/campaigns/view.php') || str_ends_with($reqScript, '/campaigns/index.php')) {
            $brandTab = 'campaigns';
        } else {
            $brandTab = match ($activePage ?? 'overview') {
                'overview' => 'overview',
                'campaigns' => 'campaigns',
                'campaigns_create' => 'create',
                'creators' => 'creators',
                'offers' => 'applications',
                'escrow' => 'escrow',
                'wallet' => 'wallet',
                'bank_accounts' => 'profile',
                'notifications' => 'notifications',
                'profile' => 'profile',
                default => 'overview',
            };
        }
    }
    $brandPendingApps = 0;
    $brandOpenDisputes = 0;
    if (Database::isConnected() && $brandIdNav > 0) {
        $brandPendingApps = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaign_offers co INNER JOIN campaigns c ON co.campaign_id = c.id WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION' AND co.status = 'PENDING'", [$brandIdNav])['c'] ?? 0);
        $brandOpenDisputes = (int)(Database::fetch("SELECT COUNT(*) AS c FROM disputes d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = ? AND d.status IN ('OPEN','UNDER_REVIEW')", [$brandIdNav])['c'] ?? 0);
    }
    $isOverviewActive = ($brandTab === 'overview');
    $isCampaignsActive = in_array($brandTab, ['campaigns', 'create'], true);
    $isCreatorsActive = in_array($brandTab, ['creators', 'applications', 'invitations'], true);
    $isCollabsActive = ($brandTab === 'collaborations');
    $isVerifActive = ($brandTab === 'deliverables');
    $isFinanceActive = in_array($brandTab, ['escrow', 'disputes', 'wallet'], true);
    $isAnalyticsActive = ($brandTab === 'analytics');
    $isProfileActive = ($brandTab === 'profile');
?>
<div class="brd-top-shell">
    <header class="brd-topbar">
        <div class="brd-topbar-left">
            <button type="button" class="brd-mobile-toggle" id="brdHorizNavToggle" aria-expanded="false" aria-controls="brdHorizNav" aria-label="Toggle Brand Navigation">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="3" y1="12" x2="21" y2="12"></line>
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <line x1="3" y1="18" x2="21" y2="18"></line>
                </svg>
            </button>

            <a href="<?= $baseUrl ?>/brand.php?tab=overview" class="brd-brand">
                <div class="brd-brand-icon">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <path d="m9 12 2 2 4-4"/>
                    </svg>
                </div>
                <span class="brd-brand-text">Creator<span>Trust</span></span>
            </a>
            <span class="brd-console-tag">Brand Portal</span>
        </div>

        <div class="brd-topbar-search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <input type="text" id="brandSearchInput" placeholder="Filter campaigns, creators, transactions..." autocomplete="off">
        </div>

        <div class="brd-topbar-right">
            <a href="<?= $baseUrl ?>/wallet.php" class="ct-nav-wallet-btn" id="brdTopWalletBtn" title="Brand Wallet &amp; Bank Accounts">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="14" rx="2"/><path d="M16 12h6v4h-6a2 2 0 0 1 0-4z"/><path d="M6 6V4a2 2 0 0 1 2-2h10v4"/></svg>
                <span>Wallet</span>
            </a>
            <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-top-cta">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <line x1="12" y1="5" x2="12" y2="19"></line>
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                </svg>
                <span>New Campaign</span>
            </a>

            <?php
            $brdCookieTh = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
            $brdNavTheme = in_array($brdCookieTh, ['light', 'dark'], true) ? $brdCookieTh : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');
            $brdNavCsrf = Auth::csrfToken();
            $brdHeaderNotifs = DemoDataService::getLatestHeaderNotifications($brandIdNav, 6);
            ?>
            <div class="ct-nav-theme-switch" data-ct-theme-picker data-endpoint="<?= $baseUrl ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($brdNavCsrf) ?>" role="group" aria-label="Color theme switcher">
                <button type="button" class="ct-nav-theme-btn <?= $brdNavTheme === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $brdNavTheme === 'light' ? 'true' : 'false' ?>" title="Light Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                </button>
                <button type="button" class="ct-nav-theme-btn <?= $brdNavTheme === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $brdNavTheme === 'dark' ? 'true' : 'false' ?>" title="Dark Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                </button>
            </div>

            <div class="brd-notif-dropdown-wrap" id="brdNotifDropdownWrap">
                <button type="button" class="brd-bell-btn" id="brdNotifBellToggle" aria-expanded="false" aria-haspopup="true" title="Notifications">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                    <?php if ($unreadCount > 0): ?>
                        <span class="brd-bell-count" id="brdHeaderNotifBadge"><?= $unreadCount ?></span>
                    <?php else: ?>
                        <span class="brd-bell-count" id="brdHeaderNotifBadge" style="display:none;">0</span>
                    <?php endif; ?>
                </button>
                <div class="brd-notif-dropdown" id="brdNotifDropdown" hidden data-csrf="<?= htmlspecialchars($brdNavCsrf) ?>" data-endpoint="<?= $baseUrl ?>/brand.php?tab=notifications">
                    <div class="brd-notif-drop-head">
                        <span>Notifications (<span id="brdDropUnreadCount"><?= $unreadCount ?></span>)</span>
                        <button type="button" class="brd-notif-drop-action" id="brdDropMarkAllRead" <?= $unreadCount === 0 ? 'disabled' : '' ?>>Mark All Read</button>
                    </div>
                    <div class="brd-notif-drop-list" id="brdNotifDropList">
                        <?php if (empty($brdHeaderNotifs)): ?>
                        <div class="brd-notif-drop-empty">You're all caught up!</div>
                        <?php else: foreach ($brdHeaderNotifs as $bn):
                            $bUnread = empty($bn['is_read']);
                            $bRawLink = trim((string)($bn['link'] ?? ''));
                            $bLink = ($bRawLink !== '' && $bRawLink !== '#') ? (str_starts_with($bRawLink, 'http') ? $bRawLink : $baseUrl . '/' . ltrim($bRawLink, '/')) : ($baseUrl . '/brand.php?tab=notifications');
                        ?>
                        <div class="brd-notif-drop-item <?= $bUnread ? 'unread' : '' ?>" data-notif-item="<?= (int)$bn['id'] ?>">
                            <a href="<?= htmlspecialchars($bLink) ?>" class="brd-notif-drop-link" data-notif-open="<?= (int)$bn['id'] ?>">
                                <div class="brd-notif-drop-title"><?= htmlspecialchars((string)($bn['title'] ?? 'Update')) ?></div>
                                <div class="brd-notif-drop-msg"><?= htmlspecialchars((string)($bn['message'] ?? '')) ?></div>
                                <div class="brd-notif-drop-time"><?= !empty($bn['created_at']) ? date('M d, H:i', strtotime($bn['created_at'])) : 'Recent' ?></div>
                            </a>
                            <div class="brd-notif-drop-btns">
                                <?php if ($bUnread): ?>
                                <button type="button" class="brd-notif-mini-btn" data-brd-drop-read="<?= (int)$bn['id'] ?>" title="Mark Read">&check;</button>
                                <?php endif; ?>
                                <button type="button" class="brd-notif-mini-btn" data-brd-drop-dismiss="<?= (int)$bn['id'] ?>" title="Dismiss">&times;</button>
                            </div>
                        </div>
                        <?php endforeach; endif; ?>
                    </div>
                    <a href="<?= $baseUrl ?>/brand.php?tab=notifications" class="brd-notif-drop-foot">View All Notifications &rarr;</a>
                </div>
            </div>

            <div class="brd-profile-dropdown-wrap" id="brdProfileDropdownWrap">
                <button type="button" class="brd-account-menu" id="brdProfileMenuToggle" aria-expanded="false" aria-haspopup="true" title="Brand Account">
                    <img src="<?= htmlspecialchars($brandAvatar) ?>" data-fallback="<?= htmlspecialchars($brandAvatarSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($user['name'] ?? 'Brand') ?>" class="brd-account-avatar">
                    <div class="brd-account-meta">
                        <span class="brd-account-name"><?= htmlspecialchars($user['name'] ?? 'Brand Partner') ?></span>
                        <span class="brd-account-role">Brand Sponsor &#9662;</span>
                    </div>
                </button>
                <div class="brd-profile-dropdown" id="brdProfileDropdown" hidden>
                    <a href="<?= $baseUrl ?>/brand.php?tab=profile" class="brd-dropdown-item">Brand Profile &amp; Settings</a>
                    <a href="<?= $baseUrl ?>/wallet.php" class="brd-dropdown-item">Wallet</a>
                    <a href="<?= $baseUrl ?>/bank_accounts.php" class="brd-dropdown-item">Bank Accounts</a>
                    <a href="<?= $baseUrl ?>/brand.php?tab=escrow" class="brd-dropdown-item">Escrow &amp; Payments</a>
                    <a href="<?= $baseUrl ?>/brand.php?tab=analytics" class="brd-dropdown-item">Analytics &amp; Reports</a>
                    <a href="<?= $baseUrl ?>/auth/logout.php" class="brd-dropdown-item danger">Sign Out</a>
                </div>
            </div>
        </div>
    </header>

    <!-- Horizontal Primary Navigation Bar -->
    <nav class="brd-subnav" id="brdHorizNav" aria-label="Brand Primary Navigation">
        <div class="brd-subnav-inner">
            <ul class="brd-nav-list">
                <li class="brd-nav-item-wrap">
                    <a href="<?= $baseUrl ?>/brand.php?tab=overview" class="brd-nav-link <?= $isOverviewActive ? 'active' : '' ?>">Overview</a>
                </li>

                <li class="brd-nav-item-wrap brd-has-dropdown" data-brd-nav-dropdown>
                    <button type="button" class="brd-nav-link brd-nav-trigger <?= $isCampaignsActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Campaigns</span>
                        <svg class="brd-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="brd-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="brd-nav-subitem <?= $brandTab === 'campaigns' ? 'active' : '' ?>">My Campaigns</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=create" class="brd-nav-subitem <?= $brandTab === 'create' ? 'active' : '' ?>">Create Campaign</a>
                    </div>
                </li>

                <li class="brd-nav-item-wrap brd-has-dropdown" data-brd-nav-dropdown>
                    <button type="button" class="brd-nav-link brd-nav-trigger <?= $isCreatorsActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Creators</span>
                        <?php if ($brandPendingApps > 0): ?><span class="brd-nav-mini-badge"><?= $brandPendingApps ?></span><?php endif; ?>
                        <svg class="brd-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="brd-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/brand.php?tab=creators" class="brd-nav-subitem <?= $brandTab === 'creators' ? 'active' : '' ?>">Discover Creators</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="brd-nav-subitem <?= $brandTab === 'applications' ? 'active' : '' ?>">
                            <span>Applications</span>
                            <?php if ($brandPendingApps > 0): ?><span class="brd-nav-drop-pill"><?= $brandPendingApps ?></span><?php endif; ?>
                        </a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=invitations" class="brd-nav-subitem <?= $brandTab === 'invitations' ? 'active' : '' ?>">My Invitations</a>
                    </div>
                </li>

                <li class="brd-nav-item-wrap brd-has-dropdown" data-brd-nav-dropdown>
                    <button type="button" class="brd-nav-link brd-nav-trigger <?= $isCollabsActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Collaborations</span>
                        <svg class="brd-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="brd-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/brand.php?tab=collaborations" class="brd-nav-subitem <?= $brandTab === 'collaborations' ? 'active' : '' ?>">Active Collaborations</a>
                    </div>
                </li>

                <li class="brd-nav-item-wrap brd-has-dropdown" data-brd-nav-dropdown>
                    <button type="button" class="brd-nav-link brd-nav-trigger <?= $isVerifActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Verification</span>
                        <svg class="brd-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="brd-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables" class="brd-nav-subitem <?= $brandTab === 'deliverables' ? 'active' : '' ?>">Deliverables &amp; Verification</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-link-verification" class="brd-nav-subitem">Link Verification</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-snapshots" class="brd-nav-subitem">Content Snapshots</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-retention" class="brd-nav-subitem">Retention Checks</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=deliverables#brd-section-history" class="brd-nav-subitem">Verification History</a>
                    </div>
                </li>

                <li class="brd-nav-item-wrap brd-has-dropdown" data-brd-nav-dropdown>
                    <button type="button" class="brd-nav-link brd-nav-trigger <?= $isFinanceActive ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Finance</span>
                        <?php if ($brandOpenDisputes > 0): ?><span class="brd-nav-mini-badge"><?= $brandOpenDisputes ?></span><?php endif; ?>
                        <svg class="brd-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="brd-nav-dropdown" hidden>
                        <a href="<?= $baseUrl ?>/wallet.php" class="brd-nav-subitem <?= $brandTab === 'wallet' ? 'active' : '' ?>">Wallet &amp; Add Money</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=escrow" class="brd-nav-subitem <?= $brandTab === 'escrow' ? 'active' : '' ?>">Escrow &amp; Payments</a>
                        <a href="<?= $baseUrl ?>/brand.php?tab=disputes" class="brd-nav-subitem <?= $brandTab === 'disputes' ? 'active' : '' ?>">
                            <span>Disputes</span>
                            <?php if ($brandOpenDisputes > 0): ?><span class="brd-nav-drop-pill"><?= $brandOpenDisputes ?></span><?php endif; ?>
                        </a>
                    </div>
                </li>

                <li class="brd-nav-item-wrap">
                    <a href="<?= $baseUrl ?>/brand.php?tab=analytics" class="brd-nav-link <?= $isAnalyticsActive ? 'active' : '' ?>">Analytics &amp; Reports</a>
                </li>

                <li class="brd-nav-item-wrap">
                    <a href="<?= $baseUrl ?>/brand.php?tab=profile" class="brd-nav-link <?= $isProfileActive ? 'active' : '' ?>">Brand Profile &amp; Settings</a>
                </li>
            </ul>
        </div>
    </nav>
</div>
<?php else: ?>
<header class="top-navbar">
    <!-- Left: Mobile Menu & Editorial Greeting -->
    <div class="nav-left">
        <button class="mobile-menu-toggle" id="mobileMenuToggle" aria-label="Toggle navigation">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>

        <div class="page-title-box">
            <h1>Welcome back, <?= htmlspecialchars(explode(' ', $user['name'] ?? 'Partner')[0]) ?></h1>
            <p>Sponsorship Escrow & Content Verification Overview</p>
        </div>
    </div>

    <!-- Center: Global Quick Search -->
    <div class="nav-center">
        <div class="search-bar">
            <svg class="search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <input type="text" id="dashboardSearchInput" placeholder="Search campaigns, contracts, creators..." autocomplete="off">
        </div>
    </div>

    <!-- Right: User Role Badge, Notifications, Contextual Button -->
    <div class="nav-right">
        <!-- Active User Role Badge -->
        <div class="role-badge-pill" style="padding: 6px 14px;">
            <span class="role-indicator <?= htmlspecialchars($role) ?>"></span>
            <span style="font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-main);">
                <?= strtoupper(htmlspecialchars($role)) ?>
            </span>
        </div>

        <!-- Notification Bell -->
        <a href="<?= $baseUrl ?>/notifications.php" class="notification-bell-btn" title="View Notifications">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <?php if ($unreadCount > 0): ?>
                <span class="bell-unread-dot"></span>
            <?php endif; ?>
        </a>

        <!-- Contextual Primary Action Button -->
        <?php if ($role === 'brand'): ?>
            <a href="<?= $baseUrl ?>/campaigns/create.php" class="action-btn-primary">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                    <line x1="12" y1="5" x2="12" y2="19"></line>
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                </svg>
                <span>New Campaign</span>
            </a>
        <?php elseif ($role === 'creator'): ?>
            <a href="<?= $baseUrl ?>/verification.php" class="action-btn-primary">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                <span>Verify Content</span>
            </a>
        <?php endif; ?>
    </div>
</header>
<?php endif; ?>
