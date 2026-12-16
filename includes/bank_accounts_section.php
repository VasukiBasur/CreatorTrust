<?php
/**
 * CreatorTrust — Reusable Bank Accounts Management Section (Creator & Brand)
 * Supports Add, Edit, Delete (custom confirmation modal), and Set Primary Bank Account.
 * All account numbers are masked (XXXX XXXX 4521) and never displayed in plaintext.
 */

require_once __DIR__ . '/../services/WalletBankService.php';

$bkSecUser = $user ?? Auth::user();
$bkSecUid = (int)($bkSecUser['id'] ?? 0);
$bkSecRole = strtolower((string)($bkSecUser['role'] ?? 'creator'));
$bkBaseUrl = defined('BASE_URL') ? BASE_URL : '';
$bkCsrf = $csrfToken ?? Auth::csrfToken();
$bkAccounts = WalletBankService::getUserBankAccounts($bkSecUid);
$bkPostTarget = $bkPostTarget ?? ($bkSecRole === 'brand' ? ($bkBaseUrl . '/brand.php?tab=profile#ct-bank-accounts-section') : ($bkBaseUrl . '/profile.php#ct-bank-accounts-section'));
$bkRedirectRel = $bkRedirectRel ?? ($bkSecRole === 'brand' ? '/brand.php?tab=profile#ct-bank-accounts-section' : '/profile.php#ct-bank-accounts-section');
$bkIsStandalonePage = !empty($bkStandalonePage);

$bkFlash = $_SESSION['ct_bank_flash'] ?? null;
if (isset($_SESSION['ct_bank_flash'])) {
    unset($_SESSION['ct_bank_flash']);
}
?>

