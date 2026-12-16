<?php
/**
 * CreatorTrust — Common App Footer Component
 */

$baseUrl = BASE_URL;
?>
    <footer class="app-footer">
        <div class="footer-left">
            <span>&copy; <?= date('Y') ?> <strong>CreatorTrust</strong> — Sponsorship Escrow & Content Verification.</span>
            <span style="color: var(--text-muted); margin-left: 8px;">Simulated Escrow Double-Entry Ledger &middot; Automated cURL Bot</span>
        </div>
        <div class="footer-links">
            <a href="<?= $baseUrl ?>/docs/index.php">Documentation</a>
            <a href="<?= $baseUrl ?>/verification.php">Verification Bot Specs</a>
            <a href="<?= $baseUrl ?>/escrow.php">Escrow Rules</a>
        </div>
    </footer>
  </div><!-- /.main-wrapper -->
</div><!-- /.app-container -->

<!-- Universal Custom Confirmation Modal & Toast Container (Zero native browser popups) -->
<div id="ctGlobalConfirmBackdrop" class="ct-confirm-backdrop" role="dialog" aria-modal="true" aria-labelledby="ctConfirmTitle" hidden>
    <div class="ct-confirm-modal">
        <div class="ct-confirm-head">
            <h3 id="ctConfirmTitle">Confirm Action</h3>
            <button type="button" class="ct-confirm-x" id="ctConfirmCloseX" aria-label="Close modal">&times;</button>
        </div>
        <div class="ct-confirm-body">
            <div id="ctConfirmMetaBox" class="ct-confirm-meta" hidden></div>
            <p id="ctConfirmMessage" class="ct-confirm-msg"></p>
            <div class="ct-confirm-actions">
                <button type="button" class="ct-confirm-btn-cancel" id="ctConfirmCancelBtn">Cancel</button>
                <button type="button" class="ct-confirm-btn-proceed" id="ctConfirmProceedBtn">Confirm</button>
            </div>
        </div>
    </div>
</div>
<div id="ctGlobalToastContainer" class="ct-global-toast-container" aria-live="polite"></div>

<?php
$mainJsV = @filemtime(__DIR__ . '/../assets/js/main.js') ?: time();
$themeJsV = @filemtime(__DIR__ . '/../assets/js/theme.js') ?: time();
$creatorJsV = @filemtime(__DIR__ . '/../assets/js/creator.js') ?: time();
$brandJsV = @filemtime(__DIR__ . '/../assets/js/brand.js') ?: time();
?>
<script src="<?= $baseUrl ?>/assets/js/main.js?v=<?= $mainJsV ?>"></script>
<script src="<?= $baseUrl ?>/assets/js/theme.js?v=<?= $themeJsV ?>"></script>
<?php if (class_exists('Auth') && Auth::role() === 'creator'): ?>
<script src="<?= $baseUrl ?>/assets/js/creator.js?v=<?= $creatorJsV ?>"></script>
<?php elseif (class_exists('Auth') && Auth::role() === 'brand'): ?>
<script src="<?= $baseUrl ?>/assets/js/brand.js?v=<?= $brandJsV ?>"></script>
<?php endif; ?>
</body>
</html>
