<?php
/**
 * CreatorTrust — Create Campaign & Simulated Escrow Offer
 */

$pageTitle = 'Create Sponsorship Campaign — CreatorTrust';
$activePage = 'campaigns_create';

require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';

$user = Auth::requireAuth();
$role = $user['role'] ?? 'brand';

// RBAC: Only Brands and Admins can create campaigns
if ($role === 'creator') {
    require_once __DIR__ . '/../includes/header.php';
    require_once __DIR__ . '/../includes/sidebar.php';
    echo "<div class='main-wrapper'>";
    require_once __DIR__ . '/../includes/navbar.php';
    echo "<main class='content-area'><div class='card-panel' style='text-align:center; padding: 48px;'>
        <h2 style='color: var(--color-burgundy); margin-bottom: 12px;'>Creator Account Notice</h2>
        <p style='color: var(--text-secondary); margin-bottom: 24px;'>Campaign creation is reserved for Brand Sponsors. As a creator, you can browse available campaigns and accept sponsorship proposals.</p>
        <a href='" . BASE_URL . "/campaigns/index.php' class='action-btn-primary'>Explore Available Campaigns &rarr;</a>
    </div></main>";
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$users = DemoDataService::getUsers();
$creators = array_filter($users, fn($u) => $u['role'] === 'creator');
$selectedCreatorId = isset($_GET['creator_id']) ? (int)$_GET['creator_id'] : 4;
$csrfToken = Auth::csrfToken();

$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $error = "Security token expired or invalid CSRF. Please try again.";
    } else {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $requirements = trim($_POST['requirements'] ?? '');
        $category = trim($_POST['category'] ?? 'Tech & Gadgets');
        $followerRange = trim($_POST['follower_range'] ?? 'Any');
        $budget = (float)($_POST['budget'] ?? 0);
        $platform = $_POST['platform'] ?? 'youtube';
        $deliverable = trim($_POST['deliverable_type'] ?? '');
        $retention = (int)($_POST['retention_hours'] ?? 24);
        $retentionDaysRaw = (int)($_POST['retention_days'] ?? 30);
        $retentionDays = in_array($retentionDaysRaw, [7, 15, 30, 60, 90], true) ? $retentionDaysRaw : 30;
        $startDate = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
        $endDate = trim((string)($_POST['end_date'] ?? ''));
        $deadline = $_POST['deadline'] ?? '';
        $creatorId = !empty($_POST['creator_id']) ? (int)$_POST['creator_id'] : null;

        $rawMilestones = [
            1 => ['title' => 'Application Approval', 'condition_code' => 'APPLICATION_APPROVED', 'condition_label' => 'Released after application/invitation approval', 'percentage' => (float)($_POST['milestone_pct_1'] ?? 10)],
            2 => ['title' => 'Content Submission & Brand Approval', 'condition_code' => 'CONTENT_APPROVED', 'condition_label' => 'Released after content submission & brand approval', 'percentage' => (float)($_POST['milestone_pct_2'] ?? 40)],
            3 => ['title' => 'Post Retention & Verification Completed', 'condition_code' => 'RETENTION_COMPLETED', 'condition_label' => 'Released after post retention period & checks pass', 'percentage' => (float)($_POST['milestone_pct_3'] ?? 50)],
        ];
        $msSpec = DemoDataService::validateAndBuildMilestones($rawMilestones, $budget, [
            'start_date' => $startDate,
            'deadline' => $deadline,
            'end_date' => $endDate,
            'retention_days' => $retentionDays,
        ]);

        if (empty($title)) {
            $error = "Please provide a clear campaign title.";
        } elseif ($budget <= 0) {
            $error = "Please specify a valid sponsorship budget greater than ₹0.00.";
        } elseif (empty($deadline)) {
            $error = "Please specify a deliverable deadline date.";
        } elseif (empty($msSpec['success'])) {
            $error = $msSpec['error'] ?? "Payment milestone percentages must total 100%.";
        } else {
            // Create Campaign and lock simulated escrow funds (status defaults to PENDING_APPROVAL)
            $newCampaign = DemoDataService::createCampaign([
                'title' => $title,
                'product_name' => trim((string)($_POST['product_name'] ?? '')),
                'description' => $description,
                'requirements' => $requirements,
                'guidelines' => trim((string)($_POST['guidelines'] ?? $requirements)),
                'category' => $category,
                'follower_range' => $followerRange,
                'target_audience' => trim((string)($_POST['target_audience'] ?? '')),
                'min_followers' => trim((string)($_POST['min_followers'] ?? '')),
                'engagement_requirement' => trim((string)($_POST['engagement_requirement'] ?? '')),
                'budget' => $budget,
                'preferred_payment_method' => $_POST['preferred_payment_method'] ?? 'SIMULATED_ESCROW',
                'creators_required' => max(1, (int)($_POST['creators_required'] ?? 1)),
                'platform' => $platform,
                'deliverable_type' => $deliverable ?: 'Sponsored Integration',
                'retention_hours' => $retention,
                'retention_days' => $retentionDays,
                'start_date' => $startDate,
                'end_date' => $endDate !== '' ? $endDate : date('Y-m-d', strtotime($deadline . " +{$retentionDays} days")),
                'deadline' => $deadline,
                'creator_id' => $creatorId,
                'milestones' => $msSpec['milestones'],
            ], $user['id']);

            header("Location: " . BASE_URL . "/campaigns/view.php?id=" . $newCampaign['id'] . "&created=1");
            exit;
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="content-area">
        <div style="max-width: 860px; margin: 0 auto;">
            <div class="section-header-row" style="margin-bottom: 24px;">
                <div>
                    <h2>Create Sponsorship Campaign</h2>
                    <p style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">
                        Define deliverable milestones, choose platform, and fund the simulated escrow ledger.
                    </p>
                </div>
                <a href="<?= BASE_URL ?>/campaigns/index.php" class="section-link">&larr; Back to Campaigns</a>
            </div>

            <!-- Simulated Escrow Explainer Banner -->
            <div class="prototype-notice-banner" style="margin-bottom: 24px;">
                <div class="notice-content">
                    <div class="notice-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                            <line x1="12" y1="8" x2="12" y2="16"></line>
                        </svg>
                    </div>
                    <div class="notice-text">
                        <h4>Automated Escrow Deposit Simulation</h4>
                        <p>When you create this campaign, the budget is automatically earmarked in the double-entry simulated ledger under reference <code>ESC-2026-XXXXXX</code> until retention verification completes.</p>
                    </div>
                </div>
            </div>

            <?php if ($error): ?>
            <div style="padding: 14px 18px; border-radius: var(--radius-md); background: var(--status-error-bg); color: var(--status-error); border: 1px solid rgba(140,28,25,0.3); font-size: 0.85rem; margin-bottom: 24px; display: flex; align-items: center; gap: 10px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
            <?php endif; ?>

            <div class="card-panel">
                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 20px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                    <!-- Title -->
                    <div class="form-group">
                        <label class="form-label">Campaign Title *</label>
                        <input type="text" name="title" required value="<?= htmlspecialchars($_POST['title'] ?? '') ?>" placeholder="e.g. Kavach Pro Wireless Mic — 60s Hindi Tech Review" class="form-input">
                    </div>

                    <!-- Description -->
                    <div class="form-group">
                        <label class="form-label">Deliverable Specifications & Creative Guidelines</label>
                        <textarea name="description" rows="4" placeholder="Detail talking points, required affiliate promo links, hashtags, and delivery expectations..." class="form-textarea"><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>
                    </div>

                    <!-- Platform & Deliverable Type -->
                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Target Social Platform *</label>
                            <select name="platform" class="form-select">
                                <option value="youtube">YouTube (Video / Short)</option>
                                <option value="instagram">Instagram (Reel / Carousel)</option>
                                <option value="tiktok">TikTok (Short-form Video)</option>
                                <option value="x">X / Twitter (Thread / Post)</option>
                                <option value="linkedin">LinkedIn (Article / Post)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Deliverable Format *</label>
                            <input type="text" name="deliverable_type" required value="<?= htmlspecialchars($_POST['deliverable_type'] ?? '60s Dedicated Integration') ?>" placeholder="e.g. 60s Dedicated Integration" class="form-input">
                        </div>
                    </div>

                    <!-- Category & Follower Range -->
                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Creator Category / Niche *</label>
                            <select name="category" class="form-select">
                                <option value="Tech & Gadgets" selected>Tech & Gadgets</option>
                                <option value="Fashion & Lifestyle">Fashion & Lifestyle</option>
                                <option value="Fitness & Wellness">Fitness & Wellness</option>
                                <option value="Developer & Open Source">Developer & Open Source</option>
                                <option value="Food & Beverage">Food & Beverage</option>
                                <option value="Gaming & Esports">Gaming & Esports</option>
                                <option value="Education & Finance">Education & Finance</option>
                                <option value="Beauty & Personal Care">Beauty & Personal Care</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Target Follower Reach *</label>
                            <select name="follower_range" class="form-select">
                                <option value="Any" selected>Any Follower Reach</option>
                                <option value="10K - 50K (Micro)">10K - 50K (Micro Creator)</option>
                                <option value="50K - 200K (Mid-Tier)">50K - 200K (Mid-Tier Creator)</option>
                                <option value="200K - 1M (Macro)">200K - 1M (Macro Creator)</option>
                                <option value="1M+ (Mega)">1M+ (Mega Creator / Star)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Deliverable Requirements -->
                    <div class="form-group">
                        <label class="form-label">Deliverable Requirements & Content Guidelines</label>
                        <textarea name="requirements" rows="3" placeholder="Specify mandatory talking points, promo link in bio/description, verbal call-out timestamps, brand tag requirements..." class="form-textarea"><?= htmlspecialchars($_POST['requirements'] ?? '') ?></textarea>
                    </div>

                    <!-- Budget, Preferred Method & Retention Period -->
                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Simulated Escrow Budget (₹ INR) *</label>
                            <input type="number" step="100" name="budget" required value="<?= htmlspecialchars($_POST['budget'] ?? '10000.00') ?>" placeholder="10000.00" class="form-input" style="font-family: var(--font-mono); font-weight: 700;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Preferred Payment Method (Simulated) *</label>
                            <select name="preferred_payment_method" class="form-select">
                                <option value="SIMULATED_ESCROW" selected>Simulated Escrow Ledger</option>
                                <option value="UPI_SIMULATED">UPI (Simulated Escrow)</option>
                                <option value="BANK_TRANSFER_SIMULATED">Bank Transfer (Simulated Escrow)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Post Retention Period *</label>
                            <select name="retention_days" class="form-select">
                                <option value="7">7 Days Retention</option>
                                <option value="15">15 Days Retention</option>
                                <option value="30" selected>30 Days Retention</option>
                                <option value="60">60 Days Retention</option>
                                <option value="90">90 Days Retention</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Automated Probe Window *</label>
                            <select name="retention_hours" class="form-select">
                                <option value="24" selected>24 Hours (Hour 1, 12, and 24 probes)</option>
                                <option value="48">48 Hours</option>
                                <option value="72">72 Hours</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Campaign Start Date *</label>
                            <input type="date" name="start_date" required value="<?= htmlspecialchars($_POST['start_date'] ?? date('Y-m-d')) ?>" class="form-input">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Campaign End Date *</label>
                            <input type="date" name="end_date" required value="<?= htmlspecialchars($_POST['end_date'] ?? date('Y-m-d', strtotime('+44 days'))) ?>" class="form-input">
                        </div>
                    </div>

                    <!-- Milestone Split Config -->
                    <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 14px;">
                        <div class="form-label" style="margin-bottom:8px;">3-Stage Payment Milestones (Must equal 100%)</div>
                        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;">
                            <div>
                                <label style="font-size:0.74rem;">Stage 1: App. Approval (%)</label>
                                <input type="number" step="0.5" min="0" max="100" name="milestone_pct_1" value="<?= htmlspecialchars($_POST['milestone_pct_1'] ?? '10') ?>" required class="form-input">
                            </div>
                            <div>
                                <label style="font-size:0.74rem;">Stage 2: Content Approved (%)</label>
                                <input type="number" step="0.5" min="0" max="100" name="milestone_pct_2" value="<?= htmlspecialchars($_POST['milestone_pct_2'] ?? '40') ?>" required class="form-input">
                            </div>
                            <div>
                                <label style="font-size:0.74rem;">Stage 3: Retention Done (%)</label>
                                <input type="number" step="0.5" min="0" max="100" name="milestone_pct_3" value="<?= htmlspecialchars($_POST['milestone_pct_3'] ?? '50') ?>" required class="form-input">
                            </div>
                        </div>
                    </div>

                    <!-- Creator Selection & Deadline -->
                    <div class="form-row-2col">
                        <div class="form-group">
                            <label class="form-label">Invite Verified Creator (Optional)</label>
                            <select name="creator_id" class="form-select">
                                <option value="">-- Open Invitation (Any Creator Can Apply) --</option>
                                <?php foreach ($creators as $cr): ?>
                                    <option value="<?= $cr['id'] ?>" <?= $selectedCreatorId === (int)$cr['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($cr['name']) ?> (<?= htmlspecialchars($cr['handle']) ?> &bull; <?= ucfirst($cr['platform']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Content Delivery Deadline *</label>
                            <input type="date" name="deadline" required value="<?= htmlspecialchars($_POST['deadline'] ?? date('Y-m-d', strtotime('+14 days'))) ?>" class="form-input">
                        </div>
                    </div>

                    <!-- Escrow Commitment Summary Card -->
                    <div style="background-color: var(--bg-main); border: 1px solid var(--border-cream); border-radius: var(--radius-md); padding: 18px; margin-top: 6px;">
                        <div style="font-size: 0.78rem; font-weight: 700; color: var(--color-burgundy); text-transform: uppercase; margin-bottom: 6px;">
                            Simulated Escrow Commitment & Compliance Workflow
                        </div>
                        <p style="font-size: 0.82rem; color: var(--text-secondary); line-height: 1.5;">
                            Upon submission, your campaign is routed to platform administration for compliance approval. Once approved, it appears in Available Opportunities for verified creators to apply, and escrow funds are earmarked in the double-entry simulated ledger.
                        </p>
                    </div>

                    <div style="display: flex; gap: 14px; margin-top: 8px;">
                        <button type="submit" class="action-btn-primary" style="padding: 13px 28px; font-size: 0.92rem;">
                            Submit Campaign for Approval &rarr;
                        </button>
                        <a href="<?= BASE_URL ?>/campaigns/index.php" class="btn-card-details" style="padding: 13px 20px;">
                            Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
