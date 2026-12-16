<?php
/**
 * CreatorTrust — Escrow & Settlements Ledger
 * Double-Entry Simulated Escrow Ledger for Academic Prototype Evaluation
 */

$pageTitle = 'Simulated Escrow & Settlements Ledger — CreatorTrust';
$activePage = 'escrow';
$wdRedirectPath = '/escrow.php#crt-withdrawal-section';

require_once __DIR__ . '/includes/creator_withdrawal_handler.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';

$user = Auth::user();
$role = $user['role'] ?? 'brand';
$csrfToken = Auth::csrfToken();

$filterStatus = $_GET['status'] ?? 'all';
if ($role === 'brand') {
    $brandEsc = DemoDataService::getBrandEscrowData((int)$user['id'], $filterStatus);
    $metrics = $brandEsc['metrics'];
    $transactions = $brandEsc['transactions'];
} elseif ($role === 'creator') {
    $metrics = [];
    $transactions = [];
} else {
    $metrics = DemoDataService::getEscrowMetrics();
    $transactions = DemoDataService::getEscrowTransactions();
    if ($filterStatus !== 'all') {
        $transactions = array_filter($transactions, fn($t) => strtolower($t['status']) === strtolower($filterStatus));
    }
}
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <?php if ($role === 'creator'):
            require __DIR__ . '/includes/creator_escrow_view.php';
        else: ?>
        <div class="section-header-row" style="margin-bottom: 24px;">
            <div>
                <h2>Simulated Escrow Ledger & Settlement Registry</h2>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                    Double-entry ledger ensuring zero counterparty risk: brand deposits are locked until 24-hour verification criteria are met.
                </p>
            </div>
            <div style="font-size: 0.78rem; font-weight: 700; color: var(--color-burgundy); background: var(--color-cream); padding: 6px 14px; border-radius: var(--radius-full); border: 1px solid var(--border-cream);">
                &bull; Simulated Double-Entry Ledger
            </div>
        </div>

        <!-- Academic Prototype Disclaimer Banner -->
        <div class="prototype-notice-banner" style="margin-bottom: 24px;">
            <div class="notice-content">
                <div class="notice-icon">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                        <line x1="12" y1="8" x2="12" y2="16"></line>
                        <line x1="8" y1="12" x2="16" y2="12"></line>
                    </svg>
                </div>
                <div class="notice-text">
                    <h4>Educational Prototype Disclaimer</h4>
                    <p>
                        This platform operates exclusively as an academic prototype with a simulated escrow ledger. No actual fiat or cryptocurrency is transferred, stored, or held. All deposits and settlements are recorded as educational test transactions.
                    </p>
                </div>
            </div>
            <span class="notice-badge">Zero Counterparty Risk</span>
        </div>

        <!-- Metric Summary Cards -->
        <div class="kpi-grid">
            <div class="kpi-card highlight-burgundy">
                <div class="kpi-header">
                    <span class="kpi-title">Total Escrow Volume</span>
                    <div class="kpi-icon-wrap" style="font-family: var(--font-serif); font-size: 1.15rem; font-weight: 700;">₹</div>
                </div>
                <div class="kpi-value cream-val"><?= formatINR($metrics['total_budget']) ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag">Cumulative</span> Across all contracts
                </div>
            </div>

            <div class="kpi-card highlight-cream">
                <div class="kpi-header">
                    <span class="kpi-title">Currently Held</span>
                    <div class="kpi-icon-wrap" style="background: var(--color-cream); color: var(--color-burgundy); font-family: var(--font-serif); font-size: 1.15rem; font-weight: 700;">₹</div>
                </div>
                <div class="kpi-value" style="color: var(--color-burgundy);"><?= formatINR($metrics['currently_held']) ?></div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag" style="background: var(--color-cream); color: var(--color-burgundy);">Held</span> In verification windows
                </div>
            </div>

            <div class="kpi-card highlight-success">
                <div class="kpi-header">
                    <span class="kpi-title">Settled to Creators</span>
                    <div class="kpi-icon-wrap" style="background: var(--status-success-bg); color: var(--status-success);">&check;</div>
                </div>
                <div class="kpi-value success-val">
                    <?= formatINR($metrics['total_budget'] - $metrics['currently_held']) ?>
                </div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag" style="background: var(--status-success-bg); color: var(--status-success);">Released</span> Verified deliverables
                </div>
            </div>

            <div class="kpi-card highlight-sage">
                <div class="kpi-header">
                    <span class="kpi-title">Your Wallet Balance</span>
                    <div class="kpi-icon-wrap" style="background: var(--color-sage-light); color: var(--text-main); font-family: var(--font-serif); font-size: 1.15rem; font-weight: 700;">₹</div>
                </div>
                <div class="kpi-value">
                    <?= formatINR($user['simulated_balance'] ?? 0) ?>
                </div>
                <div class="kpi-subtitle">
                    <span class="kpi-tag">Simulated</span> <?= strtoupper(htmlspecialchars($role)) ?> account
                </div>
            </div>
        </div>

        <!-- Ledger Table Panel -->
        <div class="card-panel">
            <div class="panel-header">
                <div>
                    <h2>Double-Entry Transaction History</h2>
                    <p>Immutable audit trail of simulated deposits, holds, releases, and refunds</p>
                </div>
                <div class="filter-pills">
                    <a href="<?= BASE_URL ?>/escrow.php?status=all" class="filter-pill-btn <?= $filterStatus === 'all' ? 'active' : '' ?>">All</a>
                    <a href="<?= BASE_URL ?>/escrow.php?status=held" class="filter-pill-btn <?= $filterStatus === 'held' ? 'active' : '' ?>">Held</a>
                    <a href="<?= BASE_URL ?>/escrow.php?status=released" class="filter-pill-btn <?= $filterStatus === 'released' ? 'active' : '' ?>">Released</a>
                    <a href="<?= BASE_URL ?>/escrow.php?status=refunded" class="filter-pill-btn <?= $filterStatus === 'refunded' ? 'active' : '' ?>">Refunded</a>
                </div>
            </div>

            <div class="data-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Reference Code</th>
                            <th>Campaign Contract</th>
                            <th>Brand / Creator</th>
                            <th>Transaction Type</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Timestamp</th>
                            <th>Contract Link</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $tx): 
                            $status = $tx['status'] ?? 'HELD';
                            $statusClass = strtolower($status);
                            if ($status === 'RELEASED') $statusClass = 'ready-for-release';
                        ?>
                        <tr>
                            <td style="font-family: var(--font-mono); font-weight: 700; color: var(--color-burgundy); font-size: 0.85rem;">
                                <?= htmlspecialchars($tx['reference_code'] ?? ($tx['reference'] ?? 'ESC-2026-000000')) ?>
                            </td>
                            <td>
                                <strong style="color: var(--text-main);"><?= htmlspecialchars($tx['campaign_title'] ?? 'Campaign') ?></strong>
                            </td>
                            <td style="font-size: 0.82rem; color: var(--text-secondary);">
                                <?= htmlspecialchars($tx['brand_name'] ?? 'Brand') ?> &rarr; <?= htmlspecialchars($tx['creator_name'] ?? 'Creator') ?>
                            </td>
                            <td>
                                <span class="platform-pill" style="font-family: var(--font-mono); font-size: 0.72rem;">
                                    <?= htmlspecialchars($tx['type'] ?? ($tx['transaction_type'] ?? 'DEPOSIT_SIMULATED')) ?>
                                </span>
                            </td>
                            <td style="font-family: var(--font-mono); font-weight: 800; color: var(--text-main); font-size: 0.95rem;">
                                <?= formatINR($tx['amount']) ?>
                            </td>
                            <td>
                                <span class="status-pill <?= $statusClass ?>">
                                    <?= htmlspecialchars($status) ?>
                                </span>
                            </td>
                            <td style="font-size: 0.78rem; color: var(--text-muted); font-family: var(--font-mono);">
                                <?= date('M d, Y H:i', strtotime($tx['created_at'])) ?>
                            </td>
                            <td>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $tx['campaign_id'] ?>" class="btn-card-details" style="font-size: 0.76rem; padding: 6px 12px;">
                                    View Contract &rarr;
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Simulated Ledger Architecture Educational Explainer -->
        <div class="card-panel" style="margin-top: 28px; padding: 24px;">
            <h3 style="font-family: var(--font-editorial); font-size: 1.25rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 8px;">
                How the Double-Entry Escrow Ledger Operates
            </h3>
            <p style="font-size: 0.84rem; color: var(--text-secondary); line-height: 1.6; margin-bottom: 16px;">
                In financial software design, escrow relies on double-entry accounting where every deposit locks funds under an escrow liability account. When automated retention checks confirm that the deliverable has remained active without modification or deletion, a release entry executes to credit the creator's settlement balance.
            </p>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; font-size: 0.8rem;">
                <div style="background: var(--bg-main); padding: 12px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                    <strong style="color: var(--color-burgundy); display: block; margin-bottom: 4px;">1. Simulated Deposit</strong>
                    Brand commits budget. Status transitions to <code>FUNDS_HELD</code> with an immutable cryptographic reference code.
                </div>
                <div style="background: var(--bg-main); padding: 12px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                    <strong style="color: var(--color-burgundy); display: block; margin-bottom: 4px;">2. Content Lock</strong>
                    Creator delivers live link. Automated cURL bots begin continuous 24h retention monitoring.
                </div>
                <div style="background: var(--bg-main); padding: 12px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                    <strong style="color: var(--color-burgundy); display: block; margin-bottom: 4px;">3. Release Settlement</strong>
                    Once 3/3 checks pass, escrow unlocks. Funds are marked <code>RELEASED</code> and credited to the creator wallet.
                </div>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
