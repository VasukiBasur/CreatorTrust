<?php
/**
 * CreatorTrust — Downloadable Simulated Payment Receipt & Breakdown
 * Accessible only to the owning Brand Sponsor or Administrator.
 * Clearly displays SIMULATED PAYMENT watermark & distinguishes prototype breakdown from a statutory GST tax invoice.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/PaymentGatewayService.php';

$user = Auth::requireAuth();
$role = strtolower((string)($user['role'] ?? 'creator'));
$uid = (int)($user['id'] ?? 0);

$campaignId = (int)($_GET['campaign_id'] ?? 0);
$invoiceNo = trim((string)($_GET['invoice_no'] ?? ''));
$isDownload = !empty($_GET['download']);

$invoice = PaymentGatewayService::getPaymentInvoice($campaignId, $invoiceNo !== '' ? $invoiceNo : null);

if (!$invoice) {
    http_response_code(404);
    $pageTitle = 'Simulated Receipt Not Found — CreatorTrust';
    require_once __DIR__ . '/includes/header.php';
    echo '<main style="max-width:680px;margin:60px auto;padding:28px;background:#fff;border-radius:14px;border:1px solid #E2E8F0;text-align:center;">';
    echo '<h2 style="color:#061A38;margin-bottom:8px;">Simulated Payment Receipt Not Found</h2>';
    echo '<p style="color:#64748B;margin-bottom:20px;">No verified simulated escrow payment receipt exists for this collaboration yet.</p>';
    echo '<a href="' . BASE_URL . ($role === 'admin' ? '/admin.php?tab=revenue' : '/brand.php?tab=escrow') . '" class="brd-btn-navy">Return to Dashboard</a>';
    echo '</main></body></html>';
    exit;
}

if ($role !== 'admin' && ((int)$invoice['brand_id'] !== $uid || $role !== 'brand')) {
    http_response_code(403);
    $pageTitle = 'Access Denied — CreatorTrust';
    require_once __DIR__ . '/includes/header.php';
    echo '<main style="max-width:680px;margin:60px auto;padding:28px;background:#fff;border-radius:14px;border:1px solid #E2E8F0;text-align:center;">';
    echo '<h2 style="color:#B91C1C;margin-bottom:8px;">Access Restricted</h2>';
    echo '<p style="color:#64748B;margin-bottom:20px;">Only the paying Brand Sponsor or Platform Administrator may view this receipt.</p>';
    echo '<a href="' . BASE_URL . '/dashboard.php" class="brd-btn-navy">Return</a>';
    echo '</main></body></html>';
    exit;
}

$pageTitle = 'Simulated Payment Receipt ' . $invoice['invoice_number'] . ' — CreatorTrust';
$backUrl = $role === 'admin' ? (BASE_URL . '/admin.php?tab=revenue') : (BASE_URL . '/brand.php?tab=escrow');
$isRefunded = strtoupper((string)($invoice['status'] ?? 'PAID')) === 'REFUNDED';
$txDateRaw = !empty($invoice['verified_at']) ? $invoice['verified_at'] : ($invoice['issued_at'] ?? '');
$issuedStr = $txDateRaw !== '' ? date('d M Y, H:i T', strtotime((string)$txDateRaw)) : date('d M Y');
$invTheme = $isDownload ? 'light' : ((strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light');

$collabAmt = round((float)($invoice['collaboration_amount'] ?? 0), 2);
$feePct = round((float)($invoice['platform_fee_pct'] ?? 5.0), 2);
$feeAmt = round((float)($invoice['platform_fee_amount'] ?? 0), 2);
$gstPct = round((float)($invoice['gst_rate_pct'] ?? 18.0), 2);
$gstAmt = round((float)($invoice['gst_amount'] ?? 0), 2);
$totalAmt = round((float)($invoice['total_payable_amount'] ?? ($collabAmt + $feeAmt + $gstAmt)), 2);

$payMethodStr = trim((string)($invoice['payment_method'] ?? ''));
if ($payMethodStr === '') {
    $payMethodStr = ($invoice['payment_mode'] === 'RAZORPAY_TEST') ? 'Razorpay Test Mode' : 'Simulated Escrow Checkout';
}

$legalName = trim((string)($invoice['platform_legal_name'] ?? ''));
$gstinNum = trim((string)($invoice['gstin_number'] ?? ''));
$billingAddr = trim((string)($invoice['platform_billing_address'] ?? ''));
$hasGstDetails = ($legalName !== '' && $gstinNum !== '' && $billingAddr !== '');

if ($isDownload) {
    $safeFname = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$invoice['invoice_number']);
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="CreatorTrust-Receipt-' . $safeFname . '.html"');
    header('X-Content-Type-Options: nosniff');
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($invTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23061A38'/%3E%3Cpath d='M16 5l9 3.5V16c0 5.6-3.8 9.9-9 11.4C10.8 25.9 7 21.6 7 16V8.5L16 5z' fill='none' stroke='%23F2B705' stroke-width='2.2'/%3E%3Cpath d='M12 16l2.8 2.8 5.2-5.4' fill='none' stroke='%23FFFFFF' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <?php if (!$isDownload): ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/brand.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/theme.css?v=<?= @filemtime(__DIR__ . '/assets/css/theme.css') ?: time() ?>">
    <?php endif; ?>
    <style>
        body { background: #EDF3FB; margin: 0; font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; color: #0F172A; }
        .inv-wrap { max-width: 840px; margin: 28px auto; padding: 0 16px 40px; }
        .inv-topbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
        .inv-sheet { position: relative; background: #FFFFFF; border: 1px solid #CBD5E1; border-radius: 16px; box-shadow: 0 12px 34px rgba(6, 26, 56, 0.08); overflow: hidden; }
        .inv-watermark {
            position: absolute;
            top: 52%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-26deg);
            font-size: 3.1rem;
            font-weight: 900;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: rgba(6, 26, 56, 0.055);
            pointer-events: none;
            user-select: none;
            white-space: nowrap;
            z-index: 1;
            border: 4px solid rgba(6, 26, 56, 0.055);
            padding: 10px 26px;
            border-radius: 14px;
        }
        .inv-header { position: relative; z-index: 2; background: linear-gradient(135deg, #061A38 0%, #0D2D5E 100%); color: #FFFFFF; padding: 24px 30px; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
        .inv-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; }
        .inv-badge.paid { background: #DCFCE7; color: #166534; }
        .inv-badge.refunded { background: #FEE2E2; color: #991B1B; }
        .inv-badge.demo { background: #FEF3C7; color: #92400E; margin-left: 6px; }
        .inv-body { position: relative; z-index: 2; padding: 26px 30px; }
        .inv-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; margin-bottom: 22px; padding-bottom: 18px; border-bottom: 1px solid #E2E8F0; }
        .inv-label { font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.05em; color: #64748B; font-weight: 700; margin-bottom: 4px; }
        .inv-val { font-size: 0.9rem; font-weight: 700; color: #061A38; }
        .inv-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        .inv-table th { text-align: left; font-size: 0.74rem; text-transform: uppercase; letter-spacing: 0.04em; color: #64748B; padding: 10px 12px; border-bottom: 2px solid #E2E8F0; }
        .inv-table td { padding: 13px 12px; border-bottom: 1px solid #F1F5F9; font-size: 0.88rem; vertical-align: top; }
        .inv-table td.amt { text-align: right; font-family: 'JetBrains Mono', monospace; font-weight: 700; white-space: nowrap; }
        .inv-total-row td { background: linear-gradient(135deg, #FFFBEB 0%, #FEF3C7 100%); font-size: 1rem; font-weight: 800; color: #061A38; border-top: 2px solid #F59E0B; border-bottom: none; }
        .inv-alloc-box { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 14px 16px; margin-bottom: 16px; }
        .inv-gst-box { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 13px 16px; margin-bottom: 16px; font-size: 0.82rem; }
        .inv-disclaimer { background: #FFFBEB; border: 1px solid #FDE68A; color: #78350F; border-radius: 10px; padding: 12px 15px; font-size: 0.8rem; line-height: 1.5; }
        .inv-btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 15px; border-radius: 9px; font-size: 0.82rem; font-weight: 700; text-decoration: none; cursor: pointer; border: 1px solid #CBD5E1; background: #FFFFFF; color: #061A38; }
        .inv-btn.primary { background: #061A38; color: #FFFFFF; border-color: #061A38; }
        .inv-btn.gold { background: linear-gradient(135deg, #F59E0B 0%, #FFB800 100%); color: #061A38; border-color: #D97706; }
        [data-theme="dark"] .inv-watermark { color: rgba(255, 255, 255, 0.06); border-color: rgba(255, 255, 255, 0.06); }
        [data-theme="dark"] .inv-gst-box { background: #172640 !important; border-color: #293B59 !important; color: #F1F5FF !important; }
        [data-theme="dark"] .inv-total-row td { background: rgba(255, 184, 0, 0.2) !important; color: #FFB800 !important; border-top-color: #FFB800 !important; }
        @media print {
            body { background: #FFFFFF; }
            .inv-topbar { display: none !important; }
            .inv-wrap { margin: 0; max-width: 100%; padding: 0; }
            .inv-sheet { border: none; box-shadow: none; }
        }
    </style>
</head>
<body data-theme="<?= htmlspecialchars($invTheme) ?>">
    <div class="inv-wrap">
        <?php if (!$isDownload): ?>
        <div class="inv-topbar">
            <a href="<?= htmlspecialchars($backUrl) ?>" class="brd-btn-outline">&larr; Back to Dashboard</a>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="<?= BASE_URL ?>/invoice.php?campaign_id=<?= (int)$invoice['campaign_id'] ?>&amp;download=1" class="inv-btn gold">Download Simulated Receipt &darr;</a>
                <button type="button" onclick="window.print()" class="inv-btn primary">Print / Save PDF</button>
            </div>
        </div>
        <?php endif; ?>

        <article class="inv-sheet">
            <div class="inv-watermark" aria-hidden="true">SIMULATED PAYMENT</div>

            <header class="inv-header">
                <div>
                    <div style="font-size:1.35rem;font-weight:900;letter-spacing:-0.02em;">Creator<span style="color:#F2B705;">Trust</span></div>
                    <div style="font-size:0.79rem;color:#CBD5E1;margin-top:4px;">Simulated Escrow Payment Receipt &amp; Transparent Breakdown</div>
                </div>
                <div style="text-align:right;">
                    <div style="font-family:monospace;font-size:1rem;font-weight:800;"><?= htmlspecialchars((string)$invoice['invoice_number']) ?></div>
                    <div style="font-size:0.76rem;color:#CBD5E1;margin:4px 0 8px;">Transaction Date: <?= htmlspecialchars($issuedStr) ?></div>
                    <span class="inv-badge <?= $isRefunded ? 'refunded' : 'paid' ?>"><?= $isRefunded ? 'REFUNDED / REVERSED' : 'PAID' ?></span>
                    <span class="inv-badge demo">SIMULATED PAYMENT</span>
                </div>
            </header>

            <div class="inv-body">
                <div class="inv-grid">
                    <div>
                        <div class="inv-label">Brand Sponsor</div>
                        <div class="inv-val"><?= htmlspecialchars((string)$invoice['brand_name']) ?></div>
                        <div style="font-size:0.78rem;color:#64748B;"><?= htmlspecialchars((string)($invoice['brand_email'] ?? '')) ?></div>
                    </div>
                    <div>
                        <div class="inv-label">Campaign &amp; Creator</div>
                        <div class="inv-val"><?= htmlspecialchars((string)$invoice['campaign_title']) ?></div>
                        <div style="font-size:0.78rem;color:#64748B;">Creator: <?= htmlspecialchars((string)($invoice['creator_name'] ?: 'Assigned Creator')) ?> (<?= ucfirst((string)($invoice['platform'] ?? 'Social')) ?>)</div>
                    </div>
                    <div>
                        <div class="inv-label">Transaction Reference &amp; Method</div>
                        <div class="inv-val" style="font-family:monospace;font-size:0.82rem;"><?= htmlspecialchars((string)($invoice['tx_reference'] ?? $invoice['invoice_number'])) ?></div>
                        <div style="font-size:0.75rem;color:#64748B;margin-top:2px;">Method: <?= htmlspecialchars($payMethodStr) ?></div>
                        <?php if (!empty($invoice['gateway_payment_id'])): ?>
                        <div style="font-size:0.72rem;color:#64748B;font-family:monospace;">Ref ID: <?= htmlspecialchars((string)$invoice['gateway_payment_id']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <table class="inv-table">
                    <thead>
                        <tr>
                            <th>Line Item Description</th>
                            <th style="text-align:right;">Rate / Basis</th>
                            <th style="text-align:right;">Amount (INR)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <strong>Campaign Escrow Allocation (Creator Payout Pool)</strong>
                                <div style="font-size:0.76rem;color:#64748B;">100% secured for creator escrow on Campaign #<?= (int)$invoice['campaign_id'] ?>; no service fee deducted</div>
                            </td>
                            <td style="text-align:right;font-family:monospace;">100% Agreed Campaign</td>
                            <td class="amt"><?= formatINR($collabAmt) ?></td>
                        </tr>
                        <tr>
                            <td>
                                <strong>Platform Service Fee</strong>
                                <div style="font-size:0.76rem;color:#64748B;">Charged separately to Brand Sponsor</div>
                            </td>
                            <td style="text-align:right;font-family:monospace;"><?= number_format($feePct, 2) ?>% of Campaign Amount</td>
                            <td class="amt"><?= formatINR($feeAmt) ?></td>
                        </tr>
                        <tr>
                            <td>
                                <strong>GST on Platform Service Fee (Simulated Prototype Tax)</strong>
                                <div style="font-size:0.76rem;color:#64748B;">Calculated strictly on taxable platform service fee (<?= formatINR($feeAmt) ?>)</div>
                            </td>
                            <td style="text-align:right;font-family:monospace;"><?= number_format($gstPct, 2) ?>% of Service Fee</td>
                            <td class="amt"><?= formatINR($gstAmt) ?></td>
                        </tr>
                        <tr class="inv-total-row">
                            <td colspan="2">Total Amount Payable by Brand</td>
                            <td class="amt"><?= formatINR($totalAmt) ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="inv-alloc-box">
                    <div>
                        <div class="inv-label">A. Creator Escrow Allocation</div>
                        <div class="inv-val" style="font-family:monospace;color:#15803D;"><?= formatINR($collabAmt) ?></div>
                    </div>
                    <div>
                        <div class="inv-label">B. Platform Charges</div>
                        <div class="inv-val" style="font-family:monospace;"><?= formatINR($feeAmt) ?> + <?= formatINR($gstAmt) ?> GST</div>
                    </div>
                    <div>
                        <div class="inv-label">C. Total Payable (Simulated)</div>
                        <div class="inv-val" style="font-family:monospace;"><?= formatINR($totalAmt) ?></div>
                    </div>
                </div>

                <div class="inv-gst-box">
                    <div class="inv-label" style="margin-bottom:8px;">Platform Tax &amp; Billing Details</div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px 18px;">
                        <div><span style="color:#64748B;">Legal / Business Name:</span> <strong><?= $hasGstDetails ? htmlspecialchars($legalName) : 'GST details not configured' ?></strong></div>
                        <div><span style="color:#64748B;">Registered GSTIN:</span> <strong><?= $hasGstDetails ? htmlspecialchars($gstinNum) : 'GST details not configured' ?></strong></div>
                        <div style="grid-column:1 / -1;"><span style="color:#64748B;">Billing Address:</span> <strong><?= $hasGstDetails ? htmlspecialchars($billingAddr) : 'GST details not configured' ?></strong></div>
                    </div>
                </div>

                <div class="inv-disclaimer">
                    <strong>Simulated Prototype Receipt Notice:</strong> This document is a simulated payment receipt generated for CreatorTrust prototype demonstration (watermark: <em>SIMULATED PAYMENT</em>). It is not a legally valid GST tax invoice and no actual bank or UPI settlement occurred.
                </div>
            </div>
        </article>
    </div>
</body>
</html>
