<?php
/**
 * CreatorTrust — Left Navigation Sidebar Component
 * Renders role-specific menus for Brand, Creator, and Admin experiences.
 */

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$currentActive = $activePage ?? 'overview';
$baseUrl = BASE_URL;

$unreadNotifs = DemoDataService::getUnreadNotificationCount((int)($user['id'] ?? 0));
$pendingOffers = count(array_filter(DemoDataService::getOffers($user['id'] ?? 0, $role), fn($o) => $o['status'] === 'PENDING'));
$openDisputesCount = 0;
if ($role === 'admin') {
    $openDisputesCount = count(array_filter(DemoDataService::getDisputes(), fn($d) => in_array($d['status'] ?? '', ['OPEN', 'UNDER_REVIEW'])));
}

// Brand & Creator Portals use the full-width horizontal top navigation bar (no left sidebar).
if (in_array($role, ['brand', 'creator'], true)) {
    return;
}
?>

<aside class="sidebar" id="appSidebar">
    <!-- Brand Header -->
    <div class="sidebar-header">
        <a href="<?= $baseUrl ?>/dashboard.php" class="brand-logo">
            <div class="brand-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    <path d="m9 12 2 2 4-4"/>
                </svg>
            </div>
            <div class="brand-name">
                Creator<span>Trust</span>
            </div>
        </a>
        <button type="button" class="sidebar-toggle-btn" id="sidebarCloseBtn" aria-label="Close Sidebar" style="display: none; background: none; border: none; cursor: pointer; color: var(--text-secondary);">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
        </button>
    </div>

    <!-- Navigation List: Role-Based Customization -->
    <nav class="sidebar-nav">
        <!-- BRAND MENU (13 Complete Modules) -->
        <?php if ($role === 'brand'):
            $brandTab = $_GET['tab'] ?? '';
            if ($brandTab === '') {
                $brandTab = match ($currentActive) {
                    'overview' => 'overview',
                    'campaigns' => 'campaigns',
                    'campaigns_create' => 'create',
                    'creators' => 'creators',
                    'offers' => (($_GET['tab'] ?? '') === 'invitations' ? 'invitations' : 'applications'),
                    'escrow' => 'escrow',
                    'notifications' => 'notifications',
                    'profile' => 'profile',
                    default => 'overview',
                };
            }
            $brandIdNav = (int)($user['id'] ?? 0);
            $brandPendingApps = 0;
            $brandPendingDelivs = 0;
            $brandOpenDisputes = 0;
            if (Database::isConnected() && $brandIdNav > 0) {
                $brandPendingApps = (int)(Database::fetch("SELECT COUNT(*) AS c FROM campaign_offers co INNER JOIN campaigns c ON co.campaign_id = c.id WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION' AND co.status = 'PENDING'", [$brandIdNav])['c'] ?? 0);
                $brandPendingDelivs = (int)(Database::fetch("SELECT COUNT(*) AS c FROM deliverables d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = ? AND d.status = 'VERIFIED' AND d.brand_review_status = 'PENDING'", [$brandIdNav])['c'] ?? 0);
                $brandOpenDisputes = (int)(Database::fetch("SELECT COUNT(*) AS c FROM disputes d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = ? AND d.status IN ('OPEN','UNDER_REVIEW')", [$brandIdNav])['c'] ?? 0);
            }
        ?>
            <div class="nav-section-label">Brand Workspace</div>

            <a href="<?= $baseUrl ?>/dashboard.php" class="nav-item <?= $brandTab === 'overview' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                </div>
                <span>Overview</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=campaigns" class="nav-item <?= $brandTab === 'campaigns' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
                </div>
                <span>My Campaigns</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=create" class="nav-item <?= $brandTab === 'create' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                </div>
                <span>Create Campaign</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=creators" class="nav-item <?= $brandTab === 'creators' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
                <span>Discover Creators</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=applications" class="nav-item <?= $brandTab === 'applications' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                </div>
                <span>Applications</span>
                <?php if ($brandPendingApps > 0): ?><span class="nav-badge"><?= $brandPendingApps ?></span><?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=invitations" class="nav-item <?= $brandTab === 'invitations' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                </div>
                <span>Invitations</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=collaborations" class="nav-item <?= $brandTab === 'collaborations' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg>
                </div>
                <span>Active Collaborations</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=deliverables" class="nav-item <?= $brandTab === 'deliverables' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                </div>
                <span>Deliverables &amp; Verification</span>
                <?php if ($brandPendingDelivs > 0): ?><span class="nav-badge"><?= $brandPendingDelivs ?></span><?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=escrow" class="nav-item <?= $brandTab === 'escrow' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                </div>
                <span>Escrow &amp; Payments</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=disputes" class="nav-item <?= $brandTab === 'disputes' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                </div>
                <span>Disputes</span>
                <?php if ($brandOpenDisputes > 0): ?><span class="nav-badge"><?= $brandOpenDisputes ?></span><?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=analytics" class="nav-item <?= $brandTab === 'analytics' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                </div>
                <span>Analytics &amp; Reports</span>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=notifications" class="nav-item <?= $brandTab === 'notifications' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                </div>
                <span>Notifications</span>
                <?php if ($unreadNotifs > 0): ?><span class="nav-badge" id="brdSidebarNotifBadge"><?= $unreadNotifs ?></span><?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/brand.php?tab=profile" class="nav-item <?= $brandTab === 'profile' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                </div>
                <span>Brand Profile &amp; Settings</span>
            </a>

        <!-- CREATOR MENU (12 Ordered Navigation Items) -->
        <?php elseif ($role === 'creator'):
            $viewParam = $_GET['view'] ?? '';
            $tabParam = $_GET['tab'] ?? '';
            $secParam = $_GET['section'] ?? '';
            $pendingInvitationsBadge = count(array_filter(
                DemoDataService::getOffers($user['id'] ?? 0, 'creator'),
                fn($o) => ($o['status'] ?? '') === 'PENDING' && ($o['offer_type'] ?? '') === 'INVITATION'
            ));
        ?>
            <div class="nav-section-label">Creator Workspace</div>

            <a href="<?= $baseUrl ?>/dashboard.php" class="nav-item <?= $currentActive === 'overview' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7"></rect>
                        <rect x="14" y="3" width="7" height="7"></rect>
                        <rect x="14" y="14" width="7" height="7"></rect>
                        <rect x="3" y="14" width="7" height="7"></rect>
                    </svg>
                </div>
                <span>Overview</span>
            </a>

            <a href="<?= $baseUrl ?>/campaigns/index.php?view=available" class="nav-item <?= ($currentActive === 'campaigns' && ($viewParam === 'available' || ($viewParam === '' && $secParam === ''))) ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8"></circle>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                    </svg>
                </div>
                <span>Discover Campaigns</span>
            </a>

            <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=applications" class="nav-item <?= ($currentActive === 'offers' && $tabParam === 'applications') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                    </svg>
                </div>
                <span>My Applications</span>
            </a>

            <a href="<?= $baseUrl ?>/campaigns/offers.php?tab=invitations" class="nav-item <?= ($currentActive === 'offers' && ($tabParam === 'invitations' || $tabParam === '')) ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                        <polyline points="22,6 12,13 2,6"></polyline>
                    </svg>
                </div>
                <span>Brand Invitations</span>
                <?php if ($pendingInvitationsBadge > 0): ?>
                    <span class="nav-badge alert"><?= $pendingInvitationsBadge ?></span>
                <?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/campaigns/index.php?view=my" class="nav-item <?= ($currentActive === 'campaigns' && $viewParam === 'my' && $secParam === '') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polygon points="12 2 2 7 12 12 22 7 12 2"></polygon>
                        <polyline points="2 17 12 22 22 17"></polyline>
                        <polyline points="2 12 12 17 22 12"></polyline>
                    </svg>
                </div>
                <span>My Collaborations</span>
            </a>

            <a href="<?= $baseUrl ?>/contracts.php" class="nav-item <?= $currentActive === 'contracts' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                        <line x1="8" y1="13" x2="16" y2="13"></line>
                        <line x1="8" y1="17" x2="13" y2="17"></line>
                    </svg>
                </div>
                <span>My Contracts</span>
            </a>

            <a href="<?= $baseUrl ?>/campaigns/index.php?view=my&section=deliverables" class="nav-item <?= ($currentActive === 'campaigns' && $secParam === 'deliverables') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="17 8 12 3 7 8"></polyline>
                        <line x1="12" y1="3" x2="12" y2="15"></line>
                    </svg>
                </div>
                <span>Content &amp; Deliverables</span>
            </a>

            <a href="<?= $baseUrl ?>/escrow.php" class="nav-item <?= $currentActive === 'escrow' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                        <line x1="12" y1="8" x2="12" y2="16"></line>
                        <line x1="8" y1="12" x2="16" y2="12"></line>
                    </svg>
                </div>
                <span>Earnings &amp; Escrow</span>
            </a>

            <a href="<?= $baseUrl ?>/profile.php" class="nav-item <?= $currentActive === 'profile' ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                        <circle cx="12" cy="7" r="4"></circle>
                    </svg>
                </div>
                <span>My Profile &amp; Portfolio</span>
            </a>

        <!-- ADMIN MENU -->
        <?php else: 
            $adminTab = $_GET['tab'] ?? 'overview';
        ?>
            <div class="nav-section-label">Platform Governance</div>

            <a href="<?= $baseUrl ?>/admin.php?tab=overview" class="nav-item <?= ($currentActive === 'admin' && ($adminTab === 'overview' || empty($_GET['tab']))) ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7"></rect>
                        <rect x="14" y="3" width="7" height="7"></rect>
                        <rect x="14" y="14" width="7" height="7"></rect>
                        <rect x="3" y="14" width="7" height="7"></rect>
                    </svg>
                </div>
                <span>Overview</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=users" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'users') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                    </svg>
                </div>
                <span>Users & Roles</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=campaigns" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'campaigns') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polygon points="12 2 2 7 12 12 22 7 12 2"></polygon>
                        <polyline points="2 17 12 22 22 17"></polyline>
                        <polyline points="2 12 12 17 22 12"></polyline>
                    </svg>
                </div>
                <span>Campaign Governance</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=offers" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'offers') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                        <polyline points="22,6 12,13 2,6"></polyline>
                    </svg>
                </div>
                <span>Applications & Invitations</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=disputes" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'disputes') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="8" x2="12" y2="12"></line>
                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                    </svg>
                </div>
                <span>Dispute Management</span>
                <?php if ($openDisputesCount > 0): ?>
                    <span class="nav-badge alert"><?= $openDisputesCount ?></span>
                <?php endif; ?>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=escrow" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'escrow') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                        <line x1="12" y1="8" x2="12" y2="16"></line>
                        <line x1="8" y1="12" x2="16" y2="12"></line>
                    </svg>
                </div>
                <span>Escrow Monitoring</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=verification" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'verification') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                </div>
                <span>Verification Logs</span>
            </a>

            <a href="<?= $baseUrl ?>/admin.php?tab=reports" class="nav-item <?= ($currentActive === 'admin' && $adminTab === 'reports') ? 'active' : '' ?>">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="18" y1="20" x2="18" y2="10"></line>
                        <line x1="12" y1="20" x2="12" y2="4"></line>
                        <line x1="6" y1="20" x2="6" y2="14"></line>
                    </svg>
                </div>
                <span>Audit Trail</span>
            </a>
        <?php endif; ?>

        <?php if ($role === 'creator'): ?>
        <!-- Creator Sidebar Spacer & Studio Protection Callout -->
        <div class="crt-sidebar-bottom-group">
            <div class="crt-sidebar-trust-box">
                <div class="crt-trust-dot-row">
                    <span class="crt-trust-dot"></span>
                    <span>Escrow Ledger Active</span>
                </div>
                <p>Payouts protected via 24h automated retention verification.</p>
            </div>
            <a href="<?= $baseUrl ?>/auth/logout.php" class="nav-item crt-signout-link">
                <div class="nav-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                        <polyline points="16 17 21 12 16 7"></polyline>
                        <line x1="21" y1="12" x2="9" y2="12"></line>
                    </svg>
                </div>
                <span>Sign Out</span>
            </a>
        </div>
        <?php elseif ($role === 'brand'): ?>
        <div class="brd-sidebar-bottom">
            <a href="<?= $baseUrl ?>/auth/logout.php" class="nav-item" style="margin-top: 8px; color: #B91C1C;">
                <div class="nav-icon">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                        <polyline points="16 17 21 12 16 7"></polyline>
                        <line x1="21" y1="12" x2="9" y2="12"></line>
                    </svg>
                </div>
                <span>Sign Out</span>
            </a>
        </div>
        <?php else: ?>
        <!-- SHARED BOTTOM SECTION (Admin) -->
        <div class="nav-section-label">Account & System</div>

        <a href="<?= $baseUrl ?>/notifications.php" class="nav-item <?= $currentActive === 'notifications' ? 'active' : '' ?>">
            <div class="nav-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
            </div>
            <span>Notifications</span>
            <?php if ($unreadNotifs > 0): ?>
                <span class="nav-badge"><?= $unreadNotifs ?></span>
            <?php endif; ?>
        </a>

        <a href="<?= $baseUrl ?>/profile.php" class="nav-item <?= $currentActive === 'profile' ? 'active' : '' ?>">
            <div class="nav-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
            </div>
            <span>Profile</span>
        </a>

        <a href="<?= $baseUrl ?>/settings.php" class="nav-item <?= $currentActive === 'settings' ? 'active' : '' ?>">
            <div class="nav-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                </svg>
            </div>
            <span>Settings</span>
        </a>
        <?php endif; ?>

        <?php if ($role !== 'creator' && $role !== 'brand'): ?>
        <!-- Sign Out -->
        <a href="<?= $baseUrl ?>/auth/logout.php" class="nav-item" style="margin-top: 12px; margin-bottom: 8px; color: var(--status-error);">
            <div class="nav-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                    <polyline points="16 17 21 12 16 7"></polyline>
                    <line x1="21" y1="12" x2="9" y2="12"></line>
                </svg>
            </div>
            <span>Sign Out</span>
        </a>
        <?php endif; ?>
    </nav>

    <!-- User Profile Chip at Bottom -->
    <div class="sidebar-footer">
        <?php if ($role === 'brand'): ?>
        <div class="brd-sidebar-wallet">
            <div class="brd-sidebar-wallet-lbl">Simulated Balance</div>
            <div class="brd-sidebar-wallet-val"><?= formatINR((float)($user['simulated_balance'] ?? 0)) ?></div>
        </div>
        <?php endif; ?>
        <a href="<?= $baseUrl ?>/<?= $role === 'brand' ? 'brand.php?tab=profile' : 'profile.php' ?>" class="user-profile-chip">
            <img src="<?= htmlspecialchars(crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'CreatorTrust User', (int)($user['id'] ?? 1), $baseUrl)) ?>" data-fallback="<?= htmlspecialchars(crtAvatarSvg($user['name'] ?? 'CreatorTrust User', (int)($user['id'] ?? 1))) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="User Avatar" class="user-avatar">
            <div class="user-info">
                <div class="user-name"><?= htmlspecialchars($user['name'] ?? 'CreatorTrust User') ?></div>
                <div class="user-role-badge"><?= strtoupper(htmlspecialchars($role)) ?></div>
            </div>
        </a>
    </div>
</aside>
