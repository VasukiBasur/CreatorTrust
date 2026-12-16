<?php
/**
 * CreatorTrust — User Profile & Credentials
 */

$pageTitle = 'Profile & Creator Credentials — CreatorTrust';
$activePage = 'profile';
$bankRedirectDefault = '/profile.php#ct-bank-accounts-section';

require_once __DIR__ . '/includes/bank_account_handler.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$csrfToken = Auth::csrfToken();

$message = null;
$messageType = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $message = "Session security token expired. Please try again.";
        $messageType = "error";
    } else {
        $newName = trim($_POST['name'] ?? '');
        $newHandle = trim($_POST['handle'] ?? '');
        $newBio = trim($_POST['bio'] ?? '');
        $newPlatform = $_POST['platform'] ?? 'youtube';

        if (empty($newName)) {
            $message = "Display name cannot be left empty.";
            $messageType = "error";
        } else {
            DemoDataService::updateUser($user['id'], [
                'name' => $newName,
                'handle' => $newHandle,
                'bio' => $newBio,
                'platform' => $newPlatform,
            ]);
            $user = Auth::user();
            $message = "Your profile information has been saved successfully!";
            $messageType = "success";
        }
    }
}
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div style="max-width: 860px; margin: 0 auto;">
            <div class="section-header-row" style="margin-bottom: 24px; display:flex; justify-content:space-between; align-items:flex-end; gap:12px; flex-wrap:wrap;">
                <div>
                    <h2>Profile &amp; Digital Identity</h2>
                    <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                        Manage your brand or creator profile, linked bank accounts, and simulated wallet balance.
                    </p>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <a href="#ct-bank-accounts-section" class="ct-wb-btn-navy" id="ctProfileBankAccountsBtn">Bank Accounts</a>
                    <a href="<?= BASE_URL ?>/wallet.php" class="ct-wb-btn-gold">Open Wallet</a>
                </div>
            </div>

            <?php if ($message): ?>
            <div style="padding: 14px 18px; border-radius: var(--radius-md); margin-bottom: 24px; font-size: 0.88rem; display: flex; align-items: center; gap: 12px; background: <?= $messageType === 'success' ? 'var(--status-success-bg)' : 'var(--status-error-bg)' ?>; color: <?= $messageType === 'success' ? 'var(--status-success)' : 'var(--status-error)' ?>; border: 1px solid currentColor;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <?php endif; ?>

            <!-- Theme Appearance Switcher (Per-User Account Preference) -->
            <?php
            $curCkTh = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
            $curUserTheme = in_array($curCkTh, ['light', 'dark'], true) ? $curCkTh : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');
            ?>
            <div class="ct-theme-card">
                <div>
                    <h3 style="margin:0;font-size:1rem;font-weight:800;">Interface Theme Preference</h3>
                    <p style="margin:3px 0 0;font-size:0.82rem;color:var(--text-secondary);">Switch between Light Mode and Dark Mode across your Creator Studio &amp; dashboards.</p>
                </div>
                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;">
                    <div class="ct-theme-picker" data-ct-theme-picker data-endpoint="<?= BASE_URL ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-status-target="crtThemeStatusText" role="group" aria-label="Creator Theme Switch">
                        <button type="button" class="ct-theme-option <?= $curUserTheme === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $curUserTheme === 'light' ? 'true' : 'false' ?>">&#9728; Light Mode</button>
                        <button type="button" class="ct-theme-option <?= $curUserTheme === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $curUserTheme === 'dark' ? 'true' : 'false' ?>">&#9790; Dark Mode</button>
                    </div>
                    <div class="ct-theme-status-note" id="crtThemeStatusText">Active: <?= ucfirst($curUserTheme) ?> Mode</div>
                </div>
            </div>

            <!-- Profile Summary Card -->
            <div class="card-panel" style="margin-bottom: 24px; display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap; border-color: var(--border-cream);">
                <div style="display: flex; align-items: center; gap: 20px;">
                    <img src="<?= htmlspecialchars(crtAvatarUrl($user['avatar_url'] ?? '', $user['name'] ?? 'User', (int)($user['id'] ?? 1), BASE_URL)) ?>" data-fallback="<?= htmlspecialchars(crtAvatarSvg($user['name'] ?? 'User', (int)($user['id'] ?? 1))) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="Avatar" style="width: 78px; height: 78px; border-radius: var(--radius-lg); object-fit: cover; border: 2.5px solid var(--color-cream);">
                    <div>
                        <h2 style="font-family: var(--font-editorial); font-size: 1.55rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 4px;">
                            <?= htmlspecialchars($user['name']) ?>
                        </h2>
                        <div style="font-size: 0.85rem; color: var(--text-secondary); font-family: var(--font-mono);">
                            <?= htmlspecialchars($user['handle'] ?? '@handle') ?>
                        </div>
                        <div style="margin-top: 8px;">
                            <span class="status-pill ready-for-release" style="font-size: 0.72rem;">
                                <?= strtoupper(htmlspecialchars($role)) ?> ACCOUNT
                            </span>
                        </div>
                    </div>
                </div>

                <div style="text-align: right; background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px 24px;">
                    <div style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase;">Simulated Wallet Balance</div>
                    <div style="font-size: 1.85rem; font-weight: 800; color: var(--color-burgundy); font-family: var(--font-mono);">
                        <?= formatINR($user['simulated_balance'] ?? 0) ?>
                    </div>
                    <div style="font-size: 0.72rem; color: var(--status-success); font-weight: 600;">Available For Settlements</div>
                </div>
            </div>

            <!-- Edit Details Form -->
            <div class="card-panel">
                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 18px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 18px;">
                        <div class="form-group">
                            <label class="form-label">Display Name *</label>
                            <input type="text" name="name" required value="<?= htmlspecialchars($user['name']) ?>" class="form-input">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Email Address (Read-Only)</label>
                            <input type="email" value="<?= htmlspecialchars($user['email']) ?>" readonly class="form-input" style="background-color: var(--bg-main); color: var(--text-muted); cursor: not-allowed;">
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 18px;">
                        <div class="form-group">
                            <label class="form-label">Social Media Handle</label>
                            <input type="text" name="handle" value="<?= htmlspecialchars($user['handle'] ?? '') ?>" class="form-input" style="font-family: var(--font-mono);">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Primary Platform</label>
                            <select name="platform" class="form-select">
                                <option value="youtube" <?= ($user['platform'] ?? '') === 'youtube' ? 'selected' : '' ?>>YouTube</option>
                                <option value="instagram" <?= ($user['platform'] ?? '') === 'instagram' ? 'selected' : '' ?>>Instagram</option>
                                <option value="tiktok" <?= ($user['platform'] ?? '') === 'tiktok' ? 'selected' : '' ?>>TikTok</option>
                                <option value="x" <?= ($user['platform'] ?? '') === 'x' ? 'selected' : '' ?>>X (Twitter)</option>
                                <option value="linkedin" <?= ($user['platform'] ?? '') === 'linkedin' ? 'selected' : '' ?>>LinkedIn</option>
                                <option value="multi" <?= ($user['platform'] ?? '') === 'multi' ? 'selected' : '' ?>>Multi-Platform</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Bio / Brand Overview</label>
                        <textarea name="bio" rows="4" class="form-textarea"><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="<?= $role === 'creator' ? 'crt-btn-gold' : 'action-btn-primary' ?>" style="align-self: flex-start; padding: 12px 28px;">
                        Save Profile Details
                    </button>
                </form>
            </div>

            <!-- Bank Accounts Management Section (Creator & Brand) -->
            <?php if (in_array(strtolower($role), ['creator', 'brand'], true)): ?>
                <?php require __DIR__ . '/includes/bank_accounts_section.php'; ?>
            <?php endif; ?>

            <?php if ($role === 'creator'):
                $portfolioItems = array_slice(DemoDataService::getCreatorCollaborations((int)$user['id']), 0, 6);
            ?>
            <div class="card-panel" style="margin-top: 24px;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
                    <div>
                        <h3 style="margin:0;font-size:1.12rem;font-weight:800;color:var(--crt-navy);">Creator Collaboration Portfolio</h3>
                        <p style="margin:3px 0 0;font-size:0.83rem;color:var(--crt-muted);">Recent brand partnerships and published content links</p>
                    </div>
                    <a href="<?= BASE_URL ?>/campaigns/index.php?view=my" class="crt-btn-outline">View All Collaborations</a>
                </div>
                <?php if (empty($portfolioItems)): ?>
                    <p style="font-size:0.85rem;color:var(--crt-muted);margin:0;">Complete collaborations to showcase them in your creator portfolio.</p>
                <?php else: ?>
                    <div class="crt-cards-grid">
                        <?php foreach ($portfolioItems as $pi):
                            $pBrand = crtDisplayBrandName((string)($pi['brand_name'] ?? 'Brand Partner'));
                            $pTitle = crtDisplayTitle((string)($pi['title'] ?? 'Campaign'));
                            $pThumb = crtCampaignThumb($pi, BASE_URL);
                            $pLogo = crtAvatarUrl($pi['brand_avatar'] ?? '', $pBrand, (int)($pi['brand_id'] ?? $pi['id']), BASE_URL);
                            $pStatus = ucwords(strtolower(str_replace('_', ' ', (string)($pi['status'] ?? 'ACTIVE'))));
                            $pStatusKey = strtolower(str_replace('_', '-', (string)($pi['status'] ?? 'active')));
                        ?>
                        <article class="crt-entity-card" style="padding:14px;">
                            <div>
                                <div class="crt-app-thumb-wrap">
                                    <img src="<?= htmlspecialchars($pThumb) ?>" alt="<?= htmlspecialchars($pTitle) ?>">
                                </div>
                                <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                                    <img src="<?= htmlspecialchars($pLogo) ?>" alt="<?= htmlspecialchars($pBrand) ?>" class="crt-avatar-img brand-logo" style="width:30px;height:30px;">
                                    <span style="font-size:0.78rem;font-weight:700;color:#475569;"><?= htmlspecialchars($pBrand) ?></span>
                                    <span class="crt-status-badge <?= htmlspecialchars($pStatusKey) ?>" style="margin-left:auto;"><?= htmlspecialchars($pStatus) ?></span>
                                </div>
                                <h4 style="margin:0;font-size:0.94rem;font-weight:700;color:var(--crt-navy);"><?= htmlspecialchars($pTitle) ?></h4>
                            </div>
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                                <span style="font-family:var(--font-mono);font-weight:800;font-size:0.9rem;color:var(--crt-navy);"><?= formatINR((float)($pi['budget'] ?? 0)) ?></span>
                                <?php if (!empty($pi['content_url'])): ?>
                                    <a href="<?= htmlspecialchars($pi['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="crt-btn-gold" style="padding:6px 12px;min-height:32px;font-size:0.76rem;">View Post</a>
                                <?php else: ?>
                                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= (int)$pi['id'] ?>" class="crt-btn-navy" style="padding:6px 12px;min-height:32px;font-size:0.76rem;">Details</a>
                                <?php endif; ?>
                            </div>
                        </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
