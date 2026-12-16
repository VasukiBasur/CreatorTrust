<?php
/**
 * CreatorTrust — Sponsorship Offers Management
 * Supports both brand invitations and creator applications.
 */

$pageTitle = 'Sponsorship Offers & Invitations — CreatorTrust';
$activePage = 'offers';

require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$user = Auth::requireAuth();
$role = $user['role'] ?? 'brand';
$csrfToken = Auth::csrfToken();

$message = null;
$messageType = null;

// Handle Offer Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $message = "Session security token expired. Please try again.";
        $messageType = "error";
    } else {
        $offerId = (int)($_POST['offer_id'] ?? 0);
        $action = $_POST['action'] ?? '';

        // Creator accepts invitation from brand
        if ($action === 'accept') {
            $ok = DemoDataService::acceptOffer($offerId, (int)$user['id']);
            if ($ok) {
                $message = "Invitation accepted successfully! Collaboration status moved to Awaiting Brand Funding — deliverable uploads unlock once the brand funds escrow.";
                $messageType = "success";
            } else {
                $message = "Unable to accept invitation: offer may already be processed or belong to another creator.";
                $messageType = "error";
            }
        }
        // Creator rejects / declines invitation
        elseif ($action === 'reject' || $action === 'decline') {
            $ok = DemoDataService::declineOffer($offerId, (int)$user['id']);
            if ($ok) {
                $message = "Invitation rejected cleanly. The brand has been notified and the campaign returned to the open pool.";
                $messageType = "success";
            } else {
                $message = "Unable to reject invitation: offer may already be processed or belong to another creator.";
                $messageType = "error";
            }
        }
        // Brand accepts creator application
        elseif ($action === 'accept_application') {
            $res = DemoDataService::acceptApplication($offerId, $user['id']);
            if ($res['success']) {
                $message = "Creator application accepted! Collaboration moved to Awaiting Deposit — click Fund Escrow to secure funds and activate deliverables.";
                $messageType = "success";
            } else {
                $message = $res['error'] ?? "Failed to accept application.";
                $messageType = "error";
            }
        }
        // Brand rejects creator application
        elseif ($action === 'reject_application') {
            $res = DemoDataService::rejectApplication($offerId, $user['id']);
            if ($res['success']) {
                $message = "Creator application declined.";
                $messageType = "success";
            } else {
                $message = $res['error'] ?? "Failed to decline application.";
                $messageType = "error";
            }
        }
    }
}

$defaultTab = ($role === 'creator') ? 'invitations' : (($role === 'brand') ? 'applications' : 'all');
$currentTab = $_GET['tab'] ?? $defaultTab;

// Fetch all offers for this user
$allOffers = DemoDataService::getOffers($user['id'], $role);

