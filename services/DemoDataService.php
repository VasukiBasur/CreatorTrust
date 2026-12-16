<?php
/**
 * CreatorTrust — Data & Simulation Service
 * Handles state management, transactional operations, and seamless fallbacks
 * between live MySQL PDO and session-persisted simulation.
 */

require_once __DIR__ . '/../config/config.php';
ctEnsureSessionStarted();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/ContentVerificationService.php';
require_once __DIR__ . '/WalletBankService.php';

class DemoDataService {
    private static string $stateFile = __DIR__ . '/../database/shared_state.json';

    /**
     * Initialize shared persistent state with realistic seed data if not set
     */
    public static function initState(): void {
        if (!file_exists(self::$stateFile)) {
            $initial = [
                'users' => self::getInitialUsers(),
                'campaigns' => self::getInitialCampaigns(),
                'offers' => self::getInitialOffers(),
                'deliverables' => self::getInitialDeliverables(),
                'verification_logs' => self::getInitialVerificationLogs(),
                'escrow_transactions' => self::getInitialEscrowTransactions(),
                'disputes' => self::getInitialDisputes(),
                'notifications' => self::getInitialNotifications(),
                'audit_logs' => self::getInitialAuditLogs(),
            ];
            @file_put_contents(self::$stateFile, json_encode($initial, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * Get validated client IP address.
     * Normalizes IPv6 loopback (::1) to 127.0.0.1 and respects genuine request source.
     * Does not trust spoofable proxy headers unless a verified reverse proxy is configured.
     */
    public static function getClientIp(): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if ($ip === '::1' || $ip === '::ffff:127.0.0.1') {
            return '127.0.0.1';
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }

    /**
     * Reset simulation data to defaults
     */
    public static function resetState(): void {
        @unlink(self::$stateFile);
        self::initState();
    }

    /**
     * Get entire state or specific slice from persistent shared storage
     */
    private static function getState(string $slice): array {
        self::initState();
        if (file_exists(self::$stateFile)) {
            $content = @file_get_contents(self::$stateFile);
            if ($content) {
                $decoded = json_decode($content, true);
                if (isset($decoded[$slice])) {
                    return $decoded[$slice];
                }
            }
        }
        return [];
    }

    /**
     * Save slice back to persistent shared storage
     */
    private static function saveState(string $slice, array $data): void {
        self::initState();
        $all = [];
        if (file_exists(self::$stateFile)) {
            $content = @file_get_contents(self::$stateFile);
            if ($content) {
                $all = json_decode($content, true) ?: [];
            }
        }
        $all[$slice] = $data;
        @file_put_contents(self::$stateFile, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    // =========================================================================
    // USERS MANAGEMENT
    // =========================================================================

    public static function getUsers(array $filters = []): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT id, name, email, role, status, handle, platform, bio, avatar_url, simulated_balance, created_at, updated_at FROM users WHERE 1=1";
                $params = [];
                if (!empty($filters['role']) && in_array($filters['role'], ['brand', 'creator', 'admin'], true)) {
                    $sql .= " AND role = ?";
                    $params[] = $filters['role'];
                }
                if (!empty($filters['status'])) {
                    $stUp = strtoupper(trim((string)$filters['status']));
                    if ($stUp === 'SUSPENDED') {
                        $sql .= " AND status = 'SUSPENDED'";
                    } elseif ($stUp === 'ACTIVE') {
                        $sql .= " AND status != 'SUSPENDED'";
                    }
                }
                if (!empty($filters['search'])) {
                    $q = '%' . trim($filters['search']) . '%';
                    $sql .= " AND (name LIKE ? OR email LIKE ? OR handle LIKE ?)";
                    $params[] = $q;
                    $params[] = $q;
                    $params[] = $q;
                }
                $sql .= " ORDER BY id ASC";
                $rows = Database::query($sql, $params);
                $indexed = [];
                foreach ($rows as $r) {
                    if (strtoupper((string)($r['status'] ?? 'ACTIVE')) !== 'SUSPENDED') {
                        $r['status'] = 'ACTIVE';
                    }
                    $indexed[$r['id']] = $r;
                }
                return $indexed;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getUsers MySQL error: " . $e->getMessage());
            }
        }
        $users = self::getState('users');
        if (!empty($filters['role'])) {
            $users = array_filter($users, fn($u) => ($u['role'] ?? '') === $filters['role']);
        }
        if (!empty($filters['status'])) {
            $stUp = strtoupper(trim((string)$filters['status']));
            if ($stUp === 'SUSPENDED') {
                $users = array_filter($users, fn($u) => strtoupper($u['status'] ?? 'ACTIVE') === 'SUSPENDED');
            } elseif ($stUp === 'ACTIVE') {
                $users = array_filter($users, fn($u) => strtoupper($u['status'] ?? 'ACTIVE') !== 'SUSPENDED');
            }
        }
        if (!empty($filters['search'])) {
            $q = strtolower(trim($filters['search']));
            $users = array_filter($users, fn($u) => str_contains(strtolower($u['name'] ?? ''), $q) || str_contains(strtolower($u['email'] ?? ''), $q) || str_contains(strtolower($u['handle'] ?? ''), $q));
        }
        return $users;
    }

    /**
     * Simplified user account management:
     * - suspend: sets status='SUSPENDED' (temporarily restricts login & protected routes; admin cannot suspend self or other admins)
     * - reactivate / unsuspend / activate: restores status='ACTIVE'
     */
    public static function performUserAccountAction(int $userId, string $intent, ?string $adminNotes = null, int $adminId = 1): array {
        $intent = strtolower(trim($intent));
        if (!in_array($intent, ['suspend', 'reactivate', 'unsuspend', 'activate'], true)) {
            return ['success' => false, 'error' => 'Only Suspend and Reactivate account actions are supported.'];
        }
        $existing = self::getUserById($userId);
        if (!$existing) {
            return ['success' => false, 'error' => 'Target user account not found.'];
        }
        if ($userId === $adminId) {
            return ['success' => false, 'error' => 'You cannot suspend or modify your own current administrator account.'];
        }
        if (strtolower((string)($existing['role'] ?? '')) === 'admin' && $intent === 'suspend') {
            return ['success' => false, 'error' => 'Protected administrator accounts cannot be suspended.'];
        }

        $oldStatus = strtoupper((string)($existing['status'] ?? 'ACTIVE'));
        $cleanNotes = trim((string)($adminNotes ?? ''));

        if ($intent === 'suspend') {
            $newStatus = 'SUSPENDED';
            $noteUse = $cleanNotes !== '' ? $cleanNotes : 'Account temporarily suspended by administrator.';
            $auditNewVal = "Status: SUSPENDED | Reason: {$noteUse}";
            $notifTitle = 'Account Suspended';
            $notifMsg = "Your account has been temporarily suspended from platform access. Reason: {$noteUse}";
            $successMsg = "User '{$existing['name']}' (#{$userId}) has been suspended.";
        } else {
            $newStatus = 'ACTIVE';
            $noteUse = $cleanNotes !== '' ? $cleanNotes : 'Account reactivated by administrator.';
            $auditNewVal = "Status: ACTIVE | Note: {$noteUse}";
            $notifTitle = 'Account Reactivated';
            $notifMsg = 'Your CreatorTrust account access has been reactivated.';
            $successMsg = "Account '{$existing['name']}' (#{$userId}) has been reactivated.";
        }

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "UPDATE users SET status = ? WHERE id = ?",
                    [$newStatus, $userId]
                );

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                     VALUES ('user', ?, 'USER_STATUS_UPDATED', ?, ?, ?, ?)",
                    [$userId, "Status={$oldStatus}", $auditNewVal, $adminId, self::getClientIp()]
                );

                self::addNotification([
                    'user_id' => $userId,
                    'title' => $notifTitle,
                    'message' => $notifMsg,
                    'type' => 'system',
                    'link' => 'profile.php',
                ]);

                return [
                    'success' => true,
                    'message' => $successMsg,
                    'user_id' => $userId,
                    'user_name' => $existing['name'] ?? '',
                    'status' => $newStatus,
                ];
            } catch (Exception $e) {
                error_log("[CreatorTrust] performUserAccountAction MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => 'Database error: could not update account status.'];
            }
        }
        return ['success' => false, 'error' => 'Database connection required.'];
    }

    public static function updateUserStatus(int $userId, string $status, ?string $adminNotes = null, int $adminId = 1): bool {
        $status = strtoupper(trim($status));
        if (!in_array($status, ['ACTIVE', 'SUSPENDED'], true)) {
            return false;
        }
        $res = self::performUserAccountAction($userId, $status === 'SUSPENDED' ? 'suspend' : 'reactivate', $adminNotes, $adminId);
        return !empty($res['success']);
    }

    public static function getUserProfileDetails(int $userId): ?array {
        $u = self::getUserById($userId);
        if (!$u) {
            return null;
        }
        unset($u['password_hash']);

        $allCampaigns = [];
        $deliverables = [];
        $verifLogs = [];
        $moderationHistory = [];

        if (Database::isConnected()) {
            try {
                $allCampaigns = Database::query(
                    "SELECT c.id, c.title, c.platform, c.category, c.deliverable_type, c.budget, c.status, c.deadline, c.created_at,
                            b.name AS brand_name, cr.name AS creator_name,
                            (SELECT d.content_url FROM deliverables d WHERE d.campaign_id = c.id ORDER BY d.id DESC LIMIT 1) AS deliverable_url
                     FROM campaigns c
                     LEFT JOIN users b ON c.brand_id = b.id
                     LEFT JOIN users cr ON c.selected_creator_id = cr.id
                     WHERE c.brand_id = ? OR c.selected_creator_id = ?
                     ORDER BY c.id DESC",
                    [$userId, $userId]
                );

                $deliverables = Database::query(
                    "SELECT d.id, d.campaign_id, d.content_url, d.canonical_url, d.platform, d.status,
                            d.submitted_at, d.current_check_count, d.required_check_count,
                            c.title AS campaign_title, b.name AS brand_name
                     FROM deliverables d
                     JOIN campaigns c ON d.campaign_id = c.id
                     LEFT JOIN users b ON c.brand_id = b.id
                     WHERE d.creator_id = ? OR c.brand_id = ? OR c.selected_creator_id = ?
                     ORDER BY d.submitted_at DESC, d.id DESC
                     LIMIT 6",
                    [$userId, $userId, $userId]
                );

                $verifLogs = Database::query(
                    "SELECT vl.id, vl.campaign_id, vl.deliverable_id, vl.check_number, vl.status,
                            vl.http_status_code, vl.ip_resolved, vl.response_time_ms, vl.response_summary,
                            vl.executed_at, vl.scheduled_at,
                            c.title AS campaign_title, d.content_url, d.platform, d.submitted_at
                     FROM verification_logs vl
                     JOIN deliverables d ON vl.deliverable_id = d.id
                     JOIN campaigns c ON vl.campaign_id = c.id
                     WHERE d.creator_id = ? OR c.brand_id = ? OR c.selected_creator_id = ?
                     ORDER BY vl.deliverable_id DESC, vl.check_number DESC, vl.id DESC
                     LIMIT 30",
                    [$userId, $userId, $userId]
                );

                $moderationHistory = Database::query(
                    "SELECT action, old_value, new_value, created_at
                     FROM audit_logs
                     WHERE entity_type = 'user' AND entity_id = ? AND action = 'USER_STATUS_UPDATED'
                     ORDER BY id DESC LIMIT 3",
                    [$userId]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] getUserProfileDetails MySQL error: " . $e->getMessage());
            }
        }

        $totalCount = count($allCampaigns);
        $activeCount = count(array_filter($allCampaigns, fn($c) => !in_array($c['status'] ?? '', ['SETTLED', 'CANCELLED', 'REJECTED', 'CLOSED'], true)));
        $settledCount = count(array_filter($allCampaigns, fn($c) => ($c['status'] ?? '') === 'SETTLED'));
        $uRole = strtolower($u['role'] ?? 'creator');
        if ($uRole === 'creator') {
            $totalVolume = array_sum(array_map(fn($c) => ($c['status'] ?? '') === 'SETTLED' ? (float)($c['budget'] ?? 0) : 0.0, $allCampaigns));
            $volumeLabel = 'Total Earnings';
        } elseif ($uRole === 'brand') {
            $totalVolume = array_sum(array_map(fn($c) => !in_array($c['status'] ?? '', ['REJECTED', 'CANCELLED'], true) ? (float)($c['budget'] ?? 0) : 0.0, $allCampaigns));
            $volumeLabel = 'Total Expenditure';
        } else {
            $totalVolume = array_sum(array_map(fn($c) => (float)($c['budget'] ?? 0), $allCampaigns));
            $volumeLabel = 'Total Volume';
        }

        // Group verification logs per deliverable so UI can compare previous vs latest checkpoints
        $logsByDeliv = [];
        foreach ($verifLogs as $vl) {
            $did = (int)$vl['deliverable_id'];
            $logsByDeliv[$did][] = $vl;
        }
        $evidenceItems = [];
        foreach ($deliverables as $dItem) {
            $did = (int)$dItem['id'];
            $dLogs = $logsByDeliv[$did] ?? [];
            $latestLog = $dLogs[0] ?? null;
            $previousLog = count($dLogs) > 1 ? $dLogs[count($dLogs) - 1] : null;
            $evidenceItems[] = [
                'deliverable' => $dItem,
                'latest_check' => $latestLog,
                'previous_check' => $previousLog,
                'total_checks' => count($dLogs),
            ];
        }

        return [
            'user' => $u,
            'campaign_summary' => [
                'total' => $totalCount,
                'active' => $activeCount,
                'settled' => $settledCount,
                'total_volume' => $totalVolume,
                'volume_label' => $volumeLabel,
            ],
            'campaigns' => array_slice($allCampaigns, 0, 6),
            'content_previews' => $deliverables,
            'verification_evidence' => $evidenceItems,
            'latest_moderation' => $moderationHistory[0] ?? null,
            'moderation_history' => $moderationHistory,
        ];
    }

    public static function getUserById(int $id): ?array {
        if (Database::isConnected()) {
            try {
                $user = Database::fetch("SELECT * FROM users WHERE id = ? LIMIT 1", [$id]);
                if ($user) return $user;
                return null;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getUserById MySQL error: " . $e->getMessage());
            }
        }
        $users = self::getUsers();
        return $users[$id] ?? null;
    }

    public static function getUserByEmail(string $email): ?array {
        if (Database::isConnected()) {
            try {
                $user = Database::fetch("SELECT * FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1", [trim($email)]);
                return $user ?: null;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getUserByEmail MySQL error: " . $e->getMessage());
            }
        }
        $users = self::getUsers();
        foreach ($users as $u) {
            if (strtolower(trim($u['email'])) === strtolower(trim($email))) {
                return $u;
            }
        }
        return null;
    }

    public static function createUser(array $data): array {
        $passwordHash = password_hash($data['password'], PASSWORD_BCRYPT);
        $name = trim($data['name']);
        $email = strtolower(trim($data['email']));
        $role = in_array($data['role'], ['brand', 'creator', 'admin']) ? $data['role'] : 'creator';
        $handle = trim($data['handle'] ?? '@' . strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', $name)));
        $platform = $data['platform'] ?? ($role === 'creator' ? 'youtube' : 'multi');
        $bio = $data['bio'] ?? ($role === 'brand' ? 'Brand partner on CreatorTrust.' : 'Content creator on CreatorTrust.');
        $avatarUrl = $data['avatar_url'] ?? 'https://images.unsplash.com/photo-1535713875002-d1d0cf377fde?w=150';
        $balance = $role === 'brand' ? 100000.00 : 0.00;

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "INSERT INTO users (name, email, password_hash, role, status, handle, platform, bio, avatar_url, simulated_balance) VALUES (?, ?, ?, ?, 'ACTIVE', ?, ?, ?, ?, ?)",
                    [$name, $email, $passwordHash, $role, $handle, $platform, $bio, $avatarUrl, $balance]
                );
                $newId = (int)Database::lastInsertId();
                try {
                    Database::execute(
                        "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) VALUES ('user', ?, 'USER_REGISTERED', ?, ?, ?)",
                        [$newId, "Role: {$role} | Handle: {$handle}", $newId, self::getClientIp()]
                    );
                } catch (Exception $logEx) {}

                // Notify Admin only on new Brand or Creator registration
                if (in_array($role, ['brand', 'creator'], true)) {
                    try {
                        $admTitle = $role === 'brand' ? 'New Brand Registered' : 'New Creator Registered';
                        $admTab = $role === 'brand' ? 'brands' : 'creators';
                        $admMsg = "{$name} ({$handle}) joined CreatorTrust as a " . ucfirst($role) . ".";
                        self::notifyAdmins($admTitle, $admMsg, 'system', "admin.php?tab={$admTab}");
                    } catch (Exception $notifEx) {}
                }

                return self::getUserById($newId) ?: [
                    'id' => $newId, 'name' => $name, 'email' => $email, 'password_hash' => $passwordHash,
                    'role' => $role, 'handle' => $handle, 'platform' => $platform, 'bio' => $bio,
                    'avatar_url' => $avatarUrl, 'simulated_balance' => $balance
                ];
            } catch (Exception $e) {
                // fallback to session storage
            }
        }

        $users = self::getState('users');
        $newId = count($users) ? (max(array_keys($users)) + 1) : 1;
        $user = [
            'id' => $newId,
            'name' => $name,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $role,
            'handle' => $handle,
            'platform' => $platform,
            'bio' => $bio,
            'avatar_url' => $avatarUrl,
            'simulated_balance' => $balance,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $users[$newId] = $user;
        self::saveState('users', $users);
        return $user;
    }

    public static function updateUser(int $id, array $data): bool {
        $updatedInDb = false;
        if (Database::isConnected()) {
            try {
                $fields = [];
                $params = [];
                foreach ($data as $k => $v) {
                    if (in_array($k, ['name', 'handle', 'bio', 'platform', 'avatar_url', 'simulated_balance', 'industry', 'website', 'contact_phone', 'social_links', 'followers_count', 'engagement_rate', 'niche'])) {
                        $fields[] = "{$k} = ?";
                        $params[] = $v;
                    }
                }
                if ($fields) {
                    $params[] = $id;
                    Database::execute("UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?", $params);
                    $updatedInDb = true;
                }
            } catch (Exception $e) {
                error_log("[CreatorTrust] updateUser MySQL error: " . $e->getMessage());
            }
        }

        $users = self::getState('users');
        if (isset($users[$id])) {
            foreach ($data as $k => $v) {
                $users[$id][$k] = $v;
            }
            self::saveState('users', $users);
        } elseif (!$updatedInDb) {
            return false;
        }

        // Also update active session if current user
        if (isset($_SESSION['ct_user']) && (int)$_SESSION['ct_user']['id'] === $id) {
            foreach ($data as $k => $v) {
                $_SESSION['ct_user'][$k] = $v;
            }
        }
        return true;
    }

    public static function updateUserPassword(int $userId, string $currentPassword, string $newPassword): array {
        if (strlen($newPassword) < 6) {
            return ['success' => false, 'error' => 'New password must be at least 6 characters long.'];
        }

        if (Database::isConnected()) {
            try {
                $row = Database::fetch("SELECT id, password_hash FROM users WHERE id = ? LIMIT 1", [$userId]);
                if (!$row || !password_verify($currentPassword, $row['password_hash'])) {
                    return ['success' => false, 'error' => 'Current password is incorrect.'];
                }
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                Database::execute("UPDATE users SET password_hash = ? WHERE id = ?", [$newHash, $userId]);
                self::addAuditLog('user', $userId, 'ADMIN_PASSWORD_UPDATED', 'Administrator password changed via Admin Settings', $userId);
                return ['success' => true];
            } catch (Exception $e) {
                return ['success' => false, 'error' => 'Database error updating password.'];
            }
        }
        return ['success' => false, 'error' => 'MySQL connection required to update password.'];
    }

    // =========================================================================
    // CAMPAIGNS MANAGEMENT
    // =========================================================================

    public static function getCampaigns(array $filters = []): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            c.id, c.brand_id, c.title, c.product_name, c.description, c.requirements, c.guidelines, c.banner_url, c.admin_notes,
                            c.budget, c.commission_pct, c.preferred_payment_method, c.creators_required, c.platform, c.category, c.follower_range, c.target_audience, c.min_followers, c.engagement_requirement,
                            c.deliverable_type, c.retention_hours, c.retention_days, c.start_date, c.end_date, c.deadline, c.status,
                            c.is_locked, c.locked_at, c.locked_by,
                            c.selected_creator_id, c.created_at, c.updated_at,
                            b.name AS brand_name, b.avatar_url AS brand_avatar,
                            cr.name AS creator_name, cr.avatar_url AS creator_avatar,
                            d.content_url, 
                            COALESCE(d.current_check_count, 0) AS verified_checks,
                            COALESCE(d.required_check_count, 3) AS total_checks,
                            (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'APPLICATION') AS application_count
                        FROM campaigns c
                        LEFT JOIN users b ON c.brand_id = b.id
                        LEFT JOIN users cr ON c.selected_creator_id = cr.id
                        LEFT JOIN deliverables d ON d.id = (SELECT d2.id FROM deliverables d2 WHERE d2.campaign_id = c.id ORDER BY d2.id DESC LIMIT 1)
                        WHERE 1=1";
                $params = [];

                if (!empty($filters['status'])) {
                    if (is_array($filters['status'])) {
                        $inPlaceholders = implode(',', array_fill(0, count($filters['status']), '?'));
                        $sql .= " AND c.status IN ($inPlaceholders)";
                        foreach ($filters['status'] as $st) {
                            $params[] = strtoupper($st);
                        }
                    } else {
                        $sql .= " AND c.status = ?";
                        $params[] = strtoupper($filters['status']);
                    }
                }
                if (!empty($filters['available_for_creators'])) {
                    $sql .= " AND c.status = 'APPROVED' AND (c.selected_creator_id IS NULL OR c.selected_creator_id = 0)";
                }
                if (!empty($filters['brand_id'])) {
                    $sql .= " AND c.brand_id = ?";
                    $params[] = (int)$filters['brand_id'];
                }
                if (!empty($filters['creator_id'])) {
                    $sql .= " AND (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ?))";
                    $params[] = (int)$filters['creator_id'];
                    $params[] = (int)$filters['creator_id'];
                }
                if (!empty($filters['platform']) && $filters['platform'] !== 'all') {
                    $sql .= " AND c.platform = ?";
                    $params[] = strtolower($filters['platform']);
                }
                if (!empty($filters['category']) && $filters['category'] !== 'all') {
                    $sql .= " AND c.category = ?";
                    $params[] = $filters['category'];
                }
                if (!empty($filters['search'])) {
                    $q = '%' . trim($filters['search']) . '%';
                    $sql .= " AND (c.title LIKE ? OR b.name LIKE ? OR cr.name LIKE ? OR c.platform LIKE ? OR c.category LIKE ?)";
                    $params[] = $q;
                    $params[] = $q;
                    $params[] = $q;
                    $params[] = $q;
                    $params[] = $q;
                }

                $sql .= " ORDER BY c.id DESC";
                $rows = Database::query($sql, $params);

                $formatted = [];
                foreach ($rows as $r) {
                    $vChecks = (int)$r['verified_checks'];
                    $tChecks = max(1, (int)$r['total_checks']);
                    $status = $r['status'];
                    $progress = 10;
                    if ($status === 'SETTLED') {
                        $progress = 100;
                    } elseif ($status === 'READY_FOR_RELEASE') {
                        $progress = 100;
                    } elseif ($status === 'VERIFYING') {
                        $progress = 50 + (int)(($vChecks / $tChecks) * 50);
                    } elseif ($status === 'CONTENT_SUBMITTED') {
                        $progress = 45;
                    } elseif ($status === 'FUNDS_HELD') {
                        $progress = 35;
                    } elseif ($status === 'ACCEPTED') {
                        $progress = 25;
                    } elseif ($status === 'OFFERED') {
                        $progress = 20;
                    } elseif ($status === 'APPROVED') {
                        $progress = 15;
                    } elseif ($status === 'PENDING_APPROVAL') {
                        $progress = 5;
                    } elseif ($status === 'DRAFT') {
                        $progress = 10;
                    } elseif (in_array($status, ['REJECTED', 'CANCELLED', 'CHANGES_REQUESTED'])) {
                        $progress = 0;
                    }

                    $r['progress_percentage'] = min(100, $progress);
                    $r['brand_name'] = function_exists('crtDisplayBrandName')
                        ? crtDisplayBrandName($r['brand_name'] ?? '')
                        : ($r['brand_name'] ?: 'Brand Sponsor');
                    $r['creator_name'] = $r['creator_name'] ?: 'Unassigned';
                    $r['category'] = $r['category'] ?? 'General';
                    $r['follower_range'] = $r['follower_range'] ?? 'Any';
                    $formatted[] = $r;
                }
                return $formatted;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getCampaigns MySQL error: " . $e->getMessage());
            }
        }

        // Fallback to session state
        $campaigns = self::getState('campaigns');

        // Apply filters
        if (!empty($filters['status'])) {
            $status = strtoupper($filters['status']);
            $campaigns = array_filter($campaigns, fn($c) => $c['status'] === $status);
        }
        if (!empty($filters['available_for_creators'])) {
            $campaigns = array_filter($campaigns, fn($c) => ($c['status'] ?? '') === 'APPROVED' && empty($c['selected_creator_id']));
        }
        if (!empty($filters['brand_id'])) {
            $campaigns = array_filter($campaigns, fn($c) => (int)$c['brand_id'] === (int)$filters['brand_id']);
        }
        if (!empty($filters['creator_id'])) {
            $campaigns = array_filter($campaigns, fn($c) => (int)($c['selected_creator_id'] ?? 0) === (int)$filters['creator_id']);
        }
        if (!empty($filters['search'])) {
            $q = strtolower(trim($filters['search']));
            $campaigns = array_filter($campaigns, function($c) use ($q) {
                return str_contains(strtolower($c['title']), $q)
                    || str_contains(strtolower($c['brand_name'] ?? ''), $q)
                    || str_contains(strtolower($c['creator_name'] ?? ''), $q)
                    || str_contains(strtolower($c['platform'] ?? ''), $q);
            });
        }

        return array_values($campaigns);
    }

    public static function getCampaignById(int $id): ?array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            c.id, c.brand_id, c.title, c.product_name, c.description, c.requirements, c.guidelines, c.banner_url, c.admin_notes,
                            c.budget, c.commission_pct, c.preferred_payment_method, c.creators_required, c.platform, c.category, c.follower_range, c.target_audience, c.min_followers, c.engagement_requirement,
                            c.deliverable_type, c.retention_hours, c.retention_days, c.start_date, c.end_date, c.deadline, c.status,
                            c.is_locked, c.locked_at, c.locked_by,
                            c.selected_creator_id, c.created_at, c.updated_at,
                            b.name AS brand_name, b.avatar_url AS brand_avatar,
                            cr.name AS creator_name, cr.avatar_url AS creator_avatar, cr.handle AS creator_handle, cr.platform AS creator_platform,
                            d.id AS deliverable_id,
                            d.content_url,
                            d.platform AS deliverable_platform,
                            d.brand_review_status,
                            d.brand_review_notes,
                            d.rejection_reason,
                            d.revision_history,
                            d.submitted_at AS deliverable_submitted_at,
                            d.link_status AS deliverable_link_status,
                            d.link_http_code,
                            d.link_last_checked_at,
                            d.notes AS deliverable_notes,
                            COALESCE(d.current_check_count, 0) AS verified_checks,
                            COALESCE(d.required_check_count, 3) AS total_checks,
                            (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'APPLICATION') AS application_count
                        FROM campaigns c
                        LEFT JOIN users b ON c.brand_id = b.id
                        LEFT JOIN users cr ON c.selected_creator_id = cr.id
                        LEFT JOIN deliverables d ON d.id = (
                            SELECT d2.id FROM deliverables d2
                            WHERE d2.campaign_id = c.id
                              AND (c.selected_creator_id IS NULL OR d2.creator_id = c.selected_creator_id)
                              AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status IN ('HELD','RELEASED'))
                            ORDER BY d2.id DESC LIMIT 1
                        )
                        WHERE c.id = ?
                        LIMIT 1";
                $row = Database::fetch($sql, [$id]);
                if ($row) {
                    $vChecks = (int)$row['verified_checks'];
                    $tChecks = max(1, (int)$row['total_checks']);
                    $status = $row['status'];
                    $progress = 10;
                    if ($status === 'SETTLED') {
                        $progress = 100;
                    } elseif ($status === 'READY_FOR_RELEASE') {
                        $progress = 100;
                    } elseif ($status === 'VERIFYING') {
                        $progress = 50 + (int)(($vChecks / $tChecks) * 50);
                    } elseif ($status === 'CONTENT_SUBMITTED') {
                        $progress = 45;
                    } elseif ($status === 'FUNDS_HELD') {
                        $progress = 35;
                    } elseif ($status === 'ACCEPTED') {
                        $progress = 25;
                    } elseif ($status === 'OFFERED') {
                        $progress = 20;
                    } elseif ($status === 'APPROVED') {
                        $progress = 15;
                    } elseif ($status === 'PENDING_APPROVAL') {
                        $progress = 5;
                    } elseif ($status === 'DRAFT') {
                        $progress = 10;
                    } elseif (in_array($status, ['REJECTED', 'CANCELLED', 'CHANGES_REQUESTED'])) {
                        $progress = 0;
                    }

                    $row['progress_percentage'] = min(100, $progress);
                    $row['brand_name'] = $row['brand_name'] ?: 'Brand Sponsor';
                    $row['creator_name'] = $row['creator_name'] ?: 'Unassigned';
                    $row['category'] = $row['category'] ?? 'General';
                    $row['follower_range'] = $row['follower_range'] ?? 'Any';
                    return $row;
                }
                return null;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getCampaignById MySQL error: " . $e->getMessage());
            }
        }

        $campaigns = self::getState('campaigns');
        foreach ($campaigns as $c) {
            if ((int)$c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    public static function getAdminCampaignDetails(int $campaignId): ?array {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) {
            return null;
        }

        $offers = self::getOffers(null, 'admin', $campaignId);
        $deliverable = null;
        $verifLogs = [];
        $escrowTxs = [];
        $settlement = null;
        $governanceLogs = [];

        if (Database::isConnected()) {
            try {
                $deliverable = Database::fetch(
                    "SELECT id, collaboration_id, creator_id, content_url, canonical_url, platform, status, brand_review_status, current_check_count, required_check_count, submitted_at, verification_due_at, verification_completed_at, notes
                     FROM deliverables
                     WHERE campaign_id = ?
                       AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = deliverables.campaign_id AND et.status IN ('HELD','RELEASED'))
                     ORDER BY id DESC LIMIT 1",
                    [$campaignId]
                ) ?: null;

                $verifLogs = Database::query(
                    "SELECT check_number, status, http_status_code, ip_resolved, response_time_ms, response_summary, executed_at
                     FROM verification_logs WHERE campaign_id = ? ORDER BY id DESC LIMIT 5",
                    [$campaignId]
                );

                $escrowTxs = Database::query(
                    "SELECT id, transaction_type, amount, status, reference_code, notes, created_at
                     FROM escrow_transactions WHERE campaign_id = ? ORDER BY id DESC LIMIT 10",
                    [$campaignId]
                );

                $settlement = Database::fetch(
                    "SELECT s.settled_amount, s.settled_at, s.notes, u.name AS settled_by_name
                     FROM settlements s
                     LEFT JOIN users u ON s.settled_by = u.id
                     WHERE s.campaign_id = ? LIMIT 1",
                    [$campaignId]
                ) ?: null;

                $governanceLogs = Database::query(
                    "SELECT al.action, al.new_value, al.created_at, u.name AS actor_name
                     FROM audit_logs al
                     LEFT JOIN users u ON al.user_id = u.id
                     WHERE al.entity_type = 'campaign' AND al.entity_id = ?
                     ORDER BY al.id DESC LIMIT 5",
                    [$campaignId]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] getAdminCampaignDetails MySQL error: " . $e->getMessage());
            }
        }

        return [
            'campaign' => $campaign,
            'offers' => $offers,
            'deliverable' => $deliverable,
            'verification_logs' => $verifLogs,
            'escrow_transactions' => $escrowTxs,
            'settlement' => $settlement,
            'governance_logs' => $governanceLogs,
        ];
    }

    public static function createCampaign(array $data, int $brandId): array {
        $brandRow = self::getUserById($brandId);
        if (!$brandRow || strtolower((string)($brandRow['role'] ?? '')) === 'creator') {
            return ['success' => false, 'id' => 0, 'error' => 'Only valid Brand accounts can publish campaigns.'];
        }
        if (strtoupper((string)($brandRow['status'] ?? 'ACTIVE')) === 'SUSPENDED') {
            return ['success' => false, 'id' => 0, 'error' => 'Suspended brand accounts cannot create or publish campaigns.'];
        }
        $users = self::getUsers();
        $brand = $users[$brandId] ?? $brandRow;

        $creatorId = !empty($data['creator_id']) ? (int)$data['creator_id'] : null;
        $creator = $creatorId && isset($users[$creatorId]) ? $users[$creatorId] : null;

        $budget = (float)($data['budget'] ?? 500.00);
        if ($budget <= 0) {
            $budget = 500.00;
        }
        $allowedPayMethods = ['SIMULATED_ESCROW', 'UPI_SIMULATED', 'BANK_TRANSFER_SIMULATED'];
        $paymentMethod = strtoupper(trim((string)($data['preferred_payment_method'] ?? 'SIMULATED_ESCROW')));
        if (!in_array($paymentMethod, $allowedPayMethods, true)) {
            $paymentMethod = 'SIMULATED_ESCROW';
        }
        $title = trim($data['title']);
        $productName = trim((string)($data['product_name'] ?? ''));
        $description = trim($data['description'] ?? '');
        $requirements = trim($data['requirements'] ?? '');
        $guidelines = trim((string)($data['guidelines'] ?? ''));
        $bannerUrl = trim((string)($data['banner_url'] ?? ''));
        $platform = $data['platform'] ?? 'youtube';
        $category = trim($data['category'] ?? 'General');
        $followerRange = trim($data['follower_range'] ?? 'Any');
        $targetAudience = trim((string)($data['target_audience'] ?? ''));
        $minFollowers = trim((string)($data['min_followers'] ?? ''));
        $engagementReq = trim((string)($data['engagement_requirement'] ?? ''));
        $creatorsRequired = max(1, (int)($data['creators_required'] ?? 1));
        $deliverableType = trim($data['deliverable_type'] ?? 'Sponsored Integration');
        $retentionHours = (int)($data['retention_hours'] ?? 24);
        $retentionDaysRaw = (int)($data['retention_days'] ?? 0);
        $allowedRetDays = [0, 7, 15, 30, 60, 90];
        $retentionDays = in_array($retentionDaysRaw, $allowedRetDays, true) ? $retentionDaysRaw : 30;
        $startDate = !empty($data['start_date']) ? $data['start_date'] : date('Y-m-d');
        $deadline = !empty($data['deadline']) ? $data['deadline'] : date('Y-m-d', strtotime('+14 days'));
        $endDate = !empty($data['end_date']) ? $data['end_date'] : ($retentionDays > 0 ? date('Y-m-d', strtotime($deadline . " +{$retentionDays} days")) : $deadline);
        $milestoneSpec = self::validateAndBuildMilestones($data['milestones'] ?? [], $budget, [
            'start_date' => $startDate,
            'deadline' => $deadline,
            'end_date' => $endDate,
            'retention_days' => $retentionDays,
        ]);
        if (empty($milestoneSpec['success'])) {
            $milestoneSpec = self::validateAndBuildMilestones([], $budget, [
                'start_date' => $startDate,
                'deadline' => $deadline,
                'end_date' => $endDate,
                'retention_days' => $retentionDays,
            ]);
        }

        // Campaigns publish immediately as Active (APPROVED) or OFFERED (when directly inviting a creator) — no admin approval gate.
        $status = $creatorId ? 'OFFERED' : 'APPROVED';
        $defaultCommPct = self::getDefaultPlatformCommissionPct();

        $newId = 0;

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "INSERT INTO campaigns (brand_id, title, product_name, description, requirements, guidelines, banner_url, budget, commission_pct, preferred_payment_method, creators_required, platform, category, follower_range, target_audience, min_followers, engagement_requirement, deliverable_type, retention_hours, retention_days, start_date, end_date, deadline, status, selected_creator_id) 
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $brandId,
                        $title,
                        $productName !== '' ? $productName : null,
                        $description,
                        $requirements,
                        $guidelines !== '' ? $guidelines : null,
                        $bannerUrl !== '' ? $bannerUrl : null,
                        $budget,
                        $defaultCommPct,
                        $paymentMethod,
                        $creatorsRequired,
                        $platform,
                        $category,
                        $followerRange,
                        $targetAudience !== '' ? $targetAudience : null,
                        $minFollowers !== '' ? $minFollowers : null,
                        $engagementReq !== '' ? $engagementReq : null,
                        $deliverableType,
                        $retentionHours,
                        $retentionDays,
                        $startDate,
                        $endDate,
                        $deadline,
                        $status,
                        $creatorId
                    ]
                );
                $newId = (int)Database::lastInsertId();

                foreach ($milestoneSpec['milestones'] as $msItem) {
                    Database::execute(
                        "INSERT INTO campaign_milestones
                            (campaign_id, milestone_order, title, condition_code, condition_label, percentage, amount, status, expected_release_date)
                         VALUES (?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)",
                        [
                            $newId,
                            $msItem['milestone_order'],
                            $msItem['title'],
                            $msItem['condition_code'],
                            $msItem['condition_label'],
                            $msItem['percentage'],
                            $msItem['amount'],
                            $msItem['expected_release_date'],
                        ]
                    );
                }

                // If a creator is pre-selected or invited, create an offer row marked as INVITATION
                if ($creatorId) {
                    Database::execute(
                        "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status) 
                         VALUES (?, ?, 'INVITATION', ?, ?, 'PENDING')",
                        [$newId, $creatorId, $budget, "We would love to partner with you for '{$title}'."]
                    );
                    self::insertNotificationSafe($creatorId, 'New Campaign Invitation', "{$brand['name']} invited you to collaborate on '{$title}' (" . formatINR($budget) . ").", 'offer', 'campaigns/offers.php?tab=invitations');
                }

                // Audit log (no noisy campaign-creation notifications to Admin or Brand)
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('campaign', ?, 'CAMPAIGN_PUBLISHED', ?, ?, ?)",
                    [$newId, "Budget: ₹{$budget} | Status: {$status} | Category: {$category}", $brandId, self::getClientIp()]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] createCampaign MySQL error: " . $e->getMessage());
            }
        }

        // Mirror in session state
        $campaigns = self::getState('campaigns');
        if ($newId === 0) {
            $newId = count($campaigns) ? (max(array_column($campaigns, 'id')) + 1) : 1;
        }

        $campaign = [
            'id' => $newId,
            'brand_id' => $brandId,
            'brand_name' => $brand['name'],
            'brand_avatar' => $brand['avatar_url'] ?? 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150',
            'creator_name' => $creator ? $creator['name'] : 'Unassigned',
            'creator_avatar' => $creator['avatar_url'] ?? null,
            'selected_creator_id' => $creatorId,
            'title' => $title,
            'description' => $description,
            'requirements' => $requirements,
            'budget' => $budget,
            'platform' => $platform,
            'category' => $category,
            'follower_range' => $followerRange,
            'deliverable_type' => $deliverableType,
            'retention_hours' => $retentionHours,
            'deadline' => $deadline,
            'status' => $status,
            'progress_percentage' => 5,
            'verified_checks' => 0,
            'total_checks' => 3,
            'content_url' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $campaigns[] = $campaign;
        self::saveState('campaigns', $campaigns);

        return self::getCampaignById($newId) ?: $campaign;
    }

    public static function approveCampaign(int $campaignId, int $adminId, ?string $adminNotes = null): bool {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        $newStatus = !empty($camp['selected_creator_id']) ? 'OFFERED' : 'APPROVED';

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "UPDATE campaigns SET status = ?, admin_notes = ? WHERE id = ?",
                    [$newStatus, $adminNotes, $campaignId]
                );
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('campaign', ?, 'CAMPAIGN_APPROVED', ?, ?, ?)",
                    [$campaignId, "Approved by Admin #{$adminId}. Status: {$newStatus}. Note: " . ($adminNotes ?: 'None'), $adminId, self::getClientIp()]
                );
                // Notify Brand (deduplicated)
                self::insertNotificationSafe((int)$camp['brand_id'], 'Campaign Approved!', "Your campaign '{$camp['title']}' was approved by platform admin and is now active for creator applications.", 'campaign', "campaigns/view.php?id={$campaignId}");
                // If there's an invited creator, notify them now
                if (!empty($camp['selected_creator_id'])) {
                    self::insertNotificationSafe((int)$camp['selected_creator_id'], 'New Sponsorship Invitation', "{$camp['brand_name']} invited you to collaborate on '{$camp['title']}'.", 'offer', "campaigns/offers.php");
                }
                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] approveCampaign MySQL error: " . $e->getMessage());
            }
        }
        return self::updateCampaignStatus($campaignId, $newStatus);
    }

    public static function rejectCampaign(int $campaignId, int $adminId, string $adminNotes): bool {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "UPDATE campaigns SET status = 'REJECTED', admin_notes = ? WHERE id = ?",
                    [$adminNotes, $campaignId]
                );
                // Mark escrow as REFUNDED
                Database::execute(
                    "UPDATE escrow_transactions SET status = 'REFUNDED' WHERE campaign_id = ?",
                    [$campaignId]
                );
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('campaign', ?, 'CAMPAIGN_REJECTED', ?, ?, ?)",
                    [$campaignId, "Rejected by Admin #{$adminId}. Reason: {$adminNotes}", $adminId, self::getClientIp()]
                );
                // Notify Brand (deduplicated)
                self::insertNotificationSafe((int)$camp['brand_id'], 'Campaign Not Approved', "Your campaign '{$camp['title']}' was rejected by admin. Reason: {$adminNotes}", 'campaign', "campaigns/view.php?id={$campaignId}");
                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] rejectCampaign MySQL error: " . $e->getMessage());
            }
        }
        return self::updateCampaignStatus($campaignId, 'REJECTED');
    }

    public static function requestChangesCampaign(int $campaignId, int $adminId, string $adminNotes): bool {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        if (Database::isConnected()) {
            try {
                Database::execute(
                    "UPDATE campaigns SET status = 'CHANGES_REQUESTED', admin_notes = ? WHERE id = ?",
                    [$adminNotes, $campaignId]
                );
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('campaign', ?, 'CHANGES_REQUESTED', ?, ?, ?)",
                    [$campaignId, "Admin requested changes: {$adminNotes}", $adminId, self::getClientIp()]
                );
                // Notify Brand (deduplicated)
                self::insertNotificationSafe((int)$camp['brand_id'], 'Campaign Updates Requested', "Admin requested updates for '{$camp['title']}': {$adminNotes}", 'campaign', "campaigns/view.php?id={$campaignId}");
                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] requestChangesCampaign MySQL error: " . $e->getMessage());
            }
        }
        return self::updateCampaignStatus($campaignId, 'CHANGES_REQUESTED');
    }

    public static function cancelCampaign(int $campaignId, int $adminId, string $reason = 'Cancelled by administrator'): bool {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Cancelled by administrator';
        $brandId = (int)$camp['brand_id'];
        $creatorId = !empty($camp['selected_creator_id']) ? (int)$camp['selected_creator_id'] : null;

        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }
                $locked = Database::fetch("SELECT status, budget FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!$locked || in_array($locked['status'], ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                Database::execute(
                    "UPDATE campaigns SET status = 'CANCELLED', admin_notes = ? WHERE id = ?",
                    ["Cancelled by Admin: {$cleanReason}", $campaignId]
                );

                // Refund any HELD simulated escrow safely without creating duplicate refunds
                $heldTx = Database::fetch(
                    "SELECT id, amount FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1 FOR UPDATE",
                    [$campaignId]
                );
                if ($heldTx) {
                    $existingRef = Database::fetch(
                        "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'REFUND_SIMULATED' LIMIT 1",
                        [$campaignId]
                    );
                    Database::execute("UPDATE escrow_transactions SET status = 'REFUNDED' WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);
                    if (!$existingRef) {
                        $refCode = 'REF-2026-' . str_pad((string)rand(100, 999999), 6, '0', STR_PAD_LEFT);
                        $refundAmt = (float)$heldTx['amount'];
                        Database::execute(
                            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes)
                             VALUES (?, ?, NULL, 'REFUND_SIMULATED', ?, 'REFUNDED', ?, ?)",
                            [$campaignId, $brandId, $refundAmt, $refCode, "Campaign cancelled: {$cleanReason}"]
                        );
                        Database::execute("UPDATE users SET simulated_balance = simulated_balance + ? WHERE id = ?", [$refundAmt, $brandId]);
                        $freshBrandBal = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
                        WalletBankService::recordTransactionInTx([
                            'user_id' => $brandId,
                            'campaign_id' => $campaignId,
                            'reference_code' => $refCode,
                            'idempotency_key' => 'wt_ref_' . $refCode,
                            'transaction_type' => 'REFUND',
                            'direction' => 'CREDIT',
                            'amount' => $refundAmt,
                            'balance_after' => $freshBrandBal,
                            'payment_method' => 'DEMO_SIMULATED',
                            'status' => 'COMPLETED',
                            'notes' => "Escrow refund to wallet: {$cleanReason}",
                        ]);
                        require_once __DIR__ . '/PaymentGatewayService.php';
                        PaymentGatewayService::reverseCommissionAndGstInTx($campaignId, $refundAmt, (float)($locked['budget'] ?? $refundAmt), $cleanReason);
                    }
                }

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                     VALUES ('campaign', ?, 'CAMPAIGN_CANCELLED', ?, ?, ?, ?)",
                    [$campaignId, $locked['status'], "Cancelled by Admin #{$adminId}: {$cleanReason}", $adminId, self::getClientIp()]
                );

                if ($pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }

                self::addNotification([
                    'user_id' => $brandId,
                    'title' => 'Campaign Cancelled by Admin',
                    'message' => "Campaign '{$camp['title']}' was cancelled ({$cleanReason}). Any held escrow was returned.",
                    'type' => 'campaign',
                    'link' => "campaigns/view.php?id={$campaignId}",
                ]);
                if ($creatorId) {
                    self::addNotification([
                        'user_id' => $creatorId,
                        'title' => 'Campaign Cancelled',
                        'message' => "Campaign '{$camp['title']}' was cancelled by administration: {$cleanReason}.",
                        'type' => 'campaign',
                        'link' => "campaigns/view.php?id={$campaignId}",
                    ]);
                }
                return true;
            } catch (Exception $e) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                error_log("[CreatorTrust] cancelCampaign MySQL error: " . $e->getMessage());
                return false;
            }
        }

        return self::updateCampaignStatus($campaignId, 'CANCELLED');
    }

    public static function updateCampaignStatus(int $campaignId, string $newStatus): bool {
        if (Database::isConnected()) {
            try {
                $oldRow = Database::fetch("SELECT status FROM campaigns WHERE id = ?", [$campaignId]);
                $oldStatus = $oldRow['status'] ?? 'UNKNOWN';

                Database::execute("UPDATE campaigns SET status = ? WHERE id = ?", [$newStatus, $campaignId]);
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, ip_address) 
                     VALUES ('campaign', ?, 'STATUS_UPDATED', ?, ?)",
                    [$campaignId, "{$oldStatus} -> {$newStatus}", self::getClientIp()]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] updateCampaignStatus MySQL error: " . $e->getMessage());
            }
        }

        $campaigns = self::getState('campaigns');
        foreach ($campaigns as &$c) {
            if ((int)$c['id'] === $campaignId) {
                $oldStatus = $c['status'];
                $c['status'] = $newStatus;
                if ($newStatus === 'SETTLED') {
                    $c['progress_percentage'] = 100;
                } elseif ($newStatus === 'READY_FOR_RELEASE') {
                    $c['progress_percentage'] = 100;
                    $c['verified_checks'] = 3;
                } elseif ($newStatus === 'VERIFYING') {
                    $c['progress_percentage'] = max($c['progress_percentage'], 50);
                }
                self::saveState('campaigns', $campaigns);
                self::addAuditLog('campaign', $campaignId, 'STATUS_UPDATED', "{$oldStatus} -> {$newStatus}");
                return true;
            }
        }
        return false;
    }

    // =========================================================================
    // DELIVERABLES & CONTENT VERIFICATION
    // =========================================================================

    /**
     * Ensure deliverables table supports full Brand Content Review statuses & metadata without breaking existing rows.
     */
    public static function ensureWorkflowSchemaEnhancements(): void {
        static $done = false;
        if ($done || !Database::isConnected()) {
            return;
        }
        $done = true;
        try {
            $colBr = Database::fetch(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deliverables' AND COLUMN_NAME = 'brand_review_status' LIMIT 1"
            );
            $colType = strtolower((string)($colBr['COLUMN_TYPE'] ?? ''));
            if ($colType !== '' && !str_contains($colType, "'rejected'")) {
                Database::execute(
                    "ALTER TABLE deliverables MODIFY COLUMN brand_review_status ENUM('PENDING','APPROVED','REJECTED','REVISION_REQUESTED') NOT NULL DEFAULT 'PENDING'"
                );
            }
            $hasRevBy = Database::fetch(
                "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deliverables' AND COLUMN_NAME = 'reviewed_by' LIMIT 1"
            );
            if (!$hasRevBy) {
                Database::execute("ALTER TABLE deliverables ADD COLUMN reviewed_by INT UNSIGNED NULL AFTER reviewed_at");
            }
            $hasRejReason = Database::fetch(
                "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deliverables' AND COLUMN_NAME = 'rejection_reason' LIMIT 1"
            );
            if (!$hasRejReason) {
                Database::execute("ALTER TABLE deliverables ADD COLUMN rejection_reason VARCHAR(160) NULL AFTER brand_review_notes");
            }
            foreach (['deliverables' => 'campaign_id', 'verification_logs' => 'deliverable_id', 'escrow_transactions' => 'campaign_id'] as $tbl => $afterCol) {
                $hasCollabCol = Database::fetch(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'collaboration_id' LIMIT 1",
                    [$tbl]
                );
                if (!$hasCollabCol) {
                    Database::execute("ALTER TABLE {$tbl} ADD COLUMN collaboration_id INT UNSIGNED NULL AFTER {$afterCol}, ADD INDEX idx_{$tbl}_collaboration (collaboration_id)");
                }
            }
            $hasNotifEvtCol = Database::fetch(
                "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'event_key' LIMIT 1"
            );
            if (!$hasNotifEvtCol) {
                Database::execute("ALTER TABLE notifications ADD COLUMN event_key VARCHAR(120) NULL AFTER related_invitation_id");
            }
            $hasNotifUniq = Database::fetch(
                "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND INDEX_NAME = 'uniq_notif_user_event' LIMIT 1"
            );
            if (!$hasNotifUniq) {
                Database::execute("ALTER TABLE notifications ADD UNIQUE KEY uniq_notif_user_event (user_id, event_key)");
            }
            $deliverableExtraCols = [
                'canonical_url'       => 'VARCHAR(500) NULL AFTER content_url',
                'uploaded_media_file' => 'VARCHAR(255) NULL AFTER canonical_url',
                'uploaded_media_mime' => 'VARCHAR(64) NULL AFTER uploaded_media_file',
                'capture_outcome'     => 'VARCHAR(32) NULL AFTER capture_reason',
                'capture_diagnostics' => 'TEXT NULL AFTER capture_outcome',
            ];
            foreach ($deliverableExtraCols as $colName => $colDef) {
                $existsCol = Database::fetch(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deliverables' AND COLUMN_NAME = ? LIMIT 1",
                    [$colName]
                );
                if (!$existsCol) {
                    Database::execute("ALTER TABLE deliverables ADD COLUMN {$colName} {$colDef}");
                }
            }
            $snapshotExtraCols = [
                'capture_outcome'      => 'VARCHAR(32) NULL AFTER capture_status',
                'capture_diagnostics'  => 'TEXT NULL AFTER failure_reason',
                'visual_hash'          => 'VARCHAR(64) NULL AFTER http_status_code',
                'baseline_snapshot_id' => 'INT UNSIGNED NULL AFTER visual_hash',
                'similarity_pct'       => 'DECIMAL(5, 2) NULL AFTER baseline_snapshot_id',
                'comparison_status'    => "ENUM('BASELINE','MATCHED','MINOR_CHANGE','VISUALLY_MODIFIED','UNAVAILABLE') NULL DEFAULT NULL AFTER similarity_pct",
                'comparison_notes'     => 'VARCHAR(255) NULL AFTER comparison_status',
            ];
            foreach ($snapshotExtraCols as $colName => $colDef) {
                $existsCol = Database::fetch(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_snapshots' AND COLUMN_NAME = ? LIMIT 1",
                    [$colName]
                );
                if (!$existsCol) {
                    Database::execute("ALTER TABLE content_snapshots ADD COLUMN {$colName} {$colDef}");
                }
            }
            $settExtraCols = [
                'withdrawal_status' => "ENUM('AVAILABLE', 'LOCKED') NOT NULL DEFAULT 'AVAILABLE' AFTER settled_amount",
                'unlocked_at'       => 'TIMESTAMP NULL AFTER withdrawal_status',
            ];
            foreach ($settExtraCols as $sCol => $sDef) {
                $sHas = Database::fetch(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settlements' AND COLUMN_NAME = ? LIMIT 1",
                    [$sCol]
                );
                if (!$sHas) {
                    Database::execute("ALTER TABLE settlements ADD COLUMN {$sCol} {$sDef}");
                }
            }
            $hasSettIdx = Database::fetch(
                "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settlements' AND INDEX_NAME = 'idx_settlements_creator_wstat' LIMIT 1"
            );
            if (!$hasSettIdx) {
                Database::execute("ALTER TABLE settlements ADD INDEX idx_settlements_creator_wstat (creator_id, withdrawal_status)");
            }
            Database::execute(
                "CREATE TABLE IF NOT EXISTS user_bank_accounts (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    bank_name VARCHAR(120) NOT NULL,
                    account_holder_name VARCHAR(120) NOT NULL,
                    account_number_encrypted VARCHAR(255) NOT NULL,
                    account_number_hash VARCHAR(64) NOT NULL,
                    account_last4 VARCHAR(4) NOT NULL,
                    account_masked VARCHAR(32) NOT NULL,
                    ifsc_code VARCHAR(11) NOT NULL,
                    registered_mobile VARCHAR(20) NOT NULL,
                    account_type ENUM('SAVINGS', 'CURRENT') NOT NULL DEFAULT 'SAVINGS',
                    is_primary TINYINT(1) NOT NULL DEFAULT 0,
                    verification_status ENUM('SIMULATED_VERIFIED') NOT NULL DEFAULT 'SIMULATED_VERIFIED',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    UNIQUE KEY uniq_uba_user_acct (user_id, account_number_hash),
                    INDEX idx_uba_user (user_id),
                    INDEX idx_uba_user_primary (user_id, is_primary)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            Database::execute(
                "CREATE TABLE IF NOT EXISTS creator_withdrawals (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    creator_id INT UNSIGNED NOT NULL,
                    campaign_id INT UNSIGNED NULL,
                    settlement_id INT UNSIGNED NULL,
                    milestone_id INT UNSIGNED NULL,
                    bank_account_id INT UNSIGNED NULL,
                    payment_stage VARCHAR(80) NOT NULL DEFAULT 'Wallet Payout',
                    amount DECIMAL(12, 2) NOT NULL,
                    reference_code VARCHAR(64) NOT NULL UNIQUE,
                    idempotency_key VARCHAR(80) NULL,
                    payout_method VARCHAR(40) NOT NULL DEFAULT 'SIMULATED_WALLET',
                    bank_summary VARCHAR(160) NULL,
                    status ENUM('PENDING', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'COMPLETED',
                    notes VARCHAR(255) NULL,
                    withdrawn_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
                    FOREIGN KEY (settlement_id) REFERENCES settlements(id) ON DELETE SET NULL,
                    FOREIGN KEY (milestone_id) REFERENCES campaign_milestones(id) ON DELETE SET NULL,
                    FOREIGN KEY (bank_account_id) REFERENCES user_bank_accounts(id) ON DELETE SET NULL,
                    UNIQUE KEY uniq_cw_idempotency (idempotency_key),
                    INDEX idx_cw_creator (creator_id),
                    INDEX idx_cw_settlement (settlement_id),
                    INDEX idx_cw_bank (bank_account_id),
                    INDEX idx_cw_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $cwExtraCols = [
                'bank_account_id' => 'INT UNSIGNED NULL AFTER milestone_id',
                'bank_summary'    => 'VARCHAR(160) NULL AFTER payout_method',
            ];
            foreach ($cwExtraCols as $cwCol => $cwDef) {
                $cwHas = Database::fetch(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'creator_withdrawals' AND COLUMN_NAME = ? LIMIT 1",
                    [$cwCol]
                );
                if (!$cwHas) {
                    Database::execute("ALTER TABLE creator_withdrawals ADD COLUMN {$cwCol} {$cwDef}");
                }
            }
            Database::execute(
                "CREATE TABLE IF NOT EXISTS wallet_transactions (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    campaign_id INT UNSIGNED NULL,
                    bank_account_id INT UNSIGNED NULL,
                    related_escrow_tx_id INT UNSIGNED NULL,
                    related_withdrawal_id INT UNSIGNED NULL,
                    reference_code VARCHAR(64) NOT NULL UNIQUE,
                    idempotency_key VARCHAR(96) NULL,
                    transaction_type ENUM('MONEY_ADDED', 'ESCROW_HOLD', 'ESCROW_RELEASE', 'CREATOR_PAYMENT', 'BANK_WITHDRAWAL', 'REFUND') NOT NULL,
                    direction ENUM('CREDIT', 'DEBIT') NOT NULL,
                    amount DECIMAL(12, 2) NOT NULL,
                    balance_after DECIMAL(12, 2) NULL,
                    payment_method VARCHAR(60) NOT NULL DEFAULT 'SIMULATED_WALLET',
                    bank_masked VARCHAR(160) NULL,
                    status ENUM('COMPLETED', 'PENDING', 'FAILED') NOT NULL DEFAULT 'COMPLETED',
                    notes VARCHAR(255) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
                    FOREIGN KEY (bank_account_id) REFERENCES user_bank_accounts(id) ON DELETE SET NULL,
                    UNIQUE KEY uniq_wt_idempotency (idempotency_key),
                    INDEX idx_wt_user_created (user_id, created_at),
                    INDEX idx_wt_type (transaction_type),
                    INDEX idx_wt_status (status),
                    INDEX idx_wt_bank (bank_account_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            error_log('[CreatorTrust] ensureWorkflowSchemaEnhancements error: ' . $e->getMessage());
        }
    }

    /**
     * Resolve the active accepted collaboration_id (campaign_offers.id) for a campaign + creator pair.
     */
    public static function resolveCollaborationId(int $campaignId, ?int $creatorId = null): ?int {
        if (!Database::isConnected() || $campaignId <= 0) {
            return null;
        }
        if ($creatorId !== null && $creatorId > 0) {
            $row = Database::fetch(
                "SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND status = 'ACCEPTED' ORDER BY id DESC LIMIT 1",
                [$campaignId, $creatorId]
            );
            if ($row) {
                return (int)$row['id'];
            }
        }
        $rowAny = Database::fetch(
            "SELECT co.id FROM campaign_offers co INNER JOIN campaigns c ON c.id = co.campaign_id
             WHERE co.campaign_id = ? AND co.status = 'ACCEPTED' AND (c.selected_creator_id IS NULL OR co.creator_id = c.selected_creator_id)
             ORDER BY co.id DESC LIMIT 1",
            [$campaignId]
        );
        return $rowAny ? (int)$rowAny['id'] : null;
    }

    public static function submitDeliverable(int $campaignId, string $contentUrl, int $creatorId, string $selectedPlatform = '', string $submissionNote = ''): array {
        self::ensureWorkflowSchemaEnhancements();
        $campaign = self::getCampaignById($campaignId);
        $urlInfo = class_exists('ContentVerificationService')
            ? ContentVerificationService::validateUrlAndDetectPlatform($contentUrl)
            : ['platform' => 'social'];
        $allowedPlatforms = ['youtube', 'instagram', 'tiktok', 'facebook', 'x', 'linkedin'];
        $detectedPlat = strtolower((string)($urlInfo['platform'] ?? ''));
        $selPlat = strtolower(trim($selectedPlatform));
        if (in_array($detectedPlat, $allowedPlatforms, true)) {
            $platform = $detectedPlat;
        } elseif (in_array($selPlat, $allowedPlatforms, true)) {
            $platform = $selPlat;
        } else {
            $campPlat = strtolower((string)($campaign['platform'] ?? 'youtube'));
            $platform = in_array($campPlat, $allowedPlatforms, true) ? $campPlat : 'youtube';
        }
        $brandId = (int)($campaign['brand_id'] ?? 1);
        $title = $campaign['title'] ?? ('Campaign #' . $campaignId);
        $cleanNote = trim($submissionNote);
        $deliverableId = 0;

        if (Database::isConnected()) {
            try {
                // Enforce strict Step 2 -> Step 3 gate: escrow MUST be held & creator must be accepted/assigned
                $campGate = Database::fetch("SELECT id, selected_creator_id, status FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
                $hasAccepted = $campGate && ((int)($campGate['selected_creator_id'] ?? 0) === $creatorId || (bool)Database::fetch(
                    "SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND status = 'ACCEPTED' LIMIT 1",
                    [$campaignId, $creatorId]
                ));
                $hasActiveHold = (bool)Database::fetch(
                    "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1",
                    [$campaignId]
                );
                if (!$campGate || !$hasAccepted || !$hasActiveHold || in_array(strtoupper((string)$campGate['status']), ['SETTLED', 'CANCELLED', 'REJECTED', 'DRAFT'], true)) {
                    return [];
                }
                $collabId = self::resolveCollaborationId($campaignId, $creatorId);

                // Keep campaign at CONTENT_SUBMITTED awaiting Brand Content Review (no verification checks passed before approval)
                Database::execute("UPDATE campaigns SET status = 'CONTENT_SUBMITTED' WHERE id = ? AND status NOT IN ('SETTLED','CANCELLED','REJECTED')", [$campaignId]);

                $canonicalSubmitUrl = class_exists('ContentVerificationService')
                    ? (ContentVerificationService::normalizeContentUrl($contentUrl)['canonical_url'] ?? $contentUrl)
                    : $contentUrl;

                // Scope deliverable strictly by (campaign_id, creator_id) so multi-creator campaigns never overwrite another creator
                $existing = Database::fetch("SELECT id, revision_history FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$campaignId, $creatorId]);
                if ($existing) {
                    $deliverableId = (int)$existing['id'];
                    $hist = json_decode((string)($existing['revision_history'] ?? '[]'), true);
                    if (!is_array($hist)) {
                        $hist = [];
                    }
                    $hist[] = [
                        'event' => 'CREATOR_RESUBMITTED',
                        'actor' => 'Creator',
                        'content_url' => $contentUrl,
                        'note' => $cleanNote !== '' ? $cleanNote : 'Corrected deliverable URL submitted for brand review.',
                        'at' => date('Y-m-d H:i:s'),
                    ];
                    Database::execute(
                        "UPDATE deliverables
                         SET collaboration_id = COALESCE(?, collaboration_id),
                             content_url = ?, canonical_url = ?, platform = ?, status = 'PENDING', link_status = 'PENDING', retention_status = 'PENDING',
                             capture_status = 'PENDING', capture_outcome = NULL, capture_reason = NULL, capture_diagnostics = NULL,
                             brand_review_status = 'PENDING', brand_review_notes = NULL, rejection_reason = NULL, reviewed_by = NULL, reviewed_at = NULL,
                             current_check_count = 0, submitted_at = NOW(), notes = ?, revision_history = ?
                         WHERE id = ?",
                        [$collabId, $contentUrl, substr($canonicalSubmitUrl, 0, 500), $platform, $cleanNote !== '' ? $cleanNote : null, json_encode($hist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $deliverableId]
                    );
                    Database::execute("DELETE FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3)", [$deliverableId]);
                    $isResubmit = true;
                } else {
                    $initHist = json_encode([[
                        'event' => 'CREATOR_SUBMITTED',
                        'actor' => 'Creator',
                        'content_url' => $contentUrl,
                        'note' => $cleanNote !== '' ? $cleanNote : 'Published content URL submitted for brand review.',
                        'at' => date('Y-m-d H:i:s'),
                    ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    Database::execute(
                        "INSERT INTO deliverables (campaign_id, collaboration_id, creator_id, content_url, canonical_url, platform, current_check_count, required_check_count, status, link_status, retention_status, brand_review_status, notes, revision_history) 
                         VALUES (?, ?, ?, ?, ?, ?, 0, 3, 'PENDING', 'PENDING', 'PENDING', 'PENDING', ?, ?)",
                        [$campaignId, $collabId, $creatorId, $contentUrl, substr($canonicalSubmitUrl, 0, 500), $platform, $cleanNote !== '' ? $cleanNote : null, $initHist]
                    );
                    $deliverableId = (int)Database::lastInsertId();
                    $isResubmit = false;
                }

                // Queue Hour 1, Hour 12, Hour 24 retention checkpoints as PENDING — Verification starts strictly AFTER Brand approval!
                Database::execute(
                    "INSERT INTO verification_logs (campaign_id, deliverable_id, collaboration_id, check_number, scheduled_at, status, response_summary) 
                     VALUES (?, ?, ?, 1, NOW(), 'PENDING', 'Queued — Initial verification begins after Brand reviews & approves content.')",
                    [$campaignId, $deliverableId, $collabId]
                );
                Database::execute(
                    "INSERT INTO verification_logs (campaign_id, deliverable_id, collaboration_id, check_number, scheduled_at, status, response_summary) 
                     VALUES (?, ?, ?, 2, DATE_ADD(NOW(), INTERVAL 12 HOUR), 'PENDING', 'Scheduled retention verification check at 12-hour interval (after Brand approval).')",
                    [$campaignId, $deliverableId, $collabId]
                );
                Database::execute(
                    "INSERT INTO verification_logs (campaign_id, deliverable_id, collaboration_id, check_number, scheduled_at, status, response_summary) 
                     VALUES (?, ?, ?, 3, DATE_ADD(NOW(), INTERVAL 24 HOUR), 'PENDING', 'Final 24-hour retention check prior to Final Escrow release eligibility.')",
                    [$campaignId, $deliverableId, $collabId]
                );

                // Ensure Stage 2 & Stage 3 stay PENDING upon URL submission (mandatory Brand review + retention verification)
                self::syncCampaignMilestoneStatuses($campaignId);

                // Enqueue initial live Playwright screenshot capture (check_number = 0) for Brand inspection BEFORE review
                if ($deliverableId > 0 && class_exists('ContentVerificationService')) {
                    ContentVerificationService::enqueueBackgroundScreenshotJob($campaignId, $deliverableId, 0, null);
                }

                // Notifications for Brand Sponsor + Platform Admin on content submission / resubmission
                $initLinkStat = 'PENDING_REVIEW';
                $crUser = self::getUserById($creatorId);
                $crName = (string)($crUser['name'] ?? ("Creator #{$creatorId}"));
                $brandTitle = !empty($isResubmit) ? 'Content Resubmitted for Review' : 'Creator Submitted Content';
                $brandMsg = !empty($isResubmit)
                    ? "{$crName} resubmitted corrected content for '{$title}' ({$contentUrl}). Open Content Review to inspect and approve or reject."
                    : "{$crName} submitted published content for '{$title}' ({$contentUrl}). Review and approve or reject to begin verification.";
                $subEvtKey = 'deliv_submit_d' . $deliverableId . '_' . substr(md5($contentUrl . '|' . (!empty($isResubmit) ? 'r' : 'i')), 0, 12);
                self::insertNotificationSafe($brandId, $brandTitle, $brandMsg, 'verification', "campaigns/view.php?id={$campaignId}", $campaignId, $collabId, $subEvtKey);
                self::notifyAdmins(
                    !empty($isResubmit) ? 'Creator Resubmitted Deliverable' : 'Creator Submitted Deliverable',
                    "{$crName} submitted content URL for '{$title}'. Awaiting Brand review before retention verification starts.",
                    'verification',
                    "admin.php?tab=campaigns&view_campaign_id={$campaignId}",
                    $campaignId,
                    $collabId,
                    'adm_' . $subEvtKey
                );

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('deliverable', ?, ?, ?, ?, ?)",
                    [$campaignId, !empty($isResubmit) ? 'DELIVERABLE_RESUBMITTED' : 'DELIVERABLE_SUBMITTED', "URL: {$contentUrl}" . ($cleanNote !== '' ? " | Note: {$cleanNote}" : ''), $creatorId, self::getClientIp()]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] submitDeliverable MySQL error: " . $e->getMessage());
            }
        }

        // Synchronize in session state
        $campaigns = self::getState('campaigns');
        $updatedCampaign = null;

        foreach ($campaigns as &$c) {
            if ((int)$c['id'] === $campaignId) {
                $c['content_url'] = $contentUrl;
                $c['status'] = 'CONTENT_SUBMITTED';
                $c['verified_checks'] = 0;
                $c['progress_percentage'] = 45;
                $updatedCampaign = $c;
                break;
            }
        }
        self::saveState('campaigns', $campaigns);

        // Add pending initial check log (never auto-pass before Brand approval)
        $log = [
            'id' => time(),
            'deliverable_id' => $deliverableId,
            'campaign_id' => $campaignId,
            'campaign_title' => $updatedCampaign['title'] ?? 'Campaign #' . $campaignId,
            'creator_name' => $updatedCampaign['creator_name'] ?? 'Creator',
            'platform' => $updatedCampaign['platform'] ?? 'youtube',
            'check_number' => 1,
            'scheduled_interval' => 'Hour 1 (Initial)',
            'status' => 'PENDING',
            'http_status_code' => null,
            'ip_resolved' => null,
            'response_time_ms' => null,
            'executed_at' => null,
            'summary' => 'Queued — Initial verification begins after Brand reviews & approves content.',
        ];

        $logs = self::getState('verification_logs');
        array_unshift($logs, $log);

        // Add scheduled Hour 12 & Hour 24 pending checks
        $logs[] = [
            'id' => time() + 1,
            'campaign_id' => $campaignId,
            'campaign_title' => $updatedCampaign['title'] ?? 'Campaign #' . $campaignId,
            'creator_name' => $updatedCampaign['creator_name'] ?? 'Creator',
            'platform' => $updatedCampaign['platform'] ?? 'youtube',
            'check_number' => 2,
            'scheduled_interval' => 'Hour 12',
            'status' => 'PENDING',
            'http_status_code' => null,
            'ip_resolved' => null,
            'response_time_ms' => null,
            'executed_at' => null,
            'summary' => 'Scheduled retention verification check at 12-hour interval.',
        ];
        $logs[] = [
            'id' => time() + 2,
            'campaign_id' => $campaignId,
            'campaign_title' => $updatedCampaign['title'] ?? 'Campaign #' . $campaignId,
            'creator_name' => $updatedCampaign['creator_name'] ?? 'Creator',
            'platform' => $updatedCampaign['platform'] ?? 'youtube',
            'check_number' => 3,
            'scheduled_interval' => 'Hour 24 (Final)',
            'status' => 'PENDING',
            'http_status_code' => null,
            'ip_resolved' => null,
            'response_time_ms' => null,
            'executed_at' => null,
            'summary' => 'Final 24-hour retention check prior to escrow release eligibility.',
        ];
        self::saveState('verification_logs', $logs);

        self::addAuditLog('deliverable', $campaignId, 'DELIVERABLE_SUBMITTED', "URL: {$contentUrl}", $creatorId);

        return $log;
    }

    public static function runAcceleratedVerification(int $campaignId): bool {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        if (Database::isConnected()) {
            try {
                $hasHeld = (bool)Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
                $delivGate = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
                if (!$hasHeld || !$delivGate || strtoupper((string)($delivGate['brand_review_status'] ?? 'PENDING')) !== 'APPROVED') {
                    return false;
                }
                Database::execute(
                    "UPDATE deliverables SET current_check_count = 3, status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', verification_completed_at = NOW() WHERE campaign_id = ?",
                    [$campaignId]
                );
                Database::execute(
                    "UPDATE verification_logs 
                     SET status = 'VERIFIED', http_status_code = 200, ip_resolved = '142.250.190.78', response_time_ms = 185, executed_at = NOW(), response_summary = 'Retention verified active (HTTP 200 OK). Content verified untouched.' 
                     WHERE campaign_id = ? AND status = 'PENDING'",
                    [$campaignId]
                );
                $delivAfter = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
                $tracker = self::computeRetentionTracker($camp, $delivAfter ?: null, self::getVerificationLogs($campaignId));
                $isApprovedAndDone = $delivAfter
                    && strtoupper((string)($delivAfter['brand_review_status'] ?? '')) === 'APPROVED'
                    && !empty($tracker['all_three_passed'])
                    && !empty($tracker['retention_completed'])
                    && empty($tracker['has_violation']);

                if ($isApprovedAndDone) {
                    Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ? AND status NOT IN ('SETTLED','CANCELLED','REVIEW_REQUIRED')", [$campaignId]);
                    self::insertNotificationSafe(
                        (int)$camp['brand_id'],
                        'Final Escrow Eligible for Release',
                        "All 3 retention checks passed for '{$camp['title']}'. Click Release Final Escrow in Escrow & Payments to complete final payout.",
                        'escrow',
                        "brand.php?tab=escrow#brd-escrow-card-{$campaignId}",
                        $campaignId
                    );
                    if (!empty($camp['selected_creator_id'])) {
                        self::insertNotificationSafe(
                            (int)$camp['selected_creator_id'],
                            'Retention Verification Completed',
                            "All 3 retention verification checks passed for '{$camp['title']}'. Your final milestone is now eligible for brand release.",
                            'verification',
                            "contracts.php?id={$campaignId}",
                            $campaignId
                        );
                    }
                } else {
                    Database::execute("UPDATE campaigns SET status = 'VERIFYING' WHERE id = ? AND status NOT IN ('SETTLED','CANCELLED','REVIEW_REQUIRED','READY_FOR_RELEASE')", [$campaignId]);
                }
                self::syncCampaignMilestoneStatuses($campaignId);

                self::notifyAdmins(
                    'Verification Checkpoints Completed (3/3)',
                    "Campaign '{$camp['title']}' completed Hour 1, Hour 12, and Hour 24 verification checks" . ($isApprovedAndDone ? ' (Final escrow eligible for brand release).' : ' (Awaiting brand review/retention window).'),
                    'verification',
                    "admin.php?tab=campaigns&view_campaign_id={$campaignId}"
                );
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, ip_address) 
                     VALUES ('verification', ?, 'VERIFICATION_ACCELERATED', 'All 3 retention checks passed (final 50% requires explicit brand confirmation)', ?)",
                    [$campaignId, self::getClientIp()]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] runAcceleratedVerification MySQL error: " . $e->getMessage());
            }
        }

        $campaigns = self::getState('campaigns');
        $found = false;

        foreach ($campaigns as &$c) {
            if ((int)$c['id'] === $campaignId) {
                $c['verified_checks'] = 3;
                $c['status'] = 'READY_FOR_RELEASE';
                $c['progress_percentage'] = 100;
                $found = true;
                break;
            }
        }

        if ($found) {
            self::saveState('campaigns', $campaigns);

            $logs = self::getState('verification_logs');
            foreach ($logs as &$l) {
                if ((int)($l['campaign_id'] ?? 0) === $campaignId && $l['status'] === 'PENDING') {
                    $l['status'] = 'VERIFIED';
                    $l['http_status_code'] = 200;
                    $l['ip_resolved'] = '142.250.190.78';
                    $l['response_time_ms'] = rand(160, 210);
                    $l['executed_at'] = date('Y-m-d H:i:s');
                    $l['summary'] = 'Retention verified active (HTTP 200 OK). Content verified untouched.';
                }
            }
            self::saveState('verification_logs', $logs);

            self::addNotification([
                'user_id' => $camp['brand_id'],
                'title' => 'Retention Satisfied — Escrow Ready',
                'message' => "Campaign '{$camp['title']}' completed all 24-hour checks. Escrow is ready for release.",
                'type' => 'escrow',
                'link' => "campaigns/view.php?id={$campaignId}",
            ]);
            return true;
        }
        return false;
    }

    public static function captureDeliverableEvidenceFile(int $campaignId, int $checkNumber, string $contentUrl): ?string {
        if (!preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', $contentUrl, $m)) {
            return null;
        }
        $ytId = $m[1];
        $dir = __DIR__ . '/../uploads/evidence';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $thumbUrl = "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg";
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($thumbUrl);
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if (empty(ini_get('curl.cainfo')) && defined('CURLSSLOPT_NATIVE_CA')) {
            $curlOpts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $curlOpts);
        $bytes = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && is_string($bytes) && strlen($bytes) > 500 && @getimagesizefromstring($bytes)) {
            $safeName = "camp_{$campaignId}_chk_{$checkNumber}_{$ytId}.jpg";
            if (@file_put_contents($dir . '/' . $safeName, $bytes) !== false) {
                return $safeName;
            }
        }
        return null;
    }

    public static function saveUploadedEvidenceFile(int $campaignId, int $checkNumber, array $file, int $adminId): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => 'Please select a valid PNG, JPEG, or WEBP screenshot file.'];
        }
        if (($file['size'] ?? 0) > 4 * 1024 * 1024 || ($file['size'] ?? 0) <= 0) {
            return ['success' => false, 'error' => 'Screenshot file size must be between 1 byte and 4 MB.'];
        }
        $tmpPath = $file['tmp_name'] ?? '';
        if (!is_uploaded_file($tmpPath) && !file_exists($tmpPath)) {
            return ['success' => false, 'error' => 'Uploaded file could not be verified.'];
        }
        $imgInfo = @getimagesize($tmpPath);
        $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = $imgInfo['mime'] ?? '';
        if (!isset($allowedMimes[$mime])) {
            return ['success' => false, 'error' => 'Only PNG, JPG, and WEBP image screenshots are allowed.'];
        }
        $ext = $allowedMimes[$mime];
        $dir = __DIR__ . '/../uploads/evidence';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $filename = "ev_{$campaignId}_chk_{$checkNumber}_" . bin2hex(random_bytes(6)) . ".{$ext}";
        $dest = $dir . '/' . $filename;
        $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $dest) : @copy($tmpPath, $dest);
        if (!$moved) {
            return ['success' => false, 'error' => 'Failed to save evidence screenshot securely.'];
        }

        if (Database::isConnected()) {
            try {
                $deliv = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
                if ($deliv) {
                    $did = (int)$deliv['id'];
                    $existingLog = Database::fetch(
                        "SELECT id, raw_headers FROM verification_logs WHERE deliverable_id = ? AND check_number = ? ORDER BY id DESC LIMIT 1",
                        [$did, $checkNumber]
                    );
                    if ($existingLog) {
                        $prevHdr = trim((string)($existingLog['raw_headers'] ?? ''));
                        $newHdr = ($prevHdr ? $prevHdr . "\n" : '') . "Evidence-File: {$filename}";
                        Database::execute("UPDATE verification_logs SET raw_headers = ? WHERE id = ?", [$newHdr, (int)$existingLog['id']]);
                    } else {
                        Database::execute(
                            "INSERT INTO verification_logs (campaign_id, deliverable_id, check_number, scheduled_at, executed_at, status, response_summary, raw_headers)
                             VALUES (?, ?, ?, NOW(), NOW(), 'VERIFIED', ?, ?)",
                            [$campaignId, $did, $checkNumber, "Admin uploaded verification screenshot evidence.", "Evidence-File: {$filename}"]
                        );
                    }
                }
                self::addAuditLog('verification', $campaignId, 'EVIDENCE_UPLOADED', "Uploaded screenshot {$filename} for checkpoint #{$checkNumber}", $adminId);
            } catch (Exception $e) {
                error_log("[CreatorTrust] saveUploadedEvidenceFile MySQL error: " . $e->getMessage());
            }
        }
        return ['success' => true, 'filename' => $filename];
    }

    public static function extractEvidenceFiles(?string $rawHeaders): array {
        if (empty($rawHeaders)) return [];
        $files = [];
        if (preg_match_all('/Evidence-File:\s*([a-zA-Z0-9_.-]+)/i', $rawHeaders, $matches)) {
            foreach ($matches[1] as $fname) {
                $safe = basename($fname);
                if (file_exists(__DIR__ . '/../uploads/evidence/' . $safe)) {
                    $files[] = $safe;
                }
            }
        }
        return array_values(array_unique($files));
    }

    public static function runVerificationCheckpoint(int $campaignId, int $adminId): array {
        $camp = self::getCampaignById($campaignId);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required for checkpoint execution.'];
        }

        $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
        if (!$deliv) {
            return ['success' => false, 'error' => 'No deliverable URL has been submitted for this campaign yet.'];
        }
        $hasHeld = (bool)Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
        if (!$hasHeld) {
            return ['success' => false, 'error' => 'Retention verification cannot run until Brand funds simulated escrow.'];
        }
        if (strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING')) !== 'APPROVED') {
            return ['success' => false, 'error' => 'Retention verification starts only after the Brand approves the submitted deliverable.'];
        }
        $did = (int)$deliv['id'];
        $url = trim((string)($deliv['content_url'] ?? ''));

        // Pick next PENDING scheduled checkpoint, or retry existing INCONCLUSIVE/FAILED slot without creating duplicates
        $nextPending = Database::fetch(
            "SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'PENDING' ORDER BY check_number ASC LIMIT 1",
            [$did]
        );
        if (!$nextPending) {
            $nextRetry = Database::fetch(
                "SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status IN ('INCONCLUSIVE', 'FAILED') ORDER BY check_number ASC LIMIT 1",
                [$did]
            );
            if ($nextRetry) {
                $nextPending = $nextRetry;
            } else {
                $verifiedCount = (int)(Database::fetch(
                    "SELECT COUNT(DISTINCT check_number) AS c FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'VERIFIED'",
                    [$did]
                )['c'] ?? 0);
                if ($verifiedCount >= 3) {
                    return ['success' => false, 'error' => 'All scheduled verification checkpoints (Initial, 12h, 24h) are already completed without duplicates.'];
                }
                $existingNums = array_map(fn($r) => (int)$r['check_number'], Database::query(
                    "SELECT DISTINCT check_number FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3)",
                    [$did]
                ));
                $nextNum = null;
                foreach ([1, 2, 3] as $cand) {
                    if (!in_array($cand, $existingNums, true)) {
                        $nextNum = $cand;
                        break;
                    }
                }
                if ($nextNum === null) {
                    return ['success' => false, 'error' => 'All scheduled verification checkpoints (Initial, 12h, 24h) are already completed without duplicates.'];
                }
                Database::execute(
                    "INSERT INTO verification_logs (campaign_id, deliverable_id, check_number, scheduled_at, status, response_summary)
                     VALUES (?, ?, ?, NOW(), 'PENDING', 'Triggered live verification checkpoint.')",
                    [$campaignId, $did, $nextNum]
                );
                $nextPending = Database::fetch("SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number = ? ORDER BY id DESC LIMIT 1", [$did, $nextNum]);
            }
        }

        $logId = (int)$nextPending['id'];
        $checkNum = (int)$nextPending['check_number'];

        // SSRF-Protected URL & cURL probe
        // SSRF-Protected URL & cURL probe
        $config = require __DIR__ . '/../config/config.php';
        $allowedHosts = $config['verification']['allowed_hosts'] ?? ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'instagram.com', 'www.instagram.com', 'tiktok.com', 'www.tiktok.com', 'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch', 'x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'linkedin.com', 'www.linkedin.com'];
        $parsed = parse_url($url);
        $scheme = strtolower($parsed['scheme'] ?? '');
        $host = strtolower($parsed['host'] ?? '');

        $probeStatus = 'FAILED';
        $httpCode = 400;
        $resolvedIp = null;
        $latencyMs = 0;
        $summary = '';
        $errorDetails = null;
        $rawHeaders = '';

        if ($scheme !== 'https') {
            $summary = 'Rejected non-HTTPS URL during verification probe.';
            $errorDetails = 'Only secure HTTPS URLs are accepted.';
        } elseif (!in_array($host, $allowedHosts, true)) {
            $httpCode = 403;
            $summary = "SSRF Allowlist Blocked: Host '{$host}' is not permitted.";
            $errorDetails = $summary;
        } else {
            $ip = @gethostbyname($host);
            $resolvedIp = ($ip && $ip !== $host) ? $ip : null;
            if ($resolvedIp && filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $httpCode = 403;
                $summary = "SSRF Private IP Blocked: {$resolvedIp}";
                $errorDetails = $summary;
            } else {
                $t0 = microtime(true);
                $ch = curl_init($url);
                $probeOpts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_NOBODY => true,
                    CURLOPT_HEADER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_TIMEOUT => (int)($config['verification']['curl_timeout'] ?? 8),
                    CURLOPT_CONNECTTIMEOUT => (int)($config['verification']['curl_connect_timeout'] ?? 5),
                    CURLOPT_USERAGENT => $config['verification']['user_agent'] ?? 'CreatorTrust-VerificationBot/1.0',
                    CURLOPT_SSL_VERIFYPEER => true,
                ];
                if (empty(ini_get('curl.cainfo')) && defined('CURLSSLOPT_NATIVE_CA')) {
                    $probeOpts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
                }
                curl_setopt_array($ch, $probeOpts);
                $respHeaders = curl_exec($ch);
                $latencyMs = max(1, (int)((microtime(true) - $t0) * 1000));
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_close($ch);

                $rawHeaders = is_string($respHeaders) ? substr(trim($respHeaders), 0, 1200) : '';
                if ($curlErr !== '') {
                    $probeStatus = 'INCONCLUSIVE';
                    $summary = "Network/API check failed ({$curlErr}). Requires manual admin review.";
                    $errorDetails = $curlErr;
                } elseif ($httpCode >= 200 && $httpCode < 400) {
                    $probeStatus = 'VERIFIED';
                    $summary = "HTTP {$httpCode} OK — Content verified live at checkpoint #{$checkNum}.";
                } elseif (in_array($httpCode, [401, 403, 429], true)) {
                    $probeStatus = 'INCONCLUSIVE';
                    $summary = "HTTP {$httpCode} — Rate limit or login wall encountered. Flagged for review.";
                    $errorDetails = $summary;
                } else {
                    $probeStatus = 'FAILED';
                    $summary = "HTTP {$httpCode} — Content unavailable, deleted, or returned error.";
                    $errorDetails = $summary;
                }
            }
        }

        $evFile = ($probeStatus === 'VERIFIED') ? self::captureDeliverableEvidenceFile($campaignId, $checkNum, $url) : null;
        if ($evFile) {
            $rawHeaders = ($rawHeaders ? $rawHeaders . "\n" : '') . "Evidence-File: {$evFile}";
        }

        Database::execute(
            "UPDATE verification_logs
             SET executed_at = NOW(), status = ?, http_status_code = ?, ip_resolved = ?, response_time_ms = ?, response_summary = ?, error_details = ?, raw_headers = ?
             WHERE id = ?",
            [$probeStatus, $httpCode ?: null, $resolvedIp, $latencyMs, $summary, $errorDetails, $rawHeaders ?: null, $logId]
        );

        $verifiedCnt = (int)(Database::fetch(
            "SELECT COUNT(DISTINCT check_number) AS c FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'VERIFIED'",
            [$did]
        )['c'] ?? 0);

        if ($probeStatus === 'FAILED' || $probeStatus === 'INCONCLUSIVE') {
            $failMode = $probeStatus === 'FAILED';
            Database::execute(
                "UPDATE deliverables SET status = ?, link_status = ?, retention_status = ?, current_check_count = ?, notes = ? WHERE id = ?",
                [$failMode ? 'FAILED' : 'FLAGGED', $failMode ? 'FAILED' : 'INACCESSIBLE', $failMode ? 'REMOVED' : 'UNAVAILABLE', $verifiedCnt, $summary, $did]
            );
            Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED')", [$campaignId]);
            self::syncCampaignMilestoneStatuses($campaignId);
            $cTitleFail = (string)($camp['title'] ?? ("Campaign #{$campaignId}"));
            if (!empty($camp['brand_id'])) {
                self::insertNotificationSafe(
                    (int)$camp['brand_id'],
                    "Retention Checkpoint #{$checkNum} Failed",
                    "Checkpoint #{$checkNum} for '{$cTitleFail}' did not pass ({$summary}). Final 50% escrow remains safely held.",
                    'verification',
                    "brand.php?tab=deliverables",
                    $campaignId
                );
            }
            self::notifyAdmins(
                "Retention Check #{$checkNum} Violation",
                "Campaign '{$cTitleFail}' failed Check #{$checkNum} ({$summary}). Flagged for review; final escrow held.",
                'verification',
                "admin.php?tab=campaigns&view_campaign_id={$campaignId}"
            );
        } elseif ($verifiedCnt >= 3) {
            Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3, verification_completed_at = NOW(), notes = ? WHERE id = ?", [$summary, $did]);
            $delivFresh = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$did]);
            $tracker = self::computeRetentionTracker($camp, $delivFresh ?: null, self::getVerificationLogs($campaignId));
            $readyFinal = $delivFresh
                && strtoupper((string)($delivFresh['brand_review_status'] ?? '')) === 'APPROVED'
                && !empty($tracker['all_three_passed'])
                && !empty($tracker['retention_completed'])
                && empty($tracker['has_violation']);
            if ($readyFinal) {
                Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED', 'REVIEW_REQUIRED')", [$campaignId]);
                if (!empty($camp['brand_id'])) {
                    self::insertNotificationSafe(
                        (int)$camp['brand_id'],
                        'Final Escrow Eligible for Release',
                        "All 3 retention checkpoints passed for '{$camp['title']}'. Click Release Final Escrow to complete payout.",
                        'escrow',
                        "brand.php?tab=escrow#brd-escrow-card-{$campaignId}",
                        $campaignId
                    );
                }
            }
            self::syncCampaignMilestoneStatuses($campaignId);
            self::notifyAdmins(
                'All 3 Retention Checks Passed',
                "Campaign '{$camp['title']}' passed Hour 1, Hour 12, and Hour 24 verification checks.",
                'verification',
                "admin.php?tab=campaigns&view_campaign_id={$campaignId}"
            );
        } else {
            Database::execute("UPDATE deliverables SET status = 'VERIFYING', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = ? WHERE id = ?", [$verifiedCnt, $did]);
            self::syncCampaignMilestoneStatuses($campaignId);
        }

        self::addAuditLog('verification', $campaignId, 'VERIFICATION_CHECK_EXECUTED', "Check #{$checkNum}: {$probeStatus} ({$httpCode}) | {$summary}", $adminId);
        $delivCreatorId = (int)($deliv['creator_id'] ?? ($camp['selected_creator_id'] ?? 0));
        if ($delivCreatorId > 0) {
            $cTitleClean = (string)($camp['title'] ?? ("Campaign #{$campaignId}"));
            $notifVerifTitle = $probeStatus === 'VERIFIED'
                ? "Verification Check #{$checkNum} Passed"
                : ($probeStatus === 'FAILED' ? 'Verification Check Failed' : 'Verification Needs Attention');
            self::insertNotificationSafe(
                $delivCreatorId,
                $notifVerifTitle,
                "Check #{$checkNum} for '{$cTitleClean}' finished: {$probeStatus} ({$summary}).",
                'verification',
                'campaigns/index.php?view=my&section=deliverables'
            );
        }
        if (!empty($camp['brand_id'])) {
            $bVerifTitle = $probeStatus === 'VERIFIED'
                ? "Verification Check #{$checkNum} Passed"
                : "Verification Alert (Check #{$checkNum})";
            self::insertNotificationSafe(
                (int)$camp['brand_id'],
                $bVerifTitle,
                "Automated Check #{$checkNum} on '{$camp['title']}': {$probeStatus}.",
                'verification',
                'brand.php?tab=deliverables'
            );
        }
        return ['success' => true, 'status' => $probeStatus, 'http_code' => $httpCode, 'summary' => $summary, 'check_number' => $checkNum];
    }

    public static function getVerificationLogs(?int $campaignId = null, ?int $creatorId = null): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            vl.id, vl.campaign_id, vl.deliverable_id, vl.collaboration_id, vl.check_number,
                            vl.scheduled_at, vl.executed_at, vl.status, vl.http_status_code,
                            vl.ip_resolved, vl.response_time_ms, vl.response_summary AS summary,
                            vl.raw_headers, vl.error_details,
                            c.title AS campaign_title, c.platform,
                            COALESCE(cr.name, cr2.name) AS creator_name,
                            COALESCE(d.creator_id, c.selected_creator_id) AS creator_id,
                            CASE 
                                WHEN vl.check_number = 1 THEN 'Hour 1 (Initial)'
                                WHEN vl.check_number = 2 THEN 'Hour 12'
                                WHEN vl.check_number = 3 THEN 'Hour 24 (Final)'
                                ELSE CONCAT('Check #', vl.check_number)
                            END AS scheduled_interval
                        FROM verification_logs vl
                        LEFT JOIN campaigns c ON vl.campaign_id = c.id
                        LEFT JOIN deliverables d ON vl.deliverable_id = d.id
                        LEFT JOIN users cr ON d.creator_id = cr.id
                        LEFT JOIN users cr2 ON c.selected_creator_id = cr2.id
                        WHERE 1=1";
                $params = [];
                if ($campaignId !== null && $campaignId > 0) {
                    $sql .= " AND vl.campaign_id = ?";
                    $params[] = $campaignId;
                }
                if ($creatorId !== null && $creatorId > 0) {
                    $sql .= " AND COALESCE(d.creator_id, c.selected_creator_id) = ?";
                    $params[] = $creatorId;
                }
                $sql .= " ORDER BY vl.id DESC";
                $rows = Database::query($sql, $params);
                return $rows;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getVerificationLogs MySQL error: " . $e->getMessage());
            }
        }

        $logs = self::getState('verification_logs');
        if ($campaignId !== null) {
            $logs = array_filter($logs, fn($l) => (int)($l['campaign_id'] ?? 0) === $campaignId);
        }
        return array_values($logs);
    }

    // =========================================================================
    // ESCROW LEDGER & SETTLEMENTS
    // =========================================================================

    public static function getEscrowTransactions(?int $campaignId = null): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            et.id, et.campaign_id, et.brand_id, et.creator_id, et.milestone_id,
                            et.transaction_type, et.transaction_type AS type,
                            et.amount, et.gross_amount, et.commission_amount, et.commission_pct,
                            et.status, et.reference_code, et.payment_mode, et.notes, et.created_at,
                            c.title AS campaign_title, c.commission_pct AS camp_commission_pct,
                            b.name AS brand_name,
                            COALESCE(cr.name, cr2.name, 'Escrow Reserve') AS creator_name
                        FROM escrow_transactions et
                        LEFT JOIN campaigns c ON et.campaign_id = c.id
                        LEFT JOIN users b ON et.brand_id = b.id
                        LEFT JOIN users cr ON et.creator_id = cr.id
                        LEFT JOIN users cr2 ON c.selected_creator_id = cr2.id";
                $params = [];
                if ($campaignId !== null) {
                    $sql .= " WHERE et.campaign_id = ?";
                    $params[] = $campaignId;
                }
                $sql .= " ORDER BY et.id DESC";
                $rows = Database::query($sql, $params);
                return $rows;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getEscrowTransactions MySQL error: " . $e->getMessage());
            }
        }

        $txs = self::getState('escrow_transactions');
        if ($campaignId !== null) {
            $txs = array_filter($txs, fn($t) => (int)($t['campaign_id'] ?? 0) === $campaignId);
        }
        return array_values($txs);
    }

    public static function addEscrowTransaction(array $tx): void {
        if (Database::isConnected()) {
            try {
                $txType = $tx['transaction_type'] ?? ($tx['type'] ?? 'DEPOSIT_SIMULATED');
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes, created_at) 
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $tx['campaign_id'] ?? 1,
                        $tx['brand_id'] ?? 2,
                        !empty($tx['creator_id']) ? $tx['creator_id'] : null,
                        $txType,
                        $tx['amount'] ?? 0.00,
                        $tx['status'] ?? 'HELD',
                        $tx['reference_code'] ?? ('ESC-' . time()),
                        $tx['notes'] ?? '',
                        $tx['created_at'] ?? date('Y-m-d H:i:s')
                    ]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] addEscrowTransaction MySQL error: " . $e->getMessage());
            }
        }

        $txs = self::getState('escrow_transactions');
        $newId = count($txs) ? (max(array_column($txs, 'id')) + 1) : 1;
        $tx['id'] = $newId;
        array_unshift($txs, $tx);
        self::saveState('escrow_transactions', $txs);
    }

    public static function getDefaultPlatformCommissionPct(): float {
        require_once __DIR__ . '/PaymentGatewayService.php';
        $cfg = PaymentGatewayService::getPlatformTaxSettings();
        return round(max(0.0, min(25.0, (float)($cfg['platform_fee_pct'] ?? 10.0))), 2);
    }

    public static function getCampaignCommissionPct(int $campaignId): float {
        if (Database::isConnected() && $campaignId > 0) {
            try {
                $row = Database::fetch("SELECT commission_pct FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
                if ($row && isset($row['commission_pct']) && (float)$row['commission_pct'] >= 0.0) {
                    return round((float)$row['commission_pct'], 2);
                }
            } catch (Exception $e) {
                // Fall back to global configurable rate
            }
        }
        return self::getDefaultPlatformCommissionPct();
    }

    /**
     * Checks whether the Brand already paid the Platform Service Fee + GST upfront at checkout
     * so milestone/full payout releases deliver 100% of agreed creator escrow without double deduction.
     */
    public static function hasBrandPaidPlatformFeeUpfront(int $campaignId): bool {
        if (!Database::isConnected() || $campaignId <= 0) {
            return false;
        }
        try {
            $row = Database::fetch(
                "SELECT epo.id
                 FROM escrow_payment_orders epo
                 WHERE epo.campaign_id = ?
                   AND epo.status = 'SUCCESS'
                   AND epo.fee_calc_mode = 'BRAND_PAYS_ON_TOP'
                   AND EXISTS (
                       SELECT 1 FROM platform_revenue_ledger prl
                       WHERE prl.payment_order_id = epo.id AND prl.entry_type = 'PLATFORM_COMMISSION'
                   )
                 LIMIT 1",
                [$campaignId]
            );
            return (bool)$row;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Records PLATFORM_COMMISSION ONCE inside an active MySQL transaction when payout actually releases.
     * Held escrow funds NEVER count as earned revenue; duplicate deductions are prevented via FOR UPDATE checks.
     */
    public static function recordPlatformCommissionInTx(
        int $campaignId,
        ?int $milestoneId,
        int $escrowTxId,
        float $grossAmount,
        float $commPct,
        int $brandId,
        ?int $creatorId,
        string $campaignTitle = '',
        string $mode = 'DEMO_SIMULATED'
    ): float {
        if (!Database::isConnected() || $grossAmount <= 0 || $commPct <= 0) {
            return 0.0;
        }
        $commAmt = round($grossAmount * ($commPct / 100.0), 2);
        if ($commAmt <= 0) {
            return 0.0;
        }

        if ($milestoneId !== null && $milestoneId > 0) {
            $dup = Database::fetch(
                "SELECT id FROM platform_revenue_ledger WHERE milestone_id = ? AND entry_type = 'PLATFORM_COMMISSION' LIMIT 1 FOR UPDATE",
                [$milestoneId]
            );
            if ($dup) {
                return 0.0;
            }
            $refCode = 'COMM-MS' . $milestoneId . '-C' . $campaignId;
        } else {
            $refCode = 'COMM-FULL-C' . $campaignId;
            $dup = Database::fetch(
                "SELECT id FROM platform_revenue_ledger WHERE reference_code = ? AND entry_type = 'PLATFORM_COMMISSION' LIMIT 1 FOR UPDATE",
                [$refCode]
            );
            if ($dup) {
                return 0.0;
            }
        }

        Database::execute(
            "INSERT INTO platform_revenue_ledger
                (campaign_id, payment_order_id, milestone_id, escrow_tx_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
             VALUES (?, NULL, ?, ?, ?, ?, 'PLATFORM_COMMISSION', ?, ?, ?, ?, 1, ?, ?)",
            [
                $campaignId,
                $milestoneId,
                $escrowTxId > 0 ? $escrowTxId : null,
                $brandId,
                $creatorId,
                $grossAmount,
                $commPct,
                $commAmt,
                $mode,
                $refCode,
                "Platform commission ({$commPct}%) earned on released payout for '" . ($campaignTitle ?: ('Campaign #' . $campaignId)) . "'",
            ]
        );
        return $commAmt;
    }

    public static function holdEscrow(int $campaignId, int $actorId, string $notes = 'Simulated campaign balance reserved in escrow'): bool {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) return false;

        $amount = (float)$campaign['budget'];
        if ($amount <= 0) return false;
        $brandId = (int)$campaign['brand_id'];
        $creatorId = !empty($campaign['selected_creator_id']) ? (int)$campaign['selected_creator_id'] : null;
        $holdRef = 'ESC-2026-' . str_pad((string)$campaignId, 6, '0', STR_PAD_LEFT) . '-' . rand(10, 99);
        $commPct = self::getCampaignCommissionPct($campaignId);

        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }

                $lockedCamp = Database::fetch("SELECT status FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!$lockedCamp || in_array($lockedCamp['status'], ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                $existingHold = Database::fetch(
                    "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1 FOR UPDATE",
                    [$campaignId]
                );
                if ($existingHold) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                Database::execute(
                    "UPDATE campaigns SET status = 'FUNDS_HELD', commission_pct = ?, refund_requested = 0, refund_reason = NULL WHERE id = ?",
                    [$commPct, $campaignId]
                );
                Database::execute(
                    "UPDATE users SET simulated_balance = GREATEST(0, simulated_balance - ?) WHERE id = ?",
                    [$amount, $brandId]
                );

                // Reserve full gross amount in simulated escrow (0.00 commission realized while funds are merely HELD)
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
                     VALUES (?, ?, ?, 'DEPOSIT_SIMULATED', ?, ?, 0.00, ?, 'HELD', ?, 'DEMO_SIMULATED', ?)",
                    [$campaignId, $brandId, $creatorId, $amount, $amount, $commPct, $holdRef, $notes ?: 'Brand simulated campaign balance reserved in escrow.']
                );
                $holdTxId = (int)Database::lastInsertId();
                $freshBrandBalHold = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
                WalletBankService::recordTransactionInTx([
                    'user_id' => $brandId,
                    'campaign_id' => $campaignId,
                    'related_escrow_tx_id' => $holdTxId > 0 ? $holdTxId : null,
                    'reference_code' => $holdRef,
                    'idempotency_key' => 'wt_hold_' . $holdRef,
                    'transaction_type' => 'ESCROW_HOLD',
                    'direction' => 'DEBIT',
                    'amount' => $amount,
                    'balance_after' => $freshBrandBalHold,
                    'payment_method' => 'DEMO_SIMULATED',
                    'status' => 'COMPLETED',
                    'notes' => "Escrow held for '{$campaign['title']}'",
                ]);

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                     VALUES ('escrow', ?, 'ESCROW_HELD', ?, ?, ?, ?)",
                    [$campaignId, $lockedCamp['status'], "Reserved " . formatINR($amount) . " gross in simulated escrow (Ref: {$holdRef})", $actorId, self::getClientIp()]
                );

                if ($pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }

                // Trigger automatic Stage 1 milestone release if applicable without waiting for Admin approval
                self::processAutomaticMilestoneReleases($campaignId, $actorId);

                self::addNotification([
                    'user_id' => $brandId,
                    'title' => 'Simulated Escrow Reserved',
                    'message' => formatINR($amount) . " for '{$campaign['title']}' is now reserved in simulated escrow (Ref: {$holdRef}).",
                    'type' => 'escrow',
                    'link' => 'brand.php?tab=escrow',
                ]);
                return true;
            } catch (Exception $e) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                error_log("[CreatorTrust] holdEscrow MySQL error: " . $e->getMessage());
                return false;
            }
        }
        return false;
    }

    /**
     * Only the owning Brand or an Administrator may release/refund escrow funds.
     * Creators have strictly read-only escrow visibility.
     */
    private static function isAuthorizedEscrowActor(int $actorId, int $brandId): bool {
        if ($actorId <= 0) {
            return false;
        }
        $actorRole = null;
        if (Database::isConnected()) {
            $u = Database::fetch("SELECT role FROM users WHERE id = ? LIMIT 1", [$actorId]);
            $actorRole = $u['role'] ?? null;
        } else {
            $users = self::getUsers();
            $actorRole = $users[$actorId]['role'] ?? null;
        }
        if ($actorRole === 'admin') {
            return true;
        }
        return $actorRole === 'brand' && $actorId === $brandId;
    }

    public static function releaseEscrow(int $campaignId, int $actorId): bool {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) return false;
        if (!self::isAuthorizedEscrowActor($actorId, (int)$campaign['brand_id'])) {
            error_log("[CreatorTrust] Blocked unauthorized releaseEscrow by actor #{$actorId} on campaign #{$campaignId}");
            return false;
        }

        $amount = (float)$campaign['budget'];
        if ($amount <= 0) return false;
        $creatorId = !empty($campaign['selected_creator_id']) ? (int)$campaign['selected_creator_id'] : null;
        $brandId = (int)$campaign['brand_id'];
        $relRef = 'REL-2026-' . str_pad((string)rand(100, 999999), 6, '0', STR_PAD_LEFT);

        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }

                // Prevent duplicate releases via row lock & settlement check
                $lockedCamp = Database::fetch("SELECT status, budget, retention_days, commission_pct, refund_requested FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!$lockedCamp || in_array($lockedCamp['status'], ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                if (!empty($lockedCamp['refund_requested'])) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $existingFullSettlement = Database::fetch("SELECT id FROM settlements WHERE campaign_id = ? AND settlement_scope = 'FULL' LIMIT 1", [$campaignId]);
                if ($existingFullSettlement) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $heldDepositRow = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1 FOR UPDATE", [$campaignId]);
                if (!$heldDepositRow) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $openDisp = Database::fetch("SELECT id FROM disputes WHERE campaign_id = ? AND status IN ('OPEN','UNDER_REVIEW') LIMIT 1", [$campaignId]);
                if ($openDisp) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                // Require explicit Brand approval, valid link, and all 3 retention checkpoints passed before final escrow settlement
                $delivRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
                if (!$delivRow) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $dLinkSt = strtoupper((string)($delivRow['link_status'] ?? 'PENDING'));
                $dSt = strtoupper((string)($delivRow['status'] ?? 'PENDING'));
                $dBrandRev = strtoupper((string)($delivRow['brand_review_status'] ?? 'PENDING'));
                if ($dBrandRev !== 'APPROVED' || in_array($dSt, ['FAILED', 'FLAGGED'], true) || in_array($dLinkSt, ['INVALID_LINK', 'INACCESSIBLE', 'FAILED'], true)) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $tracker = self::computeRetentionTracker($campaign, $delivRow, self::getVerificationLogs($campaignId));
                if (empty($tracker['all_three_passed']) || empty($tracker['retention_completed']) || !empty($tracker['has_violation'])) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                // Subtract any milestone payouts already released so final settlement never double-pays
                $msReleasedRow = Database::fetch(
                    "SELECT COALESCE(SUM(amount), 0) AS rel_sum FROM campaign_milestones WHERE campaign_id = ? AND status = 'RELEASED'",
                    [$campaignId]
                );
                $alreadyReleased = (float)($msReleasedRow['rel_sum'] ?? 0);
                $grossRemaining = max(0.0, round($amount - $alreadyReleased, 2));
                $feeAlreadyPaidUpfront = self::hasBrandPaidPlatformFeeUpfront($campaignId);
                $commPct = $feeAlreadyPaidUpfront
                    ? 0.0
                    : (isset($lockedCamp['commission_pct']) && (float)$lockedCamp['commission_pct'] >= 0
                        ? round((float)$lockedCamp['commission_pct'], 2)
                        : self::getDefaultPlatformCommissionPct());
                $commAmt = round($grossRemaining * ($commPct / 100.0), 2);
                $creatorNetPayout = round(max(0.0, $grossRemaining - $commAmt), 2);

                Database::execute("UPDATE campaigns SET status = 'SETTLED', refund_requested = 0 WHERE id = ?", [$campaignId]);
                Database::execute("UPDATE escrow_transactions SET status = 'RELEASED' WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);

                if ($grossRemaining > 0) {
                    $relNote = $feeAlreadyPaidUpfront
                        ? "Creator escrow payout " . formatINR($creatorNetPayout) . " (100% of agreed campaign escrow; Brand paid platform fee separately)."
                        : "Net creator payout " . formatINR($creatorNetPayout) . " (Gross " . formatINR($grossRemaining) . " minus {$commPct}% commission " . formatINR($commAmt) . ").";
                    Database::execute(
                        "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes) 
                         VALUES (?, ?, ?, 'RELEASE_SIMULATED', ?, ?, ?, ?, 'RELEASED', ?, 'DEMO_SIMULATED', ?)",
                        [
                            $campaignId,
                            $brandId,
                            $creatorId,
                            $creatorNetPayout,
                            $grossRemaining,
                            $commAmt,
                            $commPct,
                            $relRef,
                            $relNote,
                        ]
                    );
                    $escrowId = (int)Database::lastInsertId();

                    if (!$feeAlreadyPaidUpfront && $commAmt > 0) {
                        self::recordPlatformCommissionInTx(
                            $campaignId,
                            null,
                            $escrowId,
                            $grossRemaining,
                            $commPct,
                            $brandId,
                            $creatorId,
                            (string)($campaign['title'] ?? '')
                        );
                    }

                    if ($creatorId) {
                        Database::execute(
                            "INSERT INTO settlements (campaign_id, milestone_id, settlement_scope, escrow_id, creator_id, settled_amount, settled_by, notes) 
                             VALUES (?, NULL, 'FULL', ?, ?, ?, ?, ?)",
                            [$campaignId, $escrowId, $creatorId, $creatorNetPayout, $actorId, "Net payout " . formatINR($creatorNetPayout) . " settled ({$commPct}% platform commission deducted once)."]
                        );
                        Database::execute("UPDATE users SET simulated_balance = simulated_balance + ? WHERE id = ?", [$creatorNetPayout, $creatorId]);
                        $freshCrBal = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? 0), 2);
                        WalletBankService::recordTransactionInTx([
                            'user_id' => $creatorId,
                            'campaign_id' => $campaignId,
                            'related_escrow_tx_id' => $escrowId > 0 ? $escrowId : null,
                            'reference_code' => $relRef,
                            'idempotency_key' => 'wt_cr_' . $relRef,
                            'transaction_type' => 'CREATOR_PAYMENT',
                            'direction' => 'CREDIT',
                            'amount' => $creatorNetPayout,
                            'balance_after' => $freshCrBal,
                            'payment_method' => 'DEMO_SIMULATED',
                            'status' => 'COMPLETED',
                            'notes' => "Escrow payout released for '{$campaign['title']}'",
                        ]);
                        WalletBankService::recordTransactionInTx([
                            'user_id' => $brandId,
                            'campaign_id' => $campaignId,
                            'related_escrow_tx_id' => $escrowId > 0 ? $escrowId : null,
                            'reference_code' => 'BR-' . $relRef,
                            'idempotency_key' => 'wt_br_' . $relRef,
                            'transaction_type' => 'ESCROW_RELEASE',
                            'direction' => 'DEBIT',
                            'amount' => $creatorNetPayout,
                            'payment_method' => 'DEMO_SIMULATED',
                            'status' => 'COMPLETED',
                            'notes' => "Escrow released to creator for '{$campaign['title']}'",
                        ]);
                        self::insertNotificationSafe(
                            $creatorId,
                            'Second Payment Released — Ready for Withdrawal',
                            "Payout of " . formatINR($creatorNetPayout) . " net (Gross " . formatINR($grossRemaining) . " less {$commPct}% fee) for '{$campaign['title']}' has been released to your Available for Withdrawal balance. You can now withdraw your earnings.",
                            'settlement',
                            'escrow.php#crt-withdrawal-section'
                        );
                    }
                }

                Database::execute(
                    "UPDATE campaign_milestones SET status = 'RELEASED', released_by = COALESCE(released_by, ?), released_at = COALESCE(released_at, NOW()) WHERE campaign_id = ? AND status != 'RELEASED'",
                    [$actorId, $campaignId]
                );

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('settlement', ?, 'ESCROW_RELEASED', ?, ?, ?)",
                    [$campaignId, "Released net " . formatINR($creatorNetPayout) . " (Gross " . formatINR($grossRemaining) . ", Commission " . formatINR($commAmt) . ")" . ($creatorId ? " to Creator #{$creatorId}" : ""), $actorId, self::getClientIp()]
                );

                if ($pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Exception $e) {
                if ($pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] releaseEscrow MySQL error: " . $e->getMessage());
                return false;
            }
        }

        // Mirror in session state when running without MySQL
        if (!Database::isConnected()) {
            self::updateCampaignStatus($campaignId, 'SETTLED');
        }

        $txs = self::getState('escrow_transactions');
        foreach ($txs as &$t) {
            if ((int)$t['campaign_id'] === $campaignId && $t['status'] === 'HELD') {
                $t['status'] = 'RELEASED';
            }
        }
        self::saveState('escrow_transactions', $txs);

        if (!Database::isConnected()) {
            self::addEscrowTransaction([
                'campaign_id' => $campaignId,
                'campaign_title' => $campaign['title'],
                'brand_id' => $brandId,
                'brand_name' => $campaign['brand_name'],
                'creator_id' => $creatorId,
                'creator_name' => $campaign['creator_name'],
                'type' => 'RELEASE_SIMULATED',
                'transaction_type' => 'RELEASE_SIMULATED',
                'amount' => $amount,
                'status' => 'RELEASED',
                'reference_code' => $relRef,
                'notes' => 'Simulated escrow release upon verified retention compliance.',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $users = self::getState('users');
        if (isset($users[$creatorId])) {
            $users[$creatorId]['simulated_balance'] = (float)($users[$creatorId]['simulated_balance'] ?? 0) + $amount;
            self::saveState('users', $users);
        }

        self::addNotification([
            'user_id' => $creatorId,
            'title' => 'Simulated Escrow Payout Released',
            'message' => "Congratulations! Payout of " . formatINR($amount) . " for '{$campaign['title']}' has been released to your wallet.",
            'type' => 'settlement',
            'link' => 'escrow.php',
        ]);

        self::addAuditLog('settlement', $campaignId, 'ESCROW_RELEASED', "Released " . formatINR($amount) . " to Creator #{$creatorId}", $actorId);

        return true;
    }

    public static function refundEscrow(int $campaignId, int $actorId, string $reason = 'Campaign cancelled or deliverable missed'): bool {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) return false;
        if (!self::isAuthorizedEscrowActor($actorId, (int)$campaign['brand_id'])) {
            error_log("[CreatorTrust] Blocked unauthorized refundEscrow by actor #{$actorId} on campaign #{$campaignId}");
            return false;
        }

        $amount = (float)$campaign['budget'];
        if ($amount <= 0) return false;
        $brandId = (int)$campaign['brand_id'];
        $refCode = 'REF-2026-' . str_pad((string)rand(100, 999999), 6, '0', STR_PAD_LEFT);

        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }

                // Prevent duplicate refunds via row lock & refund check
                $lockedCamp = Database::fetch("SELECT status FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!$lockedCamp || in_array($lockedCamp['status'], ['CANCELLED', 'SETTLED'], true)) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $existingRefund = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND transaction_type = 'REFUND_SIMULATED' LIMIT 1", [$campaignId]);
                if ($existingRefund) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                Database::execute("UPDATE campaigns SET status = 'CANCELLED', refund_requested = 0, admin_notes = ? WHERE id = ?", ["Refunded: {$reason}", $campaignId]);
                Database::execute("UPDATE campaign_milestones SET status = 'CANCELLED' WHERE campaign_id = ? AND status != 'RELEASED'", [$campaignId]);
                $msRelRow = Database::fetch("SELECT COALESCE(SUM(amount), 0) AS rel_sum FROM campaign_milestones WHERE campaign_id = ? AND status = 'RELEASED'", [$campaignId]);
                $heldSumRow = Database::fetch("SELECT COALESCE(SUM(amount), 0) AS held_sum FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);
                $remFromBudget = max(0.0, round($amount - (float)($msRelRow['rel_sum'] ?? 0), 2));
                $heldCap = (float)($heldSumRow['held_sum'] ?? 0);
                $refundAmt = ($heldCap > 0) ? min($remFromBudget, $heldCap) : $remFromBudget;
                if ($refundAmt <= 0.0) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }
                $amount = $refundAmt;
                Database::execute("UPDATE escrow_transactions SET status = 'REFUNDED' WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);
                Database::execute(
                    "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes) 
                     VALUES (?, ?, NULL, 'REFUND_SIMULATED', ?, ?, 0.00, 0.00, 'REFUNDED', ?, 'DEMO_SIMULATED', ?)",
                    [$campaignId, $brandId, $amount, $amount, $refCode, "Simulated refund: {$reason}"]
                );
                Database::execute("UPDATE users SET simulated_balance = simulated_balance + ? WHERE id = ?", [$amount, $brandId]);
                $freshBrandBalRef = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
                WalletBankService::recordTransactionInTx([
                    'user_id' => $brandId,
                    'campaign_id' => $campaignId,
                    'reference_code' => $refCode,
                    'idempotency_key' => 'wt_ref_' . $refCode,
                    'transaction_type' => 'REFUND',
                    'direction' => 'CREDIT',
                    'amount' => $amount,
                    'balance_after' => $freshBrandBalRef,
                    'payment_method' => 'DEMO_SIMULATED',
                    'status' => 'COMPLETED',
                    'notes' => "Simulated escrow refund for '{$campaign['title']}'",
                ]);
                require_once __DIR__ . '/PaymentGatewayService.php';
                PaymentGatewayService::reverseCommissionAndGstInTx($campaignId, $amount, (float)($campaign['budget'] ?? $amount), $reason);
                self::insertNotificationSafe($brandId, 'Simulated Escrow Refunded', "Simulated escrow of " . formatINR($amount) . " for '{$campaign['title']}' was returned to your wallet.", 'escrow', 'escrow.php');
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('escrow', ?, 'ESCROW_REFUNDED', ?, ?, ?)",
                    [$campaignId, "Refunded " . formatINR($amount) . " to Brand #{$brandId}. Reason: {$reason}", $actorId, self::getClientIp()]
                );

                if ($pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Exception $e) {
                if ($pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] refundEscrow MySQL error: " . $e->getMessage());
                return false;
            }
        }

        if (!Database::isConnected()) {
            self::updateCampaignStatus($campaignId, 'CANCELLED');
        }

        $txs = self::getState('escrow_transactions');
        foreach ($txs as &$t) {
            if ((int)$t['campaign_id'] === $campaignId && $t['status'] === 'HELD') {
                $t['status'] = 'REFUNDED';
            }
        }
        self::saveState('escrow_transactions', $txs);

        if (!Database::isConnected()) {
            self::addEscrowTransaction([
                'campaign_id' => $campaignId,
                'campaign_title' => $campaign['title'],
                'brand_id' => $brandId,
                'brand_name' => $campaign['brand_name'],
                'creator_id' => null,
                'creator_name' => 'Refund to Brand',
                'type' => 'REFUND_SIMULATED',
                'transaction_type' => 'REFUND_SIMULATED',
                'amount' => $amount,
                'status' => 'REFUNDED',
                'reference_code' => $refCode,
                'notes' => "Simulated refund: {$reason}",
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $users = self::getState('users');
        if (isset($users[$brandId])) {
            $users[$brandId]['simulated_balance'] = (float)($users[$brandId]['simulated_balance'] ?? 0) + $amount;
            self::saveState('users', $users);
        }

        self::addNotification([
            'user_id' => $brandId,
            'title' => 'Simulated Escrow Refunded',
            'message' => "Simulated escrow of " . formatINR($amount) . " for '{$campaign['title']}' was returned to your wallet.",
            'type' => 'escrow',
            'link' => 'escrow.php',
        ]);

        self::addAuditLog('escrow', $campaignId, 'ESCROW_REFUNDED', "Refunded " . formatINR($amount) . " to Brand #{$brandId}. Reason: {$reason}", $actorId);

        return true;
    }

    public static function getEscrowMetrics(?int $userId = null, ?string $role = null): array {
        if (Database::isConnected()) {
            try {
                $where = "";
                $params = [];
                if ($userId !== null && $role === 'brand') {
                    $where = " WHERE brand_id = ?";
                    $params = [$userId];
                } elseif ($userId !== null && $role === 'creator') {
                    $where = " WHERE selected_creator_id = ?";
                    $params = [$userId];
                }

                $sql = "SELECT 
                            COALESCE(SUM(budget), 0) AS total_budget,
                            COALESCE(SUM(CASE WHEN status IN ('FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE') THEN budget ELSE 0 END), 0) AS currently_held,
                            COALESCE(SUM(CASE WHEN status = 'READY_FOR_RELEASE' THEN budget ELSE 0 END), 0) AS eligible_for_release,
                            COUNT(CASE WHEN status IN ('OFFERED', 'ACCEPTED', 'AWAITING_PAYMENT', 'FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE') THEN 1 END) AS active_campaigns,
                            COUNT(CASE WHEN status = 'SETTLED' THEN 1 END) AS completed_campaigns,
                            COUNT(CASE WHEN status = 'VERIFYING' THEN 1 END) AS pending_verifications
                        FROM campaigns" . $where;
                $stats = Database::fetch($sql, $params);
                $txCount = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions")['c'] ?? 0);

                if ($stats) {
                    $heldFinal = (float)$stats['currently_held'];
                    $releasedTotal = 0.0;
                    $earningsTotal = 0.0;
                    $refundedTotal = 0.0;
                    if ($userId === null && $role === null) {
                        $central = self::getCentralizedFinanceLedger();
                        $heldFinal = (float)$central['escrow_held'];
                        $releasedTotal = (float)$central['creator_payouts'];
                        $earningsTotal = (float)$central['platform_earnings'];
                        $refundedTotal = (float)$central['total_refunded'];
                    }
                    return [
                        'total_budget' => (float)$stats['total_budget'],
                        'currently_held' => $heldFinal,
                        'creator_payouts' => $releasedTotal,
                        'platform_earnings' => $earningsTotal,
                        'total_refunded' => $refundedTotal,
                        'eligible_for_release' => (float)$stats['eligible_for_release'],
                        'active_campaigns' => (int)$stats['active_campaigns'],
                        'completed_campaigns' => (int)$stats['completed_campaigns'],
                        'pending_verifications' => (int)$stats['pending_verifications'],
                        'transaction_count' => $txCount,
                    ];
                }
            } catch (Exception $e) {
                error_log("[CreatorTrust] getEscrowMetrics MySQL error: " . $e->getMessage());
            }
        }

        $campaigns = self::getState('campaigns');
        $txs = self::getState('escrow_transactions');

        $totalBudget = 0.00;
        $held = 0.00;
        $ready = 0.00;
        $active = 0;
        $completed = 0;
        $pendingVerif = 0;

        foreach ($campaigns as $c) {
            $b = (float)$c['budget'];
            $totalBudget += $b;
            if (in_array($c['status'], ['FUNDS_HELD', 'VERIFYING'])) {
                $held += $b;
                $active++;
            } elseif ($c['status'] === 'READY_FOR_RELEASE') {
                $held += $b;
                $ready += $b;
                $active++;
            } elseif ($c['status'] === 'OFFERED') {
                $active++;
            } elseif ($c['status'] === 'SETTLED') {
                $completed++;
            }

            if ($c['status'] === 'VERIFYING') {
                $pendingVerif++;
            }
        }

        return [
            'total_budget' => $totalBudget,
            'currently_held' => $held,
            'eligible_for_release' => $ready,
            'active_campaigns' => $active,
            'completed_campaigns' => $completed,
            'pending_verifications' => $pendingVerif,
            'transaction_count' => count($txs),
        ];
    }

    // =========================================================================
    // OFFERS & COLLABORATION MANAGEMENT (Applications & Invitations)
    // =========================================================================

    public static function getOffers(?int $userId = null, ?string $role = null, ?int $campaignId = null, ?string $offerType = null): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            co.id, co.campaign_id, co.creator_id, co.offer_type, co.offered_amount, co.message,
                            co.status, co.escrow_status AS offer_escrow_status, co.created_at, co.responded_at,
                            c.title, c.title AS campaign_title, c.description, c.requirements, c.guidelines,
                            c.banner_url, c.product_name, c.platform, c.category, c.budget,
                            c.deliverable_type, c.follower_range, c.min_followers,
                            c.retention_hours, c.retention_days, c.status AS campaign_status,
                            c.deadline, c.selected_creator_id,
                            (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_status,
                            (SELECT epo.status FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS latest_order_status,
                            b.id AS brand_id, b.name AS brand_name, b.email AS brand_email, b.handle AS brand_handle, b.avatar_url AS brand_avatar,
                            cr.id AS creator_user_id, cr.name AS creator_name, cr.email AS creator_email, cr.avatar_url AS creator_avatar,
                            cr.handle AS creator_handle, cr.platform AS creator_platform, cr.bio AS creator_bio
                        FROM campaign_offers co
                        LEFT JOIN campaigns c ON co.campaign_id = c.id
                        LEFT JOIN users b ON c.brand_id = b.id
                        LEFT JOIN users cr ON co.creator_id = cr.id";
                $where = [];
                $params = [];
                if ($userId !== null && $role === 'creator') {
                    $where[] = "co.creator_id = ?";
                    $params[] = $userId;
                } elseif ($userId !== null && $role === 'brand') {
                    $where[] = "c.brand_id = ?";
                    $params[] = $userId;
                }
                if ($campaignId !== null) {
                    $where[] = "co.campaign_id = ?";
                    $params[] = $campaignId;
                }
                if ($offerType !== null) {
                    $where[] = "co.offer_type = ?";
                    $params[] = $offerType;
                }
                if (!empty($where)) {
                    $sql .= " WHERE " . implode(" AND ", $where);
                }
                $sql .= " ORDER BY co.created_at DESC, co.id DESC";
                return Database::query($sql, $params);
            } catch (Exception $e) {
                error_log("[CreatorTrust] getOffers MySQL error: " . $e->getMessage());
            }
        }

        $offers = self::getState('offers');
        if ($userId !== null && $role === 'creator') {
            $offers = array_filter($offers, fn($o) => (int)$o['creator_id'] === $userId);
        } elseif ($userId !== null && $role === 'brand') {
            $campaigns = self::getState('campaigns');
            $brandCampIds = array_column(array_filter($campaigns, fn($c) => (int)$c['brand_id'] === $userId), 'id');
            $offers = array_filter($offers, fn($o) => in_array((int)$o['campaign_id'], $brandCampIds));
        }
        if ($campaignId !== null) {
            $offers = array_filter($offers, fn($o) => (int)$o['campaign_id'] === $campaignId);
        }
        if ($offerType !== null) {
            $offers = array_filter($offers, fn($o) => ($o['offer_type'] ?? 'INVITATION') === $offerType);
        }
        return array_values($offers);
    }

    public static function applyToCampaign(int $campaignId, int $creatorId, string $message, ?float $bidAmount = null): array {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) {
            return ['success' => false, 'error' => 'Campaign does not exist.'];
        }
        if (($campaign['status'] ?? '') !== 'APPROVED' || !empty($campaign['selected_creator_id'])) {
            return ['success' => false, 'error' => 'This campaign is not currently open for creator applications.'];
        }
        $creator = self::getUserById($creatorId);
        if (!$creator || strtolower((string)($creator['role'] ?? '')) !== 'creator' || ($creator['status'] ?? 'ACTIVE') === 'SUSPENDED') {
            return ['success' => false, 'error' => 'Only active creator accounts can apply to campaigns.'];
        }

        // Brand-controlled fixed budget: always enforce MySQL campaigns.budget
        $amount = (float)($campaign['budget'] ?? 0);
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Campaign budget is invalid or not configured by the brand.'];
        }
        if ($bidAmount !== null && abs((float)$bidAmount - $amount) > 0.01) {
            return ['success' => false, 'error' => 'Campaign budget is fixed by the brand and cannot be modified.'];
        }
        $cleanMsg = trim($message);
        if (empty($cleanMsg)) {
            return ['success' => false, 'error' => 'Please enter your content idea and campaign pitch before applying.'];
        }

        if (Database::isConnected()) {
            try {
                // Check duplicate application or offer
                $existing = Database::fetch(
                    "SELECT id, status FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1",
                    [$campaignId, $creatorId]
                );
                if ($existing) {
                    if ($existing['status'] === 'PENDING') {
                        return ['success' => false, 'error' => 'You already have a pending application or offer for this campaign.'];
                    } elseif ($existing['status'] === 'ACCEPTED') {
                        return ['success' => false, 'error' => 'You are already the assigned creator for this campaign.'];
                    } elseif ($existing['status'] === 'REJECTED') {
                        return ['success' => false, 'error' => 'Your previous application to this campaign was declined.'];
                    } else {
                        // Reuse expired/declined slot cleanly under uniq_campaign_creator
                        Database::execute(
                            "UPDATE campaign_offers SET offer_type = 'APPLICATION', offered_amount = ?, message = ?, status = 'PENDING', escrow_status = 'NOT_REQUIRED', responded_at = NULL, created_at = NOW() WHERE id = ?",
                            [$amount, $cleanMsg, (int)$existing['id']]
                        );
                        $newId = (int)$existing['id'];
                    }
                }
                if (empty($newId)) {
                    Database::execute(
                        "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at) 
                         VALUES (?, ?, 'APPLICATION', ?, ?, 'PENDING', NOW())",
                        [$campaignId, $creatorId, $amount, $cleanMsg]
                    );
                    $newId = (int)Database::lastInsertId();
                }

                // Notify Brand Sponsor (meaningful event only; no redundant self-notice to creator)
                $brandId = (int)$campaign['brand_id'];
                self::insertNotificationSafe(
                    $brandId,
                    'New Creator Application',
                    "{$creator['name']} ({$creator['handle']}) applied to '{$campaign['title']}' at fixed campaign budget " . formatINR($amount) . ".",
                    'offer',
                    "brand.php?tab=applications&campaign_id={$campaignId}",
                    $campaignId,
                    $newId
                );

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'APPLICATION_SUBMITTED', ?, ?, ?)",
                    [$newId, "Creator #{$creatorId} applied to Campaign #{$campaignId} for " . formatINR($amount), $creatorId, self::getClientIp()]
                );

                return ['success' => true, 'offer_id' => $newId];
            } catch (Exception $e) {
                error_log("[CreatorTrust] applyToCampaign MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => 'Database error submitting application: ' . $e->getMessage()];
            }
        }

        // Session fallback
        $offers = self::getState('offers');
        $newId = count($offers) ? (max(array_column($offers, 'id')) + 1) : 1;
        $offers[] = [
            'id' => $newId,
            'campaign_id' => $campaignId,
            'creator_id' => $creatorId,
            'offer_type' => 'APPLICATION',
            'offered_amount' => $amount,
            'message' => $cleanMsg,
            'status' => 'PENDING',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        self::saveState('offers', $offers);
        return ['success' => true, 'offer_id' => $newId];
    }

    /**
     * Load creator's prefill defaults from their profile and previous applications.
     */
    public static function getCreatorApplicationDefaults(int $creatorId): array {
        $creator = self::getUserById($creatorId) ?: [];
        $handle = ltrim(trim((string)($creator['handle'] ?? '')), '@');
        $plat = strtolower((string)($creator['platform'] ?? ''));
        $defaults = [
            'creator_name' => (string)($creator['name'] ?? ''),
            'creator_email' => (string)($creator['email'] ?? ''),
            'instagram_url' => ($plat === 'instagram' && $handle !== '') ? ('https://instagram.com/' . $handle) : '',
            'youtube_url' => ($plat === 'youtube' && $handle !== '') ? ('https://youtube.com/@' . $handle) : '',
            'portfolio_url' => '',
            'follower_count' => '',
            'engagement_rate' => '',
            'experience' => '',
        ];

        if (Database::isConnected()) {
            try {
                $prevRows = Database::query(
                    "SELECT message FROM campaign_offers WHERE creator_id = ? AND offer_type = 'APPLICATION' ORDER BY id DESC LIMIT 5",
                    [$creatorId]
                );
                foreach ($prevRows as $row) {
                    $parsed = crtParseApplicationDetails((string)($row['message'] ?? ''));
                    if (empty($parsed['is_structured'])) continue;
                    foreach (['instagram_url', 'youtube_url', 'portfolio_url', 'follower_count', 'engagement_rate', 'experience'] as $field) {
                        if ($defaults[$field] === '' && !empty($parsed[$field])) {
                            $defaults[$field] = $parsed[$field];
                        }
                    }
                }
            } catch (Exception $e) {
                error_log("[CreatorTrust] getCreatorApplicationDefaults error: " . $e->getMessage());
            }
        }
        return $defaults;
    }

    public static function inviteCreatorToCampaign(int $campaignId, int $creatorId, int $brandId, string $message, ?float $offeredAmount = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Please select a valid campaign before sending an invitation.'];
        }
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) {
            return ['success' => false, 'error' => 'Campaign does not exist.'];
        }
        if ((int)$campaign['brand_id'] !== $brandId) {
            return ['success' => false, 'error' => 'Unauthorized: You are not the owner of this campaign.'];
        }
        $campTitleUpper = strtoupper(trim((string)($campaign['title'] ?? '')));
        if (str_starts_with($campTitleUpper, 'TEMP_') || str_contains($campTitleUpper, 'PLACEHOLDER')) {
            return ['success' => false, 'error' => 'Temporary or placeholder campaigns cannot be used for creator invitations.'];
        }
        if (!empty($campaign['is_locked'])) {
            return ['success' => false, 'error' => 'This campaign is locked. Unlock it before inviting creators.'];
        }
        $deadlineStr = trim((string)($campaign['deadline'] ?? ''));
        if ($deadlineStr !== '' && $deadlineStr < date('Y-m-d')) {
            return ['success' => false, 'error' => 'This campaign has expired and cannot accept new invitations.'];
        }
        $campSt = strtoupper(trim((string)($campaign['status'] ?? '')));
        if (!empty($campaign['selected_creator_id']) || !in_array($campSt, ['APPROVED', 'PUBLISHED', 'ACTIVE', 'OFFERED'], true)) {
            return ['success' => false, 'error' => 'This campaign already has an accepted creator or is not open for new invitations.'];
        }
        if (Database::isConnected()) {
            $escrowRow = Database::fetch(
                "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND UPPER(status) IN ('HELD', 'RELEASED') LIMIT 1",
                [$campaignId]
            );
            $accRow = Database::fetch(
                "SELECT id FROM campaign_offers WHERE campaign_id = ? AND UPPER(status) = 'ACCEPTED' LIMIT 1",
                [$campaignId]
            );
            if ($escrowRow || $accRow) {
                return ['success' => false, 'error' => 'Historical or active funded collaborations cannot receive new invitations.'];
            }
        }
        $creator = self::getUserById($creatorId);
        if (!$creator || strtolower((string)($creator['role'] ?? '')) !== 'creator' || strtoupper((string)($creator['status'] ?? 'ACTIVE')) === 'SUSPENDED') {
            return ['success' => false, 'error' => 'Selected account is not an active creator profile.'];
        }

        // Fixed campaign budget controlled by the Brand
        $amount = (float)($campaign['budget'] ?? 0);
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Campaign budget must be configured before sending invitations.'];
        }
        if ($offeredAmount !== null && abs((float)$offeredAmount - $amount) > 0.01) {
            return ['success' => false, 'error' => 'Invitation amount must match the fixed brand campaign budget (' . formatINR($amount) . ').'];
        }
        $cleanMsg = trim($message);
        if (empty($cleanMsg)) {
            $cleanMsg = "We would love to partner with you on '{$campaign['title']}'. Review the campaign brief and respond from My Invitations.";
        }

        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            $startedTx = false;
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $startedTx = true;
                }
                // Check duplicate with row lock inside transaction
                $existing = Database::fetch(
                    "SELECT id, status FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1 FOR UPDATE",
                    [$campaignId, $creatorId]
                );
                if ($existing && in_array($existing['status'], ['PENDING', 'ACCEPTED'], true)) {
                    if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'An active invitation or application already exists for this creator on this campaign.'];
                }

                if ($existing) {
                    Database::execute(
                        "UPDATE campaign_offers SET offer_type = 'INVITATION', offered_amount = ?, message = ?, status = 'PENDING', escrow_status = 'NOT_REQUIRED', responded_at = NULL, created_at = NOW() WHERE id = ?",
                        [$amount, $cleanMsg, (int)$existing['id']]
                    );
                    $newId = (int)$existing['id'];
                } else {
                    Database::execute(
                        "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, escrow_status, created_at) 
                         VALUES (?, ?, 'INVITATION', ?, ?, 'PENDING', 'NOT_REQUIRED', NOW())",
                        [$campaignId, $creatorId, $amount, $cleanMsg]
                    );
                    $newId = (int)Database::lastInsertId();
                }

                // Move campaign from APPROVED/PUBLISHED/ACTIVE -> OFFERED without pre-assigning selected_creator_id until accepted
                Database::execute(
                    "UPDATE campaigns SET status = CASE WHEN UPPER(TRIM(status)) IN ('APPROVED','PUBLISHED','ACTIVE') THEN 'OFFERED' ELSE status END WHERE id = ?",
                    [$campaignId]
                );

                // Notify exact Creator & Admin with structured campaign/invitation references
                $brand = self::getUserById($brandId);
                $brandName = $brand ? $brand['name'] : 'Brand Sponsor';
                $creatorName = trim((string)($creator['name'] ?? 'Creator'));
                self::insertNotificationSafe(
                    $creatorId,
                    'New Campaign Invitation',
                    "{$brandName} invited you to collaborate on '{$campaign['title']}' with a fixed budget of " . formatINR($amount) . ".",
                    'offer',
                    "campaigns/offers.php?tab=invitations",
                    $campaignId,
                    $newId
                );
                self::notifyAdmins(
                    'New Brand Invitation Sent',
                    "{$brandName} invited {$creatorName} to '{$campaign['title']}' (" . formatINR($amount) . ").",
                    'offer',
                    'admin.php?tab=offers&offer_type=INVITATION',
                    $campaignId,
                    $newId
                );

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'INVITATION_SENT', ?, ?, ?)",
                    [$newId, "Brand #{$brandId} ({$brandName}) invited Creator #{$creatorId} ({$creatorName}) to Campaign #{$campaignId}", $brandId, self::getClientIp()]
                );

                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['success' => true, 'offer_id' => $newId];
            } catch (Exception $e) {
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] inviteCreatorToCampaign MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => 'Database error sending invitation: ' . $e->getMessage()];
            }
        }

        return ['success' => true, 'offer_id' => time()];
    }

    public static function acceptApplication(int $offerId, int $brandId): array {
        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            $startedTx = false;
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $startedTx = true;
                }
                $offer = Database::fetch(
                    "SELECT co.*, c.brand_id, c.budget, c.is_locked, c.selected_creator_id, c.status AS camp_status, c.title AS campaign_title, b.name AS brand_name, cr.name AS creator_name 
                     FROM campaign_offers co 
                     JOIN campaigns c ON co.campaign_id = c.id 
                     JOIN users b ON c.brand_id = b.id 
                     JOIN users cr ON co.creator_id = cr.id 
                     WHERE co.id = ? LIMIT 1 FOR UPDATE",
                    [$offerId]
                );
                if (!$offer) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Application offer not found.'];
                }
                if ((int)$offer['brand_id'] !== $brandId) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Unauthorized: Only the campaign brand owner can accept applications.'];
                }
                if (!empty($offer['is_locked'])) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'This campaign is locked. Unlock it before accepting applications.'];
                }
                if (strtoupper((string)($offer['status'] ?? '')) !== 'PENDING') {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'This application has already been processed.'];
                }

                $campaignId = (int)$offer['campaign_id'];
                $creatorId = (int)$offer['creator_id'];
                $lockedCamp = Database::fetch("SELECT id, selected_creator_id, status FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!empty($lockedCamp['selected_creator_id']) && (int)$lockedCamp['selected_creator_id'] !== $creatorId) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Another creator is already assigned to this campaign.'];
                }

                // 1. Mark this offer as ACCEPTED & sync escrow status
                $existingHold = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status IN ('HELD','RELEASED') LIMIT 1 FOR UPDATE", [$campaignId]);
                $initEscrowStatus = $existingHold ? 'FUNDED' : 'AWAITING_DEPOSIT';
                Database::execute("UPDATE campaign_offers SET status = 'ACCEPTED', escrow_status = ?, responded_at = NOW() WHERE id = ?", [$initEscrowStatus, $offerId]);

                // 2. Reject other pending applications/invitations for this campaign
                Database::execute("UPDATE campaign_offers SET status = 'REJECTED', escrow_status = 'NOT_REQUIRED', responded_at = NOW() WHERE campaign_id = ? AND id != ? AND status = 'PENDING'", [$campaignId, $offerId]);

                // 3. Move collaboration to AWAITING_PAYMENT unless an active HELD escrow deposit already exists
                $nextStatus = $existingHold ? 'FUNDS_HELD' : 'AWAITING_PAYMENT';
                Database::execute("UPDATE campaigns SET status = ?, selected_creator_id = ? WHERE id = ?", [$nextStatus, $creatorId, $campaignId]);

                if ($existingHold) {
                    Database::execute("UPDATE escrow_transactions SET creator_id = ? WHERE campaign_id = ? AND status = 'HELD'", [$creatorId, $campaignId]);
                }
                self::syncCampaignMilestoneStatuses($campaignId);

                // 5. Notify Creator, Brand & Admin (deduplicated, event-accurate with linked IDs)
                self::insertNotificationSafe(
                    $creatorId,
                    $existingHold ? 'Application Accepted!' : 'Application Accepted – Awaiting Brand Escrow Deposit',
                    $existingHold
                        ? "Congratulations! {$offer['brand_name']} accepted your application for '{$offer['campaign_title']}'. Escrow is funded and active."
                        : "Congratulations! {$offer['brand_name']} accepted your application for '{$offer['campaign_title']}'. Status: Awaiting Brand Escrow Deposit (" . formatINR((float)$offer['budget']) . ").",
                    'offer',
                    "campaigns/view.php?id={$campaignId}",
                    $campaignId,
                    $offerId
                );

                self::insertNotificationSafe(
                    $brandId,
                    $existingHold ? 'Collaboration Confirmed' : 'Collaboration Awaiting Payment',
                    $existingHold
                        ? "You accepted {$offer['creator_name']} for '{$offer['campaign_title']}'. Escrow is active."
                        : "You accepted {$offer['creator_name']} for '{$offer['campaign_title']}'. Click Fund Escrow to deposit " . formatINR((float)$offer['budget']) . " and activate collaboration.",
                    'escrow',
                    $existingHold ? "campaigns/view.php?id={$campaignId}" : "brand.php?tab=collaborations&campaign_id={$campaignId}",
                    $campaignId,
                    $offerId
                );

                self::notifyAdmins(
                    'Brand Approved Creator Application',
                    "{$offer['brand_name']} approved {$offer['creator_name']} for '{$offer['campaign_title']}' ({$nextStatus}).",
                    'offer',
                    'admin.php?tab=offers&offer_type=APPLICATION',
                    $campaignId,
                    $offerId
                );

                // 7. Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'APPLICATION_ACCEPTED', ?, ?, ?)",
                    [$offerId, "Campaign #{$campaignId} assigned to Creator #{$creatorId} ({$nextStatus})", $brandId, self::getClientIp()]
                );

                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['success' => true];
            } catch (Exception $e) {
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] acceptApplication MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }
        return ['success' => true];
    }

    public static function rejectApplication(int $offerId, int $brandId): array {
        if (Database::isConnected()) {
            try {
                $offer = Database::fetch(
                    "SELECT co.*, c.brand_id, c.is_locked, c.title AS campaign_title, b.name AS brand_name 
                     FROM campaign_offers co 
                     JOIN campaigns c ON co.campaign_id = c.id 
                     JOIN users b ON c.brand_id = b.id 
                     WHERE co.id = ? LIMIT 1",
                    [$offerId]
                );
                if (!$offer) return ['success' => false, 'error' => 'Application not found.'];
                if ((int)$offer['brand_id'] !== $brandId) return ['success' => false, 'error' => 'Unauthorized.'];
                if (!empty($offer['is_locked'])) return ['success' => false, 'error' => 'This campaign is locked. Unlock it before changing application status.'];

                Database::execute("UPDATE campaign_offers SET status = 'REJECTED', responded_at = NOW() WHERE id = ?", [$offerId]);

                // Notify creator & admin (deduplicated)
                self::insertNotificationSafe(
                    (int)$offer['creator_id'],
                    'Application Update',
                    "Your application for '{$offer['campaign_title']}' was not accepted by {$offer['brand_name']}.",
                    'offer',
                    'campaigns/offers.php?tab=applications',
                    (int)$offer['campaign_id'],
                    $offerId
                );
                self::notifyAdmins(
                    'Brand Rejected Creator Application',
                    "{$offer['brand_name']} rejected application #{$offerId} for '{$offer['campaign_title']}'.",
                    'offer',
                    'admin.php?tab=offers&offer_type=APPLICATION',
                    (int)$offer['campaign_id'],
                    $offerId
                );

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'APPLICATION_REJECTED', ?, ?, ?)",
                    [$offerId, "Rejected by Brand #{$brandId}", $brandId, self::getClientIp()]
                );

                return ['success' => true];
            } catch (Exception $e) {
                error_log("[CreatorTrust] rejectApplication MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }
        return ['success' => true];
    }

    public static function addOffer(array $offer): void {
        if (Database::isConnected()) {
            try {
                $offerType = $offer['offer_type'] ?? 'INVITATION';
                Database::execute(
                    "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, created_at) 
                     VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [
                        $offer['campaign_id'] ?? 1,
                        $offer['creator_id'] ?? 4,
                        $offerType,
                        $offer['offered_amount'] ?? 0.00,
                        $offer['message'] ?? '',
                        $offer['status'] ?? 'PENDING',
                        $offer['created_at'] ?? date('Y-m-d H:i:s')
                    ]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] addOffer MySQL error: " . $e->getMessage());
            }
        }

        $offers = self::getState('offers');
        $newId = count($offers) ? (max(array_column($offers, 'id')) + 1) : 1;
        $offer['id'] = $newId;
        array_unshift($offers, $offer);
        self::saveState('offers', $offers);
    }

    public static function acceptOffer(int $offerId, int $creatorId): bool {
        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            $startedTx = false;
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $startedTx = true;
                }
                $offer = Database::fetch(
                    "SELECT co.id, co.campaign_id, co.creator_id, co.offer_type, co.status,
                            c.title, c.budget, c.brand_id, c.is_locked, c.selected_creator_id, b.name AS brand_name, cr.name AS creator_name 
                     FROM campaign_offers co 
                     JOIN campaigns c ON co.campaign_id = c.id 
                     JOIN users b ON c.brand_id = b.id 
                     JOIN users cr ON co.creator_id = cr.id 
                     WHERE co.id = ? FOR UPDATE",
                    [$offerId]
                );
                if (
                    !$offer ||
                    (int)$offer['creator_id'] !== $creatorId ||
                    strtoupper((string)$offer['offer_type']) !== 'INVITATION' ||
                    strtoupper((string)$offer['status']) !== 'PENDING' ||
                    !empty($offer['is_locked'])
                ) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                $campaignId = (int)$offer['campaign_id'];
                $brandId = (int)$offer['brand_id'];
                $lockedCamp = Database::fetch("SELECT id, selected_creator_id, status FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                if (!empty($lockedCamp['selected_creator_id']) && (int)$lockedCamp['selected_creator_id'] !== $creatorId) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                $existingHold = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status IN ('HELD','RELEASED') LIMIT 1 FOR UPDATE", [$campaignId]);
                $offerEscSt = $existingHold ? 'FUNDED' : 'AWAITING_DEPOSIT';

                $updated = Database::execute(
                    "UPDATE campaign_offers SET status = 'ACCEPTED', escrow_status = ?, responded_at = NOW() WHERE id = ? AND creator_id = ? AND status = 'PENDING'",
                    [$offerEscSt, $offerId, $creatorId]
                );
                if (!$updated) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                // Close any other competing pending invitations on this single-creator collaboration cleanly
                Database::execute(
                    "UPDATE campaign_offers SET status = 'EXPIRED', escrow_status = 'NOT_REQUIRED', responded_at = NOW() WHERE campaign_id = ? AND id != ? AND status = 'PENDING'",
                    [$campaignId, $offerId]
                );

                $nextCampStatus = $existingHold ? 'FUNDS_HELD' : 'AWAITING_PAYMENT';
                Database::execute("UPDATE campaigns SET status = ?, selected_creator_id = ? WHERE id = ?", [$nextCampStatus, $creatorId, $campaignId]);
                if ($existingHold) {
                    Database::execute("UPDATE escrow_transactions SET creator_id = ? WHERE campaign_id = ? AND status = 'HELD'", [$creatorId, $campaignId]);
                }
                self::syncCampaignMilestoneStatuses($campaignId);

                // Notify Brand, Creator & Admin (deduplicated with structured campaign/invitation refs)
                self::insertNotificationSafe(
                    $brandId,
                    $existingHold ? 'Invitation Accepted!' : '🎉 Invitation Accepted — Fund Escrow',
                    $existingHold
                        ? "{$offer['creator_name']} accepted your invitation for '{$offer['title']}'. Escrow is funded and collaboration is active."
                        : "🎉 {$offer['creator_name']} accepted your invitation for '{$offer['title']}'. Fund the campaign escrow (" . formatINR((float)$offer['budget']) . ") to begin the collaboration.",
                    $existingHold ? 'offer' : 'escrow',
                    $existingHold ? "campaigns/view.php?id={$campaignId}" : "brand.php?tab=collaborations&campaign_id={$campaignId}",
                    $campaignId,
                    $offerId
                );

                self::insertNotificationSafe(
                    $creatorId,
                    $existingHold ? 'Collaboration Confirmed' : 'Invitation Accepted – Awaiting Brand Escrow Deposit',
                    $existingHold
                        ? "You accepted the invitation for '{$offer['title']}'. Deliverable submission is active."
                        : "Invitation Accepted – Awaiting Brand Escrow Deposit for '{$offer['title']}' (" . formatINR((float)$offer['budget']) . "). Deliverable uploads remain locked until the brand funds escrow.",
                    'offer',
                    "campaigns/view.php?id={$campaignId}",
                    $campaignId,
                    $offerId
                );

                self::notifyAdmins(
                    'Creator Accepted Brand Invitation',
                    "{$offer['creator_name']} accepted {$offer['brand_name']}'s invitation for '{$offer['title']}' ({$nextCampStatus}).",
                    'offer',
                    'admin.php?tab=offers&offer_type=INVITATION',
                    $campaignId,
                    $offerId
                );

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'OFFER_ACCEPTED', ?, ?, ?)",
                    [$offerId, "Campaign #{$campaignId} moved to {$nextCampStatus} by Creator #{$creatorId}", $creatorId, self::getClientIp()]
                );
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return true;
            } catch (Exception $e) {
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] acceptOffer MySQL error: " . $e->getMessage());
                return false;
            }
        }

        $offers = self::getState('offers');
        $campaignId = null;

        foreach ($offers as &$o) {
            if (
                (int)$o['id'] === $offerId &&
                (int)($o['creator_id'] ?? 0) === $creatorId &&
                strtoupper((string)($o['offer_type'] ?? '')) === 'INVITATION' &&
                strtoupper((string)($o['status'] ?? '')) === 'PENDING'
            ) {
                $o['status'] = 'ACCEPTED';
                $campaignId = (int)$o['campaign_id'];
                break;
            }
        }
        self::saveState('offers', $offers);

        if ($campaignId) {
            $campaigns = self::getState('campaigns');
            foreach ($campaigns as &$c) {
                if ((int)$c['id'] === $campaignId) {
                    $c['status'] = 'FUNDS_HELD';
                    $c['selected_creator_id'] = $creatorId;
                    $users = self::getUsers();
                    if (isset($users[$creatorId])) {
                        $c['creator_name'] = $users[$creatorId]['name'];
                        $c['creator_avatar'] = $users[$creatorId]['avatar_url'] ?? '';
                    }
                    break;
                }
            }
            self::saveState('campaigns', $campaigns);
            self::addAuditLog('offer', $offerId, 'OFFER_ACCEPTED', "Campaign #{$campaignId} moved to FUNDS_HELD", $creatorId);
            return true;
        }
        return false;
    }

    public static function declineOffer(int $offerId, int $creatorId): bool {
        if (Database::isConnected()) {
            $pdo = Database::getConnection();
            $startedTx = false;
            try {
                if ($pdo && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $startedTx = true;
                }
                $offer = Database::fetch(
                    "SELECT co.id, co.campaign_id, co.creator_id, co.offer_type, co.status,
                            c.title, c.brand_id, b.name AS brand_name, cr.name AS creator_name 
                     FROM campaign_offers co 
                     JOIN campaigns c ON co.campaign_id = c.id 
                     JOIN users b ON c.brand_id = b.id 
                     JOIN users cr ON co.creator_id = cr.id 
                     WHERE co.id = ? FOR UPDATE",
                    [$offerId]
                );
                if (
                    !$offer ||
                    (int)$offer['creator_id'] !== $creatorId ||
                    strtoupper((string)$offer['offer_type']) !== 'INVITATION' ||
                    strtoupper((string)$offer['status']) !== 'PENDING'
                ) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                $updated = Database::execute(
                    "UPDATE campaign_offers SET status = 'REJECTED', responded_at = NOW() WHERE id = ? AND creator_id = ? AND status = 'PENDING'",
                    [$offerId, $creatorId]
                );
                if (!$updated) {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return false;
                }

                $campaignId = (int)$offer['campaign_id'];
                $brandId = (int)$offer['brand_id'];
                $otherPending = Database::fetch(
                    "SELECT id FROM campaign_offers WHERE campaign_id = ? AND offer_type = 'INVITATION' AND status = 'PENDING' LIMIT 1",
                    [$campaignId]
                );
                $fallbackStatus = $otherPending ? 'OFFERED' : 'APPROVED';
                Database::execute(
                    "UPDATE campaigns SET status = CASE WHEN status IN ('OFFERED', 'APPROVED') THEN ? ELSE status END, selected_creator_id = CASE WHEN selected_creator_id = ? THEN NULL ELSE selected_creator_id END WHERE id = ?",
                    [$fallbackStatus, $creatorId, $campaignId]
                );

                // Notify Brand & Admin
                self::insertNotificationSafe(
                    $brandId,
                    'Invitation Rejected',
                    "{$offer['creator_name']} rejected the invitation for '{$offer['title']}'. Campaign remains open for creator collaboration.",
                    'offer',
                    "brand.php?tab=invitations&subtab=sent",
                    $campaignId,
                    $offerId
                );
                self::notifyAdmins(
                    'Creator Rejected Brand Invitation',
                    "{$offer['creator_name']} rejected {$offer['brand_name']}'s invitation for '{$offer['title']}'.",
                    'offer',
                    'admin.php?tab=offers&offer_type=INVITATION',
                    $campaignId,
                    $offerId
                );

                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('offer', ?, 'OFFER_REJECTED', ?, ?, ?)",
                    [$offerId, "Campaign #{$campaignId} invitation rejected by Creator #{$creatorId}", $creatorId, self::getClientIp()]
                );
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return true;
            } catch (Exception $e) {
                if ($startedTx && $pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CreatorTrust] declineOffer MySQL error: " . $e->getMessage());
                return false;
            }
        }

        $offers = self::getState('offers');
        $campaignId = null;
        foreach ($offers as &$o) {
            if (
                (int)$o['id'] === $offerId &&
                (int)($o['creator_id'] ?? 0) === $creatorId &&
                strtoupper((string)($o['offer_type'] ?? '')) === 'INVITATION' &&
                strtoupper((string)($o['status'] ?? '')) === 'PENDING'
            ) {
                $o['status'] = 'REJECTED';
                $campaignId = (int)$o['campaign_id'];
                break;
            }
        }
        self::saveState('offers', $offers);
        if ($campaignId) {
            self::updateCampaignStatus($campaignId, 'APPROVED');
            self::addAuditLog('offer', $offerId, 'OFFER_DECLINED', "Campaign #{$campaignId} reverted to APPROVED", $creatorId);
            return true;
        }
        return false;
    }

    // =========================================================================
    // DISPUTES MANAGEMENT (Platform Mediation)
    // =========================================================================

    public static function getDisputes(?int $campaignId = null): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT 
                            d.id, d.campaign_id, d.raised_by, d.against_user_id, d.deliverable_id, d.reason,
                            d.details, d.status, d.resolution_notes, d.resolved_by, d.resolved_at, d.created_at,
                            c.title AS campaign_title, c.budget, c.status AS campaign_status, c.platform,
                            ub.id AS brand_id, ub.name AS brand_name, ub.avatar_url AS brand_avatar,
                            uc.id AS creator_id, uc.name AS creator_name, uc.avatar_url AS creator_avatar,
                            ur.name AS raised_by_name, ur.role AS raised_by_role,
                            ua.name AS against_user_name, ua.role AS against_user_role,
                            adm.name AS resolved_by_name,
                            MAX(del.content_url) AS content_url, 
                            MAX(del.status) AS deliverable_status,
                            MAX(et.reference_code) AS escrow_reference, 
                            MAX(et.status) AS escrow_status
                        FROM disputes d
                        LEFT JOIN campaigns c ON d.campaign_id = c.id
                        LEFT JOIN users ub ON c.brand_id = ub.id
                        LEFT JOIN users uc ON c.selected_creator_id = uc.id
                        LEFT JOIN users ur ON d.raised_by = ur.id
                        LEFT JOIN users ua ON d.against_user_id = ua.id
                        LEFT JOIN users adm ON d.resolved_by = adm.id
                        LEFT JOIN deliverables del ON (d.deliverable_id = del.id OR (d.deliverable_id IS NULL AND del.campaign_id = d.campaign_id))
                        LEFT JOIN escrow_transactions et ON et.campaign_id = d.campaign_id AND et.status IN ('HELD', 'RELEASED', 'REFUNDED')";
                $params = [];
                if ($campaignId !== null) {
                    $sql .= " WHERE d.campaign_id = ?";
                    $params[] = $campaignId;
                }
                $sql .= " GROUP BY d.id ORDER BY d.id DESC";
                return Database::query($sql, $params);
            } catch (Exception $e) {
                error_log("[CreatorTrust] getDisputes MySQL error: " . $e->getMessage());
            }
        }
        $disputes = self::getState('disputes');
        if ($campaignId !== null) {
            $disputes = array_filter($disputes, fn($d) => (int)($d['campaign_id'] ?? 0) === $campaignId);
        }
        return array_values($disputes);
    }

    public static function raiseDispute(int $campaignId, int $raisedByUserId, string $reason, string $details): array {
        $campaign = self::getCampaignById($campaignId);
        if (!$campaign) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }

        $brandId = (int)$campaign['brand_id'];
        $creatorId = (int)($campaign['selected_creator_id'] ?? 0);
        $raiser = self::getUserById($raisedByUserId);
        $raiserName = $raiser ? $raiser['name'] : "User #{$raisedByUserId}";

        if ($raisedByUserId === $brandId) {
            $againstUserId = $creatorId;
        } elseif ($raisedByUserId === $creatorId) {
            $againstUserId = $brandId;
        } else {
            $againstUserId = $creatorId ?: $brandId;
        }

        if (Database::isConnected()) {
            try {
                // Find deliverable if any
                $delRow = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
                $deliverableId = $delRow ? (int)$delRow['id'] : null;

                Database::execute(
                    "INSERT INTO disputes (campaign_id, raised_by, against_user_id, deliverable_id, reason, details, status, created_at) 
                     VALUES (?, ?, ?, ?, ?, ?, 'OPEN', NOW())",
                    [$campaignId, $raisedByUserId, $againstUserId, $deliverableId, trim($reason), trim($details)]
                );
                $disputeId = (int)Database::lastInsertId();

                // Move campaign to REVIEW_REQUIRED
                Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$campaignId]);

                // Notify Admins
                $admins = Database::query("SELECT id FROM users WHERE role = 'admin'");
                foreach ($admins as $adm) {
                    self::insertNotificationSafe(
                        (int)$adm['id'],
                        'New Dispute Opened',
                        "Dispute #{$disputeId} opened on '{$campaign['title']}' by {$raiserName}. Reason: {$reason}",
                        'dispute',
                        'admin.php?tab=disputes'
                    );
                }

                // Notify other party
                if ($againstUserId) {
                    self::insertNotificationSafe(
                        $againstUserId,
                        'Dispute Raised on Campaign',
                        "A dispute was opened on '{$campaign['title']}' by {$raiserName}. CreatorTrust Compliance is reviewing the case.",
                        'dispute',
                        "campaigns/view.php?id={$campaignId}"
                    );
                }

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('dispute', ?, 'DISPUTE_RAISED', ?, ?, ?)",
                    [$disputeId, "Reason: {$reason} | Campaign #{$campaignId}", $raisedByUserId, self::getClientIp()]
                );

                return ['success' => true, 'dispute_id' => $disputeId];
            } catch (Exception $e) {
                error_log("[CreatorTrust] raiseDispute MySQL error: " . $e->getMessage());
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }

        $disputes = self::getState('disputes');
        $newId = count($disputes) ? (max(array_column($disputes, 'id')) + 1) : 1;
        $disputes[] = [
            'id' => $newId,
            'campaign_id' => $campaignId,
            'raised_by' => $raisedByUserId,
            'against_user_id' => $againstUserId,
            'reason' => $reason,
            'details' => $details,
            'status' => 'OPEN',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        self::saveState('disputes', $disputes);
        self::updateCampaignStatus($campaignId, 'REVIEW_REQUIRED');
        return ['success' => true, 'dispute_id' => $newId];
    }

    public static function resolveDispute(int $disputeId, string $resolution, string $notes, int $adminId): bool {
        if (Database::isConnected()) {
            try {
                $disp = Database::fetch(
                    "SELECT d.*, c.title AS campaign_title, c.brand_id, c.selected_creator_id, c.budget 
                     FROM disputes d 
                     LEFT JOIN campaigns c ON d.campaign_id = c.id 
                     WHERE d.id = ? LIMIT 1",
                    [$disputeId]
                );
                if (!$disp) return false;

                $campaignId = (int)$disp['campaign_id'];
                $cleanNotes = trim($notes);

                // Update dispute record
                Database::execute(
                    "UPDATE disputes SET status = ?, resolution_notes = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ?",
                    [$resolution, $cleanNotes, $adminId, $disputeId]
                );

                // Execute escrow & campaign settlement according to ruling
                if ($resolution === 'RESOLVED_CREATOR') {
                    self::releaseEscrow($campaignId, $adminId);
                } elseif ($resolution === 'RESOLVED_BRAND') {
                    self::refundEscrow($campaignId, $adminId, "Dispute #{$disputeId} resolved in Brand favor: {$cleanNotes}");
                } elseif ($resolution === 'DISMISSED') {
                    // Check if deliverable exists
                    $del = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ?", [$campaignId]);
                    $restoredStatus = $del ? 'VERIFYING' : 'FUNDS_HELD';
                    Database::execute("UPDATE campaigns SET status = ? WHERE id = ?", [$restoredStatus, $campaignId]);
                }

                // Notify both parties
                if (!empty($disp['brand_id'])) {
                    self::insertNotificationSafe(
                        (int)$disp['brand_id'],
                        'Dispute Resolution Notice',
                        "Dispute on '{$disp['campaign_title']}' resolved as {$resolution}. Admin note: {$cleanNotes}",
                        'dispute',
                        "campaigns/view.php?id={$campaignId}"
                    );
                }
                if (!empty($disp['selected_creator_id'])) {
                    self::insertNotificationSafe(
                        (int)$disp['selected_creator_id'],
                        'Dispute Resolution Notice',
                        "Dispute on '{$disp['campaign_title']}' resolved as {$resolution}. Admin note: {$cleanNotes}",
                        'dispute',
                        "campaigns/view.php?id={$campaignId}"
                    );
                }

                // Audit log
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address) 
                     VALUES ('dispute', ?, 'DISPUTE_RESOLVED', ?, ?, ?)",
                    [$disputeId, "Resolution: {$resolution} | Admin: #{$adminId} | Note: {$cleanNotes}", $adminId, self::getClientIp()]
                );

                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] resolveDispute MySQL error: " . $e->getMessage());
            }
        }

        $disputes = self::getState('disputes');
        foreach ($disputes as &$d) {
            if ((int)$d['id'] === $disputeId) {
                $d['status'] = $resolution;
                $d['resolution_notes'] = $notes;
                $d['resolved_at'] = date('Y-m-d H:i:s');
                self::saveState('disputes', $disputes);
                self::addAuditLog('dispute', $disputeId, 'DISPUTE_RESOLVED', "Status: {$resolution} | {$notes}", $adminId);
                return true;
            }
        }
        return false;
    }

    // =========================================================================
    // NOTIFICATIONS & AUDIT LOGS
    // =========================================================================

    public static function getNotifications(?int $userId = null): array {
        if (Database::isConnected()) {
            try {
                $cols = "id, id AS notification_id, user_id, user_id AS recipient_user_id, type, type AS notification_type, title, message, link, related_campaign_id, related_invitation_id, is_read, created_at";
                if ($userId !== null) {
                    $rows = Database::query("SELECT {$cols} FROM notifications WHERE user_id = ? ORDER BY id DESC", [$userId]);
                } else {
                    $rows = Database::query("SELECT {$cols} FROM notifications ORDER BY id DESC");
                }
                return $rows;
            } catch (Exception $e) {
                error_log("[CreatorTrust] getNotifications MySQL error: " . $e->getMessage());
            }
        }

        $notifications = self::getState('notifications');
        if ($userId !== null) {
            $notifications = array_filter($notifications, fn($n) => (int)$n['user_id'] === $userId);
        }
        return array_values($notifications);
    }

    /**
     * Authoritative unread notification count for a specific user directly from MySQL.
     */
    public static function getUnreadNotificationCount(int $userId): int {
        if ($userId <= 0) {
            return 0;
        }
        if (Database::isConnected()) {
            try {
                $row = Database::fetch("SELECT COUNT(*) AS cnt FROM notifications WHERE user_id = ? AND is_read = 0", [$userId]);
                return (int)($row['cnt'] ?? 0);
            } catch (Exception $e) {
                error_log("[CreatorTrust] getUnreadNotificationCount MySQL error: " . $e->getMessage());
            }
        }
        $notifications = self::getState('notifications');
        return count(array_filter($notifications, fn($n) => (int)($n['user_id'] ?? 0) === $userId && empty($n['is_read'])));
    }

    /**
     * Deduplicated MySQL notification insert helper safe inside active PDO transactions.
     * Prevents unread spam and suppresses identical repeats inside a 10-minute window.
     */
    public static function insertNotificationSafe(
        int $userId,
        string $title,
        string $message,
        string $type = 'system',
        ?string $link = null,
        ?int $relatedCampaignId = null,
        ?int $relatedInvitationId = null,
        ?string $eventKey = null
    ): void {
        if (!Database::isConnected() || $userId <= 0) {
            return;
        }
        if ($relatedCampaignId === null && $link !== null) {
            if (preg_match('/(?:campaign_id|view\.php\?(?:[^#]*&)?id|contracts\.php\?(?:[^#]*&)?id)=(\d+)/i', $link, $cm)) {
                $relatedCampaignId = (int)$cm[1];
            }
        }
        $relCampParam = ($relatedCampaignId !== null && $relatedCampaignId > 0) ? $relatedCampaignId : null;
        $relInvParam = ($relatedInvitationId !== null && $relatedInvitationId > 0) ? $relatedInvitationId : null;
        $cleanEventKey = trim((string)$eventKey);
        $eventKeyParam = $cleanEventKey !== '' ? substr($cleanEventKey, 0, 120) : null;

        if ($eventKeyParam !== null) {
            $dupByKey = Database::fetch(
                "SELECT id FROM notifications WHERE user_id = ? AND event_key = ? LIMIT 1",
                [$userId, $eventKeyParam]
            );
            if ($dupByKey) {
                return;
            }
        }

        $dup = Database::fetch(
            "SELECT id FROM notifications
             WHERE user_id = ? AND type = ? AND title = ? AND message = ?
               AND COALESCE(related_campaign_id, 0) = COALESCE(?, 0)
               AND COALESCE(related_invitation_id, 0) = COALESCE(?, 0)
               AND (is_read = 0 OR created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE))
             LIMIT 1",
            [$userId, $type, $title, $message, $relCampParam, $relInvParam]
        );
        if ($dup) {
            Database::execute(
                "UPDATE notifications SET link = COALESCE(?, link), related_campaign_id = COALESCE(?, related_campaign_id), related_invitation_id = COALESCE(?, related_invitation_id), event_key = COALESCE(event_key, ?) WHERE id = ?",
                [$link, $relCampParam, $relInvParam, $eventKeyParam, (int)$dup['id']]
            );
            return;
        }
        Database::execute(
            "INSERT INTO notifications (user_id, title, message, type, link, related_campaign_id, related_invitation_id, event_key, is_read, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NOW())
             ON DUPLICATE KEY UPDATE link = COALESCE(VALUES(link), link)",
            [$userId, $title, $message, $type, $link, $relCampParam, $relInvParam, $eventKeyParam]
        );
    }

    public static function notifyAdmins(
        string $title,
        string $message,
        string $type = 'system',
        ?string $link = null,
        ?int $relatedCampaignId = null,
        ?int $relatedInvitationId = null,
        ?string $eventKey = null
    ): void {
        if (!Database::isConnected()) {
            return;
        }
        try {
            $prefs = self::getAdminNotificationPreferences();
            $prefKey = match (strtolower(trim($type))) {
                'verification' => 'notif_verification',
                'escrow', 'settlement' => 'notif_escrow',
                'dispute' => 'notif_disputes',
                'campaign', 'offer' => 'notif_reports',
                default => 'notif_registrations',
            };
            if (isset($prefs[$prefKey]) && !$prefs[$prefKey]) {
                return;
            }
            $admins = Database::query("SELECT id FROM users WHERE role = 'admin' AND (status IS NULL OR status != 'SUSPENDED')");
            foreach ($admins as $adm) {
                self::insertNotificationSafe((int)$adm['id'], $title, $message, $type, $link, $relatedCampaignId, $relatedInvitationId, $eventKey);
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] notifyAdmins MySQL error: " . $e->getMessage());
        }
    }

    /**
     * Fetch latest compact notifications for top header bell dropdown.
     */
    public static function getLatestHeaderNotifications(int $userId, int $limit = 6, bool $newestFirst = false): array {
        if (!Database::isConnected() || $userId <= 0) {
            return [];
        }
        try {
            $lim = max(1, min(15, $limit));
            $orderBy = $newestFirst ? 'ORDER BY created_at DESC, id DESC' : 'ORDER BY is_read ASC, id DESC';
            return Database::query(
                "SELECT id, id AS notification_id, user_id AS recipient_user_id, title, message, type, type AS notification_type, link, related_campaign_id, related_invitation_id, is_read, created_at
                 FROM notifications
                 WHERE user_id = ?
                 {$orderBy}
                 LIMIT {$lim}",
                [$userId]
            );
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Allow user to dismiss/remove one of their own notifications cleanly.
     */
    public static function dismissNotification(int $notifId, int $userId): bool {
        if ($notifId <= 0 || $userId <= 0) {
            return false;
        }
        if (Database::isConnected()) {
            try {
                Database::execute("DELETE FROM notifications WHERE id = ? AND user_id = ?", [$notifId, $userId]);
                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] dismissNotification MySQL error: " . $e->getMessage());
                return false;
            }
        }
        return false;
    }

    public static function addNotification(array $notif): void {
        $uid = (int)($notif['user_id'] ?? $notif['recipient_user_id'] ?? 0);
        $title = trim((string)($notif['title'] ?? 'Notification'));
        $message = trim((string)($notif['message'] ?? ''));
        $type = trim((string)($notif['type'] ?? $notif['notification_type'] ?? 'system'));
        $link = $notif['link'] ?? null;
        $relCamp = !empty($notif['related_campaign_id']) ? (int)$notif['related_campaign_id'] : null;
        $relInv = !empty($notif['related_invitation_id']) ? (int)$notif['related_invitation_id'] : null;
        $evtKey = !empty($notif['event_key']) ? (string)$notif['event_key'] : null;

        if (Database::isConnected()) {
            try {
                self::insertNotificationSafe($uid, $title, $message, $type, $link, $relCamp, $relInv, $evtKey);
            } catch (Exception $e) {
                error_log("[CreatorTrust] addNotification MySQL error: " . $e->getMessage());
            }
        }

        $notifications = self::getState('notifications');
        foreach ($notifications as $ex) {
            if ((int)($ex['user_id'] ?? 0) === $uid && ($ex['title'] ?? '') === $title && ($ex['message'] ?? '') === $message && empty($ex['is_read'])) {
                return;
            }
        }
        $newId = count($notifications) ? (max(array_column($notifications, 'id')) + 1) : 1;
        $notif['id'] = $newId;
        $notif['is_read'] = 0;
        $notif['time'] = 'Just now';
        $notif['created_at'] = date('Y-m-d H:i:s');
        array_unshift($notifications, $notif);
        self::saveState('notifications', $notifications);
    }

    public static function markNotificationRead(int $id, int $userId = 0): bool {
        if ($id <= 0 || $userId <= 0) {
            return false;
        }
        $updated = false;
        if (Database::isConnected()) {
            try {
                $affected = Database::execute(
                    "UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?",
                    [$id, $userId]
                );
                $updated = $affected > 0;
            } catch (Exception $e) {
                error_log("[CreatorTrust] markNotificationRead MySQL error: " . $e->getMessage());
            }
        }

        $notifications = self::getState('notifications');
        $stateChanged = false;
        foreach ($notifications as &$n) {
            if ((int)($n['id'] ?? 0) === $id && (int)($n['user_id'] ?? 0) === $userId) {
                $n['is_read'] = 1;
                $stateChanged = true;
                $updated = true;
            }
        }
        if ($stateChanged) {
            self::saveState('notifications', $notifications);
        }
        return $updated;
    }

    public static function markNotificationUnread(int $id, int $userId = 0): bool {
        if ($id <= 0 || $userId <= 0) {
            return false;
        }
        $updated = false;
        if (Database::isConnected()) {
            try {
                $affected = Database::execute(
                    "UPDATE notifications SET is_read = 0 WHERE id = ? AND user_id = ?",
                    [$id, $userId]
                );
                $updated = $affected > 0;
            } catch (Exception $e) {
                error_log("[CreatorTrust] markNotificationUnread MySQL error: " . $e->getMessage());
            }
        }

        $notifications = self::getState('notifications');
        $stateChanged = false;
        foreach ($notifications as &$n) {
            if ((int)($n['id'] ?? 0) === $id && (int)($n['user_id'] ?? 0) === $userId) {
                $n['is_read'] = 0;
                $stateChanged = true;
                $updated = true;
            }
        }
        if ($stateChanged) {
            self::saveState('notifications', $notifications);
        }
        return $updated;
    }

    public static function markAllNotificationsRead(?int $userId = null): void {
        if (Database::isConnected()) {
            try {
                if ($userId !== null) {
                    Database::execute("UPDATE notifications SET is_read = 1 WHERE user_id = ?", [$userId]);
                } else {
                    Database::execute("UPDATE notifications SET is_read = 1");
                }
            } catch (Exception $e) {
                error_log("[CreatorTrust] markAllNotificationsRead MySQL error: " . $e->getMessage());
            }
        }

        $notifications = self::getState('notifications');
        foreach ($notifications as &$n) {
            if ($userId === null || (int)$n['user_id'] === $userId) {
                $n['is_read'] = 1;
            }
        }
        self::saveState('notifications', $notifications);
    }

    public static function addAuditLog(string $entityType, int $entityId, string $action, ?string $newValue = null, ?int $userId = null): void {
        if (Database::isConnected()) {
            try {
                Database::execute(
                    "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address, created_at) 
                     VALUES (?, ?, ?, ?, ?, ?, NOW())",
                    [$entityType, $entityId, $action, $newValue, $userId, self::getClientIp()]
                );
            } catch (Exception $e) {
                error_log("[CreatorTrust] addAuditLog MySQL error: " . $e->getMessage());
            }
        }

        $logs = self::getState('audit_logs');
        $newId = count($logs) ? (max(array_column($logs, 'id')) + 1) : 1;
        array_unshift($logs, [
            'id' => $newId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'new_value' => $newValue,
            'user_id' => $userId,
            'ip_address' => self::getClientIp(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::saveState('audit_logs', $logs);
    }

    public static function getAuditLogs(?string $entityType = null, int $limit = 100): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT al.*, u.name AS actor_name, u.role AS actor_role, u.email AS actor_email
                        FROM audit_logs al
                        LEFT JOIN users u ON al.user_id = u.id";
                $params = [];
                if ($entityType && $entityType !== 'all') {
                    $sql .= " WHERE al.entity_type = ?";
                    $params[] = $entityType;
                }
                $sql .= " ORDER BY al.id DESC LIMIT ?";
                $params[] = $limit;
                return Database::query($sql, $params);
            } catch (Exception $e) {
                error_log("[CreatorTrust] getAuditLogs MySQL error: " . $e->getMessage());
            }
        }
        $logs = self::getState('audit_logs');
        if ($entityType && $entityType !== 'all') {
            $logs = array_values(array_filter($logs, fn($l) => ($l['entity_type'] ?? '') === $entityType));
        }
        return array_slice($logs, 0, $limit);
    }

    public static function getDeliverables(?string $statusFilter = null): array {
        if (Database::isConnected()) {
            try {
                $sql = "SELECT d.*, c.title AS campaign_title, c.budget, c.status AS campaign_status, c.retention_hours,
                               b.name AS brand_name, cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar
                        FROM deliverables d
                        LEFT JOIN campaigns c ON d.campaign_id = c.id
                        LEFT JOIN users b ON c.brand_id = b.id
                        LEFT JOIN users cr ON d.creator_id = cr.id";
                $params = [];
                if ($statusFilter && $statusFilter !== 'all') {
                    $sql .= " WHERE d.status = ?";
                    $params[] = strtoupper($statusFilter);
                }
                $sql .= " ORDER BY d.id DESC";
                return Database::query($sql, $params);
            } catch (Exception $e) {
                error_log("[CreatorTrust] getDeliverables MySQL error: " . $e->getMessage());
            }
        }
        return self::getState('deliverables');
    }

    public static function manualReviewDeliverable(int $campaignId, string $decision, int $adminId, string $notes = ''): bool {
        $decision = strtoupper($decision);
        if (!in_array($decision, ['VERIFIED', 'FAILED', 'FLAGGED'], true)) {
            return false;
        }
        $camp = self::getCampaignById($campaignId);
        if (!$camp) return false;

        if (Database::isConnected()) {
            try {
                $newCampStatus = $decision === 'VERIFIED' ? 'READY_FOR_RELEASE' : 'REVIEW_REQUIRED';
                $summary = $decision === 'VERIFIED'
                    ? ('Manual admin verification passed' . ($notes ? ": {$notes}" : '.'))
                    : ($decision === 'FLAGGED'
                        ? ('Manual admin flagged for review' . ($notes ? ": {$notes}" : '.'))
                        : ('Manual admin review rejected content' . ($notes ? ": {$notes}" : '.')));

                $logStatus = $decision === 'VERIFIED' ? 'VERIFIED' : ($decision === 'FLAGGED' ? 'INCONCLUSIVE' : 'FAILED');
                $httpCode = $decision === 'VERIFIED' ? 200 : ($decision === 'FLAGGED' ? 429 : 404);

                Database::execute(
                    "UPDATE deliverables SET status = ?, verification_completed_at = IF(? = 'VERIFIED', NOW(), NULL), notes = ? WHERE campaign_id = ?",
                    [$decision, $decision, $notes ?: $summary, $campaignId]
                );
                Database::execute("UPDATE campaigns SET status = ?, admin_notes = COALESCE(NULLIF(?, ''), admin_notes) WHERE id = ?", [$newCampStatus, $notes, $campaignId]);

                $delivRow = Database::fetch("SELECT id FROM deliverables WHERE campaign_id = ? LIMIT 1", [$campaignId]);
                if ($delivRow) {
                    Database::execute(
                        "INSERT INTO verification_logs (campaign_id, deliverable_id, check_number, scheduled_at, executed_at, status, http_status_code, response_summary)
                         VALUES (?, ?, 99, NOW(), NOW(), ?, ?, ?)",
                        [$campaignId, (int)$delivRow['id'], $logStatus, $httpCode, $summary]
                    );
                }

                self::addAuditLog('verification', $campaignId, 'ADMIN_MANUAL_REVIEW', "{$decision} | {$summary}", $adminId);
                if (!empty($camp['selected_creator_id'])) {
                    self::addNotification([
                        'user_id' => (int)$camp['selected_creator_id'],
                        'title' => $decision === 'VERIFIED' ? 'Deliverable Verified by Admin' : ($decision === 'FLAGGED' ? 'Deliverable Flagged for Review' : 'Deliverable Rejected in Review'),
                        'message' => "Campaign '{$camp['title']}': {$summary}",
                        'type' => 'verification',
                        'link' => "campaigns/view.php?id={$campaignId}"
                    ]);
                }
                if (!empty($camp['brand_id'])) {
                    self::addNotification([
                        'user_id' => (int)$camp['brand_id'],
                        'title' => $decision === 'VERIFIED' ? 'Deliverable Ready for Release' : 'Deliverable Requires Review',
                        'message' => "Campaign '{$camp['title']}': {$summary}",
                        'type' => 'verification',
                        'link' => "campaigns/view.php?id={$campaignId}"
                    ]);
                }
                return true;
            } catch (Exception $e) {
                error_log("[CreatorTrust] manualReviewDeliverable MySQL error: " . $e->getMessage());
            }
        }
        return false;
    }

    public static function getAllPlatformNotifications(int $limit = 80): array {
        if (Database::isConnected()) {
            try {
                return Database::query(
                    "SELECT n.*, u.name AS recipient_name, u.role AS recipient_role
                     FROM notifications n
                     LEFT JOIN users u ON n.user_id = u.id
                     ORDER BY n.id DESC LIMIT ?",
                    [$limit]
                );
            } catch (Exception $e) {}
        }
        return self::getState('notifications');
    }

    public static function getAdminDashboardChartsData(?string $dateFrom = null, ?string $dateTo = null): array {
        $charts = [
            'monthly_campaigns' => ['labels' => [], 'created' => [], 'settled' => []],
            'platform_growth' => ['labels' => [], 'brands' => [], 'creators' => [], 'has_history' => false],
            'campaign_activity_split' => ['labels' => ['Published', 'Active Collaborations', 'Completed'], 'counts' => [0, 0, 0]],
            'collaboration_distribution' => ['labels' => ['Pending Invitations', 'Accepted / Awaiting Deposit', 'Funds Held', 'Completed'], 'counts' => [0, 0, 0, 0]],
            'registrations' => ['labels' => ['Brands', 'Creators'], 'counts' => [0, 0]],
            'escrow_overview' => ['labels' => ['Funds Held', 'Released Payouts', 'Refunded', 'Platform Fees'], 'amounts' => [0, 0, 0, 0]],
            'verification_status' => ['labels' => ['Verified', 'Pending', 'Failed / Flagged'], 'counts' => [0, 0, 0]],
            'verification_overview' => ['labels' => ['Verified Content', 'Pending Verification', 'Retained Content', 'Removed / Unavailable'], 'counts' => [0, 0, 0, 0]],
            'monthly_refunds' => ['labels' => [], 'amounts' => []],
            'dispute_stats' => ['labels' => ['Open / Under Review', 'Resolved for Creator', 'Resolved for Brand', 'Dismissed'], 'counts' => [0, 0, 0, 0]],
        ];

        if (!Database::isConnected()) {
            return $charts;
        }

        $df = (!empty($dateFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) ? $dateFrom . ' 00:00:00' : null;
        $dt = (!empty($dateTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) ? $dateTo . ' 23:59:59' : null;

        $buildRange = function (string $col) use ($df, $dt): array {
            $clauses = [];
            $params = [];
            if ($df) { $clauses[] = "{$col} >= ?"; $params[] = $df; }
            if ($dt) { $clauses[] = "{$col} <= ?"; $params[] = $dt; }
            return [$clauses ? (' WHERE ' . implode(' AND ', $clauses)) : '', $params];
        };

        try {
            // 1. Monthly Campaign Activity
            [$wCamp, $pCamp] = $buildRange('created_at');
            $mCamp = Database::query(
                "SELECT DATE_FORMAT(created_at, '%b %Y') AS mlabel, DATE_FORMAT(created_at, '%Y-%m') AS ym,
                        COUNT(*) AS created_cnt,
                        SUM(CASE WHEN status = 'SETTLED' THEN 1 ELSE 0 END) AS settled_cnt
                 FROM campaigns{$wCamp}
                 GROUP BY ym, mlabel
                 ORDER BY ym ASC
                 LIMIT 12",
                $pCamp
            );
            foreach ($mCamp as $r) {
                $charts['monthly_campaigns']['labels'][] = $r['mlabel'];
                $charts['monthly_campaigns']['created'][] = (int)$r['created_cnt'];
                $charts['monthly_campaigns']['settled'][] = (int)$r['settled_cnt'];
            }

            // 2. Brand vs Creator Registrations + Monthly Platform Growth
            [$wReg, $pReg] = $buildRange('created_at');
            $regWhere = $wReg ? ($wReg . " AND role IN ('brand', 'creator')") : " WHERE role IN ('brand', 'creator')";
            $regRows = Database::query("SELECT role, COUNT(*) AS cnt FROM users{$regWhere} GROUP BY role", $pReg);
            $bCount = 0; $cCount = 0;
            foreach ($regRows as $rr) {
                if ($rr['role'] === 'brand') $bCount = (int)$rr['cnt'];
                if ($rr['role'] === 'creator') $cCount = (int)$rr['cnt'];
            }
            $charts['registrations']['counts'] = [$bCount, $cCount];

            $growthRows = Database::query(
                "SELECT DATE_FORMAT(created_at, '%b %Y') AS mlabel, DATE_FORMAT(created_at, '%Y-%m') AS ym,
                        SUM(CASE WHEN role = 'brand' THEN 1 ELSE 0 END) AS brand_cnt,
                        SUM(CASE WHEN role = 'creator' THEN 1 ELSE 0 END) AS creator_cnt
                 FROM users{$regWhere}
                 GROUP BY ym, mlabel
                 ORDER BY ym ASC
                 LIMIT 12",
                $pReg
            );
            foreach ($growthRows as $gr) {
                $charts['platform_growth']['labels'][] = $gr['mlabel'];
                $charts['platform_growth']['brands'][] = (int)$gr['brand_cnt'];
                $charts['platform_growth']['creators'][] = (int)$gr['creator_cnt'];
            }
            $charts['platform_growth']['has_history'] = count($charts['platform_growth']['labels']) >= 2;

            // 2b. Campaign Activity Split & Collaboration Distribution from MySQL
            $campSplitRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN status IN ('APPROVED','PUBLISHED','ACTIVE','OFFERED') THEN 1 END) AS pub_cnt,
                    COUNT(CASE WHEN status IN ('ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') THEN 1 END) AS act_cnt,
                    COUNT(CASE WHEN status = 'SETTLED' THEN 1 END) AS comp_cnt
                 FROM campaigns
                 WHERE UPPER(TRIM(title)) NOT LIKE 'TEMP!_%' ESCAPE '!'"
            );
            if ($campSplitRow) {
                $charts['campaign_activity_split']['counts'] = [
                    (int)$campSplitRow['pub_cnt'],
                    (int)$campSplitRow['act_cnt'],
                    (int)$campSplitRow['comp_cnt'],
                ];
            }

            $pendInvCntRow = Database::fetch("SELECT COUNT(*) AS cnt FROM campaign_offers WHERE offer_type = 'INVITATION' AND status = 'PENDING'");
            $awaitDepCntRow = Database::fetch("SELECT COUNT(*) AS cnt FROM campaigns WHERE status IN ('ACCEPTED','AWAITING_PAYMENT') AND UPPER(TRIM(title)) NOT LIKE 'TEMP!_%' ESCAPE '!'");
            $heldCollabCntRow = Database::fetch("SELECT COUNT(*) AS cnt FROM campaigns WHERE status IN ('FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') AND UPPER(TRIM(title)) NOT LIKE 'TEMP!_%' ESCAPE '!'");
            $settledCollabCntRow = Database::fetch("SELECT COUNT(*) AS cnt FROM campaigns WHERE status = 'SETTLED' AND UPPER(TRIM(title)) NOT LIKE 'TEMP!_%' ESCAPE '!'");
            $charts['collaboration_distribution']['counts'] = [
                (int)($pendInvCntRow['cnt'] ?? 0),
                (int)($awaitDepCntRow['cnt'] ?? 0),
                (int)($heldCollabCntRow['cnt'] ?? 0),
                (int)($settledCollabCntRow['cnt'] ?? 0),
            ];

            // 3. Escrow Transaction Overview — synchronized to the centralized ledger truth
            $centralCharts = self::getCentralizedFinanceLedger($dateFrom, $dateTo);
            $charts['escrow_overview']['amounts'] = [
                (float)$centralCharts['escrow_held'],
                (float)$centralCharts['creator_payouts'],
                (float)$centralCharts['total_refunded'],
                (float)$centralCharts['platform_earnings'],
            ];

            // 4. Content Verification Status & Extended Retention Overview
            [$wVer, $pVer] = $buildRange('created_at');
            $verRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN status = 'VERIFIED' THEN 1 END) AS v_cnt,
                    COUNT(CASE WHEN status = 'PENDING' THEN 1 END) AS p_cnt,
                    COUNT(CASE WHEN status IN ('FAILED', 'INCONCLUSIVE') THEN 1 END) AS f_cnt
                 FROM verification_logs{$wVer}",
                $pVer
            );
            if ($verRow) {
                $charts['verification_status']['counts'] = [
                    (int)$verRow['v_cnt'],
                    (int)$verRow['p_cnt'],
                    (int)$verRow['f_cnt']
                ];
            }
            $delivVerRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN UPPER(status) = 'VERIFIED' THEN 1 END) AS d_ver,
                    COUNT(CASE WHEN UPPER(status) IN ('PENDING','VERIFYING') THEN 1 END) AS d_pend,
                    COUNT(CASE WHEN UPPER(retention_status) = 'RETAINED' THEN 1 END) AS d_ret,
                    COUNT(CASE WHEN UPPER(retention_status) IN ('REMOVED','UNAVAILABLE') OR UPPER(status) IN ('FAILED','FLAGGED') THEN 1 END) AS d_rem
                 FROM deliverables"
            );
            if ($delivVerRow) {
                $charts['verification_overview']['counts'] = [
                    (int)$delivVerRow['d_ver'],
                    (int)$delivVerRow['d_pend'],
                    (int)$delivVerRow['d_ret'],
                    (int)$delivVerRow['d_rem'],
                ];
            }

            // 5. Monthly Refund Statistics
            [$wRef, $pRef] = $buildRange('created_at');
            $refWhere = $wRef ? ($wRef . " AND transaction_type = 'REFUND_SIMULATED'") : " WHERE transaction_type = 'REFUND_SIMULATED'";
            $refRows = Database::query(
                "SELECT DATE_FORMAT(created_at, '%b %Y') AS mlabel, DATE_FORMAT(created_at, '%Y-%m') AS ym,
                        COALESCE(SUM(amount), 0) AS ref_amt
                 FROM escrow_transactions{$refWhere}
                 GROUP BY ym, mlabel
                 ORDER BY ym ASC
                 LIMIT 12",
                $pRef
            );
            foreach ($refRows as $rf) {
                $charts['monthly_refunds']['labels'][] = $rf['mlabel'];
                $charts['monthly_refunds']['amounts'][] = (float)$rf['ref_amt'];
            }

            // 6. Dispute Statistics
            [$wDsp, $pDsp] = $buildRange('created_at');
            $dspRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN status IN ('OPEN', 'UNDER_REVIEW') THEN 1 END) AS open_cnt,
                    COUNT(CASE WHEN status = 'RESOLVED_CREATOR' THEN 1 END) AS rc_cnt,
                    COUNT(CASE WHEN status = 'RESOLVED_BRAND' THEN 1 END) AS rb_cnt,
                    COUNT(CASE WHEN status = 'DISMISSED' THEN 1 END) AS dis_cnt
                 FROM disputes{$wDsp}",
                $pDsp
            );
            if ($dspRow) {
                $charts['dispute_stats']['counts'] = [
                    (int)$dspRow['open_cnt'],
                    (int)$dspRow['rc_cnt'],
                    (int)$dspRow['rb_cnt'],
                    (int)$dspRow['dis_cnt']
                ];
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getAdminDashboardChartsData MySQL error: " . $e->getMessage());
        }

        return $charts;
    }

    public static function getAdminAnalyticsData(?string $dateFrom = null, ?string $dateTo = null): array {
        $data = ['creators' => [], 'brands' => []];
        if (!Database::isConnected()) {
            return $data;
        }
        $df = (!empty($dateFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) ? $dateFrom . ' 00:00:00' : null;
        $dt = (!empty($dateTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) ? $dateTo . ' 23:59:59' : null;
        $joinDate = '';
        $params = [];
        if ($df) { $joinDate .= " AND c.created_at >= ?"; $params[] = $df; }
        if ($dt) { $joinDate .= " AND c.created_at <= ?"; $params[] = $dt; }

        $txDateSql = '';
        $txParams = [];
        if ($df) { $txDateSql .= " AND et.created_at >= ?"; $txParams[] = $df; }
        if ($dt) { $txDateSql .= " AND et.created_at <= ?"; $txParams[] = $dt; }

        try {
            $data['creators'] = Database::query(
                "SELECT u.id, u.name, u.handle, u.platform, u.avatar_url, u.simulated_balance,
                        COUNT(DISTINCT CASE WHEN c.status = 'SETTLED' THEN c.id END) AS settled_count,
                        COALESCE((SELECT SUM(et.amount)
                                  FROM escrow_transactions et
                                  WHERE (et.creator_id = u.id OR (et.creator_id IS NULL AND et.campaign_id IN (SELECT cx.id FROM campaigns cx WHERE cx.selected_creator_id = u.id)))
                                    AND et.transaction_type = 'RELEASE_SIMULATED'
                                    AND et.status = 'RELEASED'{$txDateSql}), 0) AS earned_total
                 FROM users u
                 LEFT JOIN campaigns c ON c.selected_creator_id = u.id{$joinDate}
                 WHERE u.role = 'creator'
                 GROUP BY u.id
                 ORDER BY earned_total DESC, u.simulated_balance DESC",
                array_merge($txParams, $params)
            );
            $data['brands'] = Database::query(
                "SELECT u.id, u.name, u.handle, u.avatar_url, u.simulated_balance,
                        COUNT(c.id) AS total_campaigns,
                        COALESCE(SUM(c.budget), 0) AS total_committed,
                        COALESCE(SUM(CASE WHEN c.status = 'SETTLED' THEN c.budget ELSE 0 END), 0) AS total_settled
                 FROM users u
                 LEFT JOIN campaigns c ON c.brand_id = u.id{$joinDate}
                 WHERE u.role = 'brand'
                 GROUP BY u.id
                 ORDER BY total_committed DESC",
                $params
            );
        } catch (Exception $e) {}
        return $data;
    }

    public static function getAuditLogCount(?string $entityType = null): int {
        if (Database::isConnected()) {
            try {
                if ($entityType && $entityType !== 'all') {
                    $row = Database::fetch("SELECT COUNT(*) AS total FROM audit_logs WHERE entity_type = ?", [$entityType]);
                } else {
                    $row = Database::fetch("SELECT COUNT(*) AS total FROM audit_logs");
                }
                return (int)($row['total'] ?? 0);
            } catch (Exception $e) {}
        }
        $logs = self::getState('audit_logs');
        if ($entityType && $entityType !== 'all') {
            $logs = array_values(array_filter($logs, fn($l) => ($l['entity_type'] ?? '') === $entityType));
        }
        return count($logs);
    }

    public static function getRecentActivity(): array {
        $logs = self::getAuditLogs();
        $activity = [];
        foreach (array_slice($logs, 0, 8) as $l) {
            $type = 'system';
            $badge = 'LOG';
            $badgeClass = 'badge-sage';

            if ($l['entity_type'] === 'escrow' || str_contains($l['action'], 'ESCROW')) {
                $type = 'escrow';
                $badge = 'ESCROW';
                $badgeClass = 'badge-burgundy';
            } elseif ($l['entity_type'] === 'deliverable' || str_contains($l['action'], 'DELIVERABLE')) {
                $type = 'deliverable';
                $badge = 'CONTENT';
                $badgeClass = 'badge-cream';
            } elseif ($l['entity_type'] === 'verification') {
                $type = 'verification';
                $badge = 'VERIFIED';
                $badgeClass = 'badge-success';
            } elseif ($l['entity_type'] === 'settlement') {
                $type = 'settlement';
                $badge = 'SETTLED';
                $badgeClass = 'badge-success';
            }

            $activity[] = [
                'type' => $type,
                'title' => ucwords(strtolower(str_replace('_', ' ', $l['action']))),
                'meta' => $l['new_value'] ?? "Entity #{$l['entity_id']}",
                'time' => date('M d, H:i', strtotime($l['created_at'])),
                'status_badge' => $badge,
                'status_class' => $badgeClass,
            ];
        }

        if (empty($activity)) {
            $activity = [
                [
                    'type' => 'verification',
                    'title' => 'Automated Check #2 Passed',
                    'meta' => 'Kavach Pro Mic • YouTube Check (Hour 12)',
                    'time' => '1 hour ago',
                    'status_badge' => 'VERIFIED',
                    'status_class' => 'badge-success'
                ],
                [
                    'type' => 'escrow',
                    'title' => 'Simulated Deposit Held',
                    'meta' => '₹22,500.00 held for ChaiPoint Wellness Elixir Launch',
                    'time' => '1 day ago',
                    'status_badge' => 'FUNDS HELD',
                    'status_class' => 'badge-burgundy'
                ]
            ];
        }
        return $activity;
    }

    // =========================================================================
    // INITIAL SEED DATA DEFINITIONS (Realistic Indian Creators & Brands)
    // =========================================================================

    private static function getInitialUsers(): array {
        $stdHash = '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG'; // password123
        return [
            1 => [
                'id' => 1,
                'name' => 'CreatorTrust Security Admin',
                'email' => 'admin@creatortrust.io',
                'password_hash' => $stdHash,
                'role' => 'admin',
                'handle' => '@ct_admin',
                'platform' => 'multi',
                'bio' => 'Compliance, Risk and Escrow Operations Administrator at CreatorTrust India.',
                'avatar_url' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
                'simulated_balance' => 1000000.00
            ],
            2 => [
                'id' => 2,
                'name' => 'Kavach Audio Gear',
                'email' => 'techpulse@brand.io',
                'password_hash' => $stdHash,
                'role' => 'brand',
                'handle' => '@kavachgear',
                'platform' => 'multi',
                'bio' => 'Premium studio microphones, wireless lavs and noise-canceling hardware for Indian creators. Based in Bengaluru.',
                'avatar_url' => 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150',
                'simulated_balance' => 250000.00
            ],
            3 => [
                'id' => 3,
                'name' => 'ChaiPoint Botanicals',
                'email' => 'nexusclub@college.edu',
                'password_hash' => $stdHash,
                'role' => 'brand',
                'handle' => '@chaipoint_in',
                'platform' => 'multi',
                'bio' => 'Organic herbal chai blends, artisanal wellness infusions & eco-friendly flasks. Based in Gurugram.',
                'avatar_url' => 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?w=150',
                'simulated_balance' => 120000.00
            ],
            4 => [
                'id' => 4,
                'name' => 'Aarav Sharma',
                'email' => 'sarah_creates@creator.io',
                'password_hash' => $stdHash,
                'role' => 'creator',
                'handle' => '@aarav_tech',
                'platform' => 'youtube',
                'bio' => 'Consumer tech reviews, audio gear testing & mechanical keyboard builds. 185K subscribers on YouTube. Based in Bengaluru.',
                'avatar_url' => 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150',
                'simulated_balance' => 72000.00
            ],
            5 => [
                'id' => 5,
                'name' => 'Pooja Verma',
                'email' => 'alex_vlogs@creator.io',
                'password_hash' => $stdHash,
                'role' => 'creator',
                'handle' => '@pooja_vlogs',
                'platform' => 'instagram',
                'bio' => 'Short-form lifestyle, desk aesthetics and tech unboxing vlogger. 92K on IG, 310K on YouTube Shorts. Based in New Delhi.',
                'avatar_url' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
                'simulated_balance' => 34500.00
            ],
            6 => [
                'id' => 6,
                'name' => 'Rohan Iyer',
                'email' => 'maya_code@creator.io',
                'password_hash' => $stdHash,
                'role' => 'creator',
                'handle' => '@rohan_codes',
                'platform' => 'x',
                'bio' => 'Open source software engineer, AI workflows & developer career roadmaps. 74K on X / LinkedIn. Based in Chennai.',
                'avatar_url' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150',
                'simulated_balance' => 48000.00
            ],
            7 => [
                'id' => 7,
                'name' => 'TechSutra Labs',
                'email' => 'sponsor@techsutra.org',
                'password_hash' => $stdHash,
                'role' => 'brand',
                'handle' => '@techsutra_in',
                'platform' => 'multi',
                'bio' => 'Developer tooling, cloud monitoring, open source workshops & national student hackathons. Based in Hyderabad.',
                'avatar_url' => 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=150',
                'simulated_balance' => 85000.00
            ],
            8 => [
                'id' => 8,
                'name' => 'KalaKriti Handlooms',
                'email' => 'support@kalakriti.in',
                'password_hash' => $stdHash,
                'role' => 'brand',
                'handle' => '@kalakriti_crafts',
                'platform' => 'multi',
                'bio' => 'Authentic handloom khadi apparel, sustainable fabrics & artisanal lifestyle craft products. Based in Jaipur.',
                'avatar_url' => 'https://images.unsplash.com/photo-1544717305-2782549b5136?w=150',
                'simulated_balance' => 50000.00
            ],
            9 => [
                'id' => 9,
                'name' => 'Ananya Sen',
                'email' => 'ananya_sen@creator.io',
                'password_hash' => $stdHash,
                'role' => 'creator',
                'handle' => '@ananya_sen',
                'platform' => 'instagram',
                'bio' => 'Ethical fashion, sustainable lifestyle & artisanal textile curator. 110K on Instagram. Based in Mumbai.',
                'avatar_url' => 'https://images.unsplash.com/photo-1517841905240-472988babdf9?w=150',
                'simulated_balance' => 28000.00
            ],
            10 => [
                'id' => 10,
                'name' => 'Vikram Deshmukh',
                'email' => 'vikram_fitness@creator.io',
                'password_hash' => $stdHash,
                'role' => 'creator',
                'handle' => '@vikram_fitness',
                'platform' => 'youtube',
                'bio' => 'Calisthenics athlete, workout nutrition & healthy lifestyle tips. 140K subscribers. Based in Pune.',
                'avatar_url' => 'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=150',
                'simulated_balance' => 15000.00
            ]
        ];
    }

    private static function getInitialCampaigns(): array {
        return [
            [
                'id' => 1,
                'brand_id' => 2,
                'brand_name' => 'Kavach Audio Gear',
                'brand_avatar' => 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150',
                'creator_name' => 'Aarav Sharma',
                'creator_avatar' => 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150',
                'selected_creator_id' => 4,
                'title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'description' => 'Dedicated 60-second in-depth review highlighting noise cancellation, dual transmitter range, and USB-C connectivity. Must include affiliate link in description.',
                'budget' => 45000.00,
                'platform' => 'youtube',
                'deliverable_type' => 'Dedicated Video Integration',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('+14 days')),
                'status' => 'VERIFYING',
                'progress_percentage' => 66,
                'verified_checks' => 2,
                'total_checks' => 3,
                'content_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
            ],
            [
                'id' => 2,
                'brand_id' => 3,
                'brand_name' => 'ChaiPoint Botanicals',
                'brand_avatar' => 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?w=150',
                'creator_name' => 'Pooja Verma',
                'creator_avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
                'selected_creator_id' => 5,
                'title' => 'ChaiPoint Wellness Elixir Launch — Aesthetic Reel',
                'description' => '30-second aesthetic morning routine reel highlighting organic herbal ingredients and reusable thermal flask.',
                'budget' => 22500.00,
                'platform' => 'instagram',
                'deliverable_type' => 'Instagram Reel (30s)',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('+7 days')),
                'status' => 'FUNDS_HELD',
                'progress_percentage' => 30,
                'verified_checks' => 0,
                'total_checks' => 3,
                'content_url' => null
            ],
            [
                'id' => 3,
                'brand_id' => 7,
                'brand_name' => 'TechSutra Labs',
                'brand_avatar' => 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=150',
                'creator_name' => 'Rohan Iyer',
                'creator_avatar' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150',
                'selected_creator_id' => 6,
                'title' => 'TechSutra National Hackathon 2026 Promo Thread',
                'description' => 'Promote the annual national hackathon with a tech roadmap thread, open source tools showcase, and event registration link.',
                'budget' => 18000.00,
                'platform' => 'x',
                'deliverable_type' => 'Thread / Sponsored Post',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('+21 days')),
                'status' => 'OFFERED',
                'progress_percentage' => 15,
                'verified_checks' => 0,
                'total_checks' => 3,
                'content_url' => null
            ],
            [
                'id' => 4,
                'brand_id' => 2,
                'brand_name' => 'Kavach Audio Gear',
                'brand_avatar' => 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150',
                'creator_name' => 'Aarav Sharma',
                'creator_avatar' => 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150',
                'selected_creator_id' => 4,
                'title' => 'Kavach ErgoDesk Setup Tour & Cable Routing',
                'description' => 'Comprehensive desk setup tour integrating motorized standing desk, monitor arms, and studio acoustic foam.',
                'budget' => 60000.00,
                'platform' => 'youtube',
                'deliverable_type' => 'Desk Setup Integration',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('-3 days')),
                'status' => 'READY_FOR_RELEASE',
                'progress_percentage' => 100,
                'verified_checks' => 3,
                'total_checks' => 3,
                'content_url' => 'https://www.youtube.com/watch?v=jNQXAC9IVRw'
            ],
            [
                'id' => 5,
                'brand_id' => 7,
                'brand_name' => 'TechSutra Labs',
                'brand_avatar' => 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=150',
                'creator_name' => 'Rohan Iyer',
                'creator_avatar' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150',
                'selected_creator_id' => 6,
                'title' => 'Campus Coders Open Source Bootcamp Sponsorship',
                'description' => 'Campus webinar sponsorship shoutout, code repo demo, and LinkedIn recap article.',
                'budget' => 25000.00,
                'platform' => 'linkedin',
                'deliverable_type' => 'LinkedIn Article & Post',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('-10 days')),
                'status' => 'SETTLED',
                'progress_percentage' => 100,
                'verified_checks' => 3,
                'total_checks' => 3,
                'content_url' => 'https://www.linkedin.com/posts/rohan_codes-opensource-bootcamp'
            ],
            [
                'id' => 6,
                'brand_id' => 8,
                'brand_name' => 'KalaKriti Handlooms',
                'brand_avatar' => 'https://images.unsplash.com/photo-1544717305-2782549b5136?w=150',
                'creator_name' => 'Ananya Sen',
                'creator_avatar' => 'https://images.unsplash.com/photo-1517841905240-472988babdf9?w=150',
                'selected_creator_id' => 9,
                'title' => 'KalaKriti Festive Khadi Kurta Showcase',
                'description' => 'Short aesthetic styling reel showcasing handcrafted khadi kurtas and organic cotton breathable apparel.',
                'budget' => 30000.00,
                'platform' => 'instagram',
                'deliverable_type' => 'Instagram Reel & Story Set',
                'retention_hours' => 24,
                'deadline' => date('Y-m-d', strtotime('+30 days')),
                'status' => 'DRAFT',
                'progress_percentage' => 0,
                'verified_checks' => 0,
                'total_checks' => 3,
                'content_url' => null
            ]
        ];
    }

    private static function getInitialOffers(): array {
        return [
            [
                'id' => 1,
                'campaign_id' => 1,
                'title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'brand_name' => 'Kavach Audio Gear',
                'brand_avatar' => 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150',
                'creator_id' => 4,
                'creator_name' => 'Aarav Sharma',
                'creator_avatar' => 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150',
                'offered_amount' => 45000.00,
                'platform' => 'youtube',
                'message' => 'Namaste Aarav! We love your in-depth audio reviews and want you to review our new Kavach Pro dual wireless lav mic.',
                'status' => 'ACCEPTED',
                'created_at' => date('Y-m-d H:i:s', strtotime('-4 days'))
            ],
            [
                'id' => 2,
                'campaign_id' => 2,
                'title' => 'ChaiPoint Wellness Elixir Launch — Aesthetic Reel',
                'brand_name' => 'ChaiPoint Botanicals',
                'brand_avatar' => 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?w=150',
                'creator_id' => 5,
                'creator_name' => 'Pooja Verma',
                'creator_avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
                'offered_amount' => 22500.00,
                'platform' => 'instagram',
                'message' => 'Pooja, your aesthetic morning reels align beautifully with our botanical wellness campaign!',
                'status' => 'ACCEPTED',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days'))
            ],
            [
                'id' => 3,
                'campaign_id' => 3,
                'title' => 'TechSutra National Hackathon 2026 Promo Thread',
                'brand_name' => 'TechSutra Labs',
                'brand_avatar' => 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=150',
                'creator_id' => 6,
                'creator_name' => 'Rohan Iyer',
                'creator_avatar' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150',
                'offered_amount' => 18000.00,
                'platform' => 'x',
                'message' => 'Rohan, your developer community would love the engineering challenges at TechSutra Hackathon 2026! We would appreciate a detailed launch thread.',
                'status' => 'PENDING',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day'))
            ]
        ];
    }

    private static function getInitialDeliverables(): array {
        return [
            1 => [
                'id' => 1,
                'campaign_id' => 1,
                'creator_id' => 4,
                'content_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'platform' => 'youtube',
                'status' => 'VERIFYING',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-13 hours')),
            ],
            2 => [
                'id' => 2,
                'campaign_id' => 4,
                'creator_id' => 4,
                'content_url' => 'https://www.youtube.com/watch?v=jNQXAC9IVRw',
                'platform' => 'youtube',
                'status' => 'VERIFIED',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-28 hours')),
            ]
        ];
    }

    private static function getInitialVerificationLogs(): array {
        return [
            [
                'id' => 1,
                'campaign_id' => 1,
                'campaign_title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'creator_name' => 'Aarav Sharma',
                'platform' => 'youtube',
                'check_number' => 1,
                'scheduled_interval' => 'Hour 1',
                'status' => 'VERIFIED',
                'http_status_code' => 200,
                'ip_resolved' => '142.250.190.46',
                'response_time_ms' => 240,
                'executed_at' => date('Y-m-d H:i:s', strtotime('-12 hours')),
                'summary' => 'Public page rendered successfully with valid metadata'
            ],
            [
                'id' => 2,
                'campaign_id' => 1,
                'campaign_title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'creator_name' => 'Aarav Sharma',
                'platform' => 'youtube',
                'check_number' => 2,
                'scheduled_interval' => 'Hour 12',
                'status' => 'VERIFIED',
                'http_status_code' => 200,
                'ip_resolved' => '142.250.190.46',
                'response_time_ms' => 195,
                'executed_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
                'summary' => 'HTTP 200 OK — Verified live metadata & canonical match'
            ],
            [
                'id' => 3,
                'campaign_id' => 1,
                'campaign_title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'creator_name' => 'Aarav Sharma',
                'platform' => 'youtube',
                'check_number' => 3,
                'scheduled_interval' => 'Hour 24',
                'status' => 'PENDING',
                'http_status_code' => null,
                'ip_resolved' => null,
                'response_time_ms' => null,
                'executed_at' => null,
                'summary' => 'Scheduled for final retention check'
            ],
            [
                'id' => 4,
                'campaign_id' => 4,
                'campaign_title' => 'Kavach ErgoDesk Setup Tour & Cable Routing',
                'creator_name' => 'Aarav Sharma',
                'platform' => 'youtube',
                'check_number' => 3,
                'scheduled_interval' => 'Hour 24',
                'status' => 'VERIFIED',
                'http_status_code' => 200,
                'ip_resolved' => '142.250.190.78',
                'response_time_ms' => 190,
                'executed_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
                'summary' => 'HTTP 200 OK — 24-Hour retention criteria fully satisfied'
            ]
        ];
    }

    private static function getInitialEscrowTransactions(): array {
        return [
            [
                'id' => 1,
                'campaign_id' => 1,
                'campaign_title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'brand_id' => 2,
                'brand_name' => 'Kavach Audio Gear',
                'creator_id' => 4,
                'creator_name' => 'Aarav Sharma',
                'type' => 'DEPOSIT_SIMULATED',
                'amount' => 45000.00,
                'status' => 'HELD',
                'reference_code' => 'ESC-2026-001092',
                'notes' => 'Simulated deposit locked for Kavach Pro Mic review',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days'))
            ],
            [
                'id' => 2,
                'campaign_id' => 2,
                'campaign_title' => 'ChaiPoint Wellness Elixir Launch — Aesthetic Reel',
                'brand_id' => 3,
                'brand_name' => 'ChaiPoint Botanicals',
                'creator_id' => 5,
                'creator_name' => 'Pooja Verma',
                'type' => 'DEPOSIT_SIMULATED',
                'amount' => 22500.00,
                'status' => 'HELD',
                'reference_code' => 'ESC-2026-001093',
                'notes' => 'Simulated deposit locked upon offer acceptance',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day'))
            ],
            [
                'id' => 3,
                'campaign_id' => 4,
                'campaign_title' => 'Kavach ErgoDesk Setup Tour & Cable Routing',
                'brand_id' => 2,
                'brand_name' => 'Kavach Audio Gear',
                'creator_id' => 4,
                'creator_name' => 'Aarav Sharma',
                'type' => 'DEPOSIT_SIMULATED',
                'amount' => 60000.00,
                'status' => 'HELD',
                'reference_code' => 'ESC-2026-001088',
                'notes' => 'Simulated deposit held pending final release authorization',
                'created_at' => date('Y-m-d H:i:s', strtotime('-5 days'))
            ],
            [
                'id' => 4,
                'campaign_id' => 5,
                'campaign_title' => 'Campus Coders Open Source Bootcamp Sponsorship',
                'brand_id' => 7,
                'brand_name' => 'TechSutra Labs',
                'creator_id' => 6,
                'creator_name' => 'Rohan Iyer',
                'type' => 'DEPOSIT_SIMULATED',
                'amount' => 25000.00,
                'status' => 'RELEASED',
                'reference_code' => 'ESC-2026-001075',
                'notes' => 'Simulated deposit completed for Open Source Bootcamp',
                'created_at' => date('Y-m-d H:i:s', strtotime('-12 days'))
            ],
            [
                'id' => 5,
                'campaign_id' => 5,
                'campaign_title' => 'Campus Coders Open Source Bootcamp Sponsorship',
                'brand_id' => 7,
                'brand_name' => 'TechSutra Labs',
                'creator_id' => 6,
                'creator_name' => 'Rohan Iyer',
                'type' => 'RELEASE_SIMULATED',
                'amount' => 25000.00,
                'status' => 'RELEASED',
                'reference_code' => 'REL-2026-000542',
                'notes' => 'Simulated escrow release upon verified 24h retention',
                'created_at' => date('Y-m-d H:i:s', strtotime('-9 days'))
            ]
        ];
    }

    private static function getInitialDisputes(): array {
        return [
            [
                'id' => 1,
                'campaign_id' => 1,
                'campaign_title' => 'Kavach Pro Wireless Mic — 60s Hindi Tech Review',
                'raised_by_name' => 'Kavach Audio Gear',
                'against_user_name' => 'Aarav Sharma',
                'reason' => 'Clarification on affiliate discount code in pinned comment',
                'details' => 'Brand requested confirmation that the special launch coupon code was added to the top pinned comment. Creator verified and pinned code.',
                'status' => 'RESOLVED_CREATOR',
                'resolution_notes' => 'Admin reviewed deliverable URL: Pinned comment link is active and valid. Escrow verification proceeding normally.',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
                'resolved_at' => date('Y-m-d H:i:s', strtotime('-6 hours')),
            ]
        ];
    }

    private static function getInitialNotifications(): array {
        return [
            [
                'id' => 1,
                'user_id' => 4,
                'title' => 'Verification Check #2 Passed',
                'message' => 'Your submitted YouTube video for Kavach Pro Wireless Mic passed the 12-hour retention verification.',
                'type' => 'verification',
                'link' => 'campaigns/view.php?id=1',
                'is_read' => 0,
                'time' => '1 hour ago',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            ],
            [
                'id' => 2,
                'user_id' => 2,
                'title' => 'Campaign Ready for Release',
                'message' => 'Campaign "Kavach ErgoDesk Setup Tour & Cable Routing" has fulfilled its 24h retention. You can now release escrow.',
                'type' => 'escrow',
                'link' => 'campaigns/view.php?id=4',
                'is_read' => 0,
                'time' => '4 hours ago',
                'created_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
            ],
            [
                'id' => 3,
                'user_id' => 5,
                'title' => 'New Sponsorship Offer',
                'message' => 'ChaiPoint Botanicals invited you to collaborate on ChaiPoint Wellness Elixir Launch (₹22,500.00).',
                'type' => 'offer',
                'link' => 'campaigns/offers.php',
                'is_read' => 1,
                'time' => '1 day ago',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ],
            [
                'id' => 4,
                'user_id' => 6,
                'title' => 'Settlement Paid',
                'message' => 'Simulated settlement of ₹25,000.00 was released for Campus Coders Open Source Bootcamp Sponsorship.',
                'type' => 'settlement',
                'link' => 'escrow.php',
                'is_read' => 1,
                'time' => '9 days ago',
                'created_at' => date('Y-m-d H:i:s', strtotime('-9 days')),
            ],
            [
                'id' => 5,
                'user_id' => 1,
                'title' => 'Automated Verifier Run',
                'message' => 'Verification cron executed 3 checks with 100% success rate.',
                'type' => 'system',
                'link' => 'admin.php',
                'is_read' => 0,
                'time' => '12 hours ago',
                'created_at' => date('Y-m-d H:i:s', strtotime('-12 hours')),
            ]
        ];
    }

    private static function getInitialAuditLogs(): array {
        return [
            [
                'id' => 1,
                'entity_type' => 'campaign',
                'entity_id' => 1,
                'action' => 'STATUS_CHANGE',
                'new_value' => 'ACCEPTED -> FUNDS_HELD',
                'user_id' => 2,
                'ip_address' => '127.0.0.1',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            ],
            [
                'id' => 2,
                'entity_type' => 'escrow',
                'entity_id' => 1,
                'action' => 'SIMULATED_DEPOSIT',
                'new_value' => 'Amount: ₹45,000.00 | Ref: ESC-2026-001092',
                'user_id' => 2,
                'ip_address' => '127.0.0.1',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            ],
            [
                'id' => 3,
                'entity_type' => 'deliverable',
                'entity_id' => 1,
                'action' => 'URL_SUBMITTED',
                'new_value' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'user_id' => 4,
                'ip_address' => '127.0.0.1',
                'created_at' => date('Y-m-d H:i:s', strtotime('-13 hours')),
            ],
            [
                'id' => 4,
                'entity_type' => 'verification',
                'entity_id' => 1,
                'action' => 'CHECK_EXECUTED',
                'new_value' => 'Hour 1 Check: HTTP 200 OK',
                'user_id' => 1,
                'ip_address' => '127.0.0.1',
                'created_at' => date('Y-m-d H:i:s', strtotime('-12 hours')),
            ],
            [
                'id' => 5,
                'entity_type' => 'settlement',
                'entity_id' => 5,
                'action' => 'ESCROW_RELEASED',
                'new_value' => '₹25,000.00 released to Rohan Iyer',
                'user_id' => 7,
                'ip_address' => '127.0.0.1',
                'created_at' => date('Y-m-d H:i:s', strtotime('-9 days')),
            ]
        ];
    }

    /**
     * Fetch live MySQL metrics, campaigns, activities, and tasks for the Creator Overview.
     */
    public static function getCreatorOverviewData(int $creatorId): array {
        $data = [
            'available_campaigns' => 0,
            'active_collaborations' => 0,
            'total_earnings' => 0.0,
            'wallet_balance' => 0.0,
            'settled_count' => 0,
            'pending_deliverables' => 0,
            'pending_invitations' => 0,
            'recent_campaigns' => [],
            'recent_activity' => [],
            'pending_tasks' => [],
        ];

        if (!Database::isConnected() || $creatorId <= 0) {
            return $data;
        }

        try {
            $availRow = Database::fetch(
                "SELECT COUNT(*) AS c FROM campaigns WHERE status = 'APPROVED' AND (selected_creator_id IS NULL OR selected_creator_id = 0)"
            );
            $data['available_campaigns'] = (int)($availRow['c'] ?? 0);

            $activeRow = Database::fetch(
                "SELECT COUNT(DISTINCT c.id) AS c
                 FROM campaigns c
                 WHERE c.status IN ('ACCEPTED', 'AWAITING_PAYMENT', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'REVIEW_REQUIRED', 'READY_FOR_RELEASE')
                   AND (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))",
                [$creatorId, $creatorId]
            );
            $data['active_collaborations'] = (int)($activeRow['c'] ?? 0);

            $earnRow = Database::fetch(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(settled_amount), 0) AS total_settled FROM settlements WHERE creator_id = ?",
                [$creatorId]
            );
            $userRow = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$creatorId]);
            $data['settled_count'] = (int)($earnRow['cnt'] ?? 0);
            $settledSum = (float)($earnRow['total_settled'] ?? 0.0);
            $walletBal = (float)($userRow['simulated_balance'] ?? 0.0);
            $data['wallet_balance'] = $walletBal;
            $data['total_earnings'] = round($settledSum, 2);
            $wdSumOv = self::getCreatorWithdrawalSummary($creatorId);
            $data['withdrawal_summary'] = $wdSumOv;
            $data['available_for_withdrawal'] = $wdSumOv['available_for_withdrawal'];
            $data['total_withdrawn'] = $wdSumOv['total_amount_withdrawn'];
            $data['pending_escrow_amount'] = $wdSumOv['pending_escrow_amount'];

            $pendDelivRow = Database::fetch(
                "SELECT COUNT(DISTINCT c.id) AS c
                 FROM campaigns c
                 LEFT JOIN deliverables d ON d.campaign_id = c.id AND d.creator_id = ?
                 WHERE c.selected_creator_id = ?
                   AND (c.status IN ('ACCEPTED', 'FUNDS_HELD') OR d.status IN ('PENDING', 'FLAGGED', 'FAILED'))",
                [$creatorId, $creatorId]
            );
            $data['pending_deliverables'] = (int)($pendDelivRow['c'] ?? 0);

            $invCntRow = Database::fetch(
                "SELECT COUNT(*) AS c FROM campaign_offers WHERE creator_id = ? AND offer_type = 'INVITATION' AND status = 'PENDING'",
                [$creatorId]
            );
            $data['pending_invitations'] = (int)($invCntRow['c'] ?? 0);

            $data['recent_campaigns'] = Database::query(
                "SELECT c.id, c.title, c.budget, c.platform, c.category, c.retention_hours, c.deadline,
                        u.id AS brand_id, u.name AS brand_name, u.email AS brand_email, u.avatar_url AS brand_avatar
                 FROM campaigns c
                 LEFT JOIN users u ON c.brand_id = u.id
                 WHERE c.status = 'APPROVED' AND (c.selected_creator_id IS NULL OR c.selected_creator_id = 0)
                 ORDER BY c.id DESC
                 LIMIT 5"
            );

            $activityRows = Database::query(
                "SELECT a.id, a.entity_type, a.entity_id, a.action, a.new_value, a.created_at
                 FROM audit_logs a
                 WHERE a.user_id = ?
                    OR (a.entity_type IN ('campaign', 'escrow', 'settlement', 'deliverable', 'verification')
                        AND a.entity_id IN (SELECT id FROM campaigns WHERE selected_creator_id = ?))
                    OR (a.entity_type = 'offer'
                        AND a.entity_id IN (SELECT id FROM campaign_offers WHERE creator_id = ?))
                 ORDER BY a.id DESC
                 LIMIT 6",
                [$creatorId, $creatorId, $creatorId]
            );
            foreach ($activityRows as $row) {
                $etype = strtolower((string)($row['entity_type'] ?? 'system'));
                $badgeClass = 'navy';
                if (in_array($etype, ['settlement', 'verification'], true)) {
                    $badgeClass = 'green';
                } elseif (in_array($etype, ['escrow', 'deliverable', 'offer'], true)) {
                    $badgeClass = 'amber';
                } elseif ($etype === 'dispute') {
                    $badgeClass = 'red';
                }
                $data['recent_activity'][] = [
                    'title' => ucwords(strtolower(str_replace('_', ' ', (string)$row['action']))),
                    'meta' => (string)($row['new_value'] ?: ("Record #" . $row['entity_id'])),
                    'badge' => strtoupper($etype),
                    'badge_class' => $badgeClass,
                    'time' => !empty($row['created_at']) ? date('M d, H:i', strtotime($row['created_at'])) : 'Recent',
                ];
            }

            // Build genuine pending tasks for this creator
            $needUrlRows = Database::query(
                "SELECT c.id, c.title, c.deadline
                 FROM campaigns c
                 LEFT JOIN deliverables d ON d.campaign_id = c.id AND d.creator_id = ?
                 WHERE c.selected_creator_id = ?
                   AND (c.status IN ('ACCEPTED', 'FUNDS_HELD') OR d.status IN ('PENDING', 'FLAGGED', 'FAILED'))
                 ORDER BY c.deadline ASC
                 LIMIT 4",
                [$creatorId, $creatorId]
            );
            foreach ($needUrlRows as $r) {
                $data['pending_tasks'][] = [
                    'title' => 'Submit Deliverable: ' . $r['title'],
                    'subtitle' => 'Escrow is locked. Submit or update your live content URL (Due ' . date('M d', strtotime($r['deadline'])) . ').',
                    'badge' => 'Action Needed',
                    'badge_class' => 'amber',
                    'link' => 'contracts.php?id=' . (int)$r['id'],
                    'cta' => 'View Contract',
                ];
            }

            $pendingInvRows = Database::query(
                "SELECT co.id, co.campaign_id, co.offered_amount, c.title AS campaign_title, u.name AS brand_name
                 FROM campaign_offers co
                 INNER JOIN campaigns c ON co.campaign_id = c.id
                 LEFT JOIN users u ON c.brand_id = u.id
                 WHERE co.creator_id = ? AND co.offer_type = 'INVITATION' AND co.status = 'PENDING'
                 ORDER BY co.id DESC
                 LIMIT 3",
                [$creatorId]
            );
            foreach ($pendingInvRows as $inv) {
                $data['pending_tasks'][] = [
                    'title' => 'Brand Invitation: ' . $inv['campaign_title'],
                    'subtitle' => ($inv['brand_name'] ?? 'Brand Sponsor') . ' offered ' . formatINR((float)$inv['offered_amount']) . '.',
                    'badge' => 'Invitation',
                    'badge_class' => 'navy',
                    'link' => 'campaigns/offers.php?tab=invitations',
                    'cta' => 'Respond',
                ];
            }

            $openDisputeRows = Database::query(
                "SELECT d.id, d.campaign_id, d.reason, c.title AS campaign_title
                 FROM disputes d
                 LEFT JOIN campaigns c ON d.campaign_id = c.id
                 WHERE (d.raised_by = ? OR d.against_user_id = ?) AND d.status IN ('OPEN', 'UNDER_REVIEW')
                 ORDER BY d.id DESC
                 LIMIT 2",
                [$creatorId, $creatorId]
            );
            foreach ($openDisputeRows as $dsp) {
                $data['pending_tasks'][] = [
                    'title' => 'Open Dispute: ' . ($dsp['campaign_title'] ?? ('Campaign #' . $dsp['campaign_id'])),
                    'subtitle' => 'Reason: ' . $dsp['reason'],
                    'badge' => 'Dispute',
                    'badge_class' => 'red',
                    'link' => 'campaigns/view.php?id=' . (int)$dsp['campaign_id'],
                    'cta' => 'View Case',
                ];
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorOverviewData MySQL error: " . $e->getMessage());
        }

        return $data;
    }

    /**
     * Genuine creator-scoped analytics metrics from MySQL records.
     */
    public static function getCreatorAnalyticsSummary(int $creatorId): array {
        $summary = [
            'total_invitations' => 0,
            'pending_invitations' => 0,
            'accepted_invitations' => 0,
            'total_applications' => 0,
            'pending_applications' => 0,
            'accepted_applications' => 0,
            'rejected_expired_applications' => 0,
            'accepted_collaborations' => 0,
            'active_collaborations' => 0,
            'completed_collaborations' => 0,
            'secured_escrow_amount' => 0.0,
            'released_earnings' => 0.0,
            'total_deliverables' => 0,
            'verified_deliverables' => 0,
            'verification_success_rate' => 0.0,
        ];
        if (!Database::isConnected() || $creatorId <= 0) {
            return $summary;
        }
        try {
            $offAgg = Database::fetch(
                "SELECT
                    SUM(CASE WHEN offer_type = 'INVITATION' THEN 1 ELSE 0 END) AS tot_inv,
                    SUM(CASE WHEN offer_type = 'INVITATION' AND status = 'PENDING' THEN 1 ELSE 0 END) AS pend_inv,
                    SUM(CASE WHEN offer_type = 'INVITATION' AND status = 'ACCEPTED' THEN 1 ELSE 0 END) AS acc_inv,
                    SUM(CASE WHEN offer_type = 'APPLICATION' THEN 1 ELSE 0 END) AS tot_app,
                    SUM(CASE WHEN offer_type = 'APPLICATION' AND status = 'PENDING' THEN 1 ELSE 0 END) AS pend_app,
                    SUM(CASE WHEN offer_type = 'APPLICATION' AND status = 'ACCEPTED' THEN 1 ELSE 0 END) AS acc_app,
                    SUM(CASE WHEN offer_type = 'APPLICATION' AND status IN ('REJECTED','DECLINED','EXPIRED') THEN 1 ELSE 0 END) AS rej_app
                 FROM campaign_offers
                 WHERE creator_id = ?",
                [$creatorId]
            );
            if ($offAgg) {
                $summary['total_invitations'] = (int)($offAgg['tot_inv'] ?? 0);
                $summary['pending_invitations'] = (int)($offAgg['pend_inv'] ?? 0);
                $summary['accepted_invitations'] = (int)($offAgg['acc_inv'] ?? 0);
                $summary['total_applications'] = (int)($offAgg['tot_app'] ?? 0);
                $summary['pending_applications'] = (int)($offAgg['pend_app'] ?? 0);
                $summary['accepted_applications'] = (int)($offAgg['acc_app'] ?? 0);
                $summary['rejected_expired_applications'] = (int)($offAgg['rej_app'] ?? 0);
            }

            $collabAgg = Database::fetch(
                "SELECT
                    COUNT(DISTINCT CASE WHEN c.status IN ('ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE','SETTLED') THEN c.id END) AS accepted_cnt,
                    COUNT(DISTINCT CASE WHEN c.status IN ('ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') THEN c.id END) AS active_cnt,
                    COUNT(DISTINCT CASE WHEN c.status = 'SETTLED' THEN c.id END) AS completed_cnt
                 FROM campaigns c
                 WHERE c.selected_creator_id = ?
                    OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED')",
                [$creatorId, $creatorId]
            );
            if ($collabAgg) {
                $summary['accepted_collaborations'] = (int)($collabAgg['accepted_cnt'] ?? 0);
                $summary['active_collaborations'] = (int)($collabAgg['active_cnt'] ?? 0);
                $summary['completed_collaborations'] = (int)($collabAgg['completed_cnt'] ?? 0);
            }

            $esc = self::getCreatorEscrowData($creatorId);
            $summary['secured_escrow_amount'] = round((float)($esc['metrics']['held_in_escrow'] ?? 0), 2);
            $summary['released_earnings'] = round((float)($esc['metrics']['released_earnings'] ?? 0), 2);

            $delivAgg = Database::fetch(
                "SELECT COUNT(*) AS tot_d, SUM(CASE WHEN status = 'VERIFIED' THEN 1 ELSE 0 END) AS ver_d
                 FROM deliverables
                 WHERE creator_id = ?",
                [$creatorId]
            );
            if ($delivAgg) {
                $totD = (int)($delivAgg['tot_d'] ?? 0);
                $verD = (int)($delivAgg['ver_d'] ?? 0);
                $summary['total_deliverables'] = $totD;
                $summary['verified_deliverables'] = $verD;
                $summary['verification_success_rate'] = $totD > 0 ? round(($verD / $totD) * 100, 1) : 0.0;
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorAnalyticsSummary error: " . $e->getMessage());
        }
        return $summary;
    }

    /**
     * Real MySQL analytics for Creator Overview Charts (Earnings, Collaborations, Applications)
     * supporting weekly, monthly, and yearly aggregation windows.
     */
    public static function getCreatorChartsData(int $creatorId, string $period = 'monthly'): array {
        $period = in_array($period, ['weekly', 'monthly', 'yearly'], true) ? $period : 'monthly';

        $labels = [];
        $bucketKeys = [];
        if ($period === 'weekly') {
            $cutoffSql = "DATE_SUB(CURDATE(), INTERVAL 6 DAY)";
            for ($i = 6; $i >= 0; $i--) {
                $ts = strtotime("-{$i} days");
                $bucketKeys[] = date('Y-m-d', $ts);
                $labels[] = date('M d', $ts);
            }
            $mysqlGroupExpr = "DATE_FORMAT(COALESCE(updated_at, created_at), '%Y-%m-%d')";
            $offerGroupExpr = "DATE_FORMAT(created_at, '%Y-%m-%d')";
        } elseif ($period === 'yearly') {
            $cutoffSql = "DATE_SUB(CURDATE(), INTERVAL 2 YEAR)";
            $currYear = (int)date('Y');
            for ($y = $currYear - 2; $y <= $currYear; $y++) {
                $bucketKeys[] = (string)$y;
                $labels[] = (string)$y;
            }
            $mysqlGroupExpr = "DATE_FORMAT(COALESCE(updated_at, created_at), '%Y')";
            $offerGroupExpr = "DATE_FORMAT(created_at, '%Y')";
        } else {
            $cutoffSql = "DATE_SUB(CURDATE(), INTERVAL 5 MONTH)";
            for ($i = 5; $i >= 0; $i--) {
                $ts = strtotime("first day of -{$i} months");
                $bucketKeys[] = date('Y-m', $ts);
                $labels[] = date('M Y', $ts);
            }
            $mysqlGroupExpr = "DATE_FORMAT(COALESCE(updated_at, created_at), '%Y-%m')";
            $offerGroupExpr = "DATE_FORMAT(created_at, '%Y-%m')";
        }

        $releasedSeries = array_fill(0, count($bucketKeys), 0.0);
        $pendingSeries = array_fill(0, count($bucketKeys), 0.0);
        $bucketIndex = array_flip($bucketKeys);

        $collabStats = ['active' => 0, 'completed' => 0, 'pending' => 0];
        $appStats = ['total' => 0, 'accepted' => 0, 'pending' => 0, 'rejected' => 0];
        $totals = ['released' => 0.0, 'pending' => 0.0];

        if (!Database::isConnected()) {
            return [
                'period' => $period,
                'earnings' => [
                    'labels' => $labels,
                    'released' => $releasedSeries,
                    'pending' => $pendingSeries,
                    'total_released' => 0.0,
                    'total_pending' => 0.0,
                ],
                'collaborations' => $collabStats,
                'applications' => $appStats,
            ];
        }

        try {
            $earningsRows = Database::query(
                "SELECT {$mysqlGroupExpr} AS bucket,
                        COALESCE(SUM(CASE WHEN status = 'SETTLED' THEN budget ELSE 0 END), 0) AS released_amt,
                        COALESCE(SUM(CASE WHEN status IN ('FUNDS_HELD','VERIFYING','READY_FOR_RELEASE','OFFERED','ACCEPTED','REVIEW_REQUIRED') THEN budget ELSE 0 END), 0) AS pending_amt
                 FROM campaigns
                 WHERE selected_creator_id = ?
                   AND COALESCE(updated_at, created_at) >= {$cutoffSql}
                 GROUP BY bucket",
                [$creatorId]
            );
            foreach ($earningsRows as $row) {
                $b = (string)($row['bucket'] ?? '');
                $rel = (float)($row['released_amt'] ?? 0);
                $pen = (float)($row['pending_amt'] ?? 0);
                $totals['released'] += $rel;
                $totals['pending'] += $pen;
                if (isset($bucketIndex[$b])) {
                    $idx = $bucketIndex[$b];
                    $releasedSeries[$idx] += $rel;
                    $pendingSeries[$idx] += $pen;
                }
            }

            $collabRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN status IN ('FUNDS_HELD','VERIFYING','ACCEPTED','REVIEW_REQUIRED') THEN 1 END) AS active_cnt,
                    COUNT(CASE WHEN status = 'SETTLED' THEN 1 END) AS completed_cnt,
                    COUNT(CASE WHEN status IN ('OFFERED','READY_FOR_RELEASE') THEN 1 END) AS pending_cnt
                 FROM campaigns
                 WHERE selected_creator_id = ?
                   AND COALESCE(updated_at, created_at) >= {$cutoffSql}",
                [$creatorId]
            );
            if ($collabRow) {
                $collabStats['active'] = (int)($collabRow['active_cnt'] ?? 0);
                $collabStats['completed'] = (int)($collabRow['completed_cnt'] ?? 0);
                $collabStats['pending'] = (int)($collabRow['pending_cnt'] ?? 0);
            }

            $appRow = Database::fetch(
                "SELECT
                    COUNT(*) AS total_cnt,
                    COUNT(CASE WHEN status = 'ACCEPTED' THEN 1 END) AS accepted_cnt,
                    COUNT(CASE WHEN status = 'PENDING' THEN 1 END) AS pending_cnt,
                    COUNT(CASE WHEN status IN ('REJECTED','DECLINED') THEN 1 END) AS rejected_cnt
                 FROM campaign_offers
                 WHERE creator_id = ? AND offer_type = 'APPLICATION'
                   AND created_at >= {$cutoffSql}",
                [$creatorId]
            );
            if ($appRow) {
                $appStats['total'] = (int)($appRow['total_cnt'] ?? 0);
                $appStats['accepted'] = (int)($appRow['accepted_cnt'] ?? 0);
                $appStats['pending'] = (int)($appRow['pending_cnt'] ?? 0);
                $appStats['rejected'] = (int)($appRow['rejected_cnt'] ?? 0);
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorChartsData MySQL error: " . $e->getMessage());
        }

        return [
            'period' => $period,
            'earnings' => [
                'labels' => $labels,
                'released' => $releasedSeries,
                'pending' => $pendingSeries,
                'total_released' => $totals['released'],
                'total_pending' => $totals['pending'],
            ],
            'collaborations' => $collabStats,
            'applications' => $appStats,
        ];
    }

    /**
     * Fetch collaborations strictly assigned to this Creator with brand identity and verification progress.
     */
    public static function getCreatorCollaborations(int $creatorId): array {
        if (!Database::isConnected()) {
            return array_values(array_filter(
                self::getCampaigns(),
                fn($c) => (int)($c['selected_creator_id'] ?? 0) === $creatorId
            ));
        }

        try {
            $rows = Database::query(
                "SELECT c.*,
                        b.name AS brand_name, b.avatar_url AS brand_avatar, b.handle AS brand_handle,
                        (SELECT d.content_url FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS content_url,
                        (SELECT d.status FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_status,
                        (SELECT COUNT(*) FROM verification_logs vl WHERE vl.campaign_id = c.id AND vl.status = 'VERIFIED') AS verified_checks,
                        (SELECT GREATEST(COUNT(*), 3) FROM verification_logs vl WHERE vl.campaign_id = c.id) AS total_checks,
                        EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status IN ('HELD','RELEASED')) AS has_escrow_ledger_deposit
                 FROM campaigns c
                 LEFT JOIN users b ON c.brand_id = b.id
                 WHERE (
                        (c.selected_creator_id = ? AND (c.status != 'OFFERED' OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED')))
                        OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED')
                       )
                 ORDER BY c.id DESC",
                [$creatorId, $creatorId, $creatorId, $creatorId, $creatorId]
            );
            foreach ($rows as &$r) {
                $passed = (int)($r['verified_checks'] ?? 0);
                $total = max(1, (int)($r['total_checks'] ?? 3));
                $r['verified_checks'] = $passed;
                $r['total_checks'] = $total;
                $r['progress_percentage'] = ($r['status'] === 'SETTLED' || $r['status'] === 'READY_FOR_RELEASE')
                    ? 100
                    : min(100, (int)round(($passed / $total) * 100));
                $msInfo = self::getCampaignMilestoneSummary((int)$r['id']);
                $r['milestones'] = $msInfo['milestones'];
                $r['milestone_summary'] = $msInfo;
                $r['retention_tracker'] = $msInfo['retention_tracker'];
                $r['days_to_deadline'] = !empty($r['deadline']) ? (int)ceil((strtotime($r['deadline'] . ' 23:59:59') - time()) / 86400) : null;
            }
            return $rows;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorCollaborations MySQL error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Active collaborations eligible for content URL submission by this Creator
     * (supports direct selection, accepted invitations/applications, and clean resubmission after Brand rejection).
     */
    public static function getCreatorEligibleDeliverableCampaigns(int $creatorId, bool $includeSubmitted = false): array {
        if (!Database::isConnected() || $creatorId <= 0) {
            return [];
        }
        self::ensureWorkflowSchemaEnhancements();
        try {
            $rows = Database::query(
                "SELECT c.id, c.title, c.platform, c.deliverable_type, c.budget, c.status, c.deadline,
                        c.retention_days, c.retention_hours, b.name AS brand_name, b.avatar_url AS brand_avatar
                 FROM campaigns c
                 LEFT JOIN users b ON c.brand_id = b.id
                 WHERE (
                        c.selected_creator_id = ?
                        OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED')
                       )
                   AND c.status NOT IN ('SETTLED','CANCELLED','REJECTED','DRAFT')
                   AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')
                 ORDER BY c.id DESC",
                [$creatorId, $creatorId]
            );
            $out = [];
            foreach ($rows as $r) {
                $cid = (int)$r['id'];
                $deliv = Database::fetch(
                    "SELECT id, content_url, status, link_status, brand_review_status, brand_review_notes, rejection_reason, submitted_at
                     FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1",
                    [$cid, $creatorId]
                );
                $br = $deliv ? strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING')) : '';
                $dlSt = $deliv ? strtoupper((string)($deliv['status'] ?? 'PENDING')) : '';
                $lkSt = $deliv ? strtoupper((string)($deliv['link_status'] ?? 'PENDING')) : '';
                $linkFailed = $deliv && ($dlSt === 'FAILED' || in_array($lkSt, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true));
                $needsResubmit = $deliv && (in_array($br, ['REJECTED', 'REVISION_REQUESTED'], true) || $linkFailed);
                $canSubmit = !$deliv || $needsResubmit;

                if (!$includeSubmitted && !$canSubmit) {
                    continue;
                }

                $msInfo = self::getCampaignMilestoneSummary($cid);
                $nextMs = $msInfo['next_milestone'] ?? null;
                $r['existing_deliverable_id'] = $deliv ? (int)$deliv['id'] : 0;
                $r['existing_content_url'] = $deliv ? (string)($deliv['content_url'] ?? '') : '';
                $r['existing_deliverable_status'] = $dlSt;
                $r['existing_link_status'] = $lkSt;
                $r['existing_review_status'] = $br;
                $r['existing_review_notes'] = $deliv ? (string)($deliv['brand_review_notes'] ?? '') : '';
                $r['existing_rejection_reason'] = $deliv ? (string)($deliv['rejection_reason'] ?? '') : '';
                $r['can_submit'] = $canSubmit;
                $r['needs_resubmit'] = $needsResubmit;
                $r['current_milestone_label'] = $nextMs
                    ? ("Stage {$nextMs['milestone_order']} — {$nextMs['title']} (" . (float)$nextMs['percentage'] . '%)')
                    : 'All Stages Released';
                $out[] = $r;
            }
            return $out;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorEligibleDeliverableCampaigns error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Creator-owned submission history joined with campaign and verification log status.
     */
    public static function getCreatorDeliverablesHistory(int $creatorId): array {
        if (!Database::isConnected()) {
            return [];
        }
        self::ensureWorkflowSchemaEnhancements();
        try {
            return Database::query(
                "SELECT d.id, d.campaign_id, d.creator_id, d.content_url, d.canonical_url,
                        d.platform, d.submitted_at, d.verification_due_at, d.verification_completed_at,
                        d.current_check_count, d.required_check_count, d.status AS deliverable_status,
                        d.brand_review_status, d.brand_review_notes, d.rejection_reason, d.reviewed_at,
                        d.link_status, d.link_http_code, d.link_last_checked_at, d.link_verification_summary,
                        d.capture_status, d.capture_outcome, d.capture_reason, d.retention_status, d.notes,
                        c.title AS campaign_title, c.budget, c.status AS campaign_status, c.deadline, c.retention_hours,
                        b.name AS brand_name, b.avatar_url AS brand_avatar,
                        (SELECT COUNT(*) FROM verification_logs vl WHERE vl.deliverable_id = d.id AND vl.status = 'VERIFIED') AS passed_checks,
                        (SELECT COUNT(*) FROM content_snapshots cs WHERE cs.deliverable_id = d.id AND cs.capture_status = 'CAPTURED') AS captured_snapshots_count
                 FROM deliverables d
                 JOIN campaigns c ON d.campaign_id = c.id
                 LEFT JOIN users b ON c.brand_id = b.id
                 WHERE d.creator_id = ?
                 ORDER BY d.id DESC",
                [$creatorId]
            );
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorDeliverablesHistory MySQL error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Map raw deliverable verification state to clean Creator-facing submission & review statuses
     * without exposing internal SSRF telemetry, IP addresses, or retention verification internals.
     */
    public static function mapCreatorSubmissionStatus(array $deliv): array {
        $sys = strtoupper((string)($deliv['deliverable_status'] ?? $deliv['status'] ?? 'PENDING'));
        $lv = strtoupper((string)($deliv['link_status'] ?? 'PENDING'));
        $br = strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'));

        $reviewMap = match ($br) {
            'APPROVED' => ['label' => 'Approved by Brand', 'badge' => 'accepted'],
            'REJECTED' => ['label' => 'Rejected by Brand', 'badge' => 'rejected'],
            'REVISION_REQUESTED' => ['label' => 'Corrections Requested', 'badge' => 'rejected'],
            default => ['label' => 'Content Submitted — Awaiting Brand Review', 'badge' => 'pending'],
        };

        if ($br === 'APPROVED') {
            $subStatus = ['label' => 'Approved by Brand', 'badge' => 'accepted', 'filter' => 'approved'];
        } elseif ($br === 'REJECTED') {
            $subStatus = ['label' => 'Rejected by Brand', 'badge' => 'rejected', 'filter' => 'rejected'];
        } elseif ($br === 'REVISION_REQUESTED') {
            $subStatus = ['label' => 'Corrections Requested', 'badge' => 'rejected', 'filter' => 'rejected'];
        } elseif ($sys === 'FAILED' || in_array($lv, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true)) {
            $subStatus = ['label' => 'Verification Failed', 'badge' => 'rejected', 'filter' => 'failed'];
        } else {
            $subStatus = ['label' => 'Content Submitted — Awaiting Brand Review', 'badge' => 'pending', 'filter' => 'submitted'];
        }

        return [
            'submission_status' => $subStatus['label'],
            'submission_badge' => $subStatus['badge'],
            'submission_filter' => $subStatus['filter'],
            'brand_review_status' => $reviewMap['label'],
            'brand_review_badge' => $reviewMap['badge'],
        ];
    }

    /**
     * Strict ownership + duplicate-safe deliverable submission wrapper for Creator UI.
     */
    /**
     * Detect supported image/video MIME type reliably even if PHP fileinfo extension is disabled.
     */
    public static function detectAllowedMediaMime(string $filePath): string {
        if ($filePath === '' || !is_file($filePath)) {
            return '';
        }
        $imgInfo = @getimagesize($filePath);
        $imgMime = strtolower((string)($imgInfo['mime'] ?? ''));
        if (in_array($imgMime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return $imgMime;
        }
        $fh = @fopen($filePath, 'rb');
        $head = $fh ? (string)@fread($fh, 32) : '';
        if ($fh) @fclose($fh);
        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
            return 'video/mp4';
        }
        if (strlen($head) >= 4 && substr($head, 0, 4) === "\x1A\x45\xDF\xA3") {
            return 'video/webm';
        }
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            $fMime = $finfo ? strtolower((string)@finfo_file($finfo, $filePath)) : '';
            if ($finfo) @finfo_close($finfo);
            if (in_array($fMime, ['image/png', 'image/jpeg', 'image/webp', 'video/mp4', 'video/webm'], true)) {
                return $fMime;
            }
        }
        return '';
    }

    /**
     * Save creator-uploaded deliverable media (PNG/JPG/WEBP/MP4/WEBM) safely in uploads/evidence without fabricating screenshots.
     */
    public static function saveUploadedDeliverableMedia(int $deliverableId, array $file, int $creatorId): array {
        if (!Database::isConnected() || $deliverableId <= 0 || empty($file['tmp_name']) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['success' => false, 'skipped' => true, 'error' => 'No media uploaded.'];
        }
        if ((int)($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => 'Uploaded media failed transfer. Please retry with a file under 15 MB.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 15 * 1024 * 1024) {
            return ['success' => false, 'error' => 'Uploaded media must be under 15 MB.'];
        }
        $tmp = (string)$file['tmp_name'];
        $mime = self::detectAllowedMediaMime($tmp);
        $extMap = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
        ];
        if (!isset($extMap[$mime])) {
            return ['success' => false, 'error' => 'Unsupported media format. Upload PNG, JPG, WEBP, MP4, or WEBM.'];
        }
        $row = Database::fetch("SELECT id, creator_id FROM deliverables WHERE id = ? AND creator_id = ? LIMIT 1", [$deliverableId, $creatorId]);
        if (!$row) {
            return ['success' => false, 'error' => 'Unauthorized deliverable reference for media upload.'];
        }
        $evidenceDir = __DIR__ . '/../uploads/evidence';
        if (!is_dir($evidenceDir)) {
            @mkdir($evidenceDir, 0750, true);
        }
        $safeName = 'media_d' . $deliverableId . '_' . bin2hex(random_bytes(5)) . '.' . $extMap[$mime];
        $dest = (realpath($evidenceDir) ?: $evidenceDir) . DIRECTORY_SEPARATOR . $safeName;
        $moved = @move_uploaded_file($tmp, $dest);
        if (!$moved && is_file($tmp)) {
            $moved = @copy($tmp, $dest);
        }
        if (!$moved || !is_file($dest)) {
            return ['success' => false, 'error' => 'Could not store uploaded media on server.'];
        }
        self::ensureWorkflowSchemaEnhancements();
        Database::execute(
            "UPDATE deliverables SET uploaded_media_file = ?, uploaded_media_mime = ? WHERE id = ?",
            [$safeName, $mime, $deliverableId]
        );
        return ['success' => true, 'filename' => $safeName, 'mime' => $mime];
    }

    /**
     * Brand escalates a suspicious or altered deliverable to Admin Review, holding final escrow payout.
     */
    public static function flagDeliverableForAdminReview(int $deliverableId, int $brandId, string $reason = ''): array {
        if (!Database::isConnected() || $deliverableId <= 0 || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid deliverable required.'];
        }
        self::ensureWorkflowSchemaEnhancements();
        $cleanReason = trim($reason);
        if (strlen($cleanReason) < 5) {
            return ['success' => false, 'error' => 'Please enter a short reason (at least 5 characters) when flagging for Admin review.'];
        }
        $row = Database::fetch(
            "SELECT d.*, c.title AS campaign_title, c.brand_id, b.name AS brand_name, cr.name AS creator_name
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             INNER JOIN users b ON c.brand_id = b.id
             INNER JOIN users cr ON d.creator_id = cr.id
             WHERE d.id = ? AND c.brand_id = ? LIMIT 1",
            [$deliverableId, $brandId]
        );
        if (!$row) {
            return ['success' => false, 'error' => 'Deliverable not found or access denied.'];
        }
        $campId = (int)$row['campaign_id'];
        $collabId = !empty($row['collaboration_id']) ? (int)$row['collaboration_id'] : self::resolveCollaborationId($campId, (int)$row['creator_id']);
        $hist = json_decode((string)($row['revision_history'] ?? '[]'), true);
        if (!is_array($hist)) $hist = [];
        $hist[] = [
            'event' => 'FLAGGED_FOR_ADMIN_REVIEW',
            'actor' => (string)($row['brand_name'] ?? 'Brand'),
            'reason' => $cleanReason,
            'at' => date('Y-m-d H:i:s'),
        ];
        Database::execute(
            "UPDATE deliverables SET status = 'FLAGGED', retention_status = IF(retention_status = 'RETAINED', 'UNAVAILABLE', retention_status), notes = ?, revision_history = ? WHERE id = ?",
            [substr('Flagged by Brand for Admin Review: ' . $cleanReason, 0, 500), json_encode($hist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $deliverableId]
        );
        Database::execute(
            "UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ? AND status NOT IN ('SETTLED', 'CANCELLED')",
            [$campId]
        );
        self::syncCampaignMilestoneStatuses($campId);
        self::notifyAdmins(
            'Deliverable Flagged for Admin Review',
            "{$row['brand_name']} flagged deliverable #{$deliverableId} on '{$row['campaign_title']}' for manual admin inspection. Reason: {$cleanReason}",
            'verification',
            "admin.php?tab=verification&campaign_id={$campId}",
            $campId,
            $collabId,
            'flag_adm_d' . $deliverableId . '_' . substr(md5($cleanReason), 0, 10)
        );
        self::insertNotificationSafe(
            (int)$row['creator_id'],
            'Deliverable Under Admin Review',
            "{$row['brand_name']} escalated your submission on '{$row['campaign_title']}' for Admin review. Reason: {$cleanReason}",
            'verification',
            "campaigns/view.php?id={$campId}",
            $campId,
            $collabId,
            'flag_cr_d' . $deliverableId . '_' . substr(md5($cleanReason), 0, 10)
        );
        self::addAuditLog('deliverable', $campId, 'DELIVERABLE_FLAGGED_ADMIN_REVIEW', "Deliverable #{$deliverableId} flagged by Brand: {$cleanReason}", $brandId);
        return ['success' => true, 'deliverable_id' => $deliverableId, 'campaign_id' => $campId];
    }

    public static function submitCreatorDeliverable(int $creatorId, int $campaignId, string $contentUrl, string $selectedPlatform = '', string $submissionNote = '', ?array $uploadedMediaFile = null): array {
        $contentUrl = trim($contentUrl);
        $selectedPlatform = strtolower(trim($selectedPlatform));
        $submissionNote = trim($submissionNote);
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Please select a valid collaboration campaign.'];
        }
        if ($contentUrl === '' || !filter_var($contentUrl, FILTER_VALIDATE_URL)) {
            return ['success' => false, 'error' => 'Please enter a valid content URL starting with https://'];
        }
        $scheme = strtolower((string)parse_url($contentUrl, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($contentUrl, PHP_URL_HOST));
        $allowedHosts = [
            'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be',
            'instagram.com', 'www.instagram.com',
            'tiktok.com', 'www.tiktok.com',
            'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch',
            'x.com', 'www.x.com', 'twitter.com', 'www.twitter.com',
            'linkedin.com', 'www.linkedin.com',
        ];
        if ($scheme !== 'https' || !in_array($host, $allowedHosts, true)) {
            return ['success' => false, 'error' => 'URL must use HTTPS from YouTube, Instagram, TikTok, Facebook, X, or LinkedIn.'];
        }

        $platformHostsMap = [
            'youtube' => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'],
            'instagram' => ['instagram.com', 'www.instagram.com'],
            'tiktok' => ['tiktok.com', 'www.tiktok.com'],
            'facebook' => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch'],
            'x' => ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com'],
            'linkedin' => ['linkedin.com', 'www.linkedin.com'],
        ];
        if ($selectedPlatform !== '') {
            if (!isset($platformHostsMap[$selectedPlatform])) {
                return ['success' => false, 'error' => 'Please choose a supported social media platform.'];
            }
            if (!in_array($host, $platformHostsMap[$selectedPlatform], true)) {
                $platLabel = $selectedPlatform === 'x' ? 'X' : ($selectedPlatform === 'youtube' ? 'YouTube' : ($selectedPlatform === 'tiktok' ? 'TikTok' : ($selectedPlatform === 'linkedin' ? 'LinkedIn' : ucfirst($selectedPlatform))));
                return ['success' => false, 'error' => "Submitted URL does not match the selected platform ({$platLabel})."];
            }
        }

        if (Database::isConnected()) {
            self::ensureWorkflowSchemaEnhancements();
            $camp = Database::fetch(
                "SELECT id, selected_creator_id, status FROM campaigns WHERE id = ?",
                [$campaignId]
            );
            $hasAcceptedOffer = $camp && ((int)($camp['selected_creator_id'] ?? 0) === $creatorId || (bool)Database::fetch(
                "SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND status = 'ACCEPTED' LIMIT 1",
                [$campaignId, $creatorId]
            ));
            if (!$camp || !$hasAcceptedOffer) {
                return ['success' => false, 'error' => 'Access denied: you are not assigned to this campaign.'];
            }
            if (in_array(strtoupper((string)$camp['status']), ['SETTLED', 'CANCELLED', 'REJECTED', 'DRAFT'], true)) {
                return ['success' => false, 'error' => 'This campaign is settled or closed and no longer accepts deliverables.'];
            }
            $hasActiveEscrow = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
            if (!$hasActiveEscrow) {
                return ['success' => false, 'error' => 'Deliverable submission unlocks as soon as the brand completes escrow funding.'];
            }
            $existing = Database::fetch(
                "SELECT id, status, link_status, brand_review_status FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1",
                [$campaignId, $creatorId]
            );
            if ($existing) {
                $brSt = strtoupper((string)($existing['brand_review_status'] ?? 'PENDING'));
                $dlSt = strtoupper((string)($existing['status'] ?? 'PENDING'));
                $lkSt = strtoupper((string)($existing['link_status'] ?? 'PENDING'));
                $canResubmit = in_array($brSt, ['REJECTED', 'REVISION_REQUESTED'], true)
                    || $dlSt === 'FAILED'
                    || in_array($lkSt, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true);
                if (!$canResubmit) {
                    return ['success' => false, 'error' => 'Content is already submitted and awaiting brand review or already approved.'];
                }
            }
        }

        $log = self::submitDeliverable($campaignId, $contentUrl, $creatorId, $selectedPlatform, $submissionNote);
        if (!empty($log) && !empty($log['deliverable_id']) && !empty($uploadedMediaFile) && !empty($uploadedMediaFile['tmp_name'])) {
            self::saveUploadedDeliverableMedia((int)$log['deliverable_id'], $uploadedMediaFile, $creatorId);
        }
        return [
            'success' => !empty($log),
            'message' => !empty($log) ? 'Content Submitted — Awaiting Brand Review' : 'Failed to submit content URL.',
            'log' => $log,
        ];
    }

    /**
     * Map milestone/settlement metadata to a clean Creator-facing Payment Stage label for withdrawals.
     */
    public static function mapWithdrawalPaymentStage(?string $conditionCode, ?int $milestoneOrder = null, string $settlementScope = 'MILESTONE'): string {
        $cond = strtoupper(trim((string)$conditionCode));
        if (strtoupper(trim($settlementScope)) === 'FULL' && $cond === '') {
            return 'Second / Final Payment';
        }
        return match ($cond) {
            'CONTENT_APPROVED' => 'First Payment',
            'RETENTION_COMPLETED' => 'Second Payment',
            'APPLICATION_APPROVED' => 'Advance (Stage 1)',
            default => ($milestoneOrder && $milestoneOrder > 0) ? ('Stage #' . $milestoneOrder) : 'Released Payout',
        };
    }

    /**
     * Authoritative creator wallet, withdrawal metrics, unwithdrawn settlement breakdown, and withdrawal history.
     */
    public static function getCreatorWithdrawalSummary(int $creatorId): array {
        $summary = [
            'available_for_withdrawal' => 0.0,
            'pending_locked_earnings' => 0.0,
            'total_amount_earned' => 0.0,
            'total_amount_withdrawn' => 0.0,
            'pending_escrow_amount' => 0.0,
            'locked_items' => [],
            'unwithdrawn_items' => [],
            'withdrawals' => [],
        ];
        if (!Database::isConnected() || $creatorId <= 0) {
            return $summary;
        }
        self::ensureWorkflowSchemaEnhancements();
        try {
            $uRow = Database::fetch("SELECT simulated_balance FROM users WHERE id = ? AND role = 'creator' LIMIT 1", [$creatorId]);
            $availBal = round(max(0.0, (float)($uRow['simulated_balance'] ?? 0.0)), 2);

            $lockedAgg = Database::fetch(
                "SELECT COALESCE(SUM(settled_amount), 0) AS total_locked FROM settlements WHERE creator_id = ? AND withdrawal_status = 'LOCKED'",
                [$creatorId]
            );
            $settAgg = Database::fetch(
                "SELECT COALESCE(SUM(settled_amount), 0) AS total_earned FROM settlements WHERE creator_id = ?",
                [$creatorId]
            );
            $wdAgg = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS total_withdrawn FROM creator_withdrawals WHERE creator_id = ? AND status = 'COMPLETED'",
                [$creatorId]
            );

            $heldRows = Database::query(
                "SELECT c.id, c.budget,
                        COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS ms_released
                 FROM campaigns c
                 WHERE (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))
                   AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')",
                [$creatorId, $creatorId]
            );
            $pendingEscrow = 0.0;
            foreach ($heldRows as $hr) {
                $pendingEscrow += max(0.0, round((float)$hr['budget'] - (float)$hr['ms_released'], 2));
            }

            $settRows = Database::query(
                "SELECT s.id AS settlement_id, s.campaign_id, s.milestone_id, s.settlement_scope, s.settled_amount, s.withdrawal_status, s.settled_at,
                        c.title AS campaign_title, cm.milestone_order, cm.condition_code,
                        COALESCE((SELECT SUM(cw.amount) FROM creator_withdrawals cw WHERE cw.settlement_id = s.id AND cw.status = 'COMPLETED'), 0) AS withdrawn_amt
                 FROM settlements s
                 LEFT JOIN campaigns c ON s.campaign_id = c.id
                 LEFT JOIN campaign_milestones cm ON s.milestone_id = cm.id
                 WHERE s.creator_id = ?
                 ORDER BY s.id ASC",
                [$creatorId]
            );
            $unwithdrawnItems = [];
            $lockedItems = [];
            foreach ($settRows as $sr) {
                $rem = round(max(0.0, (float)$sr['settled_amount'] - (float)$sr['withdrawn_amt']), 2);
                $isLocked = strtoupper((string)($sr['withdrawal_status'] ?? 'AVAILABLE')) === 'LOCKED';
                if ($isLocked) {
                    $lockedItems[] = [
                        'settlement_id' => (int)$sr['settlement_id'],
                        'campaign_id' => !empty($sr['campaign_id']) ? (int)$sr['campaign_id'] : null,
                        'campaign_title' => (string)($sr['campaign_title'] ?: ('Campaign #' . (int)$sr['campaign_id'])),
                        'milestone_id' => !empty($sr['milestone_id']) ? (int)$sr['milestone_id'] : null,
                        'payment_stage' => 'First Payment – Locked',
                        'settled_amount' => round((float)$sr['settled_amount'], 2),
                        'settled_at' => (string)($sr['settled_at'] ?? ''),
                    ];
                } elseif ($rem > 0.009) {
                    $unwithdrawnItems[] = [
                        'settlement_id' => (int)$sr['settlement_id'],
                        'campaign_id' => !empty($sr['campaign_id']) ? (int)$sr['campaign_id'] : null,
                        'campaign_title' => (string)($sr['campaign_title'] ?: ('Campaign #' . (int)$sr['campaign_id'])),
                        'milestone_id' => !empty($sr['milestone_id']) ? (int)$sr['milestone_id'] : null,
                        'payment_stage' => self::mapWithdrawalPaymentStage($sr['condition_code'] ?? null, !empty($sr['milestone_order']) ? (int)$sr['milestone_order'] : null, (string)($sr['settlement_scope'] ?? 'MILESTONE')),
                        'settled_amount' => round((float)$sr['settled_amount'], 2),
                        'remaining_unwithdrawn' => $rem,
                        'settled_at' => (string)($sr['settled_at'] ?? ''),
                    ];
                }
            }

            $withdrawals = Database::query(
                "SELECT cw.*, COALESCE(c.title, 'Creator Wallet Balance') AS campaign_name
                 FROM creator_withdrawals cw
                 LEFT JOIN campaigns c ON cw.campaign_id = c.id
                 WHERE cw.creator_id = ?
                 ORDER BY cw.id DESC",
                [$creatorId]
            );

            $summary['available_for_withdrawal'] = $availBal;
            $summary['pending_locked_earnings'] = round(max(0.0, (float)($lockedAgg['total_locked'] ?? 0.0)), 2);
            $summary['total_amount_earned'] = round((float)($settAgg['total_earned'] ?? 0.0), 2);
            $summary['total_amount_withdrawn'] = round((float)($wdAgg['total_withdrawn'] ?? 0.0), 2);
            $summary['pending_escrow_amount'] = round($pendingEscrow, 2);
            $summary['locked_items'] = $lockedItems;
            $summary['unwithdrawn_items'] = $unwithdrawnItems;
            $summary['withdrawals'] = $withdrawals;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getCreatorWithdrawalSummary error: ' . $e->getMessage());
        }
        return $summary;
    }

    /**
     * Atomically withdraw released creator funds using row locking and idempotency checks.
     * Never allows withdrawing unreleased escrow, negative/zero balances, excess amounts, or cross-creator funds.
     */
    public static function processCreatorWithdrawal(int $creatorId, float $requestedAmount, string $idempotencyKey = '', string $payoutMethod = 'SIMULATED_WALLET', int $bankAccountId = 0): array {
        if (!Database::isConnected() || $creatorId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid creator account required.'];
        }
        self::ensureWorkflowSchemaEnhancements();
        $cleanIdem = trim($idempotencyKey);
        if ($cleanIdem === '') {
            $cleanIdem = 'wd_' . $creatorId . '_' . bin2hex(random_bytes(8));
        }
        $cleanMethod = in_array(strtoupper(trim($payoutMethod)), ['SIMULATED_WALLET', 'UPI_SIMULATED', 'BANK_TRANSFER_SIMULATED'], true)
            ? strtoupper(trim($payoutMethod))
            : 'SIMULATED_WALLET';
        $amount = round($requestedAmount, 2);

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            // Lock creator account row strictly by ID & role
            $creatorRow = Database::fetch(
                "SELECT id, name, role, status, simulated_balance FROM users WHERE id = ? FOR UPDATE",
                [$creatorId]
            );
            if (!$creatorRow || strtolower((string)($creatorRow['role'] ?? '')) !== 'creator') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized: Only valid Creator accounts can withdraw creator earnings.'];
            }
            if (strtoupper((string)($creatorRow['status'] ?? 'ACTIVE')) === 'SUSPENDED') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Account suspended: withdrawals are disabled for suspended accounts.'];
            }

            // Resolve saved bank account ownership strictly when specified (or link primary account if present)
            $selectedBankId = null;
            $bankSummary = null;
            if ($bankAccountId > 0) {
                $bankRow = Database::fetch(
                    "SELECT id, bank_name, account_masked FROM user_bank_accounts WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
                    [$bankAccountId, $creatorId]
                );
                if (!$bankRow) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Unauthorized or invalid bank account selected for withdrawal.'];
                }
                $selectedBankId = (int)$bankRow['id'];
                $bankSummary = $bankRow['bank_name'] . ' • ' . $bankRow['account_masked'];
                $cleanMethod = 'BANK_TRANSFER_SIMULATED';
            } else {
                $primaryBank = Database::fetch(
                    "SELECT id, bank_name, account_masked FROM user_bank_accounts WHERE user_id = ? ORDER BY is_primary DESC, id DESC LIMIT 1 FOR UPDATE",
                    [$creatorId]
                );
                if ($primaryBank) {
                    $selectedBankId = (int)$primaryBank['id'];
                    $bankSummary = $primaryBank['bank_name'] . ' • ' . $primaryBank['account_masked'];
                }
            }

            // Block duplicate submissions sharing an idempotency token
            $dupRow = Database::fetch(
                "SELECT id, reference_code FROM creator_withdrawals WHERE idempotency_key = ? LIMIT 1 FOR UPDATE",
                [$cleanIdem]
            );
            if ($dupRow) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate withdrawal blocked: This request has already been processed (Ref: ' . $dupRow['reference_code'] . ').'];
            }

            $availBal = round(max(0.0, (float)($creatorRow['simulated_balance'] ?? 0.0)), 2);
            $lockedRow = Database::fetch(
                "SELECT COALESCE(SUM(settled_amount), 0) AS locked_sum FROM settlements WHERE creator_id = ? AND withdrawal_status = 'LOCKED'",
                [$creatorId]
            );
            $lockedBal = round(max(0.0, (float)($lockedRow['locked_sum'] ?? 0.0)), 2);
            if ($availBal <= 0.0) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                if ($lockedBal > 0.0) {
                    return ['success' => false, 'error' => 'Locked – Awaiting Content Approval: Your first payment (' . formatINR($lockedBal) . ') is secured and will become available for withdrawal after your submitted content is approved by the Brand.'];
                }
                return ['success' => false, 'error' => 'No amount available for withdrawal.'];
            }
            if ($amount <= 0.0) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Please enter a valid withdrawal amount greater than ₹0.00.'];
            }
            if ($amount > $availBal + 0.001) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                $lockMsg = $lockedBal > 0.0 ? ' (' . formatINR($lockedBal) . ' remains locked awaiting content approval).' : '.';
                return ['success' => false, 'error' => 'Withdrawal amount (' . formatINR($amount) . ') exceeds your Available for Withdrawal balance (' . formatINR($availBal) . ')' . $lockMsg];
            }
            $amount = min($amount, $availBal);

            // Lock unwithdrawn released settlements strictly belonging to this creator (excluding LOCKED Stage 1 earnings)
            $settRows = Database::query(
                "SELECT s.id AS settlement_id, s.campaign_id, s.milestone_id, s.settlement_scope, s.settled_amount,
                        c.title AS campaign_title, cm.milestone_order, cm.condition_code
                 FROM settlements s
                 LEFT JOIN campaigns c ON s.campaign_id = c.id
                 LEFT JOIN campaign_milestones cm ON s.milestone_id = cm.id
                 WHERE s.creator_id = ? AND COALESCE(s.withdrawal_status, 'AVAILABLE') = 'AVAILABLE'
                 ORDER BY s.id ASC FOR UPDATE",
                [$creatorId]
            );

            $remainingToAllocate = $amount;
            $batchRef = 'WD-' . str_pad((string)$creatorId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
            $createdEntries = [];
            $partIdx = 0;

            foreach ($settRows as $sr) {
                if ($remainingToAllocate <= 0.009) {
                    break;
                }
                $sid = (int)$sr['settlement_id'];
                $prevWd = (float)(Database::fetch(
                    "SELECT COALESCE(SUM(amount), 0) AS wsum FROM creator_withdrawals WHERE settlement_id = ? AND status = 'COMPLETED'",
                    [$sid]
                )['wsum'] ?? 0.0);
                $remSett = round(max(0.0, (float)$sr['settled_amount'] - $prevWd), 2);
                if ($remSett <= 0.009) {
                    continue;
                }

                $take = round(min($remainingToAllocate, $remSett), 2);
                $remainingToAllocate = round(max(0.0, $remainingToAllocate - $take), 2);
                $partIdx++;
                $rowRef = $partIdx === 1 ? $batchRef : ($batchRef . '-P' . $partIdx);
                $rowIdem = $partIdx === 1 ? $cleanIdem : ($cleanIdem . '_p' . $partIdx);
                $stageLbl = self::mapWithdrawalPaymentStage(
                    $sr['condition_code'] ?? null,
                    !empty($sr['milestone_order']) ? (int)$sr['milestone_order'] : null,
                    (string)($sr['settlement_scope'] ?? 'MILESTONE')
                );
                $campTitle = (string)($sr['campaign_title'] ?: ('Campaign #' . (int)$sr['campaign_id']));
                $noteTxt = "Simulated creator withdrawal ({$stageLbl}) for '{$campTitle}'";

                Database::execute(
                    "INSERT INTO creator_withdrawals
                     (creator_id, campaign_id, settlement_id, milestone_id, bank_account_id, payment_stage, amount, reference_code, idempotency_key, payout_method, bank_summary, status, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?)",
                    [
                        $creatorId,
                        !empty($sr['campaign_id']) ? (int)$sr['campaign_id'] : null,
                        $sid,
                        !empty($sr['milestone_id']) ? (int)$sr['milestone_id'] : null,
                        $selectedBankId,
                        $stageLbl,
                        $take,
                        $rowRef,
                        $rowIdem,
                        $cleanMethod,
                        $bankSummary,
                        substr($noteTxt, 0, 250),
                    ]
                );
                $createdEntries[] = [
                    'id' => (int)Database::lastInsertId(),
                    'campaign_id' => !empty($sr['campaign_id']) ? (int)$sr['campaign_id'] : null,
                    'campaign_name' => $campTitle,
                    'payment_stage' => $stageLbl,
                    'amount' => $take,
                    'reference_code' => $rowRef,
                    'status' => 'COMPLETED',
                ];
            }

            // If pre-existing wallet balance exceeded tracked settlements, record remaining portion cleanly
            if ($remainingToAllocate > 0.009) {
                $partIdx++;
                $rowRef = $partIdx === 1 ? $batchRef : ($batchRef . '-P' . $partIdx);
                $rowIdem = $partIdx === 1 ? $cleanIdem : ($cleanIdem . '_p' . $partIdx);
                Database::execute(
                    "INSERT INTO creator_withdrawals
                     (creator_id, campaign_id, settlement_id, milestone_id, bank_account_id, payment_stage, amount, reference_code, idempotency_key, payout_method, bank_summary, status, notes)
                     VALUES (?, NULL, NULL, NULL, ?, 'Creator Wallet Balance', ?, ?, ?, ?, ?, 'COMPLETED', ?)",
                    [
                        $creatorId,
                        $selectedBankId,
                        $remainingToAllocate,
                        $rowRef,
                        $rowIdem,
                        $cleanMethod,
                        $bankSummary,
                        'Simulated withdrawal from creator available wallet balance.',
                    ]
                );
                $createdEntries[] = [
                    'id' => (int)Database::lastInsertId(),
                    'campaign_id' => null,
                    'campaign_name' => 'Creator Wallet Balance',
                    'payment_stage' => 'Creator Wallet Balance',
                    'amount' => $remainingToAllocate,
                    'reference_code' => $rowRef,
                    'status' => 'COMPLETED',
                ];
            }

            // Deduct strictly within the same locked transaction
            Database::execute(
                "UPDATE users SET simulated_balance = ROUND(GREATEST(0, simulated_balance - ?), 2) WHERE id = ?",
                [$amount, $creatorId]
            );
            $newAvail = round(max(0.0, (float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? ($availBal - $amount))), 2);

            WalletBankService::recordTransactionInTx([
                'user_id' => $creatorId,
                'campaign_id' => $createdEntries[0]['campaign_id'] ?? null,
                'bank_account_id' => $selectedBankId,
                'related_withdrawal_id' => $createdEntries[0]['id'] ?? null,
                'reference_code' => $batchRef,
                'idempotency_key' => 'wt_wd_' . $cleanIdem,
                'transaction_type' => 'BANK_WITHDRAWAL',
                'direction' => 'DEBIT',
                'amount' => $amount,
                'balance_after' => $newAvail,
                'payment_method' => $cleanMethod,
                'bank_masked' => $bankSummary,
                'status' => 'COMPLETED',
                'notes' => 'Simulated creator withdrawal' . ($bankSummary ? " to {$bankSummary}" : ''),
            ]);

            self::insertNotificationSafe(
                $creatorId,
                'Withdrawal Successful',
                formatINR($amount) . " has been withdrawn from your Available for Withdrawal balance" . ($bankSummary ? " to {$bankSummary}" : "") . " (Ref: {$batchRef}). Remaining withdrawable balance: " . formatINR($newAvail) . ".",
                'settlement',
                'escrow.php#crt-withdrawal-section',
                $createdEntries[0]['campaign_id'] ?? null,
                null,
                'wd_' . $cleanIdem
            );

            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('settlement', ?, 'CREATOR_WITHDRAWAL_COMPLETED', ?, ?, ?)",
                [
                    (int)($createdEntries[0]['campaign_id'] ?? $creatorId),
                    "Creator #{$creatorId} withdrew " . formatINR($amount) . " (Ref: {$batchRef}, Method: {$cleanMethod}" . ($bankSummary ? ", Bank: {$bankSummary}" : "") . "). Remaining balance: " . formatINR($newAvail),
                    $creatorId,
                    self::getClientIp(),
                ]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'amount' => $amount,
                'remaining_balance' => $newAvail,
                'reference_code' => $batchRef,
                'entries' => $createdEntries,
                'message' => formatINR($amount) . " withdrawn successfully (Ref: {$batchRef}).",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                return ['success' => false, 'error' => 'Duplicate withdrawal request blocked.'];
            }
            error_log('[CreatorTrust] processCreatorWithdrawal error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to process withdrawal right now. Please try again.'];
        }
    }

    /**
     * Strictly scoped simulated escrow metrics and transactions for one Creator.
     */
    public static function getCreatorEscrowData(int $creatorId): array {
        $metrics = [
            'released_earnings' => 0.0,
            'held_in_escrow' => 0.0,
            'pending_clearance' => 0.0,
            'total_contract_value' => 0.0,
            'transaction_count' => 0,
        ];
        $transactions = [];

        if (!Database::isConnected()) {
            return ['metrics' => $metrics, 'transactions' => $transactions];
        }

        try {
            $settAgg = Database::fetch(
                "SELECT COUNT(*) AS settled_cnt, COALESCE(SUM(settled_amount), 0) AS settled_net FROM settlements WHERE creator_id = ?",
                [$creatorId]
            );
            $heldRows = Database::query(
                "SELECT c.id, c.budget,
                        COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS ms_released
                 FROM campaigns c
                 WHERE (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))
                   AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')",
                [$creatorId, $creatorId]
            );
            $heldEscrowNet = 0.0;
            foreach ($heldRows as $hr) {
                $heldEscrowNet += max(0.0, round((float)$hr['budget'] - (float)$hr['ms_released'], 2));
            }
            $pendRow = Database::fetch(
                "SELECT COALESCE(SUM(c.budget), 0) AS pending_amt, COALESCE(SUM(c.budget), 0) AS tot_val
                 FROM campaigns c
                 WHERE (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))
                   AND c.status IN ('ACCEPTED','AWAITING_PAYMENT','READY_FOR_RELEASE','REVIEW_REQUIRED')
                   AND NOT EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')",
                [$creatorId, $creatorId]
            );
            $totValRow = Database::fetch(
                "SELECT COALESCE(SUM(c.budget), 0) AS tot_val
                 FROM campaigns c
                 WHERE (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))
                   AND c.status NOT IN ('CANCELLED','REFUNDED','REJECTED','OFFERED','APPROVED')",
                [$creatorId, $creatorId]
            );
            $metrics['released_earnings'] = round((float)($settAgg['settled_net'] ?? 0), 2);
            $metrics['released_count'] = (int)($settAgg['settled_cnt'] ?? 0);
            $metrics['held_in_escrow'] = round($heldEscrowNet, 2);
            $metrics['pending_clearance'] = round((float)($pendRow['pending_amt'] ?? 0), 2);
            $metrics['total_contract_value'] = round((float)($totValRow['tot_val'] ?? 0), 2);

            $transactions = Database::query(
                "SELECT et.*, c.title AS campaign_title, c.platform, c.status AS campaign_status,
                        b.name AS brand_name, b.avatar_url AS brand_avatar, b.handle AS brand_handle
                 FROM escrow_transactions et
                 JOIN campaigns c ON et.campaign_id = c.id
                 LEFT JOIN users b ON et.brand_id = b.id
                 WHERE (et.creator_id = ? OR c.selected_creator_id = ?)
                 ORDER BY et.id DESC",
                [$creatorId, $creatorId]
            );
            foreach ($transactions as &$txItem) {
                $txItem['escrow_status_info'] = self::mapCreatorEscrowStatus(
                    (string)($txItem['campaign_status'] ?? ''),
                    (string)($txItem['status'] ?? ''),
                    (string)($txItem['transaction_type'] ?? '')
                );
            }
            $metrics['transaction_count'] = count($transactions);

            // Per-campaign milestone ledger breakdown for Creator Escrow & Earnings
            $campIds = Database::query(
                "SELECT c.id FROM campaigns c
                 WHERE (c.selected_creator_id = ? OR EXISTS (SELECT 1 FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED'))
                   AND (c.status != 'OFFERED' OR EXISTS (SELECT 1 FROM campaign_offers co2 WHERE co2.campaign_id = c.id AND co2.creator_id = ? AND co2.status = 'ACCEPTED'))
                 ORDER BY c.id DESC",
                [$creatorId, $creatorId, $creatorId]
            );
            $campaignMilestones = [];
            $msReleasedTotal = 0.0;
            $msPendingTotal = 0.0;
            $nextMilestone = null;
            foreach ($campIds as $cRow) {
                $summary = self::getCampaignMilestoneSummary((int)$cRow['id']);
                $campaignMilestones[] = $summary;
                $msReleasedTotal += (float)$summary['released_amount'];
                $msPendingTotal += (float)$summary['pending_total'];
                if ($nextMilestone === null && !empty($summary['next_milestone'])) {
                    $nextMilestone = $summary['next_milestone'];
                    $nextMilestone['campaign_title'] = $summary['campaign']['title'] ?? '';
                    $nextMilestone['campaign_id'] = (int)$cRow['id'];
                }
            }
            $wdSum = self::getCreatorWithdrawalSummary($creatorId);
            $metrics['available_for_withdrawal'] = $wdSum['available_for_withdrawal'];
            $metrics['total_amount_earned'] = $wdSum['total_amount_earned'];
            $metrics['total_amount_withdrawn'] = $wdSum['total_amount_withdrawn'];
            $metrics['pending_escrow_amount'] = $wdSum['pending_escrow_amount'];
            $metrics['unwithdrawn_items'] = $wdSum['unwithdrawn_items'];
            $metrics['withdrawals'] = $wdSum['withdrawals'];
            $metrics['milestone_released'] = round($msReleasedTotal, 2);
            $metrics['milestone_pending'] = round($msPendingTotal, 2);
            $metrics['next_milestone'] = $nextMilestone;
            $metrics['campaign_milestones'] = $campaignMilestones;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorEscrowData MySQL error: " . $e->getMessage());
        }

        return ['metrics' => $metrics, 'transactions' => $transactions];
    }

    /**
     * Disputes involving this Creator strictly scoped by creator user ID.
     */
    public static function getCreatorDisputes(int $creatorId): array {
        if (!Database::isConnected()) {
            return [];
        }
        try {
            return Database::query(
                "SELECT d.*, c.title AS campaign_title, c.budget, c.platform, c.status AS campaign_status,
                        b.name AS brand_name, b.avatar_url AS brand_avatar,
                        ur.name AS raised_by_name, ur.role AS raised_by_role
                 FROM disputes d
                 LEFT JOIN campaigns c ON d.campaign_id = c.id
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users ur ON d.raised_by = ur.id
                 WHERE d.raised_by = ? OR d.against_user_id = ? OR c.selected_creator_id = ?
                 ORDER BY d.id DESC",
                [$creatorId, $creatorId, $creatorId]
            );
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorDisputes MySQL error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Map internal campaign / escrow state to clear read-only creator escrow status metadata.
     */
    public static function mapCreatorEscrowStatus(string $campaignStatus, ?string $escrowStatus = null, ?string $txType = null): array {
        $cStat = strtoupper(trim($campaignStatus));
        $eStat = strtoupper(trim((string)$escrowStatus));
        $tType = strtoupper(trim((string)$txType));

        if ($eStat === 'REFUNDED' || $tType === 'REFUND_SIMULATED' || in_array($cStat, ['CANCELLED', 'REJECTED', 'REFUNDED'], true)) {
            return ['key' => 'refunded', 'label' => 'Refunded'];
        }
        if ($eStat === 'RELEASED' || $tType === 'RELEASE_SIMULATED' || $cStat === 'SETTLED') {
            return ['key' => 'settled', 'label' => 'Settled'];
        }
        if ($cStat === 'READY_FOR_RELEASE') {
            return ['key' => 'ready-for-release', 'label' => 'Ready for Release'];
        }
        if ($cStat === 'VERIFYING') {
            return ['key' => 'verifying', 'label' => 'Verifying'];
        }
        if ($cStat === 'CONTENT_SUBMITTED') {
            return ['key' => 'content-submitted', 'label' => 'Content Submitted'];
        }
        if ($cStat === 'REVIEW_REQUIRED') {
            return ['key' => 'review-required', 'label' => 'Disputed'];
        }
        if (in_array($cStat, ['FUNDS_HELD', 'OFFERED', 'ACCEPTED'], true) || $eStat === 'HELD') {
            return ['key' => 'funds-held', 'label' => 'Funds Held'];
        }
        if ($cStat === 'APPROVED') {
            return ['key' => 'approved', 'label' => 'Approved'];
        }
        return ['key' => 'pending-approval', 'label' => 'Pending Approval'];
    }

    /**
     * Format deliverable & contract metadata consistently for creator contract cards and detail views.
     */
    private static function enrichCreatorContractRow(array $r): array {
        $st = strtoupper(trim((string)($r['status'] ?? 'PENDING_APPROVAL')));
        $openDisputes = (int)($r['open_disputes'] ?? 0);
        $passed = (int)($r['verified_checks'] ?? 0);
        $total = max(1, (int)($r['total_checks'] ?? 3));

        $r['verified_checks'] = $passed;
        $r['total_checks'] = $total;
        $r['progress_percentage'] = ($st === 'SETTLED' || $st === 'READY_FOR_RELEASE')
            ? 100
            : min(100, (int)round(($passed / $total) * 100));

        $r['contract_code'] = 'CT-CNT-' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT);
        $r['escrow_reference'] = !empty($r['escrow_reference'])
            ? (string)$r['escrow_reference']
            : ('ESC-2026-' . str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT));
        $r['contract_start_date'] = $r['offer_accepted_at'] ?? ($r['escrow_funded_at'] ?? ($r['created_at'] ?? date('Y-m-d')));
        $r['agreed_amount'] = (float)(($r['agreed_amount'] ?? 0) > 0 ? $r['agreed_amount'] : ($r['budget'] ?? 0));
        $r['escrow_status_info'] = self::mapCreatorEscrowStatus($st, $r['escrow_tx_status'] ?? null);

        $dStat = strtoupper(trim((string)($r['deliverable_status'] ?? '')));
        $dLabels = [
            'VERIFIED' => ['key' => 'settled', 'label' => 'Verified'],
            'VERIFYING' => ['key' => 'verifying', 'label' => 'Verifying'],
            'PENDING' => ['key' => 'pending', 'label' => 'Pending Review'],
            'FAILED' => ['key' => 'disputed', 'label' => 'Check Failed'],
            'FLAGGED' => ['key' => 'disputed', 'label' => 'Flagged'],
        ];
        $r['deliverable_status_info'] = $dLabels[$dStat] ?? [
            'key' => 'pending-submission',
            'label' => !empty($r['content_url']) ? 'Submitted' : 'Pending Submission',
        ];

        $cLabels = [
            'SETTLED' => ['key' => 'completed', 'label' => 'Completed'],
            'READY_FOR_RELEASE' => ['key' => 'ready-for-release', 'label' => 'Ready for Release'],
            'VERIFYING' => ['key' => 'verifying', 'label' => 'Verifying'],
            'CONTENT_SUBMITTED' => ['key' => 'pending', 'label' => 'Pending Verification'],
            'FUNDS_HELD' => ['key' => 'active', 'label' => 'Funded & Active'],
            'AWAITING_PAYMENT' => ['key' => 'pending', 'label' => 'Awaiting Payment'],
            'ACCEPTED' => ['key' => 'pending', 'label' => 'Awaiting Payment'],
            'OFFERED' => ['key' => 'active', 'label' => 'Active'],
            'REVIEW_REQUIRED' => ['key' => 'disputed', 'label' => 'Disputed'],
            'CANCELLED' => ['key' => 'cancelled', 'label' => 'Cancelled'],
            'REJECTED' => ['key' => 'cancelled', 'label' => 'Rejected'],
            'APPROVED' => ['key' => 'active', 'label' => 'Published'],
            'PENDING_APPROVAL' => ['key' => 'pending', 'label' => 'Published'],
        ];
        if ($openDisputes > 0 && $st !== 'SETTLED' && $st !== 'CANCELLED') {
            $r['contract_status_info'] = ['key' => 'disputed', 'label' => 'Disputed'];
        } else {
            $r['contract_status_info'] = $cLabels[$st] ?? ['key' => 'active', 'label' => ucwords(strtolower(str_replace('_', ' ', $st)))];
        }

        $tags = [];
        if (in_array($st, ['OFFERED', 'AWAITING_PAYMENT', 'ACCEPTED', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE'], true)) {
            $tags[] = 'active';
        }
        if (in_array($st, ['AWAITING_PAYMENT', 'PENDING_APPROVAL', 'APPROVED', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE'], true)) {
            $tags[] = 'pending';
        }
        if ($st === 'SETTLED') {
            $tags[] = 'completed';
        }
        if ($st === 'REVIEW_REQUIRED' || $openDisputes > 0) {
            $tags[] = 'disputed';
        }
        $r['filter_tags'] = implode(' ', array_unique($tags)) ?: 'all';

        return $r;
    }

    /**
     * Fetch all sponsorship contracts owned by the logged-in creator from MySQL.
     */
    public static function getCreatorContracts(int $creatorId): array {
        if (!Database::isConnected()) {
            $rows = array_values(array_filter(
                self::getCampaigns(),
                fn($c) => (int)($c['selected_creator_id'] ?? 0) === $creatorId
            ));
            return array_map([self::class, 'enrichCreatorContractRow'], $rows);
        }

        try {
            $rows = Database::query(
                "SELECT c.*,
                        b.name AS brand_name, b.email AS brand_email, b.avatar_url AS brand_avatar, b.handle AS brand_handle, b.bio AS brand_bio,
                        cr.name AS creator_name, cr.email AS creator_email, cr.avatar_url AS creator_avatar, cr.handle AS creator_handle, cr.platform AS creator_platform,
                        (SELECT co.responded_at FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED' ORDER BY co.id DESC LIMIT 1) AS offer_accepted_at,
                        (SELECT co.offered_amount FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED' ORDER BY co.id DESC LIMIT 1) AS agreed_amount,
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_reference,
                        (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_tx_status,
                        (SELECT et.created_at FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id ASC LIMIT 1) AS escrow_funded_at,
                        (SELECT d.id FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_id,
                        (SELECT d.content_url FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS content_url,
                        (SELECT d.status FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_status,
                        (SELECT d.submitted_at FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_submitted_at,
                        (SELECT COUNT(*) FROM verification_logs vl WHERE vl.campaign_id = c.id AND vl.status = 'VERIFIED') AS verified_checks,
                        (SELECT GREATEST(COUNT(*), 3) FROM verification_logs vl WHERE vl.campaign_id = c.id) AS total_checks,
                        (SELECT s.settled_at FROM settlements s WHERE s.campaign_id = c.id LIMIT 1) AS settled_at,
                        (SELECT COUNT(*) FROM disputes dsp WHERE dsp.campaign_id = c.id AND dsp.status IN ('OPEN','UNDER_REVIEW')) AS open_disputes
                 FROM campaigns c
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 WHERE c.selected_creator_id = ?
                   AND (UPPER(c.status) != 'OFFERED' OR EXISTS (SELECT 1 FROM campaign_offers co2 WHERE co2.campaign_id = c.id AND co2.creator_id = ? AND co2.status = 'ACCEPTED'))
                 ORDER BY c.id DESC",
                [$creatorId, $creatorId, $creatorId, $creatorId, $creatorId, $creatorId, $creatorId, $creatorId]
            );
            return array_map([self::class, 'enrichCreatorContractRow'], $rows);
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorContracts MySQL error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Summary KPIs + full list for Creator's My Contracts module.
     */
    public static function getCreatorContractsData(int $creatorId): array {
        $contracts = self::getCreatorContracts($creatorId);
        $metrics = [
            'total_contracts' => count($contracts),
            'active_contracts' => 0,
            'pending_verification' => 0,
            'completed_contracts' => 0,
            'disputed_contracts' => 0,
        ];
        foreach ($contracts as $ct) {
            $st = strtoupper((string)($ct['status'] ?? ''));
            if (in_array($st, ['OFFERED', 'ACCEPTED', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE'], true)) {
                $metrics['active_contracts']++;
            }
            if (in_array($st, ['CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'PENDING_APPROVAL'], true)) {
                $metrics['pending_verification']++;
            }
            if ($st === 'SETTLED') {
                $metrics['completed_contracts']++;
            }
            if ($st === 'REVIEW_REQUIRED' || (int)($ct['open_disputes'] ?? 0) > 0) {
                $metrics['disputed_contracts']++;
            }
        }
        return ['metrics' => $metrics, 'contracts' => $contracts];
    }

    /**
     * Fetch a single creator contract strictly scoped to the logged-in creator.
     */
    public static function getCreatorContractById(int $creatorId, int $campaignId): ?array {
        if ($creatorId <= 0 || $campaignId <= 0) {
            return null;
        }
        if (!Database::isConnected()) {
            $c = self::getCampaignById($campaignId);
            if (!$c) return null;
            if ((int)($c['selected_creator_id'] ?? 0) !== $creatorId) return null;
            return self::enrichCreatorContractRow($c);
        }

        try {
            $row = Database::fetch(
                "SELECT c.*,
                        b.name AS brand_name, b.email AS brand_email, b.avatar_url AS brand_avatar, b.handle AS brand_handle, b.bio AS brand_bio,
                        cr.name AS creator_name, cr.email AS creator_email, cr.avatar_url AS creator_avatar, cr.handle AS creator_handle, cr.platform AS creator_platform,
                        (SELECT co.responded_at FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? AND co.status = 'ACCEPTED' ORDER BY co.id DESC LIMIT 1) AS offer_accepted_at,
                        (SELECT co.offered_amount FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = ? ORDER BY co.id DESC LIMIT 1) AS agreed_amount,
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_reference,
                        (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_tx_status,
                        (SELECT et.created_at FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id ASC LIMIT 1) AS escrow_funded_at,
                        (SELECT d.id FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_id,
                        (SELECT d.content_url FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS content_url,
                        (SELECT d.status FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_status,
                        (SELECT d.submitted_at FROM deliverables d WHERE d.campaign_id = c.id AND d.creator_id = ? ORDER BY d.id DESC LIMIT 1) AS deliverable_submitted_at,
                        (SELECT COUNT(*) FROM verification_logs vl WHERE vl.campaign_id = c.id AND vl.status = 'VERIFIED') AS verified_checks,
                        (SELECT GREATEST(COUNT(*), 3) FROM verification_logs vl WHERE vl.campaign_id = c.id) AS total_checks,
                        (SELECT s.settled_at FROM settlements s WHERE s.campaign_id = c.id LIMIT 1) AS settled_at,
                        (SELECT COUNT(*) FROM disputes dsp WHERE dsp.campaign_id = c.id AND dsp.status IN ('OPEN','UNDER_REVIEW')) AS open_disputes
                 FROM campaigns c
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 WHERE c.id = ?
                 LIMIT 1",
                [$creatorId, $creatorId, $creatorId, $creatorId, $creatorId, $creatorId, $campaignId]
            );
            if (!$row) {
                return null;
            }
            $assignedId = (int)($row['selected_creator_id'] ?? 0);
            if ($assignedId !== 0 && $assignedId !== $creatorId) {
                return null;
            }
            $offerExists = Database::fetch(
                "SELECT id, status FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1",
                [$campaignId, $creatorId]
            );
            if ($assignedId === 0 && !$offerExists) {
                return null;
            }
            if ($assignedId === $creatorId && strtoupper((string)($row['status'] ?? '')) === 'OFFERED' && (!$offerExists || strtoupper((string)$offerExists['status']) !== 'ACCEPTED')) {
                // Pending invitation rather than accepted contract — still accessible if offer exists
                if (!$offerExists) {
                    return null;
                }
            }
            $enriched = self::enrichCreatorContractRow($row);
            $enriched['verification_logs'] = self::getVerificationLogs($campaignId);
            $msSummary = self::getCampaignMilestoneSummary($campaignId);
            $enriched['milestones'] = $msSummary['milestones'];
            $enriched['milestone_summary'] = $msSummary;
            $enriched['retention_tracker'] = $msSummary['retention_tracker'];
            $enriched['verification_snapshots'] = self::getDetailedVerificationSnapshots($campaignId, null, $creatorId);
            $enriched['days_to_deadline'] = !empty($enriched['deadline']) ? (int)ceil((strtotime($enriched['deadline'] . ' 23:59:59') - time()) / 86400) : null;
            return $enriched;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getCreatorContractById MySQL error: " . $e->getMessage());
            return null;
        }
    }

    // =========================================================================
    // BRAND DASHBOARD METHODS (Strictly Scoped to Logged-In Brand)
    // =========================================================================

    /**
     * Validate and store an uploaded JPG/PNG/WEBP image safely on disk.
     * For campaign/brand images use $relativeTargetDir = 'assets/uploads/campaigns' or 'assets/uploads/brands'.
     * For dispute evidence use $relativeTargetDir = 'uploads/evidence'.
     */
    public static function saveSafeImageUpload(array $file, string $relativeTargetDir, string $prefix = 'img'): array {
        if (empty($file) || !isset($file['error']) || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
            return ['success' => false, 'no_file' => true, 'error' => 'No image selected.'];
        }
        if ((int)$file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => 'Upload failed with code ' . (int)$file['error'] . '.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            return ['success' => false, 'error' => 'Image size must be greater than 0 bytes and under 5 MB.'];
        }
        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            return ['success' => false, 'error' => 'Uploaded temporary file could not be verified.'];
        }
        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo || empty($imgInfo['mime'])) {
            return ['success' => false, 'error' => 'File must be a valid PNG, JPEG, or WEBP image.'];
        }
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = strtolower((string)$imgInfo['mime']);
        if (!isset($extMap[$mime])) {
            return ['success' => false, 'error' => 'Only PNG, JPG, and WEBP images are permitted.'];
        }
        $cleanDir = trim(str_replace('\\', '/', $relativeTargetDir), '/');
        $absDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanDir);
        if (!is_dir($absDir)) {
            @mkdir($absDir, 0775, true);
        }
        $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'img';
        $filename = $safePrefix . '_' . bin2hex(random_bytes(6)) . '.' . $extMap[$mime];
        $destPath = $absDir . DIRECTORY_SEPARATOR . $filename;

        $moved = @move_uploaded_file($tmpPath, $destPath);
        if (!$moved) {
            $moved = @copy($tmpPath, $destPath);
        }
        if (!$moved) {
            return ['success' => false, 'error' => 'Unable to store uploaded image on disk.'];
        }
        return [
            'success' => true,
            'filename' => $filename,
            'relative_path' => $cleanDir . '/' . $filename,
        ];
    }

    /**
     * Brand Overview metrics, chart series, retention analytics, recent applications, activities, and deadlines.
     * Supports optional ISO date filtering (YYYY-MM-DD) synchronized across cards & charts.
     */
    public static function getBrandOverviewData(int $brandId, ?string $dateFrom = null, ?string $dateTo = null): array {
        $dfClean = ($dateFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($dateFrom))) ? trim($dateFrom) : null;
        $dtClean = ($dateTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($dateTo))) ? trim($dateTo) : null;
        if ($dfClean && $dtClean && $dfClean > $dtClean) {
            [$dfClean, $dtClean] = [$dtClean, $dfClean];
        }

        $data = [
            'date_from' => $dfClean,
            'date_to' => $dtClean,
            'total_campaigns' => 0,
            'active_campaigns' => 0,
            'pending_approval_campaigns' => 0,
            'pending_applications' => 0,
            'hired_creators' => 0,
            'total_escrow_funds' => 0.0,
            'held_escrow_funds' => 0.0,
            'released_escrow_funds' => 0.0,
            'refunded_escrow_funds' => 0.0,
            'completed_collaborations' => 0,
            'pending_deliverable_reviews' => 0,
            'open_disputes' => 0,
            'total_submissions' => 0,
            'total_snapshots' => 0,
            'verified_content' => 0,
            'content_retained' => 0,
            'content_removed' => 0,
            'content_unavailable' => 0,
            'content_pending_items' => 0,
            'pending_retention_checks' => 0,
            'recent_applications' => [],
            'recent_activities' => [],
            'upcoming_deadlines' => [],
            'ready_for_release_campaigns' => [],
            'monthly_labels' => [],
            'monthly_budgets' => [],
            'monthly_released' => [],
            'growth_labels' => [],
            'growth_created' => [],
            'growth_active' => [],
            'growth_completed' => [],
            'status_breakdown' => [],
        ];
        if (!Database::isConnected() || $brandId <= 0) {
            return $data;
        }

        $dfTs = $dfClean ? ($dfClean . ' 00:00:00') : null;
        $dtTs = $dtClean ? ($dtClean . ' 23:59:59') : null;
        $campDateSql = ($dfTs ? " AND c.created_at >= ?" : "") . ($dtTs ? " AND c.created_at <= ?" : "");
        $campDateParams = array_values(array_filter([$dfTs, $dtTs], fn($v) => $v !== null));
        $txDateSql = ($dfTs ? " AND et.created_at >= ?" : "") . ($dtTs ? " AND et.created_at <= ?" : "");
        $txDateParams = array_values(array_filter([$dfTs, $dtTs], fn($v) => $v !== null));

        try {
            $campAgg = Database::fetch(
                "SELECT
                    COUNT(*) AS total_campaigns,
                    SUM(CASE WHEN c.status IN ('APPROVED','OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') THEN 1 ELSE 0 END) AS active_campaigns,
                    SUM(CASE WHEN c.status IN ('PENDING_APPROVAL','CHANGES_REQUESTED','DRAFT') THEN 1 ELSE 0 END) AS pending_approval_campaigns,
                    SUM(CASE WHEN c.status = 'SETTLED' THEN 1 ELSE 0 END) AS completed_collaborations
                 FROM campaigns c
                 WHERE c.brand_id = ?{$campDateSql}",
                array_merge([$brandId], $campDateParams)
            );
            if ($campAgg) {
                $data['total_campaigns'] = (int)($campAgg['total_campaigns'] ?? 0);
                $data['active_campaigns'] = (int)($campAgg['active_campaigns'] ?? 0);
                $data['pending_approval_campaigns'] = (int)($campAgg['pending_approval_campaigns'] ?? 0);
                $data['completed_collaborations'] = (int)($campAgg['completed_collaborations'] ?? 0);
            }

            // Hired Creators: accepted creator collaborations (deduplicated across selected_creator_id & accepted offers)
            $hiredRow = Database::fetch(
                "SELECT COUNT(*) AS cnt FROM (
                    SELECT c.id AS camp_id, c.selected_creator_id AS cr_id
                    FROM campaigns c
                    WHERE c.brand_id = ? AND c.selected_creator_id IS NOT NULL AND c.selected_creator_id > 0
                      AND c.status NOT IN ('REJECTED','CANCELLED'){$campDateSql}
                    UNION
                    SELECT co.campaign_id AS camp_id, co.creator_id AS cr_id
                    FROM campaign_offers co
                    INNER JOIN campaigns c ON co.campaign_id = c.id
                    WHERE c.brand_id = ? AND co.status = 'ACCEPTED'
                      AND c.status NOT IN ('REJECTED','CANCELLED'){$campDateSql}
                 ) t",
                array_merge([$brandId], $campDateParams, [$brandId], $campDateParams)
            );
            $data['hired_creators'] = (int)($hiredRow['cnt'] ?? 0);

            $appCnt = Database::fetch(
                "SELECT COUNT(*) AS c
                 FROM campaign_offers co
                 INNER JOIN campaigns c ON co.campaign_id = c.id
                 WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION' AND co.status = 'PENDING'"
                . ($dfTs ? " AND co.created_at >= ?" : "") . ($dtTs ? " AND co.created_at <= ?" : ""),
                array_merge([$brandId], $campDateParams)
            );
            $data['pending_applications'] = (int)($appCnt['c'] ?? 0);

            // Escrow Summary: synchronized 100% with Brand Escrow & Payments ledger logic
            if ($dfTs === null && $dtTs === null) {
                $fin = self::getBrandFinanceOverview($brandId);
                $data['total_escrow_funds'] = (float)$fin['total_funded'];
                $data['held_escrow_funds'] = (float)$fin['remaining_escrow'];
                $data['released_escrow_funds'] = (float)$fin['total_released'];
                $data['refunded_escrow_funds'] = (float)$fin['total_refunded'];
            } else {
                $escAgg = Database::fetch(
                    "SELECT
                        COALESCE(SUM(CASE WHEN et.transaction_type = 'DEPOSIT_SIMULATED' THEN et.amount ELSE 0 END), 0) AS total_deposited,
                        COALESCE(SUM(CASE WHEN et.transaction_type = 'RELEASE_SIMULATED' AND et.status = 'RELEASED' THEN et.amount ELSE 0 END), 0) AS released_funds,
                        COALESCE(SUM(CASE WHEN et.transaction_type = 'REFUND_SIMULATED' AND et.status = 'REFUNDED' THEN et.amount ELSE 0 END), 0) AS refunded_funds
                     FROM escrow_transactions et
                     WHERE et.brand_id = ?{$txDateSql}",
                    array_merge([$brandId], $txDateParams)
                );
                $heldCamps = Database::query(
                    "SELECT c.budget,
                            COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS ms_released
                     FROM campaigns c
                     WHERE c.brand_id = ?{$campDateSql}
                       AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')",
                    array_merge([$brandId], $campDateParams)
                );
                $remSum = 0.0;
                foreach ($heldCamps as $hc) {
                    $remSum += max(0.0, round((float)$hc['budget'] - (float)$hc['ms_released'], 2));
                }
                if ($escAgg) {
                    $data['total_escrow_funds'] = (float)($escAgg['total_deposited'] ?? 0);
                    $data['held_escrow_funds'] = round($remSum, 2);
                    $data['released_escrow_funds'] = (float)($escAgg['released_funds'] ?? 0);
                    $data['refunded_escrow_funds'] = (float)($escAgg['refunded_funds'] ?? 0);
                }
            }

            $delivRevCnt = Database::fetch(
                "SELECT COUNT(*) AS c FROM deliverables d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = ? AND d.status = 'VERIFIED' AND d.brand_review_status = 'PENDING'",
                [$brandId]
            );
            $data['pending_deliverable_reviews'] = (int)($delivRevCnt['c'] ?? 0);

            $dispCnt = Database::fetch(
                "SELECT COUNT(*) AS c FROM disputes d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE c.brand_id = ? AND d.status IN ('OPEN','UNDER_REVIEW')",
                [$brandId]
            );
            $data['open_disputes'] = (int)($dispCnt['c'] ?? 0);

            $data['recent_applications'] = Database::query(
                "SELECT co.id, co.campaign_id, co.creator_id, co.offered_amount, co.message, co.status, co.created_at,
                        c.title AS campaign_title, c.platform, c.budget,
                        u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar,
                        u.followers_count, u.engagement_rate
                 FROM campaign_offers co
                 INNER JOIN campaigns c ON co.campaign_id = c.id
                 INNER JOIN users u ON co.creator_id = u.id
                 WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION'
                 ORDER BY co.created_at DESC, co.id DESC
                 LIMIT 6",
                [$brandId]
            );

            $actRows = Database::query(
                "SELECT a.id, a.entity_type, a.entity_id, a.action, a.new_value, a.created_at
                 FROM audit_logs a
                 WHERE a.user_id = ?
                    OR (a.entity_type IN ('campaign','escrow','deliverable','verification','settlement','dispute')
                        AND a.entity_id IN (SELECT id FROM campaigns WHERE brand_id = ?))
                    OR (a.entity_type = 'offer'
                        AND a.entity_id IN (SELECT co.id FROM campaign_offers co INNER JOIN campaigns c ON co.campaign_id = c.id WHERE c.brand_id = ?))
                 ORDER BY a.id DESC
                 LIMIT 8",
                [$brandId, $brandId, $brandId]
            );
            foreach ($actRows as $row) {
                $etype = strtolower((string)($row['entity_type'] ?? 'system'));
                $cls = 'navy';
                if (in_array($etype, ['settlement', 'verification'], true)) $cls = 'green';
                elseif (in_array($etype, ['escrow', 'deliverable', 'offer'], true)) $cls = 'amber';
                elseif ($etype === 'dispute') $cls = 'red';
                $data['recent_activities'][] = [
                    'title' => ucwords(strtolower(str_replace('_', ' ', (string)$row['action']))),
                    'meta' => (string)($row['new_value'] ?: ('Record #' . $row['entity_id'])),
                    'badge' => strtoupper($etype),
                    'badge_class' => $cls,
                    'time' => !empty($row['created_at']) ? date('M d, H:i', strtotime($row['created_at'])) : 'Recent',
                ];
            }

            $data['upcoming_deadlines'] = Database::query(
                "SELECT c.id, c.title, c.platform, c.status, c.budget, c.deadline, c.banner_url,
                        cr.name AS creator_name, cr.handle AS creator_handle
                 FROM campaigns c
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 WHERE c.brand_id = ? AND c.status NOT IN ('SETTLED','CANCELLED','REJECTED')
                 ORDER BY c.deadline ASC, c.id DESC
                 LIMIT 6",
                [$brandId]
            );

            $data['ready_for_release_campaigns'] = Database::query(
                "SELECT id, title, budget FROM campaigns WHERE brand_id = ? AND status = 'READY_FOR_RELEASE' ORDER BY id DESC",
                [$brandId]
            );

            // Campaign & Escrow Performance: active months ONLY (zero empty padding months),
            // attributing legacy/direct-release settlements consistently so released never exceeds committed without transaction backing.
            $txDetailRows = Database::query(
                "SELECT et.campaign_id, et.transaction_type, et.status, et.amount, et.milestone_id,
                        DATE_FORMAT(et.created_at, '%Y-%m') AS ym,
                        DATE_FORMAT(et.created_at, '%b %Y') AS mlabel,
                        COALESCE(c.budget, 0) AS campaign_budget
                 FROM escrow_transactions et
                 LEFT JOIN campaigns c ON et.campaign_id = c.id
                 WHERE et.brand_id = ?
                   AND et.transaction_type IN ('DEPOSIT_SIMULATED', 'RELEASE_SIMULATED', 'REFUND_SIMULATED'){$txDateSql}
                 ORDER BY ym ASC, et.id ASC",
                array_merge([$brandId], $txDateParams)
            );
            $perfByMonth = [];
            $campMonthStats = [];
            foreach ($txDetailRows as $txr) {
                $ym = (string)($txr['ym'] ?? '');
                if ($ym === '') continue;
                if (!isset($perfByMonth[$ym])) {
                    $perfByMonth[$ym] = ['label' => (string)$txr['mlabel'], 'committed' => 0.0, 'released' => 0.0];
                }
                $cid = (int)($txr['campaign_id'] ?? 0);
                $k = $ym . ':' . $cid;
                if (!isset($campMonthStats[$k])) {
                    $campMonthStats[$k] = [
                        'ym' => $ym,
                        'budget' => (float)($txr['campaign_budget'] ?? 0),
                        'dep' => 0.0,
                        'rel' => 0.0,
                    ];
                }
                $amt = (float)($txr['amount'] ?? 0);
                if ($txr['transaction_type'] === 'DEPOSIT_SIMULATED') {
                    $campMonthStats[$k]['dep'] += $amt;
                } elseif ($txr['transaction_type'] === 'RELEASE_SIMULATED' && strtoupper((string)$txr['status']) === 'RELEASED') {
                    $campMonthStats[$k]['rel'] += $amt;
                }
            }
            $campsWithDeposit = [];
            foreach ($txDetailRows as $txr) {
                if ($txr['transaction_type'] === 'DEPOSIT_SIMULATED') {
                    $campsWithDeposit[(int)$txr['campaign_id']] = true;
                }
            }
            foreach ($campMonthStats as $k => $cm) {
                $ym = $cm['ym'];
                $cid = (int)explode(':', $k)[1];
                $budgetCap = $cm['budget'] > 0 ? $cm['budget'] : max($cm['dep'], $cm['rel']);
                $relActual = ($cm['rel'] > $budgetCap && $cm['dep'] <= $budgetCap) ? $budgetCap : $cm['rel'];
                $commActual = $cm['dep'] > 0
                    ? $cm['dep']
                    : (empty($campsWithDeposit[$cid]) && $relActual > 0 ? max($budgetCap, $relActual) : 0.0);
                if ($relActual > ($cm['dep'] > 0 ? $cm['dep'] : $commActual) && empty($campsWithDeposit[$cid])) {
                    $commActual = max($commActual, $relActual);
                }
                $perfByMonth[$ym]['committed'] += $commActual;
                $perfByMonth[$ym]['released'] += $relActual;
            }
            ksort($perfByMonth);
            if (count($perfByMonth) > 12) {
                $perfByMonth = array_slice($perfByMonth, -12, 12, true);
            }
            foreach ($perfByMonth as $pm) {
                $data['monthly_labels'][] = $pm['label'];
                $data['monthly_budgets'][] = round($pm['committed'], 2);
                $data['monthly_released'][] = round($pm['released'], 2);
            }

            // Campaign Growth Multi-Line Chart (Created vs Active vs Completed by active month)
            $growthRows = Database::query(
                "SELECT DATE_FORMAT(c.created_at, '%Y-%m') AS ym,
                        DATE_FORMAT(c.created_at, '%b %Y') AS mlabel,
                        COUNT(*) AS created_cnt,
                        SUM(CASE WHEN c.status IN ('APPROVED','OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') THEN 1 ELSE 0 END) AS active_cnt,
                        SUM(CASE WHEN c.status = 'SETTLED' THEN 1 ELSE 0 END) AS completed_cnt
                 FROM campaigns c
                 WHERE c.brand_id = ?{$campDateSql}
                 GROUP BY ym, mlabel
                 ORDER BY ym ASC
                 LIMIT 12",
                array_merge([$brandId], $campDateParams)
            );
            foreach ($growthRows as $gr) {
                $data['growth_labels'][] = (string)$gr['mlabel'];
                $data['growth_created'][] = (int)($gr['created_cnt'] ?? 0);
                $data['growth_active'][] = (int)($gr['active_cnt'] ?? 0);
                $data['growth_completed'][] = (int)($gr['completed_cnt'] ?? 0);
            }

            $statusRows = Database::query(
                "SELECT c.status, COUNT(*) AS cnt FROM campaigns c WHERE c.brand_id = ?{$campDateSql} GROUP BY c.status",
                array_merge([$brandId], $campDateParams)
            );
            foreach ($statusRows as $sr) {
                $data['status_breakdown'][$sr['status']] = (int)$sr['cnt'];
            }

            // Single shared query + consistent date filters for Snapshot & Retention analytics
            $retFilters = ['date_from' => $dfClean, 'date_to' => $dtClean];
            $snapSummary = self::getBrandSnapshotsData($brandId, $retFilters);
            $retSummary = self::getBrandRetentionChecksData($brandId, $retFilters);
            $data['total_submissions'] = (int)($retSummary['summary']['total_items'] ?? 0);
            $data['total_snapshots'] = (int)($snapSummary['summary']['total_snapshots'] ?? 0);
            $data['verified_content'] = (int)($retSummary['summary']['verified_deliverables'] ?? 0);
            $data['content_retained'] = (int)($retSummary['summary']['retained'] ?? 0);
            $data['content_removed'] = (int)($retSummary['summary']['removed'] ?? 0);
            $data['content_unavailable'] = (int)($retSummary['summary']['unavailable'] ?? 0);
            $data['content_pending_items'] = (int)($retSummary['summary']['pending_items'] ?? 0);
            $data['pending_retention_checks'] = (int)($retSummary['summary']['pending_checks'] ?? 0);
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandOverviewData error: " . $e->getMessage());
        }
        return $data;
    }

    /**
     * Fetch campaigns owned strictly by $brandId with optional filters.
     */
    public static function getBrandCampaigns(int $brandId, array $filters = []): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        try {
            $sql = "SELECT c.*,
                           b.name AS brand_name, b.avatar_url AS brand_avatar,
                           cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar,
                           cr.platform AS creator_platform, cr.followers_count, cr.engagement_rate,
                           d.id AS deliverable_id, d.content_url, d.status AS deliverable_status,
                           d.submitted_at, d.notes AS deliverable_notes, d.brand_review_status, d.revision_history,
                           COALESCE(d.current_check_count, 0) AS verified_checks,
                           COALESCE(d.required_check_count, 3) AS total_checks,
                           (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'APPLICATION') AS application_count,
                           (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'APPLICATION' AND co.status = 'PENDING') AS pending_application_count,
                           (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'INVITATION') AS invitation_count,
                           (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_status,
                           (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_reference,
                           EXISTS (SELECT 1 FROM escrow_transactions et2 WHERE et2.campaign_id = c.id AND et2.status = 'HELD') AS escrow_has_held
                    FROM campaigns c
                    LEFT JOIN users b ON c.brand_id = b.id
                    LEFT JOIN users cr ON c.selected_creator_id = cr.id
                    LEFT JOIN deliverables d ON d.id = (
                        SELECT d2.id FROM deliverables d2
                        WHERE d2.campaign_id = c.id
                          AND (c.selected_creator_id IS NULL OR d2.creator_id = c.selected_creator_id)
                          AND EXISTS (SELECT 1 FROM escrow_transactions et3 WHERE et3.campaign_id = c.id AND et3.status IN ('HELD','RELEASED'))
                        ORDER BY d2.id DESC LIMIT 1
                    )
                    WHERE c.brand_id = ?
                      AND UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!'";
            $params = [$brandId];

            if (!empty($filters['platform']) && $filters['platform'] !== 'all') {
                $sql .= " AND c.platform = ?";
                $params[] = strtolower((string)$filters['platform']);
            }
            if (!empty($filters['status']) && $filters['status'] !== 'all') {
                $st = strtoupper((string)$filters['status']);
                if ($st === 'ACTIVE_GROUP') {
                    $sql .= " AND c.status IN ('APPROVED','OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE')";
                } elseif ($st === 'PENDING_GROUP') {
                    $sql .= " AND c.status IN ('PENDING_APPROVAL','CHANGES_REQUESTED','DRAFT')";
                } else {
                    $sql .= " AND c.status = ?";
                    $params[] = $st;
                }
            }
            if (!empty($filters['search'])) {
                $q = '%' . trim((string)$filters['search']) . '%';
                $sql .= " AND (c.title LIKE ? OR c.product_name LIKE ? OR c.category LIKE ? OR cr.name LIKE ?)";
                $params[] = $q;
                $params[] = $q;
                $params[] = $q;
                $params[] = $q;
            }
            $sql .= " ORDER BY (CASE
                WHEN c.status IN ('APPROVED','OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE','PENDING_APPROVAL','CHANGES_REQUESTED','DRAFT') THEN 0
                WHEN c.status = 'SETTLED' THEN 1
                ELSE 2
            END) ASC, c.id DESC";
            $rows = Database::query($sql, $params);
            $uniqueRows = [];
            foreach ($rows as $rowItem) {
                $ucid = (int)$rowItem['id'];
                if (!isset($uniqueRows[$ucid])) {
                    $uniqueRows[$ucid] = $rowItem;
                }
            }
            $rows = array_values($uniqueRows);

            $campIds = array_values(array_unique(array_map(fn($x) => (int)$x['id'], $rows)));
            $offersByCamp = [];
            if (!empty($campIds)) {
                $inPh = implode(',', array_fill(0, count($campIds), '?'));
                $offerRows = Database::query(
                    "SELECT co.campaign_id, co.creator_id, co.offer_type, co.status,
                            u.name, u.handle, u.avatar_url, u.platform, u.followers_count, u.engagement_rate
                     FROM campaign_offers co
                     INNER JOIN users u ON co.creator_id = u.id
                     WHERE co.campaign_id IN ({$inPh})
                     ORDER BY FIELD(co.status, 'ACCEPTED', 'PENDING', 'DECLINED', 'REJECTED', 'EXPIRED'), co.id DESC",
                    $campIds
                );
                foreach ($offerRows as $or) {
                    $offersByCamp[(int)$or['campaign_id']][] = $or;
                }
            }

            foreach ($rows as &$r) {
                $cid = (int)$r['id'];
                $stUpper = strtoupper((string)($r['status'] ?? 'PENDING_APPROVAL'));
                $r['is_locked'] = !empty($r['is_locked']) ? 1 : 0;
                $r['escrow_is_held'] = (!empty($r['escrow_has_held']) || in_array($stUpper, ['FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE'], true)) ? 1 : 0;
                $r['can_lock_escrow'] = ($r['escrow_is_held'] === 0 && !in_array($stUpper, ['FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED', 'CANCELLED', 'REJECTED'], true) && (float)($r['budget'] ?? 0) > 0) ? 1 : 0;
                $r['progress_percentage'] = self::computeCampaignProgress($r['status'] ?? 'PENDING_APPROVAL', (int)($r['verified_checks'] ?? 0), (int)($r['total_checks'] ?? 3));
                $r['is_editable'] = empty($r['is_locked']) && $r['escrow_is_held'] === 0 && in_array($r['status'] ?? '', ['DRAFT', 'PENDING_APPROVAL', 'CHANGES_REQUESTED', 'APPROVED'], true) && empty($r['selected_creator_id']);

                $acceptedMap = [];
                $assocMap = [];
                if (!empty($r['selected_creator_id'])) {
                    $scId = (int)$r['selected_creator_id'];
                    $primary = [
                        'id' => $scId,
                        'name' => (string)($r['creator_name'] ?? 'Creator'),
                        'handle' => (string)($r['creator_handle'] ?? ''),
                        'avatar_url' => (string)($r['creator_avatar'] ?? ''),
                        'platform' => (string)($r['creator_platform'] ?? $r['platform'] ?? 'multi'),
                        'followers_count' => (int)($r['followers_count'] ?? 0),
                        'engagement_rate' => (float)($r['engagement_rate'] ?? 0),
                        'relation' => 'ACCEPTED',
                    ];
                    $acceptedMap[$scId] = $primary;
                    $assocMap[$scId] = $primary;
                }
                foreach ($offersByCamp[$cid] ?? [] as $or) {
                    $crId = (int)$or['creator_id'];
                    $st = strtoupper((string)($or['status'] ?? ''));
                    if ($st === 'ACCEPTED' && !isset($acceptedMap[$crId])) {
                        $acceptedMap[$crId] = [
                            'id' => $crId,
                            'name' => (string)$or['name'],
                            'handle' => (string)($or['handle'] ?? ''),
                            'avatar_url' => (string)($or['avatar_url'] ?? ''),
                            'platform' => (string)($or['platform'] ?? 'multi'),
                            'followers_count' => (int)($or['followers_count'] ?? 0),
                            'engagement_rate' => (float)($or['engagement_rate'] ?? 0),
                            'relation' => 'ACCEPTED',
                        ];
                    }
                    if (in_array($st, ['ACCEPTED', 'PENDING'], true) && !isset($assocMap[$crId])) {
                        $assocMap[$crId] = [
                            'id' => $crId,
                            'name' => (string)$or['name'],
                            'handle' => (string)($or['handle'] ?? ''),
                            'avatar_url' => (string)($or['avatar_url'] ?? ''),
                            'platform' => (string)($or['platform'] ?? 'multi'),
                            'followers_count' => (int)($or['followers_count'] ?? 0),
                            'engagement_rate' => (float)($or['engagement_rate'] ?? 0),
                            'relation' => ($st === 'ACCEPTED') ? 'ACCEPTED' : (($or['offer_type'] === 'INVITATION') ? 'INVITED' : 'APPLICANT'),
                        ];
                    }
                }
                $r['accepted_creators'] = array_values($acceptedMap);
                $r['accepted_creators_count'] = count($acceptedMap);
                $r['associated_creators'] = array_values($assocMap);
                $r['participating_creators_count'] = count($assocMap);
            }
            return $rows;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandCampaigns error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetch all active/open product campaigns eligible for direct creator invitations.
     * Queries campaigns strictly from MySQL using real primary keys, excluding expired,
     * temporary/placeholder, locked, cross-brand, or already-accepted/funded collaborations.
     */
    public static function getBrandInvitableCampaigns(int $brandId): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        try {
            $rows = Database::query(
                "SELECT c.id, c.brand_id, c.title, c.product_name, c.budget, c.category, c.platform,
                        c.deliverable_type, c.deadline, c.status, c.selected_creator_id, c.creators_required, c.is_locked
                 FROM campaigns c
                 WHERE c.brand_id = ?
                   AND c.is_locked = 0
                   AND (c.selected_creator_id IS NULL OR c.selected_creator_id = 0)
                   AND UPPER(TRIM(c.status)) IN ('APPROVED', 'PUBLISHED', 'ACTIVE', 'OFFERED')
                   AND (c.deadline IS NULL OR c.deadline >= CURDATE())
                   AND c.budget > 0
                   AND UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!'
                   AND UPPER(TRIM(c.title)) NOT LIKE '%PLACEHOLDER%'
                   AND NOT EXISTS (
                       SELECT 1 FROM escrow_transactions et
                       WHERE et.campaign_id = c.id AND UPPER(et.status) IN ('HELD', 'RELEASED')
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM campaign_offers co_acc
                       WHERE co_acc.campaign_id = c.id AND UPPER(co_acc.status) = 'ACCEPTED'
                   )
                 ORDER BY CASE WHEN UPPER(TRIM(c.title)) LIKE 'E2E %' THEN 1 ELSE 0 END ASC, c.id DESC",
                [$brandId]
            );
            return is_array($rows) ? $rows : [];
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandInvitableCampaigns error: " . $e->getMessage());
            return [];
        }
    }

    private static function computeCampaignProgress(string $status, int $vChecks, int $tChecks): int {
        $tChecks = max(1, $tChecks);
        switch ($status) {
            case 'SETTLED':
            case 'READY_FOR_RELEASE': return 100;
            case 'VERIFYING': return min(95, 50 + (int)(($vChecks / $tChecks) * 45));
            case 'CONTENT_SUBMITTED': return 45;
            case 'FUNDS_HELD': return 35;
            case 'ACCEPTED': return 25;
            case 'OFFERED': return 20;
            case 'APPROVED': return 15;
            case 'PENDING_APPROVAL': return 5;
            case 'DRAFT': return 10;
            default: return 0;
        }
    }

    /**
     * Fetch detailed Brand campaign view with associated offers, deliverable, and escrow rows.
     */
    public static function getBrandCampaignDetail(int $campaignId, int $brandId): ?array {
        if (!Database::isConnected() || $campaignId <= 0 || $brandId <= 0) {
            return null;
        }
        $camp = Database::fetch(
            "SELECT c.*, b.name AS brand_name, b.avatar_url AS brand_avatar,
                    cr.id AS creator_id, cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar, cr.platform AS creator_platform, cr.followers_count AS creator_followers, cr.engagement_rate AS creator_engagement, cr.niche AS creator_niche
             FROM campaigns c
             LEFT JOIN users b ON c.brand_id = b.id
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             WHERE c.id = ? AND c.brand_id = ? LIMIT 1",
            [$campaignId, $brandId]
        );
        if (!$camp) {
            return null;
        }
        $offers = Database::query(
            "SELECT co.*, u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar, u.platform AS creator_platform, u.followers_count, u.engagement_rate
             FROM campaign_offers co
             INNER JOIN users u ON co.creator_id = u.id
             WHERE co.campaign_id = ?
             ORDER BY co.id DESC",
            [$campaignId]
        );
        $deliverable = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
        $escrowTxs = Database::query("SELECT * FROM escrow_transactions WHERE campaign_id = ? ORDER BY id DESC", [$campaignId]);
        $vLogs = self::getVerificationLogs($campaignId);

        $camp['is_locked'] = !empty($camp['is_locked']) ? 1 : 0;
        $camp['is_editable'] = empty($camp['is_locked']) && in_array($camp['status'] ?? '', ['DRAFT', 'PENDING_APPROVAL', 'CHANGES_REQUESTED', 'APPROVED'], true) && empty($camp['selected_creator_id']);
        return [
            'campaign' => $camp,
            'offers' => $offers,
            'deliverable' => $deliverable,
            'escrow_transactions' => $escrowTxs,
            'verification_logs' => $vLogs,
        ];
    }

    /**
     * Edit an owned campaign when status permits (before a creator is hired / funds locked in collaboration).
     */
    public static function updateBrandCampaign(int $campaignId, int $brandId, array $data, ?array $bannerFile = null): array {
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? AND brand_id = ? LIMIT 1", [$campaignId, $brandId]);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found or access denied.'];
        }
        if (!empty($camp['is_locked'])) {
            return ['success' => false, 'error' => 'This campaign is locked. Unlock it first before editing campaign details.'];
        }
        $editableStatuses = ['DRAFT', 'PENDING_APPROVAL', 'CHANGES_REQUESTED', 'APPROVED'];
        if (!in_array($camp['status'], $editableStatuses, true) || !empty($camp['selected_creator_id'])) {
            return ['success' => false, 'error' => 'Campaigns can only be edited while Pending Approval, Changes Requested, Draft, or Approved without an assigned creator.'];
        }

        $title = trim((string)($data['title'] ?? ''));
        $budget = (float)($data['budget'] ?? 0);
        $deadline = trim((string)($data['deadline'] ?? ''));
        if ($title === '' || $budget <= 0 || $deadline === '') {
            return ['success' => false, 'error' => 'Title, positive budget, and submission deadline are required.'];
        }

        $bannerUrl = $camp['banner_url'] ?? null;
        if ($bannerFile && !empty($bannerFile['name']) && (int)($bannerFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = self::saveSafeImageUpload($bannerFile, 'assets/uploads/campaigns', 'camp_' . $campaignId);
            if (empty($up['success'])) {
                return ['success' => false, 'error' => $up['error'] ?? 'Banner upload failed.'];
            }
            $bannerUrl = $up['relative_path'];
        }

        $newStatus = ($camp['status'] === 'CHANGES_REQUESTED') ? 'PENDING_APPROVAL' : $camp['status'];
        $allowedPlatforms = ['youtube', 'instagram', 'tiktok', 'facebook', 'x', 'linkedin'];
        $platform = strtolower((string)($data['platform'] ?? $camp['platform']));
        if (!in_array($platform, $allowedPlatforms, true)) {
            $platform = $camp['platform'];
        }

        try {
            Database::execute(
                "UPDATE campaigns SET
                    title = ?, product_name = ?, description = ?, requirements = ?, guidelines = ?,
                    category = ?, platform = ?, budget = ?, creators_required = ?, follower_range = ?,
                    target_audience = ?, min_followers = ?, engagement_requirement = ?,
                    deliverable_type = ?, retention_hours = ?, start_date = ?, deadline = ?, banner_url = ?, status = ?
                 WHERE id = ? AND brand_id = ?",
                [
                    $title,
                    trim((string)($data['product_name'] ?? '')) ?: null,
                    trim((string)($data['description'] ?? '')),
                    trim((string)($data['requirements'] ?? '')),
                    trim((string)($data['guidelines'] ?? '')) ?: null,
                    trim((string)($data['category'] ?? 'General')),
                    $platform,
                    $budget,
                    max(1, (int)($data['creators_required'] ?? 1)),
                    trim((string)($data['follower_range'] ?? 'Any')),
                    trim((string)($data['target_audience'] ?? '')) ?: null,
                    trim((string)($data['min_followers'] ?? '')) ?: null,
                    trim((string)($data['engagement_requirement'] ?? '')) ?: null,
                    trim((string)($data['deliverable_type'] ?? 'Sponsored Integration')),
                    max(1, (int)($data['retention_hours'] ?? 24)),
                    !empty($data['start_date']) ? $data['start_date'] : ($camp['start_date'] ?: date('Y-m-d')),
                    $deadline,
                    $bannerUrl,
                    $newStatus,
                    $campaignId,
                    $brandId,
                ]
            );

            // Sync held deposit amount & unreleased milestone amounts if campaign budget changed
            Database::execute(
                "UPDATE escrow_transactions SET amount = ? WHERE campaign_id = ? AND brand_id = ? AND transaction_type = 'DEPOSIT_SIMULATED' AND status = 'HELD'",
                [$budget, $campaignId, $brandId]
            );
            $existingMs = Database::query(
                "SELECT id, percentage, status FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC",
                [$campaignId]
            );
            $hasReleasedMs = false;
            foreach ($existingMs as $emsCheck) {
                if (strtoupper((string)$emsCheck['status']) === 'RELEASED') {
                    $hasReleasedMs = true;
                    break;
                }
            }
            if (!$hasReleasedMs && !empty($existingMs)) {
                $msRunning = 0.0;
                $msTotal = count($existingMs);
                foreach ($existingMs as $idx => $emsRow) {
                    if ($idx === $msTotal - 1) {
                        $msAmt = round(max(0.0, $budget - $msRunning), 2);
                    } else {
                        $msAmt = round($budget * ((float)$emsRow['percentage'] / 100.0), 2);
                        $msRunning += $msAmt;
                    }
                    Database::execute("UPDATE campaign_milestones SET amount = ? WHERE id = ? AND status != 'RELEASED'", [$msAmt, (int)$emsRow['id']]);
                }
            }

            self::addAuditLog('campaign', $campaignId, 'CAMPAIGN_UPDATED', "Updated '{$title}' (Budget: " . formatINR($budget) . ")", $brandId);
            $notifyCreatorIds = [];
            if (!empty($camp['selected_creator_id'])) {
                $notifyCreatorIds[(int)$camp['selected_creator_id']] = true;
            }
            $offerCreatorRows = Database::query(
                "SELECT DISTINCT creator_id FROM campaign_offers WHERE campaign_id = ? AND status IN ('PENDING','ACCEPTED')",
                [$campaignId]
            );
            foreach ($offerCreatorRows as $ocr) {
                $notifyCreatorIds[(int)$ocr['creator_id']] = true;
            }
            foreach (array_keys($notifyCreatorIds) as $relCreatorId) {
                if ($relCreatorId > 0) {
                    self::insertNotificationSafe(
                        $relCreatorId,
                        'Campaign Details Updated',
                        "Brand updated details for '{$title}' (Budget: " . formatINR($budget) . "). Review the latest brief.",
                        'campaign',
                        "campaigns/view.php?id={$campaignId}"
                    );
                }
            }
            return ['success' => true];
        } catch (Exception $e) {
            error_log("[CreatorTrust] updateBrandCampaign error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to save campaign changes.'];
        }
    }

    /**
     * Lock or unlock a campaign owned by the Brand (or overridden by Admin), persisting state to MySQL.
     */
    public static function toggleBrandCampaignLock(int $campaignId, int $brandId, bool $lock, ?int $actorId = null, bool $isAdmin = false): array {
        if (!Database::isConnected() || $campaignId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid campaign ID are required.'];
        }
        $camp = Database::fetch("SELECT id, brand_id, title, is_locked FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }
        if (!$isAdmin && (int)$camp['brand_id'] !== $brandId) {
            return ['success' => false, 'error' => 'Unauthorized: Only the campaign brand owner or Admin can change lock state.'];
        }

        $actor = $actorId ?: $brandId;
        try {
            if ($lock) {
                Database::execute(
                    "UPDATE campaigns SET is_locked = 1, locked_at = NOW(), locked_by = ? WHERE id = ?",
                    [$actor, $campaignId]
                );
                self::addAuditLog('campaign', $campaignId, 'CAMPAIGN_LOCKED', "Locked '{$camp['title']}'", $actor);
            } else {
                Database::execute(
                    "UPDATE campaigns SET is_locked = 0, locked_at = NULL, locked_by = NULL WHERE id = ?",
                    [$campaignId]
                );
                self::addAuditLog('campaign', $campaignId, 'CAMPAIGN_UNLOCKED', "Unlocked '{$camp['title']}'", $actor);
            }
            return ['success' => true, 'is_locked' => $lock ? 1 : 0];
        } catch (Exception $e) {
            error_log("[CreatorTrust] toggleBrandCampaignLock error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to update campaign lock state.'];
        }
    }

    /**
     * Build complete campaign management payload for the Brand Manage Campaign modal/drawer.
     */
    public static function getBrandCampaignManagePayload(int $campaignId, int $brandId, string $baseUrl = ''): ?array {
        $detail = self::getBrandCampaignDetail($campaignId, $brandId);
        if (!$detail) {
            return null;
        }
        $camp = $detail['campaign'];
        $offers = $detail['offers'] ?? [];
        $escrowTxs = $detail['escrow_transactions'] ?? [];
        $vLogs = $detail['verification_logs'] ?? [];

        $fmtFol = static function (int $f): string {
            if ($f >= 1000000) return round($f / 1000000, 1) . 'M';
            if ($f >= 1000) return round($f / 1000, 1) . 'K';
            return $f > 0 ? (string)$f : '—';
        };
        $resolveAv = static function (string $av, string $name, int $uid) use ($baseUrl): string {
            if (function_exists('crtAvatarUrl')) {
                return crtAvatarUrl($av, $name, $uid, $baseUrl);
            }
            return $av;
        };

        // Associated accepted creators (from selected_creator_id and ACCEPTED offers only — never fallback)
        $creatorsMap = [];
        if (!empty($camp['selected_creator_id'])) {
            $scId = (int)$camp['selected_creator_id'];
            $creatorsMap[$scId] = [
                'id' => $scId,
                'name' => (string)($camp['creator_name'] ?? 'Creator'),
                'handle' => (string)($camp['creator_handle'] ?? ''),
                'avatar_resolved' => $resolveAv((string)($camp['creator_avatar'] ?? ''), (string)($camp['creator_name'] ?? 'Creator'), $scId),
                'platform' => (string)($camp['creator_platform'] ?? $camp['platform'] ?? 'multi'),
                'niche' => (string)($camp['creator_niche'] ?? ''),
                'followers_count' => (int)($camp['creator_followers'] ?? 0),
                'followers_formatted' => $fmtFol((int)($camp['creator_followers'] ?? 0)),
                'engagement_rate' => !empty($camp['creator_engagement']) ? number_format((float)$camp['creator_engagement'], 1) . '%' : '—',
                'role_label' => 'Primary Assigned Creator',
            ];
        }

        $applications = [];
        $invitations = [];
        $pendingAppsCount = 0;
        $acceptedAppsCount = 0;
        $rejectedAppsCount = 0;

        foreach ($offers as $o) {
            $crId = (int)$o['creator_id'];
            $oSt = strtoupper((string)($o['status'] ?? 'PENDING'));
            $fol = (int)($o['followers_count'] ?? 0);

            if ($oSt === 'ACCEPTED' && !isset($creatorsMap[$crId])) {
                $creatorsMap[$crId] = [
                    'id' => $crId,
                    'name' => (string)$o['creator_name'],
                    'handle' => (string)($o['creator_handle'] ?? ''),
                    'avatar_resolved' => $resolveAv((string)($o['creator_avatar'] ?? ''), (string)$o['creator_name'], $crId),
                    'platform' => (string)($o['creator_platform'] ?? 'multi'),
                    'niche' => '',
                    'followers_count' => $fol,
                    'followers_formatted' => $fmtFol($fol),
                    'engagement_rate' => !empty($o['engagement_rate']) ? number_format((float)$o['engagement_rate'], 1) . '%' : '—',
                    'role_label' => 'Accepted Creator',
                ];
            }

            $entry = [
                'id' => (int)$o['id'],
                'creator_id' => $crId,
                'creator_name' => (string)$o['creator_name'],
                'creator_handle' => (string)($o['creator_handle'] ?? ''),
                'creator_avatar_resolved' => $resolveAv((string)($o['creator_avatar'] ?? ''), (string)$o['creator_name'], $crId),
                'followers_formatted' => $fmtFol($fol),
                'engagement_rate' => !empty($o['engagement_rate']) ? number_format((float)$o['engagement_rate'], 1) . '%' : '—',
                'status' => $oSt,
                'offered_amount_formatted' => function_exists('formatINR') ? formatINR((float)($o['offered_amount'] ?? $camp['budget'] ?? 0)) : number_format((float)($o['offered_amount'] ?? 0), 2),
                'created_at_formatted' => !empty($o['created_at']) ? date('M d, Y', strtotime($o['created_at'])) : '—',
                'parsed_meta' => function_exists('crtParseApplicationDetails') ? crtParseApplicationDetails((string)($o['message'] ?? '')) : ['pitch' => (string)($o['message'] ?? '')],
            ];

            if (($o['offer_type'] ?? 'APPLICATION') === 'APPLICATION') {
                $applications[] = $entry;
                if ($oSt === 'PENDING') $pendingAppsCount++;
                elseif ($oSt === 'ACCEPTED') $acceptedAppsCount++;
                elseif (in_array($oSt, ['REJECTED', 'DECLINED', 'EXPIRED'], true)) $rejectedAppsCount++;
            } else {
                $invitations[] = $entry;
            }
        }

        // All deliverables for this campaign (ordered newest first, matched to campaign & creator)
        $delivRows = Database::query(
            "SELECT d.*, u.name AS creator_name, u.handle AS creator_handle
             FROM deliverables d
             LEFT JOIN users u ON d.creator_id = u.id
             WHERE d.campaign_id = ?
             ORDER BY d.id DESC",
            [$campaignId]
        );
        $deliverables = [];
        $latestDeliv = $delivRows[0] ?? null;
        foreach ($delivRows as $d) {
            $snapStream = '';
            foreach ($vLogs as $vlItem) {
                if ((int)($vlItem['deliverable_id'] ?? 0) === (int)$d['id']) {
                    $evFiles = self::extractEvidenceFiles($vlItem['raw_headers'] ?? null);
                    if (!empty($evFiles)) {
                        $snapStream = rtrim($baseUrl, '/') . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($evFiles[count($evFiles) - 1]);
                    }
                }
            }
            $ytMatched = null;
            if (!empty($d['content_url']) && preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', (string)$d['content_url'], $ym)) {
                if (strcasecmp($ym[1], 'dQw4w9WgXcQ') !== 0) {
                    $ytMatched = $ym[1];
                }
            }
            $deliverables[] = [
                'id' => (int)$d['id'],
                'creator_id' => (int)($d['creator_id'] ?? 0),
                'creator_name' => (string)($d['creator_name'] ?? ($camp['creator_name'] ?? 'Creator')),
                'creator_handle' => (string)($d['creator_handle'] ?? ($camp['creator_handle'] ?? '')),
                'content_url' => (string)($d['content_url'] ?? ''),
                'status' => strtoupper((string)($d['status'] ?? 'PENDING')),
                'brand_review_status' => strtoupper((string)($d['brand_review_status'] ?? 'PENDING')),
                'checks_done' => (int)($d['current_check_count'] ?? 0),
                'checks_required' => (int)($d['required_check_count'] ?? 3),
                'submitted_at_formatted' => !empty($d['submitted_at']) ? date('M d, Y H:i', strtotime($d['submitted_at'])) : '—',
                'thumbnail_url' => $snapStream,
                'youtube_id' => $ytMatched,
                'notes' => (string)($d['notes'] ?? ''),
            ];
        }

        $campSnapshots = self::getBrandSnapshotsData($brandId, ['campaign_id' => $campaignId], $baseUrl);
        $campRetention = self::getBrandRetentionChecksData($brandId, ['campaign_id' => $campaignId], $baseUrl);

        $logsFormatted = [];
        foreach ($vLogs as $vl) {
            $logsFormatted[] = [
                'checkpoint' => (int)($vl['check_number'] ?? $vl['checkpoint_number'] ?? 1),
                'status' => strtoupper((string)($vl['status'] ?? 'PENDING')),
                'http_code' => !empty($vl['http_status_code']) ? (int)$vl['http_status_code'] : null,
                'checked_at_formatted' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime($vl['executed_at'])) : 'Scheduled',
                'details' => (string)($vl['response_summary'] ?? ($vl['details'] ?? '')),
            ];
        }

        $heldRow = null;
        $escrowStatus = 'UNFUNDED';
        $escrowRef = '';
        $txOut = [];
        foreach ($escrowTxs as $et) {
            if (!$escrowRef && !empty($et['reference_code'])) {
                $escrowRef = (string)$et['reference_code'];
            }
            if (($et['status'] ?? '') === 'HELD') {
                $heldRow = $et;
            }
            $txOut[] = [
                'id' => (int)$et['id'],
                'transaction_type' => (string)($et['transaction_type'] ?? ''),
                'amount_formatted' => function_exists('formatINR') ? formatINR((float)($et['amount'] ?? 0)) : number_format((float)($et['amount'] ?? 0), 2),
                'status' => strtoupper((string)($et['status'] ?? '')),
                'reference_code' => (string)($et['reference_code'] ?? ''),
                'created_at_formatted' => !empty($et['created_at']) ? date('M d, Y H:i', strtotime($et['created_at'])) : '—',
            ];
        }
        if (!empty($escrowTxs)) {
            $escrowStatus = strtoupper((string)($escrowTxs[0]['status'] ?? 'UNFUNDED'));
        }

        $campStatus = strtoupper((string)($camp['status'] ?? 'PENDING_APPROVAL'));
        $vChecks = (int)($latestDeliv['current_check_count'] ?? 0);
        $tChecks = (int)($latestDeliv['required_check_count'] ?? 3);

        return [
            'campaign' => [
                'id' => (int)$camp['id'],
                'title' => (string)$camp['title'],
                'product_name' => (string)($camp['product_name'] ?? ''),
                'description' => (string)($camp['description'] ?? ''),
                'requirements' => (string)($camp['requirements'] ?? ''),
                'category' => (string)($camp['category'] ?? 'General'),
                'platform' => (string)($camp['platform'] ?? 'youtube'),
                'status' => $campStatus,
                'deliverable_type' => (string)($camp['deliverable_type'] ?? 'Sponsored Deliverable'),
                'budget' => (float)($camp['budget'] ?? 0),
                'budget_formatted' => function_exists('formatINR') ? formatINR((float)($camp['budget'] ?? 0)) : number_format((float)($camp['budget'] ?? 0), 2),
                'deadline' => (string)($camp['deadline'] ?? ''),
                'deadline_formatted' => !empty($camp['deadline']) ? date('M d, Y', strtotime($camp['deadline'])) : '—',
                'retention_hours' => (int)($camp['retention_hours'] ?? 24),
                'retention_days' => (int)($camp['retention_days'] ?? 0),
                'preferred_payment_method' => (string)($camp['preferred_payment_method'] ?? 'SIMULATED_ESCROW'),
                'start_date' => (string)($camp['start_date'] ?? ''),
                'end_date' => (string)($camp['end_date'] ?? ''),
                'is_locked' => !empty($camp['is_locked']) ? 1 : 0,
                'locked_at_formatted' => !empty($camp['locked_at']) ? date('M d, Y H:i', strtotime($camp['locked_at'])) : null,
                'is_editable' => !empty($camp['is_editable']) ? 1 : 0,
                'progress_percentage' => self::computeCampaignProgress($campStatus, $vChecks, $tChecks),
                'detail_url' => rtrim($baseUrl, '/') . '/campaigns/view.php?id=' . (int)$camp['id'],
                'can_fund_escrow' => !$heldRow && !in_array($campStatus, ['SETTLED', 'CANCELLED', 'REJECTED'], true),
                'can_release_escrow' => $heldRow && $campStatus === 'READY_FOR_RELEASE',
                'can_refund_escrow' => (bool)$heldRow && !in_array($campStatus, ['SETTLED', 'CANCELLED'], true),
            ],
            'creators' => array_values($creatorsMap),
            'applications' => $applications,
            'application_counts' => [
                'total' => count($applications),
                'pending' => $pendingAppsCount,
                'accepted' => $acceptedAppsCount,
                'rejected' => $rejectedAppsCount,
            ],
            'invitations' => $invitations,
            'deliverables' => $deliverables,
            'snapshots' => $campSnapshots['items'] ?? [],
            'retention_monitoring' => $campRetention['items'] ?? [],
            'verification_logs' => $logsFormatted,
            'milestone_summary' => self::getCampaignMilestoneSummary($campaignId),
            'escrow' => [
                'status' => $escrowStatus,
                'reference_code' => $escrowRef,
                'transactions' => $txOut,
            ],
        ];
    }

    /**
     * Discover verified active creators with real DB collaboration counts, niche, followers & engagement filters.
     */
    public static function getBrandCreatorsDirectory(int $brandId, array $filters = []): array {
        if (!Database::isConnected()) {
            return [];
        }
        try {
            $sql = "SELECT u.id, u.name, u.email, u.status, u.handle, u.platform, u.bio, u.avatar_url,
                           u.niche, u.followers_count, u.engagement_rate, u.created_at,
                           (SELECT COUNT(*) FROM campaigns c WHERE c.selected_creator_id = u.id AND c.status = 'SETTLED') AS completed_collabs,
                           (SELECT COUNT(*) FROM campaigns c WHERE c.selected_creator_id = u.id AND c.status IN ('FUNDS_HELD','VERIFYING','READY_FOR_RELEASE')) AS active_collabs,
                           (SELECT COUNT(*) FROM deliverables d WHERE d.creator_id = u.id AND d.status = 'VERIFIED') AS verified_deliverables,
                           (SELECT COUNT(*) FROM deliverables d WHERE d.creator_id = u.id) AS total_deliverables
                    FROM users u
                    WHERE u.role = 'creator' AND u.status != 'SUSPENDED'";
            $params = [];

            if (!empty($filters['platform']) && $filters['platform'] !== 'all') {
                $sql .= " AND u.platform = ?";
                $params[] = strtolower((string)$filters['platform']);
            }
            if (!empty($filters['category']) && $filters['category'] !== 'all') {
                $sql .= " AND (u.niche = ? OR u.niche LIKE ?)";
                $params[] = (string)$filters['category'];
                $params[] = '%' . (string)$filters['category'] . '%';
            }
            if (!empty($filters['min_followers'])) {
                $sql .= " AND COALESCE(u.followers_count, 0) >= ?";
                $params[] = (int)$filters['min_followers'];
            }
            if (!empty($filters['min_engagement'])) {
                $sql .= " AND COALESCE(u.engagement_rate, 0) >= ?";
                $params[] = (float)$filters['min_engagement'];
            }
            if (!empty($filters['search'])) {
                $q = '%' . trim((string)$filters['search']) . '%';
                $sql .= " AND (u.name LIKE ? OR u.handle LIKE ? OR u.niche LIKE ? OR u.bio LIKE ?)";
                $params[] = $q;
                $params[] = $q;
                $params[] = $q;
                $params[] = $q;
            }
            $sql .= " ORDER BY completed_collabs DESC, COALESCE(u.followers_count, 0) DESC, u.id ASC";
            $rows = Database::query($sql, $params);
            $inviteMap = [];
            if ($brandId > 0) {
                $invRows = Database::query(
                    "SELECT co.id, co.campaign_id, co.creator_id, co.offer_type, co.status, co.created_at, co.responded_at, c.title AS campaign_title
                     FROM campaign_offers co
                     INNER JOIN campaigns c ON co.campaign_id = c.id
                     WHERE c.brand_id = ?
                     ORDER BY co.id DESC",
                    [$brandId]
                );
                foreach ($invRows as $ir) {
                    $cidKey = (int)$ir['creator_id'];
                    $inviteMap[$cidKey][] = $ir;
                }
            }
            foreach ($rows as &$r) {
                $vTot = (int)($r['total_deliverables'] ?? 0);
                $vOk = (int)($r['verified_deliverables'] ?? 0);
                $comp = (int)($r['completed_collabs'] ?? 0);
                $r['rating'] = $comp > 0 ? number_format(min(5.0, 4.6 + ($vTot > 0 ? ($vOk / $vTot) * 0.4 : 0.3)), 1) : null;
                $r['niche'] = $r['niche'] ?: 'Multi-Category';
                $r['followers_count'] = (int)($r['followers_count'] ?? 0);
                $r['engagement_rate'] = (float)($r['engagement_rate'] ?? 0);
                $crInvs = array_values(array_filter($inviteMap[(int)$r['id']] ?? [], fn($x) => ($x['offer_type'] ?? '') === 'INVITATION'));
                $r['brand_invitations'] = $crInvs;
                $r['brand_offers_all'] = $inviteMap[(int)$r['id']] ?? [];
                $r['latest_invite_status'] = !empty($crInvs) ? strtoupper((string)($crInvs[0]['status'] ?? '')) : '';
            }
            return $rows;
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandCreatorsDirectory error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Public profile summary for a creator clicked in Brand Discover Creators modal.
     */
    public static function getCreatorPublicProfileForBrand(int $creatorId, int $brandId): ?array {
        if (!Database::isConnected() || $creatorId <= 0) {
            return null;
        }
        $u = Database::fetch(
            "SELECT id, name, email, handle, platform, status, bio, website, social_links, avatar_url, niche, followers_count, engagement_rate, created_at
             FROM users WHERE id = ? AND role = 'creator' AND status != 'SUSPENDED' LIMIT 1",
            [$creatorId]
        );
        if (!$u) {
            return null;
        }
        $stats = Database::fetch(
            "SELECT
                SUM(CASE WHEN status = 'SETTLED' THEN 1 ELSE 0 END) AS completed_collabs,
                SUM(CASE WHEN status IN ('FUNDS_HELD','VERIFYING','READY_FOR_RELEASE') THEN 1 ELSE 0 END) AS active_collabs
             FROM campaigns WHERE selected_creator_id = ?",
            [$creatorId]
        );
        $pastWorks = Database::query(
            "SELECT c.id, c.title, c.platform, c.category, c.status, c.budget, b.name AS brand_name
             FROM campaigns c
             LEFT JOIN users b ON c.brand_id = b.id
             WHERE c.selected_creator_id = ? AND c.status = 'SETTLED'
             ORDER BY c.id DESC LIMIT 6",
            [$creatorId]
        );
        $portfolioDelivs = Database::query(
            "SELECT d.id, d.campaign_id, d.content_url, d.platform, d.status, d.submitted_at,
                    c.title AS campaign_title, b.name AS brand_name
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             LEFT JOIN users b ON c.brand_id = b.id
             WHERE d.creator_id = ? AND d.status IN ('VERIFIED', 'VERIFYING')
             ORDER BY d.id DESC LIMIT 6",
            [$creatorId]
        );
        $brandOffers = [];
        if ($brandId > 0) {
            $brandOffers = Database::query(
                "SELECT co.id, co.campaign_id, co.offer_type, co.status, co.offered_amount, co.created_at, co.responded_at,
                        c.title AS campaign_title
                 FROM campaign_offers co
                 INNER JOIN campaigns c ON co.campaign_id = c.id
                 WHERE c.brand_id = ? AND co.creator_id = ?
                 ORDER BY co.id DESC",
                [$brandId, $creatorId]
            );
        }
        $socialParsed = json_decode((string)($u['social_links'] ?? ''), true);
        if (!is_array($socialParsed)) {
            $socialParsed = [];
        }
        $u['completed_collabs'] = (int)($stats['completed_collabs'] ?? 0);
        $u['active_collabs'] = (int)($stats['active_collabs'] ?? 0);
        $u['past_collaborations'] = $pastWorks;
        $u['portfolio_deliverables'] = $portfolioDelivs;
        $u['brand_offers'] = $brandOffers;
        $u['social_links_parsed'] = $socialParsed;
        $u['member_since'] = !empty($u['created_at']) ? date('M Y', strtotime((string)$u['created_at'])) : 'Member';
        return $u;
    }

    /**
     * Brand Applications list with parsed creator metadata.
     */
    public static function getBrandApplications(int $brandId, array $filters = []): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        $sql = "SELECT co.*, c.title AS campaign_title, c.platform, c.category, c.budget, c.status AS campaign_status, c.deadline,
                       c.deliverable_type, c.banner_url,
                       u.name AS creator_name, u.email AS creator_email, u.handle AS creator_handle,
                       u.avatar_url AS creator_avatar, u.platform AS creator_platform, u.bio AS creator_bio,
                       u.followers_count, u.engagement_rate, u.niche
                FROM campaign_offers co
                INNER JOIN campaigns c ON co.campaign_id = c.id
                INNER JOIN users u ON co.creator_id = u.id
                WHERE c.brand_id = ? AND co.offer_type = 'APPLICATION'";
        $params = [$brandId];
        if (!empty($filters['campaign_id'])) {
            $sql .= " AND co.campaign_id = ?";
            $params[] = (int)$filters['campaign_id'];
        }
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $sql .= " AND co.status = ?";
            $params[] = strtoupper((string)$filters['status']);
        }
        if (!empty($filters['search'])) {
            $q = '%' . trim((string)$filters['search']) . '%';
            $sql .= " AND (u.name LIKE ? OR u.handle LIKE ? OR c.title LIKE ? OR c.deliverable_type LIKE ? OR co.message LIKE ?)";
            $params[] = $q;
            $params[] = $q;
            $params[] = $q;
            $params[] = $q;
            $params[] = $q;
        }
        $sql .= " ORDER BY FIELD(co.status, 'PENDING', 'ACCEPTED', 'REJECTED', 'DECLINED', 'EXPIRED'), co.created_at DESC, co.id DESC";
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['parsed_meta'] = crtParseApplicationDetails((string)($r['message'] ?? ''));
        }
        return $rows;
    }

    /**
     * Single application detail strictly scoped to the owning Brand.
     */
    public static function getBrandApplicationDetail(int $offerId, int $brandId): ?array {
        if (!Database::isConnected() || $offerId <= 0 || $brandId <= 0) {
            return null;
        }
        $row = Database::fetch(
            "SELECT co.*, c.brand_id, c.title AS campaign_title, c.platform, c.category, c.budget, c.status AS campaign_status, c.deadline, c.deliverable_type,
                    u.name AS creator_name, u.email AS creator_email, u.handle AS creator_handle, u.avatar_url AS creator_avatar, u.platform AS creator_platform, u.bio AS creator_bio,
                    u.followers_count, u.engagement_rate, u.niche
             FROM campaign_offers co
             INNER JOIN campaigns c ON co.campaign_id = c.id
             INNER JOIN users u ON co.creator_id = u.id
             WHERE co.id = ? AND c.brand_id = ? LIMIT 1",
            [$offerId, $brandId]
        );
        if (!$row) return null;
        $row['parsed_meta'] = crtParseApplicationDetails((string)($row['message'] ?? ''));
        return $row;
    }

    /**
     * All invitations sent by the Brand.
     */
    public static function getBrandInvitations(int $brandId): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        return Database::query(
            "SELECT co.*, co.escrow_status AS offer_escrow_status, c.title AS campaign_title, c.platform, c.category, c.budget, c.status AS campaign_status, c.deadline, c.selected_creator_id,
                    (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_status,
                    (SELECT et.payment_mode FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_payment_mode,
                    (SELECT epo.status FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS latest_order_status,
                    (SELECT epo.tx_reference FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS latest_tx_reference,
                    (SELECT epo.payment_method FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS latest_payment_method,
                    (SELECT COALESCE(epo.verified_at, epo.created_at) FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS latest_order_at,
                    u.name AS creator_name, u.email AS creator_email, u.handle AS creator_handle, u.avatar_url AS creator_avatar,
                    u.platform AS creator_platform, u.followers_count, u.engagement_rate, u.niche
             FROM campaign_offers co
             INNER JOIN campaigns c ON co.campaign_id = c.id
             INNER JOIN users u ON co.creator_id = u.id
             WHERE c.brand_id = ? AND co.offer_type = 'INVITATION'
             ORDER BY co.created_at DESC, co.id DESC",
            [$brandId]
        );
    }

    /**
     * Brand invitation-linked deposit & checkout transaction history for My Invitations.
     */
    public static function getBrandInvitationDepositHistory(int $brandId, int $limit = 15): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        $lim = max(1, min(50, $limit));
        try {
            return Database::query(
                "SELECT epo.id, epo.campaign_id, epo.base_amount, epo.amount, epo.payment_method, epo.gateway,
                        epo.tx_reference, epo.status AS order_status, epo.failure_reason,
                        COALESCE(epo.verified_at, epo.created_at) AS tx_date,
                        c.title AS campaign_title, cr.name AS creator_name, cr.handle AS creator_handle
                 FROM escrow_payment_orders epo
                 INNER JOIN campaigns c ON epo.campaign_id = c.id
                 LEFT JOIN users cr ON COALESCE(epo.creator_id, c.selected_creator_id) = cr.id
                 WHERE epo.brand_id = ?
                 ORDER BY epo.id DESC
                 LIMIT {$lim}",
                [$brandId]
            );
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getBrandInvitationDepositHistory error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Cancel a PENDING brand invitation (ownership checked).
     */
    public static function cancelBrandInvitation(int $offerId, int $brandId): array {
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        $row = Database::fetch(
            "SELECT co.*, c.brand_id, c.is_locked, c.title AS campaign_title, c.status AS campaign_status, c.selected_creator_id
             FROM campaign_offers co
             INNER JOIN campaigns c ON co.campaign_id = c.id
             WHERE co.id = ? AND c.brand_id = ? AND co.offer_type = 'INVITATION' LIMIT 1",
            [$offerId, $brandId]
        );
        if (!$row) {
            return ['success' => false, 'error' => 'Invitation not found or unauthorized.'];
        }
        if (!empty($row['is_locked'])) {
            return ['success' => false, 'error' => 'This campaign is locked. Unlock it before modifying invitations.'];
        }
        if (($row['status'] ?? '') !== 'PENDING') {
            return ['success' => false, 'error' => 'Only pending invitations can be cancelled.'];
        }
        $pdo = Database::getConnection();
        $startedTx = false;
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }
            Database::execute("UPDATE campaign_offers SET status = 'EXPIRED', responded_at = NOW() WHERE id = ?", [$offerId]);
            $remainingRow = Database::fetch(
                "SELECT COUNT(*) AS cnt FROM campaign_offers WHERE campaign_id = ? AND offer_type = 'INVITATION' AND status = 'PENDING'",
                [(int)$row['campaign_id']]
            );
            if (($row['campaign_status'] ?? '') === 'OFFERED'
                && (int)($remainingRow['cnt'] ?? 0) === 0
                && (empty($row['selected_creator_id']) || (int)$row['selected_creator_id'] === (int)$row['creator_id'])
            ) {
                Database::execute("UPDATE campaigns SET selected_creator_id = NULL, status = 'APPROVED' WHERE id = ?", [(int)$row['campaign_id']]);
            }
            if ($startedTx && $pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }
            self::insertNotificationSafe(
                (int)$row['creator_id'],
                'Campaign Invitation Withdrawn',
                "The invitation for '{$row['campaign_title']}' was withdrawn by the brand.",
                'offer',
                'campaigns/offers.php?tab=invitations',
                (int)$row['campaign_id'],
                $offerId
            );
            self::addAuditLog('offer', $offerId, 'INVITATION_CANCELLED', "Cancelled invitation on Campaign #{$row['campaign_id']}", $brandId);
            return ['success' => true];
        } catch (Exception $e) {
            if ($startedTx && $pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Accepted/Active collaborations for the logged-in Brand.
     */
    public static function getBrandCollaborations(int $brandId): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        $rows = Database::query(
            "SELECT c.*,
                    cr.name AS creator_name, cr.handle AS creator_handle, cr.email AS creator_email,
                    cr.avatar_url AS creator_avatar, cr.platform AS creator_platform, cr.followers_count, cr.engagement_rate,
                    d.id AS deliverable_id, d.content_url, d.status AS deliverable_status, d.brand_review_status,
                    d.submitted_at, COALESCE(d.current_check_count, 0) AS verified_checks, COALESCE(d.required_check_count, 3) AS total_checks,
                    COALESCE(
                        (SELECT 'HELD' FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD' LIMIT 1),
                        (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1)
                    ) AS escrow_status,
                    COALESCE(
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD' ORDER BY et.id DESC LIMIT 1),
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1)
                    ) AS escrow_reference,
                    (SELECT pi.invoice_number FROM payment_invoices pi WHERE pi.campaign_id = c.id ORDER BY pi.id DESC LIMIT 1) AS invoice_number,
                    (SELECT co.responded_at FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = c.selected_creator_id AND co.status = 'ACCEPTED' ORDER BY co.id DESC LIMIT 1) AS accepted_at
             FROM campaigns c
             INNER JOIN users cr ON c.selected_creator_id = cr.id
             LEFT JOIN deliverables d ON d.id = (
                 SELECT d2.id FROM deliverables d2
                 WHERE d2.campaign_id = c.id
                   AND d2.creator_id = c.selected_creator_id
                   AND EXISTS (SELECT 1 FROM escrow_transactions et3 WHERE et3.campaign_id = c.id AND et3.status IN ('HELD','RELEASED'))
                 ORDER BY d2.id DESC LIMIT 1
             )
             WHERE c.brand_id = ?
               AND c.selected_creator_id IS NOT NULL
               AND (
                   UPPER(c.status) != 'OFFERED'
                   OR EXISTS (SELECT 1 FROM campaign_offers co2 WHERE co2.campaign_id = c.id AND co2.creator_id = c.selected_creator_id AND co2.status = 'ACCEPTED')
               )
             ORDER BY FIELD(UPPER(c.status), 'AWAITING_PAYMENT', 'ACCEPTED', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'REVIEW_REQUIRED', 'READY_FOR_RELEASE', 'SETTLED'), c.id DESC",
            [$brandId]
        );
        foreach ($rows as &$r) {
            $r['progress_percentage'] = self::computeCampaignProgress($r['status'] ?? 'FUNDS_HELD', (int)($r['verified_checks'] ?? 0), (int)($r['total_checks'] ?? 3));
        }
        return $rows;
    }

    /**
     * Deliverables + system verification telemetry + brand review state for a Brand's campaigns.
     */
    public static function getBrandDeliverables(int $brandId, ?int $campaignId = null, ?int $creatorId = null): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        self::ensureWorkflowSchemaEnhancements();
        $sql = "SELECT d.*, c.title AS campaign_title, c.budget, c.status AS campaign_status, c.deliverable_type,
                    c.retention_days, c.retention_hours, c.deadline, c.brand_id, c.banner_url,
                    cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar,
                    cr.platform AS creator_platform
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             INNER JOIN users cr ON d.creator_id = cr.id
             WHERE c.brand_id = ?
               AND (c.selected_creator_id IS NULL OR d.creator_id = c.selected_creator_id)
               AND EXISTS (SELECT 1 FROM escrow_transactions et3 WHERE et3.campaign_id = c.id AND et3.status IN ('HELD','RELEASED'))";
        $params = [$brandId];
        if ($campaignId !== null && $campaignId > 0) {
            $sql .= " AND d.campaign_id = ?";
            $params[] = $campaignId;
        }
        if ($creatorId !== null && $creatorId > 0) {
            $sql .= " AND d.creator_id = ?";
            $params[] = $creatorId;
        }
        $sql .= " ORDER BY d.submitted_at DESC, d.id DESC";
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['verification_logs'] = self::getVerificationLogs((int)$r['campaign_id'], (int)$r['creator_id']);
            $hist = json_decode((string)($r['revision_history'] ?? '[]'), true);
            $r['revision_history_list'] = is_array($hist) ? $hist : [];
            $snaps = [];
            $latestCap = null;
            $baseUrl = defined('BASE_URL') ? BASE_URL : '';
            $csRows = Database::query(
                "SELECT * FROM content_snapshots WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                [(int)$r['id']]
            );
            foreach ($csRows as $csr) {
                $rawF = (string)($csr['file_path'] ?: ($csr['file_name'] ?? ''));
                $validAbs = class_exists('ContentVerificationService') ? ContentVerificationService::resolveValidSnapshotFile($rawF) : null;
                $bn = $validAbs ? basename($validAbs) : null;
                $capSt = ($csr['capture_status'] ?? '') === 'CAPTURED' && $bn ? 'CAPTURED' : (string)($csr['capture_status'] ?? 'CAPTURE_UNAVAILABLE');
                $snObj = [
                    'id' => (int)$csr['id'],
                    'check_number' => (int)($csr['check_number'] ?? 0),
                    'checkpoint_label' => (string)($csr['checkpoint_label'] ?? ''),
                    'capture_status' => $capSt,
                    'capture_outcome' => (string)($csr['capture_outcome'] ?? ($capSt === 'CAPTURED' ? 'CAPTURED' : 'CAPTURE_UNAVAILABLE')),
                    'capture_diagnostics' => (string)($csr['capture_diagnostics'] ?? ''),
                    'failure_reason' => (string)($csr['failure_reason'] ?? ''),
                    'filename' => $bn,
                    'image_url' => $bn ? ($baseUrl . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($bn)) : null,
                    'download_url' => $bn ? ($baseUrl . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($bn) . '&download=1') : null,
                    'http_code' => !empty($csr['http_status_code']) ? (int)$csr['http_status_code'] : null,
                    'similarity_pct' => isset($csr['similarity_pct']) && $csr['similarity_pct'] !== null ? (float)$csr['similarity_pct'] : null,
                    'comparison_status' => $csr['comparison_status'] ?? null,
                    'comparison_notes' => $csr['comparison_notes'] ?? null,
                    'captured_at' => (string)($csr['captured_at'] ?? ''),
                ];
                $snaps[] = $snObj;
                if ($bn && $latestCap === null) {
                    $latestCap = $snObj;
                } elseif ($bn && $snObj['check_number'] >= ($latestCap['check_number'] ?? -1)) {
                    $latestCap = $snObj;
                }
            }
            $r['snapshots'] = $snaps;
            $r['latest_captured_snapshot'] = $latestCap;
            $mediaBase = basename((string)($r['uploaded_media_file'] ?? ''));
            $mediaAbs = ($mediaBase !== '' && preg_match('/^[a-zA-Z0-9_.-]+$/', $mediaBase))
                ? realpath(__DIR__ . '/../uploads/evidence/' . $mediaBase)
                : false;
            $r['uploaded_media_url'] = ($mediaAbs && is_file($mediaAbs))
                ? ($baseUrl . '/brand.php?tab=deliverables&media_file=' . urlencode($mediaBase))
                : null;
        }
        return $rows;
    }

    /**
     * Brand reviews a submitted deliverable: Approve Content, Reject Content (with structured reason), or Request Corrections.
     * Approval makes Stage 2 (40%) eligible for release without requiring retention checks 2 & 3 to finish first,
     * and NEVER auto-releases Stage 2 or Stage 3 payouts.
     */
    public static function reviewBrandDeliverable(int $deliverableId, int $brandId, string $decision, string $notes = '', string $rejectionReason = ''): array {
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        self::ensureWorkflowSchemaEnhancements();
        $decision = strtoupper(trim($decision));
        if (!in_array($decision, ['APPROVED', 'REJECTED', 'REVISION_REQUESTED'], true)) {
            return ['success' => false, 'error' => 'Invalid review action.'];
        }
        $pdo = Database::getConnection();
        $startedTx = false;
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }
            $row = Database::fetch(
                "SELECT d.*, c.brand_id, c.selected_creator_id, c.title AS campaign_title, c.status AS campaign_status, c.retention_days,
                        b.name AS brand_name, cr.name AS creator_name
                 FROM deliverables d
                 INNER JOIN campaigns c ON d.campaign_id = c.id
                 INNER JOIN users b ON c.brand_id = b.id
                 INNER JOIN users cr ON d.creator_id = cr.id
                 WHERE d.id = ? AND c.brand_id = ? LIMIT 1 FOR UPDATE",
                [$deliverableId, $brandId]
            );
            if (!$row) {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Deliverable not found or unauthorized.'];
            }
            $delivCreatorId = (int)($row['creator_id'] ?? 0);
            $assignedCreatorId = (int)($row['selected_creator_id'] ?? 0);
            $matchesCollab = $delivCreatorId > 0 && (
                $assignedCreatorId === $delivCreatorId
                || ($assignedCreatorId <= 0 && (bool)Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? AND status = 'ACCEPTED' LIMIT 1", [(int)$row['campaign_id'], $delivCreatorId]))
            );
            if (!$matchesCollab) {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Deliverable does not belong to the assigned creator for this campaign.'];
            }
            $hasActiveHold = (bool)Database::fetch(
                "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1",
                [(int)$row['campaign_id']]
            );
            if (!$hasActiveHold) {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Escrow funds must be deposited and held before reviewing or approving deliverables.'];
            }
            if (trim((string)($row['content_url'] ?? '')) === '') {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Creator has not submitted a deliverable URL yet.'];
            }
            $linkSt = strtoupper((string)($row['link_status'] ?? 'PENDING'));
            $delivSt = strtoupper((string)($row['status'] ?? 'PENDING'));
            $curBrSt = strtoupper((string)($row['brand_review_status'] ?? 'PENDING'));
            if ($decision === 'APPROVED' && $curBrSt === 'APPROVED') {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate approval blocked: This content submission is already approved.'];
            }
            if ($decision === 'REJECTED' && $curBrSt === 'REJECTED') {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate rejection blocked: This submission is already rejected and awaiting creator resubmission.'];
            }
            if ($decision === 'APPROVED' && ($delivSt === 'FAILED' || in_array($linkSt, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true))) {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'This content link failed automated availability verification and cannot be approved until the creator submits a valid link.'];
            }
            $cleanNotes = trim($notes);
            $cleanReason = trim($rejectionReason);
            if ($decision === 'REJECTED') {
                if ($cleanReason === '' && $cleanNotes === '') {
                    if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Please enter a rejection reason explaining what the creator must fix.'];
                }
                if ($cleanReason === '') {
                    $cleanReason = $cleanNotes;
                }
            }
            if ($decision === 'REVISION_REQUESTED' && $cleanNotes === '' && $cleanReason === '') {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Please enter clear revision feedback for the creator.'];
            }
            if (in_array((string)$row['campaign_status'], ['SETTLED', 'CANCELLED'], true)) {
                if ($startedTx && $pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Settled or cancelled collaborations cannot be revised.'];
            }

            $combinedReason = $decision === 'REJECTED'
                ? ($cleanNotes !== '' && $cleanNotes !== $cleanReason ? "{$cleanReason}: {$cleanNotes}" : $cleanReason)
                : ($decision === 'REVISION_REQUESTED'
                    ? ($cleanReason !== '' && $cleanNotes !== '' ? "{$cleanReason}: {$cleanNotes}" : ($cleanNotes !== '' ? $cleanNotes : $cleanReason))
                    : ($cleanNotes !== '' ? $cleanNotes : 'Content reviewed and approved by Brand Sponsor.'));

            $eventKey = match ($decision) {
                'APPROVED' => 'BRAND_APPROVED',
                'REJECTED' => 'BRAND_REJECTED',
                default => 'REVISION_REQUESTED',
            };

            $hist = json_decode((string)($row['revision_history'] ?? '[]'), true);
            if (!is_array($hist)) $hist = [];
            $hist[] = [
                'event' => $eventKey,
                'actor' => 'Brand Sponsor',
                'actor_id' => $brandId,
                'content_url' => (string)($row['content_url'] ?? ''),
                'rejection_reason' => $decision !== 'APPROVED' ? $cleanReason : null,
                'note' => $combinedReason,
                'at' => date('Y-m-d H:i:s'),
            ];

            $collabId = !empty($row['collaboration_id']) ? (int)$row['collaboration_id'] : self::resolveCollaborationId((int)$row['campaign_id'], (int)$row['creator_id']);
            Database::execute(
                "UPDATE deliverables
                 SET collaboration_id = COALESCE(collaboration_id, ?),
                     brand_review_status = ?, brand_review_notes = ?, rejection_reason = ?, reviewed_by = ?, revision_history = ?, reviewed_at = NOW()
                 WHERE id = ?",
                [
                    $collabId,
                    $decision,
                    $cleanNotes !== '' ? $cleanNotes : ($decision !== 'APPROVED' ? $combinedReason : null),
                    $decision !== 'APPROVED' ? substr(($cleanReason ?: $cleanNotes), 0, 160) : null,
                    $brandId,
                    json_encode($hist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $deliverableId,
                ]
            );

            $cid = (int)$row['campaign_id'];
            $creatorId = (int)$row['creator_id'];
            $brandName = trim((string)($row['brand_name'] ?? 'Brand Sponsor'));
            $creatorName = trim((string)($row['creator_name'] ?? "Creator #{$creatorId}"));
            $revRound = count($hist);
            $notifEvtKey = 'review_' . strtolower($decision) . '_d' . $deliverableId . '_r' . $revRound;
            if ($decision === 'APPROVED') {
                Database::execute(
                    "UPDATE deliverables SET status = 'VERIFYING' WHERE id = ? AND status = 'PENDING'",
                    [$deliverableId]
                );
                // Verification begins ONLY AFTER Brand approves content: trigger Hour 1 Check #1 now (Hour 12 & Hour 24 stay PENDING)
                $pendingH1 = Database::fetch(
                    "SELECT id FROM verification_logs WHERE deliverable_id = ? AND check_number = 1 AND status = 'PENDING' ORDER BY id DESC LIMIT 1",
                    [$deliverableId]
                );
                if ($pendingH1 && class_exists('ContentVerificationService')) {
                    $h1LogId = (int)$pendingH1['id'];
                    $initVerif = ContentVerificationService::verifyDeliverableNow(
                        $deliverableId,
                        false,
                        'AUTO_SUBMIT',
                        ContentVerificationService::checkpointLabelForNumber(1),
                        1,
                        $h1LogId,
                        'approve_h1_' . $deliverableId . '_' . substr(md5((string)$row['content_url']), 0, 8),
                        $brandId
                    );
                    if (in_array((string)($initVerif['link_status'] ?? 'PENDING'), ['VERIFIED', 'INACCESSIBLE'], true)) {
                        ContentVerificationService::enqueueBackgroundScreenshotJob($cid, $deliverableId, 1, $h1LogId);
                    }
                }
                $verCntAfterApprove = (int)(Database::fetch(
                    "SELECT COUNT(DISTINCT check_number) AS c FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'VERIFIED'",
                    [$deliverableId]
                )['c'] ?? 0);
                Database::execute(
                    "UPDATE deliverables SET current_check_count = ? WHERE id = ?",
                    [$verCntAfterApprove, $deliverableId]
                );
                // Recompute retention tracker to check if 3/3 checks & retention period already elapsed without violation
                $updatedRow = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$deliverableId]);
                $campFresh = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$cid]);
                $tracker = self::computeRetentionTracker($campFresh ?: $row, $updatedRow ?: $row, self::getVerificationLogs($cid, $creatorId));
                $readyFinal = empty($tracker['has_violation'])
                    && !empty($tracker['all_three_passed'])
                    && !empty($tracker['retention_completed']);
                $targetCampSt = !empty($tracker['has_violation']) ? 'REVIEW_REQUIRED' : ($readyFinal ? 'READY_FOR_RELEASE' : 'VERIFYING');
                Database::execute(
                    "UPDATE campaigns SET status = ? WHERE id = ? AND status NOT IN ('SETTLED','CANCELLED')",
                    [$targetCampSt, $cid]
                );

                // Unlock previously released first 10% payment ONLY when deliverable & campaign states are valid and unflagged
                $updatedDelivSt = strtoupper((string)($updatedRow['status'] ?? 'PENDING'));
                $updatedLinkSt = strtoupper((string)($updatedRow['link_status'] ?? 'PENDING'));
                $updatedBrSt = strtoupper((string)($updatedRow['brand_review_status'] ?? 'PENDING'));
                $canUnlockFirst = empty($tracker['has_violation'])
                    && $updatedBrSt === 'APPROVED'
                    && !in_array($updatedDelivSt, ['FAILED', 'FLAGGED'], true)
                    && !in_array($updatedLinkSt, ['FAILED', 'INVALID_LINK'], true)
                    && strtoupper($targetCampSt) !== 'REVIEW_REQUIRED';
                if ($canUnlockFirst) {
                    $lockedSetts = Database::query(
                        "SELECT s.id, s.escrow_id, s.settled_amount
                         FROM settlements s
                         WHERE s.campaign_id = ? AND s.creator_id = ? AND s.withdrawal_status = 'LOCKED'
                         ORDER BY s.id ASC FOR UPDATE",
                        [$cid, $creatorId]
                    );
                    foreach ($lockedSetts as $lSett) {
                        $lsId = (int)$lSett['id'];
                        $lsAmt = round((float)$lSett['settled_amount'], 2);
                        $lsEscrowId = (int)($lSett['escrow_id'] ?? 0);
                        $unlockedRows = Database::execute(
                            "UPDATE settlements SET withdrawal_status = 'AVAILABLE', unlocked_at = NOW() WHERE id = ? AND withdrawal_status = 'LOCKED'",
                            [$lsId]
                        );
                        if ($unlockedRows > 0 && $lsAmt > 0) {
                            Database::execute(
                                "UPDATE users SET simulated_balance = ROUND(simulated_balance + ?, 2) WHERE id = ?",
                                [$lsAmt, $creatorId]
                            );
                            $freshCrAvail = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? 0), 2);
                            if ($lsEscrowId > 0) {
                                Database::execute(
                                    "UPDATE wallet_transactions
                                     SET status = 'COMPLETED', balance_after = ?, notes = ?
                                     WHERE user_id = ? AND related_escrow_tx_id = ? AND transaction_type = 'CREATOR_PAYMENT'",
                                    [
                                        $freshCrAvail,
                                        substr("First Payment – Available for Withdrawal ('{$row['campaign_title']}')", 0, 255),
                                        $creatorId,
                                        $lsEscrowId,
                                    ]
                                );
                            }
                            self::insertNotificationSafe(
                                $creatorId,
                                'First Payment Available for Withdrawal',
                                "Your submitted content has been approved! Your first payment is now available for withdrawal. (" . formatINR($lsAmt) . " for '{$row['campaign_title']}').",
                                'settlement',
                                'wallet.php',
                                $cid,
                                $collabId,
                                'first_pay_unlock_' . $lsId
                            );
                            Database::execute(
                                "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                                 VALUES ('settlement', ?, 'FIRST_PAYMENT_UNLOCKED', 'LOCKED', ?, ?, ?)",
                                [
                                    $cid,
                                    "Unlocked first 10% payment (" . formatINR($lsAmt) . ") for Creator #{$creatorId} upon Brand content approval (Settlement #{$lsId})",
                                    $brandId,
                                    self::getClientIp(),
                                ]
                            );
                        }
                    }
                }
            } else {
                // Reject or Request Corrections keeps funds held so creator can resubmit; retention verification cannot proceed
                Database::execute(
                    "UPDATE campaigns SET status = 'FUNDS_HELD' WHERE id = ? AND status NOT IN ('SETTLED','CANCELLED')",
                    [$cid]
                );
            }

            // Update Stage 2 (40% CONTENT_APPROVED) eligibility without EVER auto-releasing Stage 2 or Stage 3
            self::syncCampaignMilestoneStatuses($cid);

            $creatorTitle = match ($decision) {
                'APPROVED' => 'Content Approved by Brand',
                'REJECTED' => 'Content Submission Rejected',
                default => 'Content Corrections Requested',
            };
            $creatorMsg = match ($decision) {
                'APPROVED' => "Your content for '{$row['campaign_title']}' was approved by {$brandName}! Stage 2 payout is now eligible and retention verification continues.",
                'REJECTED' => "Your content submission for {$row['campaign_title']} has been rejected by {$brandName}. Reason: {$combinedReason}",
                default => "{$brandName} requested corrections for '{$row['campaign_title']}': {$combinedReason}",
            };
            self::insertNotificationSafe(
                $creatorId,
                $creatorTitle,
                $creatorMsg,
                'verification',
                'campaigns/view.php?id=' . $cid,
                $cid,
                $collabId,
                $notifEvtKey
            );

            $reviewedTimestamp = date('M d, Y H:i');
            self::notifyAdmins(
                match ($decision) {
                    'APPROVED' => 'Brand Approved Submitted Content',
                    'REJECTED' => 'Creator Content Rejected by Brand',
                    default => 'Brand Requested Content Corrections',
                },
                match ($decision) {
                    'APPROVED' => "{$brandName} approved submitted content from {$creatorName} on '{$row['campaign_title']}' at {$reviewedTimestamp}.",
                    'REJECTED' => "{$brandName} rejected submitted content from {$creatorName} on '{$row['campaign_title']}' at {$reviewedTimestamp}. Reason: {$combinedReason}",
                    default => "{$brandName} requested corrections from {$creatorName} on '{$row['campaign_title']}' at {$reviewedTimestamp}: {$combinedReason}",
                },
                'verification',
                'admin.php?tab=campaigns&view_campaign_id=' . $cid,
                $cid,
                $collabId,
                'adm_' . $notifEvtKey
            );
            self::addAuditLog('deliverable', $cid, $eventKey, $combinedReason . " [Deliverable #{$deliverableId}]", $brandId);
            if ($startedTx && $pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return ['success' => true, 'decision' => $decision, 'collaboration_id' => $collabId];
        } catch (Exception $e) {
            if ($startedTx && $pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'Database error updating review: ' . $e->getMessage()];
        }
    }

    /**
     * Normalize verification log states to Brand Retention labels: Retained, Removed, Unavailable, Pending.
     * Network errors, timeouts, rate limits, or access restrictions resolve to Unavailable — never Removed.
     */
    public static function mapRetentionStatusLabel(?string $logStatus, ?int $httpCode = null, ?string $summary = ''): array {
        $st = strtoupper(trim((string)$logStatus));
        if ($st === '' || $st === 'PENDING') {
            return ['label' => 'Pending', 'key' => 'pending', 'badge_class' => 'pending'];
        }
        if ($st === 'VERIFIED') {
            return ['label' => 'Retained', 'key' => 'retained', 'badge_class' => 'settled'];
        }
        if ($st === 'INCONCLUSIVE' || $st === 'FLAGGED') {
            return ['label' => 'Unavailable', 'key' => 'unavailable', 'badge_class' => 'warning'];
        }
        // FAILED: distinguish temporary network/access restrictions vs explicit removal (404/410)
        $msg = strtolower((string)$summary);
        $transientHttp = ($httpCode !== null && in_array($httpCode, [0, 401, 403, 405, 429, 500, 502, 503, 504], true));
        $transientMsg = str_contains($msg, 'network')
            || str_contains($msg, 'curl')
            || str_contains($msg, 'timeout')
            || str_contains($msg, 'rate limit')
            || str_contains($msg, 'login')
            || str_contains($msg, 'access');
        if ($transientHttp || $transientMsg) {
            return ['label' => 'Unavailable', 'key' => 'unavailable', 'badge_class' => 'warning'];
        }
        return ['label' => 'Removed', 'key' => 'removed', 'badge_class' => 'rejected'];
    }

    /**
     * Real Content Snapshots & capture history for a Brand's submitted deliverables.
     * Strictly uses actual stored files in uploads/evidence/ referenced by verification_logs.
     */
    public static function getBrandSnapshotsData(int $brandId, array $filters = [], string $baseUrl = ''): array {
        $out = [
            'summary' => ['total_deliverables' => 0, 'total_snapshots' => 0, 'with_evidence' => 0],
            'items' => [],
        ];
        if (!Database::isConnected() || $brandId <= 0) {
            return $out;
        }
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');

        try {
            $sql = "SELECT d.id AS deliverable_id, d.campaign_id, d.creator_id, d.content_url, d.platform,
                           d.status AS deliverable_status, d.submitted_at,
                           c.title AS campaign_title, c.status AS campaign_status,
                           cr.name AS creator_name, cr.handle AS creator_handle
                    FROM deliverables d
                    INNER JOIN campaigns c ON d.campaign_id = c.id
                    INNER JOIN users cr ON d.creator_id = cr.id
                    WHERE c.brand_id = ?";
            $params = [$brandId];
            if (!empty($filters['campaign_id'])) {
                $sql .= " AND d.campaign_id = ?";
                $params[] = (int)$filters['campaign_id'];
            }
            if (!empty($filters['creator_id'])) {
                $sql .= " AND d.creator_id = ?";
                $params[] = (int)$filters['creator_id'];
            }
            if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['date_from'])) {
                $sql .= " AND d.submitted_at >= ?";
                $params[] = $filters['date_from'] . ' 00:00:00';
            }
            if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['date_to'])) {
                $sql .= " AND d.submitted_at <= ?";
                $params[] = $filters['date_to'] . ' 23:59:59';
            }
            $sql .= " ORDER BY d.submitted_at DESC, d.id DESC";
            $delivs = Database::query($sql, $params);
            if (empty($delivs)) {
                return $out;
            }

            $delivIds = array_map(fn($x) => (int)$x['deliverable_id'], $delivs);
            $inPh = implode(',', array_fill(0, count($delivIds), '?'));
            $logs = Database::query(
                "SELECT id, campaign_id, deliverable_id, check_number, scheduled_at, executed_at,
                        status, http_status_code, response_summary, raw_headers
                 FROM verification_logs
                 WHERE deliverable_id IN ({$inPh})
                 ORDER BY COALESCE(executed_at, scheduled_at) ASC, id ASC",
                $delivIds
            );
            $logsByDeliv = [];
            foreach ($logs as $vl) {
                $logsByDeliv[(int)$vl['deliverable_id']][] = $vl;
            }

            $csByDeliv = [];
            try {
                $csRows = Database::query(
                    "SELECT id, deliverable_id, check_number, verification_log_id, checkpoint_label,
                            capture_status, file_path, file_name, captured_at, http_status_code
                     FROM content_snapshots
                     WHERE deliverable_id IN ({$inPh}) AND capture_status = 'CAPTURED'
                     ORDER BY captured_at ASC, id ASC",
                    $delivIds
                );
                foreach ($csRows as $csr) {
                    $csByDeliv[(int)$csr['deliverable_id']][] = $csr;
                }
            } catch (Throwable $ignore) {}

            foreach ($delivs as $d) {
                $did = (int)$d['deliverable_id'];
                $dLogs = $logsByDeliv[$did] ?? [];
                $history = [];
                $seenFiles = [];

                foreach ($csByDeliv[$did] ?? [] as $csr) {
                    $rawPath = (string)($csr['file_path'] ?: ($csr['file_name'] ?? ''));
                    $validAbs = ContentVerificationService::resolveValidSnapshotFile($rawPath);
                    if (!$validAbs) continue;
                    $fname = basename($validAbs);
                    $seenFiles[$fname] = true;
                    $chk = (int)($csr['check_number'] ?? 1);
                    $history[] = [
                        'record_id' => (int)($csr['verification_log_id'] ?: $csr['id']),
                        'check_number' => $chk,
                        'stage' => (string)($csr['checkpoint_label'] ?: ($chk === 1 ? 'Initial Snapshot' : ($chk === 2 ? '12-Hour Snapshot' : ($chk === 3 ? '24-Hour Snapshot' : 'Check #' . $chk)))),
                        'filename' => $fname,
                        'image_url' => ($prefix !== '' ? $prefix : '') . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($fname),
                        'captured_at' => $csr['captured_at'],
                        'captured_at_formatted' => !empty($csr['captured_at']) ? date('M d, Y H:i', strtotime((string)$csr['captured_at'])) : '—',
                        'status' => 'CAPTURED',
                        'http_code' => !empty($csr['http_status_code']) ? (int)$csr['http_status_code'] : null,
                        'summary' => 'Automated Playwright screenshot capture',
                    ];
                }

                foreach ($dLogs as $vl) {
                    $chk = (int)($vl['check_number'] ?? 1);
                    $stage = $chk === 1 ? 'Hour 1 (Initial)' : ($chk === 2 ? 'Hour 12' : ($chk === 3 ? 'Hour 24' : ($chk === 99 ? 'Admin Audit' : 'Retention Check #' . $chk)));
                    $files = self::extractEvidenceFiles($vl['raw_headers'] ?? null);
                    foreach ($files as $fname) {
                        if (isset($seenFiles[$fname])) continue;
                        $seenFiles[$fname] = true;
                        $history[] = [
                            'record_id' => (int)$vl['id'],
                            'check_number' => $chk,
                            'stage' => $stage,
                            'filename' => $fname,
                            'image_url' => ($prefix !== '' ? $prefix : '') . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($fname),
                            'captured_at' => $vl['executed_at'] ?: $vl['scheduled_at'],
                            'captured_at_formatted' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime($vl['executed_at'])) : '—',
                            'status' => strtoupper((string)($vl['status'] ?? 'VERIFIED')),
                            'http_code' => !empty($vl['http_status_code']) ? (int)$vl['http_status_code'] : null,
                            'summary' => (string)($vl['response_summary'] ?? ''),
                        ];
                    }
                }
                $latest = !empty($history) ? $history[count($history) - 1] : null;
                $out['summary']['total_deliverables']++;
                $out['summary']['total_snapshots'] += count($history);
                if ($latest !== null) {
                    $out['summary']['with_evidence']++;
                }
                $out['items'][] = [
                    'deliverable_id' => $did,
                    'campaign_id' => (int)$d['campaign_id'],
                    'campaign_title' => (string)$d['campaign_title'],
                    'creator_id' => (int)$d['creator_id'],
                    'creator_name' => (string)$d['creator_name'],
                    'creator_handle' => (string)($d['creator_handle'] ?? ''),
                    'platform' => (string)$d['platform'],
                    'content_url' => (string)$d['content_url'],
                    'deliverable_status' => strtoupper((string)($d['deliverable_status'] ?? 'PENDING')),
                    'submitted_at_formatted' => !empty($d['submitted_at']) ? date('M d, Y H:i', strtotime($d['submitted_at'])) : '—',
                    'snapshot_status' => $latest ? 'Captured' : 'No Snapshot',
                    'snapshot_count' => count($history),
                    'latest_snapshot' => $latest,
                    'capture_history' => array_reverse($history),
                ];
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandSnapshotsData error: " . $e->getMessage());
        }
        return $out;
    }

    /**
     * Real Retention Checks monitoring & historical records for a Brand's submitted deliverables.
     */
    public static function getBrandRetentionChecksData(int $brandId, array $filters = [], string $baseUrl = ''): array {
        $out = [
            'summary' => [
                'total_items' => 0,
                'verified_deliverables' => 0,
                'retained' => 0,
                'removed' => 0,
                'unavailable' => 0,
                'pending_items' => 0,
                'pending_checks' => 0,
            ],
            'items' => [],
        ];
        if (!Database::isConnected() || $brandId <= 0) {
            return $out;
        }
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');

        try {
            $retSql = "SELECT d.id AS deliverable_id, d.campaign_id, d.creator_id, d.content_url, d.platform,
                           d.status AS deliverable_status, d.submitted_at, d.required_check_count,
                           c.title AS campaign_title, c.status AS campaign_status, c.retention_hours,
                           cr.name AS creator_name, cr.handle AS creator_handle
                    FROM deliverables d
                    INNER JOIN campaigns c ON d.campaign_id = c.id
                    INNER JOIN users cr ON d.creator_id = cr.id
                    WHERE c.brand_id = ?";
            $retParams = [$brandId];
            if (!empty($filters['campaign_id'])) {
                $retSql .= " AND d.campaign_id = ?";
                $retParams[] = (int)$filters['campaign_id'];
            }
            if (!empty($filters['creator_id'])) {
                $retSql .= " AND d.creator_id = ?";
                $retParams[] = (int)$filters['creator_id'];
            }
            if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['date_from'])) {
                $retSql .= " AND d.submitted_at >= ?";
                $retParams[] = $filters['date_from'] . ' 00:00:00';
            }
            if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['date_to'])) {
                $retSql .= " AND d.submitted_at <= ?";
                $retParams[] = $filters['date_to'] . ' 23:59:59';
            }
            $retSql .= " ORDER BY d.submitted_at DESC, d.id DESC";
            $delivs = Database::query($retSql, $retParams);
            if (empty($delivs)) {
                return $out;
            }

            $delivIds = array_map(fn($x) => (int)$x['deliverable_id'], $delivs);
            $inPh = implode(',', array_fill(0, count($delivIds), '?'));
            $logs = Database::query(
                "SELECT id, campaign_id, deliverable_id, check_number, scheduled_at, executed_at,
                        status, http_status_code, ip_resolved, response_time_ms, response_summary, error_details, raw_headers
                 FROM verification_logs
                 WHERE deliverable_id IN ({$inPh})
                 ORDER BY COALESCE(executed_at, scheduled_at) ASC, id ASC",
                $delivIds
            );
            $logsByDeliv = [];
            foreach ($logs as $vl) {
                $logsByDeliv[(int)$vl['deliverable_id']][] = $vl;
            }

            foreach ($delivs as $d) {
                $did = (int)$d['deliverable_id'];
                $dLogs = $logsByDeliv[$did] ?? [];
                $executedLogs = [];
                $pendingCount = 0;
                $history = [];
                $labelsSeen = [];

                foreach ($dLogs as $vl) {
                    $chk = (int)($vl['check_number'] ?? 1);
                    $stage = $chk === 1 ? 'Hour 1 (Initial)' : ($chk === 2 ? 'Hour 12' : ($chk === 3 ? 'Hour 24' : ($chk === 99 ? 'Admin Audit' : 'Retention Check #' . $chk)));
                    $httpCode = $vl['http_status_code'] !== null ? (int)$vl['http_status_code'] : null;
                    $mapped = self::mapRetentionStatusLabel($vl['status'] ?? 'PENDING', $httpCode, $vl['response_summary'] ?? '');
                    $evFiles = self::extractEvidenceFiles($vl['raw_headers'] ?? null);

                    $isExec = !empty($vl['executed_at']) && strtoupper((string)($vl['status'] ?? 'PENDING')) !== 'PENDING';
                    if ($isExec) {
                        $executedLogs[] = $vl;
                        $labelsSeen[] = $mapped['label'];
                    } else {
                        $pendingCount++;
                    }

                    $history[] = [
                        'record_id' => (int)$vl['id'],
                        'check_number' => $chk,
                        'stage' => $stage,
                        'raw_status' => strtoupper((string)($vl['status'] ?? 'PENDING')),
                        'availability_label' => $mapped['label'],
                        'availability_key' => $mapped['key'],
                        'badge_class' => $mapped['badge_class'],
                        'http_code' => $httpCode,
                        'response_time_ms' => !empty($vl['response_time_ms']) ? (int)$vl['response_time_ms'] : null,
                        'scheduled_at_formatted' => !empty($vl['scheduled_at']) ? date('M d, Y H:i', strtotime($vl['scheduled_at'])) : '—',
                        'executed_at_formatted' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime($vl['executed_at'])) : 'Pending',
                        'summary' => (string)($vl['response_summary'] ?? ''),
                        'snapshot_url' => !empty($evFiles) ? (($prefix !== '' ? $prefix : '') . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($evFiles[count($evFiles) - 1])) : null,
                    ];
                }

                // Latest executed log (already sorted ascending by executed_at/id)
                $initialLog = $executedLogs[0] ?? null;
                $latestLog = !empty($executedLogs) ? $executedLogs[count($executedLogs) - 1] : null;
                if ($latestLog) {
                    $curStatus = self::mapRetentionStatusLabel(
                        $latestLog['status'] ?? 'PENDING',
                        $latestLog['http_status_code'] !== null ? (int)$latestLog['http_status_code'] : null,
                        $latestLog['response_summary'] ?? ''
                    );
                } else {
                    $curStatus = self::mapRetentionStatusLabel('PENDING');
                }

                // Detect transitions across executed checks
                $distinctTransitions = [];
                foreach ($labelsSeen as $lb) {
                    if (empty($distinctTransitions) || end($distinctTransitions) !== $lb) {
                        $distinctTransitions[] = $lb;
                    }
                }
                $hasChanged = count($distinctTransitions) > 1;
                $changeNote = count($executedLogs) === 0
                    ? 'Awaiting initial check'
                    : ($hasChanged ? ('Changed: ' . implode(' -> ', $distinctTransitions)) : ('Consistent: ' . $curStatus['label'] . ' (' . count($executedLogs) . ')'));

                $out['summary']['total_items']++;
                $out['summary']['pending_checks'] += $pendingCount;
                if (strtoupper((string)($d['deliverable_status'] ?? '')) === 'VERIFIED') {
                    $out['summary']['verified_deliverables']++;
                }
                if ($curStatus['key'] === 'retained') $out['summary']['retained']++;
                elseif ($curStatus['key'] === 'removed') $out['summary']['removed']++;
                elseif ($curStatus['key'] === 'unavailable') $out['summary']['unavailable']++;
                else {
                    $out['summary']['pending_items']++;
                    if ($pendingCount === 0) $out['summary']['pending_checks']++;
                }

                $out['items'][] = [
                    'deliverable_id' => $did,
                    'campaign_id' => (int)$d['campaign_id'],
                    'campaign_title' => (string)$d['campaign_title'],
                    'campaign_status' => strtoupper((string)($d['campaign_status'] ?? '')),
                    'creator_id' => (int)$d['creator_id'],
                    'creator_name' => (string)$d['creator_name'],
                    'creator_handle' => (string)($d['creator_handle'] ?? ''),
                    'platform' => (string)$d['platform'],
                    'content_url' => (string)$d['content_url'],
                    'initial_snapshot_at' => $initialLog && !empty($initialLog['executed_at']) ? date('M d, Y H:i', strtotime($initialLog['executed_at'])) : 'Not run yet',
                    'latest_check_at' => $latestLog && !empty($latestLog['executed_at']) ? date('M d, Y H:i', strtotime($latestLog['executed_at'])) : 'Pending',
                    'availability_label' => $curStatus['label'],
                    'availability_key' => $curStatus['key'],
                    'badge_class' => $curStatus['badge_class'],
                    'is_alert' => in_array($curStatus['key'], ['removed', 'unavailable'], true),
                    'checks_performed' => count($executedLogs),
                    'pending_checks_count' => $pendingCount,
                    'availability_changed' => $hasChanged,
                    'change_summary' => $changeNote,
                    'history' => array_reverse($history),
                    'can_run_check' => trim((string)$d['content_url']) !== '',
                ];
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getBrandRetentionChecksData error: " . $e->getMessage());
        }
        return $out;
    }

    /**
     * Brand-initiated live retention check for an owned campaign deliverable.
     * Uses SSRF-protected cURL and never falsely marks transient network/access restrictions as Removed.
     */
    public static function runBrandRetentionCheck(int $deliverableId, int $brandId, int $actorId, int $targetCheckNum = 0): array {
        if (!Database::isConnected() || $deliverableId <= 0 || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid deliverable are required.'];
        }
        $deliv = Database::fetch(
            "SELECT d.*, c.brand_id, c.title AS campaign_title, c.status AS campaign_status, c.retention_days, c.retention_hours
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             WHERE d.id = ? AND c.brand_id = ? LIMIT 1",
            [$deliverableId, $brandId]
        );
        if (!$deliv) {
            return ['success' => false, 'error' => 'Deliverable not found or access denied.'];
        }

        $campaignId = (int)$deliv['campaign_id'];
        $hasHeldEscrow = (bool)Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
        if (!$hasHeldEscrow) {
            return ['success' => false, 'error' => 'Retention verification requires an active held escrow deposit first.'];
        }
        if (strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING')) !== 'APPROVED') {
            return ['success' => false, 'error' => 'Retention verification cannot proceed until the Brand approves the submitted work.'];
        }
        $url = trim((string)($deliv['content_url'] ?? ''));

        // Pick requested or next pending scheduled checkpoint (1..3), preventing duplicate re-run on already VERIFIED checkpoint
        $targetLog = null;
        if ($targetCheckNum >= 1 && $targetCheckNum <= 3) {
            $targetLog = Database::fetch(
                "SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number = ? ORDER BY id DESC LIMIT 1",
                [$deliverableId, $targetCheckNum]
            );
            if ($targetLog && strtoupper((string)($targetLog['status'] ?? '')) === 'VERIFIED') {
                return ['success' => false, 'error' => "Checkpoint #{$targetCheckNum} has already passed and recorded."];
            }
        }
        if (!$targetLog) {
            $targetLog = Database::fetch(
                "SELECT * FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'PENDING' ORDER BY check_number ASC LIMIT 1",
                [$deliverableId]
            );
        }
        $isNewLog = false;
        if ($targetLog) {
            $checkNum = (int)$targetLog['check_number'];
            $logId = (int)$targetLog['id'];
        } else {
            $checkNum = ($targetCheckNum >= 1 && $targetCheckNum <= 3)
                ? $targetCheckNum
                : max(1, (int)(Database::fetch(
                    "SELECT COALESCE(MAX(check_number), 0) AS mx FROM verification_logs WHERE deliverable_id = ? AND check_number < 99",
                    [$deliverableId]
                )['mx'] ?? 0) + 1);
            $isNewLog = true;
            $logId = 0;
        }

        // SSRF-Protected URL & cURL probe
        $config = require __DIR__ . '/../config/config.php';
        $allowedHosts = $config['verification']['allowed_hosts'] ?? ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'instagram.com', 'www.instagram.com', 'tiktok.com', 'www.tiktok.com', 'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch', 'x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'linkedin.com', 'www.linkedin.com'];
        $parsed = parse_url($url);
        $scheme = strtolower($parsed['scheme'] ?? '');
        $host = strtolower($parsed['host'] ?? '');

        $probeStatus = 'INCONCLUSIVE';
        $httpCode = 0;
        $resolvedIp = null;
        $latencyMs = 0;
        $summary = '';
        $errorDetails = null;
        $rawHeaders = '';

        if ($scheme !== 'https' || $host === '') {
            $probeStatus = 'FAILED';
            $httpCode = 400;
            $summary = 'Rejected invalid or non-HTTPS URL during retention check.';
            $errorDetails = $summary;
        } elseif (!in_array($host, $allowedHosts, true)) {
            $probeStatus = 'INCONCLUSIVE';
            $httpCode = 403;
            $summary = "Host '{$host}' is not permitted by platform SSRF allowlist (marked Unavailable).";
            $errorDetails = $summary;
        } else {
            $ip = @gethostbyname($host);
            $resolvedIp = ($ip && $ip !== $host) ? $ip : null;
            if ($resolvedIp && filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $probeStatus = 'INCONCLUSIVE';
                $httpCode = 403;
                $summary = "Blocked private/reserved IP ({$resolvedIp}) during retention check.";
                $errorDetails = $summary;
            } else {
                $t0 = microtime(true);
                $ch = curl_init($url);
                $probeOpts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_NOBODY => true,
                    CURLOPT_HEADER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_TIMEOUT => (int)($config['verification']['curl_timeout'] ?? 8),
                    CURLOPT_CONNECTTIMEOUT => (int)($config['verification']['curl_connect_timeout'] ?? 5),
                    CURLOPT_USERAGENT => $config['verification']['user_agent'] ?? 'CreatorTrust-VerificationBot/1.0',
                    CURLOPT_SSL_VERIFYPEER => true,
                ];
                if (empty(ini_get('curl.cainfo')) && defined('CURLSSLOPT_NATIVE_CA')) {
                    $probeOpts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
                }
                curl_setopt_array($ch, $probeOpts);
                $respHeaders = curl_exec($ch);
                $latencyMs = max(1, (int)((microtime(true) - $t0) * 1000));
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_close($ch);

                $rawHeaders = is_string($respHeaders) ? substr(trim($respHeaders), 0, 1200) : '';
                if ($curlErr !== '') {
                    $probeStatus = 'INCONCLUSIVE';
                    $summary = "Temporary network error during retention check ({$curlErr}). Status marked Unavailable.";
                    $errorDetails = $curlErr;
                } elseif ($httpCode >= 200 && $httpCode < 400) {
                    $probeStatus = 'VERIFIED';
                    $summary = "HTTP {$httpCode} OK — Content retained online at Retention Check #{$checkNum}.";
                } elseif (in_array($httpCode, [404, 410], true)) {
                    $probeStatus = 'FAILED';
                    $summary = "HTTP {$httpCode} — Content no longer accessible or removed.";
                    $errorDetails = $summary;
                } else {
                    // 401/403/405/429/5xx: access restriction, rate limit, or server error -> Unavailable, NEVER Removed
                    $probeStatus = 'INCONCLUSIVE';
                    $summary = "HTTP {$httpCode} — Access restriction or temporary error. Marked Unavailable.";
                    $errorDetails = $summary;
                }
            }
        }

        $evFile = ($probeStatus === 'VERIFIED') ? self::captureDeliverableEvidenceFile($campaignId, $checkNum, $url) : null;
        if ($evFile) {
            $rawHeaders = ($rawHeaders ? $rawHeaders . "\n" : '') . "Evidence-File: {$evFile}";
        }

        if ($isNewLog) {
            Database::execute(
                "INSERT INTO verification_logs
                    (campaign_id, deliverable_id, check_number, scheduled_at, executed_at, status, http_status_code, ip_resolved, response_time_ms, response_summary, error_details, raw_headers)
                 VALUES (?, ?, ?, NOW(), NOW(), ?, ?, ?, ?, ?, ?, ?)",
                [$campaignId, $deliverableId, $checkNum, $probeStatus, $httpCode ?: null, $resolvedIp, $latencyMs, $summary, $errorDetails, $rawHeaders ?: null]
            );
        } else {
            Database::execute(
                "UPDATE verification_logs
                 SET executed_at = NOW(), status = ?, http_status_code = ?, ip_resolved = ?, response_time_ms = ?, response_summary = ?, error_details = ?, raw_headers = ?
                 WHERE id = ?",
                [$probeStatus, $httpCode ?: null, $resolvedIp, $latencyMs, $summary, $errorDetails, $rawHeaders ?: null, $logId]
            );
        }

        // Update deliverable summary counts accurately without clobbering SETTLED state
        $verifiedBaseCnt = (int)(Database::fetch(
            "SELECT COUNT(DISTINCT check_number) AS c FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1, 2, 3) AND status = 'VERIFIED'",
            [$deliverableId]
        )['c'] ?? 0);

        $campStatus = strtoupper((string)($deliv['campaign_status'] ?? ''));
        if ($probeStatus === 'FAILED') {
            Database::execute("UPDATE deliverables SET status = 'FAILED', link_status = 'FAILED', retention_status = 'REMOVED', current_check_count = ?, notes = ? WHERE id = ?", [$verifiedBaseCnt, $summary, $deliverableId]);
            if (!in_array($campStatus, ['SETTLED', 'CANCELLED'], true)) {
                Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$campaignId]);
            }
        } elseif ($probeStatus === 'INCONCLUSIVE') {
            Database::execute("UPDATE deliverables SET status = 'FLAGGED', link_status = 'INACCESSIBLE', retention_status = 'UNAVAILABLE', current_check_count = ?, notes = ? WHERE id = ?", [$verifiedBaseCnt, $summary, $deliverableId]);
            if (!in_array($campStatus, ['SETTLED', 'CANCELLED'], true)) {
                Database::execute("UPDATE campaigns SET status = 'REVIEW_REQUIRED' WHERE id = ?", [$campaignId]);
            }
        } elseif ($verifiedBaseCnt >= 3) {
            Database::execute("UPDATE deliverables SET status = 'VERIFIED', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = 3, verification_completed_at = COALESCE(verification_completed_at, NOW()), notes = ? WHERE id = ?", [$summary, $deliverableId]);
            $delivUpdated = Database::fetch("SELECT * FROM deliverables WHERE id = ? LIMIT 1", [$deliverableId]);
            $tracker = self::computeRetentionTracker($deliv, $delivUpdated ?: $deliv, self::getVerificationLogs($campaignId, (int)$deliv['creator_id']));
            if (!empty($tracker['all_three_passed']) && !empty($tracker['retention_completed']) && empty($tracker['has_violation']) && !in_array($campStatus, ['SETTLED', 'CANCELLED', 'REVIEW_REQUIRED'], true)) {
                Database::execute("UPDATE campaigns SET status = 'READY_FOR_RELEASE' WHERE id = ?", [$campaignId]);
            }
        } else {
            Database::execute("UPDATE deliverables SET status = 'VERIFYING', link_status = 'VERIFIED', retention_status = 'RETAINED', current_check_count = ? WHERE id = ?", [$verifiedBaseCnt, $deliverableId]);
        }
        self::syncCampaignMilestoneStatuses($campaignId);

        $mapped = self::mapRetentionStatusLabel($probeStatus, $httpCode, $summary);
        $lvSt = $probeStatus === 'VERIFIED' ? 'VERIFIED' : ($probeStatus === 'FAILED' ? 'FAILED' : 'INACCESSIBLE');
        $retSt = $mapped['key'] === 'retained' ? 'RETAINED' : ($mapped['key'] === 'removed' ? 'REMOVED' : 'UNAVAILABLE');
        Database::execute(
            "INSERT INTO link_verifications (campaign_id, deliverable_id, creator_id, platform, submitted_url, final_url, link_status, http_status_code, ip_resolved, latency_ms, verification_source, summary, error_details)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'MANUAL_RECHECK', ?, ?)",
            [$campaignId, $deliverableId, (int)$deliv['creator_id'], (string)$deliv['platform'], $url, $url, $lvSt, $httpCode ?: null, $resolvedIp, $latencyMs, substr($summary, 0, 255), $errorDetails]
        );
        Database::execute(
            "UPDATE deliverables SET link_status = ?, link_http_code = ?, link_last_checked_at = NOW(), link_verification_summary = ?, retention_status = ? WHERE id = ?",
            [$lvSt, $httpCode ?: null, substr($summary, 0, 255), $retSt, $deliverableId]
        );
        ContentVerificationService::enqueueBackgroundScreenshotJob($campaignId, $deliverableId);
        self::addAuditLog('verification', $campaignId, 'RETENTION_CHECK_EXECUTED', "Brand initiated Check #{$checkNum}: {$mapped['label']} (HTTP {$httpCode})", $actorId);
        $retCollabId = !empty($deliv['collaboration_id']) ? (int)$deliv['collaboration_id'] : self::resolveCollaborationId($campaignId, (int)($deliv['creator_id'] ?? 0));
        $retEvtKey = 'ret_chk_' . $deliverableId . '_' . $checkNum . '_' . strtolower($probeStatus);
        self::insertNotificationSafe(
            $brandId,
            'Retention Check Completed',
            "Retention Check #{$checkNum} for '{$deliv['campaign_title']}' completed: {$mapped['label']} (HTTP {$httpCode}).",
            'verification',
            "brand.php?tab=deliverables&campaign_id={$campaignId}#brd-section-retention",
            $campaignId,
            $retCollabId,
            $retEvtKey
        );
        if (!empty($deliv['creator_id'])) {
            self::insertNotificationSafe(
                (int)$deliv['creator_id'],
                'Retention Check Updated',
                "Retention Check #{$checkNum} for '{$deliv['campaign_title']}' updated: {$mapped['label']}.",
                'verification',
                'campaigns/view.php?id=' . $campaignId,
                $campaignId,
                $retCollabId,
                $retEvtKey
            );
        }
        self::notifyAdmins(
            'Retention Check Completed',
            "Retention Check #{$checkNum} for '{$deliv['campaign_title']}' completed: {$mapped['label']} (HTTP {$httpCode}).",
            'verification',
            'admin.php?tab=verification',
            $campaignId,
            $retCollabId,
            'adm_' . $retEvtKey
        );

        return [
            'success' => true,
            'check_number' => $checkNum,
            'status' => $probeStatus,
            'availability' => $mapped['label'],
            'http_code' => $httpCode,
            'summary' => $summary,
            'snapshot_file' => $evFile,
        ];
    }

    /**
     * Brand-scoped Escrow ledger, campaign escrow summary, and creator payment summary.
     */
    public static function getBrandEscrowData(int $brandId, string $statusFilter = 'all'): array {
        $metrics = self::getEscrowMetrics($brandId, 'brand');
        $out = [
            'metrics' => $metrics,
            'total_held' => 0.0,
            'total_released' => 0.0,
            'total_refunded' => 0.0,
            'transactions' => [],
            'campaign_escrows' => [],
            'creator_payments' => [],
        ];
        if (!Database::isConnected() || $brandId <= 0) {
            return $out;
        }
        $sumRow = Database::fetch(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'HELD' THEN amount ELSE 0 END), 0) AS total_held,
                COALESCE(SUM(CASE WHEN transaction_type = 'RELEASE_SIMULATED' AND status = 'RELEASED' THEN amount ELSE 0 END), 0) AS total_released,
                COALESCE(SUM(CASE WHEN transaction_type = 'REFUND_SIMULATED' AND status = 'REFUNDED' THEN amount ELSE 0 END), 0) AS total_refunded
             FROM escrow_transactions WHERE brand_id = ?",
            [$brandId]
        );
        if ($sumRow) {
            $out['total_held'] = (float)($sumRow['total_held'] ?? 0);
            $out['total_released'] = (float)($sumRow['total_released'] ?? 0);
            $out['total_refunded'] = (float)($sumRow['total_refunded'] ?? 0);
        }

        $sql = "SELECT et.*, et.transaction_type AS type, c.title AS campaign_title, c.status AS campaign_status,
                       b.name AS brand_name, COALESCE(cr.name, 'Escrow Reserve') AS creator_name, cr.handle AS creator_handle
                FROM escrow_transactions et
                LEFT JOIN campaigns c ON et.campaign_id = c.id
                LEFT JOIN users b ON et.brand_id = b.id
                LEFT JOIN users cr ON et.creator_id = cr.id
                WHERE et.brand_id = ?";
        $params = [$brandId];
        if ($statusFilter !== 'all' && in_array(strtoupper($statusFilter), ['INITIATED', 'FAILED', 'HELD', 'RELEASED', 'REFUNDED'], true)) {
            $sql .= " AND et.status = ?";
            $params[] = strtoupper($statusFilter);
        }
        $sql .= " ORDER BY et.id DESC";
        $out['transactions'] = Database::query($sql, $params);

        $out['campaign_escrows'] = Database::query(
            "SELECT c.id, c.title, c.budget, c.commission_pct, c.refund_requested, c.refund_reason, c.preferred_payment_method, c.retention_days, c.status, c.platform, c.category, c.deliverable_type, c.deadline, c.created_at, c.selected_creator_id,
                    cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar,
                    d.status AS deliverable_status, d.brand_review_status,
                    (SELECT COUNT(*) FROM verification_logs vl WHERE vl.campaign_id = c.id AND vl.status = 'VERIFIED') AS verified_checks,
                    (SELECT COUNT(*) FROM verification_logs vl WHERE vl.campaign_id = c.id AND vl.status = 'FAILED') AS failed_checks,
                    COALESCE(
                        (SELECT 'HELD' FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD' LIMIT 1),
                        (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1)
                    ) AS escrow_status,
                    COALESCE(
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD' ORDER BY et.id DESC LIMIT 1),
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1)
                    ) AS escrow_reference,
                    (SELECT pi.invoice_number FROM payment_invoices pi WHERE pi.campaign_id = c.id ORDER BY pi.id DESC LIMIT 1) AS invoice_number
             FROM campaigns c
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             LEFT JOIN deliverables d ON d.id = (SELECT d2.id FROM deliverables d2 WHERE d2.campaign_id = c.id ORDER BY d2.id DESC LIMIT 1)
             WHERE c.brand_id = ?
             ORDER BY c.id DESC",
            [$brandId]
        );
        foreach ($out['campaign_escrows'] as &$ceItem) {
            $msSum = self::getCampaignMilestoneSummary((int)$ceItem['id']);
            $ceItem['milestones'] = $msSum['milestones'];
            $ceItem['released_amount'] = $msSum['released_amount'];
            $ceItem['remaining_escrow_balance'] = $msSum['remaining_escrow_balance'];
            $ceItem['pending_amount'] = $msSum['pending_total'];
            $ceItem['retention_tracker'] = $msSum['retention_tracker'];
        }

        $out['creator_payments'] = Database::query(
            "SELECT u.id AS creator_id, u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar, u.platform,
                    COUNT(DISTINCT c.id) AS total_campaigns,
                    COALESCE(SUM(CASE WHEN et.transaction_type = 'RELEASE_SIMULATED' THEN et.amount ELSE 0 END), 0) AS total_paid,
                    COALESCE(SUM(CASE WHEN et.status = 'HELD' THEN et.amount ELSE 0 END), 0) AS total_held
             FROM campaigns c
             INNER JOIN users u ON c.selected_creator_id = u.id
             LEFT JOIN escrow_transactions et ON et.campaign_id = c.id
             WHERE c.brand_id = ?
             GROUP BY u.id
             ORDER BY total_paid DESC, total_held DESC",
            [$brandId]
        );

        return $out;
    }

    /**
     * Brand explicitly funds/locks escrow for an owned campaign/collaboration with balance verification,
     * duplicate-hold prevention, ledger entry, audit trail, and transactional locking.
     */
    public static function lockCampaignEscrowFunds(int $campaignId, int $brandId): array {
        if (!Database::isConnected() || $campaignId <= 0 || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid brand authorization required.'];
        }
        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? AND brand_id = ? LIMIT 1 FOR UPDATE", [$campaignId, $brandId]);
            if (!$camp) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Campaign not found or unauthorized.'];
            }
            $stUpper = strtoupper((string)($camp['status'] ?? ''));
            if (in_array($stUpper, ['SETTLED', 'CANCELLED', 'REJECTED'], true)) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Cannot lock escrow on a settled, rejected, or cancelled campaign.'];
            }

            $existingHold = Database::fetch(
                "SELECT id, reference_code FROM escrow_transactions WHERE campaign_id = ? AND status IN ('HELD', 'RELEASED') LIMIT 1 FOR UPDATE",
                [$campaignId]
            );
            $fundedOfferLock = Database::fetch(
                "SELECT id FROM campaign_offers WHERE campaign_id = ? AND status = 'ACCEPTED' AND escrow_status = 'FUNDED' LIMIT 1 FOR UPDATE",
                [$campaignId]
            );
            if ($existingHold || $fundedOfferLock || in_array($stUpper, ['FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE'], true)) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                $refStr = !empty($existingHold['reference_code']) ? " (Ref: {$existingHold['reference_code']})" : '';
                return ['success' => false, 'error' => "Escrow is already funded and held for this campaign{$refStr}."];
            }

            $amount = round((float)($camp['budget'] ?? 0), 2);
            if ($amount <= 0) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Campaign budget must be greater than ₹0 to lock escrow funds.'];
            }

            $brandRow = Database::fetch("SELECT id, simulated_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE", [$brandId]);
            $availBal = round((float)($brandRow['simulated_balance'] ?? 0), 2);
            if ($availBal + 0.001 < $amount) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return [
                    'success' => false,
                    'error' => 'Insufficient available simulated balance (' . formatINR($availBal) . ') to reserve ' . formatINR($amount) . ' in escrow.',
                ];
            }

            $creatorId = !empty($camp['selected_creator_id']) ? (int)$camp['selected_creator_id'] : null;
            $commPct = self::getCampaignCommissionPct($campaignId);
            $holdRef = 'ESC-2026-' . str_pad((string)$campaignId, 6, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(2)));

            Database::execute(
                "UPDATE users SET simulated_balance = ROUND(simulated_balance - ?, 2) WHERE id = ?",
                [$amount, $brandId]
            );
            Database::execute(
                "UPDATE campaigns SET status = 'FUNDS_HELD', commission_pct = ?, refund_requested = 0, refund_reason = NULL WHERE id = ?",
                [$commPct, $campaignId]
            );
            Database::execute(
                "UPDATE campaign_offers SET escrow_status = 'FUNDED' WHERE campaign_id = ? AND status = 'ACCEPTED'",
                [$campaignId]
            );
            Database::execute(
                "INSERT INTO escrow_transactions (campaign_id, collaboration_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
                 VALUES (?, ?, ?, ?, 'DEPOSIT_SIMULATED', ?, ?, 0.00, ?, 'HELD', ?, 'DEMO_SIMULATED', ?)",
                [
                    $campaignId,
                    self::resolveCollaborationId($campaignId, $creatorId),
                    $brandId,
                    $creatorId,
                    $amount,
                    $amount,
                    $commPct,
                    $holdRef,
                    "Brand locked " . formatINR($amount) . " gross in simulated escrow via My Campaigns (Ref: {$holdRef}).",
                ]
            );
            $holdEscTxId = (int)Database::lastInsertId();
            $brandFreshAfterHold = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? 0), 2);
            WalletBankService::recordTransactionInTx([
                'user_id' => $brandId,
                'campaign_id' => $campaignId,
                'related_escrow_tx_id' => $holdEscTxId > 0 ? $holdEscTxId : null,
                'reference_code' => $holdRef,
                'idempotency_key' => 'wt_hold_' . $holdRef,
                'transaction_type' => 'ESCROW_HOLD',
                'direction' => 'DEBIT',
                'amount' => $amount,
                'balance_after' => $brandFreshAfterHold,
                'payment_method' => 'DEMO_SIMULATED',
                'status' => 'COMPLETED',
                'notes' => "Escrow held for '{$camp['title']}'",
            ]);
            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                 VALUES ('escrow', ?, 'ESCROW_HELD', ?, ?, ?, ?)",
                [$campaignId, $stUpper, "Locked " . formatINR($amount) . " in simulated escrow (Ref: {$holdRef})", $brandId, self::getClientIp()]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            // Automatically release Stage 1 milestone if a creator is already accepted
            if ($creatorId) {
                self::processAutomaticMilestoneReleases($campaignId, $brandId);
            }

            self::addNotification([
                'user_id' => $brandId,
                'title' => 'Escrow Funds Locked',
                'message' => formatINR($amount) . " reserved in simulated escrow for '{$camp['title']}' (Ref: {$holdRef}).",
                'type' => 'escrow',
                'link' => 'brand.php?tab=escrow',
            ]);
            if ($creatorId) {
                self::addNotification([
                    'user_id' => $creatorId,
                    'title' => 'Escrow Deposit Confirmed',
                    'message' => "Brand has secured " . formatINR($amount) . " in escrow for '{$camp['title']}' (Ref: {$holdRef}). Collaboration is now active!",
                    'type' => 'escrow',
                    'link' => 'campaigns/offers.php?tab=invitations',
                ]);
            }

            $freshBal = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$brandId])['simulated_balance'] ?? ($availBal - $amount)), 2);
            return [
                'success' => true,
                'campaign_id' => $campaignId,
                'amount' => $amount,
                'amount_formatted' => formatINR($amount),
                'reference_code' => $holdRef,
                'new_balance' => $freshBal,
                'new_balance_formatted' => formatINR($freshBal),
                'campaign_status' => 'FUNDS_HELD',
                'message' => formatINR($amount) . " reserved in simulated escrow (Ref: {$holdRef}). Available balance: " . formatINR($freshBal) . ".",
            ];
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] lockCampaignEscrowFunds error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to reserve escrow funds due to a server error.'];
        }
    }

    /**
     * Brand explicitly funds escrow for an owned campaign/accepted collaboration when not already HELD or SETTLED.
     */
    public static function fundBrandEscrow(int $campaignId, int $brandId): array {
        return self::lockCampaignEscrowFunds($campaignId, $brandId);
    }

    /**
     * Brand releases escrow ONLY after verification & readiness conditions are satisfied.
     */
    public static function releaseBrandEscrow(int $campaignId, int $brandId): array {
        $camp = Database::fetch(
            "SELECT c.*, d.status AS deliverable_status, d.brand_review_status
             FROM campaigns c
             LEFT JOIN deliverables d ON d.campaign_id = c.id
             WHERE c.id = ? AND c.brand_id = ? LIMIT 1",
            [$campaignId, $brandId]
        );
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found or unauthorized.'];
        }
        if (empty($camp['selected_creator_id'])) {
            return ['success' => false, 'error' => 'No creator is assigned to this campaign.'];
        }
        if ($camp['status'] === 'SETTLED') {
            return ['success' => false, 'error' => 'Escrow for this campaign has already been settled.'];
        }
        $verifReady = ($camp['status'] === 'READY_FOR_RELEASE') || (strtoupper((string)($camp['deliverable_status'] ?? '')) === 'VERIFIED');
        if (!$verifReady) {
            return ['success' => false, 'error' => 'Escrow cannot be released before content verification passes (READY_FOR_RELEASE / VERIFIED).'];
        }
        if ((int)($camp['retention_days'] ?? 0) > 0) {
            $delivRow = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
            $tracker = self::computeRetentionTracker($camp, $delivRow ?: null, self::getVerificationLogs($campaignId));
            if (!empty($tracker['has_violation'])) {
                return ['success' => false, 'error' => 'Retention violation detected: content is missing/failed verification. Resolve or open a dispute before payout.'];
            }
            if (empty($tracker['retention_completed'])) {
                return ['success' => false, 'error' => "Final escrow payout remains locked until the {$tracker['required_days']}-day post retention period finishes ({$tracker['days_remaining']} day(s) remaining)."];
            }
        }
        $ok = self::releaseEscrow($campaignId, $brandId);
        if ($ok && Database::isConnected()) {
            Database::execute("UPDATE deliverables SET brand_review_status = 'APPROVED', reviewed_at = COALESCE(reviewed_at, NOW()) WHERE campaign_id = ?", [$campaignId]);
            self::syncCampaignMilestoneStatuses($campaignId);
        }
        return $ok ? ['success' => true] : ['success' => false, 'error' => 'Unable to release escrow payout.'];
    }

    public static function refundBrandEscrow(int $campaignId, int $brandId, string $reason = ''): array {
        $camp = Database::fetch(
            "SELECT c.*, d.status AS deliverable_status FROM campaigns c LEFT JOIN deliverables d ON d.campaign_id = c.id WHERE c.id = ? AND c.brand_id = ? LIMIT 1",
            [$campaignId, $brandId]
        );
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found or unauthorized.'];
        }
        if (in_array($camp['status'], ['SETTLED', 'CANCELLED'], true)) {
            return ['success' => false, 'error' => 'Settled or already cancelled campaigns cannot be refunded.'];
        }
        if (!empty($camp['refund_requested'])) {
            return ['success' => false, 'error' => 'A refund request is already pending administrator review for this campaign.'];
        }
        $remAvailable = 0.0;
        if (Database::isConnected()) {
            $heldRow = Database::fetch("SELECT COALESCE(SUM(amount), 0) AS held_sum FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);
            $relRow = Database::fetch("SELECT COALESCE(SUM(amount), 0) AS rel_sum FROM campaign_milestones WHERE campaign_id = ? AND status = 'RELEASED'", [$campaignId]);
            $heldSum = (float)($heldRow['held_sum'] ?? 0);
            $remAvailable = max(0.0, round((float)$camp['budget'] - (float)($relRow['rel_sum'] ?? 0), 2));
            if ($heldSum <= 0.0 || $remAvailable <= 0.0) {
                return ['success' => false, 'error' => 'No refundable simulated escrow balance is currently held for this campaign.'];
            }
        }
        $cleanReason = trim($reason) ?: 'Brand requested escrow refund review';
        try {
            Database::execute(
                "UPDATE campaigns SET refund_requested = 1, refund_reason = ?, refund_requested_at = NOW(), status = 'REVIEW_REQUIRED', admin_notes = ? WHERE id = ?",
                [substr($cleanReason, 0, 250), "Refund requested by brand: {$cleanReason}", $campaignId]
            );
            foreach (Database::query("SELECT id FROM users WHERE role = 'admin'") as $admRow) {
                self::insertNotificationSafe(
                    (int)$admRow['id'],
                    'Refund Request Pending Admin Approval',
                    "Brand requested simulated escrow refund (" . formatINR($remAvailable) . ") for '{$camp['title']}': {$cleanReason}",
                    'escrow',
                    'admin.php?tab=refunds'
                );
            }
            self::addAuditLog('escrow', $campaignId, 'REFUND_REQUESTED', "Brand #{$brandId} requested refund of " . formatINR($remAvailable) . ": {$cleanReason}", $brandId);
            return [
                'success' => true,
                'pending_admin_approval' => true,
                'message' => 'Refund request submitted (' . formatINR($remAvailable) . '). Waiting for administrator review & approval.',
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => 'Unable to submit refund request.'];
        }
    }

    /**
     * Admin rejects a Brand refund request and restores collaboration to its active operational state.
     */
    public static function rejectRefundRequest(int $campaignId, int $adminId, string $notes = ''): array {
        if (!Database::isConnected() || $campaignId <= 0) {
            return ['success' => false, 'error' => 'Database connection and campaign required.'];
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }
        $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
        $hasHeld = (bool)Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
        $restoredStatus = 'FUNDS_HELD';
        if ($deliv) {
            $dst = strtoupper((string)($deliv['status'] ?? 'PENDING'));
            if ($dst === 'VERIFIED') {
                $tracker = self::computeRetentionTracker($camp, $deliv, self::getVerificationLogs($campaignId));
                $restoredStatus = !empty($tracker['retention_completed']) && empty($tracker['has_violation']) ? 'READY_FOR_RELEASE' : 'VERIFYING';
            } elseif ($dst === 'VERIFYING') {
                $restoredStatus = 'VERIFYING';
            }
        } elseif (!$hasHeld) {
            $restoredStatus = !empty($camp['selected_creator_id']) ? 'AWAITING_PAYMENT' : 'APPROVED';
        }
        $cleanNotes = trim($notes) ?: 'Refund request declined after administrative review.';
        Database::execute(
            "UPDATE campaigns SET refund_requested = 0, status = ?, admin_notes = ? WHERE id = ?",
            [$restoredStatus, "Refund declined: {$cleanNotes}", $campaignId]
        );
        self::insertNotificationSafe(
            (int)$camp['brand_id'],
            'Refund Request Declined',
            "Your refund request for '{$camp['title']}' was declined by an administrator: {$cleanNotes}",
            'escrow',
            'brand.php?tab=escrow'
        );
        self::addAuditLog('escrow', $campaignId, 'REFUND_REJECTED', "Admin #{$adminId} declined refund request. Restored to {$restoredStatus}: {$cleanNotes}", $adminId);
        self::processAutomaticMilestoneReleases($campaignId, $adminId);
        return ['success' => true, 'restored_status' => $restoredStatus];
    }

    /**
     * Brand-scoped disputes list.
     */
    public static function getBrandDisputes(int $brandId): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return [];
        }
        return Database::query(
            "SELECT d.*, c.title AS campaign_title, c.budget, c.status AS campaign_status, c.platform, c.brand_id,
                    cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar,
                    adm.name AS resolved_by_name,
                    MAX(del.content_url) AS content_url,
                    MAX(et.reference_code) AS escrow_reference,
                    MAX(et.status) AS escrow_status
             FROM disputes d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             LEFT JOIN users adm ON d.resolved_by = adm.id
             LEFT JOIN deliverables del ON (d.deliverable_id = del.id OR del.campaign_id = d.campaign_id)
             LEFT JOIN escrow_transactions et ON et.campaign_id = d.campaign_id
             WHERE c.brand_id = ?
             GROUP BY d.id
             ORDER BY d.id DESC",
            [$brandId]
        );
    }

    /**
     * Brand raises a dispute with optional supporting image evidence stored in uploads/evidence/.
     */
    public static function raiseBrandDispute(int $campaignId, int $brandId, string $reason, string $details, ?array $evidenceFile = null): array {
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? AND brand_id = ? LIMIT 1", [$campaignId, $brandId]);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found or unauthorized.'];
        }
        if (empty($camp['selected_creator_id'])) {
            return ['success' => false, 'error' => 'You can only raise a dispute once a creator is assigned to the campaign.'];
        }
        if (trim($reason) === '' || trim($details) === '') {
            return ['success' => false, 'error' => 'Dispute reason and detailed explanation are required.'];
        }
        $evidenceFilename = null;
        if ($evidenceFile && !empty($evidenceFile['name']) && (int)($evidenceFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = self::saveSafeImageUpload($evidenceFile, 'uploads/evidence', 'dsp_' . $campaignId);
            if (empty($up['success'])) {
                return ['success' => false, 'error' => $up['error'] ?? 'Evidence upload failed.'];
            }
            $evidenceFilename = $up['filename'];
        }
        $res = self::raiseDispute($campaignId, $brandId, $reason, $details);
        if (!empty($res['success']) && $evidenceFilename && !empty($res['dispute_id'])) {
            Database::execute("UPDATE disputes SET evidence_file = ? WHERE id = ?", [$evidenceFilename, (int)$res['dispute_id']]);
        }
        return $res;
    }

    /**
     * Live Brand analytics & reporting dataset for Analytics & Reports module + CSV export.
     */
    public static function getBrandAnalyticsData(int $brandId): array {
        $ov = self::getBrandOverviewData($brandId);
        $campaigns = self::getBrandCampaigns($brandId);
        $totalDeliverables = 0;
        $verifiedDeliverables = 0;
        $categoryTotals = [];
        foreach ($campaigns as $c) {
            $cat = $c['category'] ?? 'General';
            if (!isset($categoryTotals[$cat])) {
                $categoryTotals[$cat] = ['count' => 0, 'budget' => 0.0];
            }
            $categoryTotals[$cat]['count']++;
            $categoryTotals[$cat]['budget'] += (float)($c['budget'] ?? 0);
            if (!empty($c['deliverable_id'])) {
                $totalDeliverables++;
                if (strtoupper((string)($c['deliverable_status'] ?? '')) === 'VERIFIED') {
                    $verifiedDeliverables++;
                }
            }
        }
        $completionRate = $totalDeliverables > 0 ? round(($verifiedDeliverables / $totalDeliverables) * 100, 1) : 0.0;
        return [
            'overview' => $ov,
            'campaigns' => $campaigns,
            'total_deliverables' => $totalDeliverables,
            'verified_deliverables' => $verifiedDeliverables,
            'deliverable_completion_rate' => $completionRate,
            'category_breakdown' => $categoryTotals,
        ];
    }

    /**
     * Update Brand Profile & optional uploaded Brand Logo safely.
     */
    public static function updateBrandProfile(int $brandId, array $data, ?array $logoFile = null): array {
        if (!Database::isConnected() || $brandId <= 0) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'Brand name cannot be empty.'];
        }
        $website = trim((string)($data['website'] ?? ''));
        if ($website !== '') {
            $website = crtSanitizeOptionalUrl($website);
            if ($website === '') {
                return ['success' => false, 'error' => 'Please enter a valid website URL.'];
            }
        }
        $socials = [
            'instagram' => crtSanitizeOptionalUrl((string)($data['social_instagram'] ?? '')),
            'youtube' => crtSanitizeOptionalUrl((string)($data['social_youtube'] ?? '')),
            'x' => crtSanitizeOptionalUrl((string)($data['social_x'] ?? '')),
            'linkedin' => crtSanitizeOptionalUrl((string)($data['social_linkedin'] ?? '')),
        ];

        $updatePayload = [
            'name' => $name,
            'handle' => trim((string)($data['handle'] ?? '')),
            'bio' => trim((string)($data['bio'] ?? '')),
            'platform' => $data['platform'] ?? 'multi',
            'industry' => trim((string)($data['industry'] ?? '')) ?: null,
            'website' => $website !== '' ? $website : null,
            'contact_phone' => trim((string)($data['contact_phone'] ?? '')) ?: null,
            'social_links' => json_encode($socials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        if ($logoFile && !empty($logoFile['name']) && (int)($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = self::saveSafeImageUpload($logoFile, 'assets/uploads/brands', 'brand_' . $brandId);
            if (empty($up['success'])) {
                return ['success' => false, 'error' => $up['error'] ?? 'Logo upload failed.'];
            }
            $updatePayload['avatar_url'] = $up['relative_path'];
        }

        $ok = self::updateUser($brandId, $updatePayload);
        if ($ok) {
            self::addAuditLog('user', $brandId, 'BRAND_PROFILE_UPDATED', "Updated profile for '{$name}'", $brandId);
            return ['success' => true];
        }
        return ['success' => false, 'error' => 'Failed to save brand profile.'];
    }

    // =========================================================================
    // PAYMENT MILESTONES, RETENTION TRACKER, SNAPSHOTS & ADMIN MONITORING
    // =========================================================================

    /**
     * Validate custom 3-stage payment milestone percentages (must total exactly 100%)
     * and compute exact INR breakdown from campaign budget.
     */
    public static function validateAndBuildMilestones(array $rawMilestones, float $budget, array $dates = []): array {
        $defaults = [
            1 => [
                'title' => 'Application Approval',
                'condition_code' => 'APPLICATION_APPROVED',
                'condition_label' => 'Released after creator application/invitation acceptance',
                'percentage' => 10.0,
            ],
            2 => [
                'title' => 'Content Submission & Brand Approval',
                'condition_code' => 'CONTENT_APPROVED',
                'condition_label' => 'Released after content submission & brand approval',
                'percentage' => 40.0,
            ],
            3 => [
                'title' => 'Post Retention & Verification Completed',
                'condition_code' => 'RETENTION_COMPLETED',
                'condition_label' => 'Released after required post retention period & verification pass',
                'percentage' => 50.0,
            ],
        ];

        $stages = [];
        $sumPct = 0.0;
        $deadline = !empty($dates['deadline']) ? (string)$dates['deadline'] : date('Y-m-d', strtotime('+14 days'));
        $rDays = (int)($dates['retention_days'] ?? 0);
        $expDates = [
            1 => !empty($dates['start_date']) ? (string)$dates['start_date'] : date('Y-m-d'),
            2 => $deadline,
            3 => !empty($dates['end_date']) ? (string)$dates['end_date'] : date('Y-m-d', strtotime($deadline . ' +' . ($rDays > 0 ? $rDays : 1) . ' days')),
        ];

        $allowedConds = ['APPLICATION_APPROVED', 'CONTENT_APPROVED', 'RETENTION_COMPLETED', 'CUSTOM'];

        for ($i = 1; $i <= 3; $i++) {
            $inputRow = $rawMilestones[$i] ?? ($rawMilestones[$i - 1] ?? null);
            $def = $defaults[$i];
            if (is_array($inputRow)) {
                $pct = round((float)($inputRow['percentage'] ?? $def['percentage']), 2);
                $title = trim((string)($inputRow['title'] ?? $def['title'])) ?: $def['title'];
                $condLabel = trim((string)($inputRow['condition_label'] ?? $def['condition_label'])) ?: $def['condition_label'];
                $condCode = strtoupper(trim((string)($inputRow['condition_code'] ?? $def['condition_code'])));
                if (!in_array($condCode, $allowedConds, true)) {
                    $condCode = $def['condition_code'];
                }
            } else {
                $pct = $def['percentage'];
                $title = $def['title'];
                $condLabel = $def['condition_label'];
                $condCode = $def['condition_code'];
            }
            if ($pct < 0 || $pct > 100) {
                return ['success' => false, 'error' => "Milestone #{$i} percentage must be between 0% and 100%."];
            }
            $sumPct += $pct;
            $stages[$i] = [
                'milestone_order' => $i,
                'title' => $title,
                'condition_code' => $condCode,
                'condition_label' => $condLabel,
                'percentage' => $pct,
                'amount' => 0.0,
                'expected_release_date' => $expDates[$i] ?? $deadline,
            ];
        }

        if (abs($sumPct - 100.0) > 0.01) {
            return ['success' => false, 'error' => 'Payment milestone percentages must add up to exactly 100% (currently ' . number_format($sumPct, 2) . '%).'];
        }

        $a1 = round($budget * ($stages[1]['percentage'] / 100.0), 2);
        $a2 = round($budget * ($stages[2]['percentage'] / 100.0), 2);
        $a3 = round($budget - $a1 - $a2, 2);
        $stages[1]['amount'] = $a1;
        $stages[2]['amount'] = $a2;
        $stages[3]['amount'] = $a3;

        return ['success' => true, 'milestones' => array_values($stages)];
    }

    /**
     * Compute post retention progress starting upon content approval/verification.
     */
    public static function computeRetentionTracker(array $camp, ?array $deliv = null, array $logs = []): array {
        $requiredDays = (int)($camp['retention_days'] ?? 0);
        $delivStatus = strtoupper((string)($deliv['status'] ?? 'PENDING'));
        $brandReview = strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'));
        $campStatus = strtoupper((string)($camp['status'] ?? 'PENDING_APPROVAL'));

        $checkpointStatuses = [1 => 'PENDING', 2 => 'PENDING', 3 => 'PENDING'];
        $hasFailedCheck = false;
        foreach ($logs as $vl) {
            $cn = (int)($vl['check_number'] ?? 0);
            $st = strtoupper((string)($vl['status'] ?? 'PENDING'));
            if ($cn >= 1 && $cn <= 3) {
                if ($checkpointStatuses[$cn] === 'PENDING') {
                    $checkpointStatuses[$cn] = $st;
                }
            }
            if ($st === 'FAILED') {
                $hasFailedCheck = true;
            }
        }
        $passedCheckCount = 0;
        for ($i = 1; $i <= 3; $i++) {
            if ($checkpointStatuses[$i] === 'VERIFIED') {
                $passedCheckCount++;
            } elseif ($checkpointStatuses[$i] === 'FAILED') {
                $hasFailedCheck = true;
            }
        }
        $allThreePassed = ($passedCheckCount === 3) && !$hasFailedCheck;

        $latestExecLog = null;
        foreach ($logs as $vl) {
            if (!empty($vl['executed_at']) && strtoupper((string)($vl['status'] ?? 'PENDING')) !== 'PENDING') {
                $latestExecLog = $vl;
                break; // logs ordered DESC
            }
        }
        $latestMap = $latestExecLog
            ? self::mapRetentionStatusLabel($latestExecLog['status'] ?? 'PENDING', $latestExecLog['http_status_code'] !== null ? (int)$latestExecLog['http_status_code'] : null, $latestExecLog['response_summary'] ?? '')
            : self::mapRetentionStatusLabel('PENDING');

        $hasViolation = ($delivStatus === 'FAILED') || $hasFailedCheck || ($latestMap['key'] === 'removed');
        $trackingStarted = ($deliv !== null) && (
            $brandReview === 'APPROVED'
            || in_array($campStatus, ['READY_FOR_RELEASE', 'SETTLED'], true)
        );

        $pubRaw = $trackingStarted ? ($deliv['reviewed_at'] ?: ($deliv['verification_completed_at'] ?: ($deliv['submitted_at'] ?? null))) : null;
        $daysCompleted = 0;
        $daysRemaining = $requiredDays;
        $completionPct = 0;
        $expectedEnd = null;
        $retentionCompleted = false;

        if ($trackingStarted && $pubRaw) {
            $pubTs = strtotime((string)$pubRaw);
            if ($pubTs !== false) {
                if ($requiredDays > 0) {
                    $daysCompleted = (int)max(0, floor((time() - $pubTs) / 86400));
                    $daysRemaining = max(0, $requiredDays - $daysCompleted);
                    $completionPct = min(100, (int)round(($daysCompleted / $requiredDays) * 100));
                    $expectedEnd = date('Y-m-d', strtotime("+{$requiredDays} days", $pubTs));
                    $retentionCompleted = ($daysRemaining === 0) && !$hasViolation && ($brandReview === 'APPROVED') && $allThreePassed;
                } else {
                    $retentionCompleted = ($brandReview === 'APPROVED') && $allThreePassed && !$hasViolation;
                    $completionPct = $retentionCompleted ? 100 : (int)round(($passedCheckCount / 3) * 100);
                    $expectedEnd = date('Y-m-d', $pubTs);
                }
            }
        }

        if ($campStatus === 'SETTLED') {
            $daysCompleted = max($daysCompleted, $requiredDays);
            $daysRemaining = 0;
            $completionPct = 100;
            $retentionCompleted = !$hasViolation;
            $allThreePassed = !$hasViolation;
            $passedCheckCount = 3;
        }

        $statusLabel = 'Not Started';
        $badgeClass = 'muted';
        if ($hasViolation) {
            $statusLabel = 'Retention Violation';
            $badgeClass = 'rejected';
        } elseif (!$trackingStarted) {
            $statusLabel = $deliv ? ($brandReview === 'REJECTED' ? 'Rejected — Resubmit Required' : 'Awaiting Brand Review') : 'Pending Content';
            $badgeClass = $brandReview === 'REJECTED' ? 'rejected' : 'pending';
        } elseif ($retentionCompleted) {
            $statusLabel = 'Completed (3/3 Checks Passed)';
            $badgeClass = 'settled';
        } elseif ($latestMap['key'] === 'unavailable') {
            $statusLabel = 'Check Unavailable';
            $badgeClass = 'warning';
        } else {
            $statusLabel = "Tracking Active ({$passedCheckCount}/3 Checks)";
            $badgeClass = 'approved';
        }

        return [
            'started' => $trackingStarted,
            'publication_date' => $pubRaw,
            'publication_date_formatted' => $pubRaw ? date('M d, Y', strtotime((string)$pubRaw)) : 'Pending Brand Review',
            'required_days' => $requiredDays,
            'days_completed' => $daysCompleted,
            'days_remaining' => $daysRemaining,
            'completion_pct' => $completionPct,
            'passed_checkpoints' => $passedCheckCount,
            'total_checkpoints' => 3,
            'all_three_passed' => $allThreePassed,
            'checkpoint_statuses' => $checkpointStatuses,
            'retention_completed' => $retentionCompleted,
            'has_violation' => $hasViolation,
            'latest_availability' => $latestMap,
            'expected_completion_date' => $expectedEnd,
            'expected_completion_formatted' => $expectedEnd ? date('M d, Y', strtotime($expectedEnd)) : '—',
            'status_label' => $statusLabel,
            'badge_class' => $badgeClass,
        ];
    }

    /**
     * Synchronize campaign milestone PENDING/ELIGIBLE states strictly from DB conditions.
     */
    public static function syncCampaignMilestoneStatuses(int $campaignId): void {
        if (!Database::isConnected() || $campaignId <= 0) {
            return;
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
        if (!$camp) {
            return;
        }
        $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
        $logs = self::getVerificationLogs($campaignId);
        $tracker = self::computeRetentionTracker($camp, $deliv ?: null, $logs);
        $milestones = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$campaignId]);
        if (empty($milestones)) {
            return;
        }

        $campStatus = strtoupper((string)($camp['status'] ?? 'APPROVED'));
        $isCancelled = in_array($campStatus, ['CANCELLED', 'REJECTED'], true);
        $hasException = !empty($camp['refund_requested'])
            || $campStatus === 'REVIEW_REQUIRED'
            || (bool)Database::fetch("SELECT id FROM disputes WHERE campaign_id = ? AND status IN ('OPEN','UNDER_REVIEW') LIMIT 1", [$campaignId]);
        $hasCreator = !empty($camp['selected_creator_id']);
        $hasFundedEscrow = (bool)Database::fetch(
            "SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1",
            [$campaignId]
        );
        $isFundedState = $hasFundedEscrow && !in_array($campStatus, ['AWAITING_PAYMENT', 'PENDING_APPROVAL', 'DRAFT'], true);
        $linkOk = !$deliv || !in_array(strtoupper((string)($deliv['link_status'] ?? 'PENDING')), ['INVALID_LINK', 'INACCESSIBLE', 'FAILED'], true);
        $hasValidDeliverable = $deliv && $linkOk && strtoupper((string)($deliv['status'] ?? '')) !== 'FAILED';
        $brandApproved = $deliv && strtoupper((string)($deliv['brand_review_status'] ?? '')) === 'APPROVED';

        foreach ($milestones as $ms) {
            $cur = strtoupper((string)($ms['status'] ?? 'PENDING'));
            if ($cur === 'RELEASED') {
                continue;
            }
            if ($isCancelled) {
                $target = 'CANCELLED';
            } elseif ($hasException) {
                $target = 'PENDING';
            } else {
                $cond = strtoupper((string)($ms['condition_code'] ?? 'CUSTOM'));
                if ($cond === 'APPLICATION_APPROVED') {
                    $target = ($hasCreator && $isFundedState) ? 'ELIGIBLE' : 'PENDING';
                } elseif ($cond === 'CONTENT_APPROVED') {
                    // Stage 2 (40%) becomes eligible as soon as valid deliverable is explicitly approved by Brand
                    $target = ($hasCreator && $isFundedState && $hasValidDeliverable && $brandApproved) ? 'ELIGIBLE' : 'PENDING';
                } elseif ($cond === 'RETENTION_COMPLETED' || $cond === 'CUSTOM') {
                    // Stage 3 (50%) requires Brand approval AND all 3 retention checkpoints passed AND zero violations
                    $target = ($hasCreator && $isFundedState && $hasValidDeliverable && $brandApproved && !empty($tracker['all_three_passed']) && !empty($tracker['retention_completed']) && empty($tracker['has_violation'])) ? 'ELIGIBLE' : 'PENDING';
                } else {
                    $target = 'PENDING';
                }
            }
            if ($target !== $cur) {
                Database::execute("UPDATE campaign_milestones SET status = ? WHERE id = ? AND status != 'RELEASED'", [$target, (int)$ms['id']]);
            }
        }
    }

    /**
     * Full milestone summary + retention tracker + escrow balance & commission breakdown for one campaign.
     */
    public static function getCampaignMilestoneSummary(int $campaignId): array {
        $out = [
            'campaign' => null,
            'milestones' => [],
            'total_budget' => 0.0,
            'commission_pct' => 10.0,
            'commission_amount' => 0.0,
            'net_creator_payout' => 0.0,
            'released_amount' => 0.0,
            'released_net_amount' => 0.0,
            'commission_earned_so_far' => 0.0,
            'eligible_amount' => 0.0,
            'pending_total' => 0.0,
            'remaining_escrow_balance' => 0.0,
            'next_milestone' => null,
            'expected_release_date' => null,
            'retention_tracker' => null,
        ];
        if (!Database::isConnected() || $campaignId <= 0) {
            return $out;
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
        if (!$camp) {
            return $out;
        }
        self::syncCampaignMilestoneStatuses($campaignId);

        $commPct = self::getCampaignCommissionPct($campaignId);
        $feePaidByBrand = self::hasBrandPaidPlatformFeeUpfront($campaignId);
        $deductPct = $feePaidByBrand ? 0.0 : $commPct;
        $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
        $logs = self::getVerificationLogs($campaignId);
        $tracker = self::computeRetentionTracker($camp, $deliv ?: null, $logs);
        $rows = Database::query(
            "SELECT cm.*, et.reference_code AS tx_reference, et.created_at AS tx_created_at
             FROM campaign_milestones cm
             LEFT JOIN escrow_transactions et ON cm.escrow_tx_id = et.id
             WHERE cm.campaign_id = ?
             ORDER BY cm.milestone_order ASC",
            [$campaignId]
        );

        $budget = (float)($camp['budget'] ?? 0);
        $released = 0.0;
        $eligible = 0.0;
        $pendingOnly = 0.0;
        $nextMs = null;

        foreach ($rows as &$r) {
            $amt = (float)$r['amount'];
            $msComm = round($amt * ($deductPct / 100.0), 2);
            $r['commission_pct'] = $deductPct;
            $r['commission_amount'] = $msComm;
            $r['creator_net_amount'] = round(max(0.0, $amt - $msComm), 2);
            $st = strtoupper((string)$r['status']);
            if ($st === 'RELEASED') {
                $released += $amt;
            } elseif ($st === 'ELIGIBLE') {
                $eligible += $amt;
                if ($nextMs === null) $nextMs = $r;
            } elseif ($st === 'PENDING') {
                $pendingOnly += $amt;
                if ($nextMs === null) $nextMs = $r;
            }
            if ((int)$r['milestone_order'] === 3 && !empty($tracker['expected_completion_date'])) {
                $r['expected_release_date'] = $tracker['expected_completion_date'];
            }
            $r['expected_release_formatted'] = !empty($r['expected_release_date']) ? date('M d, Y', strtotime((string)$r['expected_release_date'])) : '—';
            $r['released_at_formatted'] = !empty($r['released_at']) ? date('M d, Y H:i', strtotime((string)$r['released_at'])) : null;
        }

        $totalComm = round($budget * ($deductPct / 100.0), 2);
        $commSoFar = round($released * ($deductPct / 100.0), 2);
        $remainingEscrow = max(0.0, round($budget - $released, 2));
        $out['campaign'] = $camp;
        $out['milestones'] = $rows;
        $out['total_budget'] = round($budget, 2);
        $out['commission_pct'] = $commPct;
        $out['fee_paid_by_brand'] = $feePaidByBrand;
        $out['commission_amount'] = $totalComm;
        $out['net_creator_payout'] = round(max(0.0, $budget - $totalComm), 2);
        $out['released_amount'] = round($released, 2);
        $out['released_net_amount'] = round(max(0.0, $released - $commSoFar), 2);
        $out['commission_earned_so_far'] = $commSoFar;
        $out['eligible_amount'] = round($eligible, 2);
        $out['pending_total'] = round($budget - $released, 2);
        $out['remaining_escrow_balance'] = $remainingEscrow;
        $out['next_milestone'] = $nextMs;
        $out['expected_release_date'] = $nextMs['expected_release_date'] ?? ($tracker['expected_completion_date'] ?? ($camp['deadline'] ?? null));
        $out['retention_tracker'] = $tracker;
        return $out;
    }

    /**
     * Automatically releases ONLY Stage 1 (APPLICATION_APPROVED, 10%) once escrow is funded.
     * Stage 2 (40% CONTENT_APPROVED) and Stage 3 (50% RETENTION_COMPLETED) are NEVER auto-released;
     * Stage 2 requires explicit Brand approval & payout, and Stage 3 requires explicit Brand "Release Final Escrow".
     */
    public static function processAutomaticMilestoneReleases(int $campaignId, int $actorId = 0): array {
        $result = ['released_count' => 0, 'released_net' => 0.0, 'commission_recorded' => 0.0, 'milestones' => [], 'blocked_reason' => null];
        if (!Database::isConnected() || $campaignId <= 0) {
            return $result;
        }
        $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1", [$campaignId]);
        if (!$camp) {
            return $result;
        }
        $cSt = strtoupper((string)($camp['status'] ?? ''));
        if (in_array($cSt, ['CANCELLED', 'REJECTED', 'SETTLED', 'REVIEW_REQUIRED'], true) || !empty($camp['refund_requested'])) {
            $result['blocked_reason'] = 'Campaign is in exceptional review, cancelled, or settled state.';
            return $result;
        }
        $openDisp = Database::fetch("SELECT id FROM disputes WHERE campaign_id = ? AND status IN ('OPEN','UNDER_REVIEW') LIMIT 1", [$campaignId]);
        if ($openDisp) {
            $result['blocked_reason'] = 'Open dispute pauses automatic milestone disbursements.';
            return $result;
        }
        if (empty($camp['selected_creator_id'])) {
            return $result;
        }

        self::syncCampaignMilestoneStatuses($campaignId);
        // Strictly auto-release Stage 1 (APPLICATION_APPROVED) ONLY — never Stage 2 (40%) or Stage 3 (50%)
        $eligibleMs = Database::query(
            "SELECT * FROM campaign_milestones
             WHERE campaign_id = ? AND status = 'ELIGIBLE' AND UPPER(COALESCE(condition_code, '')) = 'APPLICATION_APPROVED'
             ORDER BY milestone_order ASC",
            [$campaignId]
        );
        if (empty($eligibleMs)) {
            return $result;
        }
        $effActor = $actorId > 0 ? $actorId : (int)($camp['brand_id'] ?? 1);
        foreach ($eligibleMs as $ems) {
            $rel = self::releaseMilestoneEscrow((int)$ems['id'], $effActor, true);
            if (!empty($rel['success'])) {
                $result['released_count']++;
                $result['released_net'] += (float)($rel['net_payout'] ?? $rel['amount'] ?? 0);
                $result['commission_recorded'] += (float)($rel['commission_amount'] ?? 0);
                $result['milestones'][] = $rel;
            }
        }
        return $result;
    }

    /**
     * Release a single milestone payout using DB transactions, row locks, single commission deduction, and duplicate guards.
     */
    public static function releaseMilestoneEscrow(int $milestoneId, int $actorId, bool $isAutomatic = false): array {
        if (!Database::isConnected() || $milestoneId <= 0 || $actorId <= 0) {
            return ['success' => false, 'error' => 'Database connection and valid milestone are required.'];
        }

        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            $ms = Database::fetch("SELECT * FROM campaign_milestones WHERE id = ? FOR UPDATE", [$milestoneId]);
            if (!$ms) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Payment milestone not found.'];
            }

            $campaignId = (int)$ms['campaign_id'];
            $camp = Database::fetch("SELECT * FROM campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
            if (!$camp) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Associated campaign not found.'];
            }

            $brandId = (int)$camp['brand_id'];
            if (!self::isAuthorizedEscrowActor($actorId, $brandId)) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unauthorized: Only the owning Brand Sponsor, system workflow, or Admin can release milestone payouts.'];
            }

            $campStatUpper = strtoupper((string)$camp['status']);
            if (in_array($campStatUpper, ['CANCELLED', 'REJECTED', 'SETTLED', 'REVIEW_REQUIRED'], true) || !empty($camp['refund_requested'])) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Campaign is settled, cancelled, under refund review, or blocked for exceptional inspection.'];
            }

            $openDispute = Database::fetch("SELECT id FROM disputes WHERE campaign_id = ? AND status IN ('OPEN','UNDER_REVIEW') LIMIT 1 FOR UPDATE", [$campaignId]);
            if ($openDispute) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'An open dispute blocks milestone release until Admin mediation concludes.'];
            }

            if (strtoupper((string)$ms['status']) === 'RELEASED') {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate payout blocked: This milestone has already been released.'];
            }

            $dupSettle = Database::fetch("SELECT id FROM settlements WHERE milestone_id = ? LIMIT 1", [$milestoneId]);
            if ($dupSettle) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Duplicate payout blocked by settlement ledger constraint.'];
            }

            $creatorId = (int)($camp['selected_creator_id'] ?? 0);
            if ($creatorId <= 0) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'A creator must be assigned before releasing milestone payouts.'];
            }

            $deliv = Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
            $logs = self::getVerificationLogs($campaignId);
            $tracker = self::computeRetentionTracker($camp, $deliv ?: null, $logs);
            $condCode = strtoupper((string)($ms['condition_code'] ?? 'CUSTOM'));
            $linkStatusUpper = $deliv ? strtoupper((string)($deliv['link_status'] ?? 'PENDING')) : 'PENDING';
            $linkFailed = $deliv && in_array($linkStatusUpper, ['INVALID_LINK', 'INACCESSIBLE', 'FAILED'], true);

            if ($condCode === 'CONTENT_APPROVED') {
                $okDeliv = $deliv && !$linkFailed && strtoupper((string)($deliv['status'] ?? '')) !== 'FAILED' && strtoupper((string)($deliv['brand_review_status'] ?? '')) === 'APPROVED';
                if (!$okDeliv) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Stage 2 (40%) requires submitted content with a valid link and explicit Brand approval first.'];
                }
            } elseif ($condCode === 'RETENTION_COMPLETED' || $condCode === 'CUSTOM') {
                if (!$deliv || $linkFailed || strtoupper((string)($deliv['status'] ?? '')) === 'FAILED') {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Final milestone requires valid verified content checks before payout.'];
                }
                if (strtoupper((string)($deliv['brand_review_status'] ?? '')) !== 'APPROVED') {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Final milestone requires explicit Brand content approval first.'];
                }
                if (!empty($tracker['has_violation'])) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Retention violation detected: final milestone cannot be released while content is removed/failed.'];
                }
                if (empty($tracker['all_three_passed'])) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => "Final milestone requires all 3 retention verification checkpoints (Hour 1, Hour 12, Hour 24) to pass ({$tracker['passed_checkpoints']}/3 passed)."];
                }
                if (empty($tracker['retention_completed'])) {
                    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                    return ['success' => false, 'error' => "Final milestone stays pending until the {$tracker['required_days']}-day post retention period is completed ({$tracker['days_remaining']} day(s) remaining)."];
                }
            }

            // Ensure sufficient unreleased escrow funds remain
            $heldDeposit = Database::fetch("SELECT id, amount FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' ORDER BY id ASC LIMIT 1 FOR UPDATE", [$campaignId]);
            if (!$heldDeposit) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'No active held escrow deposit found for this campaign. Fund escrow before releasing milestones.'];
            }

            $grossMsAmount = round((float)$ms['amount'], 2);
            $releasedBeforeRow = Database::fetch(
                "SELECT COALESCE(SUM(amount), 0) AS rel_sum FROM campaign_milestones WHERE campaign_id = ? AND status = 'RELEASED'",
                [$campaignId]
            );
            $remainingEscrow = round((float)$camp['budget'] - (float)($releasedBeforeRow['rel_sum'] ?? 0), 2);
            if ($grossMsAmount > $remainingEscrow + 0.01) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return ['success' => false, 'error' => 'Insufficient remaining escrow balance for this milestone.'];
            }

            // If Brand paid platform fee + GST upfront on checkout, release 100% of agreed milestone without double deduction
            $feeAlreadyPaidUpfront = self::hasBrandPaidPlatformFeeUpfront($campaignId);
            $commPct = $feeAlreadyPaidUpfront
                ? 0.0
                : (isset($camp['commission_pct']) && (float)$camp['commission_pct'] >= 0
                    ? round((float)$camp['commission_pct'], 2)
                    : self::getDefaultPlatformCommissionPct());
            $commAmt = round($grossMsAmount * ($commPct / 100.0), 2);
            $netCreatorPayout = round(max(0.0, $grossMsAmount - $commAmt), 2);

            $refCode = ($isAutomatic ? 'AUTO-MS' : 'REL-MS') . (int)$ms['milestone_order'] . '-' . str_pad((string)$campaignId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(2)));
            $releaseModeLabel = $isAutomatic ? 'Automatic milestone release' : 'Milestone release';
            $msNote = $feeAlreadyPaidUpfront
                ? "{$releaseModeLabel} #{$ms['milestone_order']} ({$ms['title']}): " . formatINR($netCreatorPayout) . " creator escrow payout (Brand paid platform fee separately)."
                : "{$releaseModeLabel} #{$ms['milestone_order']} ({$ms['title']}): Net " . formatINR($netCreatorPayout) . " creator payout (Gross " . formatINR($grossMsAmount) . " less {$commPct}% fee " . formatINR($commAmt) . ").";
            Database::execute(
                "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, milestone_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
                 VALUES (?, ?, ?, ?, 'RELEASE_SIMULATED', ?, ?, ?, ?, 'RELEASED', ?, 'DEMO_SIMULATED', ?)",
                [
                    $campaignId,
                    $brandId,
                    $creatorId,
                    $milestoneId,
                    $netCreatorPayout,
                    $grossMsAmount,
                    $commAmt,
                    $commPct,
                    $refCode,
                    $msNote,
                ]
            );
            $txId = (int)Database::lastInsertId();

            if (!$feeAlreadyPaidUpfront && $commAmt > 0) {
                self::recordPlatformCommissionInTx(
                    $campaignId,
                    $milestoneId,
                    $txId,
                    $grossMsAmount,
                    $commPct,
                    $brandId,
                    $creatorId,
                    (string)($camp['title'] ?? '')
                );
            }

            $hasApprovedDelivAlready = $deliv
                && !$linkFailed
                && !in_array(strtoupper((string)($deliv['status'] ?? '')), ['FAILED', 'FLAGGED'], true)
                && strtoupper((string)($deliv['brand_review_status'] ?? '')) === 'APPROVED';
            $lockFirstForApproval = ($condCode === 'APPLICATION_APPROVED') && !$hasApprovedDelivAlready;
            $settWithdrawalStatus = $lockFirstForApproval ? 'LOCKED' : 'AVAILABLE';

            Database::execute(
                "INSERT INTO settlements (campaign_id, milestone_id, settlement_scope, escrow_id, creator_id, settled_amount, withdrawal_status, unlocked_at, settled_by, notes)
                 VALUES (?, ?, 'MILESTONE', ?, ?, ?, ?, ?, ?, ?)",
                [
                    $campaignId,
                    $milestoneId,
                    $txId,
                    $creatorId,
                    $netCreatorPayout,
                    $settWithdrawalStatus,
                    $lockFirstForApproval ? null : date('Y-m-d H:i:s'),
                    $actorId,
                    "{$releaseModeLabel} #{$ms['milestone_order']}: {$ms['title']} (Net " . formatINR($netCreatorPayout) . ", Fee " . formatINR($commAmt) . ")",
                ]
            );

            Database::execute(
                "UPDATE campaign_milestones SET status = 'RELEASED', escrow_tx_id = ?, released_by = ?, released_at = NOW() WHERE id = ?",
                [$txId, $actorId, $milestoneId]
            );

            if (!$lockFirstForApproval) {
                Database::execute("UPDATE users SET simulated_balance = ROUND(simulated_balance + ?, 2) WHERE id = ?", [$netCreatorPayout, $creatorId]);
            }
            $freshCrBalMs = round((float)(Database::fetch("SELECT simulated_balance FROM users WHERE id = ?", [$creatorId])['simulated_balance'] ?? 0), 2);
            WalletBankService::recordTransactionInTx([
                'user_id' => $creatorId,
                'campaign_id' => $campaignId,
                'related_escrow_tx_id' => $txId > 0 ? $txId : null,
                'reference_code' => $refCode,
                'idempotency_key' => 'wt_cr_' . $refCode,
                'transaction_type' => 'CREATOR_PAYMENT',
                'direction' => 'CREDIT',
                'amount' => $netCreatorPayout,
                'balance_after' => $freshCrBalMs,
                'payment_method' => 'DEMO_SIMULATED',
                'status' => $lockFirstForApproval ? 'PENDING' : 'COMPLETED',
                'notes' => $lockFirstForApproval
                    ? "First Payment – Locked awaiting Brand content approval for '{$camp['title']}'"
                    : "Milestone payout released for '{$camp['title']}' ({$ms['title']})",
            ]);
            WalletBankService::recordTransactionInTx([
                'user_id' => $brandId,
                'campaign_id' => $campaignId,
                'related_escrow_tx_id' => $txId > 0 ? $txId : null,
                'reference_code' => 'BR-' . $refCode,
                'idempotency_key' => 'wt_br_' . $refCode,
                'transaction_type' => 'ESCROW_RELEASE',
                'direction' => 'DEBIT',
                'amount' => $netCreatorPayout,
                'payment_method' => 'DEMO_SIMULATED',
                'status' => 'COMPLETED',
                'notes' => "Escrow milestone released to creator for '{$camp['title']}' ({$ms['title']})",
            ]);

            // Check if all milestones are now released -> close campaign & mark held deposits released
            $unreleasedCnt = (int)(Database::fetch(
                "SELECT COUNT(*) AS c FROM campaign_milestones WHERE campaign_id = ? AND status != 'RELEASED' AND status != 'CANCELLED'",
                [$campaignId]
            )['c'] ?? 0);
            if ($unreleasedCnt === 0) {
                Database::execute("UPDATE campaigns SET status = 'SETTLED' WHERE id = ?", [$campaignId]);
                Database::execute("UPDATE escrow_transactions SET status = 'RELEASED' WHERE campaign_id = ? AND status = 'HELD'", [$campaignId]);
            }

            $isFinalSettle = ($unreleasedCnt === 0);
            if ($condCode === 'APPLICATION_APPROVED' && $lockFirstForApproval) {
                $notifCreatorTitle = 'First Payment Secured (Locked Until Approval)';
                $notifCreatorMsg = "Your first payment is secured. It will become available for withdrawal after your submitted content is approved by the Brand. (" . formatINR($netCreatorPayout) . " for '{$camp['title']}', Ref: {$refCode}).";
            } elseif ($condCode === 'CONTENT_APPROVED') {
                $notifCreatorTitle = 'First Payment Released — Ready for Withdrawal';
                $notifCreatorMsg = "Your first payment has been released. You can now withdraw your earnings. (" . formatINR($netCreatorPayout) . " for '{$camp['title']}', Ref: {$refCode}).";
            } elseif ($condCode === 'RETENTION_COMPLETED' || $isFinalSettle) {
                $notifCreatorTitle = 'Second Payment Released — Ready for Withdrawal';
                $notifCreatorMsg = "Your second payment of " . formatINR($netCreatorPayout) . " for '{$camp['title']}' has been released to your Available for Withdrawal balance. You can now withdraw your earnings (Ref: {$refCode}).";
            } else {
                $notifCreatorTitle = 'Milestone Payout Released (' . $ms['percentage'] . '%)';
                $notifCreatorMsg = "Escrow milestone payout of " . formatINR($netCreatorPayout) . " for '{$camp['title']}' ({$ms['title']}) was credited to your Available for Withdrawal balance (Ref: {$refCode}).";
            }
            $notifBrandTitle = $isFinalSettle
                ? 'Final Escrow Payment Released'
                : ('Escrow Milestone Released (' . $ms['percentage'] . '%)');
            $notifAdminTitle = $isFinalSettle
                ? 'Final Escrow Settled & Commission Recorded'
                : 'Milestone Released & Commission Earned';
            $notifCreatorLink = 'escrow.php#crt-withdrawal-section';
            $notifBrandLink = 'brand.php?tab=escrow';
            $notifAdminLink = 'admin.php?tab=campaigns&view_campaign_id=' . $campaignId;

            $msCollabId = self::resolveCollaborationId($campaignId, $creatorId);
            $msEvtKey = 'ms_rel_' . $milestoneId . '_' . (int)$ms['milestone_order'];
            self::insertNotificationSafe(
                $creatorId,
                $notifCreatorTitle,
                $notifCreatorMsg,
                'settlement',
                $notifCreatorLink,
                $campaignId,
                $msCollabId,
                $msEvtKey
            );
            self::insertNotificationSafe(
                $brandId,
                $notifBrandTitle,
                "Milestone '{$ms['title']}' for '{$camp['title']}' released " . formatINR($netCreatorPayout) . " net to creator (Ref: {$refCode}).",
                'escrow',
                $notifBrandLink,
                $campaignId,
                $msCollabId,
                $msEvtKey
            );
            self::notifyAdmins(
                $notifAdminTitle,
                ($isFinalSettle ? "Final settlement " : "Milestone release ") . formatINR($netCreatorPayout) . " payout + " . formatINR($commAmt) . " commission ({$commPct}%) for '{$camp['title']}' (Ref: {$refCode}).",
                'escrow',
                $notifAdminLink,
                $campaignId,
                $msCollabId,
                'adm_' . $msEvtKey
            );
            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, new_value, user_id, ip_address)
                 VALUES ('settlement', ?, ?, ?, ?, ?)",
                [$campaignId, $isFinalSettle ? 'FINAL_ESCROW_RELEASED' : 'MILESTONE_ESCROW_RELEASED', "Milestone #{$ms['milestone_order']} net " . formatINR($netCreatorPayout) . " (Gross " . formatINR($grossMsAmount) . ", Commission " . formatINR($commAmt) . ") released to Creator #{$creatorId} [{$refCode}]", $actorId, self::getClientIp()]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return [
                'success' => true,
                'message' => $isFinalSettle ? 'Final Payment Released Successfully' : 'Milestone Payment Released Successfully',
                'amount' => $netCreatorPayout,
                'net_payout' => $netCreatorPayout,
                'gross_amount' => $grossMsAmount,
                'commission_amount' => $commAmt,
                'commission_pct' => $commPct,
                'reference_code' => $refCode,
                'withdrawal_status' => $settWithdrawalStatus,
                'settled' => $isFinalSettle,
                'automatic' => $isAutomatic,
            ];
        } catch (Exception $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[CreatorTrust] releaseMilestoneEscrow error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to release milestone payment due to transaction/lock constraint.'];
        }
    }

    /**
     * Escrow Funding Queue dataset with exact requested funding statuses:
     * Awaiting Funding | Funds Held | Partially Released | Fully Released | Refund Pending
     */
    public static function getEscrowFundingQueueData(): array {
        if (!Database::isConnected()) {
            return [];
        }
        $rows = Database::query(
            "SELECT c.id, c.title, c.budget, c.commission_pct, c.status, c.refund_requested, c.refund_reason, c.created_at,
                    b.name AS brand_name, cr.name AS creator_name,
                    EXISTS(SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD') AS has_held_escrow,
                    EXISTS(SELECT 1 FROM escrow_transactions et2 WHERE et2.campaign_id = c.id AND et2.transaction_type = 'DEPOSIT_SIMULATED') AS has_deposit,
                    COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS released_gross,
                    COALESCE((SELECT SUM(et3.amount) FROM escrow_transactions et3 WHERE et3.campaign_id = c.id AND et3.transaction_type = 'RELEASE_SIMULATED' AND et3.status = 'RELEASED'), 0) AS released_net,
                    COALESCE((SELECT SUM(prl.amount) FROM platform_revenue_ledger prl WHERE prl.campaign_id = c.id AND prl.entry_type = 'PLATFORM_COMMISSION'), 0)
                    - COALESCE((SELECT SUM(prl2.amount) FROM platform_revenue_ledger prl2 WHERE prl2.campaign_id = c.id AND prl2.entry_type = 'COMMISSION_REVERSED'), 0) AS commission_earned
             FROM campaigns c
             LEFT JOIN users b ON c.brand_id = b.id
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             WHERE c.status NOT IN ('DRAFT', 'REJECTED', 'CANCELLED')
             ORDER BY c.id DESC
             LIMIT 40"
        );
        foreach ($rows as &$r) {
            $budget = round((float)$r['budget'], 2);
            $commPct = isset($r['commission_pct']) && (float)$r['commission_pct'] >= 0 ? round((float)$r['commission_pct'], 2) : self::getDefaultPlatformCommissionPct();
            $estComm = round($budget * ($commPct / 100.0), 2);
            $estPayout = round(max(0.0, $budget - $estComm), 2);
            $relGross = round((float)($r['released_gross'] ?? 0), 2);
            $relNet = round((float)($r['released_net'] ?? 0), 2);
            if (strtoupper((string)$r['status']) === 'SETTLED' && $relGross < $budget) {
                $relGross = $budget;
            }
            $remEscrow = (!empty($r['has_held_escrow']) || strtoupper((string)$r['status']) === 'SETTLED')
                ? max(0.0, round($budget - $relGross, 2))
                : 0.0;

            $cSt = strtoupper((string)$r['status']);
            if (!empty($r['refund_requested']) || $cSt === 'CHANGES_REQUESTED') {
                $fStatus = 'Refund Pending';
                $fBadge = 'red';
            } elseif ($cSt === 'SETTLED' || (!empty($r['has_deposit']) && $remEscrow <= 0.01 && $relGross > 0)) {
                $fStatus = 'Fully Released';
                $fBadge = 'green';
            } elseif (!empty($r['has_held_escrow']) && $relGross > 0 && $remEscrow > 0.01) {
                $fStatus = 'Partially Released';
                $fBadge = 'navy';
            } elseif (!empty($r['has_held_escrow'])) {
                $fStatus = 'Funds Held';
                $fBadge = 'gold';
            } else {
                $fStatus = 'Awaiting Funding';
                $fBadge = 'amber';
            }
            $r['commission_pct'] = $commPct;
            $r['expected_commission'] = $estComm;
            $r['expected_creator_payout'] = $estPayout;
            $r['released_gross'] = $relGross;
            $r['released_net'] = $relNet;
            $r['remaining_escrow'] = $remEscrow;
            $r['funding_status'] = $fStatus;
            $r['funding_badge'] = $fBadge;
        }
        return $rows;
    }

    /**
     * Admin Exception Intervention Queue ONLY for:
     * A. Refund Requests | B. Link Unavailable | C. Broken/Invalid Links | D. Retention Failures | E. Disputes
     */
    public static function getAdminEscrowExceptionCases(): array {
        if (!Database::isConnected()) {
            return [];
        }
        $cases = [];
        $seenKey = [];

        // A, B, C, D from campaigns + latest deliverables
        $rows = Database::query(
            "SELECT c.id AS campaign_id, c.title AS campaign_title, c.budget, c.status AS campaign_status,
                    c.refund_requested, c.refund_reason, c.refund_requested_at, c.admin_notes,
                    b.name AS brand_name, cr.name AS creator_name,
                    d.id AS deliverable_id, d.status AS deliverable_status, d.link_status, d.retention_status,
                    d.link_verification_summary, d.capture_reason, d.content_url,
                    COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS released_gross,
                    EXISTS(SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD') AS has_held
             FROM campaigns c
             LEFT JOIN users b ON c.brand_id = b.id
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             LEFT JOIN deliverables d ON d.id = (SELECT d2.id FROM deliverables d2 WHERE d2.campaign_id = c.id ORDER BY d2.id DESC LIMIT 1)
             WHERE c.status NOT IN ('CANCELLED', 'REJECTED', 'SETTLED')
             ORDER BY c.id DESC"
        );

        foreach ($rows as $r) {
            $cid = (int)$r['campaign_id'];
            $remEscrow = !empty($r['has_held']) ? max(0.0, round((float)$r['budget'] - (float)$r['released_gross'], 2)) : (float)$r['budget'];
            $cSt = strtoupper((string)$r['campaign_status']);
            $lSt = strtoupper((string)($r['link_status'] ?? ''));
            $dSt = strtoupper((string)($r['deliverable_status'] ?? ''));
            $retSt = strtoupper((string)($r['retention_status'] ?? ''));

            if (!empty($r['refund_requested']) || $cSt === 'CHANGES_REQUESTED') {
                $cases[] = [
                    'category_code' => 'REFUND_REQUEST',
                    'category_label' => 'Refund Request',
                    'badge' => 'amber',
                    'campaign_id' => $cid,
                    'campaign_title' => (string)$r['campaign_title'],
                    'brand_name' => (string)($r['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($r['creator_name'] ?? 'Unassigned'),
                    'amount' => $remEscrow,
                    'reason' => (string)($r['refund_reason'] ?: ($r['admin_notes'] ?: 'Brand requested escrow refund review')),
                    'has_held' => !empty($r['has_held']),
                ];
                $seenKey[$cid . '_REF'] = true;
            } elseif ($retSt === 'REMOVED' || $dSt === 'FAILED' && $retSt === 'REMOVED') {
                $cases[] = [
                    'category_code' => 'RETENTION_FAILURE',
                    'category_label' => 'Retention Failure',
                    'badge' => 'red',
                    'campaign_id' => $cid,
                    'campaign_title' => (string)$r['campaign_title'],
                    'brand_name' => (string)($r['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($r['creator_name'] ?? 'Creator'),
                    'amount' => $remEscrow,
                    'reason' => (string)($r['link_verification_summary'] ?: 'Sponsored post was removed or violated retention requirements.'),
                    'has_held' => !empty($r['has_held']),
                ];
            } elseif ($lSt === 'INVALID_LINK' || $lSt === 'FAILED' || $dSt === 'FAILED') {
                $cases[] = [
                    'category_code' => 'BROKEN_LINK',
                    'category_label' => 'Broken / Invalid Link',
                    'badge' => 'red',
                    'campaign_id' => $cid,
                    'campaign_title' => (string)$r['campaign_title'],
                    'brand_name' => (string)($r['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($r['creator_name'] ?? 'Creator'),
                    'amount' => $remEscrow,
                    'reason' => (string)($r['link_verification_summary'] ?: 'HTTPS validation or link probe failed.'),
                    'has_held' => !empty($r['has_held']),
                ];
            } elseif ($lSt === 'INACCESSIBLE' || $dSt === 'FLAGGED' || $cSt === 'REVIEW_REQUIRED') {
                $cases[] = [
                    'category_code' => 'LINK_UNAVAILABLE',
                    'category_label' => 'Link Unavailable',
                    'badge' => 'amber',
                    'campaign_id' => $cid,
                    'campaign_title' => (string)$r['campaign_title'],
                    'brand_name' => (string)($r['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($r['creator_name'] ?? 'Creator'),
                    'amount' => $remEscrow,
                    'reason' => (string)($r['link_verification_summary'] ?: ($r['admin_notes'] ?: 'Automated check could not verify live link accessibility.')),
                    'has_held' => !empty($r['has_held']),
                ];
            }
        }

        // E. Active Open / Under Review Disputes
        $dispRows = Database::query(
            "SELECT dp.id AS dispute_id, dp.campaign_id, dp.reason, dp.status,
                    c.title AS campaign_title, c.budget, b.name AS brand_name, cr.name AS creator_name,
                    EXISTS(SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD') AS has_held
             FROM disputes dp
             INNER JOIN campaigns c ON dp.campaign_id = c.id
             LEFT JOIN users b ON c.brand_id = b.id
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             WHERE dp.status IN ('OPEN', 'UNDER_REVIEW')
             ORDER BY dp.id DESC"
        );
        foreach ($dispRows as $dr) {
            $cases[] = [
                'category_code' => 'DISPUTE',
                'category_label' => 'Active Dispute',
                'badge' => 'red',
                'campaign_id' => (int)$dr['campaign_id'],
                'dispute_id' => (int)$dr['dispute_id'],
                'campaign_title' => (string)$dr['campaign_title'],
                'brand_name' => (string)($dr['brand_name'] ?? 'Brand'),
                'creator_name' => (string)($dr['creator_name'] ?? 'Creator'),
                'amount' => (float)$dr['budget'],
                'reason' => (string)($dr['reason'] ?: 'Dispute filed for mediation'),
                'has_held' => !empty($dr['has_held']),
            ];
        }

        return $cases;
    }

    /**
     * Unified detailed verification snapshots list (all 8 required metadata fields per snapshot).
     */
    public static function getDetailedVerificationSnapshots(?int $campaignId = null, ?int $brandId = null, ?int $creatorId = null, string $baseUrl = ''): array {
        if (!Database::isConnected()) {
            return [];
        }
        $prefix = rtrim($baseUrl !== '' ? $baseUrl : (defined('BASE_URL') ? BASE_URL : ''), '/');
        $sql = "SELECT vl.*, d.content_url, d.creator_id AS deliv_creator_id, d.platform AS deliv_platform,
                       c.title AS campaign_title, c.brand_id, c.platform AS camp_platform, c.retention_days,
                       cr.name AS creator_name, cr.handle AS creator_handle
                FROM verification_logs vl
                INNER JOIN deliverables d ON vl.deliverable_id = d.id
                INNER JOIN campaigns c ON vl.campaign_id = c.id
                LEFT JOIN users cr ON d.creator_id = cr.id
                WHERE 1=1";
        $params = [];
        if ($campaignId !== null) {
            $sql .= " AND vl.campaign_id = ?";
            $params[] = $campaignId;
        }
        if ($brandId !== null) {
            $sql .= " AND c.brand_id = ?";
            $params[] = $brandId;
        }
        if ($creatorId !== null) {
            $sql .= " AND d.creator_id = ?";
            $params[] = $creatorId;
        }
        $sql .= " ORDER BY (vl.executed_at IS NULL) ASC, COALESCE(vl.executed_at, vl.scheduled_at) DESC, vl.id DESC";
        $logs = Database::query($sql, $params);

        $rows = [];
        foreach ($logs as $vl) {
            $chk = (int)($vl['check_number'] ?? 1);
            $stage = $chk === 1 ? 'Hour 1 (Initial)' : ($chk === 2 ? 'Hour 12' : ($chk === 3 ? 'Hour 24' : ($chk === 99 ? 'Manual Evidence' : 'Retention Check #' . $chk)));
            $httpCode = $vl['http_status_code'] !== null ? (int)$vl['http_status_code'] : null;
            $avail = self::mapRetentionStatusLabel($vl['status'] ?? 'PENDING', $httpCode, $vl['response_summary'] ?? '');
            $files = self::extractEvidenceFiles($vl['raw_headers'] ?? null);
            $fname = !empty($files) ? $files[count($files) - 1] : null;
            $streamUrl = null;
            if ($fname) {
                $streamUrl = $prefix . ($brandId !== null
                    ? '/brand.php?tab=deliverables&snapshot_file=' . urlencode($fname)
                    : '/admin.php?tab=verification&evidence_file=' . urlencode($fname));
            }
            $rows[] = [
                'record_id' => (int)$vl['id'],
                'campaign_id' => (int)$vl['campaign_id'],
                'campaign_title' => (string)($vl['campaign_title'] ?? ''),
                'creator_id' => (int)($vl['deliv_creator_id'] ?? 0),
                'creator_name' => (string)($vl['creator_name'] ?? 'Creator'),
                'post_url' => (string)($vl['content_url'] ?? ''),
                'platform' => (string)($vl['deliv_platform'] ?? $vl['camp_platform'] ?? 'social'),
                'checkpoint' => $stage,
                'check_number' => $chk,
                'verified_at' => $vl['executed_at'] ?: $vl['scheduled_at'],
                'verified_at_formatted' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime((string)$vl['executed_at'])) : 'Scheduled (' . date('M d H:i', strtotime((string)$vl['scheduled_at'])) . ')',
                'availability_status' => $avail['label'],
                'availability_key' => $avail['key'],
                'badge_class' => $avail['badge_class'],
                'screenshot_filename' => $fname,
                'screenshot_path' => $fname ? ('uploads/evidence/' . $fname) : null,
                'screenshot_url' => $streamUrl,
                'verification_result' => strtoupper((string)($vl['status'] ?? 'PENDING')) . ($httpCode ? " (HTTP {$httpCode})" : '') . (!empty($vl['response_summary']) ? ' — ' . $vl['response_summary'] : ''),
            ];
        }
        return $rows;
    }

    /**
     * Secure manual verification screenshot upload for Creators (on their deliverables), Brands, or Admins.
     * Validates MIME image header and persists under uploads/evidence/ linked to verification_logs.
     */
    public static function saveDeliverableScreenshotEvidence(int $deliverableId, array $file, int $actorId, string $role): array {
        if (!Database::isConnected() || $deliverableId <= 0) {
            return ['success' => false, 'error' => 'Database connection and deliverable required.'];
        }
        $deliv = Database::fetch(
            "SELECT d.*, c.brand_id, c.selected_creator_id, c.title AS campaign_title
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             WHERE d.id = ? LIMIT 1",
            [$deliverableId]
        );
        if (!$deliv) {
            return ['success' => false, 'error' => 'Deliverable record not found.'];
        }
        $roleLow = strtolower(trim($role));
        $allowed = ($roleLow === 'admin')
            || ($roleLow === 'brand' && (int)$deliv['brand_id'] === $actorId)
            || ($roleLow === 'creator' && (int)$deliv['creator_id'] === $actorId);
        if (!$allowed) {
            return ['success' => false, 'error' => 'Unauthorized to upload evidence for this deliverable.'];
        }

        $res = self::saveUploadedEvidenceFile((int)$deliv['campaign_id'], 99, $file, $actorId);
        if (!empty($res['success'])) {
            ContentVerificationService::recordManualFallbackSnapshot(
                (int)$deliv['campaign_id'],
                $deliverableId,
                (int)$deliv['creator_id'],
                (string)$res['filename'],
                $actorId,
                $roleLow
            );
            self::addAuditLog('verification', (int)$deliv['campaign_id'], 'MANUAL_EVIDENCE_UPLOADED', "Role {$roleLow} #{$actorId} uploaded screenshot {$res['filename']} for deliverable #{$deliverableId}", $actorId);
        }
        return $res;
    }

    /**
     * Admin Console comprehensive monitoring payload: payment milestones, escrow balances,
     * detailed snapshots, failed verification attempts, and retention violations.
     */
    public static function getAdminMilestoneAndRetentionMonitoring(): array {
        $out = [
            'milestones' => [],
            'escrow_balances' => [],
            'snapshots' => [],
            'failed_attempts' => [],
            'retention_violations' => [],
        ];
        if (!Database::isConnected()) {
            return $out;
        }
        try {
            $out['milestones'] = Database::query(
                "SELECT cm.*, c.title AS campaign_title, c.budget AS campaign_budget, c.status AS campaign_status, c.retention_days,
                        b.name AS brand_name, cr.name AS creator_name, et.reference_code AS tx_reference
                 FROM campaign_milestones cm
                 INNER JOIN campaigns c ON cm.campaign_id = c.id
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 LEFT JOIN escrow_transactions et ON cm.escrow_tx_id = et.id
                 ORDER BY cm.id DESC LIMIT 60"
            );

            $campBalances = Database::query(
                "SELECT c.id, c.title, c.budget, c.status, c.retention_days, c.preferred_payment_method,
                        b.name AS brand_name, cr.name AS creator_name,
                        COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS released_amount,
                        COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status IN ('PENDING','ELIGIBLE')), 0) AS pending_amount
                 FROM campaigns c
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 WHERE c.status NOT IN ('CANCELLED','REJECTED','DRAFT')
                 ORDER BY c.id DESC LIMIT 50"
            );
            foreach ($campBalances as &$cb) {
                $cb['remaining_escrow_balance'] = max(0.0, round((float)$cb['budget'] - (float)$cb['released_amount'], 2));
            }
            $out['escrow_balances'] = $campBalances;

            $snaps = self::getDetailedVerificationSnapshots(null, null, null, defined('BASE_URL') ? BASE_URL : '');
            $out['snapshots'] = array_values(array_filter($snaps, fn($s) => !empty($s['screenshot_filename'])));
            $out['failed_attempts'] = array_values(array_filter($snaps, fn($s) => in_array($s['availability_key'], ['removed', 'unavailable'], true)));

            // Retention violations: campaigns with failed deliverable or post removed/unavailable during retention tracking
            $delivRows = Database::query(
                "SELECT d.*, c.title AS campaign_title, c.status AS campaign_status, c.retention_days, c.retention_hours, c.deadline,
                        b.name AS brand_name, cr.name AS creator_name
                 FROM deliverables d
                 INNER JOIN campaigns c ON d.campaign_id = c.id
                 LEFT JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON d.creator_id = cr.id
                 ORDER BY d.id DESC LIMIT 60"
            );
            foreach ($delivRows as $dr) {
                $logs = self::getVerificationLogs((int)$dr['campaign_id']);
                $tracker = self::computeRetentionTracker($dr, $dr, $logs);
                if (!empty($tracker['has_violation']) || $tracker['latest_availability']['key'] === 'unavailable') {
                    $out['retention_violations'][] = [
                        'campaign_id' => (int)$dr['campaign_id'],
                        'campaign_title' => (string)$dr['campaign_title'],
                        'brand_name' => (string)($dr['brand_name'] ?? 'Brand'),
                        'creator_name' => (string)($dr['creator_name'] ?? 'Creator'),
                        'post_url' => (string)$dr['content_url'],
                        'required_days' => (int)$tracker['required_days'],
                        'days_completed' => (int)$tracker['days_completed'],
                        'days_remaining' => (int)$tracker['days_remaining'],
                        'status_label' => $tracker['status_label'],
                        'availability' => $tracker['latest_availability']['label'],
                    ];
                }
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust] getAdminMilestoneAndRetentionMonitoring error: " . $e->getMessage());
        }
        return $out;
    }

    /**
     * Persist per-account Light/Dark UI theme preference in MySQL and active session.
     */
    public static function updateUserTheme(int $userId, string $theme): bool {
        $clean = strtolower(trim($theme)) === 'dark' ? 'dark' : 'light';
        if ($userId <= 0 || !Database::isConnected()) {
            return false;
        }
        try {
            Database::execute("UPDATE users SET theme_preference = ? WHERE id = ?", [$clean, $userId]);
            if (isset($_SESSION['ct_user']['id']) && (int)$_SESSION['ct_user']['id'] === $userId) {
                $_SESSION['ct_user']['theme_preference'] = $clean;
            }
            return true;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] updateUserTheme error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Real Brand financial overview totals (Funded, Released, Remaining Escrow, Commission, GST, Pending, Monthly chart).
     */
    public static function getBrandFinanceOverview(int $brandId): array {
        $out = [
            'total_funded' => 0.0,
            'total_released' => 0.0,
            'remaining_escrow' => 0.0,
            'platform_commission' => 0.0,
            'total_refunded' => 0.0,
            'gst_amount' => 0.0,
            'pending_count' => 0,
            'pending_amount' => 0.0,
            'monthly_activity' => [],
        ];
        if ($brandId <= 0 || !Database::isConnected()) {
            return $out;
        }
        try {
            $escAgg = Database::fetch(
                "SELECT
                    COALESCE(SUM(CASE WHEN transaction_type = 'DEPOSIT_SIMULATED' THEN amount ELSE 0 END), 0) AS total_funded,
                    COALESCE(SUM(CASE WHEN transaction_type = 'RELEASE_SIMULATED' AND status = 'RELEASED' THEN amount ELSE 0 END), 0) AS total_released,
                    COALESCE(SUM(CASE WHEN transaction_type = 'REFUND_SIMULATED' AND status = 'REFUNDED' THEN amount ELSE 0 END), 0) AS total_refunded,
                    COALESCE(SUM(CASE WHEN status = 'HELD' THEN amount ELSE 0 END), 0) AS remaining_held_tx
                 FROM escrow_transactions WHERE brand_id = ?",
                [$brandId]
            );
            $out['total_funded'] = round((float)($escAgg['total_funded'] ?? 0), 2);
            $out['total_released'] = round((float)($escAgg['total_released'] ?? 0), 2);
            $out['total_refunded'] = round((float)($escAgg['total_refunded'] ?? 0), 2);

            $heldCamps = Database::query(
                "SELECT c.budget,
                        COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0) AS ms_released
                 FROM campaigns c
                 WHERE c.brand_id = ?
                   AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')",
                [$brandId]
            );
            $remSum = 0.0;
            foreach ($heldCamps as $hc) {
                $remSum += max(0.0, round((float)$hc['budget'] - (float)$hc['ms_released'], 2));
            }
            $out['remaining_escrow'] = round($remSum, 2);

            $revAgg = Database::fetch(
                "SELECT
                    COALESCE(SUM(CASE WHEN entry_type = 'PLATFORM_COMMISSION' THEN amount WHEN entry_type = 'COMMISSION_REVERSED' THEN -amount ELSE 0 END), 0) AS net_fee,
                    COALESCE(SUM(CASE WHEN entry_type = 'GST_COLLECTED' THEN amount WHEN entry_type = 'GST_REVERSED' THEN -amount ELSE 0 END), 0) AS net_gst
                 FROM platform_revenue_ledger WHERE brand_id = ?",
                [$brandId]
            );
            $out['platform_commission'] = round(max(0.0, (float)($revAgg['net_fee'] ?? 0)), 2);
            $out['gst_amount'] = round(max(0.0, (float)($revAgg['net_gst'] ?? 0)), 2);

            $pendRow = Database::fetch(
                "SELECT COUNT(*) AS c, COALESCE(SUM(budget), 0) AS amt
                 FROM campaigns
                 WHERE brand_id = ? AND status = 'AWAITING_PAYMENT'",
                [$brandId]
            );
            $out['pending_count'] = (int)($pendRow['c'] ?? 0);
            $out['pending_amount'] = round((float)($pendRow['amt'] ?? 0), 2);

            $monthRows = Database::query(
                "SELECT
                    DATE_FORMAT(created_at, '%Y-%m') AS ym,
                    DATE_FORMAT(created_at, '%b %Y') AS month_label,
                    COALESCE(SUM(CASE WHEN transaction_type = 'DEPOSIT_SIMULATED' THEN amount ELSE 0 END), 0) AS funded,
                    COALESCE(SUM(CASE WHEN transaction_type = 'RELEASE_SIMULATED' AND status = 'RELEASED' THEN amount ELSE 0 END), 0) AS released,
                    COALESCE(SUM(CASE WHEN transaction_type = 'REFUND_SIMULATED' AND status = 'REFUNDED' THEN amount ELSE 0 END), 0) AS refunded
                 FROM escrow_transactions
                 WHERE brand_id = ?
                   AND transaction_type IN ('DEPOSIT_SIMULATED', 'RELEASE_SIMULATED', 'REFUND_SIMULATED')
                 GROUP BY ym, month_label
                 ORDER BY ym ASC
                 LIMIT 12",
                [$brandId]
            );
            $out['monthly_activity'] = $monthRows;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getBrandFinanceOverview error: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * SINGLE SOURCE OF TRUTH: Centralized Simulated Escrow, Creator Payouts & Platform Commission Ledger.
     * Ensures Overview, Transactions (Escrow, Payouts, Earnings), and Reports always match to the exact paisa.
     * - Calculates commission strictly ONCE per eligible released payout transaction (never on held escrow, never doubled).
     * - Deducts refund reversals cleanly without creating duplicate entries.
     */
    public static function getCentralizedFinanceLedger(?string $dateFrom = null, ?string $dateTo = null): array {
        $defaultCommPct = self::getDefaultPlatformCommissionPct();
        $out = [
            'commission_pct' => $defaultCommPct,
            'escrow_held' => 0.0,
            'creator_payouts' => 0.0,
            'released_count' => 0,
            'gross_commission_earned' => 0.0,
            'reversed_commission' => 0.0,
            'platform_earnings' => 0.0,
            'total_gst_collected' => 0.0,
            'gst_reversed' => 0.0,
            'total_gst_payable' => 0.0,
            'total_refunded' => 0.0,
            'refunds_count' => 0,
            'pending_refunds_count' => 0,
            'pending_refunds_amount' => 0.0,
            'pending_funding_count' => 0,
            'pending_funding_amount' => 0.0,
            'total_collaborations_funded' => 0,
            'total_successful_transactions' => 0,
            'campaign_commissions' => [],
            'creator_history' => [],
            'monthly_earnings' => [],
            'transaction_history' => [],
            'ledger_entries' => [],
            'invoices' => [],
        ];
        if (!Database::isConnected()) {
            return $out;
        }

        $df = (!empty($dateFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) ? ($dateFrom . ' 00:00:00') : null;
        $dt = (!empty($dateTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) ? ($dateTo . ' 23:59:59') : null;

        try {
            // 1. Current Held Escrow Balance (exact unreleased funds locked on active contracts)
            $escHoldSql = "SELECT COALESCE(SUM(GREATEST(0, c.budget - COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0))), 0) AS rem_held
                           FROM campaigns c
                           WHERE c.status IN ('FUNDS_HELD','VERIFYING','READY_FOR_RELEASE','REVIEW_REQUIRED')
                             AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD'"
                . ($df ? " AND et.created_at >= ?" : '')
                . ($dt ? " AND et.created_at <= ?" : '') . ")";
            $escHoldParams = [];
            if ($df) $escHoldParams[] = $df;
            if ($dt) $escHoldParams[] = $dt;
            $escHoldRow = Database::fetch($escHoldSql, $escHoldParams);
            $out['escrow_held'] = round((float)($escHoldRow['rem_held'] ?? 0), 2);

            // Pending funding & pending refund requests
            $pendFundsRow = Database::fetch(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(budget), 0) AS pend_sum
                 FROM campaigns WHERE status IN ('AWAITING_PAYMENT', 'APPROVED', 'OFFERED', 'ACCEPTED')"
            );
            $out['pending_funding_count'] = (int)($pendFundsRow['cnt'] ?? 0);
            $out['pending_funding_amount'] = round((float)($pendFundsRow['pend_sum'] ?? 0), 2);

            $pendRefRow = Database::fetch(
                "SELECT COUNT(*) AS cnt,
                        COALESCE(SUM(GREATEST(0, c.budget - COALESCE((SELECT SUM(cm.amount) FROM campaign_milestones cm WHERE cm.campaign_id = c.id AND cm.status = 'RELEASED'), 0))), 0) AS amt
                 FROM campaigns c
                 WHERE (c.refund_requested = 1 OR c.status IN ('REVIEW_REQUIRED', 'CHANGES_REQUESTED'))
                   AND c.status NOT IN ('SETTLED', 'CANCELLED')
                   AND EXISTS (SELECT 1 FROM escrow_transactions et WHERE et.campaign_id = c.id AND et.status = 'HELD')"
            );
            $out['pending_refunds_count'] = (int)($pendRefRow['cnt'] ?? 0);
            $out['pending_refunds_amount'] = round((float)($pendRefRow['amt'] ?? 0), 2);

            $fundedRow = Database::fetch(
                "SELECT COUNT(DISTINCT campaign_id) AS c FROM escrow_transactions WHERE transaction_type = 'DEPOSIT_SIMULATED'"
            );
            $out['total_collaborations_funded'] = (int)($fundedRow['c'] ?? 0);

            $txOkRow = Database::fetch("SELECT COUNT(*) AS c FROM escrow_payment_orders WHERE status = 'SUCCESS'");
            $out['total_successful_transactions'] = (int)($txOkRow['c'] ?? 0);

            // 2. Load platform_revenue_ledger commission & GST rows indexed cleanly to prevent double counting
            $prlRows = Database::query(
                "SELECT prl.*, c.title AS campaign_title, c.budget AS camp_budget, c.status AS campaign_status, b.name AS brand_name, cr.name AS creator_name
                 FROM platform_revenue_ledger prl
                 LEFT JOIN campaigns c ON prl.campaign_id = c.id
                 LEFT JOIN users b ON prl.brand_id = b.id
                 LEFT JOIN users cr ON COALESCE(prl.creator_id, c.selected_creator_id) = cr.id
                 WHERE prl.entry_type IN ('PLATFORM_COMMISSION', 'COMMISSION_REVERSED', 'GST_COLLECTED', 'GST_REVERSED')
                 ORDER BY prl.id ASC"
            );
            $commByTxId = [];
            $commByMsId = [];
            $commFullByCamp = [];
            $upfrontCommRows = [];
            $revByCamp = [];
            $consumedPrlIds = [];
            $gstCollectedSum = 0.0;
            $gstReversedSum = 0.0;
            foreach ($prlRows as $pr) {
                $cid = (int)$pr['campaign_id'];
                $etype = (string)$pr['entry_type'];
                $inWindow = (!$df || (string)($pr['created_at'] ?? '') >= $df) && (!$dt || (string)($pr['created_at'] ?? '') <= $dt);
                if ($etype === 'GST_COLLECTED') {
                    if ($inWindow) $gstCollectedSum += (float)$pr['amount'];
                    continue;
                }
                if ($etype === 'GST_REVERSED') {
                    if ($inWindow) $gstReversedSum += (float)$pr['amount'];
                    continue;
                }
                if ($etype === 'COMMISSION_REVERSED') {
                    if ($inWindow) {
                        $revByCamp[$cid] = ($revByCamp[$cid] ?? 0.0) + (float)$pr['amount'];
                    }
                    continue;
                }
                if (!empty($pr['payment_order_id']) && str_starts_with((string)($pr['reference_code'] ?? ''), 'FEE-ORD-')) {
                    if ($inWindow) $upfrontCommRows[] = $pr;
                    continue;
                }
                if (!empty($pr['escrow_tx_id'])) {
                    $commByTxId[(int)$pr['escrow_tx_id']] = $pr;
                }
                if (!empty($pr['milestone_id'])) {
                    $commByMsId[(int)$pr['milestone_id']] = $pr;
                }
                if (str_starts_with((string)($pr['reference_code'] ?? ''), 'COMM-FULL-C')) {
                    $commFullByCamp[$cid] = $pr;
                }
            }
            $out['total_gst_collected'] = round($gstCollectedSum, 2);
            $out['gst_reversed'] = round($gstReversedSum, 2);
            $out['total_gst_payable'] = round(max(0.0, $gstCollectedSum - $gstReversedSum), 2);

            // 3. Single pass over all escrow_transactions (with optional date filter)
            $txSql = "SELECT et.*,
                             c.title AS campaign_title, c.budget AS camp_budget, c.commission_pct AS camp_comm_pct, c.status AS campaign_status,
                             c.brand_id AS camp_brand_id, c.selected_creator_id AS camp_creator_id,
                             b.name AS brand_name,
                             COALESCE(et.creator_id, c.selected_creator_id, 0) AS resolved_creator_id,
                             COALESCE(cr.name, cr2.name, '') AS resolved_creator_name,
                             COALESCE(cr.handle, cr2.handle, '') AS resolved_creator_handle,
                             COALESCE(cr.avatar_url, cr2.avatar_url, '') AS resolved_creator_avatar,
                             COALESCE(cr.platform, cr2.platform, 'multi') AS resolved_creator_platform
                      FROM escrow_transactions et
                      LEFT JOIN campaigns c ON et.campaign_id = c.id
                      LEFT JOIN users b ON COALESCE(et.brand_id, c.brand_id) = b.id
                      LEFT JOIN users cr ON et.creator_id = cr.id
                      LEFT JOIN users cr2 ON c.selected_creator_id = cr2.id
                      WHERE 1=1";
            $txParams = [];
            if ($df) { $txSql .= " AND et.created_at >= ?"; $txParams[] = $df; }
            if ($dt) { $txSql .= " AND et.created_at <= ?"; $txParams[] = $dt; }
            $txSql .= " ORDER BY et.id DESC";
            $allTxs = Database::query($txSql, $txParams);

            $campMap = [];
            $creatorMap = [];
            $monthMap = [];
            $enrichedHistory = [];

            // Preload creators active without payouts yet so creator_history stays complete
            if (!$df && !$dt) {
                $activeCreators = Database::query(
                    "SELECT u.id AS creator_id, u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar, u.platform,
                            COUNT(DISTINCT c.id) AS campaigns_count,
                            COALESCE((SELECT SUM(ROUND(cm.amount * (1 - COALESCE(c2.commission_pct, ?) / 100), 2))
                                      FROM campaign_milestones cm
                                      INNER JOIN campaigns c2 ON cm.campaign_id = c2.id
                                      WHERE c2.selected_creator_id = u.id
                                        AND cm.status IN ('PENDING', 'ELIGIBLE')
                                        AND c2.status NOT IN ('CANCELLED', 'REJECTED', 'SETTLED')), 0) AS pending_payouts
                     FROM users u
                     LEFT JOIN campaigns c ON c.selected_creator_id = u.id AND c.status NOT IN ('CANCELLED', 'REJECTED')
                     WHERE u.role = 'creator'
                       AND EXISTS (SELECT 1 FROM campaigns cx WHERE cx.selected_creator_id = u.id AND cx.status NOT IN ('CANCELLED', 'REJECTED'))
                     GROUP BY u.id",
                    [$defaultCommPct]
                );
                foreach ($activeCreators as $ac) {
                    $crid = (int)$ac['creator_id'];
                    $creatorMap[$crid] = [
                        'creator_id' => $crid,
                        'creator_name' => (string)$ac['creator_name'],
                        'creator_handle' => (string)($ac['creator_handle'] ?? ''),
                        'creator_avatar' => (string)($ac['creator_avatar'] ?? ''),
                        'platform' => (string)($ac['platform'] ?? 'multi'),
                        'campaigns_count' => (int)$ac['campaigns_count'],
                        'payouts_released' => 0.0,
                        'payout_tx_count' => 0,
                        'last_payout_at' => null,
                        'pending_payouts' => round((float)$ac['pending_payouts'], 2),
                    ];
                }
            }

            foreach ($allTxs as $tx) {
                $txId = (int)$tx['id'];
                $cid = (int)$tx['campaign_id'];
                $txType = strtoupper((string)($tx['transaction_type'] ?? ''));
                $txSt = strtoupper((string)($tx['status'] ?? ''));
                $amt = round((float)($tx['amount'] ?? 0), 2);
                $txGross = isset($tx['gross_amount']) && $tx['gross_amount'] !== null && (float)$tx['gross_amount'] > 0
                    ? round((float)$tx['gross_amount'], 2)
                    : $amt;
                $txComm = 0.0;
                $txPayout = 0.0;

                if ($txType === 'REFUND_SIMULATED' && $txSt === 'REFUNDED') {
                    $out['refunds_count']++;
                    $out['total_refunded'] = round($out['total_refunded'] + $amt, 2);
                } elseif ($txType === 'RELEASE_SIMULATED' && $txSt === 'RELEASED' && $amt > 0) {
                    $out['released_count']++;
                    $out['creator_payouts'] = round($out['creator_payouts'] + $amt, 2);
                    $txPayout = $amt;

                    // Compute platform commission ONCE per eligible successful payout transaction
                    $matchedPrl = null;
                    if (isset($commByTxId[$txId]) && !isset($consumedPrlIds[(int)$commByTxId[$txId]['id']])) {
                        $matchedPrl = $commByTxId[$txId];
                    } elseif (!empty($tx['milestone_id']) && isset($commByMsId[(int)$tx['milestone_id']]) && !isset($consumedPrlIds[(int)$commByMsId[(int)$tx['milestone_id']]['id']])) {
                        $matchedPrl = $commByMsId[(int)$tx['milestone_id']];
                    } elseif (isset($commFullByCamp[$cid]) && !isset($consumedPrlIds[(int)$commFullByCamp[$cid]['id']])) {
                        $matchedPrl = $commFullByCamp[$cid];
                    }

                    if ($matchedPrl) {
                        $consumedPrlIds[(int)$matchedPrl['id']] = true;
                        $txComm = round((float)$matchedPrl['amount'], 2);
                        $txRate = round((float)$matchedPrl['rate_pct'], 2);
                        if (!(isset($tx['gross_amount']) && (float)$tx['gross_amount'] > 0)) {
                            $txGross = round($txPayout + $txComm, 2);
                        }
                    } elseif (isset($tx['commission_amount']) && (float)$tx['commission_amount'] > 0) {
                        $txComm = round((float)$tx['commission_amount'], 2);
                        $txRate = round((float)($tx['commission_pct'] ?? $defaultCommPct), 2);
                        if (!(isset($tx['gross_amount']) && (float)$tx['gross_amount'] > 0)) {
                            $txGross = round($txPayout + $txComm, 2);
                        }
                    } else {
                        // Legacy/seed RELEASE_SIMULATED transaction without stored commission row
                        $txRate = (isset($tx['commission_pct']) && (float)$tx['commission_pct'] > 0)
                            ? round((float)$tx['commission_pct'], 2)
                            : ((isset($tx['camp_comm_pct']) && (float)$tx['camp_comm_pct'] > 0)
                                ? round((float)$tx['camp_comm_pct'], 2)
                                : $defaultCommPct);
                        $txComm = round($txPayout * ($txRate / 100.0), 2);
                        $txGross = $txPayout;
                    }

                    $out['gross_commission_earned'] = round($out['gross_commission_earned'] + $txComm, 2);

                    if (!isset($campMap[$cid])) {
                        $campMap[$cid] = [
                            'campaign_id' => $cid,
                            'campaign_title' => (string)($tx['campaign_title'] ?: ('Campaign #' . $cid)),
                            'gross_budget' => round((float)($tx['camp_budget'] ?? $txGross), 2),
                            'commission_pct' => $txRate,
                            'campaign_status' => (string)($tx['campaign_status'] ?? 'SETTLED'),
                            'brand_name' => (string)($tx['brand_name'] ?: 'Brand'),
                            'creator_name' => (string)($tx['resolved_creator_name'] ?: 'Assigned Creator'),
                            'commission_earned' => 0.0,
                            'creator_payout' => 0.0,
                        ];
                    }
                    $campMap[$cid]['commission_earned'] = round($campMap[$cid]['commission_earned'] + $txComm, 2);
                    $campMap[$cid]['creator_payout'] = round($campMap[$cid]['creator_payout'] + $txPayout, 2);

                    // Aggregate creator payouts (include unattributed legacy payout safely so totals match 100%)
                    $crid = (int)($tx['resolved_creator_id'] ?? 0);
                    if (!isset($creatorMap[$crid])) {
                        $creatorMap[$crid] = [
                            'creator_id' => $crid,
                            'creator_name' => $crid > 0 ? (string)($tx['resolved_creator_name'] ?: ('Creator #' . $crid)) : 'Legacy / Unassigned Settlement',
                            'creator_handle' => (string)($tx['resolved_creator_handle'] ?? ''),
                            'creator_avatar' => (string)($tx['resolved_creator_avatar'] ?? ''),
                            'platform' => (string)($tx['resolved_creator_platform'] ?? 'multi'),
                            'campaigns_count' => 1,
                            'payouts_released' => 0.0,
                            'payout_tx_count' => 0,
                            'last_payout_at' => null,
                            'pending_payouts' => 0.0,
                        ];
                    }
                    $creatorMap[$crid]['payouts_released'] = round($creatorMap[$crid]['payouts_released'] + $txPayout, 2);
                    $creatorMap[$crid]['payout_tx_count']++;
                    if (empty($creatorMap[$crid]['last_payout_at']) || $tx['created_at'] > $creatorMap[$crid]['last_payout_at']) {
                        $creatorMap[$crid]['last_payout_at'] = $tx['created_at'];
                    }

                    // Aggregate monthly commission profit cleanly from the same release pass
                    $ym = !empty($tx['created_at']) ? date('Y-m', strtotime((string)$tx['created_at'])) : date('Y-m');
                    $mLabel = !empty($tx['created_at']) ? date('M Y', strtotime((string)$tx['created_at'])) : date('M Y');
                    if (!isset($monthMap[$ym])) {
                        $monthMap[$ym] = [
                            'ym' => $ym,
                            'month_label' => $mLabel,
                            'funded_count' => 0,
                            'gross_commission' => 0.0,
                            'reversed_commission' => 0.0,
                            'net_commission' => 0.0,
                            'creator_payout' => 0.0,
                        ];
                    }
                    $monthMap[$ym]['gross_commission'] = round($monthMap[$ym]['gross_commission'] + $txComm, 2);
                    $monthMap[$ym]['creator_payout'] = round($monthMap[$ym]['creator_payout'] + $txPayout, 2);
                }

                $enrichedHistory[] = [
                    'id' => $txId,
                    'campaign_id' => $cid,
                    'campaign_title' => (string)($tx['campaign_title'] ?: ('Campaign #' . $cid)),
                    'brand_name' => (string)($tx['brand_name'] ?: 'Brand'),
                    'creator_name' => (string)($tx['resolved_creator_name'] ?: ($txType === 'DEPOSIT_SIMULATED' ? 'Escrow Reserve' : 'Creator')),
                    'transaction_type' => $txType,
                    'status' => $txSt,
                    'reference_code' => (string)($tx['reference_code'] ?? ''),
                    'payment_mode' => (string)($tx['payment_mode'] ?? 'DEMO_SIMULATED'),
                    'gross_amount' => $txGross,
                    'commission_amount' => $txComm,
                    'commission_pct' => (float)($tx['commission_pct'] ?? $tx['camp_comm_pct'] ?? $defaultCommPct),
                    'creator_payout' => $txPayout > 0 ? $txPayout : $amt,
                    'amount' => $amt,
                    'notes' => (string)($tx['notes'] ?? ''),
                    'created_at' => (string)$tx['created_at'],
                ];
            }

            // Include Brand-paid upfront platform service fees (FEE-ORD-*) cleanly without double counting
            foreach ($upfrontCommRows as $upr) {
                $uidPrl = (int)$upr['id'];
                if (isset($consumedPrlIds[$uidPrl])) continue;
                $consumedPrlIds[$uidPrl] = true;
                $cidU = (int)$upr['campaign_id'];
                $feeU = round((float)$upr['amount'], 2);
                $rateU = round((float)($upr['rate_pct'] ?? $defaultCommPct), 2);
                $out['gross_commission_earned'] = round($out['gross_commission_earned'] + $feeU, 2);
                if (!isset($campMap[$cidU])) {
                    $campMap[$cidU] = [
                        'campaign_id' => $cidU,
                        'campaign_title' => (string)($upr['campaign_title'] ?: ('Campaign #' . $cidU)),
                        'gross_budget' => round((float)($upr['camp_budget'] ?? $upr['base_amount'] ?? 0), 2),
                        'commission_pct' => $rateU,
                        'campaign_status' => (string)($upr['campaign_status'] ?? 'FUNDS_HELD'),
                        'brand_name' => (string)($upr['brand_name'] ?: 'Brand'),
                        'creator_name' => (string)($upr['creator_name'] ?: 'Assigned Creator'),
                        'commission_earned' => 0.0,
                        'creator_payout' => 0.0,
                    ];
                }
                $campMap[$cidU]['commission_earned'] = round($campMap[$cidU]['commission_earned'] + $feeU, 2);
                $ymU = !empty($upr['created_at']) ? date('Y-m', strtotime((string)$upr['created_at'])) : date('Y-m');
                $mLabelU = !empty($upr['created_at']) ? date('M Y', strtotime((string)$upr['created_at'])) : date('M Y');
                if (!isset($monthMap[$ymU])) {
                    $monthMap[$ymU] = [
                        'ym' => $ymU,
                        'month_label' => $mLabelU,
                        'funded_count' => 0,
                        'gross_commission' => 0.0,
                        'reversed_commission' => 0.0,
                        'net_commission' => 0.0,
                        'creator_payout' => 0.0,
                    ];
                }
                $monthMap[$ymU]['gross_commission'] = round($monthMap[$ymU]['gross_commission'] + $feeU, 2);
            }

            // Apply refund commission reversals cleanly per campaign without duplicate deduction
            foreach ($revByCamp as $rcid => $rAmt) {
                $rClean = round((float)$rAmt, 2);
                if (isset($campMap[$rcid])) {
                    $appliedRev = min($rClean, (float)$campMap[$rcid]['commission_earned']);
                    $campMap[$rcid]['commission_earned'] = round(max(0.0, $campMap[$rcid]['commission_earned'] - $appliedRev), 2);
                    $out['reversed_commission'] = round($out['reversed_commission'] + $appliedRev, 2);
                } else {
                    $out['reversed_commission'] = round($out['reversed_commission'] + $rClean, 2);
                }
            }
            $out['platform_earnings'] = round(max(0.0, $out['gross_commission_earned'] - $out['reversed_commission']), 2);

            ksort($monthMap);
            $revCountMap = [];
            foreach ($prlRows as $pr) {
                if ($pr['entry_type'] === 'COMMISSION_REVERSED') {
                    $ym = !empty($pr['created_at']) ? date('Y-m', strtotime((string)$pr['created_at'])) : date('Y-m');
                    $revCountMap[$ym] = ($revCountMap[$ym] ?? 0.0) + (float)$pr['amount'];
                }
            }
            foreach ($monthMap as $ym => &$mm) {
                $revM = min((float)$mm['gross_commission'], round((float)($revCountMap[$ym] ?? 0), 2));
                $mm['reversed_commission'] = $revM;
                $mm['net_commission'] = round(max(0.0, $mm['gross_commission'] - $revM), 2);
            }
            unset($mm);

            $campCommList = array_values($campMap);
            usort($campCommList, fn($a, $b) => $b['campaign_id'] <=> $a['campaign_id']);
            $creatorList = array_values($creatorMap);
            usort($creatorList, fn($a, $b) => ($b['payouts_released'] <=> $a['payouts_released']) ?: ($b['pending_payouts'] <=> $a['pending_payouts']));

            $out['campaign_commissions'] = $campCommList;
            $out['creator_history'] = $creatorList;
            $out['monthly_earnings'] = array_values($monthMap);
            $out['transaction_history'] = $enrichedHistory;
            $out['ledger_entries'] = array_values(array_reverse($prlRows));
            $out['invoices'] = Database::query(
                "SELECT pi.*, c.title AS campaign_title, b.name AS brand_name, cr.name AS creator_name
                 FROM payment_invoices pi
                 INNER JOIN campaigns c ON pi.campaign_id = c.id
                 INNER JOIN users b ON pi.brand_id = b.id
                 LEFT JOIN users cr ON pi.creator_id = cr.id
                 ORDER BY pi.issued_at DESC, pi.id DESC
                 LIMIT 40"
            );
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getCentralizedFinanceLedger error: ' . $e->getMessage());
        }

        return $out;
    }

    /**
     * Strict 3-section Admin Finance Dataset backed by getCentralizedFinanceLedger() (Single Source of Truth):
     * 1) Escrow (held campaign balances, pending, partially released — NEVER counted as earnings)
     * 2) Payouts (total creator payments released, creator-wise history, pending milestones — NEVER double-counted)
     * 3) Earnings (total platform commission earned on eligible payouts, commission per campaign, rate %)
     */
    public static function getAdminFinanceSectionData(): array {
        require_once __DIR__ . '/PaymentGatewayService.php';
        $central = self::getCentralizedFinanceLedger();
        $revStats = PaymentGatewayService::getAdminPlatformRevenueStats();
        $queue = self::getEscrowFundingQueueData();
        $commPct = (float)$central['commission_pct'];

        $escrowCampaigns = [];
        $partialReleasedSum = 0.0;
        $pendingFundingSum = 0.0;
        foreach ($queue as $qRow) {
            if ($qRow['funding_status'] === 'Partially Released') {
                $partialReleasedSum += (float)$qRow['released_gross'];
            }
            if ($qRow['funding_status'] === 'Awaiting Funding') {
                $pendingFundingSum += (float)$qRow['budget'];
            }
            if (in_array($qRow['funding_status'], ['Funds Held', 'Partially Released', 'Refund Pending', 'Awaiting Funding'], true)) {
                $escrowCampaigns[] = $qRow;
            }
        }

        $pendingPayoutTotal = 0.0;
        $milestonePayouts = [];
        if (Database::isConnected()) {
            try {
                $milestonePayouts = Database::query(
                    "SELECT cm.id AS milestone_id, cm.campaign_id, cm.milestone_order, cm.title AS stage_title, cm.condition_label,
                            cm.percentage, cm.amount AS gross_amount, cm.status AS milestone_status, cm.expected_release_date, cm.released_at,
                            c.title AS campaign_title, COALESCE(c.commission_pct, ?) AS commission_pct, c.status AS campaign_status,
                            cr.name AS creator_name, et.reference_code AS tx_reference
                     FROM campaign_milestones cm
                     INNER JOIN campaigns c ON cm.campaign_id = c.id
                     LEFT JOIN users cr ON c.selected_creator_id = cr.id
                     LEFT JOIN escrow_transactions et ON cm.escrow_tx_id = et.id
                     ORDER BY FIELD(cm.status, 'ELIGIBLE', 'PENDING', 'RELEASED', 'CANCELLED'), cm.id DESC
                     LIMIT 30",
                    [$commPct]
                );
                foreach ($milestonePayouts as &$mp) {
                    $g = round((float)$mp['gross_amount'], 2);
                    $cp = round((float)$mp['commission_pct'], 2);
                    $fee = round($g * ($cp / 100.0), 2);
                    $net = round(max(0.0, $g - $fee), 2);
                    $mp['commission_amount'] = $fee;
                    $mp['net_payout'] = $net;
                    if (in_array(strtoupper((string)$mp['milestone_status']), ['PENDING', 'ELIGIBLE'], true) && !in_array(strtoupper((string)$mp['campaign_status']), ['CANCELLED', 'REJECTED'], true)) {
                        $pendingPayoutTotal += $net;
                    }
                }
            } catch (Throwable $e) {
                error_log('[CreatorTrust] getAdminFinanceSectionData error: ' . $e->getMessage());
            }
        }

        return [
            'escrow' => [
                'total_held' => (float)$central['escrow_held'],
                'pending_funding' => round($pendingFundingSum, 2),
                'partially_released_total' => round($partialReleasedSum, 2),
                'pending_refunds_count' => (int)$central['pending_refunds_count'],
                'pending_refunds_amount' => (float)$central['pending_refunds_amount'],
                'total_refunds' => (float)$central['total_refunded'],
                'campaign_balances' => $escrowCampaigns,
                'funding_queue' => $queue,
            ],
            'payouts' => [
                'total_released' => (float)$central['creator_payouts'],
                'released_count' => (int)$central['released_count'],
                'pending_payout_total' => round($pendingPayoutTotal, 2),
                'creator_history' => $central['creator_history'],
                'milestone_payouts' => $milestonePayouts,
            ],
            'earnings' => [
                'total_commission_earned' => (float)$central['platform_earnings'],
                'commission_pct' => $commPct,
                'campaign_commissions' => $central['campaign_commissions'],
                'revenue_by_month' => $central['monthly_earnings'],
            ],
            'transaction_history' => $central['transaction_history'],
            'rev_stats' => $revStats,
        ];
    }

    /**
     * Unified real-DB activity feed for Admin monitoring across invitations,
     * applications, escrow payment initiation, successful holds, and failed attempts.
     */
    public static function getAdminActivityMonitor(int $limit = 40): array {
        if (!Database::isConnected()) {
            return [];
        }
        $lim = max(5, min(100, $limit));
        $events = [];
        try {
            $offerRows = Database::query(
                "SELECT co.id, co.campaign_id, co.offer_type, co.offered_amount, co.status,
                        co.created_at, co.responded_at,
                        c.title AS campaign_title, c.budget, c.status AS campaign_status,
                        b.name AS brand_name, cr.name AS creator_name, cr.handle AS creator_handle,
                        (SELECT epo.payment_method FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS payment_method,
                        (SELECT epo.tx_reference FROM escrow_payment_orders epo WHERE epo.campaign_id = c.id ORDER BY epo.id DESC LIMIT 1) AS tx_reference
                 FROM campaign_offers co
                 INNER JOIN campaigns c ON co.campaign_id = c.id
                 INNER JOIN users b ON c.brand_id = b.id
                 INNER JOIN users cr ON co.creator_id = cr.id
                 ORDER BY COALESCE(co.responded_at, co.created_at) DESC, co.id DESC
                 LIMIT {$lim}"
            );
            foreach ($offerRows as $o) {
                $isInv = strtoupper((string)($o['offer_type'] ?? 'INVITATION')) === 'INVITATION';
                $st = strtoupper((string)($o['status'] ?? 'PENDING'));
                if ($isInv) {
                    $desc = $st === 'ACCEPTED'
                        ? 'Creator Accepted Invitation'
                        : (($st === 'REJECTED' || $st === 'DECLINED')
                            ? 'Creator Rejected Invitation'
                            : ($st === 'EXPIRED' ? 'Invitation Cancelled / Expired' : 'Brand Sent Invitation'));
                } else {
                    $desc = $st === 'ACCEPTED'
                        ? 'Brand Approved Application'
                        : (($st === 'REJECTED' || $st === 'DECLINED')
                            ? 'Brand Rejected Application'
                            : 'Creator Submitted Application');
                }
                $ts = !empty($o['responded_at']) ? (string)$o['responded_at'] : (string)($o['created_at'] ?? '');
                $events[] = [
                    'source_type' => 'offer',
                    'event_description' => $desc,
                    'brand_name' => (string)($o['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($o['creator_name'] ?? 'Creator'),
                    'creator_handle' => (string)($o['creator_handle'] ?? ''),
                    'campaign_id' => (int)($o['campaign_id'] ?? 0),
                    'campaign_title' => (string)($o['campaign_title'] ?? 'Campaign'),
                    'amount' => (float)($o['offered_amount'] > 0 ? $o['offered_amount'] : ($o['budget'] ?? 0)),
                    'payment_method' => (string)($o['payment_method'] ?: 'Not Funded Yet'),
                    'tx_reference' => (string)($o['tx_reference'] ?: '—'),
                    'event_time' => $ts,
                    'status' => $st === 'DECLINED' ? 'REJECTED' : $st,
                ];
            }

            $payRows = Database::query(
                "SELECT epo.id, epo.campaign_id, epo.base_amount, epo.amount, epo.payment_method,
                        epo.gateway, epo.tx_reference, epo.status, epo.created_at, epo.verified_at,
                        c.title AS campaign_title, b.name AS brand_name,
                        cr.name AS creator_name, cr.handle AS creator_handle
                 FROM escrow_payment_orders epo
                 INNER JOIN campaigns c ON epo.campaign_id = c.id
                 INNER JOIN users b ON epo.brand_id = b.id
                 LEFT JOIN users cr ON COALESCE(epo.creator_id, c.selected_creator_id) = cr.id
                 ORDER BY COALESCE(epo.verified_at, epo.created_at) DESC, epo.id DESC
                 LIMIT {$lim}"
            );
            foreach ($payRows as $p) {
                $pSt = strtoupper((string)($p['status'] ?? 'INITIATED'));
                $desc = $pSt === 'SUCCESS'
                    ? 'Escrow Funded & Campaign Activated'
                    : ($pSt === 'FAILED' ? 'Escrow Payment Failed' : 'Escrow Checkout Initiated');
                $ts = !empty($p['verified_at']) ? (string)$p['verified_at'] : (string)($p['created_at'] ?? '');
                $events[] = [
                    'source_type' => 'payment',
                    'event_description' => $desc,
                    'brand_name' => (string)($p['brand_name'] ?? 'Brand'),
                    'creator_name' => (string)($p['creator_name'] ?: 'Unassigned'),
                    'creator_handle' => (string)($p['creator_handle'] ?? ''),
                    'campaign_id' => (int)($p['campaign_id'] ?? 0),
                    'campaign_title' => (string)($p['campaign_title'] ?? 'Campaign'),
                    'amount' => (float)($p['base_amount'] > 0 ? $p['base_amount'] : ($p['amount'] ?? 0)),
                    'payment_method' => (string)($p['payment_method'] ?: $p['gateway']),
                    'tx_reference' => (string)($p['tx_reference'] ?: '—'),
                    'event_time' => $ts,
                    'status' => $pSt === 'SUCCESS' ? 'FUNDED' : $pSt,
                ];
            }
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminActivityMonitor error: ' . $e->getMessage());
        }

        usort($events, fn($a, $b) => strtotime((string)($b['event_time'] ?? '1970-01-01')) <=> strtotime((string)($a['event_time'] ?? '1970-01-01')));
        return array_slice($events, 0, $lim);
    }

    /**
     * Authoritative real-DB escrow funding state for a single campaign.
     * Prevents contradictory badges where campaign.status claims FUNDS_HELD without an active HELD deposit.
     */
    public static function getCampaignEscrowFundingState(int $campaignId): array {
        $camp = self::getCampaignById($campaignId);
        $campStatus = strtoupper((string)($camp['status'] ?? 'APPROVED'));
        $out = [
            'has_active_hold' => false,
            'is_settled' => ($campStatus === 'SETTLED'),
            'is_funded' => false,
            'is_cancelled' => in_array($campStatus, ['CANCELLED', 'REJECTED'], true),
            'is_failed_deposit' => false,
            'effective_status' => $campStatus,
            'tx_reference' => '',
            'payment_method' => '',
            'deposited_at' => '',
            'held_amount' => 0.0,
            'failure_reason' => '',
        ];
        if (!Database::isConnected() || $campaignId <= 0) {
            $out['is_funded'] = in_array($campStatus, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'], true);
            return $out;
        }

        $heldRow = Database::fetch(
            "SELECT id, amount, gross_amount, reference_code, payment_mode, created_at
             FROM escrow_transactions
             WHERE campaign_id = ? AND status = 'HELD'
             ORDER BY id DESC LIMIT 1",
            [$campaignId]
        );
        $latestOrder = Database::fetch(
            "SELECT id, status, payment_method, tx_reference, failure_reason, COALESCE(verified_at, created_at) AS ord_at
             FROM escrow_payment_orders
             WHERE campaign_id = ?
             ORDER BY id DESC LIMIT 1",
            [$campaignId]
        );

        $hasActiveHold = (bool)$heldRow;
        $isSettled = ($campStatus === 'SETTLED');
        $isCancelled = in_array($campStatus, ['CANCELLED', 'REJECTED'], true);
        $isFunded = $hasActiveHold || $isSettled;
        $latestOrderSt = strtoupper((string)($latestOrder['status'] ?? ''));

        $effectiveStatus = $campStatus;
        if (!$hasActiveHold && !$isSettled && !$isCancelled && in_array($campStatus, ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE'], true)) {
            $effectiveStatus = 'AWAITING_PAYMENT';
        }

        $methodReadable = '';
        if ($latestOrder && $latestOrderSt === 'SUCCESS' && !empty($latestOrder['payment_method'])) {
            $methodReadable = (string)$latestOrder['payment_method'];
        } elseif (!empty($heldRow['payment_mode'])) {
            $modeRaw = strtoupper((string)$heldRow['payment_mode']);
            $methodMap = [
                'UPI_SIMULATED' => 'UPI (Simulated)',
                'CARD_SIMULATED' => 'Debit/Credit Card (Simulated)',
                'NETBANKING_SIMULATED' => 'Net Banking (Simulated)',
                'DEMO_SIMULATED' => 'Simulated Escrow Deposit',
                'RAZORPAY_TEST' => 'Razorpay (Test Mode)',
            ];
            $methodReadable = $methodMap[$modeRaw] ?? (string)$heldRow['payment_mode'];
        } elseif ($hasActiveHold) {
            $methodReadable = 'Simulated Escrow Deposit';
        }

        $out['has_active_hold'] = $hasActiveHold;
        $out['is_settled'] = $isSettled;
        $out['is_funded'] = $isFunded;
        $out['is_cancelled'] = $isCancelled;
        $out['is_failed_deposit'] = (!$isFunded && !$isCancelled && $latestOrderSt === 'FAILED');
        $out['effective_status'] = $effectiveStatus;
        $out['tx_reference'] = (string)($heldRow['reference_code'] ?? ($latestOrderSt === 'SUCCESS' ? ($latestOrder['tx_reference'] ?? '') : ''));
        $out['payment_method'] = $methodReadable;
        $out['deposited_at'] = (string)($heldRow['created_at'] ?? ($latestOrderSt === 'SUCCESS' ? ($latestOrder['ord_at'] ?? '') : ''));
        $out['held_amount'] = (float)($heldRow['gross_amount'] ?? ($heldRow['amount'] ?? 0));
        $out['failure_reason'] = $out['is_failed_deposit'] ? (string)($latestOrder['failure_reason'] ?? 'Previous simulated deposit failed.') : '';
        return $out;
    }

    // =========================================================================
    // ADMIN REDESIGN & LIVE INTEGRATION DATA METHODS
    // =========================================================================

    /**
     * Exact 6 minimal overview KPIs queried from live MySQL records.
     */
    public static function getAdminOverviewSummaryKpis(): array {
        $central = self::getCentralizedFinanceLedger();
        $out = [
            'total_users' => 0,
            'active_brands' => 0,
            'total_brands' => 0,
            'total_creators' => 0,
            'active_creators' => 0,
            'published_campaigns' => 0,
            'active_collaborations' => 0,
            'completed_collaborations' => 0,
            'escrow_held' => (float)($central['escrow_held'] ?? 0),
        ];
        if (!Database::isConnected()) {
            return $out;
        }
        try {
            $uRow = Database::fetch(
                "SELECT
                    COUNT(*) AS total_users,
                    COUNT(CASE WHEN role = 'brand' THEN 1 END) AS total_brands,
                    COUNT(CASE WHEN role = 'brand' AND COALESCE(status,'ACTIVE') = 'ACTIVE' THEN 1 END) AS active_brands,
                    COUNT(CASE WHEN role = 'creator' THEN 1 END) AS total_creators,
                    COUNT(CASE WHEN role = 'creator' AND COALESCE(status,'ACTIVE') = 'ACTIVE' THEN 1 END) AS active_creators
                 FROM users"
            );
            if ($uRow) {
                $out['total_users'] = (int)$uRow['total_users'];
                $out['active_brands'] = (int)$uRow['active_brands'];
                $out['total_brands'] = (int)$uRow['total_brands'];
                $out['total_creators'] = (int)$uRow['total_creators'];
                $out['active_creators'] = (int)$uRow['active_creators'];
            }
            $cRow = Database::fetch(
                "SELECT
                    COUNT(CASE WHEN status NOT IN ('DRAFT','PENDING_APPROVAL','CANCELLED','REJECTED') THEN 1 END) AS pub_cnt,
                    COUNT(CASE WHEN status IN ('OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE') THEN 1 END) AS act_collab,
                    COUNT(CASE WHEN status = 'SETTLED' THEN 1 END) AS comp_cnt
                 FROM campaigns
                 WHERE UPPER(TRIM(title)) NOT LIKE 'TEMP!_%' ESCAPE '!'"
            );
            if ($cRow) {
                $out['published_campaigns'] = (int)$cRow['pub_cnt'];
                $out['active_collaborations'] = (int)$cRow['act_collab'];
                $out['completed_collaborations'] = (int)$cRow['comp_cnt'];
            }
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminOverviewSummaryKpis error: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Brand Management Directory: every registered Brand with campaign, collaboration, and report metrics.
     */
    public static function getAdminBrandsDirectory(array $filters = []): array {
        if (!Database::isConnected()) {
            return [];
        }
        try {
            $sql = "SELECT u.id, u.name, u.email, u.status, u.handle, u.platform, u.avatar_url, u.industry, u.website,
                           u.contact_phone, u.simulated_balance, u.created_at,
                           (SELECT COUNT(*) FROM campaigns c WHERE c.brand_id = u.id AND UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!') AS campaigns_count,
                           (SELECT COUNT(*) FROM campaigns c2 WHERE c2.brand_id = u.id AND c2.status IN ('ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE','SETTLED') AND UPPER(TRIM(c2.title)) NOT LIKE 'TEMP!_%' ESCAPE '!') AS collaborations_count,
                           (SELECT COALESCE(SUM(c3.budget), 0) FROM campaigns c3 WHERE c3.brand_id = u.id AND c3.status NOT IN ('CANCELLED','REJECTED') AND UPPER(TRIM(c3.title)) NOT LIKE 'TEMP!_%' ESCAPE '!') AS total_budget,
                           (SELECT COUNT(*) FROM disputes d WHERE d.against_user_id = u.id AND d.status IN ('OPEN','UNDER_REVIEW')) AS open_reports_against,
                           (SELECT COUNT(*) FROM campaigns cf WHERE cf.brand_id = u.id AND cf.status = 'REVIEW_REQUIRED') AS flagged_campaigns_count
                    FROM users u
                    WHERE u.role = 'brand'";
            $params = [];
            if (!empty($filters['status']) && in_array(strtoupper((string)$filters['status']), ['ACTIVE', 'SUSPENDED'], true)) {
                $sql .= " AND COALESCE(u.status, 'ACTIVE') = ?";
                $params[] = strtoupper((string)$filters['status']);
            }
            if (!empty($filters['reported_only'])) {
                $sql .= " AND (EXISTS (SELECT 1 FROM disputes d WHERE d.against_user_id = u.id AND d.status IN ('OPEN','UNDER_REVIEW'))
                               OR EXISTS (SELECT 1 FROM campaigns cf WHERE cf.brand_id = u.id AND cf.status = 'REVIEW_REQUIRED'))";
            }
            if (!empty($filters['search'])) {
                $q = '%' . trim((string)$filters['search']) . '%';
                $sql .= " AND (u.name LIKE ? OR u.email LIKE ? OR u.handle LIKE ? OR u.industry LIKE ?)";
                $params[] = $q; $params[] = $q; $params[] = $q; $params[] = $q;
            }
            $sql .= " ORDER BY (open_reports_against + flagged_campaigns_count) DESC, u.id ASC";
            return Database::query($sql, $params) ?: [];
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminBrandsDirectory error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Deep inspection payload for Admin -> Brands (campaigns, collaborations, reported accounts).
     */
    public static function getAdminBrandInspectData(int $brandId): ?array {
        $details = self::getUserProfileDetails($brandId);
        if (!$details || strtolower((string)($details['user']['role'] ?? '')) !== 'brand') {
            return null;
        }
        $camps = Database::query(
            "SELECT c.*, cr.name AS creator_name, cr.handle AS creator_handle,
                    (SELECT COUNT(*) FROM campaign_offers co WHERE co.campaign_id = c.id AND co.offer_type = 'APPLICATION') AS app_count,
                    (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_ref
             FROM campaigns c
             LEFT JOIN users cr ON c.selected_creator_id = cr.id
             WHERE c.brand_id = ? AND UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!'
             ORDER BY c.id DESC",
            [$brandId]
        ) ?: [];
        $collabs = array_values(array_filter($camps, fn($c) => !empty($c['selected_creator_id']) || in_array(strtoupper((string)$c['status']), ['OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE','SETTLED'], true)));
        $reports = Database::query(
            "SELECT d.*, c.title AS campaign_title, u.name AS raised_by_name
             FROM disputes d
             LEFT JOIN campaigns c ON d.campaign_id = c.id
             LEFT JOIN users u ON d.raised_by = u.id
             WHERE d.against_user_id = ? OR c.brand_id = ?
             ORDER BY d.id DESC",
            [$brandId, $brandId]
        ) ?: [];
        return [
            'user' => $details['user'],
            'campaigns' => $camps,
            'collaborations' => $collabs,
            'reports' => $reports,
            'audit_logs' => $details['moderation_history'] ?? [],
        ];
    }

    /**
     * Creator Management Directory: every registered Creator with live verification & collaboration metrics.
     */
    public static function getAdminCreatorsDirectory(array $filters = []): array {
        if (!Database::isConnected()) {
            return [];
        }
        try {
            $sql = "SELECT u.id, u.name, u.email, u.status, u.handle, u.platform, u.avatar_url, u.niche,
                           u.followers_count, u.engagement_rate, u.simulated_balance, u.created_at,
                           (SELECT COUNT(*) FROM campaigns c WHERE c.selected_creator_id = u.id AND c.status IN ('ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE')) AS active_collaborations,
                           (SELECT COUNT(*) FROM campaigns c2 WHERE c2.selected_creator_id = u.id AND c2.status = 'SETTLED') AS completed_collaborations,
                           (SELECT COUNT(*) FROM deliverables d WHERE d.creator_id = u.id) AS total_deliverables,
                           (SELECT COUNT(*) FROM deliverables dv WHERE dv.creator_id = u.id AND UPPER(dv.status) = 'VERIFIED') AS verified_deliverables,
                           (SELECT COUNT(*) FROM deliverables dp WHERE dp.creator_id = u.id AND UPPER(dp.status) IN ('PENDING','VERIFYING')) AS pending_deliverables,
                           (SELECT COUNT(*) FROM deliverables df WHERE df.creator_id = u.id AND UPPER(df.status) IN ('FAILED','FLAGGED')) AS failed_deliverables,
                           (SELECT COUNT(*) FROM disputes ds WHERE ds.against_user_id = u.id AND ds.status IN ('OPEN','UNDER_REVIEW')) AS open_reports_against
                    FROM users u
                    WHERE u.role = 'creator'";
            $params = [];
            if (!empty($filters['status']) && in_array(strtoupper((string)$filters['status']), ['ACTIVE', 'SUSPENDED'], true)) {
                $sql .= " AND COALESCE(u.status, 'ACTIVE') = ?";
                $params[] = strtoupper((string)$filters['status']);
            }
            if (!empty($filters['platform']) && $filters['platform'] !== 'all') {
                $sql .= " AND LOWER(COALESCE(u.platform, '')) = ?";
                $params[] = strtolower((string)$filters['platform']);
            }
            if (!empty($filters['reported_only'])) {
                $sql .= " AND EXISTS (SELECT 1 FROM disputes ds WHERE ds.against_user_id = u.id AND ds.status IN ('OPEN','UNDER_REVIEW'))";
            }
            if (!empty($filters['search'])) {
                $q = '%' . trim((string)$filters['search']) . '%';
                $sql .= " AND (u.name LIKE ? OR u.email LIKE ? OR u.handle LIKE ? OR u.niche LIKE ?)";
                $params[] = $q; $params[] = $q; $params[] = $q; $params[] = $q;
            }
            $sql .= " ORDER BY open_reports_against DESC, active_collaborations DESC, u.id ASC";
            return Database::query($sql, $params) ?: [];
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminCreatorsDirectory error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Deep inspection payload for Admin -> Creators (verification checks, deliverables, collabs, reports).
     */
    public static function getAdminCreatorInspectData(int $creatorId): ?array {
        $details = self::getUserProfileDetails($creatorId);
        if (!$details || strtolower((string)($details['user']['role'] ?? '')) !== 'creator') {
            return null;
        }
        $deliverables = Database::query(
            "SELECT d.*, c.title AS campaign_title, b.name AS brand_name, c.status AS campaign_status
             FROM deliverables d
             INNER JOIN campaigns c ON d.campaign_id = c.id
             INNER JOIN users b ON c.brand_id = b.id
             WHERE d.creator_id = ?
             ORDER BY d.id DESC",
            [$creatorId]
        ) ?: [];
        $collabs = Database::query(
            "SELECT co.id AS offer_id, co.offer_type, co.offered_amount, co.status AS offer_status, co.escrow_status, co.created_at AS offer_created_at, co.responded_at,
                    c.id AS campaign_id, c.title AS campaign_title, c.budget, c.status AS campaign_status, c.platform,
                    b.name AS brand_name
             FROM campaign_offers co
             INNER JOIN campaigns c ON co.campaign_id = c.id
             INNER JOIN users b ON c.brand_id = b.id
             WHERE co.creator_id = ?
             ORDER BY co.id DESC",
            [$creatorId]
        ) ?: [];
        $reports = Database::query(
            "SELECT d.*, c.title AS campaign_title, u.name AS raised_by_name
             FROM disputes d
             LEFT JOIN campaigns c ON d.campaign_id = c.id
             LEFT JOIN users u ON d.raised_by = u.id
             WHERE d.against_user_id = ?
             ORDER BY d.id DESC",
            [$creatorId]
        ) ?: [];
        return [
            'user' => $details['user'],
            'deliverables' => $deliverables,
            'collaborations' => $collabs,
            'reports' => $reports,
            'verification_logs' => $details['verification_evidence'] ?? [],
        ];
    }

    /**
     * Record Admin review of a reported Brand or Creator account without deleting history.
     */
    public static function markReportedAccountReviewed(int $targetUserId, string $reviewNotes, int $adminId): array {
        if (!Database::isConnected() || $targetUserId <= 0) {
            return ['success' => false, 'error' => 'Invalid user account selected.'];
        }
        $target = self::getUserById($targetUserId);
        if (!$target) {
            return ['success' => false, 'error' => 'Account not found.'];
        }
        $notes = trim($reviewNotes) ?: 'Reviewed by administrator.';
        try {
            self::addAuditLog('user', $targetUserId, 'REPORTED_ACCOUNT_REVIEWED', "Admin #{$adminId} reviewed reported {$target['role']} '{$target['name']}': {$notes}", $adminId);
            return ['success' => true, 'message' => "Account review note saved for {$target['name']}."];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Full Brand-Creator Collaboration Lifecycle Pipeline connecting invitations, acceptances, escrow & deliverables.
     */
    public static function getAdminCollaborationsPipeline(array $filters = []): array {
        if (!Database::isConnected()) {
            return [];
        }
        try {
            $rows = Database::query(
                "SELECT c.id AS campaign_id, c.title AS campaign_title, c.budget, c.platform, c.category, c.deliverable_type,
                        c.status AS campaign_status, c.selected_creator_id, c.created_at AS campaign_created_at, c.deadline,
                        b.id AS brand_id, b.name AS brand_name, b.avatar_url AS brand_avatar,
                        cr.id AS creator_id, cr.name AS creator_name, cr.handle AS creator_handle, cr.avatar_url AS creator_avatar,
                        d.id AS deliverable_id, d.content_url, d.status AS deliverable_status, d.link_status, d.capture_status, d.retention_status, d.submitted_at,
                        (SELECT et.reference_code FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_reference,
                        (SELECT et.status FROM escrow_transactions et WHERE et.campaign_id = c.id ORDER BY et.id DESC LIMIT 1) AS escrow_status,
                        (SELECT pi.invoice_number FROM payment_invoices pi WHERE pi.campaign_id = c.id ORDER BY pi.id DESC LIMIT 1) AS invoice_number,
                        (SELECT co.id FROM campaign_offers co WHERE co.campaign_id = c.id AND co.creator_id = c.selected_creator_id ORDER BY FIELD(co.status,'ACCEPTED','PENDING','REJECTED','DECLINED','EXPIRED'), co.id DESC LIMIT 1) AS offer_id,
                        (SELECT co2.offer_type FROM campaign_offers co2 WHERE co2.campaign_id = c.id AND co2.creator_id = c.selected_creator_id ORDER BY co2.id DESC LIMIT 1) AS offer_type,
                        (SELECT co3.created_at FROM campaign_offers co3 WHERE co3.campaign_id = c.id AND co3.creator_id = c.selected_creator_id ORDER BY co3.id DESC LIMIT 1) AS invited_at,
                        (SELECT co4.responded_at FROM campaign_offers co4 WHERE co4.campaign_id = c.id AND co4.creator_id = c.selected_creator_id AND co4.status = 'ACCEPTED' ORDER BY co4.id DESC LIMIT 1) AS accepted_at
                 FROM campaigns c
                 INNER JOIN users b ON c.brand_id = b.id
                 LEFT JOIN users cr ON c.selected_creator_id = cr.id
                 LEFT JOIN deliverables d ON d.id = (SELECT d2.id FROM deliverables d2 WHERE d2.campaign_id = c.id ORDER BY d2.id DESC LIMIT 1)
                 WHERE UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!'
                   AND (c.selected_creator_id IS NOT NULL
                        OR c.status IN ('OFFERED','ACCEPTED','AWAITING_PAYMENT','FUNDS_HELD','CONTENT_SUBMITTED','VERIFYING','REVIEW_REQUIRED','READY_FOR_RELEASE','SETTLED')
                        OR EXISTS (SELECT 1 FROM campaign_offers co5 WHERE co5.campaign_id = c.id AND co5.status IN ('PENDING','ACCEPTED')))
                 ORDER BY c.id DESC"
            ) ?: [];

            $pipeline = [];
            foreach ($rows as $r) {
                $cid = (int)$r['campaign_id'];
                $st = strtoupper((string)($r['campaign_status'] ?? 'APPROVED'));
                // If unassigned campaign is OFFERED with pending offers, expand latest pending offer creator details cleanly
                if (empty($r['creator_id'])) {
                    $pendOffer = Database::fetch(
                        "SELECT co.id AS offer_id, co.offer_type, co.status, co.created_at, u.id AS creator_id, u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar
                         FROM campaign_offers co
                         INNER JOIN users u ON co.creator_id = u.id
                         WHERE co.campaign_id = ? AND co.status IN ('PENDING','ACCEPTED')
                         ORDER BY FIELD(co.status,'ACCEPTED','PENDING'), co.id DESC LIMIT 1",
                        [$cid]
                    );
                    if ($pendOffer) {
                        $r['offer_id'] = (int)$pendOffer['offer_id'];
                        $r['offer_type'] = $pendOffer['offer_type'];
                        $r['invited_at'] = $pendOffer['created_at'];
                        $r['creator_id'] = (int)$pendOffer['creator_id'];
                        $r['creator_name'] = $pendOffer['creator_name'];
                        $r['creator_handle'] = $pendOffer['creator_handle'];
                        $r['creator_avatar'] = $pendOffer['creator_avatar'];
                    }
                }
                $stageCode = match ($st) {
                    'OFFERED' => 'INVITED',
                    'ACCEPTED', 'AWAITING_PAYMENT' => 'AWAITING_DEPOSIT',
                    'FUNDS_HELD' => 'FUNDS_HELD',
                    'CONTENT_SUBMITTED' => 'CONTENT_SUBMITTED',
                    'VERIFYING', 'REVIEW_REQUIRED' => 'VERIFYING',
                    'READY_FOR_RELEASE' => 'READY_FOR_RELEASE',
                    'SETTLED' => 'SETTLED',
                    'CANCELLED', 'REJECTED' => $st,
                    default => !empty($r['creator_id']) ? 'INVITED' : 'OPEN',
                };
                if ($stageCode === 'OPEN') {
                    continue;
                }
                $r['lifecycle_stage'] = $stageCode;
                $r['lifecycle_label'] = match ($stageCode) {
                    'INVITED' => 'Invitation Sent',
                    'AWAITING_DEPOSIT' => 'Accepted – Awaiting Deposit',
                    'FUNDS_HELD' => 'Funds Held',
                    'CONTENT_SUBMITTED' => 'Content Submitted',
                    'VERIFYING' => 'Verifying',
                    'READY_FOR_RELEASE' => 'Ready For Release',
                    'SETTLED' => 'Settled',
                    'CANCELLED' => 'Cancelled / Refunded',
                    default => str_replace('_', ' ', $stageCode),
                };
                if (!empty($filters['stage']) && strtoupper((string)$filters['stage']) !== $stageCode) {
                    continue;
                }
                if (!empty($filters['search'])) {
                    $q = strtolower(trim((string)$filters['search']));
                    $hay = strtolower(($r['campaign_title'] ?? '') . ' ' . ($r['brand_name'] ?? '') . ' ' . ($r['creator_name'] ?? '') . ' ' . ($r['escrow_reference'] ?? ''));
                    if (!str_contains($hay, $q)) {
                        continue;
                    }
                }
                $pipeline[] = $r;
            }
            return $pipeline;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminCollaborationsPipeline error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Complete single-collaboration inspection payload: offers, lifecycle stages, escrow, milestones, verification.
     */
    public static function getAdminCollaborationInspectData(int $campaignId): ?array {
        $details = self::getAdminCampaignDetails($campaignId);
        if (!$details || empty($details['campaign'])) {
            return null;
        }
        $invoices = [];
        $milestones = [];
        if (Database::isConnected()) {
            $invoices = Database::query("SELECT * FROM payment_invoices WHERE campaign_id = ? ORDER BY id DESC", [$campaignId]) ?: [];
            $milestones = Database::query("SELECT * FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC", [$campaignId]) ?: [];
        }
        $details['invoices'] = $invoices;
        $details['milestones'] = $milestones;
        $details['escrow_state'] = self::getCampaignEscrowFundingState($campaignId);
        return $details;
    }

    /**
     * Read Admin notification preferences stored in platform_settings.
     */
    public static function getAdminNotificationPreferences(): array {
        $defaults = [
            'notif_registrations' => true,
            'notif_reports' => true,
            'notif_verification' => true,
            'notif_escrow' => true,
            'notif_disputes' => true,
        ];
        if (!Database::isConnected()) {
            return $defaults;
        }
        try {
            $rows = Database::query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'adm_notif_%'");
            foreach ($rows as $row) {
                $k = str_replace('adm_', '', (string)$row['setting_key']);
                if (array_key_exists($k, $defaults)) {
                    $defaults[$k] = ((string)$row['setting_value'] === '1');
                }
            }
        } catch (Throwable $e) {}
        return $defaults;
    }

    /**
     * Save Admin notification category toggles in platform_settings.
     */
    public static function saveAdminNotificationPreferences(array $prefs, int $adminId): array {
        if (!Database::isConnected()) {
            return ['success' => false, 'error' => 'Database connection required.'];
        }
        $keys = ['notif_registrations', 'notif_reports', 'notif_verification', 'notif_escrow', 'notif_disputes'];
        try {
            foreach ($keys as $k) {
                $dbKey = 'adm_' . $k;
                $val = !empty($prefs[$k]) ? '1' : '0';
                Database::execute(
                    "INSERT INTO platform_settings (setting_key, setting_value, description, updated_by)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)",
                    [$dbKey, $val, 'Admin Notification Center category toggle', $adminId]
                );
            }
            self::addAuditLog('system', $adminId, 'ADMIN_NOTIF_PREFS_UPDATED', 'Updated Admin Notification Center preferences', $adminId);
            return ['success' => true];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // =========================================================================
    // ADMIN CAMPAIGN MANAGEMENT REDESIGN (FINANCIALS, VIEW, DETAILS, COLLABS)
    // =========================================================================

    /**
     * Authoritative per-campaign financial breakdown from PaymentGatewayService & MySQL ledgers.
     * Avoids double counting across escrow_payment_orders, escrow_transactions, milestones & settlements.
     */
    public static function getCampaignFinancialBreakdown(int $campaignId, ?array $campRow = null, ?array $taxCfg = null): array {
        require_once __DIR__ . '/PaymentGatewayService.php';
        $tax = $taxCfg ?? PaymentGatewayService::getPlatformTaxSettings();
        $camp = $campRow ?: self::getCampaignById($campaignId);
        $budget = round(max(0.0, (float)($camp['budget'] ?? 0)), 2);
        $cStatus = strtoupper((string)($camp['status'] ?? 'APPROVED'));
        $globalFeePct = round(max(0.0, min(25.0, (float)($tax['platform_fee_pct'] ?? 5.0))), 2);
        $globalFeeMode = strtoupper((string)($tax['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP'));
        $globalGstPct = round(max(0.0, min(28.0, (float)($tax['gst_rate_pct'] ?? 18.0))), 2);

        $out = [
            'total_budget' => $budget,
            'platform_fee_pct' => $globalFeePct,
            'platform_fee_amount' => round($budget * ($globalFeePct / 100.0), 2),
            'platform_revenue_earned' => 0.0,
            'fee_is_estimated' => true,
            'fee_mode' => $globalFeeMode,
            'gst_rate_pct' => $globalGstPct,
            'gst_amount' => 0.0,
            'creator_payout' => $globalFeeMode === 'BRAND_PAYS_ON_TOP'
                ? $budget
                : round(max(0.0, $budget - round($budget * ($globalFeePct / 100.0), 2)), 2),
            'brand_funded_amount' => 0.0,
            'escrow_held' => 0.0,
            'escrow_released' => 0.0,
            'refunds_amount' => 0.0,
            'remaining_balance' => 0.0,
            'payment_status' => 'Awaiting Funding',
            'payment_badge' => 'amber',
            'latest_reference' => 'Not Funded',
            'payment_method' => '—',
        ];

        if (!Database::isConnected() || $campaignId <= 0) {
            return $out;
        }

        try {
            $order = Database::fetch(
                "SELECT * FROM escrow_payment_orders WHERE campaign_id = ? AND status = 'SUCCESS' ORDER BY id DESC LIMIT 1",
                [$campaignId]
            );
            $failedOrder = !$order
                ? Database::fetch("SELECT failure_reason FROM escrow_payment_orders WHERE campaign_id = ? AND status = 'FAILED' ORDER BY id DESC LIMIT 1", [$campaignId])
                : null;
            $txs = Database::query(
                "SELECT * FROM escrow_transactions WHERE campaign_id = ? ORDER BY id DESC",
                [$campaignId]
            ) ?: [];
            $msRow = Database::fetch(
                "SELECT COALESCE(SUM(CASE WHEN status = 'RELEASED' THEN amount ELSE 0 END), 0) AS rel_gross,
                        COUNT(*) AS ms_total
                 FROM campaign_milestones WHERE campaign_id = ?",
                [$campaignId]
            );
            $prlRow = Database::fetch(
                "SELECT COALESCE(SUM(CASE WHEN entry_type = 'PLATFORM_COMMISSION' THEN amount ELSE 0 END), 0) AS earned_gross,
                        COALESCE(SUM(CASE WHEN entry_type = 'COMMISSION_REVERSED' THEN amount ELSE 0 END), 0) AS comm_rev,
                        COALESCE(SUM(CASE WHEN entry_type = 'GST_COLLECTED' THEN amount ELSE 0 END), 0) AS gst_coll,
                        COALESCE(SUM(CASE WHEN entry_type = 'GST_REVERSED' THEN amount ELSE 0 END), 0) AS gst_rev
                 FROM platform_revenue_ledger WHERE campaign_id = ?",
                [$campaignId]
            );

            $hasHeldTx = false;
            $depositEscrowAmt = 0.0;
            $releasedTxGross = 0.0;
            $releasedTxNet = 0.0;
            $releasedTxComm = 0.0;
            $refundedAmt = 0.0;
            $latestRef = '';
            $latestMode = '';

            foreach ($txs as $tx) {
                $tType = strtoupper((string)($tx['transaction_type'] ?? ''));
                $tSt = strtoupper((string)($tx['status'] ?? ''));
                $amt = round((float)($tx['amount'] ?? 0), 2);
                $gAmt = (isset($tx['gross_amount']) && $tx['gross_amount'] !== null && (float)$tx['gross_amount'] > 0)
                    ? round((float)$tx['gross_amount'], 2)
                    : $amt;

                if ($latestRef === '' && !empty($tx['reference_code'])) {
                    $latestRef = (string)$tx['reference_code'];
                    $latestMode = (string)($tx['payment_mode'] ?? '');
                }
                if ($tSt === 'HELD') {
                    $hasHeldTx = true;
                }
                if ($tType === 'DEPOSIT_SIMULATED' && in_array($tSt, ['HELD', 'RELEASED', 'REFUNDED'], true)) {
                    $depositEscrowAmt += $gAmt;
                } elseif ($tType === 'RELEASE_SIMULATED' && $tSt === 'RELEASED') {
                    $releasedTxGross += $gAmt;
                    $releasedTxNet += $amt;
                    $releasedTxComm += round((float)($tx['commission_amount'] ?? 0), 2);
                } elseif ($tType === 'REFUND_SIMULATED' && $tSt === 'REFUNDED') {
                    $refundedAmt += $amt;
                }
            }

            $msRelGross = round((float)($msRow['rel_gross'] ?? 0), 2);
            $effectiveRelGross = max($msRelGross, $releasedTxGross);
            if ($cStatus === 'SETTLED' && $effectiveRelGross < $budget && $depositEscrowAmt > 0) {
                $effectiveRelGross = $budget;
            }
            $effectiveRelGross = min($budget, round($effectiveRelGross, 2));

            $netCommEarned = round(max(0.0, (float)($prlRow['earned_gross'] ?? 0) - (float)($prlRow['comm_rev'] ?? 0)), 2);
            $netGstCollected = round(max(0.0, (float)($prlRow['gst_coll'] ?? 0) - (float)($prlRow['gst_rev'] ?? 0)), 2);

            if ($order) {
                $ordMode = strtoupper((string)($order['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP'));
                $out['fee_mode'] = $ordMode;
                $out['platform_fee_pct'] = round((float)($order['platform_fee_pct'] ?? $globalFeePct), 2);
                $out['platform_fee_amount'] = round((float)($order['platform_fee_amount'] ?? 0), 2);
                $out['gst_rate_pct'] = round((float)($order['gst_rate_pct'] ?? $globalGstPct), 2);
                $out['gst_amount'] = $netGstCollected > 0 ? $netGstCollected : round((float)($order['gst_amount'] ?? 0), 2);
                $out['fee_is_estimated'] = false;
                $out['creator_payout'] = $ordMode === 'BRAND_PAYS_ON_TOP'
                    ? $budget
                    : round(max(0.0, $budget - $out['platform_fee_amount']), 2);
                $out['brand_funded_amount'] = round((float)($order['total_payable_amount'] ?? ($budget + $out['platform_fee_amount'] + $out['gst_amount'])), 2);
                $out['latest_reference'] = (string)($order['tx_reference'] ?? $latestRef ?: 'Funded');
                $out['payment_method'] = (string)($order['payment_method'] ?? ($latestMode ?: 'Simulated Escrow'));
            } elseif ($releasedTxComm > 0 || ($netCommEarned > 0 && $depositEscrowAmt > 0)) {
                $campPct = isset($camp['commission_pct']) && (float)$camp['commission_pct'] >= 0
                    ? round((float)$camp['commission_pct'], 2)
                    : $globalFeePct;
                $out['fee_mode'] = 'DEDUCTED_FROM_GROSS';
                $out['platform_fee_pct'] = $campPct;
                $out['platform_fee_amount'] = $netCommEarned > 0 ? $netCommEarned : $releasedTxComm;
                $out['fee_is_estimated'] = false;
                $out['creator_payout'] = round(max(0.0, $budget - $out['platform_fee_amount']), 2);
                $out['brand_funded_amount'] = $depositEscrowAmt > 0 ? round($depositEscrowAmt, 2) : $budget;
                $out['latest_reference'] = $latestRef ?: 'Escrow Ledger';
                $out['payment_method'] = $latestMode ?: 'Simulated Escrow';
            } elseif ($depositEscrowAmt > 0 || $hasHeldTx) {
                $out['brand_funded_amount'] = $depositEscrowAmt > 0 ? round($depositEscrowAmt, 2) : $budget;
                $out['latest_reference'] = $latestRef ?: 'Escrow Held';
                $out['payment_method'] = $latestMode ?: 'Simulated Escrow';
            }

            $out['platform_revenue_earned'] = $netCommEarned;
            $out['refunds_amount'] = round($refundedAmt, 2);

            if ($cStatus === 'SETTLED') {
                $out['escrow_held'] = 0.0;
                $out['remaining_balance'] = 0.0;
                $out['escrow_released'] = $releasedTxNet > 0 ? round($releasedTxNet, 2) : $out['creator_payout'];
            } elseif (in_array($cStatus, ['CANCELLED', 'REJECTED'], true) || ($refundedAmt > 0 && !$hasHeldTx)) {
                $out['escrow_held'] = 0.0;
                $out['remaining_balance'] = 0.0;
                $out['escrow_released'] = round($releasedTxNet, 2);
            } elseif ($hasHeldTx) {
                $rem = round(max(0.0, $budget - $effectiveRelGross), 2);
                $out['escrow_held'] = $rem;
                $out['remaining_balance'] = $rem;
                $out['escrow_released'] = round($releasedTxNet, 2);
            }

            if ($refundedAmt > 0 && !$hasHeldTx && $cStatus !== 'SETTLED') {
                $out['payment_status'] = 'Refunded';
                $out['payment_badge'] = 'red';
            } elseif ($cStatus === 'SETTLED') {
                $out['payment_status'] = 'Settled';
                $out['payment_badge'] = 'green';
            } elseif ($hasHeldTx && $effectiveRelGross > 0 && $out['remaining_balance'] > 0.01) {
                $out['payment_status'] = 'Partially Released';
                $out['payment_badge'] = 'navy';
            } elseif ($hasHeldTx) {
                $out['payment_status'] = 'Held in Escrow';
                $out['payment_badge'] = 'gold';
            } elseif ($failedOrder) {
                $out['payment_status'] = 'Deposit Failed';
                $out['payment_badge'] = 'red';
            } else {
                $out['payment_status'] = 'Awaiting Funding';
                $out['payment_badge'] = 'amber';
            }
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getCampaignFinancialBreakdown error: ' . $e->getMessage());
        }

        return $out;
    }

    /**
     * Batch-enriched Admin Campaigns list backed strictly by MySQL tables.
     */
    public static function getAdminCampaignsSummaryList(array $filters = []): array {
        if (!Database::isConnected()) {
            return [];
        }
        require_once __DIR__ . '/PaymentGatewayService.php';
        $taxCfg = PaymentGatewayService::getPlatformTaxSettings();

        $sql = "SELECT
                    c.*,
                    b.name AS brand_name, b.email AS brand_email, b.avatar_url AS brand_avatar, b.handle AS brand_handle,
                    cr.name AS creator_name, cr.avatar_url AS creator_avatar, cr.handle AS creator_handle,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(COALESCE(co.offer_type, 'APPLICATION'))) = 'APPLICATION') AS applications_total,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(COALESCE(co.offer_type, 'APPLICATION'))) = 'APPLICATION' AND UPPER(TRIM(co.status)) = 'ACCEPTED') AS applications_accepted,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(COALESCE(co.offer_type, 'APPLICATION'))) = 'APPLICATION' AND UPPER(TRIM(co.status)) = 'PENDING') AS applications_pending,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(COALESCE(co.offer_type, 'APPLICATION'))) = 'APPLICATION' AND UPPER(TRIM(co.status)) IN ('REJECTED', 'DECLINED', 'EXPIRED')) AS applications_rejected,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(co.offer_type)) = 'INVITATION') AS invitations_count,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(co.offer_type)) = 'INVITATION' AND UPPER(TRIM(co.status)) = 'ACCEPTED') AS invitations_accepted,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(co.offer_type)) = 'INVITATION' AND UPPER(TRIM(co.status)) = 'PENDING') AS invitations_pending,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(co.status)) = 'ACCEPTED') AS accepted_offers_count,
                    (SELECT COUNT(DISTINCT co.creator_id) FROM campaign_offers co WHERE co.campaign_id = c.id AND UPPER(TRIM(co.status)) IN ('REJECTED', 'DECLINED')) AS rejected_offers_count,
                    (CASE WHEN c.selected_creator_id IS NOT NULL
                               AND UPPER(TRIM(c.status)) NOT IN ('DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'OFFERED', 'REJECTED', 'CANCELLED')
                               AND NOT EXISTS (
                                   SELECT 1 FROM campaign_offers co_chk
                                   WHERE co_chk.campaign_id = c.id AND co_chk.creator_id = c.selected_creator_id AND UPPER(TRIM(co_chk.status)) <> 'ACCEPTED'
                               )
                          THEN 1 ELSE 0 END) AS has_valid_selected_fallback,
                    (SELECT COUNT(*) FROM deliverables d0 WHERE d0.campaign_id = c.id) AS deliverables_count,
                    (SELECT COUNT(*) FROM deliverables d1 WHERE d1.campaign_id = c.id AND UPPER(TRIM(d1.status)) = 'VERIFIED') AS verified_deliverables_count,
                    (SELECT COUNT(*) FROM deliverables d2 WHERE d2.campaign_id = c.id AND UPPER(TRIM(d2.brand_review_status)) = 'APPROVED') AS completed_deliverables_count,
                    d.id AS latest_deliverable_id,
                    d.status AS latest_deliverable_status,
                    d.link_status AS latest_link_status,
                    d.capture_status AS latest_capture_status,
                    d.retention_status AS latest_retention_status,
                    d.brand_review_status AS latest_brand_review_status,
                    d.content_url AS latest_content_url,
                    COALESCE(d.current_check_count, 0) AS verified_checks,
                    COALESCE(d.required_check_count, 3) AS total_checks
                FROM campaigns c
                LEFT JOIN users b ON c.brand_id = b.id
                LEFT JOIN users cr ON c.selected_creator_id = cr.id
                LEFT JOIN deliverables d ON d.id = (SELECT dx.id FROM deliverables dx WHERE dx.campaign_id = c.id ORDER BY dx.id DESC LIMIT 1)
                WHERE UPPER(TRIM(c.title)) NOT LIKE 'TEMP!_%' ESCAPE '!'";

        $params = [];
        if (!empty($filters['status'])) {
            $sql .= " AND c.status = ?";
            $params[] = strtoupper(trim((string)$filters['status']));
        }
        if (!empty($filters['search'])) {
            $q = '%' . trim((string)$filters['search']) . '%';
            $sql .= " AND (c.title LIKE ? OR b.name LIKE ? OR cr.name LIKE ? OR c.platform LIKE ? OR c.category LIKE ?)";
            array_push($params, $q, $q, $q, $q, $q);
        }
        $sql .= " ORDER BY c.id DESC";

        try {
            $rows = Database::query($sql, $params) ?: [];
            foreach ($rows as &$r) {
                $cid = (int)$r['id'];
                $r['brand_name'] = function_exists('crtDisplayBrandName')
                    ? crtDisplayBrandName($r['brand_name'] ?? '')
                    : ($r['brand_name'] ?: 'Brand Sponsor');
                $r['creator_name'] = $r['creator_name'] ?: 'Open / Unassigned';
                $r['applications_total'] = (int)($r['applications_total'] ?? 0);
                $r['applications_accepted'] = (int)($r['applications_accepted'] ?? 0);
                $r['applications_pending'] = (int)($r['applications_pending'] ?? 0);
                $r['applications_rejected'] = (int)($r['applications_rejected'] ?? 0);
                $r['invitations_count'] = (int)($r['invitations_count'] ?? 0);
                $r['invitations_accepted'] = (int)($r['invitations_accepted'] ?? 0);
                $r['invitations_pending'] = (int)($r['invitations_pending'] ?? 0);
                $r['accepted_count'] = max((int)($r['accepted_offers_count'] ?? 0), !empty($r['has_valid_selected_fallback']) ? 1 : 0);
                $r['rejected_count'] = (int)($r['rejected_offers_count'] ?? 0);
                $cStUpper = strtoupper((string)($r['status'] ?? 'APPROVED'));
                $r['completed_collaborations'] = ($cStUpper === 'SETTLED') ? $r['accepted_count'] : 0;
                $r['active_collaborations'] = ($cStUpper !== 'SETTLED' && !in_array($cStUpper, ['CANCELLED', 'REJECTED', 'DRAFT'], true)) ? $r['accepted_count'] : 0;

                $delivCnt = (int)($r['deliverables_count'] ?? 0);
                $compCnt = (int)($r['completed_deliverables_count'] ?? 0);
                $verifCnt = (int)($r['verified_deliverables_count'] ?? 0);
                if (strtoupper((string)$r['status']) === 'SETTLED' && $delivCnt > 0 && $compCnt === 0) {
                    $compCnt = $delivCnt;
                }
                $pendingWork = ($r['accepted_count'] > 0 && $delivCnt === 0) ? 1 : max(0, $delivCnt - $compCnt);
                $r['deliverables_count'] = $delivCnt;
                $r['submitted_count'] = $delivCnt;
                $r['verified_deliverables_count'] = $verifCnt;
                $r['completed_count'] = $compCnt;
                $r['pending_work_count'] = $pendingWork;
                $r['financial'] = self::getCampaignFinancialBreakdown($cid, $r, $taxCfg);
            }
            return $rows;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminCampaignsSummaryList error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Creator-facing Campaign Preview payload (View button). Excludes internal admin ledger & moderation notes.
     */
    public static function getAdminCampaignPreviewData(int $campaignId): ?array {
        $c = self::getCampaignById($campaignId);
        if (!$c) {
            return null;
        }
        $brand = !empty($c['brand_id']) ? self::getUserById((int)$c['brand_id']) : null;
        $brandName = function_exists('crtDisplayBrandName')
            ? crtDisplayBrandName($brand['name'] ?? ($c['brand_name'] ?? ''))
            : ($brand['name'] ?? ($c['brand_name'] ?? 'Brand Sponsor'));
        $brandAvatar = trim((string)($brand['avatar_url'] ?? ($c['brand_avatar'] ?? '')));

        $startRaw = !empty($c['start_date']) ? (string)$c['start_date'] : (!empty($c['created_at']) ? (string)$c['created_at'] : '');
        $endRaw = !empty($c['end_date']) ? (string)$c['end_date'] : (!empty($c['deadline']) ? (string)$c['deadline'] : '');
        $durationLabel = ($startRaw !== '' && $endRaw !== '')
            ? (date('M d, Y', strtotime($startRaw)) . ' – ' . date('M d, Y', strtotime($endRaw)))
            : (!empty($c['deadline']) ? ('Ends ' . date('M d, Y', strtotime((string)$c['deadline']))) : 'Flexible Schedule');

        $retDays = (int)($c['retention_days'] ?? 0);
        $retHours = (int)($c['retention_hours'] ?? 24);
        $retentionLabel = $retDays > 0 ? "{$retDays} days minimum live retention" : "{$retHours} hours minimum live retention";

        return [
            'id' => (int)$c['id'],
            'title' => (string)($c['title'] ?? ''),
            'brand_name' => $brandName,
            'brand_avatar' => $brandAvatar,
            'brand_industry' => (string)($brand['industry'] ?? ($c['category'] ?? 'Brand Sponsor')),
            'brand_handle' => (string)($brand['handle'] ?? ''),
            'description' => (string)($c['description'] ?? 'No campaign description provided.'),
            'objectives' => trim((string)($c['guidelines'] ?? '')) ?: trim((string)($c['requirements'] ?? 'Deliver authentic branded content matching campaign guidelines.')),
            'requirements' => (string)($c['requirements'] ?? '—'),
            'platform' => ucfirst((string)($c['platform'] ?? 'Multi')),
            'target_audience' => trim((string)($c['target_audience'] ?? '')) ?: ('Creators matching ' . ((string)($c['follower_range'] ?? 'Any'))),
            'category' => (string)($c['category'] ?? 'General'),
            'deliverables_required' => (int)($c['creators_required'] ?? 1) . ' creator collaboration(s) — ' . ((string)($c['deliverable_type'] ?? 'Sponsored Content')),
            'content_format' => (string)($c['deliverable_type'] ?? 'Sponsored Post / Video'),
            'budget_formatted' => formatINR((float)($c['budget'] ?? 0)),
            'deadline' => !empty($c['deadline']) ? date('M d, Y', strtotime((string)$c['deadline'])) : '—',
            'duration' => $durationLabel,
            'retention_requirement' => $retentionLabel,
            'min_followers' => trim((string)($c['min_followers'] ?? '')) ?: (string)($c['follower_range'] ?? 'Any'),
            'engagement_requirement' => trim((string)($c['engagement_requirement'] ?? '')) ?: 'Standard authentic engagement',
            'status' => strtoupper((string)($c['status'] ?? 'APPROVED')),
            'status_label' => str_replace('_', ' ', strtoupper((string)($c['status'] ?? 'APPROVED'))),
        ];
    }

    /**
     * Complete 5-section Admin Details payload (Details button): Sections A through E backed strictly by DB.
     */
    public static function getAdminCampaignFullDetails(int $campaignId): ?array {
        $c = self::getCampaignById($campaignId);
        if (!$c) {
            return null;
        }
        $brand = !empty($c['brand_id']) ? self::getUserById((int)$c['brand_id']) : null;
        $brandName = function_exists('crtDisplayBrandName')
            ? crtDisplayBrandName($brand['name'] ?? ($c['brand_name'] ?? ''))
            : ($brand['name'] ?? ($c['brand_name'] ?? 'Brand Sponsor'));

        $fin = self::getCampaignFinancialBreakdown($campaignId, $c);
        $offers = self::getOffers(null, 'admin', $campaignId);

        $appCreators = [];
        $invCreators = [];
        $seenOfferCreators = [];
        $acceptedCreatorIds = [];
        foreach ($offers as $o) {
            $crid = (int)($o['creator_id'] ?? 0);
            if ($crid <= 0) {
                continue;
            }
            $oType = strtoupper(trim((string)($o['offer_type'] ?? '')));
            if ($oType === '') {
                $oType = 'APPLICATION';
            }
            $oSt = strtoupper(trim((string)($o['status'] ?? 'PENDING')));
            $seenOfferCreators[$crid] = $oSt;
            if ($oSt === 'ACCEPTED') {
                $acceptedCreatorIds[$crid] = true;
            }
            if ($oType === 'APPLICATION') {
                if (!isset($appCreators[$crid])) {
                    $appCreators[$crid] = $oSt;
                }
            } else {
                if (!isset($invCreators[$crid])) {
                    $invCreators[$crid] = $oSt;
                }
            }
        }

        $appsTotal = count($appCreators);
        $appsPending = count(array_filter($appCreators, fn($s) => $s === 'PENDING'));
        $appsAccepted = count(array_filter($appCreators, fn($s) => $s === 'ACCEPTED'));
        $appsRejected = count(array_filter($appCreators, fn($s) => in_array($s, ['REJECTED', 'DECLINED', 'EXPIRED'], true)));

        $invTotal = count($invCreators);
        $invPending = count(array_filter($invCreators, fn($s) => $s === 'PENDING'));
        $invAccepted = count(array_filter($invCreators, fn($s) => $s === 'ACCEPTED'));
        $invRejected = count(array_filter($invCreators, fn($s) => in_array($s, ['REJECTED', 'DECLINED', 'EXPIRED'], true)));

        $cStatus = strtoupper((string)($c['status'] ?? 'APPROVED'));
        $selCrId = (int)($c['selected_creator_id'] ?? 0);
        if (
            $selCrId > 0
            && !isset($seenOfferCreators[$selCrId])
            && !in_array($cStatus, ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'OFFERED', 'REJECTED', 'CANCELLED'], true)
        ) {
            $acceptedCreatorIds[$selCrId] = true;
        }

        $totalAcceptedCollab = count($acceptedCreatorIds);
        $isCompletedCamp = ($cStatus === 'SETTLED');
        $completedCollabs = $isCompletedCamp ? $totalAcceptedCollab : 0;
        $activeCollabs = (!$isCompletedCamp && !in_array($cStatus, ['CANCELLED', 'REJECTED', 'DRAFT'], true)) ? $totalAcceptedCollab : 0;

        $deliverablesWork = [];
        $txList = [];
        $milestones = [];
        $auditRows = [];
        $timeline = [];

        $timeline[] = [
            'at' => (string)($c['created_at'] ?? ''),
            'event' => 'Campaign Created',
            'detail' => "Published by {$brandName} with budget " . formatINR((float)($c['budget'] ?? 0)) . " ({$c['platform']} · {$c['category']}).",
            'badge' => 'navy',
        ];

        if (Database::isConnected()) {
            try {
                $delivRows = Database::query(
                    "SELECT d.*, u.name AS creator_name, u.handle AS creator_handle, u.avatar_url AS creator_avatar, u.platform AS creator_platform
                     FROM deliverables d
                     LEFT JOIN users u ON d.creator_id = u.id
                     WHERE d.campaign_id = ?
                     ORDER BY d.id DESC",
                    [$campaignId]
                ) ?: [];

                foreach ($delivRows as $d) {
                    $did = (int)$d['id'];
                    $vLogs = Database::query(
                        "SELECT check_number, status, http_status_code, response_summary, scheduled_at, executed_at
                         FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                        [$did]
                    ) ?: [];
                    $snaps = Database::query(
                        "SELECT id, checkpoint_label, check_number, capture_status, capture_source, file_name, captured_at
                         FROM content_snapshots WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                        [$did]
                    ) ?: [];
                    $deliverablesWork[] = [
                        'deliverable_id' => $did,
                        'creator_id' => (int)$d['creator_id'],
                        'creator_name' => (string)($d['creator_name'] ?? 'Creator'),
                        'creator_handle' => (string)($d['creator_handle'] ?? ''),
                        'creator_avatar' => (string)($d['creator_avatar'] ?? ''),
                        'assigned_deliverables' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                        'submission_status' => 'Submitted',
                        'content_url' => (string)($d['content_url'] ?? ''),
                        'submitted_at' => !empty($d['submitted_at']) ? date('M d, Y H:i', strtotime((string)$d['submitted_at'])) : '—',
                        'verification_status' => strtoupper((string)($d['status'] ?? 'PENDING')),
                        'link_status' => strtoupper((string)($d['link_status'] ?? 'PENDING')),
                        'capture_status' => strtoupper((string)($d['capture_status'] ?? 'PENDING')),
                        'retention_status' => strtoupper((string)($d['retention_status'] ?? 'PENDING')),
                        'completion_status' => $cStatus === 'SETTLED' ? 'Completed & Settled' : str_replace('_', ' ', strtoupper((string)($d['brand_review_status'] ?? 'PENDING'))),
                        'checks_done' => (int)($d['current_check_count'] ?? 0),
                        'checks_required' => (int)($d['required_check_count'] ?? 3),
                        'checkpoints' => array_map(fn($vl) => [
                            'check_number' => (int)($vl['check_number'] ?? 1),
                            'status' => strtoupper((string)($vl['status'] ?? 'PENDING')),
                            'http_code' => $vl['http_status_code'] ? ('HTTP ' . $vl['http_status_code']) : 'Pending',
                            'summary' => (string)($vl['response_summary'] ?? 'Scheduled check'),
                            'at' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime((string)$vl['executed_at'])) : (!empty($vl['scheduled_at']) ? 'Due ' . date('M d, Y H:i', strtotime((string)$vl['scheduled_at'])) : '—'),
                        ], $vLogs),
                        'snapshots_count' => count(array_filter($snaps, fn($s) => ($s['capture_status'] ?? '') === 'CAPTURED')),
                    ];

                    $revHist = json_decode((string)($d['revision_history'] ?? '[]'), true);
                    if (is_array($revHist) && !empty($revHist)) {
                        foreach ($revHist as $rh) {
                            $rEvt = strtoupper((string)($rh['event'] ?? ''));
                            $rAt = (string)($rh['at'] ?? ($d['submitted_at'] ?? ''));
                            $rUrl = (string)($rh['content_url'] ?? ($d['content_url'] ?? ''));
                            $rNote = (string)($rh['note'] ?? '');
                            $rReason = (string)($rh['rejection_reason'] ?? '');
                            if (in_array($rEvt, ['INITIAL_SUBMIT', 'CREATOR_SUBMITTED', 'CREATOR_RESUBMISSION', 'CREATOR_RESUBMITTED', 'RESUBMISSION'], true)) {
                                $timeline[] = [
                                    'at' => $rAt,
                                    'event' => in_array($rEvt, ['CREATOR_RESUBMISSION', 'CREATOR_RESUBMITTED', 'RESUBMISSION'], true) ? 'Creator Resubmitted Content' : 'Creator Submitted Content',
                                    'detail' => ($d['creator_name'] ?? 'Creator') . ' submitted ' . $rUrl . ($rNote !== '' ? " — Note: {$rNote}" : ''),
                                    'badge' => 'navy',
                                ];
                            } elseif ($rEvt === 'BRAND_APPROVED') {
                                $timeline[] = [
                                    'at' => $rAt,
                                    'event' => 'Brand Approved Content',
                                    'detail' => ($brandName) . " approved {$rUrl}" . ($rNote !== '' ? " ({$rNote})" : ''),
                                    'badge' => 'green',
                                ];
                            } elseif ($rEvt === 'BRAND_REJECTED') {
                                $timeline[] = [
                                    'at' => $rAt,
                                    'event' => 'Brand Rejected Content',
                                    'detail' => ($brandName) . ' rejected deliverable — Reason: ' . ($rReason !== '' ? $rReason : 'Quality/Guideline issue') . ($rNote !== '' ? " ({$rNote})" : ''),
                                    'badge' => 'red',
                                ];
                            } elseif ($rEvt === 'REVISION_REQUESTED') {
                                $timeline[] = [
                                    'at' => $rAt,
                                    'event' => 'Brand Requested Corrections',
                                    'detail' => ($brandName) . ' requested corrections: ' . ($rNote ?: 'See feedback'),
                                    'badge' => 'amber',
                                ];
                            }
                        }
                    } else {
                        $timeline[] = [
                            'at' => (string)($d['submitted_at'] ?? ''),
                            'event' => 'Deliverable Submitted',
                            'detail' => ($d['creator_name'] ?? 'Creator') . ' submitted ' . ($d['content_url'] ?? ''),
                            'badge' => 'navy',
                        ];
                    }
                    foreach ($vLogs as $vl) {
                        if (!empty($vl['executed_at']) && strtoupper((string)($vl['status'] ?? 'PENDING')) !== 'PENDING') {
                            $chkLbl = match ((int)($vl['check_number'] ?? 0)) {
                                1 => 'Hour 1 Check',
                                2 => 'Hour 12 Check',
                                3 => 'Hour 24 Check',
                                default => 'Retention Check #' . (int)($vl['check_number'] ?? 1),
                            };
                            $timeline[] = [
                                'at' => (string)$vl['executed_at'],
                                'event' => "{$chkLbl} ({$vl['status']})",
                                'detail' => (string)($vl['response_summary'] ?? 'Probe completed'),
                                'badge' => strtoupper((string)$vl['status']) === 'VERIFIED' ? 'green' : (strtoupper((string)$vl['status']) === 'FAILED' ? 'red' : 'amber'),
                            ];
                        }
                    }
                    if (strtoupper((string)$c['status']) === 'SETTLED') {
                        $settledAt = !empty($c['updated_at']) ? (string)$c['updated_at'] : (!empty($d['reviewed_at']) ? (string)$d['reviewed_at'] : date('Y-m-d H:i:s'));
                        $timeline[] = [
                            'at' => $settledAt,
                            'event' => 'Final Completion & Escrow Settled',
                            'detail' => 'All verification checkpoints passed and final escrow payout released by Brand.',
                            'badge' => 'green',
                        ];
                    }
                }

                // If creator accepted/assigned but hasn't submitted work yet
                if (empty($deliverablesWork) && !empty($c['selected_creator_id'])) {
                    $assignedCr = self::getUserById((int)$c['selected_creator_id']);
                    if ($assignedCr) {
                        $deliverablesWork[] = [
                            'deliverable_id' => 0,
                            'creator_id' => (int)$assignedCr['id'],
                            'creator_name' => (string)($assignedCr['name'] ?? 'Creator'),
                            'creator_handle' => (string)($assignedCr['handle'] ?? ''),
                            'creator_avatar' => (string)($assignedCr['avatar_url'] ?? ''),
                            'assigned_deliverables' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                            'submission_status' => 'Pending Submission',
                            'content_url' => '',
                            'submitted_at' => '—',
                            'verification_status' => 'NOT_STARTED',
                            'link_status' => 'PENDING',
                            'capture_status' => 'PENDING',
                            'retention_status' => 'PENDING',
                            'completion_status' => 'In Progress',
                            'checks_done' => 0,
                            'checks_required' => 3,
                            'checkpoints' => [],
                            'snapshots_count' => 0,
                        ];
                    }
                }

                foreach ($offers as $o) {
                    $oTypeLbl = strtoupper((string)($o['offer_type'] ?? '')) === 'INVITATION' ? 'Brand Invitation' : 'Creator Application';
                    $timeline[] = [
                        'at' => (string)($o['created_at'] ?? ''),
                        'event' => $oTypeLbl,
                        'detail' => ($o['creator_name'] ?? 'Creator') . ' (' . strtoupper((string)($o['status'] ?? 'PENDING')) . ' · ' . formatINR((float)($o['offered_amount'] ?? $c['budget'])) . ')',
                        'badge' => 'navy',
                    ];
                    if (!empty($o['responded_at']) && in_array(strtoupper((string)($o['status'] ?? '')), ['ACCEPTED', 'REJECTED', 'DECLINED'], true)) {
                        $timeline[] = [
                            'at' => (string)$o['responded_at'],
                            'event' => 'Collaboration ' . ucfirst(strtolower((string)$o['status'])),
                            'detail' => ($o['creator_name'] ?? 'Creator') . ' ' . strtolower((string)$o['status']) . '.',
                            'badge' => strtoupper((string)$o['status']) === 'ACCEPTED' ? 'green' : 'red',
                        ];
                    }
                }

                $txList = Database::query(
                    "SELECT * FROM escrow_transactions WHERE campaign_id = ? ORDER BY id DESC",
                    [$campaignId]
                ) ?: [];
                foreach ($txList as $tx) {
                    $tType = strtoupper((string)($tx['transaction_type'] ?? ''));
                    $lbl = match ($tType) {
                        'DEPOSIT_SIMULATED' => 'Escrow Deposit Confirmed',
                        'RELEASE_SIMULATED' => 'Payout Released',
                        'REFUND_SIMULATED' => 'Escrow Refunded',
                        'PAYMENT_FAILED' => 'Payment Failed',
                        default => str_replace('_', ' ', $tType),
                    };
                    $timeline[] = [
                        'at' => (string)($tx['created_at'] ?? ''),
                        'event' => $lbl,
                        'detail' => formatINR((float)($tx['amount'] ?? 0)) . ' · Ref ' . ($tx['reference_code'] ?? '—') . (!empty($tx['notes']) ? ' (' . $tx['notes'] . ')' : ''),
                        'badge' => $tType === 'RELEASE_SIMULATED' ? 'green' : ($tType === 'REFUND_SIMULATED' || $tType === 'PAYMENT_FAILED' ? 'red' : 'gold'),
                    ];
                }

                $milestones = Database::query(
                    "SELECT milestone_order, title, condition_label, percentage, amount, status, released_at FROM campaign_milestones WHERE campaign_id = ? ORDER BY milestone_order ASC",
                    [$campaignId]
                ) ?: [];

                $auditRows = Database::query(
                    "SELECT al.action, al.old_value, al.new_value, al.created_at, u.name AS actor_name
                     FROM audit_logs al
                     LEFT JOIN users u ON al.user_id = u.id
                     WHERE al.entity_type = 'campaign' AND al.entity_id = ?
                     ORDER BY al.id DESC LIMIT 20",
                    [$campaignId]
                ) ?: [];
                foreach ($auditRows as $al) {
                    $act = strtoupper((string)($al['action'] ?? ''));
                    if ($act === 'CAMPAIGN_PUBLISHED') continue;
                    $timeline[] = [
                        'at' => (string)($al['created_at'] ?? ''),
                        'event' => str_replace('_', ' ', ucwords(strtolower($act), '_')),
                        'detail' => trim(($al['new_value'] ?? '') . (!empty($al['actor_name']) ? " — by {$al['actor_name']}" : '')),
                        'badge' => (str_contains($act, 'SUSPEND') || str_contains($act, 'FLAG') || str_contains($act, 'CANCEL') || str_contains($act, 'REJECT')) ? 'red' : 'navy',
                    ];
                }
            } catch (Throwable $e) {
                error_log('[CreatorTrust] getAdminCampaignFullDetails error: ' . $e->getMessage());
            }
        }

        usort($timeline, static function ($a, $b) {
            return strcmp((string)($b['at'] ?? ''), (string)($a['at'] ?? ''));
        });
        $timelineFormatted = array_map(static function ($item) {
            return [
                'timestamp' => !empty($item['at']) ? date('M d, Y H:i', strtotime((string)$item['at'])) : '—',
                'event' => (string)$item['event'],
                'detail' => (string)$item['detail'],
                'badge' => (string)$item['badge'],
            ];
        }, $timeline);

        return [
            'campaign_info' => [
                'id' => (int)$c['id'],
                'title' => (string)($c['title'] ?? ''),
                'brand_id' => (int)($c['brand_id'] ?? 0),
                'brand_name' => $brandName,
                'brand_email' => (string)($brand['email'] ?? ''),
                'brand_handle' => (string)($brand['handle'] ?? ''),
                'brand_avatar' => (string)($brand['avatar_url'] ?? ''),
                'created_at' => !empty($c['created_at']) ? date('M d, Y H:i', strtotime((string)$c['created_at'])) : '—',
                'updated_at' => !empty($c['updated_at']) ? date('M d, Y H:i', strtotime((string)$c['updated_at'])) : '—',
                'description' => (string)($c['description'] ?? 'No campaign description recorded.'),
                'category' => (string)($c['category'] ?? 'General'),
                'platform' => ucfirst((string)($c['platform'] ?? 'Multi')),
                'deliverable_type' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                'status' => $cStatus,
                'status_label' => str_replace('_', ' ', $cStatus),
                'admin_notes' => (string)($c['admin_notes'] ?? ''),
            ],
            'financial_info' => array_merge($fin, [
                'total_budget_formatted' => formatINR($fin['total_budget']),
                'platform_fee_formatted' => formatINR($fin['platform_fee_amount']),
                'platform_revenue_earned_formatted' => formatINR($fin['platform_revenue_earned']),
                'gst_formatted' => formatINR($fin['gst_amount']),
                'creator_payout_formatted' => formatINR($fin['creator_payout']),
                'brand_funded_formatted' => formatINR($fin['brand_funded_amount']),
                'escrow_held_formatted' => formatINR($fin['escrow_held']),
                'escrow_released_formatted' => formatINR($fin['escrow_released']),
                'refunds_formatted' => formatINR($fin['refunds_amount']),
                'remaining_balance_formatted' => formatINR($fin['remaining_balance']),
                'milestones' => $milestones,
            ]),
            'application_stats' => [
                'total_applications' => $appsTotal,
                'pending_applications' => $appsPending,
                'accepted_applications' => $appsAccepted,
                'rejected_applications' => $appsRejected,
                'invitations_sent' => $invTotal,
                'accepted_invitations' => $invAccepted,
                'pending_invitations' => $invPending,
                'rejected_invitations' => $invRejected,
                'total_accepted_collaborators' => $totalAcceptedCollab,
                'active_collaborations' => $activeCollabs,
                'completed_collaborations' => $completedCollabs,
            ],
            'deliverables_work' => $deliverablesWork,
            'activity_history' => $timelineFormatted,
        ];
    }

    /**
     * Campaign-specific Collaborations list for Collabs modal without duplicate records.
     */
    public static function getAdminCampaignCollaborations(int $campaignId): ?array {
        $c = self::getCampaignById($campaignId);
        if (!$c) {
            return null;
        }
        $brandName = function_exists('crtDisplayBrandName')
            ? crtDisplayBrandName($c['brand_name'] ?? '')
            : ($c['brand_name'] ?? 'Brand Sponsor');
        $fin = self::getCampaignFinancialBreakdown($campaignId, $c);
        $cStatus = strtoupper((string)($c['status'] ?? 'APPROVED'));
        $collabs = [];
        $seenCreatorIds = [];

        if (Database::isConnected()) {
            try {
                $offers = Database::query(
                    "SELECT co.*, u.name AS creator_name, u.email AS creator_email, u.handle AS creator_handle, u.platform AS creator_platform, u.avatar_url AS creator_avatar, u.followers_count, u.engagement_rate
                     FROM campaign_offers co
                     INNER JOIN users u ON co.creator_id = u.id
                     WHERE co.campaign_id = ?
                     ORDER BY FIELD(co.status,'ACCEPTED','PENDING','DECLINED','REJECTED','EXPIRED'), co.id DESC",
                    [$campaignId]
                ) ?: [];

                foreach ($offers as $o) {
                    $crid = (int)$o['creator_id'];
                    if (isset($seenCreatorIds[$crid])) {
                        continue;
                    }
                    $seenCreatorIds[$crid] = true;

                    $deliv = Database::fetch(
                        "SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1",
                        [$campaignId, $crid]
                    );
                    $oSt = strtoupper((string)($o['status'] ?? 'PENDING'));
                    $oType = strtoupper((string)($o['offer_type'] ?? 'APPLICATION'));
                    $isAssigned = ($oSt === 'ACCEPTED' || (int)($c['selected_creator_id'] ?? 0) === $crid);

                    if ($isAssigned) {
                        $collabSt = match ($cStatus) {
                            'SETTLED' => 'Settled',
                            'READY_FOR_RELEASE' => 'Ready For Release',
                            'VERIFYING', 'REVIEW_REQUIRED' => ($cStatus === 'REVIEW_REQUIRED' ? 'Under Review' : 'Verifying'),
                            'CONTENT_SUBMITTED' => 'Content Submitted',
                            'FUNDS_HELD' => 'Funds Held',
                            'ACCEPTED', 'AWAITING_PAYMENT' => 'Accepted – Awaiting Deposit',
                            'CANCELLED' => 'Cancelled',
                            default => 'Accepted',
                        };
                        $paySt = $fin['payment_status'];
                    } else {
                        $collabSt = ($oType === 'INVITATION' ? 'Invitation ' : 'Application ') . ucfirst(strtolower($oSt));
                        $paySt = 'Not Required';
                    }

                    $collabs[] = [
                        'creator_id' => $crid,
                        'creator_name' => (string)($o['creator_name'] ?? 'Creator'),
                        'creator_email' => (string)($o['creator_email'] ?? ''),
                        'creator_handle' => (string)($o['creator_handle'] ?? '—'),
                        'creator_platform' => ucfirst((string)($o['creator_platform'] ?? ($c['platform'] ?? 'Multi'))),
                        'creator_avatar' => (string)($o['creator_avatar'] ?? ''),
                        'followers_count' => (int)($o['followers_count'] ?? 0),
                        'engagement_rate' => $o['engagement_rate'] !== null ? number_format((float)$o['engagement_rate'], 1) . '%' : '—',
                        'offer_type' => $oType,
                        'collaboration_status' => $collabSt,
                        'agreed_payout' => formatINR((float)($o['offered_amount'] ?? $c['budget'] ?? 0)),
                        'deliverables_assigned' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                        'submitted_work' => $deliv ? 'Submitted' : 'Pending',
                        'content_url' => (string)($deliv['content_url'] ?? ''),
                        'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime((string)$deliv['submitted_at'])) : '—',
                        'verification_progress' => $deliv ? ((int)($deliv['current_check_count'] ?? 0) . '/' . (int)($deliv['required_check_count'] ?? 3) . ' (' . strtoupper((string)($deliv['status'] ?? 'PENDING')) . ')') : 'Not Started',
                        'retention_status' => $deliv ? strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) : 'PENDING',
                        'brand_review_status' => $deliv ? str_replace('_', ' ', strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'))) : 'PENDING',
                        'payment_status' => $paySt,
                    ];
                }

                // Fallback if campaign has selected_creator_id without a campaign_offers row
                if (!empty($c['selected_creator_id']) && !isset($seenCreatorIds[(int)$c['selected_creator_id']])) {
                    $crid = (int)$c['selected_creator_id'];
                    $cr = self::getUserById($crid);
                    $deliv = Database::fetch(
                        "SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1",
                        [$campaignId, $crid]
                    );
                    if ($cr) {
                        $collabs[] = [
                            'creator_id' => $crid,
                            'creator_name' => (string)($cr['name'] ?? 'Creator'),
                            'creator_email' => (string)($cr['email'] ?? ''),
                            'creator_handle' => (string)($cr['handle'] ?? '—'),
                            'creator_platform' => ucfirst((string)($cr['platform'] ?? ($c['platform'] ?? 'Multi'))),
                            'creator_avatar' => (string)($cr['avatar_url'] ?? ''),
                            'followers_count' => (int)($cr['followers_count'] ?? 0),
                            'engagement_rate' => $cr['engagement_rate'] !== null ? number_format((float)$cr['engagement_rate'], 1) . '%' : '—',
                            'offer_type' => 'ASSIGNED',
                            'collaboration_status' => str_replace('_', ' ', $cStatus),
                            'agreed_payout' => formatINR((float)($c['budget'] ?? 0)),
                            'deliverables_assigned' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                            'submitted_work' => $deliv ? 'Submitted' : 'Pending',
                            'content_url' => (string)($deliv['content_url'] ?? ''),
                            'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime((string)$deliv['submitted_at'])) : '—',
                            'verification_progress' => $deliv ? ((int)($deliv['current_check_count'] ?? 0) . '/' . (int)($deliv['required_check_count'] ?? 3) . ' (' . strtoupper((string)($deliv['status'] ?? 'PENDING')) . ')') : 'Not Started',
                            'retention_status' => $deliv ? strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) : 'PENDING',
                            'brand_review_status' => $deliv ? str_replace('_', ' ', strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'))) : 'PENDING',
                            'payment_status' => $fin['payment_status'],
                        ];
                    }
                }
            } catch (Throwable $e) {
                error_log('[CreatorTrust] getAdminCampaignCollaborations error: ' . $e->getMessage());
            }
        }

        return [
            'campaign_id' => $campaignId,
            'campaign_title' => (string)($c['title'] ?? ''),
            'brand_name' => $brandName,
            'campaign_status' => str_replace('_', ' ', $cStatus),
            'collaborations' => $collabs,
        ];
    }

    /**
     * Safely reactivate a suspended/flagged REVIEW_REQUIRED or PENDING_APPROVAL campaign
     * back to the true underlying workflow state in MySQL without overwriting escrow or deliverables.
     */
    public static function reactivateCampaign(int $campaignId, int $adminId, string $notes = ''): bool {
        if (!Database::isConnected() || $campaignId <= 0) {
            return false;
        }
        $pdo = Database::getConnection();
        try {
            if ($pdo && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
            $c = Database::fetch("SELECT * FROM campaigns WHERE id = ? LIMIT 1 FOR UPDATE", [$campaignId]);
            if (!$c) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return false;
            }
            $curSt = strtoupper((string)($c['status'] ?? ''));
            if (!in_array($curSt, ['REVIEW_REQUIRED', 'PENDING_APPROVAL', 'CHANGES_REQUESTED'], true)) {
                if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
                return false;
            }

            $settled = Database::fetch("SELECT id FROM settlements WHERE campaign_id = ? LIMIT 1", [$campaignId]);
            $deliv = Database::fetch("SELECT status, retention_status, brand_review_status FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1", [$campaignId]);
            $held = Database::fetch("SELECT id FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD' LIMIT 1", [$campaignId]);
            $pendingMs = Database::fetch("SELECT id FROM campaign_milestones WHERE campaign_id = ? AND status IN ('PENDING','ELIGIBLE','PENDING_PAYOUT') LIMIT 1", [$campaignId]);
            $accOffer = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND status = 'ACCEPTED' LIMIT 1", [$campaignId]);
            $pendOffer = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND status = 'PENDING' LIMIT 1", [$campaignId]);

            $restoredStatus = 'APPROVED';
            if ($settled && !$held && !$pendingMs) {
                $restoredStatus = 'SETTLED';
            } elseif ($deliv) {
                if (strtoupper((string)($deliv['brand_review_status'] ?? '')) === 'APPROVED' && strtoupper((string)($deliv['retention_status'] ?? '')) === 'RETAINED') {
                    $restoredStatus = 'READY_FOR_RELEASE';
                } elseif (strtoupper((string)($deliv['status'] ?? '')) === 'VERIFIED') {
                    $restoredStatus = 'VERIFYING';
                } else {
                    $restoredStatus = 'CONTENT_SUBMITTED';
                }
            } elseif ($held) {
                $restoredStatus = 'FUNDS_HELD';
            } elseif ($accOffer || !empty($c['selected_creator_id'])) {
                $restoredStatus = 'AWAITING_PAYMENT';
            } elseif ($pendOffer) {
                $restoredStatus = 'OFFERED';
            }

            $cleanNote = trim($notes) !== '' ? trim($notes) : "Reactivated by Admin #{$adminId} to {$restoredStatus}.";
            Database::execute("UPDATE campaigns SET status = ?, admin_notes = ? WHERE id = ?", [$restoredStatus, $cleanNote, $campaignId]);
            Database::execute(
                "INSERT INTO audit_logs (entity_type, entity_id, action, old_value, new_value, user_id, ip_address)
                 VALUES ('campaign', ?, 'CAMPAIGN_REACTIVATED', ?, ?, ?, ?)",
                [$campaignId, $curSt, "Restored to {$restoredStatus}: {$cleanNote}", $adminId, self::getClientIp()]
            );

            if ($pdo && $pdo->inTransaction()) {
                $pdo->commit();
            }

            self::insertNotificationSafe(
                (int)$c['brand_id'],
                'Campaign Reactivated',
                "Your campaign \"{$c['title']}\" has been reactivated by Admin (Status: " . str_replace('_', ' ', $restoredStatus) . ").",
                'campaign',
                "campaigns/view.php?id={$campaignId}",
                $campaignId
            );
            return true;
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            error_log('[CreatorTrust] reactivateCampaign error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Ensure admin_reports table exists in live MySQL without disrupting existing records.
     */
    public static function ensureAdminReportsTable(): void {
        static $checked = false;
        if ($checked || !Database::isConnected()) {
            return;
        }
        $checked = true;
        try {
            Database::execute(
                "CREATE TABLE IF NOT EXISTS admin_reports (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    entity_type ENUM('campaign', 'brand') NOT NULL,
                    campaign_id INT UNSIGNED NULL,
                    brand_user_id INT UNSIGNED NULL,
                    reported_by_admin_id INT UNSIGNED NOT NULL,
                    reason VARCHAR(140) NOT NULL,
                    explanation TEXT NULL,
                    evidence_file VARCHAR(255) NULL,
                    review_status ENUM('OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED') NOT NULL DEFAULT 'OPEN',
                    admin_resolution_notes TEXT NULL,
                    reviewed_by_admin_id INT UNSIGNED NULL,
                    reviewed_at TIMESTAMP NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
                    FOREIGN KEY (brand_user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (reported_by_admin_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (reviewed_by_admin_id) REFERENCES users(id) ON DELETE SET NULL,
                    INDEX idx_adm_rep_entity (entity_type, campaign_id, brand_user_id),
                    INDEX idx_adm_rep_status (review_status, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            error_log('[CreatorTrust] ensureAdminReportsTable error: ' . $e->getMessage());
        }
    }

    /**
     * Standard list of report reasons shared between Campaign & Brand report modals.
     */
    public static function getAdminReportReasons(): array {
        return [
            'Misleading campaign information',
            'Inappropriate or prohibited content',
            'Fraudulent or suspicious activity',
            'Incorrect budget or payment information',
            'Violation of platform policies',
            'Other',
        ];
    }

    /**
     * Submit an Admin report for a campaign or brand account without auto-suspending/deleting.
     */
    public static function submitAdminReport(array $payload, int $adminId): array {
        if (!Database::isConnected() || $adminId <= 0) {
            return ['success' => false, 'error' => 'Authenticated database session required.'];
        }
        self::ensureAdminReportsTable();

        $entityType = strtolower(trim((string)($payload['entity_type'] ?? '')));
        $reason = trim((string)($payload['reason'] ?? ''));
        $explanation = trim((string)($payload['explanation'] ?? ''));
        $evidenceFile = trim((string)($payload['evidence_file'] ?? '')) ?: null;

        if (!in_array($entityType, ['campaign', 'brand'], true)) {
            return ['success' => false, 'error' => 'Invalid report entity type.'];
        }
        if ($reason === '') {
            return ['success' => false, 'error' => 'Please select a report reason before submitting.'];
        }

        $campaignId = null;
        $brandUserId = null;
        $auditEntityType = 'campaign';
        $auditEntityId = 0;

        if ($entityType === 'campaign') {
            $cid = (int)($payload['campaign_id'] ?? 0);
            $c = ($cid > 0) ? self::getCampaignById($cid) : null;
            if (!$c) {
                return ['success' => false, 'error' => 'Reported campaign record not found.'];
            }
            $campaignId = $cid;
            $brandUserId = !empty($c['brand_id']) ? (int)$c['brand_id'] : null;
            $auditEntityType = 'campaign';
            $auditEntityId = $cid;
        } else {
            $bid = (int)($payload['brand_user_id'] ?? 0);
            $b = ($bid > 0) ? self::getUserById($bid) : null;
            if (!$b || strtolower((string)($b['role'] ?? '')) !== 'brand') {
                return ['success' => false, 'error' => 'Reported brand account not found.'];
            }
            $brandUserId = $bid;
            $auditEntityType = 'user';
            $auditEntityId = $bid;
        }

        try {
            Database::execute(
                "INSERT INTO admin_reports
                    (entity_type, campaign_id, brand_user_id, reported_by_admin_id, reason, explanation, evidence_file, review_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'OPEN')",
                [
                    $entityType,
                    $campaignId,
                    $brandUserId,
                    $adminId,
                    mb_substr($reason, 0, 140),
                    $explanation !== '' ? $explanation : null,
                    $evidenceFile,
                ]
            );
            $reportId = (int)Database::lastInsertId();
            $auditAction = $entityType === 'campaign' ? 'CAMPAIGN_REPORT_SUBMITTED' : 'BRAND_REPORT_SUBMITTED';
            $auditDetail = "Report #RPT-{$reportId}: {$reason}" . ($explanation !== '' ? " — {$explanation}" : '');
            self::addAuditLog($auditEntityType, $auditEntityId, $auditAction, mb_substr($auditDetail, 0, 240), $adminId);

            return [
                'success' => true,
                'report_id' => $reportId,
                'entity_type' => $entityType,
                'campaign_id' => $campaignId,
                'brand_user_id' => $brandUserId,
                'review_status' => 'OPEN',
            ];
        } catch (Throwable $e) {
            error_log('[CreatorTrust] submitAdminReport error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Failed to save report in database.'];
        }
    }

    /**
     * Update review status of a submitted Admin report cleanly with audit trail.
     */
    public static function updateAdminReportStatus(int $reportId, string $reviewStatus, int $adminId, string $notes = ''): bool {
        if (!Database::isConnected() || $reportId <= 0 || $adminId <= 0) {
            return false;
        }
        self::ensureAdminReportsTable();
        $st = strtoupper(trim($reviewStatus));
        if (!in_array($st, ['OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'], true)) {
            return false;
        }
        $rep = Database::fetch("SELECT * FROM admin_reports WHERE id = ? LIMIT 1", [$reportId]);
        if (!$rep) {
            return false;
        }
        try {
            Database::execute(
                "UPDATE admin_reports
                 SET review_status = ?, admin_resolution_notes = ?, reviewed_by_admin_id = ?, reviewed_at = NOW()
                 WHERE id = ?",
                [$st, trim($notes) !== '' ? trim($notes) : ($rep['admin_resolution_notes'] ?? null), $adminId, $reportId]
            );
            $aType = ($rep['entity_type'] ?? '') === 'brand' ? 'user' : 'campaign';
            $aId = ($rep['entity_type'] ?? '') === 'brand' ? (int)($rep['brand_user_id'] ?? 0) : (int)($rep['campaign_id'] ?? 0);
            self::addAuditLog(
                $aType,
                max(1, $aId),
                'REPORT_STATUS_UPDATED',
                "Report #RPT-{$reportId} -> {$st}" . (trim($notes) !== '' ? ': ' . trim($notes) : ''),
                $adminId
            );
            return true;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] updateAdminReportStatus error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetch submitted campaign & brand reports for the Admin Reports section or entity detail view.
     */
    public static function getAdminReportsList(?string $entityType = null, ?string $reviewStatus = null, ?int $campaignId = null, ?int $brandId = null): array {
        if (!Database::isConnected()) {
            return [];
        }
        self::ensureAdminReportsTable();
        $where = ['1=1'];
        $params = [];
        if ($entityType !== null && in_array(strtolower($entityType), ['campaign', 'brand'], true)) {
            $where[] = 'ar.entity_type = ?';
            $params[] = strtolower($entityType);
        }
        if ($reviewStatus !== null && in_array(strtoupper($reviewStatus), ['OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'], true)) {
            $where[] = 'ar.review_status = ?';
            $params[] = strtoupper($reviewStatus);
        }
        if ($campaignId !== null && $campaignId > 0) {
            $where[] = 'ar.campaign_id = ?';
            $params[] = $campaignId;
        }
        if ($brandId !== null && $brandId > 0) {
            $where[] = 'ar.brand_user_id = ?';
            $params[] = $brandId;
        }

        try {
            $rows = Database::query(
                "SELECT ar.*,
                        c.title AS campaign_title,
                        c.status AS campaign_status,
                        b.name AS brand_name,
                        b.email AS brand_email,
                        b.status AS brand_status,
                        adm.name AS admin_name,
                        rev.name AS reviewer_name
                 FROM admin_reports ar
                 LEFT JOIN campaigns c ON ar.campaign_id = c.id
                 LEFT JOIN users b ON ar.brand_user_id = b.id
                 LEFT JOIN users adm ON ar.reported_by_admin_id = adm.id
                 LEFT JOIN users rev ON ar.reviewed_by_admin_id = rev.id
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY FIELD(ar.review_status, 'OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'), ar.id DESC",
                $params
            ) ?: [];
            foreach ($rows as &$r) {
                if (!empty($r['brand_name']) && function_exists('crtDisplayBrandName')) {
                    $r['brand_name'] = crtDisplayBrandName($r['brand_name']);
                }
            }
            return $rows;
        } catch (Throwable $e) {
            error_log('[CreatorTrust] getAdminReportsList error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Full structured Campaign Details payload (Sections A–E) for dedicated Admin Campaign Details page.
     */
    public static function getAdminCampaignDetailPageData(int $campaignId): ?array {
        $base = self::getAdminCampaignFullDetails($campaignId);
        if (!$base) {
            return null;
        }
        $c = self::getCampaignById($campaignId);
        if (!$c) {
            return null;
        }
        $brandId = (int)($c['brand_id'] ?? 0);
        $brand = $brandId > 0 ? self::getUserById($brandId) : null;

        $startRaw = !empty($c['start_date']) ? (string)$c['start_date'] : (!empty($c['created_at']) ? (string)$c['created_at'] : '');
        $endRaw = !empty($c['end_date']) ? (string)$c['end_date'] : (!empty($c['deadline']) ? (string)$c['deadline'] : '');
        $durationLabel = ($startRaw !== '' && $endRaw !== '')
            ? (date('M d, Y', strtotime($startRaw)) . ' – ' . date('M d, Y', strtotime($endRaw)))
            : (!empty($c['deadline']) ? ('Ends ' . date('M d, Y', strtotime((string)$c['deadline']))) : 'Flexible Schedule');

        $retDays = (int)($c['retention_days'] ?? 0);
        $retHours = (int)($c['retention_hours'] ?? 24);
        $retentionLabel = $retDays > 0 ? "{$retDays} days minimum live retention" : "{$retHours} hours minimum live retention";

        $overview = array_merge($base['campaign_info'], [
            'objectives' => trim((string)($c['guidelines'] ?? '')) ?: 'Deliver authentic sponsored content aligned with brand brief and FTC/ASCI disclosure guidelines.',
            'target_audience' => trim((string)($c['target_audience'] ?? '')) ?: ('Creators matching ' . ((string)($c['follower_range'] ?? 'Any'))),
            'deadline' => !empty($c['deadline']) ? date('M d, Y', strtotime((string)$c['deadline'])) : '—',
            'duration' => $durationLabel,
            'brand_industry' => (string)($brand['industry'] ?? ''),
            'brand_website' => (string)($brand['website'] ?? ''),
        ]);

        $requirements = [
            'deliverables_required' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
            'content_format' => (string)($c['deliverable_type'] ?? 'Sponsored Post / Video'),
            'creator_slots' => max(1, (int)($c['creators_required'] ?? 1)),
            'platform' => ucfirst((string)($c['platform'] ?? 'Multi')),
            'retention_requirement' => $retentionLabel,
            'min_followers' => trim((string)($c['min_followers'] ?? '')) ?: (string)($c['follower_range'] ?? 'Any'),
            'engagement_requirement' => trim((string)($c['engagement_requirement'] ?? '')) ?: 'Authentic audience engagement',
            'additional_instructions' => trim((string)($c['requirements'] ?? '')) ?: 'No additional technical restrictions specified.',
            'preferred_payment_method' => str_replace('_', ' ', (string)($c['preferred_payment_method'] ?? 'SIMULATED_ESCROW')),
        ];

        $acceptedCollaborations = [];
        $pendingApplications = [];
        $seenCreatorIds = [];
        $fin = $base['financial_info'];
        $cStatus = strtoupper((string)($c['status'] ?? 'APPROVED'));

        $offers = self::getOffers(null, 'admin', $campaignId);
        foreach ($offers as $o) {
            $crid = (int)$o['creator_id'];
            if (isset($seenCreatorIds[$crid])) {
                continue;
            }
            $seenCreatorIds[$crid] = true;

            $crUser = self::getUserById($crid) ?: [];
            $oSt = strtoupper(trim((string)($o['status'] ?? 'PENDING')));
            $oType = strtoupper(trim((string)($o['offer_type'] ?? '')));
            if ($oType === '') {
                $oType = 'APPLICATION';
            }
            $isAccepted = ($oSt === 'ACCEPTED');

            $deliv = Database::isConnected()
                ? Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$campaignId, $crid])
                : null;
            $vLogs = [];
            if ($deliv && Database::isConnected()) {
                $vLogs = Database::query(
                    "SELECT check_number, status, http_status_code, response_summary, scheduled_at, executed_at
                     FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                    [(int)$deliv['id']]
                ) ?: [];
            }

            $entry = [
                'creator_id' => $crid,
                'creator_name' => (string)($o['creator_name'] ?? ($crUser['name'] ?? 'Creator')),
                'creator_email' => (string)($crUser['email'] ?? ($o['creator_email'] ?? '')),
                'creator_handle' => (string)($crUser['handle'] ?? ($o['creator_handle'] ?? '—')),
                'creator_platform' => ucfirst((string)($crUser['platform'] ?? ($c['platform'] ?? 'Multi'))),
                'creator_avatar' => (string)($crUser['avatar_url'] ?? ''),
                'offer_type' => $oType,
                'application_status' => $oSt,
                'applied_at' => !empty($o['created_at']) ? date('M d, Y H:i', strtotime((string)$o['created_at'])) : '—',
                'accepted_at' => !empty($o['responded_at']) ? date('M d, Y H:i', strtotime((string)$o['responded_at'])) : '—',
                'agreed_payout' => formatINR((float)($o['offered_amount'] ?? $c['budget'] ?? 0)),
                'pitch_message' => (string)($o['message'] ?? ''),
                'assigned_deliverables' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                'submission_status' => $deliv ? 'Submitted' : ($isAccepted ? 'Pending Submission' : 'Not Assigned'),
                'content_url' => (string)($deliv['content_url'] ?? ''),
                'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime((string)$deliv['submitted_at'])) : '—',
                'verification_status' => $deliv ? strtoupper((string)($deliv['status'] ?? 'PENDING')) : 'NOT_STARTED',
                'retention_status' => $deliv ? strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) : 'PENDING',
                'retention_progress' => $deliv
                    ? ((int)($deliv['current_check_count'] ?? 0) . '/' . (int)($deliv['required_check_count'] ?? 3) . ' (' . strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) . ')')
                    : 'Not Started',
                'retention_checkpoints' => $vLogs,
                'checks_done' => $deliv ? (int)($deliv['current_check_count'] ?? 0) : 0,
                'checks_required' => $deliv ? (int)($deliv['required_check_count'] ?? 3) : 3,
                'completion_status' => $deliv
                    ? ($cStatus === 'SETTLED' ? 'Completed & Settled' : str_replace('_', ' ', strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'))))
                    : ($isAccepted ? str_replace('_', ' ', $cStatus) : ucfirst(strtolower($oSt))),
                'payment_status' => $isAccepted ? (string)($fin['payment_status'] ?? 'Awaiting Funding') : 'Not Required',
            ];

            if ($isAccepted) {
                $acceptedCollaborations[] = $entry;
            } else {
                $pendingApplications[] = $entry;
            }
        }

        $selCrId = (int)($c['selected_creator_id'] ?? 0);
        if (
            $selCrId > 0
            && !isset($seenCreatorIds[$selCrId])
            && !in_array($cStatus, ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'OFFERED', 'REJECTED', 'CANCELLED'], true)
        ) {
            $crid = $selCrId;
            $crUser = self::getUserById($crid);
            if ($crUser) {
                $deliv = Database::isConnected()
                    ? Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$campaignId, $crid])
                    : null;
                $vLogs = ($deliv && Database::isConnected())
                    ? (Database::query(
                        "SELECT check_number, status, http_status_code, response_summary, scheduled_at, executed_at
                         FROM verification_logs WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                        [(int)$deliv['id']]
                    ) ?: [])
                    : [];
                $acceptedCollaborations[] = [
                    'creator_id' => $crid,
                    'creator_name' => (string)($crUser['name'] ?? 'Creator'),
                    'creator_email' => (string)($crUser['email'] ?? ''),
                    'creator_handle' => (string)($crUser['handle'] ?? '—'),
                    'creator_platform' => ucfirst((string)($crUser['platform'] ?? ($c['platform'] ?? 'Multi'))),
                    'creator_avatar' => (string)($crUser['avatar_url'] ?? ''),
                    'offer_type' => 'ASSIGNED',
                    'application_status' => 'ACCEPTED',
                    'applied_at' => !empty($c['created_at']) ? date('M d, Y H:i', strtotime((string)$c['created_at'])) : '—',
                    'accepted_at' => !empty($c['updated_at']) ? date('M d, Y H:i', strtotime((string)$c['updated_at'])) : '—',
                    'agreed_payout' => formatINR((float)($c['budget'] ?? 0)),
                    'pitch_message' => '',
                    'assigned_deliverables' => (string)($c['deliverable_type'] ?? 'Sponsored Content'),
                    'submission_status' => $deliv ? 'Submitted' : 'Pending Submission',
                    'content_url' => (string)($deliv['content_url'] ?? ''),
                    'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime((string)$deliv['submitted_at'])) : '—',
                    'verification_status' => $deliv ? strtoupper((string)($deliv['status'] ?? 'PENDING')) : 'NOT_STARTED',
                    'retention_status' => $deliv ? strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) : 'PENDING',
                    'retention_progress' => $deliv
                        ? ((int)($deliv['current_check_count'] ?? 0) . '/' . (int)($deliv['required_check_count'] ?? 3) . ' (' . strtoupper((string)($deliv['retention_status'] ?? 'PENDING')) . ')')
                        : 'Not Started',
                    'retention_checkpoints' => $vLogs,
                    'checks_done' => $deliv ? (int)($deliv['current_check_count'] ?? 0) : 0,
                    'checks_required' => $deliv ? (int)($deliv['required_check_count'] ?? 3) : 3,
                    'completion_status' => $deliv
                        ? ($cStatus === 'SETTLED' ? 'Completed & Settled' : str_replace('_', ' ', strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING'))))
                        : str_replace('_', ' ', $cStatus),
                    'payment_status' => (string)($fin['payment_status'] ?? 'Awaiting Funding'),
                ];
            }
        }

        $reports = self::getAdminReportsList('campaign', null, $campaignId, null);
        $timeline = $base['activity_history'];
        foreach ($reports as $rep) {
            $timeline[] = [
                'timestamp' => !empty($rep['created_at']) ? date('M d, Y H:i', strtotime((string)$rep['created_at'])) : '—',
                'event' => "Admin Report Submitted (#RPT-{$rep['id']})",
                'detail' => ($rep['reason'] ?? 'Policy report') . (!empty($rep['admin_name']) ? " — by {$rep['admin_name']}" : '') . ' [' . ($rep['review_status'] ?? 'OPEN') . ']',
                'badge' => 'amber',
            ];
        }

        return [
            'overview' => $overview,
            'requirements' => $requirements,
            'financial' => $fin,
            'application_stats' => $base['application_stats'],
            'accepted_collaborations' => $acceptedCollaborations,
            'pending_applications' => $pendingApplications,
            'timeline' => $timeline,
            'reports' => $reports,
        ];
    }

    /**
     * Comprehensive Brand Profile dataset (Brand Info, Stats, Campaign History, Collaboration & Financial Summary).
     */
    public static function getAdminBrandProfileData(int $brandId): ?array {
        $brand = self::getUserById($brandId);
        if (!$brand || strtolower((string)($brand['role'] ?? '')) !== 'brand') {
            return null;
        }
        $brandName = function_exists('crtDisplayBrandName')
            ? crtDisplayBrandName($brand['name'] ?? '')
            : ($brand['name'] ?? 'Brand Sponsor');

        $taxCfg = PaymentGatewayService::getPlatformTaxSettings();
        $campaigns = Database::isConnected()
            ? (Database::query("SELECT * FROM campaigns WHERE brand_id = ? ORDER BY id DESC", [$brandId]) ?: [])
            : [];

        $stats = [
            'total_campaigns' => count($campaigns),
            'active_campaigns' => 0,
            'completed_campaigns' => 0,
            'pending_campaigns' => 0,
            'flagged_campaigns' => 0,
        ];
        $history = [];
        $collabTotals = ['total' => 0, 'completed' => 0, 'pending' => 0];
        $finTotals = ['funded' => 0.0, 'released' => 0.0, 'held' => 0.0, 'refunded' => 0.0];

        foreach ($campaigns as $c) {
            $cid = (int)$c['id'];
            $st = strtoupper((string)($c['status'] ?? 'APPROVED'));
            if ($st === 'SETTLED') {
                $stats['completed_campaigns']++;
            } elseif (in_array($st, ['REVIEW_REQUIRED', 'CANCELLED', 'REJECTED'], true)) {
                $stats['flagged_campaigns']++;
            } elseif (in_array($st, ['PENDING_APPROVAL', 'DRAFT', 'AWAITING_PAYMENT', 'CHANGES_REQUESTED'], true)) {
                $stats['pending_campaigns']++;
            } else {
                $stats['active_campaigns']++;
            }

            $fin = self::getCampaignFinancialBreakdown($cid, $c, $taxCfg);
            $finTotals['funded'] += (float)($fin['escrow_held'] + $fin['escrow_released'] + $fin['refunds_amount']);
            $finTotals['released'] += (float)$fin['escrow_released'];
            $finTotals['held'] += (float)$fin['escrow_held'];
            $finTotals['refunded'] += (float)$fin['refunds_amount'];

            $delivCnt = Database::isConnected()
                ? (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM deliverables WHERE campaign_id = ?", [$cid])['cnt'] ?? 0)
                : 0;
            $verifCnt = Database::isConnected()
                ? (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM deliverables WHERE campaign_id = ? AND status = 'VERIFIED'", [$cid])['cnt'] ?? 0)
                : 0;
            $accCnt = Database::isConnected()
                ? (int)(Database::fetch("SELECT COUNT(DISTINCT creator_id) AS cnt FROM campaign_offers WHERE campaign_id = ? AND UPPER(TRIM(status)) = 'ACCEPTED'", [$cid])['cnt'] ?? 0)
                : 0;
            if ($accCnt === 0 && !empty($c['selected_creator_id']) && !in_array($st, ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'OFFERED', 'REJECTED', 'CANCELLED'], true)) {
                $selChk = Database::isConnected()
                    ? Database::fetch("SELECT status FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cid, (int)$c['selected_creator_id']])
                    : null;
                if (!$selChk || strtoupper((string)($selChk['status'] ?? '')) === 'ACCEPTED') {
                    $accCnt = 1;
                }
            }
            if ($accCnt > 0) {
                $collabTotals['total'] += $accCnt;
                if ($st === 'SETTLED') {
                    $collabTotals['completed'] += $accCnt;
                } elseif (!in_array($st, ['CANCELLED', 'REJECTED'], true)) {
                    $collabTotals['pending'] += $accCnt;
                }
            }

            $progressLabel = $delivCnt > 0
                ? "{$verifCnt}/{$delivCnt} verified (" . max(1, (int)($c['creators_required'] ?? 1)) . " slot)"
                : ($accCnt > 0 ? "Creator assigned · Awaiting upload" : ((int)($c['creators_required'] ?? 1) . " slot(s) · Open"));

            $history[] = [
                'id' => $cid,
                'title' => (string)($c['title'] ?? ''),
                'platform' => ucfirst((string)($c['platform'] ?? 'Multi')),
                'category' => (string)($c['category'] ?? 'General'),
                'budget_formatted' => formatINR((float)($c['budget'] ?? 0)),
                'status' => $st,
                'status_label' => str_replace('_', ' ', $st),
                'created_at' => !empty($c['created_at']) ? date('M d, Y', strtotime((string)$c['created_at'])) : '—',
                'deliverables_progress' => $progressLabel,
            ];
        }

        $reports = self::getAdminReportsList('brand', null, null, $brandId);

        return [
            'brand_info' => [
                'id' => $brandId,
                'name' => $brandName,
                'email' => (string)($brand['email'] ?? ''),
                'avatar_url' => (string)($brand['avatar_url'] ?? ''),
                'contact_phone' => trim((string)($brand['contact_phone'] ?? '')) ?: 'Not provided',
                'website' => trim((string)($brand['website'] ?? '')) ?: '—',
                'industry' => trim((string)($brand['industry'] ?? '')) ?: 'Consumer Brand',
                'platform' => ucfirst((string)($brand['platform'] ?? 'Multi')),
                'handle' => trim((string)($brand['handle'] ?? '')) ?: '—',
                'social_links' => trim((string)($brand['social_links'] ?? '')) ?: '',
                'registered_at' => !empty($brand['created_at']) ? date('M d, Y', strtotime((string)$brand['created_at'])) : '—',
                'account_status' => strtoupper((string)($brand['status'] ?? 'ACTIVE')),
                'verification_status' => strtoupper((string)($brand['account_verification_status'] ?? 'PENDING')),
                'simulated_balance_formatted' => formatINR((float)($brand['simulated_balance'] ?? 0)),
            ],
            'stats' => $stats,
            'campaign_history' => $history,
            'collaboration_summary' => $collabTotals,
            'financial_summary' => [
                'total_funded_formatted' => formatINR($finTotals['funded']),
                'total_released_formatted' => formatINR($finTotals['released']),
                'outstanding_escrow_formatted' => formatINR($finTotals['held']),
                'total_refunded_formatted' => formatINR($finTotals['refunded']),
            ],
            'reports' => $reports,
        ];
    }
}
