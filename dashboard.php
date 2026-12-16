<?php
/**
 * CreatorTrust — Main Dashboard
 * Editorial & Fintech Aesthetic Dashboard for Brands, Creators, and Admins
 */

$pageTitle = 'Overview & Escrow Analytics — CreatorTrust';
$activePage = 'overview';
$wdRedirectPath = '/dashboard.php#crt-withdrawal-section';

require_once __DIR__ . '/includes/creator_withdrawal_handler.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$userId = (int)($user['id'] ?? 0);

// Fetch live data tailored to user role
$metrics = DemoDataService::getEscrowMetrics($userId, $role);
$campaigns = DemoDataService::getCampaigns();
$activities = DemoDataService::getRecentActivity();
$verificationLogs = DemoDataService::getVerificationLogs();
$offers = DemoDataService::getOffers($userId, $role);
$disputes = ($role === 'admin') ? DemoDataService::getDisputes() : [];

// Filter campaigns based on user role
if ($role === 'creator') {
    $myCollaborations = array_values(array_filter($campaigns, fn($c) => (int)($c['selected_creator_id'] ?? 0) === $userId));
    $displayCampaigns = $myCollaborations;
    $availableOpportunities = array_values(array_filter($campaigns, fn($c) => ($c['status'] ?? '') === 'APPROVED' && (empty($c['selected_creator_id']) || (int)$c['selected_creator_id'] === 0)));
    $pendingInvitations = array_values(array_filter($offers, fn($o) => $o['status'] === 'PENDING' && $o['offer_type'] === 'INVITATION'));
    $needingContent = array_values(array_filter($myCollaborations, fn($c) => in_array($c['status'], ['FUNDS_HELD', 'ACCEPTED']) && empty($c['content_url'])));
} elseif ($role === 'brand') {
    $myCampaigns = array_values(array_filter($campaigns, fn($c) => (int)($c['brand_id'] ?? 0) === $userId));
    $displayCampaigns = $myCampaigns;
    $pendingOffersList = array_values(array_filter($offers, fn($o) => $o['status'] === 'PENDING' && (int)$o['brand_id'] === $userId));
    $readyForReleaseList = array_values(array_filter($myCampaigns, fn($c) => $c['status'] === 'READY_FOR_RELEASE'));
} else {
    $displayCampaigns = $campaigns;
    $pendingCampList = array_values(array_filter($campaigns, fn($c) => ($c['status'] ?? '') === 'PENDING_APPROVAL'));
    $openDispList = array_values(array_filter($disputes, fn($d) => in_array($d['status'] ?? '', ['OPEN', 'UNDER_REVIEW'])));
}
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <?php if ($role === 'creator'):
            require_once __DIR__ . '/includes/creator_overview.php';
        ?>
    </main>
    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <?php return; endif; ?>
        <?php if ($role === 'brand'):
            require_once __DIR__ . '/includes/brand_overview.php';
        ?>
    </main>
    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <?php return; endif; ?>
        <!-- Educational Prototype Banner -->
        <div class="prototype-notice-banner" style="padding: 10px 16px; margin-bottom: 20px;">
            <div class="notice-content" style="align-items: center;">
                <div class="notice-icon" style="width: 30px; height: 30px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                </div>
                <div class="notice-text">
                    <h4 style="font-size: 0.86rem; margin-bottom: 2px;">Simulated Escrow & Retention Engine Active</h4>
                    <p style="font-size: 0.78rem;">Double-entry simulated ledger tracking all deposit, release, and retention verification events.</p>
                </div>
            </div>
            <span class="notice-badge" style="font-size: 0.7rem; padding: 2px 8px;">Demo Mode</span>
        </div>

        <?php
        $displayName = $user['name'] ?? $user['full_name'] ?? 'CreatorTrust Member';
        $userHandle = $user['handle'] ?? '@' . strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $displayName));
        $userBio = $user['bio'] ?? ($role === 'brand' ? 'Verified Brand Sponsor & Campaign Creator' : ($role === 'creator' ? 'Content Creator & Collaborator' : 'Platform Administrator'));
        $userAvatar = !empty($user['avatar_url']) ? $user['avatar_url'] : 'https://ui-avatars.com/api/?name=' . urlencode($displayName) . '&background=E8D2B5&color=590907';
        ?>
        <!-- Modern Dashboard Profile Header -->
        <div class="dashboard-profile-hero" style="margin-bottom: 22px;">
            <div class="dashboard-profile-content">
                <div class="profile-avatar-wrap">
                    <img src="<?= htmlspecialchars($userAvatar) ?>" alt="<?= htmlspecialchars($displayName) ?>" class="profile-hero-avatar" onerror="this.src='https://ui-avatars.com/api/?name=<?= urlencode($displayName) ?>&background=E8D2B5&color=590907';">
                    <span class="profile-verified-dot" title="Identity Verified">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                    </span>
                </div>
                <div class="profile-hero-meta">
                    <div class="profile-role-pill">
                        <span class="role-indicator-dot"></span>
                        <span><?= strtoupper(htmlspecialchars($role)) ?> PERSPECTIVE</span>
                    </div>
                    <h1 class="profile-hero-name" style="font-size: 1.6rem;"><?= htmlspecialchars($displayName) ?></h1>
                    <div class="profile-handle"><?= htmlspecialchars($userHandle) ?></div>
                    <p class="profile-bio-snippet" style="font-size: 0.82rem; margin-top: 4px;"><?= htmlspecialchars($userBio) ?></p>
                </div>
            </div>

            <div class="dashboard-wallet-card">
                <div class="wallet-card-header">
                    <span style="font-size: 0.74rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-secondary);">Simulated Wallet Balance</span>
                    <span class="wallet-status-tag">Demo Ledger</span>
                </div>
                <div class="wallet-amount-value"><?= formatINR($user['simulated_balance'] ?? 0) ?></div>
                <div class="wallet-meta-sub">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" style="color: var(--status-success);"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                    <span>Simulated Double-Entry Reserve</span>
                </div>
                <div class="wallet-action-row">
                    <a href="<?= BASE_URL ?>/escrow.php" class="btn-card-details" style="flex: 1; justify-content: center; font-size: 0.78rem; padding: 7px 12px;">
                        Escrow Ledger &rarr;
                    </a>
                    <?php if ($role === 'brand'): ?>
                    <a href="<?= BASE_URL ?>/campaigns/create.php" class="action-btn-primary" style="font-size: 0.78rem; padding: 7px 14px;">
                        + New Campaign
                    </a>
                    <?php elseif ($role === 'creator'): ?>
                    <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="action-btn-primary" style="font-size: 0.78rem; padding: 7px 14px;">
                        Find Campaigns
                    </a>
                    <?php else: ?>
                    <a href="<?= BASE_URL ?>/admin.php" class="action-btn-primary" style="font-size: 0.78rem; padding: 7px 14px;">
                        Admin Hub
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Action-Oriented Pending Actions Container -->
        <div class="action-alert-container">
            <?php if ($role === 'brand'): ?>
                <?php if (!empty($pendingOffersList)): ?>
                <div class="action-alert-card warning">
                    <div>
                        <strong><?= count($pendingOffersList) ?> Creator Application(s) Awaiting Review</strong>
                        <div class="action-alert-sub">
                            Review creator proposals, pitch notes, and accept creators to lock simulated escrow.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/offers.php" class="action-alert-btn btn-warning">
                        Review Proposals &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (!empty($readyForReleaseList)): ?>
                <div class="action-alert-card success">
                    <div>
                        <strong><?= count($readyForReleaseList) ?> Campaign Deliverable(s) Ready for Escrow Release</strong>
                        <div class="action-alert-sub">
                            24-hour content verification checks have passed. You can now authorize the simulated payout.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $readyForReleaseList[0]['id'] ?>" class="action-alert-btn btn-success">
                        Release Escrow &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (empty($pendingOffersList) && empty($readyForReleaseList)): ?>
                <div class="action-alert-card info">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="color: var(--status-success); font-weight: 700;">&check;</span>
                        <span>All brand campaigns and creator proposals are currently up to date.</span>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/create.php" class="action-alert-btn btn-burgundy" style="font-size: 0.75rem;">
                        + New Campaign
                    </a>
                </div>
                <?php endif; ?>

            <?php elseif ($role === 'creator'): ?>
                <?php if (!empty($pendingInvitations)): ?>
                <div class="action-alert-card warning">
                    <div>
                        <strong><?= count($pendingInvitations) ?> Direct Brand Invitation(s) Received</strong>
                        <div class="action-alert-sub">
                            A brand sponsor invited you directly to collaborate. Review the fee and accept or decline.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/offers.php" class="action-alert-btn btn-warning">
                        View Invitations &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (!empty($needingContent)): ?>
                <div class="action-alert-card info" style="border-left: 4px solid var(--color-burgundy);">
                    <div>
                        <strong>Escrow Locked! Submit Live Content URL</strong>
                        <div style="font-size: 0.76rem; color: var(--text-secondary); margin-top: 2px;">
                            Campaign '<?= htmlspecialchars($needingContent[0]['title']) ?>' is funded. Submit your published URL to initiate automated retention verification.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $needingContent[0]['id'] ?>" class="action-alert-btn btn-burgundy">
                        Submit URL &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (empty($pendingInvitations) && empty($needingContent)): ?>
                <div class="action-alert-card info">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="color: var(--status-success); font-weight: 700;">&check;</span>
                        <span>No pending deliverables or open invitations. Check out available sponsorships below!</span>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="action-alert-btn btn-burgundy" style="font-size: 0.75rem;">
                        Explore Campaigns &rarr;
                    </a>
                </div>
                <?php endif; ?>

            <?php else: // Admin ?>
                <?php if (!empty($pendingCampList)): ?>
                <div class="action-alert-card warning">
                    <div>
                        <strong><?= count($pendingCampList) ?> Campaign(s) Awaiting Admin Review</strong>
                        <div class="action-alert-sub">
                            Evaluate brand sponsorship budget, deliverables, and compliance before approving.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="action-alert-btn btn-warning">
                        Review Queue &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (!empty($openDispList)): ?>
                <div class="action-alert-card error">
                    <div>
                        <strong><?= count($openDispList) ?> Active Dispute Case(s) Requiring Mediation</strong>
                        <div class="action-alert-sub">
                            Parties have submitted dispute statements. Review evidence and render a binding escrow ruling.
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=disputes" class="action-alert-btn btn-burgundy">
                        Open Dispute Console &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (empty($pendingCampList) && empty($openDispList)): ?>
                <div class="action-alert-card info">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="color: var(--status-success); font-weight: 700;">&check;</span>
                        <span>Platform operations nominal. No pending approvals or active disputes.</span>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php" class="action-alert-btn btn-burgundy" style="font-size: 0.75rem;">
                        Admin Console &rarr;
                    </a>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- KPI Metrics Grid -->
        <div class="kpi-grid">
            <!-- 1. Total Budget / Wallet -->
            <div class="kpi-card highlight-burgundy">
                <div class="kpi-header">
                    <span class="kpi-title"><?= $role === 'creator' ? 'Simulated Wallet' : ($role === 'brand' ? 'Campaign Budget' : 'Platform Volume') ?></span>
                    <div class="kpi-icon-wrap" style="font-family: var(--font-serif); font-size: 1.15rem; font-weight: 700;">₹</div>
                </div>
                <div class="kpi-value cream-val"><?= formatINR($role === 'creator' ? ($user['simulated_balance'] ?? 0) : $metrics['total_budget']) ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag"><?= $role === 'creator' ? 'Settled' : 'Committed' ?></span>
                    <?= $role === 'creator' ? 'Available balance' : 'In active pipeline' ?>
                </div>
            </div>

            <!-- 2. Currently Held in Escrow -->
            <div class="kpi-card highlight-cream">
                <div class="kpi-header">
                    <span class="kpi-title">Held in Escrow</span>
                    <div class="kpi-icon-wrap" style="background-color: var(--color-cream); color: var(--color-burgundy); font-family: var(--font-serif); font-size: 1.15rem; font-weight: 700;">₹</div>
                </div>
                <div class="kpi-value" style="color: var(--color-burgundy);"><?= formatINR($metrics['currently_held']) ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag" style="background: var(--color-cream); color: var(--color-burgundy);">Locked</span>
                    Retention verification reserve
                </div>
            </div>

            <!-- 3. Eligible for Release -->
            <div class="kpi-card highlight-success">
                <div class="kpi-header">
                    <span class="kpi-title">Ready for Release</span>
                    <div class="kpi-icon-wrap" style="background-color: var(--status-success-bg); color: var(--status-success);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                            <polyline points="22 4 12 14.01 9 11.01"></polyline>
                        </svg>
                    </div>
                </div>
                <div class="kpi-value success-val"><?= formatINR($metrics['eligible_for_release']) ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag" style="background: var(--status-success-bg); color: var(--status-success);">Verified</span>
                    24h probes passed
                </div>
            </div>

            <!-- 4. Active Campaigns -->
            <div class="kpi-card highlight-sage">
                <div class="kpi-header">
                    <span class="kpi-title"><?= $role === 'creator' ? 'Active Deals' : 'Active Campaigns' ?></span>
                    <div class="kpi-icon-wrap" style="background-color: var(--color-sage-light); color: var(--text-main);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                        </svg>
                    </div>
                </div>
                <div class="kpi-value"><?= $metrics['active_campaigns'] ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag">In Pipeline</span>
                    Underway contracts
                </div>
            </div>

            <!-- 5. Completed Campaigns -->
            <div class="kpi-card highlight-sage">
                <div class="kpi-header">
                    <span class="kpi-title">Completed Deals</span>
                    <div class="kpi-icon-wrap" style="background-color: var(--color-sage-light); color: var(--text-main);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M20 6L9 17l-5-5"></path>
                        </svg>
                    </div>
                </div>
                <div class="kpi-value"><?= $metrics['completed_campaigns'] ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag">Settled</span>
                    Escrow released
                </div>
            </div>

            <!-- 6. In Verification -->
            <div class="kpi-card highlight-warning">
                <div class="kpi-header">
                    <span class="kpi-title">In Verification</span>
                    <div class="kpi-icon-wrap" style="background-color: var(--status-warning-bg); color: var(--status-warning);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </div>
                </div>
                <div class="kpi-value warning-val"><?= $metrics['pending_verifications'] ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag" style="background: var(--status-warning-bg); color: var(--status-warning);">Scheduled</span>
                    Probes running on cycle
                </div>
            </div>
        </div>

        <!-- Analytics Charts Grid -->
        <div class="analytics-grid">
            <!-- Sponsorship Escrow Activity -->
            <div class="card-panel">
                <div class="panel-header">
                    <div>
                        <h2>Sponsorship Escrow Activity</h2>
                        <p>Simulated funds deposited, held, and settled to creators (past 6 months)</p>
                    </div>
                    <div class="filter-pills">
                        <button class="filter-pill-btn active">6M</button>
                        <button class="filter-pill-btn">30D</button>
                        <button class="filter-pill-btn">7D</button>
                    </div>
                </div>
                <div class="chart-container">
                    <canvas id="sponsorshipActivityChart"></canvas>
                </div>
            </div>

            <!-- Campaign Status Distribution -->
            <div class="card-panel">
                <div class="panel-header">
                    <div>
                        <h2>Lifecycle Distribution</h2>
                        <p>Current campaign state breakdown</p>
                    </div>
                </div>
                <div class="chart-container">
                    <canvas id="campaignStatusChart"></canvas>
                </div>
            </div>
        </div>

        <!-- Featured Campaigns Section -->
        <div class="section-header-row">
            <div>
                <h2><?= $role === 'creator' ? 'My Active Collaborations' : ($role === 'brand' ? 'My Active Campaigns' : 'Platform Active Sponsorships') ?></h2>
                <p style="font-size: 0.82rem; color: var(--text-secondary); margin-top: 2px;">
                    Track live deliverables, verification progress, and escrow release status
                </p>
            </div>
            <a href="<?= BASE_URL ?>/campaigns/index.php" class="section-link">
                View All Campaigns
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
            </a>
        </div>

        <?php 
        $campaignVisuals = [
            1 => 'https://images.unsplash.com/photo-1593697821252-0c9137d9fc45?auto=format&fit=crop&w=600&q=80',
            2 => 'https://images.unsplash.com/photo-1512496015851-a90fb38ba796?auto=format&fit=crop&w=600&q=80',
            3 => 'https://images.unsplash.com/photo-1574717024653-61fd2cf4d44d?auto=format&fit=crop&w=600&q=80',
            4 => 'https://images.unsplash.com/photo-1516257984-b1b4d707412e?auto=format&fit=crop&w=600&q=80',
            5 => 'https://images.unsplash.com/photo-1544717305-2782549b5136?auto=format&fit=crop&w=600&q=80'
        ];
        ?>

        <!-- Campaigns Grid -->
        <?php if (empty($displayCampaigns)): ?>
            <div class="empty-state-modern" style="margin-bottom: 32px;">
                <div style="width: 44px; height: 44px; margin: 0 auto 10px; border-radius: var(--radius-full); background: var(--color-cream-light); color: var(--color-burgundy); display: flex; align-items: center; justify-content: center; font-size: 1.3rem;">
                    &#9733;
                </div>
                <h3><?= $role === 'creator' ? 'No Active Collaborations Yet' : 'No Campaigns Created Yet' ?></h3>
                <p><?= $role === 'creator' ? 'Explore open approved brand campaigns and apply with your custom pitch.' : 'Launch your first campaign with automated escrow protection to collaborate with verified creators.' ?></p>
                <?php if ($role === 'brand'): ?>
                    <a href="<?= BASE_URL ?>/campaigns/create.php" class="action-btn-primary">+ Create New Campaign</a>
                <?php else: ?>
                    <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="action-btn-primary">Browse Available Campaigns &rarr;</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="campaigns-grid" style="margin-bottom: 32px;">
                <?php foreach (array_slice($displayCampaigns, 0, 3) as $camp): 
                    $statusClass = strtolower(str_replace('_', '-', $camp['status']));
                    $platformClass = strtolower($camp['platform']);
                    $campImg = $campaignVisuals[$camp['id']] ?? $campaignVisuals[1];
                ?>
                <div class="campaign-card">
                    <div class="campaign-card-thumb-wrap">
                        <img src="<?= htmlspecialchars($campImg) ?>" alt="<?= htmlspecialchars($camp['title']) ?>" class="campaign-card-thumb" loading="lazy">
                        <div class="campaign-thumb-overlay">
                            <span class="platform-pill <?= $platformClass ?>">
                                <?= htmlspecialchars(ucfirst($camp['platform'])) ?>
                            </span>
                            <span class="status-pill <?= $statusClass ?>">
                                <?= htmlspecialchars(str_replace('_', ' ', $camp['status'])) ?>
                            </span>
                        </div>
                    </div>

                    <div class="campaign-card-body">
                        <div>
                            <h3 class="campaign-card-title"><?= htmlspecialchars($camp['title']) ?></h3>

                            <div class="campaign-party-row">
                                <img src="<?= htmlspecialchars($camp['brand_avatar']) ?>" alt="Brand" class="party-avatar">
                                <div class="party-names">
                                    <strong><?= htmlspecialchars($camp['brand_name']) ?></strong>
                                    <?php if ($camp['creator_name'] !== 'Unassigned'): ?>
                                        &rarr; <?= htmlspecialchars($camp['creator_name']) ?>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted);">&bull; Open invitation</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <p style="font-size: 0.82rem; color: var(--text-secondary); margin-bottom: 14px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; line-height: 1.5;">
                                <?= htmlspecialchars($camp['description']) ?>
                            </p>

                            <div class="campaign-budget-row">
                                <div>
                                    <div class="budget-amount"><?= formatINR($camp['budget']) ?></div>
                                    <div class="budget-escrow-tag">Simulated Escrow</div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-size: 0.72rem; color: var(--text-muted);">Retention Period</div>
                                    <div style="font-size: 0.82rem; color: var(--text-main); font-weight: 600;"><?= $camp['retention_hours'] ?> Hours</div>
                                </div>
                            </div>

                            <div class="verification-progress-wrap">
                                <div class="progress-labels">
                                    <span>Verification Window</span>
                                    <span><strong><?= $camp['verified_checks'] ?></strong> of <?= $camp['total_checks'] ?> checks</span>
                                </div>
                                <div class="progress-track">
                                    <div class="progress-fill <?= $camp['progress_percentage'] === 100 ? 'complete' : '' ?>" style="width: <?= $camp['progress_percentage'] ?>%;"></div>
                                </div>
                            </div>
                        </div>

                        <div style="display: flex; gap: 8px; margin-top: 10px;">
                            <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $camp['id'] ?>" class="action-btn-primary" style="flex: 1; justify-content: center; font-size: 0.82rem;">
                                View Contract & Escrow
                            </a>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Open Opportunities Section for Creators -->
        <?php if ($role === 'creator' && !empty($availableOpportunities)): ?>
        <div class="section-header-row" style="margin-top: 10px;">
            <div>
                <h2>Open Sponsorship Opportunities</h2>
                <p style="font-size: 0.82rem; color: var(--text-secondary); margin-top: 2px;">
                    Verified brand campaigns ready for creator applications
                </p>
            </div>
            <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="section-link">
                View All Opportunities &rarr;
            </a>
        </div>
        <div class="campaigns-grid" style="margin-bottom: 32px;">
            <?php foreach (array_slice($availableOpportunities, 0, 2) as $ac): 
                $acImg = $campaignVisuals[$ac['id']] ?? $campaignVisuals[1];
            ?>
            <div class="campaign-card">
                <div class="campaign-card-thumb-wrap">
                    <img src="<?= htmlspecialchars($acImg) ?>" alt="<?= htmlspecialchars($ac['title']) ?>" class="campaign-card-thumb" loading="lazy">
                    <div class="campaign-thumb-overlay">
                        <span class="platform-pill <?= strtolower($ac['platform']) ?>">
                            <?= htmlspecialchars(ucfirst($ac['platform'])) ?>
                        </span>
                        <span class="status-pill ready-for-release">Open For Pitches</span>
                    </div>
                </div>
                <div class="campaign-card-body">
                    <h3 class="campaign-card-title"><?= htmlspecialchars($ac['title']) ?></h3>
                    <div class="campaign-party-row">
                        <img src="<?= htmlspecialchars($ac['brand_avatar']) ?>" alt="Brand" class="party-avatar">
                        <div class="party-names">
                            <strong><?= htmlspecialchars($ac['brand_name']) ?></strong> &bull; <?= htmlspecialchars($ac['category'] ?? 'General') ?>
                        </div>
                    </div>
                    <div class="campaign-budget-row" style="margin: 12px 0;">
                        <div>
                            <div class="budget-amount"><?= formatINR($ac['budget']) ?></div>
                            <div class="budget-escrow-tag">Guaranteed Escrow</div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 0.72rem; color: var(--text-muted);">Retention Period</div>
                            <div style="font-size: 0.82rem; color: var(--text-main); font-weight: 600;"><?= $ac['retention_hours'] ?> Hours</div>
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $ac['id'] ?>" class="action-btn-primary" style="width: 100%; justify-content: center; font-size: 0.82rem;">
                        View Details & Apply &rarr;
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Recent Activity Feed -->
        <div class="card-panel">
            <div class="panel-header">
                <div>
                    <h2>Recent Escrow & Verification Trail</h2>
                    <p>Live audit trail of deposits, cURL retention checks, and release settlements</p>
                </div>
                <a href="<?= BASE_URL ?>/verification.php" class="section-link">Live Probe Logs &rarr;</a>
            </div>

            <div class="data-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Action / Event</th>
                            <th>Contract & Details</th>
                            <th>Status Badge</th>
                            <th>Recorded At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($activities, 0, 5) as $act): ?>
                        <tr>
                            <td style="font-weight: 600;">
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <div class="role-indicator brand"></div>
                                    <?= htmlspecialchars($act['title']) ?>
                                </div>
                            </td>
                            <td style="color: var(--text-secondary); font-size: 0.82rem;">
                                <?= htmlspecialchars($act['meta']) ?>
                            </td>
                            <td>
                                <span class="status-pill <?= strtolower(str_replace(' ', '-', $act['status_badge'])) ?>">
                                    <?= htmlspecialchars($act['status_badge']) ?>
                                </span>
                            </td>
                            <td style="color: var(--text-muted); font-size: 0.78rem; font-family: var(--font-mono);">
                                <?= htmlspecialchars($act['time']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
