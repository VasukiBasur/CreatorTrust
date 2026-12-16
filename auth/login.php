<?php
/**
 * CreatorTrust — User Login
 * Real authentication handler with CSRF validation, password_verify(),
 * and role-based redirect.
 */

$pageTitle = 'Sign In — CreatorTrust';
require_once __DIR__ . '/../includes/auth_helper.php';

// Redirect if already authenticated
if (Auth::check()) {
    $current = Auth::user();
    if ($current['role'] === 'admin') {
        header("Location: " . BASE_URL . "/admin.php");
    } else {
        header("Location: " . BASE_URL . "/dashboard.php");
    }
    exit;
}

$error = null;
$notice = null;
$csrfToken = Auth::csrfToken();

// Feedback banners from redirects
if (isset($_GET['logged_out'])) {
    $notice = "You have been securely signed out of CreatorTrust.";
} elseif (isset($_GET['error']) && $_GET['error'] === 'auth_required') {
    $error = "Please sign in to access that protected page.";
} elseif (isset($_GET['error']) && $_GET['error'] === 'account_suspended') {
    $error = "Your account has been suspended by platform administration. Please contact support@creatortrust.io.";
} elseif (isset($_GET['registered'])) {
    $notice = "Account created successfully! Please sign in with your credentials.";
}

// Standard Form Processing
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $error = "Your security token has expired. Please refresh the page and submit again.";
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            $error = "Please enter both your email address and password.";
        } else {
            // Retrieve user using prepared statements or simulation store
            $user = DemoDataService::getUserByEmail($email);

            if ($user && !empty($user['password_hash'])) {
                // Verify Bcrypt Hash from database
                $isPasswordCorrect = password_verify($password, $user['password_hash']);

                if ($isPasswordCorrect) {
                    if (($user['status'] ?? 'ACTIVE') === 'SUSPENDED') {
                        $error = "Your account has been suspended by platform administration. Please contact support@creatortrust.io.";
                    } else {
                        // Log in securely and regenerate session id
                        Auth::login($user);

                        // Audit log authentication event
                        $loginAction = (strtolower($user['role'] ?? '') === 'admin') ? 'ADMIN_LOGIN' : 'USER_LOGIN';
                        DemoDataService::addAuditLog('user', (int)$user['id'], $loginAction, "Signed in ({$user['role']}) from " . DemoDataService::getClientIp(), (int)$user['id']);

                        // Check for intended redirect URL
                        $redirectUrl = $_SESSION['intended_url'] ?? '';
                        unset($_SESSION['intended_url']);

                        if (!empty($redirectUrl) && !str_contains($redirectUrl, 'login.php') && !str_contains($redirectUrl, 'logout.php')) {
                            header("Location: " . $redirectUrl);
                            exit;
                        }

                        // Role-based redirection
                        if ($user['role'] === 'admin') {
                            header("Location: " . BASE_URL . "/admin.php");
                        } else {
                            header("Location: " . BASE_URL . "/dashboard.php");
                        }
                        exit;
                    }
                } else {
                    $error = "Incorrect password. Default demo password is 'password123'.";
                }
            } else {
                $error = "No registered account found with that email address.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23061A38'/%3E%3Cpath d='M16 5l9 3.5V16c0 5.6-3.8 9.9-9 11.4C10.8 25.9 7 21.6 7 16V8.5L16 5z' fill='none' stroke='%23F2B705' stroke-width='2.2'/%3E%3Cpath d='M12 16l2.8 2.8 5.2-5.4' fill='none' stroke='%23FFFFFF' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <meta name="description" content="Sign in to CreatorTrust — Sponsorship Escrow and Content Verification Platform">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/landing.css">
</head>
<body class="ct-auth-body">

<div class="ct-auth-shell">
    <!-- Logo & Brand Header -->
    <div class="ct-auth-brand">
        <a href="<?= BASE_URL ?>/index.php" class="ct-auth-brand-link" aria-label="CreatorTrust Home">
            <div class="ct-auth-brand-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    <path d="m9 12 2 2 4-4"/>
                </svg>
            </div>
            <span class="ct-auth-brand-name">Creator<span>Trust</span></span>
        </a>
        <p class="ct-auth-tagline">Where Creators &amp; Brands Build Trust</p>
    </div>

    <!-- Login Card -->
    <div class="ct-auth-card">
        <h2 class="ct-auth-title">Welcome Back</h2>
        <p class="ct-auth-subtitle">Sign in to your CreatorTrust account.</p>

        <?php if ($notice): ?>
        <div class="ct-auth-alert notice">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?= htmlspecialchars($notice) ?></span>
        </div>
        <?php endif; ?>

        <?php if ($error): ?>
        <div class="ct-auth-alert error">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
        <?php endif; ?>

        <form method="POST" action="" class="ct-auth-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

            <div class="ct-auth-group">
                <label class="ct-auth-label" for="loginEmail">Email address</label>
                <input id="loginEmail" type="email" name="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" placeholder="name@domain.com" class="ct-auth-input">
            </div>

            <div class="ct-auth-group">
                <label class="ct-auth-label" for="loginPassword">Password</label>
                <div class="ct-auth-input-wrap">
                    <input id="loginPassword" type="password" name="password" required placeholder="Enter your password" class="ct-auth-input has-toggle">
                    <button type="button" class="ct-pw-toggle" id="togglePasswordBtn" aria-label="Show or hide password" title="Show or hide password">
                        <svg id="eyeIconShow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                        </svg>
                        <svg id="eyeIconHide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: none;">
                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                            <line x1="1" y1="1" x2="23" y2="23"></line>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="ct-auth-submit">
                Sign In &rarr;
            </button>
        </form>

        <div class="ct-auth-footer-links">
            Don't have an account yet?
            <a href="<?= BASE_URL ?>/auth/register.php" class="ct-auth-register-link">
                Create one free
            </a>
        </div>
    </div>

    <!-- Back to landing -->
    <div class="ct-auth-back">
        <a href="<?= BASE_URL ?>/index.php">&larr; Back to CreatorTrust Home</a>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var toggleBtn = document.getElementById('togglePasswordBtn');
    var pwInput = document.getElementById('loginPassword');
    var iconShow = document.getElementById('eyeIconShow');
    var iconHide = document.getElementById('eyeIconHide');
    if (toggleBtn && pwInput) {
        toggleBtn.addEventListener('click', function () {
            var isHidden = pwInput.type === 'password';
            pwInput.type = isHidden ? 'text' : 'password';
            if (iconShow && iconHide) {
                iconShow.style.display = isHidden ? 'none' : 'block';
                iconHide.style.display = isHidden ? 'block' : 'none';
            }
        });
    }
});
</script>
</body>
</html>
