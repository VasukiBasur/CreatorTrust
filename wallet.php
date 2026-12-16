<?php
/**
 * CreatorTrust — Unified Wallet Page (Creator & Brand)
 * Uses existing users.simulated_balance + escrow_transactions + settlements + creator_withdrawals + wallet_transactions.
 * All money movements remain strictly simulated for academic prototype demonstration.
 */

$pageTitle = 'My Wallet & Transactions — CreatorTrust';
$activePage = 'wallet';

require_once __DIR__ . '/includes/wallet_handler.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/WalletBankService.php';

$user = Auth::user();
$role = strtolower((string)($user['role'] ?? 'creator'));
$uid = (int)($user['id'] ?? 0);

if (!in_array($role, ['creator', 'brand'], true)) {
    header('Location: ' . BASE_URL . '/admin.php');
    exit;
}

$csrfToken = Auth::csrfToken();
$wallet = WalletBankService::getWalletDashboardData($uid, $role);
$availBal = (float)($wallet['available_balance'] ?? 0.0);
$lockedBal = (float)($wallet['pending_locked_earnings'] ?? 0.0);
$lockedItems = $wallet['locked_items'] ?? [];
$bankAccounts = $wallet['bank_accounts'] ?? [];
$primaryBank = $wallet['primary_bank'] ?? null;
$txHistory = $wallet['transactions'] ?? [];

