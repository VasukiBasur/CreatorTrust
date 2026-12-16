<?php
/**
 * CreatorTrust — Authentication & Session Helper
 * Enforces real role-based authentication, CSRF security, and route protection.
 */

$ctConfig = require_once __DIR__ . '/../config/config.php';
if (!is_array($ctConfig)) {
    $ctConfig = require __DIR__ . '/../config/config.php';
}
ctEnsureSessionStarted();
require_once __DIR__ . '/format_helper.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';

class Auth {
    private static function isHttpsRequest(): bool {
        return ctIsHttpsRequest();
    }

    private static function getSessionLifetime(): int {
        static $lifetime = null;
        if ($lifetime !== null) {
            return $lifetime;
        }
        $cfg = require __DIR__ . '/../config/config.php';
        $lifetime = max(300, (int)($cfg['security']['session_lifetime'] ?? 86400));
        return $lifetime;
    }

    public static function ensureSessionStarted(): void {
        ctEnsureSessionStarted();
    }

    /**
     * Check if user is currently logged in and within configured session lifetime
     */
    public static function check(): bool {
        self::ensureSessionStarted();
        if (empty($_SESSION['ct_user']) || !is_array($_SESSION['ct_user'])) {
            return false;
        }
        $lifetime = self::getSessionLifetime();
        $now = time();
        $lastActive = (int)($_SESSION['ct_last_activity'] ?? $_SESSION['ct_login_at'] ?? $now);
        if (($now - $lastActive) > $lifetime) {
            self::logout();
            return false;
        }
        $_SESSION['ct_last_activity'] = $now;
        return true;
    }

    /**
     * Get currently logged-in user or null if unauthenticated
     */
    public static function user(): ?array {
        if (!self::check()) {
            return null;
        }
        return $_SESSION['ct_user'];
    }

    /**
     * Get current user ID
     */
    public static function id(): ?int {
        $u = self::user();
        return $u ? (int)$u['id'] : null;
    }

    /**
     * Get current user role
     */
    public static function role(): ?string {
        $u = self::user();
        return $u ? ($u['role'] ?? 'creator') : null;
    }

    /**
     * Check if current user has a specific role
     */
    public static function hasRole(string $role): bool {
        $current = self::role();
        if ($current === 'admin') {
            return true; // Admins have broad access
        }
        return $current === $role;
    }

    /**
     * Authenticate and set user session
     */
    public static function login(array $user): void {
        self::ensureSessionStarted();
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        // Do not expose password hash in session
        unset($user['password_hash']);
        $_SESSION['ct_user'] = $user;
        $_SESSION['ct_login_at'] = time();
        $_SESSION['ct_last_activity'] = time();
    }

    /**
     * Log user out and destroy session
     */
    public static function logout(): void {
        self::ensureSessionStarted();
        $_SESSION['ct_user'] = null;
        unset($_SESSION['ct_user'], $_SESSION['ct_login_at'], $_SESSION['ct_last_activity']);
        $_SESSION = [];
        if (ini_get("session.use_cookies") && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params["path"] ?: '/',
                'domain' => $params["domain"] ?: '',
                'secure' => self::isHttpsRequest() || !empty($params["secure"]),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Route protection: Enforce authentication on protected pages.
     * Unauthenticated users are redirected to login.php immediately.
     */
    public static function requireAuth(): array {
        if (!self::check()) {
            $intended = $_SERVER['REQUEST_URI'] ?? '';
            self::ensureSessionStarted();
            $_SESSION['intended_url'] = $intended;
            header("Location: " . BASE_URL . "/auth/login.php?error=auth_required");
            exit;
        }

        // Active account status & live session sync enforcement
        if (Database::isConnected() && !empty($_SESSION['ct_user']['id'])) {
            try {
                $freshUser = Database::fetch(
                    "SELECT id, name, email, role, status, handle, platform, bio, industry, website, contact_phone, social_links, followers_count, engagement_rate, niche, avatar_url, simulated_balance, COALESCE(theme_preference, 'light') AS theme_preference, created_at
                     FROM users WHERE id = ? LIMIT 1",
                    [(int)$_SESSION['ct_user']['id']]
                );
                if (!$freshUser || strtoupper($freshUser['status'] ?? 'ACTIVE') === 'SUSPENDED') {
                    self::logout();
                    header("Location: " . BASE_URL . "/auth/login.php?error=account_suspended");
                    exit;
                }
                $_SESSION['ct_user'] = $freshUser;
            } catch (Exception $e) {}
        }

        return $_SESSION['ct_user'];
    }

    /**
     * Strict Admin-only guard (supports both HTML redirect/block and JSON 403)
     */
    public static function requireAdmin(bool $jsonOnFail = false): array {
        if (!self::check()) {
            if ($jsonOnFail) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Authentication required.']);
                exit;
            }
        }
        $user = self::requireAuth();
        if (strtolower($user['role'] ?? '') !== 'admin') {
            if ($jsonOnFail) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Administrator permissions required.']);
                exit;
            }
            header("Location: " . BASE_URL . "/dashboard.php?error=unauthorized_role");
            exit;
        }
        return $user;
    }

    /**
     * Enforce specific role access (e.g. 'admin' or 'brand')
     */
    public static function requireRole(string ...$allowedRoles): array {
        $user = self::requireAuth();
        $userRole = $user['role'] ?? '';

        if ($userRole === 'admin') {
            return $user; // Admin always permitted
        }

        if (!in_array($userRole, $allowedRoles, true)) {
            header("Location: " . BASE_URL . "/dashboard.php?error=unauthorized_role");
            exit;
        }
        return $user;
    }

    /**
     * Generate CSRF token
     */
    public static function csrfToken(): string {
        self::ensureSessionStarted();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Validate CSRF token
     */
    public static function validateCsrf(?string $token): bool {
        return !empty($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }
}
