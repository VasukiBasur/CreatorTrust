<?php
/**
 * CreatorTrust — Reusable Creator Wallet, Withdraw Amount Modal & Withdrawal History Section
 * Rendered in both Creator Overview (dashboard.php) and Creator Finance (escrow.php).
 */

require_once __DIR__ . '/../services/WalletBankService.php';
$wdCreatorId = (int)($user['id'] ?? 0);
$wdBaseUrl = defined('BASE_URL') ? BASE_URL : '';
$wdSummary = $wdSummary ?? DemoDataService::getCreatorWithdrawalSummary($wdCreatorId);
$wdBanks = WalletBankService::getUserBankAccounts($wdCreatorId);
$availForWd = (float)($wdSummary['available_for_withdrawal'] ?? 0.0);
$pendingLockedWd = (float)($wdSummary['pending_locked_earnings'] ?? 0.0);
$totEarnedWd = (float)($wdSummary['total_amount_earned'] ?? 0.0);
$totWithdrawnWd = (float)($wdSummary['total_amount_withdrawn'] ?? 0.0);
$pendEscrowWd = (float)($wdSummary['pending_escrow_amount'] ?? 0.0);
$unwdItems = $wdSummary['unwithdrawn_items'] ?? [];
$wdHistory = $wdSummary['withdrawals'] ?? [];
$wdCsrf = $csrfToken ?? Auth::csrfToken();
$wdPostTarget = $wdPostTarget ?? ($wdBaseUrl . '/escrow.php#crt-withdrawal-section');
$wdFlash = $_SESSION['crt_wd_flash'] ?? null;
if (isset($_SESSION['crt_wd_flash'])) {
    unset($_SESSION['crt_wd_flash']);
}
if (empty($_SESSION['crt_wd_nonce'])) {
    $_SESSION['crt_wd_nonce'] = 'wdn_' . $wdCreatorId . '_' . bin2hex(random_bytes(8));
}
$wdIdemToken = (string)$_SESSION['crt_wd_nonce'];
?>