$wFlash = $_SESSION['ct_wallet_flash'] ?? null;
if (isset($_SESSION['ct_wallet_flash'])) {
    unset($_SESSION['ct_wallet_flash']);
}
if (empty($_SESSION['ct_wallet_nonce'])) {
    $_SESSION['ct_wallet_nonce'] = 'wtn_' . $uid . '_' . bin2hex(random_bytes(8));
}
$walletIdemToken = (string)$_SESSION['ct_wallet_nonce'];
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <div class="ct-wb-page-wrap">
            <?php if (!empty($wFlash)): ?>
            <div class="ct-wb-flash <?= ($wFlash['type'] ?? 'success') === 'error' ? 'is-error' : 'is-success' ?>" role="status">
                <span><?= htmlspecialchars((string)($wFlash['text'] ?? '')) ?></span>
            </div>
            <?php endif; ?>

            <div class="ct-wb-breadcrumb-bar">
                <div>
                    <div class="ct-wb-pill-row">
                        <span class="ct-wb-pill navy"><?= $role === 'brand' ? 'Brand Sponsor Wallet' : 'Creator Earnings Wallet' ?></span>
                        <span class="ct-wb-pill gold">Simulated Prototype Ledger</span>
                    </div>
                    <h1 style="margin:4px 0 0;font-size:1.5rem;font-weight:800;color:var(--crt-navy, var(--brd-navy, #061A38));">
                        CreatorTrust Wallet
                    </h1>
                    <p style="margin:4px 0 0;font-size:0.86rem;color:var(--text-secondary, #64748B);">
                        <?= $role === 'brand'
                            ? 'Add simulated wallet funds, monitor escrow commitments, and withdraw uncommitted balance to a linked bank account.'
                            : 'View your withdrawable balance, released milestone earnings, pending escrow, and transfer available funds to a saved bank account.' ?>
                    </p>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="<?= BASE_URL ?>/bank_accounts.php" class="ct-wb-btn-outline">Manage Bank Accounts (<?= count($bankAccounts) ?>)</a>
                    <a href="<?= BASE_URL ?>/<?= $role === 'brand' ? 'brand.php?tab=escrow' : 'escrow.php' ?>" class="ct-wb-btn-navy">
                        <?= $role === 'brand' ? 'Escrow & Payments' : 'Earnings & Escrow' ?>
                    </a>
                </div>
            </div>

            <!-- Primary Wallet Hero Balance Card -->
            <section class="ct-wallet-hero" aria-label="Available Wallet Balance">
                <div class="ct-wallet-hero-left">
                    <div class="ct-wallet-eyebrow">AVAILABLE WALLET BALANCE</div>
                    <div class="ct-wallet-balance" id="ctWalletAvailDisplay"><?= formatINR($availBal) ?></div>
                    <div class="ct-wallet-hero-meta">
                        <?php if ($primaryBank): ?>
                        <span class="ct-wallet-bank-chip">
                            Primary Bank: <strong><?= htmlspecialchars($primaryBank['bank_name'] . ' • ' . $primaryBank['account_masked']) ?></strong>
                        </span>
                        <?php else: ?>
                        <span class="ct-wallet-bank-chip warn">
                            No saved bank account yet &mdash; <a href="<?= BASE_URL ?>/bank_accounts.php" style="color:inherit;text-decoration:underline;font-weight:700;">Link Bank Account</a>
                        </span>
                        <?php endif; ?>
                        <span class="ct-wallet-proto-note">Simulated wallet &amp; bank transfers only (academic prototype — no real money moved).</span>
                    </div>
                </div>
                <div class="ct-wallet-hero-actions">
                    <?php if ($role === 'brand'): ?>
                    <button type="button" class="ct-wb-btn-gold" id="ctOpenAddMoneyBtn" onclick="ctOpenAddMoneyModal()">
                        + Add Money
                    </button>
                    <?php endif; ?>

                    <?php if ($availBal > 0 && !empty($bankAccounts)): ?>
                    <button type="button" class="ct-wb-btn-white" id="ctOpenWithdrawBankBtn" onclick="ctOpenWalletWithdrawModal()">
                        Withdraw to Bank
                    </button>
                    <?php elseif ($availBal > 0 && empty($bankAccounts)): ?>
                    <a href="<?= BASE_URL ?>/bank_accounts.php" class="ct-wb-btn-white" id="ctLinkBankForWithdrawBtn">
                        Link Bank Account to Withdraw
                    </a>
                    <?php else: ?>
                    <button type="button" class="ct-wb-btn-white" id="ctOpenWithdrawBankBtn" disabled aria-disabled="true" style="opacity:0.55;cursor:not-allowed;">
                        Withdraw to Bank
                    </button>
                    <?php endif; ?>
                </div>
            </section>

            <!-- Wallet KPI Summary Strip -->
            <section class="ct-wallet-kpi-grid" aria-label="Wallet Summary Metrics">
                <div class="ct-wb-kpi gold">
                    <span class="ct-wb-kpi-lbl"><?= $role === 'creator' ? 'Available for Withdrawal' : 'Available Wallet Balance' ?></span>
                    <strong class="ct-wb-kpi-val mono" id="ctWalletKpiAvail"><?= formatINR($availBal) ?></strong>
                    <span class="ct-wb-kpi-sub"><?= $role === 'brand' ? 'Uncommitted & ready for escrow or withdrawal' : ($availBal > 0 ? 'Unlocked earnings ready to withdraw' : 'No amount available for withdrawal') ?></span>
                </div>

                <?php if ($role === 'brand'): ?>
                <div class="ct-wb-kpi">
                    <span class="ct-wb-kpi-lbl">Total Money Added</span>
                    <strong class="ct-wb-kpi-val mono"><?= formatINR((float)$wallet['total_money_added']) ?></strong>
                    <span class="ct-wb-kpi-sub">Cumulative simulated wallet top-ups</span>
                </div>
                <div class="ct-wb-kpi blue">
                    <span class="ct-wb-kpi-lbl">Total Escrow Funds Held</span>
                    <strong class="ct-wb-kpi-val mono"><?= formatINR((float)$wallet['total_escrow_held']) ?></strong>
                    <span class="ct-wb-kpi-sub">Locked in active campaigns (cannot be withdrawn)</span>
                </div>
                <?php else: ?>
                <div class="ct-wb-kpi amber">
                    <span class="ct-wb-kpi-lbl">Pending / Locked Earnings</span>
                    <strong class="ct-wb-kpi-val mono" id="ctWalletKpiLocked"><?= formatINR($lockedBal) ?></strong>
                    <span class="ct-wb-kpi-sub">
                        <?php if ($lockedBal > 0): ?>
                        <span class="ct-locked-badge">Locked – Awaiting Content Approval</span>
                        <?php else: ?>
                        Pending Earnings awaiting Brand content approval
                        <?php endif; ?>
                    </span>
                </div>
                <div class="ct-wb-kpi green">
                    <span class="ct-wb-kpi-lbl">Total Amount Earned</span>
                    <strong class="ct-wb-kpi-val mono"><?= formatINR((float)$wallet['total_earned']) ?></strong>
                    <span class="ct-wb-kpi-sub">Cumulative released campaign payouts</span>
                </div>
                <div class="ct-wb-kpi blue">
                    <span class="ct-wb-kpi-lbl">Pending Escrow Held</span>
                    <strong class="ct-wb-kpi-val mono"><?= formatINR((float)$wallet['total_escrow_held']) ?></strong>
                    <span class="ct-wb-kpi-sub">Locked until approval / retention checks pass</span>
                </div>
                <?php endif; ?>

                <div class="ct-wb-kpi">
                    <span class="ct-wb-kpi-lbl">Total Amount Withdrawn</span>
                    <strong class="ct-wb-kpi-val mono"><?= formatINR((float)$wallet['total_withdrawn']) ?></strong>
                    <span class="ct-wb-kpi-sub">Transferred to saved bank accounts</span>
                </div>

                <div class="ct-wb-kpi">
                    <span class="ct-wb-kpi-lbl">Total Transactions</span>
                    <strong class="ct-wb-kpi-val mono"><?= (int)$wallet['total_transactions'] ?></strong>
                    <span class="ct-wb-kpi-sub">Recorded wallet &amp; escrow entries</span>
                </div>
            </section>

            <?php if ($role === 'creator' && $lockedBal > 0): ?>
            <div class="ct-wb-lock-notice" id="ctFirstPayLockNotice" role="status">
                <div>
                    <span class="ct-locked-badge">Locked – Awaiting Content Approval</span>
                    <strong style="margin-left:8px;">Pending Earnings: <span class="mono"><?= formatINR($lockedBal) ?></span></strong>
                    <p style="margin:6px 0 0;font-size:0.84rem;">
                        Your first payment is secured. It will become available for withdrawal after your submitted content is approved by the Brand.
                    </p>
                </div>
            </div>
            <?php endif; ?>

            <!-- Wallet Transaction History -->
            <section class="ct-wb-card" style="margin-top:24px;" aria-label="Wallet Transaction History">
                <div class="ct-wb-card-head">
                    <div>
                        <h2 class="ct-wb-title">Wallet Transaction History</h2>
                        <p class="ct-wb-sub">Complete audit ledger covering Money Added, Escrow Holds, Escrow Releases, Creator Payments, Bank Withdrawals, and Refunds.</p>
                    </div>
                    <div class="ct-wt-filters">
                        <input type="search" id="ctWtSearch" class="ct-wb-input sm" placeholder="Search ref, notes, or bank..." autocomplete="off">
                        <select id="ctWtTypeFilter" class="ct-wb-input sm" aria-label="Filter by Transaction Type">
                            <option value="all">All Types</option>
                            <option value="MONEY_ADDED">Money Added</option>
                            <option value="ESCROW_HOLD">Escrow Hold</option>
                            <option value="ESCROW_RELEASE">Escrow Release</option>
                            <option value="CREATOR_PAYMENT">Creator Payment</option>
                            <option value="BANK_WITHDRAWAL">Bank Withdrawal</option>
                            <option value="REFUND">Refund</option>
                        </select>
                        <select id="ctWtStatusFilter" class="ct-wb-input sm" aria-label="Filter by Status">
                            <option value="all">All Statuses</option>
                            <option value="COMPLETED">Completed</option>
                            <option value="PENDING">Pending</option>
                            <option value="FAILED">Failed</option>
                        </select>
                    </div>
                </div>

                <?php if (empty($txHistory)): ?>
                <div class="ct-wb-empty">
                    <div class="ct-wb-empty-title">No Wallet Transactions Yet</div>
                    <p class="ct-wb-empty-sub">Your wallet deposits, escrow holds/releases, payouts, and withdrawals will appear here automatically.</p>
                </div>
                <?php else: ?>
                <div class="ct-wb-table-wrap">
                    <table class="ct-wb-table" id="ctWalletTxTable">
                        <thead>
                            <tr>
                                <th>Transaction Reference</th>
                                <th>Transaction Type</th>
                                <th>Amount</th>
                                <th>Date &amp; Time</th>
                                <th>Payment Method</th>
                                <th>Bank Account</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($txHistory as $tx):
                                $isCredit = ($tx['direction'] ?? 'CREDIT') === 'CREDIT';
                                $stCode = strtoupper((string)($tx['status'] ?? 'COMPLETED'));
                                $stCls = $stCode === 'COMPLETED' ? 'completed' : ($stCode === 'FAILED' ? 'failed' : 'pending');
                                $typeCode = strtoupper((string)($tx['type_code'] ?? ''));
                                $searchBlob = strtolower($tx['reference_code'] . ' ' . $tx['type_label'] . ' ' . $tx['payment_method_label'] . ' ' . $tx['bank_masked'] . ' ' . ($tx['campaign_title'] ?? '') . ' ' . ($tx['notes'] ?? ''));
                            ?>
                            <tr class="ct-wt-row"
                                data-wt-type="<?= htmlspecialchars($typeCode) ?>"
                                data-wt-status="<?= htmlspecialchars($stCode) ?>"
                                data-wt-search="<?= htmlspecialchars($searchBlob) ?>">
                                <td>
                                    <div class="mono" style="font-weight:800;"><?= htmlspecialchars($tx['reference_code']) ?></div>
                                    <?php if (!empty($tx['notes'])): ?>
                                    <div style="font-size:0.74rem;color:var(--crt-muted, #64748B);margin-top:2px;max-width:280px;"><?= htmlspecialchars($tx['notes']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="ct-wt-type-pill <?= strtolower(str_replace('_', '-', $typeCode)) ?>">
                                        <?= htmlspecialchars($tx['type_label']) ?>
                                    </span>
                                </td>
                                <td class="mono <?= $isCredit ? 'ct-wt-amt-credit' : 'ct-wt-amt-debit' ?>" style="font-weight:800;white-space:nowrap;">
                                    <?= $isCredit ? '+' : '-' ?><?= formatINR((float)$tx['amount']) ?>
                                </td>
                                <td class="mono" style="font-size:0.79rem;color:var(--crt-muted, #64748B);">
                                    <?= !empty($tx['created_at']) ? date('M d, Y H:i', strtotime((string)$tx['created_at'])) : '—' ?>
                                </td>
                                <td style="font-size:0.82rem;"><?= htmlspecialchars($tx['payment_method_label']) ?></td>
                                <td class="mono" style="font-size:0.8rem;"><?= htmlspecialchars($tx['bank_masked'] ?: '—') ?></td>
                                <td>
                                    <span class="ct-wt-status-pill <?= $stCls ?>"><?= htmlspecialchars($tx['status_label']) ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div id="ctWtEmptyFilter" class="ct-wb-empty" hidden>
                        <div class="ct-wb-empty-title">No Matching Transactions</div>
                        <p class="ct-wb-empty-sub">Adjust your search query or filters to see transactions.</p>
                    </div>
                </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</div>

<?php if ($role === 'brand'): ?>
<!-- Brand Add Money Modal -->
<div id="ctAddMoneyBackdrop" class="ct-wb-modal-backdrop" hidden role="dialog" aria-modal="true" aria-labelledby="ctAddMoneyTitle">
    <div class="ct-wb-modal" style="max-width:490px;">
        <div class="ct-wb-modal-head">
            <h3 id="ctAddMoneyTitle">Add Money to Brand Wallet (Simulated)</h3>
            <button type="button" class="ct-wb-modal-close" onclick="ctCloseWalletModals()" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>/wallet.php" id="ctAddMoneyForm" class="ct-wb-modal-body" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="wallet_action" value="brand_add_money">
            <input type="hidden" name="wallet_idempotency_key" value="<?= htmlspecialchars($walletIdemToken) ?>">

            <div class="ct-wb-note-banner">
                Simulated prototype top-up: credited immediately to your Brand wallet balance for campaign escrow funding. No real money or bank gateway charge is performed.
            </div>

            <div id="ctAddMoneyErr" class="ct-wb-inline-err" hidden></div>

            <div id="ctAddMoneyStep1">
                <label class="ct-wb-label" for="ctAddMoneyAmount">Top-Up Amount (INR ₹) *</label>
                <input type="number" id="ctAddMoneyAmount" name="amount" class="ct-wb-input mono" step="0.01" min="1" max="10000000" value="10000.00" required>

                <div class="ct-wb-preset-row">
                    <?php foreach ([5000, 10000, 25000, 50000] as $preset): ?>
                    <button type="button" class="ct-wb-preset-chip" onclick="ctSetAddMoneyPreset(<?= $preset ?>)">+<?= formatINR((float)$preset) ?></button>
                    <?php endforeach; ?>
                </div>

                <div style="margin-top:12px;">
                    <label class="ct-wb-label" for="ctAddMoneyMethod">Simulated Payment Method</label>
                    <select id="ctAddMoneyMethod" name="payment_method" class="ct-wb-input">
                        <option value="UPI_SIMULATED">UPI (Simulated Prototype)</option>
                        <option value="CARD_SIMULATED">Debit / Credit Card (Simulated Prototype)</option>
                        <option value="NETBANKING_SIMULATED">Net Banking (Simulated Prototype)</option>
                    </select>
                </div>

                <div class="ct-wb-modal-foot">
                    <button type="button" class="ct-wb-btn-outline" onclick="ctCloseWalletModals()">Cancel</button>
                    <button type="button" class="ct-wb-btn-gold" id="ctAddMoneyReviewBtn" onclick="ctReviewAddMoney()">Continue to Confirmation</button>
                </div>
            </div>

            <div id="ctAddMoneyStep2" hidden>
                <div class="ct-wb-confirm-box">
                    <div class="ct-wb-confirm-row"><span>Simulated Deposit Amount</span><strong id="ctConfirmAddAmt" class="mono"></strong></div>
                    <div class="ct-wb-confirm-row"><span>Payment Channel</span><strong id="ctConfirmAddMethod"></strong></div>
                    <div class="ct-wb-confirm-row"><span>Current Wallet Balance</span><strong class="mono"><?= formatINR($availBal) ?></strong></div>
                </div>
                <p style="font-size:0.8rem;color:var(--crt-muted, #64748B);margin:0 0 14px;">
                    Confirm simulated wallet credit? Duplicate submissions with this session token are automatically blocked.
                </p>
                <div class="ct-wb-modal-foot">
                    <button type="button" class="ct-wb-btn-outline" onclick="ctResetAddMoneyStep()">Back</button>
                    <button type="submit" class="ct-wb-btn-gold" id="ctConfirmAddMoneySubmit">Confirm Add Money</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Withdraw to Bank Modal (Creator & Brand) -->
<div id="ctWithdrawBankBackdrop" class="ct-wb-modal-backdrop" hidden role="dialog" aria-modal="true" aria-labelledby="ctWdBankTitle">
    <div class="ct-wb-modal" style="max-width:510px;">
        <div class="ct-wb-modal-head">
            <h3 id="ctWdBankTitle">Withdraw to Bank (Simulated)</h3>
            <button type="button" class="ct-wb-modal-close" onclick="ctCloseWalletModals()" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>/wallet.php" id="ctWalletWithdrawForm" class="ct-wb-modal-body" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="wallet_action" value="<?= $role === 'brand' ? 'brand_withdraw_bank' : 'creator_withdraw_bank' ?>">
            <input type="hidden" name="wallet_idempotency_key" value="<?= htmlspecialchars($walletIdemToken) ?>">

            <div class="ct-wb-note-banner">
                Available Wallet Balance: <strong class="mono"><?= formatINR($availBal) ?></strong>.
                <?= $role === 'brand'
                    ? 'Active held escrow funds (' . formatINR((float)$wallet['total_escrow_held']) . ') remain locked and cannot be withdrawn.'
                    : 'Only released campaign payouts in your Available Wallet Balance can be withdrawn (unreleased escrow stays locked).' ?>
            </div>

            <div id="ctWdBankErr" class="ct-wb-inline-err" hidden></div>

            <div id="ctWdBankStep1">
                <div>
                    <label class="ct-wb-label" for="ctWdBankAmount">Withdrawal Amount (INR ₹) *</label>
                    <input type="number"
                           id="ctWdBankAmount"
                           name="amount"
                           class="ct-wb-input mono"
                           step="0.01"
                           min="0.01"
                           max="<?= number_format($availBal, 2, '.', '') ?>"
                           value="<?= number_format($availBal, 2, '.', '') ?>"
                           required>
                </div>

                <div style="margin-top:12px;">
                    <label class="ct-wb-label" for="ctWdBankSelect">Select Saved Bank Account *</label>
                    <?php if (empty($bankAccounts)): ?>
                    <div class="ct-wb-inline-err">No saved bank account found. <a href="<?= BASE_URL ?>/bank_accounts.php" style="color:inherit;text-decoration:underline;">Add a bank account first</a>.</div>
                    <?php else: ?>
                    <select id="ctWdBankSelect" name="bank_account_id" class="ct-wb-input" required>
                        <?php foreach ($bankAccounts as $bk): ?>
                        <option value="<?= (int)$bk['id'] ?>"
                                data-bank-label="<?= htmlspecialchars($bk['bank_name'] . ' • ' . $bk['account_masked'] . ' (' . ucfirst(strtolower($bk['account_type'])) . ', ' . $bk['ifsc_code'] . ')') ?>"
                                <?= !empty($bk['is_primary']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($bk['bank_name'] . ' • ' . $bk['account_masked'] . ' (' . ucfirst(strtolower($bk['account_type'])) . ')' . (!empty($bk['is_primary']) ? ' [Primary]' : '')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                </div>

                <div class="ct-wb-modal-foot">
                    <button type="button" class="ct-wb-btn-outline" onclick="ctCloseWalletModals()">Cancel</button>
                    <button type="button" class="ct-wb-btn-gold" id="ctWdBankReviewBtn" onclick="ctReviewWalletWithdraw()" <?= empty($bankAccounts) || $availBal <= 0 ? 'disabled' : '' ?>>
                        Review &amp; Confirm
                    </button>
                </div>
            </div>

            <div id="ctWdBankStep2" hidden>
                <div class="ct-wb-confirm-box">
                    <div class="ct-wb-confirm-row"><span>Withdrawal Amount</span><strong id="ctConfirmWdAmt" class="mono"></strong></div>
                    <div class="ct-wb-confirm-row"><span>Destination Bank (Masked)</span><strong id="ctConfirmWdBank"></strong></div>
                    <div class="ct-wb-confirm-row"><span>Transfer Mode</span><strong>Simulated Bank Payout</strong></div>
                </div>
                <p style="font-size:0.8rem;color:var(--crt-muted, #64748B);margin:0 0 14px;">
                    This is a simulated prototype withdrawal. No real banking API transfer will occur. Confirm deduction from your available wallet balance?
                </p>
                <div class="ct-wb-modal-foot">
                    <button type="button" class="ct-wb-btn-outline" onclick="ctResetWithdrawStep()">Back</button>
                    <button type="submit" class="ct-wb-btn-gold" id="ctConfirmWdBankSubmit">Confirm Withdrawal</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var availMax = <?= json_encode(round($availBal, 2)) ?>;

    window.ctCloseWalletModals = function () {
        var am = document.getElementById('ctAddMoneyBackdrop');
        var wd = document.getElementById('ctWithdrawBankBackdrop');
        if (am) am.hidden = true;
        if (wd) wd.hidden = true;
    };

    window.ctOpenAddMoneyModal = function () {
        window.ctCloseWalletModals();
        window.ctResetAddMoneyStep();
        var am = document.getElementById('ctAddMoneyBackdrop');
        if (am) am.hidden = false;
    };

    window.ctSetAddMoneyPreset = function (amt) {
        var inp = document.getElementById('ctAddMoneyAmount');
        if (inp) inp.value = Number(amt).toFixed(2);
    };

    window.ctResetAddMoneyStep = function () {
        var s1 = document.getElementById('ctAddMoneyStep1');
        var s2 = document.getElementById('ctAddMoneyStep2');
        var err = document.getElementById('ctAddMoneyErr');
        if (s1) s1.hidden = false;
        if (s2) s2.hidden = true;
        if (err) err.hidden = true;
    };

    window.ctReviewAddMoney = function () {
        var inp = document.getElementById('ctAddMoneyAmount');
        var sel = document.getElementById('ctAddMoneyMethod');
        var err = document.getElementById('ctAddMoneyErr');
        var val = parseFloat(inp ? inp.value : '0');
        if (!Number.isFinite(val) || val <= 0 || val > 10000000) {
            if (err) { err.textContent = 'Please enter a valid deposit amount between ₹1.00 and ₹1,00,00,000.00.'; err.hidden = false; }
            return;
        }
        if (err) err.hidden = true;
        document.getElementById('ctConfirmAddAmt').textContent = '₹' + val.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        document.getElementById('ctConfirmAddMethod').textContent = sel ? sel.options[sel.selectedIndex].text : 'UPI (Simulated)';
        document.getElementById('ctAddMoneyStep1').hidden = true;
        document.getElementById('ctAddMoneyStep2').hidden = false;
    };

    window.ctOpenWalletWithdrawModal = function () {
        window.ctCloseWalletModals();
        window.ctResetWithdrawStep();
        var wd = document.getElementById('ctWithdrawBankBackdrop');
        if (wd) wd.hidden = false;
    };

    window.ctResetWithdrawStep = function () {
        var s1 = document.getElementById('ctWdBankStep1');
        var s2 = document.getElementById('ctWdBankStep2');
        var err = document.getElementById('ctWdBankErr');
        if (s1) s1.hidden = false;
        if (s2) s2.hidden = true;
        if (err) err.hidden = true;
    };

    window.ctReviewWalletWithdraw = function () {
        var inp = document.getElementById('ctWdBankAmount');
        var sel = document.getElementById('ctWdBankSelect');
        var err = document.getElementById('ctWdBankErr');
        var val = parseFloat(inp ? inp.value : '0');
        if (!Number.isFinite(val) || val <= 0) {
            if (err) { err.textContent = 'Please enter a valid withdrawal amount greater than ₹0.00.'; err.hidden = false; }
            return;
        }
        if (val > availMax + 0.001) {
            if (err) { err.textContent = 'Amount exceeds available wallet balance (₹' + availMax.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '). Locked escrow funds cannot be withdrawn.'; err.hidden = false; }
            return;
        }
        if (!sel || !sel.value) {
            if (err) { err.textContent = 'Please select a saved bank account.'; err.hidden = false; }
            return;
        }
        if (err) err.hidden = true;
        var opt = sel.options[sel.selectedIndex];
        document.getElementById('ctConfirmWdAmt').textContent = '₹' + val.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        document.getElementById('ctConfirmWdBank').textContent = (opt && opt.getAttribute('data-bank-label')) || opt.text;
        document.getElementById('ctWdBankStep1').hidden = true;
        document.getElementById('ctWdBankStep2').hidden = false;
    };

    var addForm = document.getElementById('ctAddMoneyForm');
    if (addForm) {
        addForm.addEventListener('submit', function () {
            var b = document.getElementById('ctConfirmAddMoneySubmit');
            if (b) { b.disabled = true; b.textContent = 'Processing...'; }
        });
    }
    var wdForm = document.getElementById('ctWalletWithdrawForm');
    if (wdForm) {
        wdForm.addEventListener('submit', function () {
            var b = document.getElementById('ctConfirmWdBankSubmit');
            if (b) { b.disabled = true; b.textContent = 'Processing...'; }
        });
    }

    // Transaction history live search + filter
    function applyWtFilters() {
        var q = ((document.getElementById('ctWtSearch') || {}).value || '').toLowerCase().trim();
        var tp = (document.getElementById('ctWtTypeFilter') || {}).value || 'all';
        var st = (document.getElementById('ctWtStatusFilter') || {}).value || 'all';
        var rows = document.querySelectorAll('.ct-wt-row');
        var shown = 0;
        rows.forEach(function (r) {
            var ok = true;
            if (tp !== 'all' && r.getAttribute('data-wt-type') !== tp) ok = false;
            if (st !== 'all' && r.getAttribute('data-wt-status') !== st) ok = false;
            if (q && (r.getAttribute('data-wt-search') || '').indexOf(q) === -1) ok = false;
            r.hidden = !ok;
            if (ok) shown++;
        });
        var empty = document.getElementById('ctWtEmptyFilter');
        if (empty) empty.hidden = shown > 0 || rows.length === 0;
    }
    ['ctWtSearch', 'ctWtTypeFilter', 'ctWtStatusFilter'].forEach(function (fid) {
        var el = document.getElementById(fid);
        if (el) {
            el.addEventListener('input', applyWtFilters);
            el.addEventListener('change', applyWtFilters);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') window.ctCloseWalletModals();
    });
    ['ctAddMoneyBackdrop', 'ctWithdrawBankBackdrop'].forEach(function (bid) {
        var el = document.getElementById(bid);
        if (el) el.addEventListener('click', function (e) { if (e.target === el) window.ctCloseWalletModals(); });
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
