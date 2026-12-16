<?php
/**
 * CreatorTrust — Platform Technical Architecture, Specs & Legal Documentation
 */

$pageTitle = 'Architecture & Documentation — CreatorTrust';
$activePage = 'docs';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="content-area">
        <div style="max-width: 940px; margin: 0 auto;">
            <div class="section-header-row" style="margin-bottom: 24px;">
                <div>
                    <h2>Technical Architecture & Legal Documentation</h2>
                    <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                        Comprehensive guide to CreatorTrust's PHP architecture, state machines, SSRF defense, and simulation policies.
                    </p>
                </div>
            </div>

            <!-- Architecture Diagram Panel -->
            <div class="card-panel" style="margin-bottom: 28px;">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    System Data Flow & Component Interaction
                </h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6; margin-bottom: 20px;">
                    CreatorTrust is built on Vanilla PHP and MySQL without external backend bloat. It bridges responsive frontend interaction with automated server-side verification using standard cURL routines:
                </p>

                <div style="background: var(--bg-main); border: 1px solid var(--border-cream); border-radius: var(--radius-md); padding: 20px; font-family: var(--font-mono); font-size: 0.8rem; line-height: 1.7; color: var(--color-burgundy); overflow-x: auto;">
[Browser / UI] &mdash;&gt; (HTML5, Vanilla CSS, JS)
     |
     v  (POST request with CSRF Token)
[PHP Middleware] &mdash;&gt; (includes/auth_helper.php, campaigns/create.php, campaigns/view.php)
     |
     +---&gt; [Database Layer (PDO)] &mdash;&gt; (MySQL normalized tables with Transactions)
     |
     +---&gt; [Verification Service (cURL)] &mdash;&gt; (SSRF Whitelist & DNS Check)
     |                                        |
     |                                        v  (Hour 1, 12, 24 probes)
     |                                  [Public Social Platform]
     |
     v
[Simulated Escrow Ledger] &mdash;&gt; (Double-entry records in escrow_transactions)
     |
     v (Retention Criteria Satisfied: 3/3 checks passed)
[Settlement Release] &mdash;&gt; (settlements table + audit_logs)
                </div>
            </div>

            <!-- Lifecycle State Machine -->
            <div class="card-panel" style="margin-bottom: 28px;">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    Campaign State Transitions
                </h3>
                <div style="display: flex; flex-direction: column; gap: 10px; font-size: 0.84rem;">
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill draft" style="min-width: 140px; text-align: center;">DRAFT</span>
                        <span style="color: var(--text-secondary);">Brand drafts campaign deliverables and budget. No funds held yet.</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill offered" style="min-width: 140px; text-align: center;">OFFERED</span>
                        <span style="color: var(--text-secondary);">Brand invites creator. Creator receives notification with offer terms.</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill accepted" style="min-width: 140px; text-align: center;">FUNDS_HELD</span>
                        <span style="color: var(--text-secondary);">Offer accepted. Simulated escrow deposit locked in ledger (DEPOSIT_SIMULATED).</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill verifying" style="min-width: 140px; text-align: center;">CONTENT_SUBMITTED</span>
                        <span style="color: var(--text-secondary);">Creator publishes content and submits live public HTTPS URL. SSRF verified.</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill verifying" style="min-width: 140px; text-align: center;">VERIFYING</span>
                        <span style="color: var(--text-secondary);">Automated cURL background checks run at Hour 1, Hour 12, and Hour 24.</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill ready-for-release" style="min-width: 140px; text-align: center;">READY_FOR_RELEASE</span>
                        <span style="color: var(--text-secondary);">Full retention window satisfied with HTTP 200 checks. Brand can release escrow.</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                        <span class="status-pill settled" style="min-width: 140px; text-align: center;">SETTLED</span>
                        <span style="color: var(--text-secondary);">Escrow released to creator's simulated balance (RELEASE_SIMULATED). Contract closed.</span>
                    </div>
                </div>
            </div>

            <!-- SSRF Prevention Technical Specs -->
            <div id="ssrf" class="card-panel" style="margin-bottom: 28px;">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    Server-Side Request Forgery (SSRF) Defense
                </h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6; margin-bottom: 14px;">
                    When verifying user-submitted URLs, a naive cURL call can expose internal networks (e.g., <code>http://localhost:8080</code>, AWS metadata <code>169.254.169.254</code>, router management pages). CreatorTrust defends against this through:
                </p>
                <ul style="padding-left: 20px; font-size: 0.84rem; color: var(--text-main); line-height: 1.8;">
                    <li><strong>Strict Scheme Validation:</strong> Enforces HTTPS only. Plain HTTP, file://, gopher://, ftp:// schemes are rejected.</li>
                    <li><strong>Strict Host Allowlist:</strong> Only known social hosts (<code>youtube.com</code>, <code>instagram.com</code>, <code>tiktok.com</code>, <code>x.com</code>, <code>linkedin.com</code>) are accepted.</li>
                    <li><strong>DNS Pinning & Private IP Filter:</strong> Resolves hostname to IPv4/IPv6 using <code>gethostbyname()</code> and checks against RFC 1918 private IP blocks and loopback (<code>127.0.0.1</code>) using <code>FILTER_FLAG_NO_PRIV_RANGE</code>.</li>
                    <li><strong>cURL Timeout Controls:</strong> Maximum connection timeout of 5 seconds and execution timeout of 8 seconds prevents hanging attacks.</li>
                </ul>
            </div>

            <!-- Legal Documentation: Privacy Policy & Terms -->
            <div id="privacy" class="card-panel" style="margin-bottom: 28px;">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    Privacy Policy
                </h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6; margin-bottom: 12px;">
                    CreatorTrust values your personal privacy. In this prototype implementation, user accounts, email addresses, and social handles are stored exclusively for collaboration matching and simulated notification dispatch. No third-party tracking cookies or personal data sales occur.
                </p>
            </div>

            <div id="terms" class="card-panel" style="margin-bottom: 28px;">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    Terms and Conditions
                </h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6; margin-bottom: 12px;">
                    By using CreatorTrust, users agree to provide legitimate public URLs for deliverable verification. Falsifying URLs, attempting SSRF attacks against internal infrastructure, or submitting unauthorized links violates the acceptable use policy.
                </p>
            </div>

            <div id="escrow-disclaimer" class="card-panel">
                <h3 style="font-family: var(--font-editorial); font-size: 1.35rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 12px;">
                    Simulated Escrow Ledger Rules
                </h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6;">
                    All escrow deposits, holds, releases, and settlements on CreatorTrust are recorded on an academic simulation ledger. The platform does not hold fiat currency, process credit card charges, or maintain bank accounts. The balances shown are simulated numerical credits for educational modeling.
                </p>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