<section id="crt-withdrawal-section" class="crt-panel" style="margin-bottom:24px;" aria-label="Creator Wallet and Withdrawal Center">
    <?php if (!empty($wdFlash)): ?>
    <div class="crt-flash-banner <?= ($wdFlash['type'] ?? 'success') === 'error' ? 'error' : 'success' ?>" role="status" style="margin-bottom:16px;padding:12px 16px;border-radius:12px;border:1px solid <?= ($wdFlash['type'] ?? 'success') === 'error' ? '#FCA5A5' : '#86EFAC' ?>;background:<?= ($wdFlash['type'] ?? 'success') === 'error' ? '#FEF2F2' : '#ECFDF5' ?>;color:<?= ($wdFlash['type'] ?? 'success') === 'error' ? '#991B1B' : '#065F46' ?>;font-size:0.86rem;font-weight:600;">
        <?= htmlspecialchars((string)($wdFlash['text'] ?? '')) ?>
    </div>
    <?php endif; ?>

    <div class="crt-panel-head" style="margin-bottom:16px;align-items:center;gap:14px;flex-wrap:wrap;">
        <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="crt-emoji-badge gold">💳 Creator Wallet</span>
                <span class="crt-emoji-badge green">🛡️ Simulated Payouts</span>
            </div>
            <h2 style="margin:0;font-size:1.15rem;">Wallet Balance &amp; Earnings Withdrawal</h2>
            <p style="margin:3px 0 0;">Withdraw released collaboration earnings once approved by Brand Sponsors. Held escrow cannot be withdrawn until released.</p>
        </div>
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;">
            <?php if ($availForWd > 0): ?>
            <button type="button"
                    id="crtOpenWithdrawBtn"
                    class="crt-btn-gold"
                    style="min-height:42px;padding:10px 20px;font-weight:800;font-size:0.9rem;box-shadow:0 6px 16px rgba(242,183,5,0.28);"
                    onclick="window.crtOpenModal && window.crtOpenModal('crtWithdrawModal')">
                💸 Withdraw Amount (<?= formatINR($availForWd) ?>)
            </button>
            <?php else: ?>
            <button type="button"
                    id="crtOpenWithdrawBtn"
                    class="crt-btn-outline"
                    disabled
                    aria-disabled="true"
                    style="min-height:42px;padding:10px 20px;opacity:0.58;cursor:not-allowed;">
                💸 Withdraw Amount
            </button>
            <span style="font-size:0.78rem;color:var(--crt-muted);font-weight:600;">
                <?= $pendingLockedWd > 0 ? 'Locked – Awaiting Content Approval' : 'No amount available for withdrawal' ?>
            </span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($pendingLockedWd > 0): ?>
    <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:#FFFBEB;border:1px solid #FDE68A;color:#92400E;font-size:0.84rem;" id="crtFirstPayLockedBanner">
        <span style="display:inline-block;padding:2px 9px;border-radius:999px;background:#FDE68A;color:#78350F;font-size:0.72rem;font-weight:800;margin-right:8px;">Locked – Awaiting Content Approval</span>
        <strong>Pending Earnings: <?= formatINR($pendingLockedWd) ?></strong> &mdash;
        Your first payment is secured. It will become available for withdrawal after your submitted content is approved by the Brand.
    </div>
    <?php endif; ?>

    <div class="crt-kpi-grid" style="margin-bottom:20px;">
        <div class="crt-kpi-card gold-accent">
            <div class="crt-kpi-top">
                <span class="crt-kpi-label">Available for Withdrawal</span>
                <div class="crt-kpi-icon gold" style="font-size:1.05rem;">₹</div>
            </div>
            <div>
                <div class="crt-kpi-value" id="crtValAvailWithdraw"><?= formatINR($availForWd) ?></div>
                <div class="crt-kpi-sub"><?= $availForWd > 0 ? 'Ready for instant simulated withdrawal' : 'No amount available for withdrawal' ?></div>
            </div>
        </div>

        <div class="crt-kpi-card">
            <div class="crt-kpi-top">
                <span class="crt-kpi-label">Pending / Locked Earnings</span>
                <div class="crt-kpi-icon">🔒</div>
            </div>
            <div>
                <div class="crt-kpi-value" id="crtValLockedEarnings"><?= formatINR($pendingLockedWd) ?></div>
                <div class="crt-kpi-sub"><?= $pendingLockedWd > 0 ? 'Locked – Awaiting Content Approval' : 'Pending Earnings awaiting approval' ?></div>
            </div>
        </div>

        <div class="crt-kpi-card">
            <div class="crt-kpi-top">
                <span class="crt-kpi-label">Total Amount Earned</span>
                <div class="crt-kpi-icon">💰</div>
            </div>
            <div>
                <div class="crt-kpi-value" id="crtValTotalEarned"><?= formatINR($totEarnedWd) ?></div>
                <div class="crt-kpi-sub">Cumulative released payouts settled</div>
            </div>
        </div>

        <div class="crt-kpi-card">
            <div class="crt-kpi-top">
                <span class="crt-kpi-label">Total Amount Withdrawn</span>
                <div class="crt-kpi-icon">✓</div>
            </div>
            <div>
                <div class="crt-kpi-value" id="crtValTotalWithdrawn"><?= formatINR($totWithdrawnWd) ?></div>
                <div class="crt-kpi-sub"><?= count($wdHistory) ?> completed withdrawal(s)</div>
            </div>
        </div>

        <div class="crt-kpi-card">
            <div class="crt-kpi-top">
                <span class="crt-kpi-label">Pending Escrow Amount</span>
                <div class="crt-kpi-icon">🛡️</div>
            </div>
            <div>
                <div class="crt-kpi-value" id="crtValPendingEscrow"><?= formatINR($pendEscrowWd) ?></div>
                <div class="crt-kpi-sub">Unreleased funds locked in active escrow</div>
            </div>
        </div>
    </div>

    <!-- Withdrawal History -->
    <div style="border-top:1px solid var(--crt-border-soft, rgba(148,163,184,0.22));padding-top:18px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
                <h3 style="margin:0;font-size:1rem;color:var(--crt-navy);">Withdrawal History</h3>
                <p style="margin:2px 0 0;font-size:0.8rem;color:var(--crt-muted);">Detailed audit trail of your withdrawn first &amp; second stage earnings</p>
            </div>
            <span class="crt-status-badge <?= !empty($wdHistory) ? 'settled' : 'held' ?>"><?= count($wdHistory) ?> Withdrawals</span>
        </div>

        <?php if (empty($wdHistory)): ?>
        <div style="padding:20px;text-align:center;border-radius:12px;border:1px dashed var(--crt-border, #CBD5E1);font-size:0.84rem;color:var(--crt-muted);">
            No withdrawals recorded yet. Released campaign earnings can be withdrawn using the <strong>Withdraw Amount</strong> button above.
        </div>
        <?php else: ?>
        <div class="crt-table-scroll">
            <table class="crt-data-table" style="font-size:0.82rem;">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Campaign Name</th>
                        <th>Payment Stage</th>
                        <th>Withdrawal Amount</th>
                        <th>Withdrawal Date</th>
                        <th>Transaction Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($wdHistory as $wdRow):
                        $wSt = strtoupper((string)($wdRow['status'] ?? 'COMPLETED'));
                        $wBadgeCls = $wSt === 'COMPLETED' ? 'settled' : ($wSt === 'FAILED' ? 'failed' : 'pending');
                    ?>
                    <tr>
                        <td style="font-family:var(--font-mono);font-weight:700;">
                            <?= htmlspecialchars((string)($wdRow['reference_code'] ?? ('WD-' . $wdRow['id']))) ?>
                            <?php if (!empty($wdRow['bank_summary'])): ?>
                            <div style="font-size:0.7rem;color:var(--crt-muted);font-weight:600;"><?= htmlspecialchars((string)$wdRow['bank_summary']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-weight:700;color:var(--crt-navy);">
                            <?php if (!empty($wdRow['campaign_id'])): ?>
                            <a href="<?= $wdBaseUrl ?>/contracts.php?id=<?= (int)$wdRow['campaign_id'] ?>" style="color:inherit;text-decoration:none;"><?= htmlspecialchars((string)$wdRow['campaign_name']) ?></a>
                            <?php else: ?>
                            <?= htmlspecialchars((string)($wdRow['campaign_name'] ?? 'Creator Wallet Balance')) ?>
                            <?php endif; ?>
                        </td>
                        <td><span class="crt-status-badge held"><?= htmlspecialchars((string)($wdRow['payment_stage'] ?? 'Released Payout')) ?></span></td>
                        <td style="font-family:var(--font-mono);font-weight:800;color:var(--crt-navy);"><?= formatINR((float)($wdRow['amount'] ?? 0)) ?></td>
                        <td style="font-size:0.78rem;color:var(--crt-muted);"><?= !empty($wdRow['withdrawn_at']) ? date('M d, Y H:i', strtotime((string)$wdRow['withdrawn_at'])) : '—' ?></td>
                        <td><span class="crt-status-badge <?= htmlspecialchars($wBadgeCls) ?>"><?= htmlspecialchars($wSt) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</section>

<!-- Withdrawal Confirmation Modal -->
<div id="crtWithdrawModal" class="crt-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="crtWithdrawModalTitle">
    <div class="crt-modal" style="max-width:520px;">
        <div class="crt-modal-head">
            <h3 id="crtWithdrawModalTitle">Confirm Simulated Withdrawal</h3>
            <button type="button" class="crt-modal-close" data-crt-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="crt-modal-body">
            <div class="crt-detail-box" style="padding:12px 14px;border-radius:12px;margin-bottom:12px;">
                <div class="crt-detail-label">Available for Withdrawal</div>
                <div class="crt-detail-val" style="font-size:1.35rem;font-family:var(--font-mono);color:var(--crt-navy);margin-top:2px;">
                    <?= formatINR($availForWd) ?>
                </div>
                <div style="font-size:0.76rem;color:var(--crt-muted);margin-top:4px;">
                    Simulated prototype withdrawal — no real bank or payment gateway transfer is performed.
                </div>
            </div>

            <?php if (!empty($unwdItems)): ?>
            <div style="margin-bottom:12px;">
                <div style="font-size:0.78rem;font-weight:700;color:var(--crt-navy);margin-bottom:6px;">Released Stages Eligible for Withdrawal</div>
                <div style="display:flex;flex-direction:column;gap:6px;max-height:140px;overflow-y:auto;">
                    <?php foreach ($unwdItems as $uItem): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:7px 10px;border-radius:8px;border:1px solid var(--crt-border-soft, rgba(148,163,184,0.22));font-size:0.78rem;">
                        <div>
                            <strong style="color:var(--crt-navy);"><?= htmlspecialchars($uItem['campaign_title']) ?></strong>
                            <div style="color:var(--crt-muted);font-size:0.72rem;"><?= htmlspecialchars($uItem['payment_stage']) ?></div>
                        </div>
                        <span style="font-family:var(--font-mono);font-weight:700;color:#15803D;"><?= formatINR((float)$uItem['remaining_unwithdrawn']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <form method="POST" action="<?= htmlspecialchars($wdPostTarget) ?>" id="crtWithdrawForm" style="display:flex;flex-direction:column;gap:12px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($wdCsrf) ?>">
                <input type="hidden" name="creator_action" value="withdraw_earnings">
                <input type="hidden" name="withdrawal_idempotency_key" value="<?= htmlspecialchars($wdIdemToken) ?>">

                <div>
                    <label class="form-label" for="crtWithdrawAmountInput">Withdrawal Amount (INR ₹) *</label>
                    <input id="crtWithdrawAmountInput"
                           type="number"
                           name="withdraw_amount"
                           step="0.01"
                           min="0.01"
                           max="<?= number_format($availForWd, 2, '.', '') ?>"
                           value="<?= number_format($availForWd, 2, '.', '') ?>"
                           required
                           class="form-input"
                           style="font-family:var(--font-mono);font-weight:700;">
                    <div id="crtWithdrawInlineError" style="display:none;margin-top:6px;font-size:0.78rem;color:#B91C1C;font-weight:600;"></div>
                </div>

                <div>
                    <label class="form-label" for="crtWithdrawMethodSelect">Simulated Payout Destination</label>
                    <select id="crtWithdrawMethodSelect" name="payout_method" class="form-select">
                        <?php if (!empty($wdBanks)): ?>
                        <option value="BANK_TRANSFER_SIMULATED">Saved Bank Account (Simulated Prototype)</option>
                        <?php endif; ?>
                        <option value="SIMULATED_WALLET">CreatorTrust Simulated Wallet Settlement</option>
                        <option value="UPI_SIMULATED">UPI Payout (Simulated Prototype)</option>
                        <option value="BANK_TRANSFER_SIMULATED">Bank Transfer (Simulated Prototype)</option>
                    </select>
                </div>

                <?php if (!empty($wdBanks)): ?>
                <div>
                    <label class="form-label" for="crtWithdrawBankSelect">Select Saved Bank Account</label>
                    <select id="crtWithdrawBankSelect" name="bank_account_id" class="form-select">
                        <?php foreach ($wdBanks as $wb): ?>
                        <option value="<?= (int)$wb['id'] ?>" <?= !empty($wb['is_primary']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($wb['bank_name'] . ' • ' . $wb['account_masked'] . ' (' . ucfirst(strtolower($wb['account_type'])) . ')' . (!empty($wb['is_primary']) ? ' [Primary]' : '')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                <div style="font-size:0.78rem;color:var(--crt-muted);">
                    No saved bank account linked yet. <a href="<?= $wdBaseUrl ?>/bank_accounts.php" style="color:var(--crt-navy);font-weight:700;text-decoration:underline;">Add a Bank Account</a> or open your <a href="<?= $wdBaseUrl ?>/wallet.php" style="color:var(--crt-navy);font-weight:700;text-decoration:underline;">Wallet</a>.
                </div>
                <?php endif; ?>

                <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px;">
                    <button type="button" class="crt-btn-outline" data-crt-close-modal>Cancel</button>
                    <button type="submit" id="crtConfirmWithdrawBtn" class="crt-btn-gold">Confirm Withdrawal</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('crtWithdrawForm');
    if (!form) return;
    var maxAvail = <?= json_encode(round($availForWd, 2)) ?>;
    var amtInput = document.getElementById('crtWithdrawAmountInput');
    var errBox = document.getElementById('crtWithdrawInlineError');
    var submitBtn = document.getElementById('crtConfirmWithdrawBtn');
    form.addEventListener('submit', function (e) {
        var val = parseFloat(amtInput ? amtInput.value : '0');
        if (!Number.isFinite(val) || val <= 0) {
            e.preventDefault();
            if (errBox) {
                errBox.textContent = 'Please enter a valid withdrawal amount greater than ₹0.00.';
                errBox.style.display = 'block';
            }
            return;
        }
        if (val > maxAvail + 0.001) {
            e.preventDefault();
            if (errBox) {
                errBox.textContent = 'Requested amount exceeds your Available for Withdrawal balance (₹' + maxAvail.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ').';
                errBox.style.display = 'block';
            }
            return;
        }
        if (errBox) errBox.style.display = 'none';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Processing Withdrawal...';
        }
    });
})();
</script>
