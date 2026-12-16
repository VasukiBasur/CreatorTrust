<?php
/**
 * CreatorTrust — Collaboration Payment Gateway, Platform Commission, GST & Invoice Service
 * Supports Razorpay Test Mode (strictly via env credentials) and clearly labelled
 * Demo Payment Mode fallback when credentials are unconfigured, with transactional
 * server-side verification, row locking, duplicate-payment prevention, separate
 * platform commission & configurable GST ledger entries, and itemized invoices.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/WalletBankService.php';

class PaymentGatewayService {

    public static function getConfig(): array {
        $cfg = require __DIR__ . '/../config/config.php';
        $rzp = $cfg['razorpay'] ?? [];
        $keyId = trim((string)($rzp['key_id'] ?? getenv('RAZORPAY_KEY_ID') ?: ''));
        $keySecret = trim((string)($rzp['key_secret'] ?? getenv('RAZORPAY_KEY_SECRET') ?: ''));
        return [
            'key_id' => $keyId,
            'key_secret' => $keySecret,
            'currency' => (string)($rzp['currency'] ?? 'INR'),
            'razorpay_enabled' => ($keyId !== '' && $keySecret !== ''),
        ];
    }

    public static function isRazorpayConfigured(): bool {
        return self::getConfig()['razorpay_enabled'];
    }

    /**
     * Reads Admin-configurable platform fee, GST rate, fee calculation mode,
     * and optional registered GST/billing details from platform_settings.
     * Never invents GSTIN, legal name, or billing address when unconfigured.
     */
    public static function getPlatformTaxSettings(): array {
        $defaults = [
            'platform_fee_pct' => 5.00,
            'gst_rate_pct' => 18.00,
            'platform_legal_name' => '',
            'gstin_number' => '',
            'platform_billing_address' => '',
            'fee_calc_mode' => 'BRAND_PAYS_ON_TOP',
            'gst_demo_mode' => true,
            'gst_configured' => false,
        ];
        if (!Database::isConnected()) {
            return $defaults;
        }
        try {
            $rows = Database::query(
                "SELECT setting_key, setting_value FROM platform_settings
                 WHERE setting_key IN ('platform_fee_pct', 'gst_rate_pct', 'platform_legal_name', 'gstin_number', 'platform_billing_address', 'fee_calc_mode', 'gst_demo_mode')"
            );
            foreach ($rows as $r) {
                $k = (string)($r['setting_key'] ?? '');
                $v = (string)($r['setting_value'] ?? '');
                if ($k === 'platform_fee_pct') {
                    $defaults['platform_fee_pct'] = max(0.0, min(25.0, round((float)$v, 2)));
                } elseif ($k === 'gst_rate_pct') {
                    $defaults['gst_rate_pct'] = max(0.0, min(28.0, round((float)$v, 2)));
                } elseif ($k === 'platform_legal_name') {
                    $defaults['platform_legal_name'] = trim($v);
                } elseif ($k === 'gstin_number') {
                    $defaults['gstin_number'] = strtoupper(trim($v));
                } elseif ($k === 'platform_billing_address') {
                    $defaults['platform_billing_address'] = trim($v);
                } elseif ($k === 'fee_calc_mode' && trim($v) !== '') {
                    $defaults['fee_calc_mode'] = strtoupper(trim($v));
                } elseif ($k === 'gst_demo_mode') {
                    $defaults['gst_demo_mode'] = ((string)$v === '1' || strtolower($v) === 'true');
                }
            }
            $defaults['gst_configured'] = ($defaults['platform_legal_name'] !== '' && $defaults['gstin_number'] !== '' && $defaults['platform_billing_address'] !== '');
        } catch (Throwable $e) {
            // Fall back cleanly if settings table is unavailable
        }
        return $defaults;
    }

    /**
     * Admin action: updates configurable platform service fee %, GST %, fee calculation mode,
     * and optional registered GST/legal/billing details. Applies only to future transactions.
     */
    public static function updatePlatformTaxSettings(
        int $adminId,
        float $gstRatePct = 18.0,
        float $feePct = 5.0,
        bool $gstDemoMode = true,
        string $gstin = '',
        string $legalName = '',
        string $billingAddress = '',
        string $feeCalcMode = 'BRAND_PAYS_ON_TOP'
    ): array {
        if (!Database::isConnected() || $adminId <= 0) {
            return ['success' => false, 'error' => 'Database connection and administrator authorization required.'];
        }
        $feeClean = round($feePct, 2);
        if ($feeClean < 0.0 || $feeClean > 25.0) {
            return ['success' => false, 'error' => 'Platform service fee percentage must be between 0% and 25%.'];
        }
        $gstClean = round($gstRatePct, 2);
        if ($gstClean < 0.0 || $gstClean > 28.0) {
            return ['success' => false, 'error' => 'GST percentage must be between 0% and 28%.'];
        }
        $cleanLegal = substr(trim(strip_tags($legalName)), 0, 180);
        $cleanGstin = strtoupper(substr(trim($gstin), 0, 32));
        if ($cleanGstin !== '' && !preg_match('/^[A-Z0-9\-]{6,25}$/', $cleanGstin)) {
            return ['success' => false, 'error' => 'GSTIN must contain 6–25 alphanumeric characters (or leave blank if unconfigured).'];
        }
        $cleanAddr = substr(trim(strip_tags($billingAddress)), 0, 255);
        $cleanMode = in_array(strtoupper(trim($feeCalcMode)), ['BRAND_PAYS_ON_TOP'], true)
            ? strtoupper(trim($feeCalcMode))
            : 'BRAND_PAYS_ON_TOP';

        $pairs = [
            'platform_fee_pct' => number_format($feeClean, 2, '.', ''),
            'gst_rate_pct' => number_format($gstClean, 2, '.', ''),
            'platform_legal_name' => $cleanLegal,
            'gstin_number' => $cleanGstin,
            'platform_billing_address' => $cleanAddr,
            'fee_calc_mode' => $cleanMode,
            'gst_demo_mode' => $gstDemoMode ? '1' : '0',
        ];
        foreach ($pairs as $k => $val) {
            Database::execute(
                "INSERT INTO platform_settings (setting_key, setting_value, updated_by)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)",
                [$k, $val, $adminId]
            );
        }

        DemoDataService::addAuditLog(
            'system',
            0,
            'PLATFORM_FEE_GST_UPDATED',
            "Platform Fee={$feeClean}%, GST={$gstClean}%, Mode={$cleanMode}, Demo=" . ($gstDemoMode ? '1' : '0') . ($cleanGstin !== '' ? ", GSTIN={$cleanGstin}" : ', GST details unconfigured'),
            $adminId
        );

        return ['success' => true, 'settings' => self::getPlatformTaxSettings()];
    }

    /**
     * Exact gross campaign budget vs platform fee split.
     */
    public static function calculateCampaignSplit(float $grossAmount, ?float $commissionPctOverride = null): array {
        $cfg = self::getPlatformTaxSettings();
        $pct = $commissionPctOverride !== null
            ? round(max(0.0, min(25.0, $commissionPctOverride)), 2)
            : round((float)($cfg['platform_fee_pct'] ?? 5.0), 2);
        $gross = round(max(0.0, $grossAmount), 2);
        $comm = round($gross * ($pct / 100.0), 2);
        $payout = round(max(0.0, $gross - $comm), 2);
        return [
            'gross_amount' => $gross,
            'gross_formatted' => formatINR($gross),
            'commission_pct' => $pct,
            'commission_amount' => $comm,
            'commission_formatted' => formatINR($comm),
            'creator_payout' => $payout,
            'creator_payout_formatted' => formatINR($payout),
        ];
    }

    /**
     * Exact collaboration + platform fee + GST breakdown.
     * Formula:
     *   platform_fee = campaign_amount * platform_fee_percentage / 100
     *   gst_amount = platform_fee * gst_percentage / 100
     *   total_payable = campaign_amount + platform_fee + gst_amount
     * Example (₹12,000 @ 5% fee + 18% GST): Fee = ₹600, GST = ₹108, Total = ₹12,708.
     */
    public static function calculateFeeAndGstBreakdown(float $collaborationAmount, ?array $settingsOverride = null): array {
        $cfg = $settingsOverride ?? self::getPlatformTaxSettings();
        $collab = round(max(0.0, $collaborationAmount), 2);
        $feePct = round(max(0.0, min(25.0, (float)($cfg['platform_fee_pct'] ?? 5.0))), 2);
        $gstPct = round(max(0.0, min(28.0, (float)($cfg['gst_rate_pct'] ?? 18.0))), 2);
        $platformFee = round($collab * ($feePct / 100.0), 2);
        $gstAmount = round($platformFee * ($gstPct / 100.0), 2);
        $platformChargesTotal = round($platformFee + $gstAmount, 2);
        $totalPayable = round($collab + $platformFee + $gstAmount, 2);
        $legalName = trim((string)($cfg['platform_legal_name'] ?? ''));
        $gstin = strtoupper(trim((string)($cfg['gstin_number'] ?? '')));
        $billingAddress = trim((string)($cfg['platform_billing_address'] ?? ''));
        $gstConfigured = ($legalName !== '' && $gstin !== '' && $billingAddress !== '');
        $gstDemoMode = array_key_exists('gst_demo_mode', $cfg) ? !empty($cfg['gst_demo_mode']) : true;
        $feeCalcMode = (string)($cfg['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP');

        $disclaimer = $gstConfigured && !$gstDemoMode
            ? 'Simulated prototype receipt referencing configured tax settings (no real banking transfer executed).'
            : 'GST details not configured — Configurable prototype assumption only; simulated prototype receipt, not a legally valid GST tax invoice.';

        return [
            'collaboration_amount' => $collab,
            'collaboration_formatted' => formatINR($collab),
            'creator_escrow_allocation' => $collab,
            'creator_escrow_formatted' => formatINR($collab),
            'platform_fee_pct' => $feePct,
            'platform_fee_amount' => $platformFee,
            'platform_fee_formatted' => formatINR($platformFee),
            'gst_rate_pct' => $gstPct,
            'gst_amount' => $gstAmount,
            'gst_formatted' => formatINR($gstAmount),
            'platform_charges_total' => $platformChargesTotal,
            'platform_charges_formatted' => formatINR($platformChargesTotal),
            'total_payable_amount' => $totalPayable,
            'total_payable_formatted' => formatINR($totalPayable),
            'creator_net_payout' => $collab,
            'creator_net_payout_formatted' => formatINR($collab),
            'platform_gross_revenue' => $platformFee,
            'gst_payable' => $gstAmount,
            'platform_legal_name' => $legalName,
            'gstin_number' => $gstin,
            'platform_billing_address' => $billingAddress,
            'gst_configured' => $gstConfigured,
            'fee_calc_mode' => $feeCalcMode,
            'gst_demo_mode' => $gstDemoMode,
            'gst_status_label' => $gstConfigured ? 'Configured Registration' : 'GST details not configured',
            'gst_disclaimer' => $disclaimer,
        ];
    }

    /**
     * Initiate a payment order for a collaboration in AWAITING_PAYMENT (or eligible pre-funded) state.
     */
    public static function initiatePaymentOrder(int $campaignId, int $brandId): array {
        if (!Database::isConnected() || $campaignId <= 0 || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid campaign required.'];
        }

        $camp = Database::fetch(
            "SELECT c.*, cr.name AS creator_name, cr.email AS creator_email, cr.handle AS creator_handle
             FROM campaigns c
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             WHERE c.id = ? AND c.brand_id = ? LIMIT 1",
            [$campaignId, $brandId]
        );
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign collaboration not found or unauthorized.'];
        }
        $cSt = strtoupper((string)($camp['status'] ?? ''));
        if (in_array($cSt, ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
            return ['success' => false, 'error' => 'Cannot initiate escrow payment for a settled, rejected, or cancelled campaign.'];
        }
        $existingHold = Database::fetch(
            "SELECT id, reference_code FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1",
            [$campaignId]
        );
        if ($existingHold) {
            return ['success' => false, 'error' => 'Escrow is already funded and held (Ref: ' . $existingHold['reference_code'] . '). Duplicate deposits are blocked.'];
        }

        $collabAmount = round((float)($camp['budget'] ?? 0), 2);
        if ($collabAmount <= 0) {
            return ['success' => false, 'error' => 'Campaign collaboration amount must be greater than ₹0.00.'];
        }

        $breakdown = self::calculateFeeAndGstBreakdown($collabAmount);
        $totalPayable = $breakdown['total_payable_amount'];
        $brandWalletRow = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$brandId]);
        $brandWalletBalance = round((float)($brandWalletRow['simulated_balance'] ?? 0), 2);

        $cfg = self::getConfig();
        $gateway = $cfg['razorpay_enabled'] ? 'RAZORPAY_TEST' : 'DEMO_SIMULATED';
        $methodLabel = $cfg['razorpay_enabled']
            ? 'Razorpay (Test Mode)'
            : 'Demo Payment Mode (Simulated Escrow)';
        $orderToken = 'ord_tok_' . bin2hex(random_bytes(12));
        $txRef = 'PAY-2026-' . str_pad((string)$campaignId, 5, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
        $gatewayOrderId = null;

        if ($cfg['razorpay_enabled']) {
            $ch = curl_init('https://api.razorpay.com/v1/orders');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_USERPWD => $cfg['key_id'] . ':' . $cfg['key_secret'],
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT => 12,
                CURLOPT_POSTFIELDS => json_encode([
                    'amount' => (int)round($totalPayable * 100),
                    'currency' => $cfg['currency'],
                    'receipt' => $txRef,
                    'notes' => [
                        'campaign_id' => (string)$campaignId,
                        'brand_id' => (string)$brandId,
                        'collaboration_amount' => (string)$collabAmount,
                        'platform_fee' => (string)$breakdown['platform_fee_amount'],
                        'gst_amount' => (string)$breakdown['gst_amount'],
                    ],
                ]),
            ]);
            $respRaw = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            $respJson = is_string($respRaw) ? json_decode($respRaw, true) : null;
            if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300 || empty($respJson['id'])) {
                return [
                    'success' => false,
                    'error' => 'Razorpay Test Order initialization failed: ' . ($respJson['error']['description'] ?? $curlErr ?: "HTTP {$httpCode}"),
                ];
            }
            $gatewayOrderId = (string)$respJson['id'];
        }

        try {
            $creatorId = !empty($camp['selected_creator_id']) ? (int)$camp['selected_creator_id'] : null;
            Database::execute(
                "INSERT INTO escrow_payment_orders
                    (campaign_id, brand_id, creator_id, amount, base_amount, platform_fee_pct, platform_fee_amount, gst_rate_pct, gst_amount, platform_legal_name, gstin_number, platform_billing_address, fee_calc_mode, total_payable_amount, currency, gateway, payment_method, gateway_order_id, order_token, tx_reference, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'INITIATED')",
                [
                    $campaignId,
                    $brandId,
                    $creatorId,
                    $totalPayable,
                    $collabAmount,
                    $breakdown['platform_fee_pct'],
                    $breakdown['platform_fee_amount'],
                    $breakdown['gst_rate_pct'],
                    $breakdown['gst_amount'],
                    $breakdown['platform_legal_name'] !== '' ? $breakdown['platform_legal_name'] : null,
                    $breakdown['gstin_number'] !== '' ? $breakdown['gstin_number'] : null,
                    $breakdown['platform_billing_address'] !== '' ? $breakdown['platform_billing_address'] : null,
                    $breakdown['fee_calc_mode'],
                    $totalPayable,
                    $cfg['currency'],
                    $gateway,
                    $methodLabel,
                    $gatewayOrderId,
                    $orderToken,
                    $txRef,
                ]
            );

            $initRef = 'INIT-' . substr($txRef, 4);
            Database::execute(
                "INSERT INTO escrow_transactions
                    (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, payment_mode, gateway_order_id, notes)
                 VALUES (?, ?, ?, 'PAYMENT_INITIATED', ?, 'INITIATED', ?, ?, ?, ?)",
                [
                    $campaignId,
                    $brandId,
                    $creatorId,
                    $totalPayable,
                    $initRef,
                    $gateway,
                    $gatewayOrderId,
                    "Payment initiated ({$methodLabel}): Escrow {$breakdown['collaboration_formatted']} + Fee {$breakdown['platform_fee_formatted']} + GST {$breakdown['gst_formatted']} = Total {$breakdown['total_payable_formatted']}",
                ]
            );

            return array_merge($breakdown, [
                'success' => true,
                'campaign_id' => $campaignId,
                'collaboration_id' => '#CT-CMP-' . str_pad((string)$campaignId, 4, '0', STR_PAD_LEFT),
                'campaign_title' => (string)$camp['title'],
                'creator_name' => (string)($camp['creator_name'] ?: 'Assigned Creator'),
                'amount' => $totalPayable,
                'amount_paise' => (int)round($totalPayable * 100),
                'amount_formatted' => formatINR($totalPayable),
                'currency' => $cfg['currency'],
                'gateway' => $gateway,
                'razorpay_enabled' => $cfg['razorpay_enabled'],
                'razorpay_key_id' => $cfg['razorpay_enabled'] ? $cfg['key_id'] : null,
                'gateway_order_id' => $gatewayOrderId,
                'order_token' => $orderToken,
                'tx_reference' => $txRef,
                'payment_method_label' => $methodLabel,
                'payment_status' => 'INITIATED',
                'brand_wallet_balance' => $brandWalletBalance,
                'brand_wallet_formatted' => formatINR($brandWalletBalance),
                'insufficient_balance' => $brandWalletBalance < $totalPayable,
            ]);
        } catch (Exception $e) {
            error_log('[CreatorTrust] initiatePaymentOrder error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Could not initialize escrow payment order.'];
        }
    }

    /**
     * Server-side payment verification & transactional escrow funding with row locking,
     * separate platform commission + GST ledger entries, and itemized payment invoice generation.
     */
    public static function verifyAndCompletePayment(int $campaignId, int $brandId, array $payload): array {
        if (!Database::isConnected() || $campaignId <= 0 || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid brand authorization required.'];
        }

        $orderToken = trim((string)($payload['order_token'] ?? ''));
        $simulateFail = ((string)($payload['simulate_fail'] ?? '0')) === '1';
        $failReasonIn = trim((string)($payload['failure_reason'] ?? ''));
        $pdo = Database::getConnection();
        $cfg = self::getConfig();

        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $camp = Database::fetch(
                "SELECT c.*, cr.name AS creator_name
                 FROM campaigns c
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 WHERE c.id = ? FOR UPDATE",
                [$campaignId]
            );
            if (!$camp || (int)$camp['brand_id'] !== $brandId) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized or missing collaboration campaign.'];
            }

            if (in_array(strtoupper((string)$camp['status']), ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Cannot fund a settled, rejected, or cancelled collaboration.'];
            }

            $existingHold = Database::fetch(
                "SELECT id, reference_code FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1 FOR UPDATE",
                [$campaignId]
            );
            if ($existingHold) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate deposit prevented: Escrow is already secured (Ref: ' . $existingHold['reference_code'] . ').'];
            }

            if ($orderToken === '') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Missing payment order token. Please initiate payment first.'];
            }

            $order = Database::fetch(
                "SELECT * FROM escrow_payment_orders WHERE order_token = ? AND campaign_id = ? AND brand_id = ? LIMIT 1 FOR UPDATE",
                [$orderToken, $campaignId, $brandId]
            );
            if (!$order) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Invalid payment order token or access denied.'];
            }
            if (strtoupper((string)$order['status']) === 'SUCCESS') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate payment prevented: this order has already been completed.'];
            }
            if (strtoupper((string)$order['status']) === 'FAILED') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'This payment attempt already failed. Please initiate a fresh payment attempt.'];
            }

            $collabAmount = round((float)($camp['budget'] ?? 0), 2);
            $expectedBudget = round((float)($camp['budget'] ?? 0), 2);
            if ($collabAmount <= 0 || abs((float)($order['base_amount'] ?? $collabAmount) - $expectedBudget) > 0.01) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Deposit amount mismatch: amount must match fixed campaign budget (' . formatINR($expectedBudget) . ').'];
            }
            // Strictly recalculate fees & GST server-side in PHP from order snapshot rates (never trust client totals)
            $feePct = round(max(0.0, min(25.0, (float)($order['platform_fee_pct'] ?? 5.0))), 2);
            $gstPct = round(max(0.0, min(28.0, (float)($order['gst_rate_pct'] ?? 18.0))), 2);
            $feeAmount = round($collabAmount * ($feePct / 100.0), 2);
            $gstAmount = round($feeAmount * ($gstPct / 100.0), 2);
            $totalPayable = round($collabAmount + $feeAmount + $gstAmount, 2);

            if (isset($payload['client_total_payable']) && trim((string)$payload['client_total_payable']) !== '') {
                $clientTotal = round((float)$payload['client_total_payable'], 2);
                if (abs($clientTotal - $totalPayable) > 0.01) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Payment breakdown validation failed: client total does not match server-calculated payable amount (' . formatINR($totalPayable) . ').'];
                }
            }

            $brandWalletRow = Database::fetch("SELECT id, simulated_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE", [$brandId]);
            $brandWalletBal = round((float)($brandWalletRow['simulated_balance'] ?? 0), 2);
            if (!$simulateFail && $brandWalletBal < $totalPayable) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return [
                    'success' => false,
                    'error' => 'Insufficient Brand simulated balance (' . formatINR($brandWalletBal) . ' available vs ' . formatINR($totalPayable) . ' total payable required).',
                ];
            }

            $selectedChannel = strtoupper(trim((string)($payload['selected_payment_channel'] ?? '')));
            $methodCode = (string)$order['gateway'];
            $methodDisplay = ($methodCode === 'RAZORPAY_TEST' ? 'Razorpay Test Mode' : 'Demo Payment Mode');
            if ($selectedChannel === 'UPI') {
                $rawUpi = trim((string)($payload['upi_id'] ?? 'demo@upi'));
                $safeUpi = preg_match('/^[a-zA-Z0-9.\-_]{2,40}@[a-zA-Z0-9]{2,20}$/', $rawUpi) ? $rawUpi : 'demo@upi';
                $methodCode = 'UPI_SIMULATED';
                $methodDisplay = 'UPI (Simulated - ' . $safeUpi . ')';
            } elseif ($selectedChannel === 'CARD') {
                $rawLast4 = preg_replace('/\D/', '', (string)($payload['card_last4'] ?? ''));
                $last4 = strlen($rawLast4) >= 4 ? substr($rawLast4, -4) : '4242';
                $methodCode = 'CARD_SIMULATED';
                $methodDisplay = 'Debit/Credit Card (Simulated •••• ' . $last4 . ')';
            } elseif ($selectedChannel === 'NETBANKING') {
                $rawBank = trim((string)($payload['bank_name'] ?? 'HDFC Bank'));
                $safeBank = preg_replace('/[^a-zA-Z0-9 &\-]/', '', $rawBank);
                $safeBank = trim(substr($safeBank ?: 'HDFC Bank', 0, 28));
                $methodCode = 'NETBANKING_SIMULATED';
                $methodDisplay = 'Net Banking (Simulated - ' . $safeBank . ')';
            }

            $creatorId = !empty($camp['selected_creator_id']) ? (int)$camp['selected_creator_id'] : null;
            $gateway = (string)$order['gateway'];
            $rzpPaymentId = trim((string)($payload['razorpay_payment_id'] ?? ''));
            $rzpOrderId = trim((string)($payload['razorpay_order_id'] ?? ($order['gateway_order_id'] ?? '')));
            $rzpSignature = trim((string)($payload['razorpay_signature'] ?? ''));

            $verifyError = null;
            if ($simulateFail) {
                $verifyError = $failReasonIn !== '' ? $failReasonIn : 'Payment declined or cancelled by user during checkout.';
            } elseif ($gateway === 'RAZORPAY_TEST') {
                if (!$cfg['razorpay_enabled']) {
                    $verifyError = 'Razorpay test credentials are not configured on the server.';
                } elseif ($rzpPaymentId === '' || $rzpOrderId === '' || $rzpSignature === '' || $rzpOrderId !== (string)$order['gateway_order_id']) {
                    $verifyError = 'Incomplete or mismatched Razorpay payment verification parameters.';
                } else {
                    $expectedSig = hash_hmac('sha256', $rzpOrderId . '|' . $rzpPaymentId, $cfg['key_secret']);
                    if (!hash_equals($expectedSig, $rzpSignature)) {
                        $verifyError = 'Server-side Razorpay signature verification failed.';
                    }
                }
            }

            if ($verifyError !== null) {
                Database::execute(
                    "UPDATE escrow_payment_orders SET status = 'FAILED', failure_reason = ? WHERE id = ?",
                    [substr($verifyError, 0, 255), (int)$order['id']]
                );
                Database::execute(
                    "UPDATE campaign_offers SET escrow_status = 'FAILED' WHERE campaign_id = ? AND status = 'ACCEPTED' AND escrow_status != 'FUNDED'",
                    [$campaignId]
                );
                $failRef = 'FAIL-' . strtoupper(bin2hex(random_bytes(5)));
                Database::execute(
                    "INSERT INTO escrow_transactions
                        (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, payment_mode, gateway_order_id, notes)
                     VALUES (?, ?, ?, 'PAYMENT_FAILED', ?, 'FAILED', ?, ?, ?, ?)",
                    [$campaignId, $brandId, $creatorId, $totalPayable, $failRef, $gateway, $rzpOrderId ?: null, substr("Payment failed: {$verifyError}", 0, 255)]
                );
                DemoDataService::addAuditLog('escrow', $campaignId, 'ESCROW_PAYMENT_FAILED', $verifyError, $brandId);
                if ($pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return [
                    'success' => false,
                    'payment_failed' => true,
                    'payment_status' => 'FAILED',
                    'tx_reference' => $failRef,
                    'error' => $verifyError,
                ];
            }

            // Escrow-held funds reserve ONLY the agreed campaign amount ($collabAmount).
            // Brand pays $totalPayable ($collabAmount + $feeAmount + $gstAmount); fee & GST are recorded separately.
            $finalPaymentId = $rzpPaymentId !== '' ? $rzpPaymentId : ('DEMO-PAY-' . strtoupper(bin2hex(random_bytes(4))));
            $holdRef = (string)$order['tx_reference'];
            $invoiceNo = 'CT-INV-' . date('Y') . '-' . str_pad((string)$order['id'], 5, '0', STR_PAD_LEFT);
            $snapLegal = trim((string)($order['platform_legal_name'] ?? ''));
            $snapGstin = trim((string)($order['gstin_number'] ?? ''));
            $snapAddr = trim((string)($order['platform_billing_address'] ?? ''));
            $snapCalcMode = trim((string)($order['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP')) ?: 'BRAND_PAYS_ON_TOP';
            $taxCfg = self::getPlatformTaxSettings();
            if ($snapLegal === '' && !empty($taxCfg['platform_legal_name'])) $snapLegal = $taxCfg['platform_legal_name'];
            if ($snapGstin === '' && !empty($taxCfg['gstin_number'])) $snapGstin = $taxCfg['gstin_number'];
            if ($snapAddr === '' && !empty($taxCfg['platform_billing_address'])) $snapAddr = $taxCfg['platform_billing_address'];
            $hasGstReg = ($snapLegal !== '' && $snapGstin !== '' && $snapAddr !== '');
            $isDemoPayment = ($gateway === 'DEMO_SIMULATED' || !empty($taxCfg['gst_demo_mode']) || !$hasGstReg) ? 1 : 0;
            $taxDisclaimer = $hasGstReg && empty($taxCfg['gst_demo_mode'])
                ? 'Simulated prototype receipt referencing configured tax settings (' . $snapLegal . ', GSTIN ' . $snapGstin . ').'
                : 'GST details not configured — Simulated prototype receipt only; not a legally valid GST tax invoice.';

            Database::execute(
                "UPDATE escrow_payment_orders
                 SET status = 'SUCCESS', amount = ?, base_amount = ?, platform_fee_pct = ?, platform_fee_amount = ?, gst_rate_pct = ?, gst_amount = ?, total_payable_amount = ?, payment_method = ?, gateway_payment_id = ?, gateway_signature = ?, invoice_number = ?, verified_at = NOW()
                 WHERE id = ?",
                [$totalPayable, $collabAmount, $feePct, $feeAmount, $gstPct, $gstAmount, $totalPayable, substr($methodDisplay, 0, 60), $finalPaymentId, $rzpSignature ?: 'DEMO_VERIFIED', $invoiceNo, (int)$order['id']]
            );

            Database::execute(
                "UPDATE campaigns SET status = 'FUNDS_HELD', commission_pct = ?, refund_requested = 0, refund_reason = NULL WHERE id = ?",
                [$feePct, $campaignId]
            );
            Database::execute(
                "UPDATE campaign_offers SET escrow_status = 'FUNDED' WHERE campaign_id = ? AND status = 'ACCEPTED'",
                [$campaignId]
            );
            Database::execute(
                "UPDATE users SET simulated_balance = simulated_balance - ? WHERE id = ?",
                [$totalPayable, $brandId]
            );

            Database::execute(
                "INSERT INTO escrow_transactions
                    (campaign_id, collaboration_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, gateway_order_id, gateway_payment_id, notes)
                 VALUES (?, ?, ?, ?, 'DEPOSIT_SIMULATED', ?, ?, 0.00, ?, 'HELD', ?, ?, ?, ?, ?)",
                [
                    $campaignId,
                    DemoDataService::resolveCollaborationId($campaignId, $creatorId),
                    $brandId,
                    $creatorId,
                    $collabAmount,
                    $collabAmount,
                    $feePct,
                    $holdRef,
                    substr($methodCode, 0, 40),
                    $rzpOrderId ?: null,
                    $finalPaymentId,
                    "{$methodDisplay} secured " . formatINR($collabAmount) . " in creator escrow (Brand paid total " . formatINR($totalPayable) . " incl. Fee " . formatINR($feeAmount) . " + GST " . formatINR($gstAmount) . "; Receipt {$invoiceNo})",
                ]
            );
            $depositEscrowTxId = (int)Database::lastInsertId();
            $brandBalAfterPg = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
            WalletBankService::recordTransactionInTx([
                'user_id' => $brandId,
                'campaign_id' => $campaignId,
                'related_escrow_tx_id' => $depositEscrowTxId > 0 ? $depositEscrowTxId : null,
                'reference_code' => $holdRef,
                'idempotency_key' => 'wt_pg_hold_' . $holdRef,
                'transaction_type' => 'ESCROW_HOLD',
                'direction' => 'DEBIT',
                'amount' => $totalPayable,
                'balance_after' => $brandBalAfterPg,
                'payment_method' => substr($methodCode, 0, 40),
                'status' => 'COMPLETED',
                'notes' => "Escrow funded for '{$camp['title']}' (" . formatINR($collabAmount) . " escrow + " . formatINR($feeAmount) . " fee + " . formatINR($gstAmount) . " GST)",
            ]);

            if ($feeAmount > 0) {
                Database::execute(
                    "INSERT INTO platform_revenue_ledger
                        (campaign_id, payment_order_id, escrow_tx_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
                     VALUES (?, ?, ?, ?, ?, 'PLATFORM_COMMISSION', ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $campaignId,
                        (int)$order['id'],
                        $depositEscrowTxId > 0 ? $depositEscrowTxId : null,
                        $brandId,
                        $creatorId,
                        $collabAmount,
                        $feePct,
                        $feeAmount,
                        $gateway,
                        $isDemoPayment,
                        'FEE-ORD-' . (int)$order['id'],
                        "Platform service fee ({$feePct}%) paid separately by Brand for '{$camp['title']}'",
                    ]
                );
            }

            if ($gstAmount > 0) {
                Database::execute(
                    "INSERT INTO platform_revenue_ledger
                        (campaign_id, payment_order_id, escrow_tx_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
                     VALUES (?, ?, ?, ?, ?, 'GST_COLLECTED', ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $campaignId,
                        (int)$order['id'],
                        $depositEscrowTxId > 0 ? $depositEscrowTxId : null,
                        $brandId,
                        $creatorId,
                        $feeAmount,
                        $gstPct,
                        $gstAmount,
                        $gateway,
                        $isDemoPayment,
                        'GST-ORD-' . (int)$order['id'],
                        "Simulated GST ({$gstPct}% on Platform Service Fee " . formatINR($feeAmount) . ") for '{$camp['title']}'",
                    ]
                );
            }

            Database::execute(
                "INSERT INTO payment_invoices
                    (invoice_number, campaign_id, payment_order_id, brand_id, creator_id, collaboration_amount, platform_fee_pct, platform_fee_amount, gst_rate_pct, gst_amount, platform_legal_name, gstin_number, platform_billing_address, fee_calc_mode, total_payable_amount, payment_mode, is_demo, tax_disclaimer, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PAID')",
                [
                    $invoiceNo,
                    $campaignId,
                    (int)$order['id'],
                    $brandId,
                    $creatorId,
                    $collabAmount,
                    $feePct,
                    $feeAmount,
                    $gstPct,
                    $gstAmount,
                    $snapLegal !== '' ? $snapLegal : null,
                    $snapGstin !== '' ? $snapGstin : null,
                    $snapAddr !== '' ? $snapAddr : null,
                    $snapCalcMode,
                    $totalPayable,
                    $gateway,
                    $isDemoPayment,
                    $taxDisclaimer,
                ]
            );
            $invoiceId = (int)Database::lastInsertId();

            DemoDataService::addAuditLog(
                'escrow',
                $campaignId,
                'ESCROW_PAYMENT_VERIFIED',
                "Reserved " . formatINR($collabAmount) . " in creator escrow; Brand paid " . formatINR($totalPayable) . " (Fee {$feePct}%=" . formatINR($feeAmount) . ", GST {$gstPct}%=" . formatINR($gstAmount) . ") via {$methodDisplay} (TX: {$holdRef}; Receipt: {$invoiceNo})",
                $brandId
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            // Trigger automatic milestone release for funded initial stage (e.g. Application Confirmed 10%) without Admin approval!
            DemoDataService::processAutomaticMilestoneReleases($campaignId, $brandId);

            $acceptedOfferForNotif = Database::fetch(
                "SELECT id FROM campaign_offers WHERE campaign_id = ? AND status = 'ACCEPTED' ORDER BY id DESC LIMIT 1",
                [$campaignId]
            );
            $relOfferId = $acceptedOfferForNotif ? (int)$acceptedOfferForNotif['id'] : null;

            DemoDataService::addNotification([
                'user_id' => $brandId,
                'title' => 'Escrow Successfully Funded',
                'message' => formatINR($totalPayable) . " simulated payment completed (" . formatINR($collabAmount) . " creator escrow + " . formatINR($feeAmount) . " service fee + " . formatINR($gstAmount) . " GST) for '{$camp['title']}' via {$methodDisplay} (TX: {$holdRef}).",
                'type' => 'escrow',
                'link' => "invoice.php?campaign_id={$campaignId}",
                'related_campaign_id' => $campaignId,
                'related_invitation_id' => $relOfferId,
            ]);
            if ($creatorId) {
                DemoDataService::addNotification([
                    'user_id' => $creatorId,
                    'title' => 'Escrow Funded & Campaign Active',
                    'message' => "💰 Your brand has funded the campaign escrow for '{$camp['title']}'. Brand has secured " . formatINR($collabAmount) . " in escrow via {$methodDisplay} (TX: {$holdRef}). You can now begin your collaboration!",
                    'type' => 'escrow',
                    'link' => "campaigns/view.php?id={$campaignId}",
                    'related_campaign_id' => $campaignId,
                    'related_invitation_id' => $relOfferId,
                ]);
            }
            if (Database::isConnected()) {
                $admins = Database::query("SELECT id FROM users WHERE role = 'admin'");
                foreach ($admins as $adm) {
                    DemoDataService::addNotification([
                        'user_id' => (int)$adm['id'],
                        'title' => 'Escrow Funded & Campaign Activated',
                        'message' => formatINR($collabAmount) . " escrow + " . formatINR($feeAmount) . " fee + " . formatINR($gstAmount) . " GST funded for '{$camp['title']}' via {$methodDisplay} (TX: {$holdRef}, Receipt: {$invoiceNo}).",
                        'type' => 'escrow',
                        'link' => 'admin.php?tab=escrow',
                        'related_campaign_id' => $campaignId,
                        'related_invitation_id' => $relOfferId,
                    ]);
                }
            }

            return [
                'success' => true,
                'payment_status' => 'HELD',
                'tx_reference' => $holdRef,
                'invoice_id' => $invoiceId,
                'invoice_number' => $invoiceNo,
                'gateway' => $gateway,
                'payment_method_display' => $methodDisplay,
                'gateway_payment_id' => $finalPaymentId,
                'collaboration_amount' => $collabAmount,
                'collaboration_formatted' => formatINR($collabAmount),
                'creator_escrow_allocation' => $collabAmount,
                'creator_escrow_formatted' => formatINR($collabAmount),
                'platform_fee_pct' => $feePct,
                'platform_fee_amount' => $feeAmount,
                'platform_fee_formatted' => formatINR($feeAmount),
                'gst_rate_pct' => $gstPct,
                'gst_amount' => $gstAmount,
                'gst_formatted' => formatINR($gstAmount),
                'platform_charges_total' => round($feeAmount + $gstAmount, 2),
                'platform_charges_formatted' => formatINR($feeAmount + $gstAmount),
                'total_payable_amount' => $totalPayable,
                'total_payable_formatted' => formatINR($totalPayable),
                'amount' => $totalPayable,
                'amount_formatted' => formatINR($totalPayable),
                'platform_legal_name' => $snapLegal,
                'gstin_number' => $snapGstin,
                'platform_billing_address' => $snapAddr,
                'gst_configured' => $hasGstReg,
                'message' => "Escrow Successfully Funded! " . formatINR($collabAmount) . " secured for creator; Total paid " . formatINR($totalPayable) . " incl. " . formatINR($feeAmount) . " fee + " . formatINR($gstAmount) . " GST. ({$methodDisplay}; TX {$holdRef})",
            ];
        } catch (Exception $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[CreatorTrust] verifyAndCompletePayment error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Payment verification failed due to a server error.'];
        }
    }

    /**
     * Reverses platform commission & GST proportionally when a collaboration is refunded or cancelled.
     * Call inside the caller's active MySQL transaction BEFORE commit! Prevents duplicate reversal.
     */
    public static function reverseCommissionAndGstInTx(int $campaignId, float $refundedEscrowAmount, float $originalBudget, string $reason = ''): void {
        if (!Database::isConnected() || $campaignId <= 0 || $refundedEscrowAmount <= 0) {
            return;
        }
        $commRows = Database::query(
            "SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'PLATFORM_COMMISSION' ORDER BY id ASC FOR UPDATE",
            [$campaignId]
        );
        if (empty($commRows)) {
            return;
        }
        $alreadyReversed = Database::fetch(
            "SELECT id FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'COMMISSION_REVERSED' LIMIT 1 FOR UPDATE",
            [$campaignId]
        );
        if ($alreadyReversed) {
            return;
        }

        $totalCommRecorded = 0.0;
        foreach ($commRows as $cr) {
            $totalCommRecorded += (float)($cr['amount'] ?? 0);
        }
        $firstRow = $commRows[0];
        $ratio = ($originalBudget > 0) ? min(1.0, max(0.0, $refundedEscrowAmount / $originalBudget)) : 1.0;
        $revFee = round($totalCommRecorded * $ratio, 2);

        $orderId = !empty($firstRow['payment_order_id']) ? (int)$firstRow['payment_order_id'] : null;
        $brandId = (int)$firstRow['brand_id'];
        $creatorId = !empty($firstRow['creator_id']) ? (int)$firstRow['creator_id'] : null;
        $mode = (string)($firstRow['payment_mode'] ?? 'DEMO_SIMULATED');
        $isDemo = (int)($firstRow['is_demo'] ?? 1);
        $pctLabel = round($ratio * 100, 1);
        $noteSuffix = trim($reason) !== '' ? " ({$reason})" : '';

        if ($revFee > 0) {
            Database::execute(
                "INSERT INTO platform_revenue_ledger
                    (campaign_id, payment_order_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
                 VALUES (?, ?, ?, ?, 'COMMISSION_REVERSED', ?, ?, ?, ?, ?, ?, ?)",
                [
                    $campaignId,
                    $orderId,
                    $brandId,
                    $creatorId,
                    $totalCommRecorded,
                    (float)$firstRow['rate_pct'],
                    $revFee,
                    $mode,
                    $isDemo,
                    'REV-FEE-' . $campaignId . '-' . ($orderId ?? 0),
                    "Commission reversed ({$pctLabel}% refund/cancellation){$noteSuffix}",
                ]
            );
        }

        // Proportionally reverse any GST_COLLECTED entries on this campaign if not already reversed
        $gstRows = Database::query(
            "SELECT * FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'GST_COLLECTED' ORDER BY id ASC FOR UPDATE",
            [$campaignId]
        );
        if (!empty($gstRows)) {
            $alreadyGstRev = Database::fetch(
                "SELECT id FROM platform_revenue_ledger WHERE campaign_id = ? AND entry_type = 'GST_REVERSED' LIMIT 1 FOR UPDATE",
                [$campaignId]
            );
            if (!$alreadyGstRev) {
                $totalGstRecorded = 0.0;
                foreach ($gstRows as $gr) {
                    $totalGstRecorded += (float)($gr['amount'] ?? 0);
                }
                $firstGst = $gstRows[0];
                $revGst = round($totalGstRecorded * $ratio, 2);
                if ($revGst > 0) {
                    Database::execute(
                        "INSERT INTO platform_revenue_ledger
                            (campaign_id, payment_order_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
                         VALUES (?, ?, ?, ?, 'GST_REVERSED', ?, ?, ?, ?, ?, ?, ?)",
                        [
                            $campaignId,
                            !empty($firstGst['payment_order_id']) ? (int)$firstGst['payment_order_id'] : $orderId,
                            (int)$firstGst['brand_id'],
                            !empty($firstGst['creator_id']) ? (int)$firstGst['creator_id'] : $creatorId,
                            $totalGstRecorded,
                            (float)$firstGst['rate_pct'],
                            $revGst,
                            (string)($firstGst['payment_mode'] ?? $mode),
                            (int)($firstGst['is_demo'] ?? $isDemo),
                            'REV-GST-' . $campaignId . '-' . ($orderId ?? 0),
                            "Simulated GST reversed ({$pctLabel}% refund/cancellation){$noteSuffix}",
                        ]
                    );
                }
            }
        }

        if ($ratio >= 0.999) {
            Database::execute("UPDATE payment_invoices SET status = 'REFUNDED' WHERE campaign_id = ?", [$campaignId]);
        }
    }

    /**
     * Fetches a simulated payment receipt / invoice by campaign ID or invoice number,
     * enriched with Brand, Creator, and Campaign details.
     */
    public static function getPaymentInvoice(int $campaignId = 0, ?string $invoiceNo = null): ?array {
        if (!Database::isConnected()) {
            return null;
        }
        $sql = "SELECT pi.*,
                       c.title AS campaign_title, c.platform,
                       ub.name AS brand_name, ub.email AS brand_email,
                       uc.name AS creator_name, uc.handle AS creator_handle,
                       epo.tx_reference, epo.gateway_payment_id, epo.payment_method, epo.verified_at
                FROM payment_invoices pi
                JOIN campaigns c ON pi.campaign_id = c.id
                JOIN users ub ON pi.brand_id = ub.id
                LEFT JOIN users uc ON pi.creator_id = uc.id
                LEFT JOIN escrow_payment_orders epo ON pi.payment_order_id = epo.id";
        if ($invoiceNo !== null && $invoiceNo !== '') {
            $row = Database::fetch($sql . " WHERE pi.invoice_number = ? ORDER BY pi.id DESC LIMIT 1", [$invoiceNo]);
            return $row ?: null;
        }
        if ($campaignId > 0) {
            $row = Database::fetch($sql . " WHERE pi.campaign_id = ? ORDER BY pi.id DESC LIMIT 1", [$campaignId]);
            return $row ?: null;
        }
        return null;
    }

    /**
     * Centralized Admin Finance Statistics — delegates directly to the SINGLE financial ledger truth.
     */
    public static function getAdminPlatformRevenueStats(): array {
        require_once __DIR__ . '/DemoDataService.php';
        $central = DemoDataService::getCentralizedFinanceLedger();
        $cfg = self::getPlatformTaxSettings();
        return [
            'tax_settings' => $cfg,
            'total_collaborations_funded' => (int)$central['total_collaborations_funded'],
            'gross_commission_earned' => (float)$central['gross_commission_earned'],
            'reversed_commission' => (float)$central['reversed_commission'],
            'net_platform_commission' => (float)$central['platform_earnings'],
            'total_gst_collected' => (float)($central['total_gst_collected'] ?? 0.0),
            'gst_reversed' => (float)($central['gst_reversed'] ?? 0.0),
            'total_gst_payable' => (float)($central['total_gst_payable'] ?? 0.0),
            'total_successful_transactions' => (int)$central['total_successful_transactions'],
            'pending_payments_count' => (int)$central['pending_funding_count'],
            'pending_payments_amount' => (float)$central['pending_funding_amount'],
            'refunds_count' => (int)$central['refunds_count'],
            'refunds_amount' => (float)$central['total_refunded'],
            'demo_commission_net' => (float)$central['platform_earnings'],
            'live_commission_net' => 0.0,
            'revenue_by_month' => $central['monthly_earnings'],
            'ledger_entries' => $central['ledger_entries'],
            'total_escrow_balance' => (float)$central['escrow_held'],
            'total_creator_payouts' => (float)$central['creator_payouts'],
            'pending_funds_amount' => (float)$central['pending_funding_amount'],
            'pending_refunds_count' => (int)$central['pending_refunds_count'],
            'pending_refunds_amount' => (float)$central['pending_refunds_amount'],
            'campaign_commissions' => $central['campaign_commissions'],
            'invoices' => $central['invoices'],
        ];
    }
}