<section id="ct-bank-accounts-section" class="ct-wb-card" style="margin-top:24px;" aria-label="Bank Accounts Management">
    <?php if (!empty($bkFlash)): ?>
    <div class="ct-wb-flash <?= ($bkFlash['type'] ?? 'success') === 'error' ? 'is-error' : 'is-success' ?>" role="status">
        <span><?= htmlspecialchars((string)($bkFlash['text'] ?? '')) ?></span>
    </div>
    <?php endif; ?>

    <div class="ct-wb-card-head">
        <div>
            <div class="ct-wb-pill-row">
                <span class="ct-wb-pill navy">Simulated Bank Linking</span>
                <span class="ct-wb-pill gold"><?= count($bkAccounts) ?> Saved Account<?= count($bkAccounts) === 1 ? '' : 's' ?></span>
            </div>
            <h2 class="ct-wb-title">Bank Accounts</h2>
            <p class="ct-wb-sub">
                Manage saved payout &amp; withdrawal bank accounts. Account numbers are masked (<code>XXXX XXXX 4521</code>) and simulated for academic prototype verification — no banking passwords, PINs, CVVs, or OTPs are ever collected or stored.
            </p>
        </div>
        <div class="ct-wb-head-actions">
            <?php if (!$bkIsStandalonePage): ?>
            <a href="<?= $bkBaseUrl ?>/bank_accounts.php" class="ct-wb-btn-outline">Open Bank Accounts</a>
            <?php endif; ?>
            <button type="button" class="ct-wb-btn-gold" id="ctOpenAddBankBtn" onclick="ctOpenBankModal('add')">
                + Add Bank Account
            </button>
        </div>
    </div>

    <?php if (empty($bkAccounts)): ?>
    <div class="ct-wb-empty">
        <div class="ct-wb-empty-title">No Bank Accounts Linked Yet</div>
        <p class="ct-wb-empty-sub">Add a simulated bank account to enable Withdraw to Bank from your Wallet.</p>
        <button type="button" class="ct-wb-btn-navy" onclick="ctOpenBankModal('add')">Add Your First Bank Account</button>
    </div>
    <?php else: ?>
    <div class="ct-bank-grid">
        <?php foreach ($bkAccounts as $bk):
            $bkPayload = json_encode([
                'id' => (int)$bk['id'],
                'bank_name' => (string)$bk['bank_name'],
                'account_holder_name' => (string)$bk['account_holder_name'],
                'account_masked' => (string)$bk['account_masked'],
                'ifsc_code' => (string)$bk['ifsc_code'],
                'registered_mobile' => (string)$bk['registered_mobile'],
                'account_type' => (string)$bk['account_type'],
                'is_primary' => !empty($bk['is_primary']),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $hasPend = !empty($bk['has_pending_withdrawal']);
        ?>
        <article class="ct-bank-item <?= !empty($bk['is_primary']) ? 'is-primary' : '' ?>" data-bank-card-id="<?= (int)$bk['id'] ?>">
            <div class="ct-bank-item-top">
                <div>
                    <div class="ct-bank-name"><?= htmlspecialchars((string)$bk['bank_name']) ?></div>
                    <div class="ct-bank-holder"><?= htmlspecialchars((string)$bk['account_holder_name']) ?></div>
                </div>
                <div class="ct-bank-badges">
                    <?php if (!empty($bk['is_primary'])): ?>
                    <span class="ct-wb-badge primary">Primary Account</span>
                    <?php endif; ?>
                    <span class="ct-wb-badge type"><?= htmlspecialchars(ucfirst(strtolower((string)$bk['account_type']))) ?></span>
                </div>
            </div>

            <div class="ct-bank-meta-grid">
                <div>
                    <span class="ct-bank-meta-lbl">Account Number</span>
                    <strong class="ct-bank-meta-val mono"><?= htmlspecialchars((string)$bk['account_masked']) ?></strong>
                </div>
                <div>
                    <span class="ct-bank-meta-lbl">IFSC Code</span>
                    <strong class="ct-bank-meta-val mono"><?= htmlspecialchars((string)$bk['ifsc_code']) ?></strong>
                </div>
                <div>
                    <span class="ct-bank-meta-lbl">Registered Mobile</span>
                    <strong class="ct-bank-meta-val mono"><?= htmlspecialchars((string)$bk['mobile_masked']) ?></strong>
                </div>
                <div>
                    <span class="ct-bank-meta-lbl">Verification Status</span>
                    <strong class="ct-bank-meta-val verified">Simulated Verified</strong>
                </div>
            </div>

            <div class="ct-bank-actions">
                <?php if (empty($bk['is_primary'])): ?>
                <form method="POST" action="<?= htmlspecialchars($bkPostTarget) ?>" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($bkCsrf) ?>">
                    <input type="hidden" name="bank_action" value="set_primary_bank">
                    <input type="hidden" name="bank_redirect" value="<?= htmlspecialchars($bkRedirectRel) ?>">
                    <input type="hidden" name="bank_account_id" value="<?= (int)$bk['id'] ?>">
                    <button type="submit" class="ct-wb-btn-outline sm" data-set-primary-id="<?= (int)$bk['id'] ?>">Set Primary</button>
                </form>
                <?php endif; ?>

                <button type="button"
                        class="ct-wb-btn-outline sm"
                        data-edit-bank='<?= htmlspecialchars($bkPayload, ENT_QUOTES, 'UTF-8') ?>'
                        onclick="ctOpenBankModal('edit', JSON.parse(this.getAttribute('data-edit-bank')))">
                    Edit
                </button>

                <?php if ($hasPend): ?>
                <button type="button" class="ct-wb-btn-danger sm" disabled title="Cannot delete account with a pending withdrawal">Delete (Pending)</button>
                <?php else: ?>
                <button type="button"
                        class="ct-wb-btn-danger sm"
                        data-del-bank-id="<?= (int)$bk['id'] ?>"
                        data-del-bank-label="<?= htmlspecialchars($bk['bank_name'] . ' (' . $bk['account_masked'] . ')') ?>"
                        onclick="ctOpenBankDeleteModal(<?= (int)$bk['id'] ?>, this.getAttribute('data-del-bank-label'))">
                    Delete
                </button>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- Add / Edit Bank Account Modal -->
<div id="ctBankFormBackdrop" class="ct-wb-modal-backdrop" hidden role="dialog" aria-modal="true" aria-labelledby="ctBankModalTitle">
    <div class="ct-wb-modal" style="max-width:560px;">
        <div class="ct-wb-modal-head">
            <h3 id="ctBankModalTitle">Add Bank Account (Simulated)</h3>
            <button type="button" class="ct-wb-modal-close" onclick="ctCloseBankModals()" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="<?= htmlspecialchars($bkPostTarget) ?>" id="ctBankAccountForm" class="ct-wb-modal-body" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($bkCsrf) ?>">
            <input type="hidden" name="bank_action" id="ctBankActionField" value="add_bank_account">
            <input type="hidden" name="bank_redirect" value="<?= htmlspecialchars($bkRedirectRel) ?>">
            <input type="hidden" name="bank_account_id" id="ctBankIdField" value="">

            <div class="ct-wb-note-banner">
                Simulated academic prototype linking. Full account numbers are masked in the UI; never enter real banking PINs, CVVs, or passwords.
            </div>

            <div id="ctBankFormError" class="ct-wb-inline-err" hidden></div>

            <div class="ct-wb-form-grid">
                <div>
                    <label class="ct-wb-label" for="ctBkName">Bank Name *</label>
                    <input type="text" id="ctBkName" name="bank_name" class="ct-wb-input" required placeholder="e.g. HDFC Bank">
                </div>
                <div>
                    <label class="ct-wb-label" for="ctBkHolder">Account Holder Name *</label>
                    <input type="text" id="ctBkHolder" name="account_holder_name" class="ct-wb-input" required placeholder="Full legal name">
                </div>
            </div>

            <div class="ct-wb-form-grid">
                <div>
                    <label class="ct-wb-label" for="ctBkAcctNo">Account Number <span id="ctBkAcctReqStar">*</span></label>
                    <input type="text" id="ctBkAcctNo" name="account_number" class="ct-wb-input mono" inputmode="numeric" autocomplete="off" placeholder="9–18 digits">
                </div>
                <div>
                    <label class="ct-wb-label" for="ctBkAcctConf">Confirm Account Number <span id="ctBkConfReqStar">*</span></label>
                    <input type="text" id="ctBkAcctConf" name="confirm_account_number" class="ct-wb-input mono" inputmode="numeric" autocomplete="off" placeholder="Re-enter account number">
                </div>
            </div>

            <div class="ct-wb-form-grid">
                <div>
                    <label class="ct-wb-label" for="ctBkIfsc">IFSC Code *</label>
                    <input type="text" id="ctBkIfsc" name="ifsc_code" class="ct-wb-input mono" required maxlength="11" placeholder="e.g. HDFC0001234" style="text-transform:uppercase;">
                </div>
                <div>
                    <label class="ct-wb-label" for="ctBkMobile">Registered Mobile Number *</label>
                    <input type="tel" id="ctBkMobile" name="registered_mobile" class="ct-wb-input mono" required maxlength="14" placeholder="10-digit mobile">
                </div>
            </div>

            <div class="ct-wb-form-grid" style="align-items:center;">
                <div>
                    <label class="ct-wb-label" for="ctBkType">Account Type *</label>
                    <select id="ctBkType" name="account_type" class="ct-wb-input" required>
                        <option value="SAVINGS">Savings Account</option>
                        <option value="CURRENT">Current Account</option>
                    </select>
                </div>
                <label class="ct-wb-checkbox-row" style="margin-top:20px;">
                    <input type="checkbox" id="ctBkPrimary" name="is_primary" value="1">
                    <span>Set as Primary Bank Account</span>
                </label>
            </div>

            <div class="ct-wb-modal-foot">
                <button type="button" class="ct-wb-btn-outline" onclick="ctCloseBankModals()">Cancel</button>
                <button type="submit" class="ct-wb-btn-gold" id="ctBkSubmitBtn">Save Bank Account</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Bank Account Confirmation Modal -->
<div id="ctBankDeleteBackdrop" class="ct-wb-modal-backdrop" hidden role="dialog" aria-modal="true" aria-labelledby="ctBankDelTitle">
    <div class="ct-wb-modal" style="max-width:440px;">
        <div class="ct-wb-modal-head">
            <h3 id="ctBankDelTitle">Remove Bank Account</h3>
            <button type="button" class="ct-wb-modal-close" onclick="ctCloseBankModals()" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="<?= htmlspecialchars($bkPostTarget) ?>" class="ct-wb-modal-body">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($bkCsrf) ?>">
            <input type="hidden" name="bank_action" value="delete_bank_account">
            <input type="hidden" name="bank_redirect" value="<?= htmlspecialchars($bkRedirectRel) ?>">
            <input type="hidden" name="bank_account_id" id="ctDelBankIdField" value="">

            <p style="margin:0 0 10px;font-size:0.9rem;">
                Are you sure you want to remove <strong id="ctDelBankLabelText">this bank account</strong>?
            </p>
            <p style="margin:0 0 16px;font-size:0.8rem;color:var(--crt-muted, #64748B);">
                Historical transactions linked to this account remain preserved in your Wallet Transaction History.
            </p>

            <div class="ct-wb-modal-foot">
                <button type="button" class="ct-wb-btn-outline" onclick="ctCloseBankModals()">Cancel</button>
                <button type="submit" class="ct-wb-btn-danger" id="ctDelBankConfirmBtn">Confirm Delete</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    function hideAll() {
        var f = document.getElementById('ctBankFormBackdrop');
        var d = document.getElementById('ctBankDeleteBackdrop');
        if (f) f.hidden = true;
        if (d) d.hidden = true;
    }

    window.ctCloseBankModals = hideAll;

    window.ctOpenBankModal = function (mode, data) {
        hideAll();
        var backdrop = document.getElementById('ctBankFormBackdrop');
        var err = document.getElementById('ctBankFormError');
        if (err) { err.hidden = true; err.textContent = ''; }

        var title = document.getElementById('ctBankModalTitle');
        var action = document.getElementById('ctBankActionField');
        var idField = document.getElementById('ctBankIdField');
        var bkName = document.getElementById('ctBkName');
        var bkHolder = document.getElementById('ctBkHolder');
        var acctNo = document.getElementById('ctBkAcctNo');
        var acctConf = document.getElementById('ctBkAcctConf');
        var ifsc = document.getElementById('ctBkIfsc');
        var mob = document.getElementById('ctBkMobile');
        var type = document.getElementById('ctBkType');
        var primary = document.getElementById('ctBkPrimary');
        var star1 = document.getElementById('ctBkAcctReqStar');
        var star2 = document.getElementById('ctBkConfReqStar');
        var submitBtn = document.getElementById('ctBkSubmitBtn');

        if (mode === 'edit' && data) {
            if (title) title.textContent = 'Edit Bank Account (' + (data.account_masked || '') + ')';
            if (action) action.value = 'edit_bank_account';
            if (idField) idField.value = data.id || '';
            if (bkName) bkName.value = data.bank_name || '';
            if (bkHolder) bkHolder.value = data.account_holder_name || '';
            if (acctNo) { acctNo.value = ''; acctNo.required = false; acctNo.placeholder = (data.account_masked || 'XXXX') + ' (leave blank to keep)'; }
            if (acctConf) { acctConf.value = ''; acctConf.required = false; acctConf.placeholder = 'Confirm only if changing number'; }
            if (star1) star1.textContent = '(Optional)';
            if (star2) star2.textContent = '(Optional)';
            if (ifsc) ifsc.value = data.ifsc_code || '';
            if (mob) mob.value = data.registered_mobile || '';
            if (type) type.value = data.account_type || 'SAVINGS';
            if (primary) primary.checked = !!data.is_primary;
            if (submitBtn) submitBtn.textContent = 'Save Changes';
        } else {
            if (title) title.textContent = 'Add Bank Account (Simulated)';
            if (action) action.value = 'add_bank_account';
            if (idField) idField.value = '';
            if (bkName) bkName.value = '';
            if (bkHolder) bkHolder.value = '';
            if (acctNo) { acctNo.value = ''; acctNo.required = true; acctNo.placeholder = '9–18 digits'; }
            if (acctConf) { acctConf.value = ''; acctConf.required = true; acctConf.placeholder = 'Re-enter account number'; }
            if (star1) star1.textContent = '*';
            if (star2) star2.textContent = '*';
            if (ifsc) ifsc.value = '';
            if (mob) mob.value = '';
            if (type) type.value = 'SAVINGS';
            if (primary) primary.checked = false;
            if (submitBtn) submitBtn.textContent = 'Link Bank Account';
        }
        if (backdrop) backdrop.hidden = false;
    };

    window.ctOpenBankDeleteModal = function (id, label) {
        hideAll();
        var backdrop = document.getElementById('ctBankDeleteBackdrop');
        var idField = document.getElementById('ctDelBankIdField');
        var lbl = document.getElementById('ctDelBankLabelText');
        if (idField) idField.value = String(id || '');
        if (lbl) lbl.textContent = label || 'this bank account';
        if (backdrop) backdrop.hidden = false;
    };

    var form = document.getElementById('ctBankAccountForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            var err = document.getElementById('ctBankFormError');
            var mode = (document.getElementById('ctBankActionField') || {}).value || 'add_bank_account';
            var bkName = ((document.getElementById('ctBkName') || {}).value || '').trim();
            var holder = ((document.getElementById('ctBkHolder') || {}).value || '').trim();
            var acct1 = ((document.getElementById('ctBkAcctNo') || {}).value || '').replace(/[\s\-]/g, '');
            var acct2 = ((document.getElementById('ctBkAcctConf') || {}).value || '').replace(/[\s\-]/g, '');
            var ifsc = (((document.getElementById('ctBkIfsc') || {}).value || '').trim()).toUpperCase();
            var mob = ((document.getElementById('ctBkMobile') || {}).value || '').replace(/[\s\-\(\)]/g, '').replace(/^\+?91(?=\d{10}$)/, '');

            var msg = '';
            if (bkName.length < 2) msg = 'Please enter a valid Bank Name.';
            else if (holder.length < 2) msg = 'Please enter a valid Account Holder Name.';
            else if (mode === 'add_bank_account' || acct1 !== '' || acct2 !== '') {
                if (!/^\d{9,18}$/.test(acct1)) msg = 'Account Number must be 9 to 18 numeric digits.';
                else if (acct1 !== acct2) msg = 'Account Number and Confirm Account Number do not match.';
            }
            if (!msg && !/^[A-Z]{4}0[A-Z0-9]{6}$/.test(ifsc)) {
                msg = 'Invalid IFSC Code format (expected e.g. HDFC0001234).';
            }
            if (!msg && !/^[6-9]\d{9}$/.test(mob)) {
                msg = 'Please enter a valid 10-digit registered mobile number.';
            }
            if (msg) {
                e.preventDefault();
                if (err) {
                    err.textContent = msg;
                    err.hidden = false;
                }
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') hideAll();
    });
    ['ctBankFormBackdrop', 'ctBankDeleteBackdrop'].forEach(function (bid) {
        var el = document.getElementById(bid);
        if (el) {
            el.addEventListener('click', function (e) {
                if (e.target === el) hideAll();
            });
        }
    });
})();
</script>
