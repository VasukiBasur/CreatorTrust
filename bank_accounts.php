<?php
/**
 * CreatorTrust — Dedicated Bank Accounts Management Page (Creator & Brand)
 */

$pageTitle = 'Bank Accounts — CreatorTrust';
$activePage = 'bank_accounts';
$bankRedirectDefault = '/bank_accounts.php';

require_once __DIR__ . '/includes/bank_account_handler.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/WalletBankService.php';

$user = Auth::user();
$role = strtolower((string)($user['role'] ?? 'creator'));
if (!in_array($role, ['creator', 'brand'], true)) {
    header('Location: ' . BASE_URL . '/admin.php');
    exit;
}

$csrfToken = Auth::csrfToken();
$bkPostTarget = BASE_URL . '/bank_accounts.php';
$bkRedirectRel = '/bank_accounts.php';
$bkStandalonePage = true;
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div class="ct-wb-page-wrap">
            <div class="ct-wb-breadcrumb-bar">
                <div>
                    <h1 style="margin:0;font-size:1.45rem;font-weight:800;color:var(--crt-navy, var(--brd-navy, #061A38));">Saved Bank Accounts</h1>
                    <p style="margin:4px 0 0;font-size:0.86rem;color:var(--text-secondary, #64748B);">
                        Link, edit, remove, or select your primary simulated payout bank account.
                    </p>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="<?= BASE_URL ?>/wallet.php" class="ct-wb-btn-navy">Go to Wallet</a>
                    <a href="<?= BASE_URL ?>/<?= $role === 'brand' ? 'brand.php?tab=profile' : 'profile.php' ?>" class="ct-wb-btn-outline">Back to Profile</a>
                </div>
            </div>

            <?php require __DIR__ . '/includes/bank_accounts_section.php'; ?>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
