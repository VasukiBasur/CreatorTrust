<?php
/**
 * CreatorTrust — Authentication & Session Helper
 * Enforces real role-based authentication, CSRF security, and route protection.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/format_helper.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DemoDataService.php';

class Auth {
    /**
     * Check if user is currently logged in
     */
    public static function check(): bool {
        return !empty($_SESSION['ct_user']) && is_array($_SESSION['ct_user']);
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
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        // Do not expose password hash in session
        unset($user['password_hash']);
        $_SESSION['ct_user'] = $user;
    }

    /**
     * Log user out and destroy session
     */
    public static function logout(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['ct_user'] = null;
        unset($_SESSION['ct_user']);
        $_SESSION = [];
        if (ini_get("session.use_cookies") && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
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
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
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
