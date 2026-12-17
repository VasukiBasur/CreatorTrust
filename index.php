<?php
/**
 * CreatorTrust — Public Homepage
 * Sponsorship Campaigns, Content Verification & Simulated Escrow Protection
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

$isLoggedIn = Auth::check();
$currentUser = Auth::user();
$userRole = $currentUser['role'] ?? '';
$dashboardUrl = ($userRole === 'admin') ? BASE_URL . '/admin.php' : BASE_URL . '/dashboard.php';

// Real active/approved/settled campaign showcase from MySQL (no fake stats or private data)
$allCampaigns = DemoDataService::getCampaigns();
$showcaseCampaigns = array_values(array_filter($allCampaigns, function ($c) {
    $status = $c['status'] ?? '';
    $title = $c['title'] ?? '';
    $allowedStatuses = ['APPROVED', 'OFFERED', 'FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'];
    return in_array($status, $allowedStatuses, true)
        && stripos($title, 'Test Campaign') === false;
}));
$showcaseCampaigns = array_slice($showcaseCampaigns, 0, 3);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CreatorTrust — Sponsorships Built on Trust</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23061A38'/%3E%3Cpath d='M16 5l9 3.5V16c0 5.6-3.8 9.9-9 11.4C10.8 25.9 7 21.6 7 16V8.5L16 5z' fill='none' stroke='%23F2B705' stroke-width='2.2'/%3E%3Cpath d='M12 16l2.8 2.8 5.2-5.4' fill='none' stroke='%23FFFFFF' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <meta name="description" content="CreatorTrust brings brands and creators together through transparent campaigns, content verification and escrow-based payment protection.">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/landing.css">
</head>
<body class="landing-body">

<!-- 1. NAVBAR -->
<header class="ct-navbar">
    <div class="ct-nav-inner">
        <a href="<?= BASE_URL ?>/index.php" class="ct-logo" aria-label="CreatorTrust Home">
            <div class="ct-logo-mark">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    <path d="m9 12 2 2 4-4"/>
                </svg>
            </div>
            <div class="ct-logo-text">Creator<span>Trust</span></div>
        </a>

        <nav class="ct-nav-links" aria-label="Main Navigation">
            <a href="#home">Home</a>
            <a href="#how-it-works">How It Works</a>
            <a href="#for-brands">For Brands</a>
            <a href="#for-creators">For Creators</a>
            <a href="#about">About</a>
        </nav>

        <div class="ct-nav-actions">
            <?php if ($isLoggedIn): ?>
                <a href="<?= $dashboardUrl ?>" class="ct-btn ct-btn-gold">Dashboard &rarr;</a>
                <a href="<?= BASE_URL ?>/auth/logout.php" class="ct-nav-login">Logout</a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/auth/login.php" class="ct-nav-login">Login</a>
                <a href="<?= BASE_URL ?>/auth/register.php" class="ct-btn ct-btn-gold">Get Started</a>
            <?php endif; ?>
        </div>

        <button id="landingMobileToggle" class="ct-mobile-toggle" aria-label="Toggle Navigation Menu">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>
    </div>

    <div id="landingMobileDrawer" class="ct-mobile-drawer">
        <div class="ct-mobile-drawer-links">
            <a href="#home">Home</a>
            <a href="#how-it-works">How It Works</a>
            <a href="#for-brands">For Brands</a>
            <a href="#for-creators">For Creators</a>
            <a href="#about">About</a>
        </div>
        <div class="ct-mobile-drawer-actions">
            <?php if ($isLoggedIn): ?>
                <a href="<?= $dashboardUrl ?>" class="ct-btn ct-btn-gold" style="flex: 1;">Dashboard &rarr;</a>
                <a href="<?= BASE_URL ?>/auth/logout.php" class="ct-btn ct-btn-outline" style="flex: 1;">Logout</a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/auth/login.php" class="ct-btn ct-btn-outline" style="flex: 1;">Login</a>
                <a href="<?= BASE_URL ?>/auth/register.php" class="ct-btn ct-btn-gold" style="flex: 1;">Get Started</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<main id="home">
    <!-- 2. HERO SECTION -->
    <section class="ct-hero">
        <div class="ct-container ct-hero-grid">
            <div>
                <div class="ct-hero-kicker">SPONSORSHIP ESCROW &amp; CONTENT VERIFICATION</div>

                <h1 class="ct-hero-title">
                    Sponsorships Built on <span>Trust.</span>
                </h1>

                <p class="ct-hero-desc">
                    CreatorTrust brings brands and creators together through transparent campaigns, content verification and escrow-based payment protection.
                </p>

                <div class="ct-hero-ctas">
                    <a href="<?= $isLoggedIn ? BASE_URL . '/campaigns/index.php' : '#campaigns' ?>" class="ct-btn ct-btn-gold ct-btn-lg">
                        Explore Campaigns &rarr;
                    </a>
                    <a href="<?= $isLoggedIn ? $dashboardUrl : BASE_URL . '/auth/register.php' ?>" class="ct-btn ct-btn-outline ct-btn-lg">
                        <?= $isLoggedIn ? 'Go to Dashboard' : 'Join CreatorTrust' ?>
                    </a>
                </div>
            </div>

            <div class="ct-hero-media">
                <div class="ct-media-frame">
                    <img src="<?= BASE_URL ?>/assets/images/hero-collab.jpg"
                         alt="Brand representative and content creator collaborating on a sponsored product video in studio"
                         class="ct-hero-img"
                         loading="eager">
                </div>

                <!-- Floating Badge 1: Escrow Protection -->
                <div class="ct-hero-overlay-badge ct-badge-top-left">
                    <div class="ct-badge-icon">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                    </div>
                    <span class="ct-badge-text">ESCROW STATUS &mdash; FUNDS PROTECTED</span>
                </div>

                <!-- Floating Badge 2: URL Content Verification -->
                <div class="ct-hero-overlay-badge ct-badge-bottom-right">
                    <div class="ct-badge-icon verified">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </div>
                    <span class="ct-badge-text">CONTENT CHECK &mdash; URL VERIFIED</span>
                </div>
            </div>
        </div>
    </section>

    <!-- 3. TRUST / PLATFORM HIGHLIGHTS SECTION -->
    <section id="about" class="ct-section ct-section-alt">
        <div class="ct-container">
            <div class="ct-section-header reveal-on-scroll">
                <span class="ct-eyebrow">Why CreatorTrust</span>
                <h2 class="ct-section-title">Designed for Safer Collaborations</h2>
                <p class="ct-section-sub">
                    Every sponsorship workflow is structured around clear deliverables, verifiable links, and protected simulated escrow milestones.
                </p>
            </div>

            <div class="ct-highlights-grid">
                <div class="ct-highlight-item reveal-on-scroll">
                    <div class="ct-highlight-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                            <polyline points="14 2 14 8 20 8"></polyline>
                            <line x1="16" y1="13" x2="8" y2="13"></line>
                            <line x1="16" y1="17" x2="8" y2="17"></line>
                        </svg>
                    </div>
                    <h3>Transparent Campaign Agreements</h3>
                    <p>Campaign briefs, budgets, deliverable formats, and deadlines remain visible to both parties before production starts.</p>
                </div>

                <div class="ct-highlight-item reveal-on-scroll">
                    <div class="ct-highlight-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                            <polyline points="22 4 12 14.01 9 11.01"></polyline>
                        </svg>
                    </div>
                    <h3>Content Verification</h3>
                    <p>Submitted deliverable URLs are validated against approved social domains and checked for public accessibility.</p>
                </div>

                <div class="ct-highlight-item reveal-on-scroll">
                    <div class="ct-highlight-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                    </div>
                    <h3>Simulated Escrow Protection</h3>
                    <p>Budgets are tracked in a simulated double-entry ledger from initial hold through verified release or refund.</p>
                </div>

                <div class="ct-highlight-item reveal-on-scroll">
                    <div class="ct-highlight-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                            <line x1="12" y1="8" x2="12" y2="12"></line>
                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                        </svg>
                    </div>
                    <h3>Dispute Resolution</h3>
                    <p>Formal dispute filings allow brands, creators, and platform administrators to review evidence and settle fairly.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- 4. PROFESSIONAL PLATFORM SECTION (Alternating Image-Text Layout) -->
    <!-- SECTION A -->
    <section class="ct-split-section">
        <div class="ct-container ct-split-grid">
            <div class="ct-split-content reveal-on-scroll">
                <span class="ct-eyebrow">Structured Partnerships</span>
                <h2>Collaborations, Without the Uncertainty</h2>
                <p>
                    CreatorTrust aligns brand expectations and creator deliverables inside one shared workspace. Every campaign defines clear platform requirements, submission deadlines, and agreed payout amounts upfront.
                </p>
                <ul class="ct-split-bullets">
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Review applications and direct invitations with clear terms</span>
                    </li>
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Track campaign status from approval to final settlement</span>
                    </li>
                </ul>
                <a href="<?= $isLoggedIn ? BASE_URL . '/campaigns/index.php' : '#campaigns' ?>" class="ct-btn ct-btn-gold">
                    Explore Campaigns &rarr;
                </a>
            </div>

            <div class="ct-split-media reveal-on-scroll">
                <div class="ct-split-photo-wrap">
                    <img src="<?= BASE_URL ?>/assets/images/section-collab.jpg"
                         alt="Brand marketing manager and content creator discussing campaign brief and deliverables"
                         class="ct-split-photo"
                         loading="lazy">
                </div>
            </div>
        </div>
    </section>

    <!-- SECTION B -->
    <section class="ct-split-section is-alt">
        <div class="ct-container ct-split-grid reverse">
            <div class="ct-split-content reveal-on-scroll">
                <span class="ct-eyebrow">Deliverable Accountability</span>
                <h2>Content Verification That Builds Confidence</h2>
                <p>
                    Once a creator publishes sponsored content, they submit the public HTTPS deliverable URL inside CreatorTrust. Our verification module validates approved social hosts and records scheduled accessibility checks across the retention window.
                </p>
                <ul class="ct-split-bullets">
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>HTTPS-only URL validation with SSRF host allowlist protection</span>
                    </li>
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Timestamped verification logs visible to brands and admins</span>
                    </li>
                </ul>
                <a href="#how-it-works" class="ct-btn ct-btn-outline">
                    Learn How It Works &rarr;
                </a>
            </div>

            <div class="ct-split-media reveal-on-scroll">
                <div class="ct-split-photo-wrap">
                    <img src="<?= BASE_URL ?>/assets/images/section-verify.jpg"
                         alt="Creator reviewing and editing sponsored video content on laptop"
                         class="ct-split-photo"
                         loading="lazy">
                </div>
                <div class="ct-verify-callout">
                    <div class="ct-verify-callout-left">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--gold)" stroke-width="2.2">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                            <polyline points="22 4 12 14.01 9 11.01"></polyline>
                        </svg>
                        <span>URL Accessibility &amp; Deliverable Check Logs</span>
                    </div>
                    <span class="ct-verify-callout-tag">HTTPS VERIFIED</span>
                </div>
            </div>
        </div>
    </section>

    <!-- SECTION C -->
    <section class="ct-split-section">
        <div class="ct-container ct-split-grid">
            <div class="ct-split-content reveal-on-scroll">
                <span class="ct-eyebrow">Simulated Escrow Ledger</span>
                <h2>Sponsorship Payments With Transparency</h2>
                <p>
                    CreatorTrust tracks every campaign budget through a simulated escrow ledger in MySQL. When a collaboration begins, funds transition to a held state and release to the creator's simulated wallet balance only after verification completes.
                </p>
                <ul class="ct-split-bullets">
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Clear ledger states: HELD, RELEASED, or REFUNDED</span>
                    </li>
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Full transaction reference history and audit trail</span>
                    </li>
                </ul>
                <p class="ct-disclaimer-note">
                    Note: CreatorTrust operates a simulated escrow ledger for sponsorship workflow modeling and does not process live banking or real fiat transfers.
                </p>
            </div>

            <div class="ct-split-media reveal-on-scroll">
                <div class="ct-split-photo-wrap">
                    <img src="<?= BASE_URL ?>/assets/images/section-escrow.jpg"
                         alt="Brand and creator reviewing sponsorship contract and payment milestones"
                         class="ct-split-photo"
                         loading="lazy">
                </div>
            </div>
        </div>
    </section>

    <!-- SECTION D -->
    <section class="ct-split-section is-alt">
        <div class="ct-container ct-split-grid reverse">
            <div class="ct-split-content reveal-on-scroll">
                <span class="ct-eyebrow">Admin Mediation</span>
                <h2>A Fair Process When Things Go Wrong</h2>
                <p>
                    If a deliverable does not match campaign guidelines or a payout disagreement occurs, either party can open a formal dispute. Platform administrators inspect submitted URLs, contract terms, and escrow history before issuing a documented resolution.
                </p>
                <ul class="ct-split-bullets">
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Structured case review with submitted links and claim evidence</span>
                    </li>
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Admin rulings update escrow release or brand refund in MySQL</span>
                    </li>
                </ul>
            </div>

            <div class="ct-split-media reveal-on-scroll">
                <div class="ct-split-photo-wrap">
                    <img src="<?= BASE_URL ?>/assets/images/section-dispute.jpg"
                         alt="Administrator mediating campaign documentation and evidence review meeting"
                         class="ct-split-photo"
                         loading="lazy">
                </div>
            </div>
        </div>
    </section>

    <!-- 5. HOW CREATORTRUST WORKS (5 Connected Steps) -->
    <section id="how-it-works" class="ct-section">
        <div class="ct-container">
            <div class="ct-section-header reveal-on-scroll">
                <span class="ct-eyebrow">Step-by-Step Workflow</span>
                <h2 class="ct-section-title">How CreatorTrust Works</h2>
                <p class="ct-section-sub">
                    A five-stage operational flow connecting brands, creators, and administrators from launch to settlement.
                </p>
            </div>

            <div class="ct-workflow-grid">
                <div class="ct-workflow-step reveal-on-scroll">
                    <div class="ct-step-badge">01</div>
                    <h3>Brands Create Campaigns</h3>
                    <p>Define deliverable format, platform, budget, and timeline for review.</p>
                </div>

                <div class="ct-workflow-step reveal-on-scroll">
                    <div class="ct-step-badge">02</div>
                    <h3>Creators Apply</h3>
                    <p>Browse approved campaigns or respond to direct brand invitations.</p>
                </div>

                <div class="ct-workflow-step reveal-on-scroll">
                    <div class="ct-step-badge">03</div>
                    <h3>Collaboration &amp; Content Submission</h3>
                    <p>Creator produces the deliverable and submits the live public URL.</p>
                </div>

                <div class="ct-workflow-step reveal-on-scroll">
                    <div class="ct-step-badge">04</div>
                    <h3>Content Verification</h3>
                    <p>URL checks confirm link validity and retention across scheduled checks.</p>
                </div>

                <div class="ct-workflow-step reveal-on-scroll">
                    <div class="ct-step-badge">05</div>
                    <h3>Escrow Release or Dispute Resolution</h3>
                    <p>Simulated funds release on success or enter admin mediation if disputed.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- LIVE CAMPAIGNS PREVIEW (Real DB Campaigns) -->
    <section id="campaigns" class="ct-section ct-section-alt">
        <div class="ct-container">
            <div class="ct-section-header reveal-on-scroll">
                <span class="ct-eyebrow">Campaign Directory</span>
                <h2 class="ct-section-title">Active Campaigns on CreatorTrust</h2>
                <p class="ct-section-sub">
                    Explore real sponsorship campaigns currently tracked inside the platform database.
                </p>
            </div>

            <?php if (!empty($showcaseCampaigns)): ?>
                <div class="ct-campaigns-grid">
                    <?php foreach ($showcaseCampaigns as $camp):
                        $cStatus = $camp['status'] ?? 'APPROVED';
                        $isHighlighted = in_array($cStatus, ['APPROVED', 'SETTLED', 'READY_FOR_RELEASE'], true);
                        $campLink = $isLoggedIn
                            ? BASE_URL . '/campaigns/view.php?id=' . (int)$camp['id']
                            : BASE_URL . '/auth/register.php?role=creator';
                    ?>
                        <div class="ct-camp-card reveal-on-scroll">
                            <div>
                                <div class="ct-camp-top">
                                    <span class="ct-camp-pill"><?= htmlspecialchars(ucfirst($camp['platform'] ?? 'Social')) ?></span>
                                    <span class="ct-camp-pill <?= $isHighlighted ? 'gold' : '' ?>">
                                        <?= htmlspecialchars(str_replace('_', ' ', $cStatus)) ?>
                                    </span>
                                </div>
                                <h3 class="ct-camp-title"><?= htmlspecialchars($camp['title']) ?></h3>
                                <p class="ct-camp-desc"><?= htmlspecialchars($camp['description'] ?? '') ?></p>
                            </div>
                            <div class="ct-camp-foot">
                                <div>
                                    <div class="ct-camp-budget"><?= formatINR($camp['budget'] ?? 0) ?></div>
                                    <div class="ct-camp-brand"><?= htmlspecialchars($camp['brand_name'] ?? 'Brand Sponsor') ?></div>
                                </div>
                                <a href="<?= $campLink ?>" class="ct-btn ct-btn-outline" style="padding: 8px 14px; font-size: 0.82rem;">
                                    <?= $isLoggedIn ? 'View Details' : 'Apply' ?> &rarr;
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="text-align: center; margin-top: 34px;">
                    <a href="<?= BASE_URL ?>/campaigns/index.php" class="ct-btn ct-btn-outline ct-btn-lg">
                        Open Campaigns Portal &rarr;
                    </a>
                </div>
            <?php else: ?>
                <div style="text-align: center; padding: 36px 24px; border: 1px solid var(--border-navy); border-radius: var(--radius-md); background: var(--navy-card);">
                    <p style="color: var(--text-muted); margin-bottom: 18px;">Sign in or register to view and apply to open sponsorship campaigns.</p>
                    <a href="<?= BASE_URL ?>/auth/register.php" class="ct-btn ct-btn-gold">Get Started &rarr;</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- 6. SEPARATE BRAND AND CREATOR SECTION -->
    <section id="roles" class="ct-section">
        <div class="ct-container">
            <div class="ct-section-header reveal-on-scroll">
                <span class="ct-eyebrow">Built For Both Sides</span>
                <h2 class="ct-section-title">Dedicated Tools for Brands &amp; Creators</h2>
                <p class="ct-section-sub">
                    Role-based portals give brands full campaign control and give creators clear earnings visibility.
                </p>
            </div>

            <div class="ct-paths-grid">
                <!-- FOR BRANDS -->
                <div id="for-brands" class="ct-path-card reveal-on-scroll">
                    <div class="ct-path-media">
                        <img src="<?= BASE_URL ?>/assets/images/path-brand.jpg"
                             alt="Brand marketing team planning creator sponsorship campaign"
                             class="ct-path-img"
                             loading="lazy">
                        <span class="ct-path-label">FOR BRANDS</span>
                    </div>
                    <div class="ct-path-body">
                        <div>
                            <h3>Manage Campaigns End-to-End</h3>
                            <ul class="ct-path-list">
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Launch campaigns.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Discover creators.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Review applications.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Track deliverables.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Monitor escrow.</span>
                                </li>
                            </ul>
                        </div>
                        <a href="<?= $isLoggedIn ? BASE_URL . '/campaigns/create.php' : BASE_URL . '/auth/register.php?role=brand' ?>" class="ct-btn ct-btn-gold ct-btn-lg" style="width: 100%;">
                            Start a Campaign &rarr;
                        </a>
                    </div>
                </div>

                <!-- FOR CREATORS -->
                <div id="for-creators" class="ct-path-card reveal-on-scroll">
                    <div class="ct-path-media">
                        <img src="<?= BASE_URL ?>/assets/images/path-creator.jpg"
                             alt="Independent content creator preparing camera and ring light in studio"
                             class="ct-path-img"
                             loading="lazy">
                        <span class="ct-path-label">FOR CREATORS</span>
                    </div>
                    <div class="ct-path-body">
                        <div>
                            <h3>Create With Payment Clarity</h3>
                            <ul class="ct-path-list">
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Discover opportunities.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Apply to campaigns.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Manage collaborations.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Submit content.</span>
                                </li>
                                <li>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Track earnings and payment status.</span>
                                </li>
                            </ul>
                        </div>
                        <a href="<?= $isLoggedIn ? BASE_URL . '/campaigns/index.php?view=available' : BASE_URL . '/auth/register.php?role=creator' ?>" class="ct-btn ct-btn-outline ct-btn-lg" style="width: 100%; border-color: var(--gold); color: var(--gold);">
                            Explore Opportunities &rarr;
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- 7. FINAL CTA SECTION -->
    <section class="ct-final-cta">
        <div class="ct-container reveal-on-scroll">
            <h2>Make Every Collaboration <span>Count.</span></h2>
            <p>
                Bring transparency, trust and accountability to every sponsorship.
            </p>
            <div class="ct-final-actions">
                <a href="<?= $isLoggedIn ? $dashboardUrl : BASE_URL . '/auth/register.php' ?>" class="ct-btn ct-btn-gold ct-btn-lg">
                    <?= $isLoggedIn ? 'Go to Dashboard' : 'Get Started' ?> &rarr;
                </a>
                <a href="<?= $isLoggedIn ? BASE_URL . '/campaigns/index.php' : '#campaigns' ?>" class="ct-btn ct-btn-outline ct-btn-lg">
                    Explore Campaigns
                </a>
            </div>
        </div>
    </section>
</main>

<!-- 8. FOOTER -->
<footer class="ct-footer">
    <div class="ct-container">
        <div class="ct-footer-grid">
            <div>
                <a href="<?= BASE_URL ?>/index.php" class="ct-logo">
                    <div class="ct-logo-mark">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>
                    </div>
                    <div class="ct-logo-text">Creator<span>Trust</span></div>
                </a>
                <p class="ct-footer-desc">
                    Transparent sponsorship campaigns, URL content verification, and simulated escrow tracking for brands and creators.
                </p>
            </div>

            <div>
                <h4>Platform</h4>
                <ul>
                    <li><a href="#about">About</a></li>
                    <li><a href="#how-it-works">How It Works</a></li>
                    <li><a href="#for-brands">For Brands</a></li>
                    <li><a href="#for-creators">For Creators</a></li>
                </ul>
            </div>

            <div>
                <h4>Account</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/auth/login.php">Login</a></li>
                    <li><a href="<?= BASE_URL ?>/auth/register.php">Register</a></li>
                    <li><a href="<?= BASE_URL ?>/auth/register.php?role=brand">Brand Sign Up</a></li>
                    <li><a href="<?= BASE_URL ?>/auth/register.php?role=creator">Creator Sign Up</a></li>
                </ul>
            </div>

            <div>
                <h4>Resources</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/campaigns/index.php">Explore Campaigns</a></li>
                    <li><a href="<?= BASE_URL ?>/escrow.php">Escrow Ledger</a></li>
                    <li><a href="<?= BASE_URL ?>/verification.php">Content Verification</a></li>
                    <li><a href="<?= BASE_URL ?>/docs/index.php">Documentation</a></li>
                </ul>
            </div>
        </div>

        <div class="ct-footer-bottom">
            <div>&copy; <?= date('Y') ?> <strong>CreatorTrust</strong>. All rights reserved.</div>
            <div>Sponsorship Campaign, Content Verification &amp; Simulated Escrow Platform</div>
        </div>
    </div>
</footer>

<script src="<?= BASE_URL ?>/assets/js/main.js"></script>
</body>
</html>
