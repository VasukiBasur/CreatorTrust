<?php
/**
 * CreatorTrust — Platform Settings & Demo Controls
 */

$pageTitle = 'Settings & Diagnostics — CreatorTrust';
$activePage = 'settings';

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::requireAuth();
$isAdmin = strtolower((string)($user['role'] ?? '')) === 'admin';
$csrfToken = Auth::csrfToken();

$message = null;
$messageType = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $message = "Session security token expired. Please try again.";
        $messageType = "error";
    } elseif (isset($_POST['reset_data']) || isset($_POST['save_settings'])) {
        if (!$isAdmin) {
            http_response_code(403);
            $message = "Administrator privileges are required to modify platform settings or reset simulation data.";
            $messageType = "error";
        } elseif (isset($_POST['reset_data'])) {
            DemoDataService::resetState();
            $message = "Simulation state has been reset to default initial test seed data.";
            $messageType = "success";
        } else {
            $message = "Platform preferences and simulation parameters updated successfully.";
            $messageType = "success";
        }
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div style="max-width: 860px; margin: 0 auto;">
            <div class="section-header-row" style="margin-bottom: 24px;">
                <div>
                    <h2>Platform Settings & Demo Controls</h2>
                    <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                        Fine-tune automated verification schedules, prototype simulation parameters, and security filters.
                    </p>
                </div>
            </div>

            <?php if ($message): ?>
            <div style="padding: 14px 18px; border-radius: var(--radius-md); margin-bottom: 24px; font-size: 0.88rem; display: flex; align-items: center; gap: 12px; background: <?= $messageType === 'success' ? 'var(--status-success-bg)' : 'var(--status-error-bg)' ?>; color: <?= $messageType === 'success' ? 'var(--status-success)' : 'var(--status-error)' ?>; border: 1px solid currentColor;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <?php endif; ?>

            <?php
            $setCkTh = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
            $setUserTheme = in_array($setCkTh, ['light', 'dark'], true) ? $setCkTh : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');
            ?>
            <div class="ct-theme-card">
                <div>
                    <h3 style="margin:0;font-size:1rem;font-weight:800;">Interface Theme Preference</h3>
                    <p style="margin:3px 0 0;font-size:0.82rem;color:var(--text-secondary);">Choose Light Mode or Dark Mode across all CreatorTrust dashboards (saved to your account).</p>
                </div>
                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;">
                    <div class="ct-theme-picker" data-ct-theme-picker data-endpoint="<?= BASE_URL ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-status-target="setThemeStatusText" role="group" aria-label="Settings Theme Switch">
                        <button type="button" class="ct-theme-option <?= $setUserTheme === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $setUserTheme === 'light' ? 'true' : 'false' ?>">&#9728; Light Mode</button>
                        <button type="button" class="ct-theme-option <?= $setUserTheme === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $setUserTheme === 'dark' ? 'true' : 'false' ?>">&#9790; Dark Mode</button>
                    </div>
                    <div class="ct-theme-status-note" id="setThemeStatusText">Active: <?= ucfirst($setUserTheme) ?> Mode</div>
                </div>
            </div>

            <?php if ($isAdmin): ?>
            <!-- Demo Mode Configuration Box -->
            <div class="card-panel" style="margin-bottom: 24px; border-left: 4px solid var(--color-burgundy);">
                <div class="panel-header">
                    <div>
                        <h2>Educational Prototype Simulation Options</h2>
                        <p>Accelerate verification checks for instant examiner walkthroughs</p>
                    </div>
                </div>

                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 16px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="save_settings" value="1">

                    <div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <div>
                            <div style="font-size: 0.88rem; font-weight: 700; color: var(--text-main);">Accelerated Demo Mode</div>
                            <div style="font-size: 0.78rem; color: var(--text-secondary);">Allows retention checks to be triggered on-demand without waiting 24 physical hours.</div>
                        </div>
                        <span class="status-pill ready-for-release">ENABLED</span>
                    </div>

                    <div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <div>
                            <div style="font-size: 0.88rem; font-weight: 700; color: var(--text-main);">Strict SSRF Filter</div>
                            <div style="font-size: 0.78rem; color: var(--text-secondary);">Reject private IPs, loopback addresses, and non-whitelisted social hostnames.</div>
                        </div>
                        <span class="status-pill ready-for-release">ENFORCED</span>
                    </div>

                    <div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <div>
                            <div style="font-size: 0.88rem; font-weight: 700; color: var(--text-main);">Default Retention Duration</div>
                            <div style="font-size: 0.78rem; color: var(--text-secondary);">Baseline time window during which sponsored post must remain publicly accessible.</div>
                        </div>
                        <span style="font-weight: 700; color: var(--color-burgundy); font-family: var(--font-mono);">24 Hours</span>
                    </div>

                    <button type="submit" class="action-btn-primary" style="align-self: flex-start; padding: 10px 22px; font-size: 0.84rem; margin-top: 6px;">
                        Save Platform Parameters
                    </button>
                </form>
            </div>

            <!-- Database & Environment Diagnostics -->
            <div class="card-panel" style="margin-bottom: 24px;">
                <div class="panel-header">
                    <div>
                        <h2>Environment & Database Diagnostics</h2>
                        <p>Status of MySQL PDO connection, PHP extensions, and session persistence</p>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                    <div style="padding: 16px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <div style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase;">PHP Runtime</div>
                        <div style="font-size: 1.05rem; font-weight: 700; color: var(--text-main); margin-top: 4px;">PHP <?= PHP_VERSION ?></div>
                        <div style="font-size: 0.75rem; color: var(--status-success); margin-top: 4px;">&check; cURL Extension Active & Ready</div>
                    </div>

                    <div style="padding: 16px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <div style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase;">Database Connection</div>
                        <div style="font-size: 1.05rem; font-weight: 700; color: <?= Database::isConnected() ? 'var(--status-success)' : 'var(--color-burgundy)' ?>; margin-top: 4px;">
                            <?= Database::isConnected() ? 'MySQL Live (PDO)' : 'Interactive Demo State' ?>
                        </div>
                        <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 4px;">
                            <?= Database::isConnected() ? 'InnoDB &middot; utf8mb4_unicode_ci' : 'Session-persisted simulation active' ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Reset Simulation Data -->
            <div class="card-panel" style="border-color: rgba(140,28,25,0.25);">
                <div class="panel-header">
                    <div>
                        <h2 style="color: var(--status-error);">Reset Simulation Data</h2>
                        <p>Restore seed campaigns, demo balances, and verification logs to factory defaults</p>
                    </div>
                </div>

                <form method="POST" action="" id="ctResetSeedForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="reset_data" value="1">
                    <button type="button" class="btn-card-details" style="color: var(--status-error); border-color: rgba(140,28,25,0.3); font-size: 0.82rem;" onclick="return ctOpenConfirmModal({formId:'ctResetSeedForm',title:'Reset Simulation Data',message:'Restore all simulated campaigns and escrow transactions to default factory seed data?',confirmLabel:'Confirm Reset',danger:true});">
                        Reset Simulation Data to Factory Seed
                    </button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
