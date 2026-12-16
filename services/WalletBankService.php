<?php
/**
 * CreatorTrust — Unified Simulated Bank Account & Wallet Ledger Service
 * Extends existing users.simulated_balance, escrow_transactions, settlements, and creator_withdrawals.
 * All bank verifications, top-ups, and withdrawals remain strictly simulated for academic prototype use.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

class WalletBankService {

    private static function getCipherKey(): string {
        $rawKey = trim((string)(getenv('BANK_ENCRYPTION_KEY') ?: getenv('APP_ENCRYPTION_KEY') ?: ($_ENV['BANK_ENCRYPTION_KEY'] ?? $_ENV['APP_ENCRYPTION_KEY'] ?? '')));
        if ($rawKey === '') {
            $cfg = require __DIR__ . '/../config/config.php';
            $rawKey = trim((string)($cfg['security']['encryption_key'] ?? ''));
        }
        $lower = strtolower($rawKey);
        if (
            $rawKey === ''
            || str_contains($lower, 'change-me')
            || str_contains($lower, 'replace-with')
            || str_contains($lower, 'bankvault_2026')
        ) {
            throw new RuntimeException('Missing or insecure BANK_ENCRYPTION_KEY environment configuration.');
        }

        if (str_starts_with($rawKey, 'base64:')) {
            $decoded = base64_decode(substr($rawKey, 7), true);
            if ($decoded === false || strlen($decoded) < 32) {
                throw new RuntimeException('Invalid base64 BANK_ENCRYPTION_KEY length (expected >= 32 bytes).');
            }
            return substr($decoded, 0, 32);
        }

        if (ctype_xdigit($rawKey) && strlen($rawKey) >= 64) {
            $bin = hex2bin(substr($rawKey, 0, 64));
            if ($bin === false || strlen($bin) !== 32) {
                throw new RuntimeException('Invalid hex BANK_ENCRYPTION_KEY configuration.');
            }
            return $bin;
        }

        if (strlen($rawKey) < 32) {
            throw new RuntimeException('BANK_ENCRYPTION_KEY must be at least 32 characters (64 hex chars recommended).');
        }
        return hash('sha256', $rawKey, true);
    }

    public static function encryptAccountNumber(string $digits): string {
        $key = self::getCipherKey();
        $iv = random_bytes(16);
        if (function_exists('openssl_encrypt')) {
            $cipher = openssl_encrypt($digits, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
            if ($cipher !== false) {
                $mac = hash_hmac('sha256', $iv . $cipher, $key, true);
                return 'v1:' . base64_encode($iv . $mac . $cipher);
            }
        }
        $tag = hash_hmac('sha256', $digits, $key, true);
        return 'h1:' . base64_encode($iv . $tag);
    }

    public static function hashAccountNumber(int $userId, string $digits): string {
        return hash_hmac('sha256', $userId . '|' . $digits, self::getCipherKey());
    }

    public static function maskAccountNumber(string $digits): string {
        $clean = preg_replace('/\D/', '', $digits);
        $last4 = strlen($clean) >= 4 ? substr($clean, -4) : str_pad($clean, 4, 'X', STR_PAD_LEFT);
        return 'XXXX XXXX ' . $last4;
    }

    public static function sanitizeDisplayMethod(string $method): string {
        $up = strtoupper(trim($method));
        return match ($up) {
            'UPI_SIMULATED' => 'UPI (Simulated)',
            'CARD_SIMULATED' => 'Debit/Credit Card (Simulated)',
            'NETBANKING_SIMULATED' => 'Net Banking (Simulated)',
            'BANK_TRANSFER_SIMULATED' => 'Bank Transfer (Simulated)',
            'RAZORPAY_TEST' => 'Razorpay Test Mode',
            'DEMO_SIMULATED', 'SIMULATED_WALLET' => 'CreatorTrust Simulated Wallet',
            default => trim($method) !== '' ? ucwords(strtolower(str_replace('_', ' ', $method))) : 'Simulated Wallet',
        };
    }

    public static function mapWalletTypeLabel(string $typeCode): string {
        return match (strtoupper(trim($typeCode))) {
            'MONEY_ADDED' => 'Money Added',
            'ESCROW_HOLD' => 'Escrow Hold',
            'ESCROW_RELEASE' => 'Escrow Release',
            'CREATOR_PAYMENT' => 'Creator Payment',
            'BANK_WITHDRAWAL' => 'Bank Withdrawal',
            'REFUND' => 'Refund',
            default => ucwords(strtolower(str_replace('_', ' ', $typeCode))),
        };
    }

    public static function mapWalletStatusLabel(string $status): string {
        return match (strtoupper(trim($status))) {
            'COMPLETED', 'RELEASED', 'HELD', 'REFUNDED' => 'Completed',
            'PENDING', 'INITIATED' => 'Pending',
            'FAILED' => 'Failed',
            default => ucfirst(strtolower($status)),
        };
    }

    /**
     * Validate bank account fields strictly without storing any PIN/CVV/OTP/password.
     */
    public static function validateBankInput(array $input, bool $isEdit = false): array {
        $bankName = trim(strip_tags((string)($input['bank_name'] ?? '')));
        $holderName = trim(strip_tags((string)($input['account_holder_name'] ?? '')));
        $rawAcct = preg_replace('/[\s\-]/', '', (string)($input['account_number'] ?? ''));
        $rawConf = preg_replace('/[\s\-]/', '', (string)($input['confirm_account_number'] ?? ''));
        $ifsc = strtoupper(trim((string)($input['ifsc_code'] ?? '')));
        $rawMobile = preg_replace('/[\s\-\(\)]/', '', (string)($input['registered_mobile'] ?? ''));
        if (str_starts_with($rawMobile, '+91') && strlen($rawMobile) === 13) {
            $rawMobile = substr($rawMobile, 3);
        } elseif (str_starts_with($rawMobile, '91') && strlen($rawMobile) === 12) {
            $rawMobile = substr($rawMobile, 2);
        } elseif (str_starts_with($rawMobile, '0') && strlen($rawMobile) === 11) {
            $rawMobile = substr($rawMobile, 1);
        }
        $acctType = strtoupper(trim((string)($input['account_type'] ?? 'SAVINGS')));
        $isPrimary = !empty($input['is_primary']) ? 1 : 0;

        if (strlen($bankName) < 2 || strlen($bankName) > 100 || !preg_match('/^[a-zA-Z0-9\s\.\-&()]+$/', $bankName)) {
            return ['valid' => false, 'error' => 'Please enter a valid Bank Name (2–100 characters).'];
        }
        if (strlen($holderName) < 2 || strlen($holderName) > 100 || !preg_match('/^[a-zA-Z\s\.\-\']+$/', $holderName)) {
            return ['valid' => false, 'error' => 'Please enter a valid Account Holder Name (letters and spaces only).'];
        }

        $acctProvided = ($rawAcct !== '' || $rawConf !== '');
        if (!$isEdit || $acctProvided) {
            if (!preg_match('/^\d{9,18}$/', $rawAcct)) {
                return ['valid' => false, 'error' => 'Account Number must contain 9 to 18 digits only.'];
            }
            if ($rawAcct !== $rawConf) {
                return ['valid' => false, 'error' => 'Account Number and Confirm Account Number do not match.'];
            }
        }

        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            return ['valid' => false, 'error' => 'Invalid IFSC Code format. Expected 11 characters (e.g., HDFC0001234).'];
        }
        if (!preg_match('/^[6-9]\d{9}$/', $rawMobile)) {
            return ['valid' => false, 'error' => 'Please enter a valid 10-digit registered mobile number.'];
        }
        if (!in_array($acctType, ['SAVINGS', 'CURRENT'], true)) {
            return ['valid' => false, 'error' => 'Account Type must be either Savings or Current.'];
        }

        return [
            'valid' => true,
            'bank_name' => $bankName,
            'account_holder_name' => $holderName,
            'account_number' => $acctProvided ? $rawAcct : null,
            'ifsc_code' => $ifsc,
            'registered_mobile' => $rawMobile,
            'account_type' => $acctType,
            'is_primary' => $isPrimary,
        ];
    }

    private static function assertUserCanOwnBank(int $userId): ?array {
        $u = Database::fetch(
            "SELECT id, name, role, status, simulated_balance FROM users WHERE id = ? LIMIT 1",
            [$userId]
        );
        if (!$u) {
            return null;
        }
        $role = strtolower((string)($u['role'] ?? ''));
        if (!in_array($role, ['creator', 'brand'], true)) {
            return null;
        }
        return $u;
    }

    /**
     * List saved bank accounts for one user (strictly masked; never returns encrypted/full numbers).
     */
    public static function getUserBankAccounts(int $userId): array {
        if (!Database::isConnected() || $userId <= 0) {
            return [];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();
        try {
            $rows = Database::query(
                "SELECT b.id, b.user_id, b.bank_name, b.account_holder_name, b.account_last4, b.account_masked,
                        b.ifsc_code, b.registered_mobile, b.account_type, b.is_primary, b.verification_status,
                        b.created_at, b.updated_at,
                        (SELECT COUNT(*) FROM wallet_transactions wt WHERE wt.bank_account_id = b.id AND wt.user_id = b.user_id AND wt.transaction_type = 'BANK_WITHDRAWAL' AND wt.status = 'PENDING') AS pending_wt_cnt,
                        (SELECT COUNT(*) FROM creator_withdrawals cw WHERE cw.bank_account_id = b.id AND cw.creator_id = b.user_id AND cw.status = 'PENDING') AS pending_cw_cnt
                 FROM user_bank_accounts b
                 WHERE b.user_id = ?
                 ORDER BY b.is_primary DESC, b.id DESC",
                [$userId]
            );
            foreach ($rows as &$r) {
                $r['id'] = (int)$r['id'];
                $r['user_id'] = (int)$r['user_id'];
                $r['is_primary'] = !empty($r['is_primary']);
                $r['has_pending_withdrawal'] = ((int)($r['pending_wt_cnt'] ?? 0) + (int)($r['pending_cw_cnt'] ?? 0)) > 0;
                $mob = (string)($r['registered_mobile'] ?? '');
                $r['mobile_masked'] = strlen($mob) >= 4 ? ('XXXXXX' . substr($mob, -4)) : $mob;
                $r['display_label'] = $r['bank_name'] . ' • ' . $r['account_masked'] . ' (' . ucfirst(strtolower($r['account_type'])) . ')';
            }
            return $rows;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getUserBankAccounts error: ' . $e->getMessage());
            return [];
        }
    }

    public static function addUserBankAccount(int $userId, array $input): array {
        if (!Database::isConnected() || $userId <= 0) {
            return ['success' => false, 'error' => 'Database connection and authentication required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();
        $user = self::assertUserCanOwnBank($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'Unauthorized: Only Creator and Brand accounts can manage bank accounts.'];
        }
        $val = self::validateBankInput($input, false);
        if (empty($val['valid'])) {
            return ['success' => false, 'error' => $val['error']];
        }

        $pdo = Database::getConnection();
        try {
            $digits = (string)$val['account_number'];
            $acctHash = self::hashAccountNumber($userId, $digits);
            $acctEnc = self::encryptAccountNumber($digits);
            $last4 = substr($digits, -4);
            $masked = self::maskAccountNumber($digits);

            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $existingCntRow = Database::fetch(
                "SELECT COUNT(*) AS cnt FROM user_bank_accounts WHERE user_id = ? FOR UPDATE",
                [$userId]
            );
            $existingCnt = (int)($existingCntRow['cnt'] ?? 0);
            $dupAcct = Database::fetch(
                "SELECT id FROM user_bank_accounts WHERE user_id = ? AND account_number_hash = ? LIMIT 1 FOR UPDATE",
                [$userId, $acctHash]
            );
            if ($dupAcct) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'This bank account number is already linked to your profile.'];
            }

            $makePrimary = ($existingCnt === 0 || !empty($val['is_primary'])) ? 1 : 0;
            if ($makePrimary === 1 && $existingCnt > 0) {
                Database::execute("UPDATE user_bank_accounts SET is_primary = 0 WHERE user_id = ?", [$userId]);
            }

            Database::execute(
                "INSERT INTO user_bank_accounts
                    (user_id, bank_name, account_holder_name, account_number_encrypted, account_number_hash, account_last4, account_masked, ifsc_code, registered_mobile, account_type, is_primary, verification_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'SIMULATED_VERIFIED')",
                [
                    $userId,
                    $val['bank_name'],
                    $val['account_holder_name'],
                    $acctEnc,
                    $acctHash,
                    $last4,
                    $masked,
                    $val['ifsc_code'],
                    $val['registered_mobile'],
                    $val['account_type'],
                    $makePrimary,
                ]
            );
            $newId = (int)Database::lastInsertId();

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('user', ?, 'BANK_ACCOUNT_ADDED', ?, ?, ?)",
                [
                    $userId,
                    "Linked simulated bank account #{$newId}: {$val['bank_name']} ({$masked}, IFSC: {$val['ifsc_code']}, Type: {$val['account_type']}, Primary: " . ($makePrimary ? 'Yes' : 'No') . ")",
                    $userId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'account_id' => $newId,
                'account_masked' => $masked,
                'is_primary' => (bool)$makePrimary,
                'message' => "Simulated bank account {$val['bank_name']} ({$masked}) linked successfully.",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] addUserBankAccount error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to save bank account right now.'];
        }
    }

    public static function updateUserBankAccount(int $userId, int $accountId, array $input): array {
        if (!Database::isConnected() || $userId <= 0 || $accountId <= 0) {
            return ['success' => false, 'error' => 'Valid bank account selection required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();
        if (!self::assertUserCanOwnBank($userId)) {
            return ['success' => false, 'error' => 'Unauthorized: Only Creator and Brand accounts can manage bank accounts.'];
        }

        $val = self::validateBankInput($input, true);
        if (empty($val['valid'])) {
            return ['success' => false, 'error' => $val['error']];
        }

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $existing = Database::fetch(
                "SELECT * FROM user_bank_accounts WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
                [$accountId, $userId]
            );
            if (!$existing) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized or bank account not found.'];
            }

            $acctEnc = (string)$existing['account_number_encrypted'];
            $acctHash = (string)$existing['account_number_hash'];
            $last4 = (string)$existing['account_last4'];
            $masked = (string)$existing['account_masked'];

            if (!empty($val['account_number'])) {
                $digits = (string)$val['account_number'];
                $newHash = self::hashAccountNumber($userId, $digits);
                $dup = Database::fetch(
                    "SELECT id FROM user_bank_accounts WHERE user_id = ? AND account_number_hash = ? AND id != ? LIMIT 1 FOR UPDATE",
                    [$userId, $newHash, $accountId]
                );
                if ($dup) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Another saved bank account already uses that account number.'];
                }
                $acctEnc = self::encryptAccountNumber($digits);
                $acctHash = $newHash;
                $last4 = substr($digits, -4);
                $masked = self::maskAccountNumber($digits);
            }

            $makePrimary = !empty($val['is_primary']) ? 1 : (!empty($existing['is_primary']) ? 1 : 0);
            if ($makePrimary === 1) {
                Database::execute("UPDATE user_bank_accounts SET is_primary = 0 WHERE user_id = ? AND id != ?", [$userId, $accountId]);
            }

            Database::execute(
                "UPDATE user_bank_accounts
                 SET bank_name = ?, account_holder_name = ?, account_number_encrypted = ?, account_number_hash = ?,
                     account_last4 = ?, account_masked = ?, ifsc_code = ?, registered_mobile = ?, account_type = ?, is_primary = ?
                 WHERE id = ? AND user_id = ?",
                [
                    $val['bank_name'],
                    $val['account_holder_name'],
                    $acctEnc,
                    $acctHash,
                    $last4,
                    $masked,
                    $val['ifsc_code'],
                    $val['registered_mobile'],
                    $val['account_type'],
                    $makePrimary,
                    $accountId,
                    $userId,
                ]
            );

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('user', ?, 'BANK_ACCOUNT_UPDATED', ?, ?, ?)",
                [
                    $userId,
                    "Updated bank account #{$accountId}: {$val['bank_name']} ({$masked}, IFSC: {$val['ifsc_code']}, Type: {$val['account_type']})",
                    $userId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'account_id' => $accountId,
                'account_masked' => $masked,
                'message' => "Bank account {$val['bank_name']} ({$masked}) updated successfully.",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] updateUserBankAccount error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to update bank account.'];
        }
    }

    public static function setPrimaryBankAccount(int $userId, int $accountId): array {
        if (!Database::isConnected() || $userId <= 0 || $accountId <= 0) {
            return ['success' => false, 'error' => 'Valid bank account selection required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();
        if (!self::assertUserCanOwnBank($userId)) {
            return ['success' => false, 'error' => 'Unauthorized: Only Creator and Brand accounts can manage bank accounts.'];
        }

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $acct = Database::fetch(
                "SELECT id, bank_name, account_masked FROM user_bank_accounts WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
                [$accountId, $userId]
            );
            if (!$acct) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized or bank account not found.'];
            }

            Database::execute("UPDATE user_bank_accounts SET is_primary = 0 WHERE user_id = ?", [$userId]);
            Database::execute("UPDATE user_bank_accounts SET is_primary = 1 WHERE id = ? AND user_id = ?", [$accountId, $userId]);

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('user', ?, 'BANK_ACCOUNT_PRIMARY_SET', ?, ?, ?)",
                [
                    $userId,
                    "Set primary bank account #{$accountId}: {$acct['bank_name']} ({$acct['account_masked']})",
                    $userId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'message' => "{$acct['bank_name']} ({$acct['account_masked']}) is now your Primary Bank Account.",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] setPrimaryBankAccount error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to change primary bank account.'];
        }
    }

    public static function deleteUserBankAccount(int $userId, int $accountId): array {
        if (!Database::isConnected() || $userId <= 0 || $accountId <= 0) {
            return ['success' => false, 'error' => 'Valid bank account selection required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();
        if (!self::assertUserCanOwnBank($userId)) {
            return ['success' => false, 'error' => 'Unauthorized: Only Creator and Brand accounts can manage bank accounts.'];
        }

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $acct = Database::fetch(
                "SELECT id, bank_name, account_masked, is_primary FROM user_bank_accounts WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
                [$accountId, $userId]
            );
            if (!$acct) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized or bank account not found.'];
            }

            // Prevent deletion if this account is referenced by any pending withdrawal
            $pendWt = Database::fetch(
                "SELECT id FROM wallet_transactions WHERE bank_account_id = ? AND user_id = ? AND transaction_type = 'BANK_WITHDRAWAL' AND status = 'PENDING' LIMIT 1 FOR UPDATE",
                [$accountId, $userId]
            );
            $pendCw = Database::fetch(
                "SELECT id FROM creator_withdrawals WHERE bank_account_id = ? AND creator_id = ? AND status = 'PENDING' LIMIT 1 FOR UPDATE",
                [$accountId, $userId]
            );
            if ($pendWt || $pendCw) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Cannot delete this bank account while it has a pending withdrawal.'];
            }

            Database::execute("DELETE FROM user_bank_accounts WHERE id = ? AND user_id = ?", [$accountId, $userId]);

            if (!empty($acct['is_primary'])) {
                $nextAcct = Database::fetch(
                    "SELECT id FROM user_bank_accounts WHERE user_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE",
                    [$userId]
                );
                if ($nextAcct) {
                    Database::execute("UPDATE user_bank_accounts SET is_primary = 1 WHERE id = ? AND user_id = ?", [(int)$nextAcct['id'], $userId]);
                }
            }

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('user', ?, 'BANK_ACCOUNT_DELETED', ?, ?, ?)",
                [
                    $userId,
                    "Deleted bank account #{$accountId}: {$acct['bank_name']} ({$acct['account_masked']})",
                    $userId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'message' => "Bank account {$acct['bank_name']} ({$acct['account_masked']}) removed.",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] deleteUserBankAccount error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to remove bank account.'];
        }
    }

    /**
     * Record a wallet transaction cleanly INSIDE the caller's existing MySQL transaction.
     * Deduplicates via idempotency_key so retries never create duplicate ledger rows.
     */
    public static function recordTransactionInTx(array $tx): ?int {
        if (!Database::isConnected()) {
            return null;
        }
        $userId = (int)($tx['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();

        $type = strtoupper(trim((string)($tx['transaction_type'] ?? 'MONEY_ADDED')));
        $allowedTypes = ['MONEY_ADDED', 'ESCROW_HOLD', 'ESCROW_RELEASE', 'CREATOR_PAYMENT', 'BANK_WITHDRAWAL', 'REFUND'];
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'MONEY_ADDED';
        }
        $dir = strtoupper(trim((string)($tx['direction'] ?? 'CREDIT')));
        if (!in_array($dir, ['CREDIT', 'DEBIT'], true)) {
            $dir = 'CREDIT';
        }
        $status = strtoupper(trim((string)($tx['status'] ?? 'COMPLETED')));
        if (!in_array($status, ['COMPLETED', 'PENDING', 'FAILED'], true)) {
            $status = 'COMPLETED';
        }

        $refCode = trim((string)($tx['reference_code'] ?? ''));
        if ($refCode === '') {
            $refCode = 'WLT-' . str_pad((string)$userId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
        }
        $idem = trim((string)($tx['idempotency_key'] ?? ''));
        if ($idem !== '') {
            $existing = Database::fetch(
                "SELECT id FROM wallet_transactions WHERE idempotency_key = ? LIMIT 1",
                [$idem]
            );
            if ($existing) {
                return (int)$existing['id'];
            }
        }

        $balAfter = isset($tx['balance_after']) ? round((float)$tx['balance_after'], 2) : null;
        if ($balAfter === null) {
            $uBal = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$userId]);
            $balAfter = $uBal ? round((float)$uBal['simulated_balance'], 2) : null;
        }

        Database::execute(
            "INSERT INTO wallet_transactions
                (user_id, campaign_id, bank_account_id, related_escrow_tx_id, related_withdrawal_id, reference_code, idempotency_key, transaction_type, direction, amount, balance_after, payment_method, bank_masked, status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $userId,
                !empty($tx['campaign_id']) ? (int)$tx['campaign_id'] : null,
                !empty($tx['bank_account_id']) ? (int)$tx['bank_account_id'] : null,
                !empty($tx['related_escrow_tx_id']) ? (int)$tx['related_escrow_tx_id'] : null,
                !empty($tx['related_withdrawal_id']) ? (int)$tx['related_withdrawal_id'] : null,
                substr($refCode, 0, 64),
                $idem !== '' ? substr($idem, 0, 96) : null,
                $type,
                $dir,
                round(max(0.0, (float)($tx['amount'] ?? 0)), 2),
                $balAfter,
                substr((string)($tx['payment_method'] ?? 'SIMULATED_WALLET'), 0, 60),
                !empty($tx['bank_masked']) ? substr((string)$tx['bank_masked'], 0, 160) : null,
                $status,
                !empty($tx['notes']) ? substr((string)$tx['notes'], 0, 255) : null,
            ]
        );
        return (int)Database::lastInsertId();
    }

    /**
     * Brand: Add simulated funds to Brand wallet (users.simulated_balance) atomically with idempotency.
     */
    public static function addBrandFunds(int $brandId, float $requestedAmount, string $paymentMethod = 'UPI_SIMULATED', string $idempotencyKey = ''): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid brand account required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();

        $amount = round($requestedAmount, 2);
        if ($amount <= 0.0) {
            return ['success' => false, 'error' => 'Please enter a valid amount greater than ₹0.00.'];
        }
        if ($amount > 10000000.0) {
            return ['success' => false, 'error' => 'Simulated top-up is capped at ₹1,00,00,000.00 per transaction.'];
        }

        $cleanMethod = in_array(strtoupper(trim($paymentMethod)), ['UPI_SIMULATED', 'CARD_SIMULATED', 'NETBANKING_SIMULATED', 'BANK_TRANSFER_SIMULATED', 'SIMULATED_WALLET'], true)
            ? strtoupper(trim($paymentMethod))
            : 'UPI_SIMULATED';
        $cleanIdem = trim($idempotencyKey) !== '' ? trim($idempotencyKey) : ('wlt_add_' . $brandId . '_' . bin2hex(random_bytes(8)));

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $brandRow = Database::fetch(
                "SELECT id, name, role, status, simulated_balance FROM users WHERE id = ? FOR UPDATE",
                [$brandId]
            );
            if (!$brandRow || strtolower((string)($brandRow['role'] ?? '')) !== 'brand') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized: Only Brand accounts can add Brand wallet funds.'];
            }
            if (strtoupper((string)($brandRow['status'] ?? 'ACTIVE')) === 'SUSPENDED') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Account suspended: wallet funding is disabled.'];
            }

            $dup = Database::fetch(
                "SELECT id, reference_code FROM wallet_transactions WHERE idempotency_key = ? LIMIT 1 FOR UPDATE",
                [$cleanIdem]
            );
            if ($dup) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate deposit prevented: This top-up request was already completed (Ref: ' . $dup['reference_code'] . ').'];
            }

            Database::execute(
                "UPDATE users SET simulated_balance = ROUND(simulated_balance + ?, 2) WHERE id = ?",
                [$amount, $brandId]
            );
            $newBal = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
            $refCode = 'WLT-ADD-' . str_pad((string)$brandId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));

            self::recordTransactionInTx([
                'user_id' => $brandId,
                'reference_code' => $refCode,
                'idempotency_key' => $cleanIdem,
                'transaction_type' => 'MONEY_ADDED',
                'direction' => 'CREDIT',
                'amount' => $amount,
                'balance_after' => $newBal,
                'payment_method' => $cleanMethod,
                'status' => 'COMPLETED',
                'notes' => 'Simulated wallet top-up (' . self::sanitizeDisplayMethod($cleanMethod) . ')',
            ]);

            DemoDataService::insertNotificationSafe(
                $brandId,
                'Wallet Balance Credited (Simulated)',
                formatINR($amount) . " was added to your Brand Wallet via " . self::sanitizeDisplayMethod($cleanMethod) . " (Ref: {$refCode}). Available Balance: " . formatINR($newBal) . ".",
                'escrow',
                'wallet.php',
                null,
                null,
                'wlt_add_' . $cleanIdem
            );

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('escrow', ?, 'BRAND_WALLET_ADDED', ?, ?, ?)",
                [
                    $brandId,
                    "Brand #{$brandId} added " . formatINR($amount) . " via {$cleanMethod} (Ref: {$refCode}). New balance: " . formatINR($newBal),
                    $brandId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'amount' => $amount,
                'new_balance' => $newBal,
                'reference_code' => $refCode,
                'message' => formatINR($amount) . " added to your simulated wallet (Ref: {$refCode}).",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') {
                return ['success' => false, 'error' => 'Duplicate deposit prevented.'];
            }
            error_log('[CreatorTrust] addBrandFunds error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to add funds right now.'];
        }
    }

    /**
     * Brand: Withdraw uncommitted available wallet balance ONLY (never locked escrow funds) to a saved bank account.
     */
    public static function withdrawBrandFunds(int $brandId, float $requestedAmount, int $bankAccountId, string $idempotencyKey = ''): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid brand account required.'];
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();

        $amount = round($requestedAmount, 2);
        if ($amount <= 0.0) {
            return ['success' => false, 'error' => 'Please enter a valid withdrawal amount greater than ₹0.00.'];
        }
        if ($bankAccountId <= 0) {
            return ['success' => false, 'error' => 'Please select one of your saved bank accounts before withdrawing.'];
        }
        $cleanIdem = trim($idempotencyKey) !== '' ? trim($idempotencyKey) : ('wlt_bwd_' . $brandId . '_' . bin2hex(random_bytes(8)));

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $brandRow = Database::fetch(
                "SELECT id, name, role, status, simulated_balance FROM users WHERE id = ? FOR UPDATE",
                [$brandId]
            );
            if (!$brandRow || strtolower((string)($brandRow['role'] ?? '')) !== 'brand') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized: Only Brand accounts can perform Brand wallet withdrawals.'];
            }
            if (strtoupper((string)($brandRow['status'] ?? 'ACTIVE')) === 'SUSPENDED') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Account suspended: withdrawals are disabled.'];
            }

            $dup = Database::fetch(
                "SELECT id, reference_code FROM wallet_transactions WHERE idempotency_key = ? LIMIT 1 FOR UPDATE",
                [$cleanIdem]
            );
            if ($dup) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate withdrawal prevented: This request has already been processed (Ref: ' . $dup['reference_code'] . ').'];
            }

            $bankRow = Database::fetch(
                "SELECT id, bank_name, account_masked, account_type, ifsc_code FROM user_bank_accounts WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
                [$bankAccountId, $brandId]
            );
            if (!$bankRow) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized or invalid bank account selected.'];
            }

            $heldRow = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS held_sum FROM escrow_transactions WHERE brand_id = ? AND status = 'HELD' FOR UPDATE",
                [$brandId]
            );
            $heldEscrow = round((float)($heldRow['held_sum'] ?? 0.0), 2);
            $availBal = round(max(0.0, (float)($brandRow['simulated_balance'] ?? 0.0)), 2);

            if ($availBal <= 0.0) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return [
                    'success' => false,
                    'error' => $heldEscrow > 0
                        ? 'No uncommitted balance available for withdrawal. Active escrow funds (' . formatINR($heldEscrow) . ') remain locked until settlement or approved refund.'
                        : 'No wallet balance available for withdrawal.',
                ];
            }
            if ($amount > $availBal + 0.001) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                $extraNote = $heldEscrow > 0
                    ? ' Held escrow funds (' . formatINR($heldEscrow) . ') cannot be withdrawn.'
                    : '';
                return [
                    'success' => false,
                    'error' => 'Withdrawal amount (' . formatINR($amount) . ') exceeds your available wallet balance (' . formatINR($availBal) . ').' . $extraNote,
                ];
            }
            $amount = min($amount, $availBal);

            Database::execute(
                "UPDATE users SET simulated_balance = ROUND(GREATEST(0, simulated_balance - ?), 2) WHERE id = ?",
                [$amount, $brandId]
            );
            $newBal = round(max(0.0, (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? ($availBal - $amount))), 2);

            $refCode = 'WLT-WD-' . str_pad((string)$brandId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
            $bankSummary = $bankRow['bank_name'] . ' • ' . $bankRow['account_masked'];

            self::recordTransactionInTx([
                'user_id' => $brandId,
                'bank_account_id' => $bankAccountId,
                'reference_code' => $refCode,
                'idempotency_key' => $cleanIdem,
                'transaction_type' => 'BANK_WITHDRAWAL',
                'direction' => 'DEBIT',
                'amount' => $amount,
                'balance_after' => $newBal,
                'payment_method' => 'BANK_TRANSFER_SIMULATED',
                'bank_masked' => $bankSummary,
                'status' => 'COMPLETED',
                'notes' => "Simulated brand withdrawal to {$bankSummary}",
            ]);

            DemoDataService::insertNotificationSafe(
                $brandId,
                'Wallet Withdrawal Completed (Simulated)',
                formatINR($amount) . " was withdrawn from your Brand Wallet to {$bankSummary} (Ref: {$refCode}). Remaining balance: " . formatINR($newBal) . ".",
                'escrow',
                'wallet.php',
                null,
                null,
                'wlt_bwd_' . $cleanIdem
            );

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('escrow', ?, 'BRAND_WALLET_WITHDRAWAL', ?, ?, ?)",
                [
                    $brandId,
                    "Brand #{$brandId} withdrew " . formatINR($amount) . " to {$bankSummary} (Ref: {$refCode}). Remaining balance: " . formatINR($newBal),
                    $brandId,
                    DemoDataService::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'amount' => $amount,
                'remaining_balance' => $newBal,
                'reference_code' => $refCode,
                'bank_summary' => $bankSummary,
                'message' => formatINR($amount) . " withdrawn to {$bankSummary} (Ref: {$refCode}).",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') {
                return ['success' => false, 'error' => 'Duplicate withdrawal prevented.'];
            }
            error_log('[CreatorTrust] withdrawBrandFunds error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to complete withdrawal right now.'];
        }
    }

    /**
     * Unified Wallet Dashboard KPIs + Transaction History for Creator or Brand.
     * Merges live wallet_transactions with pre-existing historical escrow_transactions & creator_withdrawals without duplicates.
     */
    public static function getWalletDashboardData(int $userId, string $role): array {
        $roleLow = strtolower(trim($role));
        $out = [
            'available_balance' => 0.0,
            'pending_locked_earnings' => 0.0,
            'locked_items' => [],
            'total_money_added' => 0.0,
            'total_earned' => 0.0,
            'total_withdrawn' => 0.0,
            'total_escrow_held' => 0.0,
            'total_transactions' => 0,
            'bank_accounts' => [],
            'primary_bank' => null,
            'transactions' => [],
        ];
        if (!Database::isConnected() || $userId <= 0) {
            return $out;
        }
        DemoDataService::ensureWorkflowSchemaEnhancements();

        $uRow = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$userId]);
        $out['available_balance'] = round(max(0.0, (float)($uRow['simulated_balance'] ?? 0.0)), 2);
        $banks = self::getUserBankAccounts($userId);
        $out['bank_accounts'] = $banks;
        foreach ($banks as $bk) {
            if (!empty($bk['is_primary'])) {
                $out['primary_bank'] = $bk;
                break;
            }
        }
        if ($out['primary_bank'] === null && !empty($banks)) {
            $out['primary_bank'] = $banks[0];
        }

        // Load recorded wallet_transactions first (joined to settlement withdrawal eligibility)
        $wtRows = Database::query(
            "SELECT wt.*, c.title AS campaign_title,
                    s.withdrawal_status AS sett_withdrawal_status,
                    cm.condition_code AS sett_condition_code
             FROM wallet_transactions wt
             LEFT JOIN campaigns c ON wt.campaign_id = c.id
             LEFT JOIN settlements s ON (wt.transaction_type = 'CREATOR_PAYMENT' AND wt.related_escrow_tx_id IS NOT NULL AND s.escrow_id = wt.related_escrow_tx_id AND s.creator_id = wt.user_id)
             LEFT JOIN campaign_milestones cm ON s.milestone_id = cm.id
             WHERE wt.user_id = ?
             ORDER BY wt.created_at DESC, wt.id DESC",
            [$userId]
        );

        $seenRefs = [];
        $txList = [];
        foreach ($wtRows as $wr) {
            $ref = (string)($wr['reference_code'] ?? ('WLT-' . $wr['id']));
            $seenRefs[$ref] = true;
            $tCode = strtoupper((string)$wr['transaction_type']);
            $stCode = strtoupper((string)$wr['status']);
            $statusLabel = self::mapWalletStatusLabel($stCode);
            $isFirstLocked = false;
            if ($roleLow === 'creator' && $tCode === 'CREATOR_PAYMENT' && strtoupper((string)($wr['sett_condition_code'] ?? '')) === 'APPLICATION_APPROVED') {
                if (strtoupper((string)($wr['sett_withdrawal_status'] ?? 'AVAILABLE')) === 'LOCKED') {
                    $stCode = 'PENDING';
                    $statusLabel = 'First Payment – Locked';
                    $isFirstLocked = true;
                } else {
                    $stCode = 'COMPLETED';
                    $statusLabel = 'First Payment – Available for Withdrawal';
                }
            }
            $txList[] = [
                'reference_code' => $ref,
                'type_code' => $tCode,
                'type_label' => self::mapWalletTypeLabel($tCode),
                'direction' => strtoupper((string)$wr['direction']),
                'amount' => round((float)$wr['amount'], 2),
                'created_at' => (string)$wr['created_at'],
                'payment_method_code' => (string)$wr['payment_method'],
                'payment_method_label' => self::sanitizeDisplayMethod((string)$wr['payment_method']),
                'bank_masked' => !empty($wr['bank_masked']) ? (string)$wr['bank_masked'] : '—',
                'status' => $stCode,
                'status_label' => $statusLabel,
                'is_locked_first_payment' => $isFirstLocked,
                'campaign_id' => !empty($wr['campaign_id']) ? (int)$wr['campaign_id'] : null,
                'campaign_title' => (string)($wr['campaign_title'] ?? ''),
                'notes' => (string)($wr['notes'] ?? ''),
            ];
        }

        // Merge pre-existing historical escrow_transactions / creator_withdrawals not yet present in wallet_transactions
        if ($roleLow === 'creator') {
            $cwSummary = DemoDataService::getCreatorWithdrawalSummary($userId);
            $out['pending_locked_earnings'] = (float)($cwSummary['pending_locked_earnings'] ?? 0.0);
            $out['locked_items'] = $cwSummary['locked_items'] ?? [];
            $out['total_earned'] = (float)$cwSummary['total_amount_earned'];
            $out['total_withdrawn'] = (float)$cwSummary['total_amount_withdrawn'];
            $out['total_escrow_held'] = (float)$cwSummary['pending_escrow_amount'];

            foreach (($cwSummary['withdrawals'] ?? []) as $cw) {
                $wRef = (string)($cw['reference_code'] ?? '');
                if ($wRef !== '' && isset($seenRefs[$wRef])) {
                    continue;
                }
                if ($wRef !== '') $seenRefs[$wRef] = true;
                $wSt = strtoupper((string)($cw['status'] ?? 'COMPLETED'));
                $txList[] = [
                    'reference_code' => $wRef !== '' ? $wRef : ('WD-' . $cw['id']),
                    'type_code' => 'BANK_WITHDRAWAL',
                    'type_label' => 'Bank Withdrawal',
                    'direction' => 'DEBIT',
                    'amount' => round((float)($cw['amount'] ?? 0), 2),
                    'created_at' => (string)($cw['withdrawn_at'] ?? ''),
                    'payment_method_code' => (string)($cw['payout_method'] ?? 'SIMULATED_WALLET'),
                    'payment_method_label' => self::sanitizeDisplayMethod((string)($cw['payout_method'] ?? 'SIMULATED_WALLET')),
                    'bank_masked' => !empty($cw['bank_summary']) ? (string)$cw['bank_summary'] : '—',
                    'status' => $wSt,
                    'status_label' => self::mapWalletStatusLabel($wSt),
                    'campaign_id' => !empty($cw['campaign_id']) ? (int)$cw['campaign_id'] : null,
                    'campaign_title' => (string)($cw['campaign_name'] ?? ''),
                    'notes' => (string)($cw['notes'] ?? ''),
                ];
            }

            $histEsc = Database::query(
                "SELECT et.*, c.title AS campaign_title
                 FROM escrow_transactions et
                 LEFT JOIN campaigns c ON et.campaign_id = c.id
                 WHERE et.creator_id = ?
                 ORDER BY et.id DESC",
                [$userId]
            );
            foreach ($histEsc as $he) {
                $hType = strtoupper((string)($he['transaction_type'] ?? ''));
                $hStat = strtoupper((string)($he['status'] ?? ''));
                $hRef = (string)($he['reference_code'] ?? ('ESC-' . $he['id']));
                if (isset($seenRefs[$hRef]) || in_array($hType, ['PAYMENT_INITIATED', 'PAYMENT_FAILED'], true)) {
                    continue;
                }
                if ($hType === 'DEPOSIT_SIMULATED') {
                    $wType = ($hStat === 'RELEASED') ? 'ESCROW_RELEASE' : (($hStat === 'REFUNDED') ? 'REFUND' : 'ESCROW_HOLD');
                    $wDir = 'CREDIT';
                    $wStatus = ($hStat === 'FAILED') ? 'FAILED' : 'COMPLETED';
                } elseif ($hType === 'RELEASE_SIMULATED') {
                    $wType = 'CREATOR_PAYMENT';
                    $wDir = 'CREDIT';
                    $wStatus = 'COMPLETED';
                } elseif ($hType === 'REFUND_SIMULATED') {
                    $wType = 'REFUND';
                    $wDir = 'DEBIT';
                    $wStatus = 'COMPLETED';
                } else {
                    continue;
                }
                $seenRefs[$hRef] = true;
                $txList[] = [
                    'reference_code' => $hRef,
                    'type_code' => $wType,
                    'type_label' => self::mapWalletTypeLabel($wType),
                    'direction' => $wDir,
                    'amount' => round((float)($he['amount'] ?? 0), 2),
                    'created_at' => (string)($he['created_at'] ?? ''),
                    'payment_method_code' => (string)($he['payment_mode'] ?? 'DEMO_SIMULATED'),
                    'payment_method_label' => self::sanitizeDisplayMethod((string)($he['payment_mode'] ?? 'DEMO_SIMULATED')),
                    'bank_masked' => '—',
                    'status' => $wStatus,
                    'status_label' => self::mapWalletStatusLabel($wStatus),
                    'campaign_id' => !empty($he['campaign_id']) ? (int)$he['campaign_id'] : null,
                    'campaign_title' => (string)($he['campaign_title'] ?? ''),
                    'notes' => (string)($he['notes'] ?? ''),
                ];
            }
        } else {
            // Brand metrics
            $addedRow = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS added_sum FROM wallet_transactions WHERE user_id = ? AND transaction_type = 'MONEY_ADDED' AND status = 'COMPLETED'",
                [$userId]
            );
            $wdRow = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS wd_sum FROM wallet_transactions WHERE user_id = ? AND transaction_type = 'BANK_WITHDRAWAL' AND status = 'COMPLETED'",
                [$userId]
            );
            $heldRow = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS held_sum FROM escrow_transactions WHERE brand_id = ? AND status = 'HELD'",
                [$userId]
            );
            $out['total_money_added'] = round((float)($addedRow['added_sum'] ?? 0.0), 2);
            $out['total_withdrawn'] = round((float)($wdRow['wd_sum'] ?? 0.0), 2);
            $out['total_escrow_held'] = round((float)($heldRow['held_sum'] ?? 0.0), 2);

            $histEsc = Database::query(
                "SELECT et.*, c.title AS campaign_title
                 FROM escrow_transactions et
                 LEFT JOIN campaigns c ON et.campaign_id = c.id
                 WHERE et.brand_id = ?
                 ORDER BY et.id DESC",
                [$userId]
            );
            foreach ($histEsc as $he) {
                $hType = strtoupper((string)($he['transaction_type'] ?? ''));
                $hStat = strtoupper((string)($he['status'] ?? ''));
                $hRef = (string)($he['reference_code'] ?? ('ESC-' . $he['id']));
                if (isset($seenRefs[$hRef])) {
                    continue;
                }
                if ($hType === 'PAYMENT_INITIATED') {
                    continue;
                } elseif ($hType === 'PAYMENT_FAILED') {
                    $wType = 'ESCROW_HOLD';
                    $wDir = 'DEBIT';
                    $wStatus = 'FAILED';
                } elseif ($hType === 'DEPOSIT_SIMULATED') {
                    $wType = ($hStat === 'RELEASED') ? 'ESCROW_RELEASE' : 'ESCROW_HOLD';
                    $wDir = 'DEBIT';
                    $wStatus = 'COMPLETED';
                } elseif ($hType === 'RELEASE_SIMULATED') {
                    $wType = 'ESCROW_RELEASE';
                    $wDir = 'DEBIT';
                    $wStatus = 'COMPLETED';
                } elseif ($hType === 'REFUND_SIMULATED') {
                    $wType = 'REFUND';
                    $wDir = 'CREDIT';
                    $wStatus = 'COMPLETED';
                } else {
                    continue;
                }
                $seenRefs[$hRef] = true;
                $txList[] = [
                    'reference_code' => $hRef,
                    'type_code' => $wType,
                    'type_label' => self::mapWalletTypeLabel($wType),
                    'direction' => $wDir,
                    'amount' => round((float)($he['amount'] ?? 0), 2),
                    'created_at' => (string)($he['created_at'] ?? ''),
                    'payment_method_code' => (string)($he['payment_mode'] ?? 'DEMO_SIMULATED'),
                    'payment_method_label' => self::sanitizeDisplayMethod((string)($he['payment_mode'] ?? 'DEMO_SIMULATED')),
                    'bank_masked' => '—',
                    'status' => $wStatus,
                    'status_label' => self::mapWalletStatusLabel($wStatus),
                    'campaign_id' => !empty($he['campaign_id']) ? (int)$he['campaign_id'] : null,
                    'campaign_title' => (string)($he['campaign_title'] ?? ''),
                    'notes' => (string)($he['notes'] ?? ''),
                ];
            }
        }

        usort($txList, static function (array $a, array $b): int {
            $ta = strtotime((string)($a['created_at'] ?? '')) ?: 0;
            $tb = strtotime((string)($b['created_at'] ?? '')) ?: 0;
            return $tb <=> $ta;
        });

        $out['transactions'] = $txList;
        $out['total_transactions'] = count($txList);
        return $out;
    }
}