// Filter by tab
$offers = $allOffers;
if ($currentTab === 'invitations') {
    $offers = array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'INVITATION');
} elseif ($currentTab === 'applications') {
    $offers = array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'APPLICATION');
}
$offers = array_values($offers);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="content-area">
        <?php if ($role === 'creator'):
            $notice = $message ?? null;
            $noticeType = $messageType ?? 'success';
            $tab = $currentTab;
            $invitationCount = count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'INVITATION'));
            $applicationCount = count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'APPLICATION'));
            require __DIR__ . '/../includes/creator_offers_view.php';
        else: ?>
        <div class="section-header-row" style="margin-bottom: 24px;">
            <div>
                <h2>Sponsorship Proposals & Collaborations</h2>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                    Review incoming brand invitations, pitch applications, and confirm simulated escrow commitments.
                </p>
            </div>
            <div style="font-size: 0.8rem; color: var(--text-muted);">
                Total: <strong><?= count($offers) ?></strong> records
            </div>
        </div>

        <?php if ($message): ?>
        <div style="padding: 14px 18px; border-radius: var(--radius-md); margin-bottom: 24px; font-size: 0.88rem; display: flex; align-items: center; gap: 12px; background: <?= $messageType === 'success' ? 'var(--status-success-bg)' : 'var(--status-error-bg)' ?>; color: <?= $messageType === 'success' ? 'var(--status-success)' : 'var(--status-error)' ?>; border: 1px solid currentColor;">
            <?php if ($messageType === 'success'): ?>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
            <?php else: ?>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <?php endif; ?>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <?php endif; ?>

        <!-- Role Filter Tabs -->
        <div style="display: flex; gap: 10px; margin-bottom: 22px; flex-wrap: wrap;">
            <?php if ($role === 'creator'): ?>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=invitations" class="btn-card-details <?= $currentTab === 'invitations' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    Invitations Received (<?= count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'INVITATION')) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=applications" class="btn-card-details <?= $currentTab === 'applications' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    My Applications (<?= count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'APPLICATION')) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=all" class="btn-card-details <?= $currentTab === 'all' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    All (<?= count($allOffers) ?>)
                </a>
            <?php elseif ($role === 'brand'): ?>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=applications" class="btn-card-details <?= $currentTab === 'applications' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    Creator Applications (<?= count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'APPLICATION')) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=invitations" class="btn-card-details <?= $currentTab === 'invitations' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    Sent Invitations (<?= count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === 'INVITATION')) ?>)
                </a>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=all" class="btn-card-details <?= $currentTab === 'all' ? 'action-btn-primary' : '' ?>" style="font-size: 0.82rem;">
                    All (<?= count($allOffers) ?>)
                </a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/campaigns/offers.php?tab=all" class="btn-card-details action-btn-primary" style="font-size: 0.82rem;">
                    All Platform Proposals (<?= count($allOffers) ?>)
                </a>
            <?php endif; ?>
        </div>

        <?php if (empty($offers)): ?>
            <div class="card-panel" style="text-align: center; padding: 48px 24px;">
                <h3 style="font-size: 1.2rem; color: var(--color-burgundy); margin-bottom: 8px;">No Proposals in this View</h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 20px;">
                    <?php if ($role === 'creator'): ?>
                        You currently have no proposals in this section. Browse open opportunities to apply!
                    <?php else: ?>
                        No creator applications or direct invitations found under this filter.
                    <?php endif; ?>
                </p>
                <a href="<?= BASE_URL ?>/campaigns/index.php" class="action-btn-primary">Explore Campaigns</a>
            </div>
        <?php else: ?>
            <div style="display: flex; flex-direction: column; gap: 18px;">
                <?php foreach ($offers as $offer): 
                    $isApplication = ($offer['offer_type'] ?? 'INVITATION') === 'APPLICATION';
                    $status = $offer['status'];
                    $appMeta = $isApplication ? crtParseApplicationDetails((string)($offer['message'] ?? '')) : null;
                ?>
                <div class="card-panel" style="padding: 22px; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 20px;">
                    <div style="display: flex; align-items: flex-start; gap: 18px; flex: 1; min-width: 300px;">
                        <?php if ($role === 'creator' && !$isApplication): ?>
                            <!-- Brand Avatar -->
                            <img src="<?= htmlspecialchars($offer['brand_avatar'] ?: 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150') ?>" alt="Brand" style="width: 50px; height: 50px; border-radius: var(--radius-md); object-fit: cover; border: 1.5px solid var(--border-cream);">
                        <?php else: ?>
                            <!-- Creator Avatar -->
                            <img src="<?= htmlspecialchars(crtAvatarUrl($offer['creator_avatar'] ?? '', (string)($offer['creator_name'] ?? 'Creator'), (int)($offer['creator_id'] ?? 1), BASE_URL)) ?>" data-fallback="<?= htmlspecialchars(crtAvatarSvg((string)($offer['creator_name'] ?? 'Creator'), (int)($offer['creator_id'] ?? 1))) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="Creator" style="width: 50px; height: 50px; border-radius: 50%; object-fit: cover; border: 1.5px solid var(--border-cream);">
                        <?php endif; ?>

                        <div style="flex: 1; min-width: 240px;">
                            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 6px; flex-wrap: wrap;">
                                <span class="platform-pill" style="font-size: 0.7rem; font-weight: 700; background: <?= $isApplication ? 'var(--color-cream)' : 'var(--color-burgundy)' ?>; color: <?= $isApplication ? 'var(--color-burgundy)' : '#FFFFFF' ?>;">
                                    <?= $isApplication ? 'APPLICATION' : 'BRAND INVITATION' ?>
                                </span>
                                <h3 style="font-size: 1.05rem; font-weight: 700; color: var(--text-main);">
                                    <?= htmlspecialchars($offer['title'] ?? $offer['campaign_title'] ?? 'Campaign') ?>
                                </h3>
                                <span class="platform-pill <?= strtolower($offer['platform']) ?>">
                                    <?= ucfirst(htmlspecialchars($offer['platform'])) ?>
                                </span>
                                <span class="status-pill <?= strtolower($status) ?>">
                                    <?= htmlspecialchars($status) ?>
                                </span>
                            </div>

                            <div style="font-size: 0.82rem; color: var(--text-secondary); margin-bottom: 8px;">
                                <?php if ($isApplication): ?>
                                    Applicant: <strong><?= htmlspecialchars($appMeta['creator_name'] ?: ($offer['creator_name'] ?? 'Creator')) ?></strong>
                                    (<?= htmlspecialchars($offer['creator_handle'] ?? '') ?>)
                                    <?php if (!empty($appMeta['creator_email']) || !empty($offer['creator_email'])): ?>
                                        &bull; <?= htmlspecialchars($appMeta['creator_email'] ?: $offer['creator_email']) ?>
                                    <?php endif; ?>
                                    &bull; Submitted <?= date('M d, Y', strtotime($offer['created_at'])) ?>
                                <?php else: ?>
                                    From Brand: <strong><?= htmlspecialchars($offer['brand_name'] ?? 'Brand Sponsor') ?></strong> &bull; Sent <?= date('M d, Y', strtotime($offer['created_at'])) ?>
                                <?php endif; ?>
                            </div>

                            <?php if ($isApplication && $appMeta): ?>
                            <div style="background: var(--bg-main); padding: 12px 14px; border-radius: var(--radius-sm); border: 1px solid var(--border-subtle); max-width: 680px; display: flex; flex-direction: column; gap: 8px;">
                                <div style="font-size: 0.84rem; color: var(--text-main); line-height: 1.5;">
                                    <strong>Content Idea / Pitch:</strong><br>
                                    <?= nl2br(htmlspecialchars($appMeta['pitch'])) ?>
                                </div>
                                <?php if (!empty($appMeta['experience'])): ?>
                                <div style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.45; border-top: 1px dashed var(--border-subtle); padding-top: 6px;">
                                    <strong>Relevant Experience:</strong> <?= nl2br(htmlspecialchars($appMeta['experience'])) ?>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($appMeta['additional_message'])): ?>
                                <div style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.45;">
                                    <strong>Additional Message:</strong> <?= nl2br(htmlspecialchars($appMeta['additional_message'])) ?>
                                </div>
                                <?php endif; ?>
                                <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; font-size: 0.78rem; border-top: 1px dashed var(--border-subtle); padding-top: 6px;">
                                    <?php if (!empty($appMeta['follower_count'])): ?>
                                        <span><strong>Followers:</strong> <?= htmlspecialchars($appMeta['follower_count']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['engagement_rate'])): ?>
                                        <span><strong>Engagement:</strong> <?= htmlspecialchars($appMeta['engagement_rate']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['instagram_url'])): ?>
                                        <a href="<?= htmlspecialchars($appMeta['instagram_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">Instagram &nearr;</a>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['youtube_url'])): ?>
                                        <a href="<?= htmlspecialchars($appMeta['youtube_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">YouTube &nearr;</a>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['portfolio_url'])): ?>
                                        <a href="<?= htmlspecialchars($appMeta['portfolio_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">Portfolio &nearr;</a>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['deliverables_confirmed'])): ?>
                                        <span style="color: var(--status-success); font-weight: 700;">&check; Deliverables Confirmed<?= !empty($appMeta['deliverables_summary']) ? ': ' . htmlspecialchars($appMeta['deliverables_summary']) : '' ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php else: ?>
                            <p style="font-size: 0.84rem; color: var(--text-main); background: var(--bg-main); padding: 10px 14px; border-radius: var(--radius-sm); border: 1px solid var(--border-subtle); max-width: 600px; line-height: 1.5;">
                                &ldquo;<?= htmlspecialchars($offer['message']) ?>&rdquo;
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div style="display: flex; align-items: center; gap: 20px;">
                        <div style="text-align: right;">
                            <div style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase;">
                                <?= $isApplication ? 'Campaign Budget (INR)' : 'Offered Budget' ?>
                            </div>
                            <div style="font-size: 1.6rem; font-weight: 800; color: var(--color-burgundy); font-family: var(--font-mono);">
                                <?= formatINR($offer['offered_amount']) ?>
                            </div>
                            <div style="font-size: 0.7rem; color: var(--status-success); font-weight: 600;"><?= $isApplication ? 'Brand-approved fixed amount' : 'Simulated Escrow Ledger' ?></div>
                        </div>

                        <div style="display: flex; gap: 8px;">
                            <?php if ($status === 'PENDING'): ?>
                                <?php if ($role === 'creator' && !$isApplication): ?>
                                    <!-- Creator receives Invitation -->
                                    <form method="POST" action="" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= $offer['id'] ?>">
                                        <input type="hidden" name="action" value="accept">
                                        <button type="submit" class="action-btn-primary" style="background: var(--status-success); border-color: var(--status-success); font-size: 0.82rem; padding: 9px 16px;">
                                            &check; Accept Offer
                                        </button>
                                    </form>
                                    <form method="POST" action="" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= $offer['id'] ?>">
                                        <input type="hidden" name="action" value="decline">
                                        <button type="submit" class="btn-card-details" style="color: var(--status-error); border-color: rgba(140,28,25,0.3); font-size: 0.82rem; padding: 9px 12px;">
                                            Decline
                                        </button>
                                    </form>
                                <?php elseif ($role === 'brand' && $isApplication): ?>
                                    <!-- Brand receives Application -->
                                    <form method="POST" action="" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= $offer['id'] ?>">
                                        <input type="hidden" name="action" value="accept_application">
                                        <button type="submit" class="action-btn-primary" style="background: var(--status-success); border-color: var(--status-success); font-size: 0.82rem; padding: 9px 16px;">
                                            &check; Accept Application
                                        </button>
                                    </form>
                                    <form method="POST" action="" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="offer_id" value="<?= $offer['id'] ?>">
                                        <input type="hidden" name="action" value="reject_application">
                                        <button type="submit" class="btn-card-details" style="color: var(--status-error); border-color: rgba(140,28,25,0.3); font-size: 0.82rem; padding: 9px 12px;">
                                            Decline
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $offer['campaign_id'] ?>" class="btn-card-details" style="font-size: 0.82rem;">
                                        View Campaign &rarr;
                                    </a>
                                <?php endif; ?>
                            <?php else: ?>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $offer['campaign_id'] ?>" class="action-btn-primary" style="font-size: 0.82rem; padding: 9px 16px;">
                                    View Contract &rarr;
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
