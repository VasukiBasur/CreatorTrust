<?php
/**
 * CreatorTrust — Discover Verified Creators Directory
 * Database-driven creator showcase linked to Brand Discover & Invitations.
 */

$pageTitle = 'Discover Verified Creators — CreatorTrust';
$activePage = 'creators';

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::user();
$role = strtolower((string)($user['role'] ?? 'creator'));
$brandScopeId = ($role === 'brand') ? (int)($user['id'] ?? 0) : 0;

$platformFilter = strtolower(trim((string)($_GET['platform'] ?? 'all')));
$creators = DemoDataService::getBrandCreatorsDirectory($brandScopeId, [
    'platform' => $platformFilter,
]);
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div class="section-header-row" style="margin-bottom: 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h2 style="margin:0;color:var(--crt-navy,#061A38);">Discover Verified Content Creators</h2>
                <p style="font-size: 0.85rem; color: var(--text-secondary,#64748B); margin-top: 4px;">
                    Connect with verified creators across YouTube, Instagram, TikTok, Facebook, X, and LinkedIn.
                </p>
            </div>
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <span style="font-size: 0.82rem; color: var(--text-muted,#64748B);">
                    Showing <strong><?= count($creators) ?></strong> verified creators
                </span>
                <?php if ($role === 'brand'): ?>
                    <a href="<?= BASE_URL ?>/brand.php?tab=creators" class="action-btn-primary" style="font-size:0.82rem;">Open Brand Creator Portal &rarr;</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Filter Pills by Platform -->
        <div style="display: flex; gap: 8px; margin-bottom: 24px; flex-wrap: wrap;">
            <a href="<?= BASE_URL ?>/creators.php?platform=all" class="filter-pill-btn <?= $platformFilter === 'all' ? 'active' : '' ?>">All Platforms</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=youtube" class="filter-pill-btn <?= $platformFilter === 'youtube' ? 'active' : '' ?>">YouTube</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=instagram" class="filter-pill-btn <?= $platformFilter === 'instagram' ? 'active' : '' ?>">Instagram</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=tiktok" class="filter-pill-btn <?= $platformFilter === 'tiktok' ? 'active' : '' ?>">TikTok</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=facebook" class="filter-pill-btn <?= $platformFilter === 'facebook' ? 'active' : '' ?>">Facebook</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=x" class="filter-pill-btn <?= $platformFilter === 'x' ? 'active' : '' ?>">X (Twitter)</a>
            <a href="<?= BASE_URL ?>/creators.php?platform=linkedin" class="filter-pill-btn <?= $platformFilter === 'linkedin' ? 'active' : '' ?>">LinkedIn</a>
        </div>

        <?php if (empty($creators)): ?>
        <div class="card-panel" style="text-align:center;padding:34px;">
            <h3 style="margin:0 0 6px;color:#061A38;">No Verified Creators Found</h3>
            <p style="margin:0;color:#64748B;font-size:0.85rem;">Try choosing All Platforms to browse all registered active creators.</p>
        </div>
        <?php else: ?>
        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 20px;">
            <?php foreach ($creators as $creator):
                $crAvatar = crtAvatarUrl($creator['avatar_url'] ?? '', $creator['name'] ?? 'Creator', (int)$creator['id'], BASE_URL);
                $crFallback = crtAvatarSvg($creator['name'] ?? 'Creator', (int)$creator['id']);
                $fol = (int)($creator['followers_count'] ?? 0);
                $folFmt = $fol >= 1000000 ? round($fol / 1000000, 1) . 'M' : ($fol >= 1000 ? round($fol / 1000, 1) . 'K' : ($fol > 0 ? (string)$fol : '—'));
                $engFmt = !empty($creator['engagement_rate']) ? number_format((float)$creator['engagement_rate'], 1) . '%' : '—';
                $collabs = (int)($creator['completed_collabs'] ?? 0);
            ?>
            <div class="card-panel" style="display: flex; flex-direction: column; justify-content: space-between; border-color: var(--border-cream,#D9E4F2);">
                <div>
                    <div style="display: flex; align-items: center; gap: 14px; margin-bottom: 14px;">
                        <img src="<?= htmlspecialchars($crAvatar) ?>" data-fallback="<?= htmlspecialchars($crFallback) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars($creator['name']) ?>" style="width: 54px; height: 54px; border-radius: 12px; object-fit: cover; border: 2px solid #F2B705;">
                        <div style="min-width:0;">
                            <h3 style="font-size: 1.02rem; font-weight: 700; color: #061A38; margin:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= htmlspecialchars($creator['name']) ?></h3>
                            <div style="font-size: 0.8rem; color: #64748B; font-family: monospace;"><?= htmlspecialchars($creator['handle'] ?? '@creator') ?></div>
                        </div>
                        <span class="platform-pill <?= htmlspecialchars($creator['platform'] ?? 'youtube') ?>" style="margin-left: auto;">
                            <?= ucfirst(htmlspecialchars($creator['platform'] ?? 'Multi')) ?>
                        </span>
                    </div>

                    <p style="font-size: 0.82rem; color: #475569; line-height: 1.55; margin-bottom: 16px;">
                        <?= htmlspecialchars($creator['bio'] ?: 'Verified sponsorship creator on CreatorTrust.') ?>
                    </p>

                    <div style="background: #F4F8FF; border-radius: 10px; padding: 12px; margin-bottom: 18px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; text-align:center; border: 1px solid #E2E8F0;">
                        <div>
                            <div style="font-size: 0.68rem; color: #64748B; text-transform: uppercase; font-weight:700;">Followers</div>
                            <div style="font-size: 0.92rem; font-weight: 800; color: #061A38;"><?= htmlspecialchars($folFmt) ?></div>
                        </div>
                        <div>
                            <div style="font-size: 0.68rem; color: #64748B; text-transform: uppercase; font-weight:700;">Engagement</div>
                            <div style="font-size: 0.92rem; font-weight: 800; color: #15803D;"><?= htmlspecialchars($engFmt) ?></div>
                        </div>
                        <div>
                            <div style="font-size: 0.68rem; color: #64748B; text-transform: uppercase; font-weight:700;">Settled Deals</div>
                            <div style="font-size: 0.92rem; font-weight: 800; color: #061A38;"><?= $collabs ?></div>
                        </div>
                    </div>
                </div>

                <?php if ($role === 'brand'): ?>
                <div style="display: flex; gap: 10px;">
                    <a href="<?= BASE_URL ?>/brand.php?tab=creators&amp;view_profile=<?= (int)$creator['id'] ?>" class="action-btn-secondary" style="flex: 1; justify-content: center; font-size: 0.82rem;">View Profile</a>
                    <a href="<?= BASE_URL ?>/brand.php?tab=creators&amp;invite_creator=<?= (int)$creator['id'] ?>" class="action-btn-primary" style="flex: 1; justify-content: center; font-size: 0.82rem;">Invite to Campaign &rarr;</a>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</div>
</body>
</html>
