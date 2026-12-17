<?php
/**
 * CreatorTrust — User Registration
 * Enforces server-side validation, duplicate email prevention, and bcrypt password hashing.
 */

$pageTitle = 'Create an Account — CreatorTrust';
require_once __DIR__ . '/../includes/auth_helper.php';

// Redirect already authenticated users to their dashboard
if (Auth::check()) {
    header("Location: " . BASE_URL . "/dashboard.php");
    exit;
}

$error = null;
$success = null;
$csrfToken = Auth::csrfToken();

$name = '';
$email = '';
$role = $_GET['role'] ?? 'creator';
if (!in_array($role, ['brand', 'creator'])) {
    $role = 'creator';
}
$platform = 'youtube';
$handle = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $error = "Your security session expired. Please refresh the page and try again.";
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $role = in_array($_POST['role'] ?? '', ['brand', 'creator']) ? $_POST['role'] : 'creator';
        $platform = $_POST['platform'] ?? ($role === 'creator' ? 'youtube' : 'multi');
        $handle = trim($_POST['handle'] ?? '');
        $password = $_POST['password'] ?? '';
        $passwordConfirm = $_POST['password_confirm'] ?? '';

        // Server-Side Validations
        if (empty($name) || strlen($name) < 2) {
            $error = "Please enter your full name or legal company name.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please provide a valid email address.";
        } elseif (strlen($password) < 6) {
            $error = "Password must be at least 6 characters long.";
        } elseif ($password !== $passwordConfirm) {
            $error = "Passwords do not match. Please re-enter both password fields.";
        } else {
            // Duplicate Email Check
            $existingUser = DemoDataService::getUserByEmail($email);
            if ($existingUser) {
                $error = "An account with the email '{$email}' already exists. Please sign in instead.";
            } else {
                // Register User securely with password_hash()
                $newUser = DemoDataService::createUser([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'role' => $role,
                    'platform' => $platform,
                    'handle' => $handle ?: ('@' . strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', $name))),
                ]);

                // Automatically log the user in with new session
                Auth::login($newUser);

                // Role-based redirect
                if ($role === 'admin') {
                    header("Location: " . BASE_URL . "/admin.php?welcome=1");
                } else {
                    header("Location: " . BASE_URL . "/dashboard.php?welcome=1");
                }
                exit;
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
    <meta name="description" content="Register for CreatorTrust — Sponsorship Escrow and Content Verification Platform">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/landing.css">
</head>
<body class="ct-auth-body">

<div class="ct-auth-shell-wide">
    <!-- Logo & Branding -->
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

    <!-- Registration Card -->
    <div class="ct-auth-card">
        <h2 class="ct-auth-title">Create Your Account</h2>
        <p class="ct-auth-subtitle">Join the trusted sponsorship ecosystem for brands and creators.</p>

        <?php if ($error): ?>
        <div class="ct-auth-alert error">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
        <?php endif; ?>

        <form method="POST" action="" class="ct-auth-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

            <!-- Account Role Selection -->
            <div class="ct-auth-group">
                <label class="ct-auth-label">Select Account Type *</label>
                <div class="ct-role-grid">
                    <label class="ct-role-card <?= $role === 'creator' ? 'active' : '' ?>" id="roleCardCreator">
                        <input type="radio" name="role" value="creator" <?= $role === 'creator' ? 'checked' : '' ?> onchange="updateRoleSelection(this.value)">
                        <div class="ct-role-top">
                            <div class="ct-role-icon">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1">
                                    <polygon points="23 7 16 12 23 17 23 7"></polygon>
                                    <rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect>
                                </svg>
                            </div>
                            <div class="ct-role-check">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                            </div>
                        </div>
                        <div class="ct-role-title">Content Creator</div>
                        <div class="ct-role-desc">Get paid reliably, verify deliverables &amp; protect your work</div>
                    </label>

                    <label class="ct-role-card <?= $role === 'brand' ? 'active' : '' ?>" id="roleCardBrand">
                        <input type="radio" name="role" value="brand" <?= $role === 'brand' ? 'checked' : '' ?> onchange="updateRoleSelection(this.value)">
                        <div class="ct-role-top">
                            <div class="ct-role-icon">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1">
                                    <rect x="2" y="7" width="20" height="14" rx="2" ry="2"></rect>
                                    <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path>
                                </svg>
                            </div>
                            <div class="ct-role-check">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                            </div>
                        </div>
                        <div class="ct-role-title">Brand / Sponsor</div>
                        <div class="ct-role-desc">Create campaigns, fund escrow &amp; monitor retention</div>
                    </label>
                </div>
            </div>

            <!-- Full Name -->
            <div class="ct-auth-group">
                <label class="ct-auth-label" for="regName">Full Name or Brand Name *</label>
                <input id="regName" type="text" name="name" required value="<?= htmlspecialchars($name) ?>" placeholder="e.g. Apex Tech Media or Sarah Chen" class="ct-auth-input ct-auth-input-navy">
            </div>

            <!-- Email Address -->
            <div class="ct-auth-group">
                <label class="ct-auth-label" for="regEmail">Email Address *</label>
                <input id="regEmail" type="email" name="email" required value="<?= htmlspecialchars($email) ?>" placeholder="you@domain.com" class="ct-auth-input ct-auth-input-navy">
            </div>

            <!-- Platform & Handle -->
            <div class="ct-auth-row-2">
                <div class="ct-auth-group">
                    <label class="ct-auth-label" for="regPlatform">Primary Platform</label>
                    <select id="regPlatform" name="platform" class="ct-auth-select">
                        <option value="youtube" <?= $platform === 'youtube' ? 'selected' : '' ?>>YouTube</option>
                        <option value="instagram" <?= $platform === 'instagram' ? 'selected' : '' ?>>Instagram</option>
                        <option value="tiktok" <?= $platform === 'tiktok' ? 'selected' : '' ?>>TikTok</option>
                        <option value="x" <?= $platform === 'x' ? 'selected' : '' ?>>X (Twitter)</option>
                        <option value="linkedin" <?= $platform === 'linkedin' ? 'selected' : '' ?>>LinkedIn</option>
                        <option value="multi" <?= $platform === 'multi' ? 'selected' : '' ?>>Multi-Platform</option>
                    </select>
                </div>
                <div class="ct-auth-group">
                    <label class="ct-auth-label" for="regHandle">Social Handle</label>
                    <input id="regHandle" type="text" name="handle" value="<?= htmlspecialchars($handle) ?>" placeholder="@yourhandle" class="ct-auth-input ct-auth-input-navy">
                </div>
            </div>

            <!-- Password -->
            <div class="ct-auth-group">
                <label class="ct-auth-label" for="regPassword">Password * (min. 6 characters)</label>
                <input id="regPassword" type="password" name="password" required minlength="6" placeholder="Create a strong password" class="ct-auth-input ct-auth-input-navy">
            </div>

            <!-- Confirm Password -->
            <div class="ct-auth-group">
                <label class="ct-auth-label" for="regPasswordConfirm">Confirm Password *</label>
                <input id="regPasswordConfirm" type="password" name="password_confirm" required minlength="6" placeholder="Re-type password" class="ct-auth-input ct-auth-input-navy">
            </div>

            <button type="submit" class="ct-auth-submit">
                Complete Registration &rarr;
            </button>
        </form>

        <div class="ct-auth-footer-links">
            Already have an account?
            <a href="<?= BASE_URL ?>/auth/login.php" class="ct-auth-register-link">
                Sign in here
            </a>
        </div>
    </div>

    <!-- Back to landing -->
    <div class="ct-auth-back">
        <a href="<?= BASE_URL ?>/index.php">&larr; Back to CreatorTrust Home</a>
    </div>
</div>

<script>
function updateRoleSelection(role) {
    document.getElementById('roleCardCreator').classList.toggle('active', role === 'creator');
    document.getElementById('roleCardBrand').classList.toggle('active', role === 'brand');
}
</script>

</body>
</html>
