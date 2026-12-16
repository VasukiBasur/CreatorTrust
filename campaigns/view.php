<?php
/**
 * CreatorTrust — Campaign Contract Details & Escrow Control Center
 * Full Admin, Brand, and Creator Collaboration Workflow
 */

$pageTitle = 'Campaign Contract & Verification — CreatorTrust';
$activePage = 'campaigns';

require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

$user = Auth::requireAuth();
$role = $user['role'] ?? 'brand';
$csrfToken = Auth::csrfToken();

$campaignId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$campaign = DemoDataService::getCampaignById($campaignId);

// Handle JSON AJAX Simulated Escrow Deposit endpoints BEFORE HTML header output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['ajax']) && in_array((string)($_POST['action'] ?? ''), ['initiate_escrow_payment', 'verify_escrow_payment'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Session security token expired. Please reload and try again.']);
        exit;
    }
    if (!$campaign || $role !== 'brand' || (int)($campaign['brand_id'] ?? 0) !== (int)$user['id']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Unauthorized: Only the owning brand sponsor can deposit funds into escrow.']);
        exit;
    }
    $ajaxAct = (string)$_POST['action'];
    if ($ajaxAct === 'initiate_escrow_payment') {
        $ordRes = PaymentGatewayService::initiatePaymentOrder($campaignId, (int)$user['id']);
        if (empty($ordRes['success'])) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $ordRes['error'] ?? 'Unable to initialize simulated escrow deposit.']);
            exit;
        }
        echo json_encode(['success' => true, 'order' => $ordRes]);
        exit;
    }
    $verRes = PaymentGatewayService::verifyAndCompletePayment($campaignId, (int)$user['id'], $_POST);
    if (empty($verRes['success'])) {
        http_response_code(422);
        echo json_encode($verRes);
        exit;
    }
    echo json_encode($verRes);
    exit;
}

$isAssignedCreator = ($campaign && $role === 'creator' && (int)($campaign['selected_creator_id'] ?? 0) === (int)$user['id']);
if ($isAssignedCreator) {
    $activePage = 'contracts';
}

$isOtherBrand = ($campaign && $role === 'brand' && (int)($campaign['brand_id'] ?? 0) !== (int)$user['id']);
if (!$campaign || $isOtherBrand || ($role === 'creator' && !empty($campaign['selected_creator_id']) && (int)$campaign['selected_creator_id'] !== (int)$user['id'])) {
    require_once __DIR__ . '/../includes/header.php';
    require_once __DIR__ . '/../includes/sidebar.php';
    echo "<div class='main-wrapper'>";
    require_once __DIR__ . '/../includes/navbar.php';
    echo "<main class='content-area'><div class='card-panel' style='text-align:center; padding: 48px;'>
        <h2 style='color: var(--color-burgundy);'>" . ($campaign ? 'Access Restricted' : 'Campaign Not Found') . "</h2>
        <p style='color: var(--text-secondary); margin: 12px 0 20px;'>" . ($isOtherBrand ? "You do not have permission to view another brand's private campaign." : ($campaign ? "You do not have permission to view another creator's private contract." : "The requested contract #{$campaignId} does not exist.")) . "</p>
        <a href='" . BASE_URL . ($role === 'creator' ? "/contracts.php" : "/campaigns/index.php") . "' class='action-btn-primary'>&larr; Back to " . ($role === 'creator' ? 'My Contracts' : 'Campaigns') . "</a>
    </div></main>";
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$isOwnerBrand = ($role === 'brand' && (int)$campaign['brand_id'] === (int)$user['id']);
$isAdmin = ($role === 'admin');

$message = null;
$messageType = null;

// Banner notices from redirects
if (isset($_GET['created'])) {
    $message = "Campaign initialized successfully! Initial simulated escrow deposit locked in ledger and submitted for Admin approval.";
    $messageType = "success";
}

// POST Actions Handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $message = "Session security token expired. Please reload and try again.";
        $messageType = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. Submit or Update Content URL
        if ($action === 'submit_url') {
            if (!$isAssignedCreator && !$isAdmin) {
                $message = "Access denied: Only the assigned creator or administrator can submit content links.";
                $messageType = "error";
            } else {
                $contentUrl = trim((string)($_POST['content_url'] ?? ''));
                $submissionNote = trim((string)($_POST['submission_note'] ?? ''));
                if ($isAssignedCreator && !$isAdmin) {
                    $subRes = DemoDataService::submitCreatorDeliverable((int)$user['id'], $campaignId, $contentUrl, '', $submissionNote);
                    if (!empty($subRes['success'])) {
                        $campaign = DemoDataService::getCampaignById($campaignId);
                        $message = "Content Submitted — Awaiting Brand Review. Automated Hour 1 link check has been recorded.";
                        $messageType = "success";
                    } else {
                        $message = $subRes['error'] ?? 'Unable to submit content URL.';
                        $messageType = "error";
                    }
                } else {
                    $parsed = parse_url($contentUrl);
                    $scheme = strtolower($parsed['scheme'] ?? '');
                    $host = strtolower($parsed['host'] ?? '');
                    $allowedHosts = [
                        'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be',
                        'instagram.com', 'www.instagram.com',
                        'tiktok.com', 'www.tiktok.com',
                        'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.watch',
                        'twitter.com', 'www.twitter.com', 'x.com', 'www.x.com',
                        'linkedin.com', 'www.linkedin.com'
                    ];
                    if ($scheme !== 'https') {
                        $message = "Security Error: Content URL must use secure HTTPS protocol.";
                        $messageType = "error";
                    } elseif (!in_array($host, $allowedHosts, true)) {
                        $message = "SSRF Protection: Host '{$host}' is not on the approved social media allowlist.";
                        $messageType = "error";
                    } else {
                        DemoDataService::submitDeliverable($campaignId, $contentUrl, (int)$user['id'], '', $submissionNote);
                        $campaign = DemoDataService::getCampaignById($campaignId);
                        $message = "Content URL submitted! Status is Content Submitted — awaiting Brand Review (0/3 retention checks until approved).";
                        $messageType = "success";
                    }
                }
            }
        }

        // 2. Accelerated Retention Check (Brand Owner / Admin only)
        elseif ($action === 'accelerate_retention') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Creators have read-only verification monitoring and cannot modify settlement readiness.";
                $messageType = "error";
            } else {
                $accOk = DemoDataService::runAcceleratedVerification($campaignId);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if ($accOk) {
                    $message = "Retention verification accelerated! All 3 scheduled checks passed. Escrow is now ready for release.";
                    $messageType = "success";
                } else {
                    $message = "Retention verification starts strictly after the Brand funds escrow and approves the submitted deliverable.";
                    $messageType = "error";
                }
            }
        }

        // 3. Release Escrow Payout (Brand Owner / Admin only)
        elseif ($action === 'release_escrow') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Creators have read-only access to escrow and cannot release escrow payouts.";
                $messageType = "error";
            } else {
                $ok = DemoDataService::releaseEscrow($campaignId, $user['id']);
                if ($ok) {
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    $message = "Simulated escrow payout of " . formatINR($campaign['budget']) . " released to creator wallet!";
                    $messageType = "success";
                } else {
                    $message = "Unable to release escrow payout. Ensure an active HELD escrow deposit exists, verification checks passed, and the required post retention period has completed.";
                    $messageType = "error";
                }
            }
        }

        // 3b. Release Individual Payment Milestone (Brand Owner / Admin only)
        elseif ($action === 'release_milestone') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Creators have read-only access and cannot release milestone payouts.";
                $messageType = "error";
            } else {
                $milestoneId = (int)($_POST['milestone_id'] ?? 0);
                $res = DemoDataService::releaseMilestoneEscrow($milestoneId, (int)$user['id']);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Milestone payout of " . formatINR((float)($res['amount'] ?? 0)) . " released cleanly (" . ($res['reference_code'] ?? '') . ").";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Unable to release milestone payout.";
                    $messageType = "error";
                }
            }
        }

        // 4. Refund Escrow (Brand Owner / Admin only)
        elseif ($action === 'refund_escrow') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Creators cannot authorize escrow refunds.";
                $messageType = "error";
            } else {
                $reason = trim($_POST['refund_reason'] ?? 'Brand requested simulated refund');
                $ok = DemoDataService::refundEscrow($campaignId, $user['id'], $reason);
                if ($ok) {
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    $message = "Simulated escrow of " . formatINR($campaign['budget']) . " refunded back to brand wallet.";
                    $messageType = "success";
                }
            }
        }

        // 5. Creator Apply to Campaign (Brand-controlled fixed budget)
        elseif ($action === 'apply_campaign') {
            if ($role !== 'creator') {
                $message = "Access denied: Only creators can apply to campaigns.";
                $messageType = "error";
            } else {
                $pitch = trim((string)($_POST['proposal_message'] ?? $_POST['message'] ?? ''));
                $submittedFee = $_POST['proposed_fee'] ?? ($_POST['bid_amount'] ?? null);
                $brandBudget = (float)($campaign['budget'] ?? 0);
                $instaRaw = trim((string)($_POST['instagram_url'] ?? ''));
                $ytRaw = trim((string)($_POST['youtube_url'] ?? ''));
                $portRaw = trim((string)($_POST['portfolio_url'] ?? ''));
                $instaUrl = ($instaRaw !== '') ? crtSanitizeOptionalUrl($instaRaw) : '';
                $ytUrl = ($ytRaw !== '') ? crtSanitizeOptionalUrl($ytRaw) : '';
                $portUrl = ($portRaw !== '') ? crtSanitizeOptionalUrl($portRaw) : '';
                $delivOk = !empty($_POST['deliverables_confirmed']);

                if ($submittedFee !== null && $submittedFee !== '' && abs((float)$submittedFee - $brandBudget) > 0.01) {
                    $message = "Campaign budget is fixed by the brand and cannot be modified.";
                    $messageType = "error";
                } elseif ($pitch === '') {
                    $message = "Please enter your Content Idea / Campaign Pitch.";
                    $messageType = "error";
                } elseif (!$delivOk) {
                    $message = "Please confirm the expected deliverables before applying.";
                    $messageType = "error";
                } elseif ($instaRaw !== '' && $instaUrl === '') {
                    $message = "Please enter a valid Instagram Profile URL.";
                    $messageType = "error";
                } elseif ($ytRaw !== '' && $ytUrl === '') {
                    $message = "Please enter a valid YouTube Channel URL.";
                    $messageType = "error";
                } elseif ($portRaw !== '' && $portUrl === '') {
                    $message = "Please enter a valid Portfolio URL.";
                    $messageType = "error";
                } else {
                    $delivSummary = trim((string)($campaign['deliverable_type'] ?? 'Sponsored Deliverable'))
                        . (!empty($campaign['retention_hours']) ? ' (' . (int)$campaign['retention_hours'] . 'h retention)' : '');
                    $encodedProposal = crtEncodeApplicationDetails([
                        'creator_name' => (string)($user['name'] ?? ''),
                        'creator_email' => (string)($user['email'] ?? ''),
                        'instagram_url' => $instaUrl,
                        'youtube_url' => $ytUrl,
                        'portfolio_url' => $portUrl,
                        'follower_count' => trim((string)($_POST['follower_count'] ?? '')),
                        'engagement_rate' => trim((string)($_POST['engagement_rate'] ?? '')),
                        'pitch' => $pitch,
                        'experience' => trim((string)($_POST['relevant_experience'] ?? '')),
                        'deliverables_confirmed' => true,
                        'deliverables_summary' => $delivSummary,
                        'additional_message' => trim((string)($_POST['additional_message'] ?? '')),
                    ]);
                    $res = DemoDataService::applyToCampaign($campaignId, (int)$user['id'], $encodedProposal, null);
                    if ($res['success']) {
                        $message = "Your application was submitted successfully at the brand-approved budget! Track it in My Applications.";
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Failed to submit application.";
                        $messageType = "error";
                    }
                    $campaign = DemoDataService::getCampaignById($campaignId);
                }
            }
        }

        // 6. Brand Accept Creator Application
        elseif ($action === 'accept_application') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the brand sponsor or admin can accept creator applications.";
                $messageType = "error";
            } else {
                $offerId = (int)($_POST['offer_id'] ?? 0);
                $res = DemoDataService::acceptApplication($offerId, $user['id']);
                if ($res['success']) {
                    $message = "Creator application accepted! Collaboration moved to Awaiting Deposit — click Fund Escrow to reserve payment in simulated escrow.";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Failed to accept application.";
                    $messageType = "error";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 7. Brand Reject Creator Application
        elseif ($action === 'reject_application') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the brand sponsor or admin can reject creator applications.";
                $messageType = "error";
            } else {
                $offerId = (int)($_POST['offer_id'] ?? 0);
                $res = DemoDataService::rejectApplication($offerId, $user['id']);
                if ($res['success']) {
                    $message = "Creator application rejected.";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Failed to reject application.";
                    $messageType = "error";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 8. Brand Invite Creator Directly
        elseif ($action === 'invite_creator') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the brand sponsor or admin can send invitations.";
                $messageType = "error";
            } else {
                $creatorId = (int)($_POST['invited_creator_id'] ?? 0);
                $inviteMsg = trim($_POST['invite_message'] ?? '');
                $res = DemoDataService::inviteCreatorToCampaign($campaignId, $creatorId, $user['id'], $inviteMsg, null);
                if ($res['success']) {
                    $message = "Invitation sent to creator! They will be notified to accept or decline.";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Failed to send invitation.";
                    $messageType = "error";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 8b. Creator Accept or Reject Direct Invitation from Campaign Detail View
        elseif ($action === 'accept_offer' || $action === 'reject_offer') {
            if ($role !== 'creator') {
                $message = "Access denied: Only creators can respond to campaign invitations.";
                $messageType = "error";
            } else {
                $offerId = (int)($_POST['offer_id'] ?? 0);
                if ($action === 'accept_offer') {
                    $ok = DemoDataService::acceptOffer($offerId, (int)$user['id']);
                    if ($ok) {
                        $escCheck = DemoDataService::getCampaignEscrowFundingState($campaignId);
                        $message = !empty($escCheck['is_funded'])
                            ? "Invitation accepted! Escrow is funded and your collaboration is active."
                            : "Invitation Accepted – Awaiting Brand Escrow Deposit.";
                        $messageType = "success";
                    } else {
                        $message = "Unable to accept invitation: it may have already been processed or assigned to another creator.";
                        $messageType = "error";
                    }
                } else {
                    $ok = DemoDataService::declineOffer($offerId, (int)$user['id']);
                    if ($ok) {
                        $message = "Invitation rejected. The brand has been notified and no escrow was created.";
                        $messageType = "success";
                    } else {
                        $message = "Unable to reject invitation: it may have already been processed.";
                        $messageType = "error";
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 9. Admin Approve Campaign
        elseif ($action === 'admin_approve') {
            if (!$isAdmin) {
                $message = "Access denied: Only administrators can approve campaigns.";
                $messageType = "error";
            } else {
                $adminNotes = trim($_POST['admin_notes'] ?? '');
                $ok = DemoDataService::approveCampaign($campaignId, $user['id'], $adminNotes);
                if ($ok) {
                    $message = "Campaign approved by platform administration and opened for creator applications!";
                    $messageType = "success";
                } else {
                    $message = "Failed to approve campaign.";
                    $messageType = "error";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 10. Admin Request Changes
        elseif ($action === 'admin_request_changes') {
            if (!$isAdmin) {
                $message = "Access denied: Only administrators can request campaign changes.";
                $messageType = "error";
            } else {
                $adminNotes = trim($_POST['admin_notes'] ?? '');
                if (empty($adminNotes)) {
                    $message = "Please provide admin notes specifying what changes are required.";
                    $messageType = "error";
                } else {
                    DemoDataService::requestChangesCampaign($campaignId, $user['id'], $adminNotes);
                    $message = "Changes requested. Brand sponsor has been notified.";
                    $messageType = "success";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 11. Admin Reject Campaign
        elseif ($action === 'admin_reject') {
            if (!$isAdmin) {
                $message = "Access denied: Only administrators can reject campaigns.";
                $messageType = "error";
            } else {
                $adminNotes = trim($_POST['admin_notes'] ?? '');
                if (empty($adminNotes)) {
                    $message = "Please provide an explanation for rejecting this campaign.";
                    $messageType = "error";
                } else {
                    DemoDataService::rejectCampaign($campaignId, $user['id'], $adminNotes);
                    $message = "Campaign rejected and simulated escrow funds refunded to brand.";
                    $messageType = "success";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 11b. Toggle Campaign Lock (Brand Owner or Admin)
        elseif ($action === 'toggle_campaign_lock') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the campaign brand sponsor or Admin can lock/unlock campaigns.";
                $messageType = "error";
            } else {
                $lockState = ((string)($_POST['lock_state'] ?? '1')) === '1';
                $res = DemoDataService::toggleBrandCampaignLock($campaignId, (int)$campaign['brand_id'], $lockState, (int)$user['id'], $isAdmin);
                if (!empty($res['success'])) {
                    $message = $lockState ? "Campaign locked. Editing and application/offer changes are disabled." : "Campaign unlocked. Editing and application management restored.";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Unable to update campaign lock state.";
                    $messageType = "error";
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
            }
        }

        // 11c. Brand Reviews Deliverable Content (Approve or Reject directly from Creator Work section)
        elseif ($action === 'review_deliverable') {
            if (!$isOwnerBrand) {
                $message = "Access denied: Only the owning Brand Sponsor can approve or reject submitted work.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $decision = strtoupper(trim((string)($_POST['decision'] ?? '')));
                $notes = trim((string)($_POST['review_notes'] ?? ''));
                $rejReason = trim((string)($_POST['rejection_reason'] ?? ''));
                if ($decision === 'REJECTED' && $rejReason === '' && $notes === '') {
                    $message = "Rejection reason is mandatory. Please explain why the submission does not match campaign requirements.";
                    $messageType = "error";
                } else {
                    $res = DemoDataService::reviewBrandDeliverable($did, (int)$user['id'], $decision, $notes, $rejReason);
                    $campaign = DemoDataService::getCampaignById($campaignId);
                    if (!empty($res['success'])) {
                        $message = $decision === 'APPROVED'
                            ? "Content approved! Stage 2 (40%) milestone is now eligible and retention verification has started."
                            : ($decision === 'REJECTED'
                                ? "Content rejected with reason recorded. The creator has been notified and can submit a corrected URL."
                                : "Revision request sent to creator.");
                        $messageType = "success";
                    } else {
                        $message = $res['error'] ?? "Unable to update deliverable review status.";
                        $messageType = "error";
                    }
                }
            }
        }

        // 11d. Run Single Scheduled Verification Checkpoint (Hour 1 / Hour 12 / Hour 24)
        elseif ($action === 'run_retention_check') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checkpoints.";
                $messageType = "error";
            } else {
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $chkNum = (int)($_POST['check_number'] ?? 0);
                $res = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $chkNum);
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($res['success'])) {
                    $message = "Checkpoint #" . (int)($res['check_number'] ?? $chkNum) . " completed: " . ($res['availability'] ?? ($res['status'] ?? 'Checked')) . " (" . ($res['summary'] ?? '') . ")";
                    $messageType = (($res['status'] ?? '') === 'FAILED' || ($res['availability'] ?? '') === 'Removed') ? 'error' : 'success';
                } else {
                    $message = $res['error'] ?? "Unable to execute verification checkpoint.";
                    $messageType = "error";
                }
            }
        }

        // 11e. Run All Pending/Due Verification Checkpoints (Hour 1, Hour 12, Hour 24) via existing backend retention engine
        elseif ($action === 'run_all_retention_checks') {
            if (!$isOwnerBrand && !$isAdmin) {
                $message = "Access denied: Only the Brand Sponsor or Admin can execute retention verification checks.";
                $messageType = "error";
            } else {
                @set_time_limit(90);
                $did = (int)($_POST['deliverable_id'] ?? ($campaign['deliverable_id'] ?? 0));
                $existingByChk = [];
                if ($did > 0 && Database::isConnected()) {
                    foreach (Database::query("SELECT check_number, status FROM verification_logs WHERE deliverable_id = ? AND check_number IN (1,2,3) ORDER BY id DESC", [$did]) as $vlr) {
                        $cN = (int)$vlr['check_number'];
                        if (!isset($existingByChk[$cN])) {
                            $existingByChk[$cN] = strtoupper((string)$vlr['status']);
                        }
                    }
                }
                $executedMsgs = [];
                $hadError = false;
                $firstErr = '';
                foreach ([1, 2, 3] as $targetCk) {
                    if (($existingByChk[$targetCk] ?? 'PENDING') === 'VERIFIED') {
                        continue;
                    }
                    $r = DemoDataService::runBrandRetentionCheck($did, (int)$campaign['brand_id'], (int)$user['id'], $targetCk);
                    if (empty($r['success'])) {
                        $hadError = true;
                        if ($firstErr === '') {
                            $firstErr = (string)($r['error'] ?? "Unable to execute check #{$targetCk}.");
                        }
                        break;
                    }
                    $stOut = (string)($r['availability'] ?? ($r['status'] ?? 'Checked'));
                    $executedMsgs[] = "Check #{$targetCk}: {$stOut}";
                    if (($r['status'] ?? '') === 'FAILED' || ($r['availability'] ?? '') === 'Removed') {
                        $hadError = true;
                        break;
                    }
                }
                $campaign = DemoDataService::getCampaignById($campaignId);
                if (!empty($executedMsgs)) {
                    $message = "Retention verification executed (" . implode(' • ', $executedMsgs) . ").";
                    $messageType = $hadError ? 'error' : 'success';
                } else {
                    $message = $firstErr !== '' ? $firstErr : "All retention verification checkpoints (Hour 1, Hour 12, Hour 24) have already passed.";
                    $messageType = $firstErr !== '' ? 'error' : 'success';
                }
            }
        }

        // 12. Raise Dispute
        elseif ($action === 'raise_dispute') {
            $reason = trim($_POST['dispute_reason'] ?? '');
            $details = trim($_POST['dispute_details'] ?? '');
            if (empty($reason) || empty($details)) {
                $message = "Please provide both a reason and clear details for the dispute.";
                $messageType = "error";
            } else {
                $res = DemoDataService::raiseDispute($campaignId, $user['id'], $reason, $details);
                if ($res['success']) {
                    $message = "Dispute case submitted! CreatorTrust Compliance has been alerted and will mediate the resolution.";
                    $messageType = "success";
                } else {
                    $message = $res['error'] ?? "Failed to submit dispute.";
                    $messageType = "error";
                }
            }
            $campaign = DemoDataService::getCampaignById($campaignId);
        }
    }
}

$escrowState = DemoDataService::getCampaignEscrowFundingState($campaignId);
$effectiveDisplayStatus = (string)($escrowState['effective_status'] ?? $campaign['status']);
if (!$escrowState['is_funded'] && !$escrowState['is_cancelled'] && (!empty($campaign['selected_creator_id']) || $effectiveDisplayStatus === 'AWAITING_PAYMENT')) {
    $topStatusLabel = 'AWAITING DEPOSIT';
    $statusClass = 'pending';
} else {
    $topStatusLabel = str_replace('_', ' ', $effectiveDisplayStatus);
    $statusClass = strtolower(str_replace('_', '-', $effectiveDisplayStatus));
}
$logs = DemoDataService::getVerificationLogs($campaignId, !empty($campaign['selected_creator_id']) ? (int)$campaign['selected_creator_id'] : null);
$milestoneSummary = DemoDataService::getCampaignMilestoneSummary($campaignId);
$applications = DemoDataService::getOffers(null, null, $campaignId, 'APPLICATION');
$invitations = DemoDataService::getOffers(null, null, $campaignId, 'INVITATION');
$disputes = DemoDataService::getDisputes($campaignId);
$allCreators = array_filter(DemoDataService::getUsers(), fn($u) => $u['role'] === 'creator' && ($u['status'] ?? 'ACTIVE') !== 'SUSPENDED');

// Check if current logged-in creator has already applied or been invited
$userHasApplied = false;
$userExistingOffer = null;
if ($role === 'creator') {
    foreach (array_merge($applications, $invitations) as $off) {
        if ((int)($off['creator_id'] ?? ($off['creator_user_id'] ?? 0)) === (int)$user['id']) {
            $userHasApplied = true;
            $userExistingOffer = $off;
            break;
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="content-area">
        <!-- Top Breadcrumb -->
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 22px; flex-wrap: wrap; gap: 10px;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <a href="<?= BASE_URL ?>/<?= $isAssignedCreator ? 'contracts.php' : ($role === 'brand' ? 'brand.php?tab=campaigns' : 'campaigns/index.php') ?>" class="section-link">&larr; Back to <?= $isAssignedCreator ? 'My Contracts' : 'My Campaigns' ?></a>
                <span style="color: var(--text-muted);">&bull;</span>
                <span style="color: var(--text-secondary); font-size: 0.85rem; font-family: var(--font-mono);">
                    Contract #<?= $role === 'creator' ? 'CT-CNT-' : 'CT-CMP-' ?><?= str_pad((string)$campaign['id'], 4, '0', STR_PAD_LEFT) ?>
                </span>
                <span style="color: var(--text-muted);">&bull;</span>
                <span style="font-size: 0.8rem; color: var(--text-muted); font-weight: 600;">
                    Category: <?= htmlspecialchars($campaign['category'] ?? 'General') ?>
                </span>
            </div>
            <div>
                <span class="status-pill <?= htmlspecialchars($statusClass) ?>" id="ctTopEscrowStatusPill" style="padding: 6px 14px; font-size: 0.8rem;">
                    <?= htmlspecialchars($topStatusLabel) ?>
                </span>
            </div>
        </div>

        <?php if ($message): ?>
        <div style="padding: 14px 18px; border-radius: var(--radius-md); margin-bottom: 24px; font-size: 0.88rem; display: flex; align-items: center; gap: 12px; background: <?= $messageType === 'success' ? 'var(--status-success-bg)' : 'var(--status-error-bg)' ?>; color: <?= $messageType === 'success' ? 'var(--status-success)' : 'var(--status-error)' ?>; border: 1px solid currentColor;">
            <?php if ($messageType === 'success'): ?>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
            <?php else: ?>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <?php endif; ?>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <?php endif; ?>

        <!-- ADMIN GOVERNANCE / APPROVAL BANNER -->
        <?php if ($campaign['status'] === 'PENDING_APPROVAL'): ?>
            <div style="background: #FFFBF0; border: 1.5px solid #F59E0B; border-radius: var(--radius-md); padding: 20px; margin-bottom: 24px;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap;">
                    <div>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                            <span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: #F59E0B;"></span>
                            <strong style="font-size: 0.95rem; color: #92400E; text-transform: uppercase; letter-spacing: 0.05em;">
                                Pending Admin Compliance Approval
                            </strong>
                        </div>
                        <p style="font-size: 0.85rem; color: #78350F; line-height: 1.5; margin: 0;">
                            This campaign is undergoing platform compliance verification. Once approved by an administrator, it will be published to the creator opportunity marketplace.
                        </p>
                    </div>

                    <?php if ($role === 'admin'): ?>
                    <!-- Admin Quick Action Controls -->
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <form method="POST" action="" style="display: inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="admin_approve">
                            <button type="submit" class="action-btn-primary" style="background: var(--status-success); border-color: var(--status-success); font-size: 0.82rem; padding: 8px 16px;">
                                &check; Approve Campaign
                            </button>
                        </form>

                        <button type="button" onclick="document.getElementById('admin-changes-box').style.display='block'" class="btn-card-details" style="font-size: 0.82rem; padding: 8px 14px; color: #92400E; border-color: #F59E0B;">
                            Request Changes
                        </button>

                        <button type="button" onclick="document.getElementById('admin-reject-box').style.display='block'" class="btn-card-details" style="font-size: 0.82rem; padding: 8px 14px; color: var(--status-error); border-color: rgba(140,28,25,0.4);">
                            Reject
                        </button>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($role === 'admin'): ?>
                <!-- Hidden Admin Changes Box -->
                <div id="admin-changes-box" style="display: none; margin-top: 16px; padding-top: 16px; border-top: 1px solid rgba(245,158,11,0.3);">
                    <form method="POST" action="" style="display: flex; flex-direction: column; gap: 8px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="admin_request_changes">
                        <label style="font-size: 0.8rem; font-weight: 700; color: #78350F;">Admin Notes for Brand (Specify Required Updates):</label>
                        <input type="text" name="admin_notes" placeholder="e.g. Please clarify audio deliverable specs or increase retention window..." required class="form-input" style="font-size: 0.82rem;">
                        <div style="display: flex; gap: 8px; margin-top: 4px;">
                            <button type="submit" class="action-btn-primary" style="font-size: 0.8rem; padding: 8px 16px;">Send Changes Request</button>
                            <button type="button" onclick="document.getElementById('admin-changes-box').style.display='none'" class="btn-card-details" style="font-size: 0.8rem; padding: 8px 12px;">Cancel</button>
                        </div>
                    </form>
                </div>

                <!-- Hidden Admin Reject Box -->
                <div id="admin-reject-box" style="display: none; margin-top: 16px; padding-top: 16px; border-top: 1px solid rgba(140,28,25,0.3);">
                    <form method="POST" action="" style="display: flex; flex-direction: column; gap: 8px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="admin_reject">
                        <label style="font-size: 0.8rem; font-weight: 700; color: var(--status-error);">Admin Rejection Justification:</label>
                        <input type="text" name="admin_notes" placeholder="e.g. Prohibited sponsored category or invalid terms..." required class="form-input" style="font-size: 0.82rem;">
                        <div style="display: flex; gap: 8px; margin-top: 4px;">
                            <button type="submit" class="action-btn-primary" style="background: var(--status-error); border-color: var(--status-error); font-size: 0.8rem; padding: 8px 16px;">Confirm Rejection & Refund</button>
                            <button type="button" onclick="document.getElementById('admin-reject-box').style.display='none'" class="btn-card-details" style="font-size: 0.8rem; padding: 8px 12px;">Cancel</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        <?php elseif ($campaign['status'] === 'CHANGES_REQUESTED'): ?>
            <div style="background: #FEF3C7; border: 1.5px solid #F59E0B; border-radius: var(--radius-md); padding: 18px; margin-bottom: 24px; color: #92400E;">
                <strong>Admin Requested Updates:</strong> <?= htmlspecialchars($campaign['admin_notes'] ?? 'Please review campaign details.') ?>
            </div>
        <?php elseif ($campaign['status'] === 'REJECTED'): ?>
            <div style="background: var(--status-error-bg); border: 1.5px solid var(--status-error); border-radius: var(--radius-md); padding: 18px; margin-bottom: 24px; color: var(--status-error);">
                <strong>Campaign Rejected by Platform Admin:</strong> <?= htmlspecialchars($campaign['admin_notes'] ?? 'Violated platform listing guidelines.') ?>
            </div>
        <?php endif; ?>

        <!-- ACTIVE DISPUTE BANNER IF APPLICABLE -->
        <?php if (!empty($disputes)): ?>
            <?php foreach ($disputes as $disp): ?>
                <?php if (in_array($disp['status'], ['OPEN', 'UNDER_REVIEW'])): ?>
                <div style="background: #FFF1F0; border: 1.5px solid #CF1322; border-radius: var(--radius-md); padding: 20px; margin-bottom: 24px;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;">
                        <div>
                            <span class="status-pill cancelled" style="font-size: 0.72rem; margin-bottom: 6px;">DISPUTE UNDER MEDIATION</span>
                            <h3 style="font-size: 1.05rem; font-weight: 700; color: #A8071A; margin-top: 4px;">
                                Case #CT-DSP-<?= str_pad((string)$disp['id'], 3, '0', STR_PAD_LEFT) ?>: <?= htmlspecialchars($disp['reason']) ?>
                            </h3>
                            <p style="font-size: 0.85rem; color: #434343; margin-top: 6px; line-height: 1.5;">
                                <?= htmlspecialchars($disp['details']) ?>
                            </p>
                            <div style="font-size: 0.78rem; color: #8C8C8C; margin-top: 6px;">
                                Raised by <strong><?= htmlspecialchars($disp['raised_by_name'] ?? 'Party') ?></strong> on <?= date('M d, Y H:i', strtotime($disp['created_at'])) ?>. Admin is currently reviewing evidence.
                            </div>
                        </div>
                        <?php if ($role === 'admin'): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=disputes" class="action-btn-primary" style="font-size: 0.8rem; padding: 8px 14px;">
                            Resolve in Admin Console &rarr;
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>

        <!-- Campaign Header Banner Card -->
        <div class="card-panel" style="margin-bottom: 28px; border-color: var(--border-cream);">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; flex-wrap: wrap;">
                <div style="flex: 1; min-width: 300px;">
                    <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px; flex-wrap: wrap;">
                        <span class="platform-pill <?= strtolower($campaign['platform']) ?>">
                            <?= ucfirst(htmlspecialchars($campaign['platform'])) ?> Deliverable
                        </span>
                        <?php if (!empty($campaign['is_locked'])): ?>
                        <span class="status-pill cancelled" style="font-size:0.74rem;">Locked</span>
                        <?php endif; ?>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">
                            Format: <strong><?= htmlspecialchars($campaign['deliverable_type']) ?></strong>
                        </span>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">&bull;</span>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">
                            Follower Reach: <strong><?= htmlspecialchars($campaign['follower_range'] ?? 'Any') ?></strong>
                        </span>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">&bull;</span>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">
                            Payment: <strong><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', (string)($campaign['preferred_payment_method'] ?? 'SIMULATED_ESCROW'))))) ?></strong>
                        </span>
                        <?php $viewRetDays = (int)($campaign['retention_days'] ?? 0); ?>
                        <?php if ($viewRetDays > 0): ?>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">&bull;</span>
                        <span style="font-size: 0.78rem; color: var(--text-muted);">
                            Post Retention: <strong><?= $viewRetDays ?> Days</strong>
                        </span>
                        <?php endif; ?>
                    </div>

                    <h1 style="font-family: var(--font-editorial); font-size: 1.85rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 10px;">
                        <?= htmlspecialchars($role === 'creator' ? crtDisplayTitle($campaign['title']) : $campaign['title']) ?>
                    </h1>

                    <div style="display: flex; align-items: center; gap: 16px; font-size: 0.85rem; color: var(--text-secondary); flex-wrap: wrap;">
                        <span>Brand Sponsor: <strong style="color: var(--text-main);"><?= htmlspecialchars($role === 'creator' ? crtDisplayBrandName($campaign['brand_name']) : $campaign['brand_name']) ?></strong></span>
                        <span>&bull;</span>
                        <span>Assigned Creator: <strong style="color: var(--text-main);"><?= htmlspecialchars($campaign['creator_name']) ?></strong></span>
                        <span>&bull;</span>
                        <span>Deadline: <strong style="color: var(--text-main);"><?= date('M d, Y', strtotime($campaign['deadline'])) ?></strong></span>
                    </div>
                </div>

                <div style="text-align: right; background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px 24px; max-width: 340px;" id="ctEscrowCommitmentCard">
                    <div style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase;">Simulated Escrow Commitment</div>
                    <div style="font-size: 2.1rem; font-weight: 800; color: var(--color-burgundy); font-family: var(--font-mono);">
                        <?= formatINR($campaign['budget']) ?>
                    </div>
                    <?php if ($escrowState['is_funded']): ?>
                        <div style="font-size: 0.76rem; color: var(--status-success); font-weight: 700; margin-top: 2px;">
                            &check; <?= $escrowState['is_settled'] ? 'Escrow Settled &amp; Released' : 'Amount Secured &bull; Funds Held in Ledger' ?>
                        </div>
                        <div style="margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--border-subtle); text-align: left; font-size: 0.74rem; color: var(--text-secondary); display: flex; flex-direction: column; gap: 3px;">
                            <div>Ref ID: <strong style="font-family: var(--font-mono); color: var(--text-main);"><?= htmlspecialchars($escrowState['tx_reference'] ?: ('ESC-2026-' . str_pad((string)$campaign['id'], 6, '0', STR_PAD_LEFT))) ?></strong></div>
                            <div>Method: <strong style="color: var(--text-main);"><?= htmlspecialchars($escrowState['payment_method'] ?: 'Simulated Escrow') ?></strong></div>
                            <div>Deposited: <strong style="color: var(--text-main);"><?= !empty($escrowState['deposited_at']) ? date('M d, Y H:i', strtotime($escrowState['deposited_at'])) : 'Recorded' ?></strong></div>
                            <?php if ($isOwnerBrand || $isAdmin):
                                $fundedInvRec = PaymentGatewayService::getPaymentInvoice((int)$campaign['id']);
                                if ($fundedInvRec):
                            ?>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:5px;">
                                <a href="<?= BASE_URL ?>/invoice.php?campaign_id=<?= (int)$campaign['id'] ?>" class="btn-card-details" style="font-size:0.71rem;padding:4px 8px;">View Receipt</a>
                                <a href="<?= BASE_URL ?>/invoice.php?campaign_id=<?= (int)$campaign['id'] ?>&amp;download=1" class="btn-card-details" style="font-size:0.71rem;padding:4px 8px;">Download Receipt &darr;</a>
                            </div>
                            <?php endif; endif; ?>
                        </div>
                    <?php elseif (!$escrowState['is_cancelled']): ?>
                        <div style="font-size: 0.76rem; color: var(--status-error); font-weight: 700; margin-top: 2px;">
                            &bull; Funds Not Deposited
                        </div>
                        <div style="margin-top: 8px; padding: 8px 10px; border-radius: 8px; background: rgba(220,38,38,0.1); border: 1px solid rgba(220,38,38,0.3); color: #DC2626; font-size: 0.74rem; font-weight: 700; text-align: left;">
                            Awaiting brand escrow deposit<?= $escrowState['is_failed_deposit'] ? ' (Last attempt failed — please retry)' : '' ?>.
                        </div>
                        <?php if ($isOwnerBrand): ?>
                        <button type="button" id="ctOpenFundEscrowBtn" data-ct-open-fund-modal="1" class="action-btn-primary" style="width: 100%; justify-content: center; margin-top: 10px; background: linear-gradient(135deg, #F59E0B 0%, #FFB800 100%); border: 1px solid #D97706; color: #061A38; font-weight: 800; box-shadow: 0 4px 12px rgba(245, 158, 11, 0.25);">
                            Fund Escrow &ndash; <?= formatINR($campaign['budget']) ?>
                        </button>
                        <?php endif; ?>
                    <?php else: ?>
                        <div style="font-size: 0.76rem; color: var(--status-error); font-weight: 700; margin-top: 2px;">
                            &times; <?= htmlspecialchars(ucwords(strtolower($campaign['status']))) ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($isOwnerBrand || $isAdmin):
                        $lockFormId = 'ctLockCampForm_' . (int)$campaign['id'];
                        $isCampLockedNow = !empty($campaign['is_locked']);
                    ?>
                    <form method="POST" id="<?= $lockFormId ?>" style="margin-top:10px;">
                        <input type="hidden" name="csrf_token" value="<?= Auth::csrfToken() ?>">
                        <input type="hidden" name="action" value="toggle_campaign_lock">
                        <input type="hidden" name="lock_state" value="<?= $isCampLockedNow ? '0' : '1' ?>">
                        <button type="button" class="brd-btn-outline btn-outline brd-btn-sm" onclick="return ctOpenConfirmModal({formId:'<?= $lockFormId ?>',title:'<?= $isCampLockedNow ? 'Unlock Campaign' : 'Lock Campaign' ?>',campaignName:<?= htmlspecialchars(json_encode((string)($campaign['title'] ?? '')), ENT_QUOTES) ?>,message:'<?= $isCampLockedNow ? 'Unlock this campaign and restore editing/application changes?' : 'Lock this campaign to prevent edits and application changes? (Does not deposit escrow funds.)' ?>',confirmLabel:'<?= $isCampLockedNow ? 'Unlock' : 'Lock' ?>'});">
                            <?= $isCampLockedNow ? 'Unlock Campaign' : 'Lock Campaign' ?>
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Creative Guidelines & Requirements Details -->
            <?php if (!empty($campaign['requirements']) || !empty($campaign['description'])): ?>
            <div style="margin-top: 18px; padding: 14px 18px; background: var(--bg-main); border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);">
                <div style="font-size: 0.76rem; font-weight: 700; color: var(--color-burgundy); text-transform: uppercase; margin-bottom: 6px;">
                    Campaign Brief & Deliverable Requirements
                </div>
                <p style="font-size: 0.84rem; color: var(--text-main); line-height: 1.55; margin-bottom: 8px;">
                    <?= nl2br(htmlspecialchars($role === 'creator' ? crtDisplayCopy($campaign['description']) : $campaign['description'])) ?>
                </p>
                <?php if (!empty($campaign['requirements'])): ?>
                <div style="font-size: 0.82rem; color: var(--text-secondary); line-height: 1.5; border-top: 1px dashed var(--border-subtle); padding-top: 8px;">
                    <strong>Mandatory Guidelines:</strong> <?= nl2br(htmlspecialchars($campaign['requirements'])) ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Campaign Lifecycle Progress Steps -->
            <div style="margin-top: 24px; padding-top: 20px; border-top: 1px solid var(--border-subtle);">
                <div style="font-size: 0.74rem; font-weight: 700; color: var(--text-muted); margin-bottom: 12px; text-transform: uppercase; letter-spacing: 0.05em;">
                    Campaign Collaboration Progression Flow
                </div>
                <div style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 6px;">
                    <?php 
                    $stages = ['PENDING_APPROVAL', 'APPROVED', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED'];
                    $flowStatusCheck = (!$escrowState['has_active_hold'] && !$escrowState['is_settled'] && !$escrowState['is_cancelled'])
                        ? ($campaign['status'] === 'PENDING_APPROVAL' ? 'PENDING_APPROVAL' : 'APPROVED')
                        : $campaign['status'];
                    $currentStageIdx = array_search($flowStatusCheck, $stages);
                    if ($flowStatusCheck === 'OFFERED' || $flowStatusCheck === 'ACCEPTED' || $flowStatusCheck === 'AWAITING_PAYMENT') {
                        $currentStageIdx = 1;
                    } elseif ($currentStageIdx === false) {
                        $currentStageIdx = 4;
                    }
                    foreach ($stages as $idx => $stg): 
                        $isPast = $idx < $currentStageIdx;
                        $isCurrent = $idx === $currentStageIdx;
                        $stgCls = $isCurrent ? 'is-current' : ($isPast ? 'is-past' : 'is-future');
                    ?>
                    <div class="ct-stage-pill <?= $stgCls ?>">
                        <?= str_replace('_', ' ', $stg) ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <?php if ($role === 'creator' && !empty($userExistingOffer) && strtoupper((string)($userExistingOffer['offer_type'] ?? '')) === 'INVITATION'):
            $invOfferSt = strtoupper((string)($userExistingOffer['status'] ?? 'PENDING'));
        ?>
        <div id="invitationResponseCard" class="card-panel" style="margin-bottom: 24px; border: 1.5px solid var(--border-cream);">
            <div class="panel-header">
                <div>
                    <h2>Brand Collaboration Invitation</h2>
                    <p>Direct sponsorship invitation with brand-fixed campaign compensation</p>
                </div>
                <span class="status-pill <?= strtolower($invOfferSt) ?>">
                    <?= $invOfferSt === 'ACCEPTED' && !$escrowState['is_funded'] ? 'ACCEPTED – AWAITING DEPOSIT' : htmlspecialchars($invOfferSt) ?>
                </span>
            </div>
            <?php if ($invOfferSt === 'PENDING'): ?>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;background:var(--bg-main);padding:14px 16px;border-radius:10px;border:1px solid var(--border-subtle);">
                    <div>
                        <div style="font-weight:700;color:var(--text-main);">Fixed Campaign Amount: <span style="font-family:var(--font-mono);"><?= formatINR((float)($userExistingOffer['offered_amount'] ?? $campaign['budget'])) ?></span></div>
                        <?php if (!empty($userExistingOffer['message'])): ?>
                        <div style="font-size:0.83rem;color:var(--text-secondary);margin-top:4px;"><?= htmlspecialchars((string)$userExistingOffer['message']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <form method="POST" action="" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="accept_offer">
                            <input type="hidden" name="offer_id" value="<?= (int)$userExistingOffer['id'] ?>">
                            <button type="submit" class="crt-btn-gold">Accept Invitation</button>
                        </form>
                        <form method="POST" action="" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="reject_offer">
                            <input type="hidden" name="offer_id" value="<?= (int)$userExistingOffer['id'] ?>">
                            <button type="submit" class="crt-btn-danger-outline">Reject Invitation</button>
                        </form>
                    </div>
                </div>
            <?php elseif ($invOfferSt === 'ACCEPTED' && !$escrowState['is_funded']): ?>
                <div style="padding:14px 16px;background:#FFFBEB;border:1px solid #FDE68A;border-radius:10px;color:#92400E;font-weight:700;font-size:0.86rem;">
                    Invitation Accepted – Awaiting Brand Escrow Deposit. Deliverable submission unlocks as soon as the brand funds escrow.
                </div>
            <?php elseif ($invOfferSt === 'ACCEPTED' && $escrowState['is_funded']): ?>
                <div style="padding:14px 16px;background:var(--status-success-bg);border:1px solid rgba(40,108,56,0.3);border-radius:10px;color:var(--status-success);font-weight:700;font-size:0.86rem;">
                    &check; Brand has secured <?= formatINR((float)$campaign['budget']) ?> in escrow. You can now submit your deliverable below.
                </div>
            <?php else: ?>
                <div style="padding:14px 16px;background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:10px;color:var(--text-secondary);font-size:0.84rem;">
                    Invitation status: <strong><?= htmlspecialchars(ucwords(strtolower($invOfferSt))) ?></strong>.
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ========================================================================= -->
        <!-- CREATOR APPLICATION SECTION (For Creators on Approved Open Campaigns) -->
        <!-- ========================================================================= -->
        <?php if ($role === 'creator' && $campaign['status'] === 'APPROVED' && empty($campaign['selected_creator_id'])): ?>
        <div id="apply" class="card-panel" style="margin-bottom: 28px; border: 1.5px solid var(--border-cream);">
            <div class="panel-header">
                <div>
                    <h2>Apply to Collaborate on this Campaign</h2>
                    <p>Pitch your channel integration, propose your rate, and request sponsorship assignment</p>
                </div>
            </div>

            <?php if ($userHasApplied): ?>
                <div style="padding: 16px; background: var(--status-success-bg); border: 1px solid rgba(40,108,56,0.3); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: space-between;">
                    <div>
                        <div style="font-weight: 700; color: var(--status-success); font-size: 0.9rem; margin-bottom: 4px;">
                            &check; Application Submitted & Under Review
                        </div>
                        <div style="font-size: 0.82rem; color: var(--text-secondary);">
                            You applied for <strong><?= formatINR($userExistingOffer['offered_amount'] ?? $campaign['budget']) ?></strong> on <?= date('M d, Y', strtotime($userExistingOffer['created_at'])) ?>. The brand sponsor will review and respond.
                        </div>
                    </div>
                    <span class="status-pill verifying">PENDING BRAND REVIEW</span>
                </div>
            <?php else:
                $creatorViewDefaults = DemoDataService::getCreatorApplicationDefaults((int)$user['id']);
            ?>
                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 18px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="apply_campaign">

                    <!-- Section A: Campaign Information -->
                    <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px;">
                        <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--crt-navy, #061A38); margin-bottom: 12px;">
                            Section A &ndash; Campaign Information
                        </div>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px;">
                            <div style="background: #FFFFFF; border: 1px solid var(--border-subtle); border-radius: 8px; padding: 10px 12px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Brand &amp; Category</div>
                                <div style="font-weight: 700; color: var(--text-main); margin-top: 2px;"><?= htmlspecialchars(crtDisplayBrandName($campaign['brand_name'])) ?> &bull; <?= htmlspecialchars($campaign['category'] ?? 'General') ?></div>
                            </div>
                            <div style="background: #FFFFFF; border: 1px solid var(--border-subtle); border-radius: 8px; padding: 10px 12px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Platform &amp; Deadline</div>
                                <div style="font-weight: 700; color: var(--text-main); margin-top: 2px;"><?= ucfirst(htmlspecialchars($campaign['platform'])) ?> &bull; <?= date('M d, Y', strtotime($campaign['deadline'])) ?></div>
                            </div>
                            <div style="background: #FFFBEB; border: 1.5px solid #FDE68A; border-radius: 8px; padding: 10px 12px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Campaign Budget (INR)</div>
                                <div style="font-family: var(--font-mono); font-size: 1.2rem; font-weight: 800; color: #061A38; margin-top: 2px;"><?= formatINR($campaign['budget']) ?></div>
                                <div style="font-size: 0.7rem; font-weight: 700; color: #92400E;">Brand-approved fixed amount</div>
                            </div>
                        </div>
                    </div>

                    <!-- Section B: Creator Information -->
                    <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px;">
                        <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #061A38; margin-bottom: 12px;">
                            Section B &ndash; Creator Information
                        </div>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px;">
                            <div class="form-group">
                                <label class="form-label">Creator Name *</label>
                                <input type="text" value="<?= htmlspecialchars($creatorViewDefaults['creator_name']) ?>" readonly class="form-input" style="background: #EFF4FB; font-weight: 700;">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Email Address *</label>
                                <input type="email" value="<?= htmlspecialchars($creatorViewDefaults['creator_email']) ?>" readonly class="form-input" style="background: #EFF4FB; font-weight: 700;">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Instagram Profile URL</label>
                                <input type="text" name="instagram_url" value="<?= htmlspecialchars($creatorViewDefaults['instagram_url']) ?>" placeholder="https://instagram.com/yourhandle" class="form-input">
                            </div>
                            <div class="form-group">
                                <label class="form-label">YouTube Channel URL (Optional)</label>
                                <input type="text" name="youtube_url" value="<?= htmlspecialchars($creatorViewDefaults['youtube_url']) ?>" placeholder="https://youtube.com/@yourchannel" class="form-input">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Portfolio URL</label>
                                <input type="text" name="portfolio_url" value="<?= htmlspecialchars($creatorViewDefaults['portfolio_url']) ?>" placeholder="https://yourportfolio.com" class="form-input">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Follower Count (Optional)</label>
                                <input type="text" name="follower_count" value="<?= htmlspecialchars($creatorViewDefaults['follower_count']) ?>" placeholder="e.g. 50,000" class="form-input">
                            </div>
                            <div class="form-group" style="grid-column: 1 / -1;">
                                <label class="form-label">Average Engagement Rate (Optional)</label>
                                <input type="text" name="engagement_rate" value="<?= htmlspecialchars($creatorViewDefaults['engagement_rate']) ?>" placeholder="e.g. 4.8%" class="form-input">
                            </div>
                        </div>
                    </div>

                    <!-- Section C: Collaboration Proposal -->
                    <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px; display: flex; flex-direction: column; gap: 12px;">
                        <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #061A38;">
                            Section C &ndash; Collaboration Proposal
                        </div>
                        <div class="form-group">
                            <label class="form-label">Content Idea / Campaign Pitch *</label>
                            <textarea name="proposal_message" rows="5" required placeholder="Explain how you plan to promote the brand, key storytelling angle, and audience alignment..." class="form-textarea"></textarea>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Relevant Experience (Optional)</label>
                            <textarea name="relevant_experience" rows="3" placeholder="Share previous brand collaborations..." class="form-textarea"><?= htmlspecialchars($creatorViewDefaults['experience']) ?></textarea>
                        </div>
                        <div style="background: #FFFFFF; border: 1px solid var(--border-subtle); border-radius: 8px; padding: 12px;">
                            <div style="font-size: 0.74rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Expected Deliverables</div>
                            <div style="font-weight: 700; color: var(--text-main); margin-top: 2px;"><?= htmlspecialchars($campaign['deliverable_type']) ?> (<?= (int)$campaign['retention_hours'] ?>h retention)</div>
                            <?php if (!empty($campaign['requirements'])): ?>
                            <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;"><?= htmlspecialchars($campaign['requirements']) ?></div>
                            <?php endif; ?>
                            <label style="display: flex; align-items: flex-start; gap: 8px; margin-top: 8px; font-size: 0.82rem; font-weight: 600; cursor: pointer;">
                                <input type="checkbox" name="deliverables_confirmed" value="1" required style="margin-top: 3px;">
                                <span>I confirm I can complete these expected deliverables within deadline and retention conditions. *</span>
                            </label>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Additional Message (Optional)</label>
                            <textarea name="additional_message" rows="2" placeholder="Any extra notes for the brand..." class="form-textarea"></textarea>
                        </div>
                    </div>

                    <div style="display: flex; justify-content: flex-end; gap: 10px;">
                        <a href="<?= BASE_URL ?>/campaigns/index.php?view=available" class="btn-card-details" style="padding: 10px 18px;">Cancel</a>
                        <button type="submit" class="crt-btn-gold" style="padding: 11px 22px;">Apply Now</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ========================================================================= -->
        <!-- BRAND ASSOCIATED CREATORS & APPLICATIONS SUMMARY (When Creator Assigned or Managing) -->
        <!-- ========================================================================= -->
        <?php if ($isOwnerBrand):
            $assignedCreatorId = (int)($campaign['selected_creator_id'] ?? 0);
            $assignedCreatorRow = $assignedCreatorId > 0 ? DemoDataService::getUserById($assignedCreatorId) : null;
        ?>
        <div class="card-panel" style="margin-bottom: 24px;">
            <div class="panel-header">
                <div>
                    <h2>Associated Creators &amp; Collaborators</h2>
                    <p>Onboarded creators, participation summary, and application count (<?= count($applications) ?> received)</p>
                </div>
                <a href="<?= BASE_URL ?>/brand.php?tab=applications&amp;campaign_id=<?= (int)$campaign['id'] ?>" class="btn-card-details" style="font-size:0.78rem;">View Applications (<?= count($applications) ?>)</a>
            </div>
            <?php if ($assignedCreatorRow):
                $acAv = crtAvatarUrl($assignedCreatorRow['avatar_url'] ?? '', $assignedCreatorRow['name'] ?? 'Creator', $assignedCreatorId, BASE_URL);
                $acAvSvg = crtAvatarSvg($assignedCreatorRow['name'] ?? 'Creator', $assignedCreatorId);
            ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;background:#F4F8FF;border:1px solid #D9E4F2;border-radius:12px;padding:12px 16px;">
                <div style="display:flex;align-items:center;gap:12px;">
                    <img src="<?= htmlspecialchars($acAv) ?>" data-fallback="<?= htmlspecialchars($acAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="" style="width:46px;height:46px;border-radius:50%;object-fit:cover;border:2px solid #F2B705;">
                    <div>
                        <div style="font-weight:800;color:#061A38;font-size:0.95rem;"><?= htmlspecialchars($assignedCreatorRow['name']) ?></div>
                        <div style="font-size:0.78rem;color:#64748B;"><?= htmlspecialchars($assignedCreatorRow['handle'] ?? '@creator') ?> &bull; <?= ucfirst(htmlspecialchars($assignedCreatorRow['platform'] ?? $campaign['platform'])) ?></div>
                    </div>
                </div>
                <div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;font-size:0.8rem;">
                    <?php if (!empty($assignedCreatorRow['followers_count'])): ?>
                    <div>Followers: <strong><?= number_format((int)$assignedCreatorRow['followers_count']) ?></strong></div>
                    <?php endif; ?>
                    <?php if (!empty($assignedCreatorRow['engagement_rate'])): ?>
                    <div>Engagement: <strong style="color:#15803D;"><?= number_format((float)$assignedCreatorRow['engagement_rate'], 1) ?>%</strong></div>
                    <?php endif; ?>
                    <span class="status-pill <?= $escrowState['is_funded'] ? 'ready-for-release' : 'pending' ?>">
                        <?= $escrowState['is_funded'] ? 'Funds Held &bull; Active' : 'Accepted &ndash; Awaiting Deposit' ?>
                    </span>
                </div>
            </div>
            <?php else: ?>
            <div style="padding:14px 16px;background:#FAFBFD;border:1px solid #E2E8F0;border-radius:10px;font-size:0.84rem;color:#64748B;">
                <strong>No creators onboarded yet.</strong> Review incoming applications below or invite verified creators from Discover Creators.
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ========================================================================= -->
        <!-- BRAND APPLICATIONS & INVITATION SECTION (For Brand Owner or Admin) -->
        <!-- ========================================================================= -->
        <?php if (($role === 'brand' && (int)$campaign['brand_id'] === (int)$user['id']) || $role === 'admin'): ?>
            <?php if (in_array($campaign['status'], ['APPROVED', 'PENDING_APPROVAL', 'OFFERED', 'DRAFT']) && empty($campaign['selected_creator_id'])): ?>
            <div id="applications" class="card-panel" style="margin-bottom: 28px;">
                <div class="panel-header">
                    <div>
                        <h2>Creator Applications Received (<?= count($applications) ?>)</h2>
                        <p>Review applicant pitches, audience alignment, and accept to lock simulated escrow</p>
                    </div>
                </div>

                <?php if (empty($applications)): ?>
                    <div style="text-align: center; padding: 24px; color: var(--text-muted); font-size: 0.85rem;">
                        No creators have applied yet. Once approved, verified creators can discover and apply for this campaign.
                    </div>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 14px;">
                        <?php foreach ($applications as $app):
                            $appMeta = crtParseApplicationDetails((string)($app['message'] ?? ''));
                        ?>
                        <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 16px; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 14px;">
                            <div style="display: flex; align-items: flex-start; gap: 14px; flex: 1; min-width: 280px;">
                                <img src="<?= htmlspecialchars(crtAvatarUrl($app['creator_avatar'] ?? '', (string)($app['creator_name'] ?? 'Creator'), (int)($app['creator_id'] ?? 1), BASE_URL)) ?>" data-fallback="<?= htmlspecialchars(crtAvatarSvg((string)($app['creator_name'] ?? 'Creator'), (int)($app['creator_id'] ?? 1))) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="Creator" style="width: 44px; height: 44px; border-radius: 50%; object-fit: cover;">
                                <div style="flex: 1;">
                                    <div style="font-weight: 700; color: var(--text-main); font-size: 0.95rem;">
                                        <?= htmlspecialchars($appMeta['creator_name'] ?: $app['creator_name']) ?>
                                    </div>
                                    <div style="font-size: 0.78rem; color: var(--text-muted);">
                                        <?= htmlspecialchars($app['creator_handle']) ?>
                                        <?php if (!empty($appMeta['creator_email']) || !empty($app['creator_email'])): ?>
                                            &bull; <?= htmlspecialchars($appMeta['creator_email'] ?: $app['creator_email']) ?>
                                        <?php endif; ?>
                                        &bull; <?= ucfirst($app['creator_platform'] ?? 'creator') ?> &bull; Applied <?= date('M d, Y', strtotime($app['created_at'])) ?>
                                    </div>
                                    <p style="font-size: 0.83rem; color: var(--text-main); margin-top: 8px; line-height: 1.5;">
                                        <strong>Content Idea / Pitch:</strong> <?= nl2br(htmlspecialchars($appMeta['pitch'])) ?>
                                    </p>
                                    <?php if (!empty($appMeta['experience'])): ?>
                                    <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;">
                                        <strong>Relevant Experience:</strong> <?= nl2br(htmlspecialchars($appMeta['experience'])) ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($appMeta['additional_message'])): ?>
                                    <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;">
                                        <strong>Additional Message:</strong> <?= nl2br(htmlspecialchars($appMeta['additional_message'])) ?>
                                    </div>
                                    <?php endif; ?>
                                    <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 8px; font-size: 0.76rem; color: var(--text-secondary);">
                                        <?php if (!empty($appMeta['follower_count'])): ?>
                                            <span><strong>Followers:</strong> <?= htmlspecialchars($appMeta['follower_count']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($appMeta['engagement_rate'])): ?>
                                            <span><strong>Engagement:</strong> <?= htmlspecialchars($appMeta['engagement_rate']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($appMeta['instagram_url'])): ?>
                                            <a href="<?= htmlspecialchars($appMeta['instagram_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">Instagram &nearr;</a>
                                        <?php endif; ?>
                                        <?php if (!empty($appMeta['youtube_url'])): ?>
                                            <a href="<?= htmlspecialchars($appMeta['youtube_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">YouTube &nearr;</a>
                                        <?php endif; ?>
                                        <?php if (!empty($appMeta['portfolio_url'])): ?>
                                            <a href="<?= htmlspecialchars($appMeta['portfolio_url']) ?>" target="_blank" rel="noopener noreferrer" style="color: var(--color-burgundy); font-weight: 700; text-decoration: underline;">Portfolio &nearr;</a>
                                        <?php endif; ?>
                                        <?php if (!empty($appMeta['deliverables_confirmed'])): ?>
                                            <span style="color: var(--status-success); font-weight: 700;">&check; Deliverables Confirmed</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>

                            <div style="display: flex; align-items: center; gap: 18px;">
                                <div style="text-align: right;">
                                    <div style="font-size: 0.72rem; color: var(--text-muted);">Campaign Budget (Fixed)</div>
                                    <div style="font-size: 1.25rem; font-weight: 800; color: var(--color-burgundy); font-family: var(--font-mono);">
                                        <?= formatINR($app['offered_amount']) ?>
                                    </div>
                                    <span class="status-pill <?= strtolower($app['status']) ?>" style="font-size: 0.68rem;"><?= htmlspecialchars($app['status']) ?></span>
                                </div>

                                <?php if ($app['status'] === 'PENDING'): ?>
                                <div style="display: flex; gap: 8px;">
                                    <form method="POST" action="">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="accept_application">
                                        <input type="hidden" name="offer_id" value="<?= $app['id'] ?>">
                                        <button type="submit" class="action-btn-primary" style="background: var(--status-success); border-color: var(--status-success); font-size: 0.8rem; padding: 8px 16px;">
                                            &check; Accept Application
                                        </button>
                                    </form>
                                    <form method="POST" action="">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="reject_application">
                                        <input type="hidden" name="offer_id" value="<?= $app['id'] ?>">
                                        <button type="submit" class="btn-card-details" style="font-size: 0.8rem; padding: 8px 12px; color: var(--status-error); border-color: rgba(140,28,25,0.3);">
                                            Decline
                                        </button>
                                    </form>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- Direct Creator Invitation Selector -->
                <div style="margin-top: 20px; padding-top: 18px; border-top: 1px solid var(--border-subtle);">
                    <details>
                        <summary style="font-size: 0.84rem; font-weight: 700; color: var(--color-burgundy); cursor: pointer;">
                            + Or Invite a Specific Verified Creator Directly
                        </summary>
                        <form method="POST" action="" class="invite-form-grid" style="margin-top: 14px;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="invite_creator">

                            <div>
                                <label class="form-label" style="font-size: 0.78rem;">Select Creator</label>
                                <select name="invited_creator_id" class="form-select" style="font-size: 0.82rem;" required>
                                    <option value="">-- Choose verified creator --</option>
                                    <?php foreach ($allCreators as $cr): ?>
                                    <option value="<?= $cr['id'] ?>"><?= htmlspecialchars($cr['name']) ?> (<?= htmlspecialchars($cr['handle']) ?> &bull; <?= ucfirst($cr['platform']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="form-label" style="font-size: 0.78rem;">Fixed Campaign Budget (₹)</label>
                                <input type="number" step="100" name="offered_amount" value="<?= htmlspecialchars((string)$campaign['budget']) ?>" readonly class="form-input" style="font-size: 0.82rem; font-family: var(--font-mono); font-weight: 700; opacity: 0.85;">
                            </div>
                            <div>
                                <label class="form-label" style="font-size: 0.78rem;">Invitation Note</label>
                                <input type="text" name="invite_message" placeholder="Custom note..." class="form-input" style="font-size: 0.82rem;">
                            </div>
                            <div>
                                <button type="submit" class="action-btn-primary" style="font-size: 0.82rem; padding: 10px 16px;">
                                    Send Invite
                                </button>
                            </div>
                        </form>
                    </details>
                </div>
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <!-- Two Columns Layout: Left = Main Content (or Submission); Right = Compact Verification Checkpoints (Brand) or Escrow (Creator) -->
        <div class="campaign-split-grid">
            <!-- Left: Deliverable Details (Brand Review Preview OR Creator/Admin URL Submission Form) -->
            <div class="card-panel" style="padding: 18px;">
                <?php if ($isOwnerBrand && !$isAdmin):
                    $brandDelivReviewSt = strtoupper((string)($campaign['brand_review_status'] ?? 'PENDING'));
                    $hasFundedSubmit = !empty($escrowState['is_funded']) && !empty($campaign['content_url']);
                    $delivIdCur = (int)($campaign['deliverable_id'] ?? 0);
                    $verifLinkHref = BASE_URL . '/brand.php?tab=deliverables&campaign_id=' . (int)$campaign['id']
                        . ($assignedCreatorId > 0 ? '&creator_id=' . $assignedCreatorId : '');
                    $snapshotsHref = BASE_URL . '/brand.php?tab=deliverables&campaign_id=' . (int)$campaign['id']
                        . ($delivIdCur > 0 ? '&deliverable_id=' . $delivIdCur : '')
                        . '#brd-section-snapshots';

                    $brReviewPillClass = match ($brandDelivReviewSt) {
                        'APPROVED' => 'ready-for-release',
                        'REJECTED' => 'rejected',
                        'REVISION_REQUESTED' => 'verifying',
                        default => 'pending',
                    };
                    $brReviewLabel = match ($brandDelivReviewSt) {
                        'APPROVED' => 'Approved by Brand',
                        'REJECTED' => 'Rejected — Resubmission Needed',
                        'REVISION_REQUESTED' => 'Corrections Requested',
                        default => 'Pending Brand Review',
                    };
                    $subPlatLabel = ucfirst((string)($campaign['deliverable_platform'] ?? ($campaign['platform'] ?? 'Social')));
                    $subTimeFormatted = !empty($campaign['deliverable_submitted_at'])
                        ? date('M d, Y H:i', strtotime((string)$campaign['deliverable_submitted_at']))
                        : 'Pending';

                    $revHistoryList = json_decode((string)($campaign['revision_history'] ?? '[]'), true);
                    if (!is_array($revHistoryList)) {
                        $revHistoryList = [];
                    }

                    // Stage 2 (40% Content Approved) lookup for inline release once approved
                    $stage2Milestone = null;
                    foreach (($milestoneSummary['milestones'] ?? []) as $msCand) {
                        if (strtoupper((string)($msCand['condition_code'] ?? '')) === 'CONTENT_APPROVED' || (int)($msCand['milestone_order'] ?? 0) === 2) {
                            $stage2Milestone = $msCand;
                            break;
                        }
                    }

                    // Index verification logs cleanly by check_number 1, 2, 3 (latest record per checkpoint)
                    $checkpointByNum = [];
                    foreach ($logs as $lgRow) {
                        $cn = (int)($lgRow['check_number'] ?? 0);
                        if ($cn >= 1 && $cn <= 3 && !isset($checkpointByNum[$cn])) {
                            $checkpointByNum[$cn] = $lgRow;
                        }
                    }
                    $checkpointSpecs = [
                        1 => ['title' => 'Hour 1 – Initial Verification', 'window' => 'Initial public link & live availability probe'],
                        2 => ['title' => 'Hour 12 – Mid-window Verification', 'window' => 'Mid-window persistence & content retention probe'],
                        3 => ['title' => 'Hour 24 – Final Verification', 'window' => 'Final 24h retention check prior to payout release'],
                    ];
                ?>
                <div class="panel-header" style="align-items:flex-start;">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                            <h2 style="margin:0;">Creator Work &amp; Verification Progress</h2>
                            <?php if ($hasFundedSubmit): ?>
                                <span class="status-pill <?= htmlspecialchars($brReviewPillClass) ?>"><?= htmlspecialchars($brReviewLabel) ?></span>
                            <?php endif; ?>
                            <span class="status-pill <?= ((int)($campaign['verified_checks'] ?? 0) >= 3) ? 'ready-for-release' : 'pending' ?>">
                                Verification: <?= (int)($campaign['verified_checks'] ?? 0) ?> / <?= (int)($campaign['total_checks'] ?? 3) ?>
                            </span>
                        </div>
                        <p>Inspect creator deliverables, approve or reject work, and monitor Hour 1 / 12 / 24 verification checkpoints</p>
                    </div>
                    <a href="<?= htmlspecialchars($verifLinkHref) ?>" style="font-size:0.76rem;font-weight:700;color:var(--color-burgundy);white-space:nowrap;text-decoration:none;">Verification &rarr;</a>
                </div>

                <!-- Campaign & Creator Context Strip -->
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 12px;background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:10px;margin-bottom:12px;">
                    <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                        <?php if ($assignedCreatorRow):
                            $cwAv = crtAvatarUrl($assignedCreatorRow['avatar_url'] ?? '', (string)($assignedCreatorRow['name'] ?? 'Creator'), $assignedCreatorId, BASE_URL);
                            $cwAvSvg = crtAvatarSvg((string)($assignedCreatorRow['name'] ?? 'Creator'), $assignedCreatorId);
                        ?>
                            <img src="<?= htmlspecialchars($cwAv) ?>" data-fallback="<?= htmlspecialchars($cwAvSvg) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;" alt="<?= htmlspecialchars((string)$assignedCreatorRow['name']) ?>" style="width:38px;height:38px;border-radius:50%;object-fit:cover;border:2px solid #FFB800;flex-shrink:0;">
                            <div style="min-width:0;">
                                <div style="font-weight:800;color:var(--text-main);font-size:0.88rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                    <?= htmlspecialchars((string)$assignedCreatorRow['name']) ?>
                                    <span style="font-weight:600;color:var(--text-muted);font-size:0.75rem;"><?= htmlspecialchars((string)($assignedCreatorRow['handle'] ?? '')) ?></span>
                                </div>
                                <div style="font-size:0.75rem;color:var(--text-secondary);">
                                    Platform: <strong><?= htmlspecialchars($subPlatLabel) ?></strong> &bull; Campaign: <strong><?= htmlspecialchars((string)$campaign['title']) ?></strong>
                                </div>
                            </div>
                        <?php else: ?>
                            <div style="font-size:0.81rem;color:var(--text-muted);">No creator onboarded yet for <strong><?= htmlspecialchars((string)$campaign['title']) ?></strong>.</div>
                        <?php endif; ?>
                    </div>
                    <?php if ($hasFundedSubmit): ?>
                    <div style="text-align:right;font-size:0.74rem;color:var(--text-secondary);">
                        <div>Submitted On</div>
                        <strong style="color:var(--text-main);font-family:var(--font-mono);"><?= htmlspecialchars($subTimeFormatted) ?></strong>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($hasFundedSubmit): ?>
                    <!-- Submitted URL + Direct Open + Brand Review Controls -->
                    <div style="padding:12px 14px;background:var(--bg-main);border-radius:var(--radius-md);border:1px solid var(--border-subtle);font-size:0.82rem;">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
                            <strong style="color:var(--text-main);">Submitted Deliverable URL</strong>
                            <a href="<?= htmlspecialchars((string)$campaign['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="btn-card-details" style="font-size:0.76rem;padding:6px 12px;">
                                Open Submitted URL &nearr;
                            </a>
                        </div>
                        <div style="font-family:var(--font-mono);font-size:0.77rem;color:var(--text-secondary);word-break:break-all;padding:8px 10px;background:var(--bg-card);border:1px solid var(--border-subtle);border-radius:8px;">
                            <a href="<?= htmlspecialchars((string)$campaign['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:inherit;text-decoration:underline;"><?= htmlspecialchars((string)$campaign['content_url']) ?></a>
                        </div>

                        <?php if (!empty($campaign['rejection_reason']) && in_array($brandDelivReviewSt, ['REJECTED', 'REVISION_REQUESTED'], true)): ?>
                        <div style="margin-top:10px;padding:10px 12px;border-radius:8px;background:rgba(220,38,38,0.08);border:1px solid rgba(220,38,38,0.28);color:#B91C1C;font-size:0.79rem;">
                            <strong><?= $brandDelivReviewSt === 'REJECTED' ? 'Rejection Reason Sent to Creator:' : 'Corrections Requested:' ?></strong>
                            <span><?= htmlspecialchars((string)$campaign['rejection_reason']) ?></span>
                            <?php if (!empty($campaign['brand_review_notes']) && $campaign['brand_review_notes'] !== $campaign['rejection_reason']): ?>
                                <span> &mdash; <?= htmlspecialchars((string)$campaign['brand_review_notes']) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <!-- Direct Approve / Reject / Stage 2 Payout Controls -->
                        <?php if (!in_array(strtoupper((string)$campaign['status']), ['SETTLED', 'CANCELLED'], true)): ?>
                        <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--border-subtle);display:flex;flex-direction:column;gap:10px;">
                            <?php if (in_array($brandDelivReviewSt, ['PENDING', 'REVISION_REQUESTED'], true)):
                                $appFormId = 'ctApproveWorkForm_' . $delivIdCur;
                            ?>
                            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                                <form method="POST" action="" id="<?= $appFormId ?>" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="action" value="review_deliverable">
                                    <input type="hidden" name="deliverable_id" value="<?= $delivIdCur ?>">
                                    <input type="hidden" name="decision" value="APPROVED">
                                    <input type="hidden" name="review_notes" value="Work inspected and approved against campaign requirements.">
                                    <button type="button" class="action-btn-primary" style="background:#15803D;border-color:#15803D;color:#FFFFFF;font-size:0.8rem;padding:8px 16px;" onclick="return ctOpenConfirmModal({formId:'<?= $appFormId ?>',title:'Confirm Content Approval',campaignName:<?= htmlspecialchars(json_encode((string)($campaign['title'] ?? '')), ENT_QUOTES) ?>,message:'Confirm that you inspected the submitted URL and approve this deliverable? This unlocks Stage 2 (<?= $stage2Milestone ? number_format((float)$stage2Milestone['percentage'], 0) : '40' ?>%) milestone eligibility and begins automated retention verification.',confirmLabel:'Approve Work'});">
                                        &check; Approve Work
                                    </button>
                                </form>
                                <button type="button" class="btn-card-details" style="color:#DC2626;border-color:rgba(220,38,38,0.45);font-size:0.8rem;padding:8px 14px;" onclick="var b=document.getElementById('ctRejectWorkBox_<?= $delivIdCur ?>'); if(b){ b.hidden=!b.hidden; }">
                                    &times; Reject Work
                                </button>
                            </div>
                            <form method="POST" action="" id="ctRejectWorkBox_<?= $delivIdCur ?>" hidden style="padding:12px;border-radius:10px;background:rgba(220,38,38,0.05);border:1px solid rgba(220,38,38,0.25);display:flex;flex-direction:column;gap:8px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="review_deliverable">
                                <input type="hidden" name="deliverable_id" value="<?= $delivIdCur ?>">
                                <input type="hidden" name="decision" value="REJECTED">
                                <label style="font-size:0.77rem;font-weight:700;color:#B91C1C;" for="ctRejReasonInp_<?= $delivIdCur ?>">Mandatory Rejection Reason (Creator will be notified &amp; allowed to resubmit) *</label>
                                <textarea id="ctRejReasonInp_<?= $delivIdCur ?>" name="rejection_reason" rows="2" required placeholder="Explain what is missing or unrelated to the campaign brief..." class="form-textarea" style="font-size:0.8rem;"></textarea>
                                <div style="display:flex;gap:8px;justify-content:flex-end;">
                                    <button type="button" class="btn-card-details" style="font-size:0.76rem;" onclick="document.getElementById('ctRejectWorkBox_<?= $delivIdCur ?>').hidden=true;">Cancel</button>
                                    <button type="submit" class="action-btn-primary" style="background:#DC2626;border-color:#DC2626;color:#FFFFFF;font-size:0.78rem;padding:7px 14px;">Submit Rejection</button>
                                </div>
                            </form>
                            <?php elseif ($brandDelivReviewSt === 'REJECTED'): ?>
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 12px;border-radius:8px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.3);font-size:0.79rem;color:#92400E;">
                                <strong>Submission rejected &mdash; awaiting corrected URL from creator.</strong>
                                <span>Stage 2 &amp; retention checks remain paused.</span>
                            </div>
                            <?php elseif ($brandDelivReviewSt === 'APPROVED'): ?>
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 12px;border-radius:8px;background:var(--status-success-bg);border:1px solid rgba(40,108,56,0.3);font-size:0.8rem;color:var(--status-success);">
                                <strong>&check; Work Approved by Brand</strong>
                                <?php if ($stage2Milestone):
                                    $s2St = strtoupper((string)($stage2Milestone['status'] ?? 'PENDING'));
                                    $s2Amt = (float)($stage2Milestone['amount'] ?? 0);
                                    $s2Pct = number_format((float)($stage2Milestone['percentage'] ?? 40), 0);
                                ?>
                                    <?php if ($s2St === 'ELIGIBLE'):
                                        $s2FormId = 'ctStage2RelForm_' . (int)$stage2Milestone['id'];
                                    ?>
                                    <form method="POST" action="" id="<?= $s2FormId ?>" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="release_milestone">
                                        <input type="hidden" name="milestone_id" value="<?= (int)$stage2Milestone['id'] ?>">
                                        <button type="button" class="action-btn-primary" style="background:linear-gradient(135deg,#F59E0B,#FFB800);border-color:#D97706;color:#061A38;font-weight:800;font-size:0.78rem;padding:6px 14px;" onclick="return ctOpenConfirmModal({formId:'<?= $s2FormId ?>',title:'Release Stage 2 (<?= $s2Pct ?>%) Milestone',campaignName:<?= htmlspecialchars(json_encode((string)($campaign['title'] ?? '')), ENT_QUOTES) ?>,amountFormatted:<?= htmlspecialchars(json_encode(formatINR($s2Amt)), ENT_QUOTES) ?>,message:'Release the <?= $s2Pct ?>% Content Approved milestone once to the creator wallet? Final 50% stays locked until retention passes.',confirmLabel:'Release <?= formatINR($s2Amt) ?>'});">
                                            Release <?= $s2Pct ?>% Milestone (<?= formatINR($s2Amt) ?>)
                                        </button>
                                    </form>
                                    <?php elseif ($s2St === 'RELEASED'): ?>
                                    <span style="font-weight:800;">&check; Stage 2 (<?= $s2Pct ?>%) Released (<?= formatINR($s2Amt) ?>)</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($revHistoryList)): ?>
                        <details style="margin-top:10px;">
                            <summary style="cursor:pointer;font-size:0.76rem;font-weight:700;color:var(--text-secondary);">Submission &amp; Review History (<?= count($revHistoryList) ?>)</summary>
                            <div style="display:flex;flex-direction:column;gap:6px;margin-top:8px;max-height:150px;overflow-y:auto;">
                                <?php foreach (array_reverse($revHistoryList) as $rh): ?>
                                <div style="padding:7px 10px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border-subtle);font-size:0.74rem;">
                                    <div style="display:flex;justify-content:space-between;font-weight:700;color:var(--text-main);">
                                        <span><?= htmlspecialchars(str_replace('_', ' ', (string)($rh['event'] ?? 'EVENT'))) ?></span>
                                        <span style="color:var(--text-muted);font-family:var(--font-mono);"><?= htmlspecialchars((string)($rh['at'] ?? '')) ?></span>
                                    </div>
                                    <?php if (!empty($rh['content_url'])): ?>
                                    <div style="font-family:var(--font-mono);font-size:0.71rem;color:var(--text-secondary);word-break:break-all;"><?= htmlspecialchars((string)$rh['content_url']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($rh['note'])): ?>
                                    <div style="color:var(--text-secondary);margin-top:2px;"><?= htmlspecialchars((string)$rh['note']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php endif; ?>
                    </div>
                <?php elseif (empty($escrowState['is_funded'])): ?>
                    <div style="padding:20px 16px;text-align:center;background:var(--bg-main);border:1px dashed var(--border-subtle);border-radius:12px;color:var(--text-secondary);font-size:0.84rem;margin-bottom:4px;">
                        <strong>Escrow deposit required first.</strong> Complete the simulated escrow deposit before the creator can submit deliverables or start verification checks (0 / 3).
                    </div>
                <?php else: ?>
                    <div style="padding:20px 16px;text-align:center;background:var(--bg-main);border:1px dashed var(--border-subtle);border-radius:12px;color:var(--text-secondary);font-size:0.84rem;margin-bottom:4px;">
                        <strong>Waiting for creator submission.</strong> Escrow is held &mdash; once the assigned creator submits their live content URL, review and verification controls will appear here (0 / 3).
                    </div>
                <?php endif; ?>
                <?php else:
                    $viewDelivRow = Database::isConnected()
                        ? Database::fetch("SELECT * FROM deliverables WHERE campaign_id = ? AND creator_id = ? ORDER BY id DESC LIMIT 1", [$campaignId, (int)$user['id']])
                        : null;
                    $vdBrandRev = strtoupper((string)($viewDelivRow['brand_review_status'] ?? ''));
                    $vdStatus = strtoupper((string)($viewDelivRow['status'] ?? ''));
                    $vdLinkSt = strtoupper((string)($viewDelivRow['link_status'] ?? ''));
                    $vdFailed = $viewDelivRow && ($vdStatus === 'FAILED' || in_array($vdLinkSt, ['FAILED', 'INVALID_LINK', 'INACCESSIBLE'], true));
                    $vdCanSubmit = !empty($escrowState['has_active_hold'])
                        && (!$viewDelivRow || in_array($vdBrandRev, ['REJECTED', 'REVISION_REQUESTED'], true) || $vdFailed)
                        && !in_array(strtoupper((string)$campaign['status']), ['SETTLED', 'CANCELLED', 'REJECTED', 'DRAFT', 'AWAITING_PAYMENT'], true);
                ?>
                <div class="panel-header">
                    <div>
                        <h2>Content Deliverable Submission</h2>
                        <p>Submit your published HTTPS content URL for Brand Review &amp; retention verification</p>
                    </div>
                </div>

                <!-- URL Submission Form -->
                <div style="background: var(--bg-main); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 18px;">
                    <?php if ($viewDelivRow && in_array($vdBrandRev, ['REJECTED', 'REVISION_REQUESTED'], true)):
                        $rejDateStr = !empty($viewDelivRow['reviewed_at']) ? date('M d, Y H:i', strtotime((string)$viewDelivRow['reviewed_at'])) : 'Recently';
                        $rejReasonDisplay = trim((string)($viewDelivRow['rejection_reason'] ?: $viewDelivRow['brand_review_notes'] ?: ''));
                        $rejNotesExtra = trim((string)($viewDelivRow['brand_review_notes'] ?? ''));
                    ?>
                    <div id="ctCreatorRejectionPanel" style="margin-bottom: 16px; padding: 14px 16px; background: rgba(220,38,38,0.08); border: 1px solid rgba(220,38,38,0.32); border-left: 4px solid #DC2626; border-radius: var(--radius-md); font-size: 0.83rem;">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                            <strong style="color:#DC2626;font-size:0.88rem;"><?= $vdBrandRev === 'REJECTED' ? 'Rejected by Brand' : 'Corrections Requested by Brand' ?></strong>
                            <span class="status-pill pending" style="font-size:0.68rem;">Resubmission Required</span>
                        </div>
                        <div style="color:var(--text-secondary);font-size:0.78rem;margin-bottom:6px;">
                            Brand: <strong style="color:var(--text-main);"><?= htmlspecialchars((string)($campaign['brand_name'] ?? 'Brand Sponsor')) ?></strong> &bull;
                            Rejection Date: <strong style="color:var(--text-main);font-family:var(--font-mono);"><?= htmlspecialchars($rejDateStr) ?></strong>
                        </div>
                        <div style="padding:8px 10px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border-subtle);color:var(--text-main);margin-bottom:6px;">
                            <strong>Rejection Reason:</strong> <?= htmlspecialchars($rejReasonDisplay) ?>
                            <?php if ($rejNotesExtra !== '' && $rejNotesExtra !== $rejReasonDisplay): ?>
                                <div style="margin-top:4px;color:var(--text-secondary);"><?= htmlspecialchars($rejNotesExtra) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($viewDelivRow['content_url'])): ?>
                        <div style="font-size:0.74rem;color:var(--text-muted);word-break:break-all;">
                            Previous Submitted URL: <span style="font-family:var(--font-mono);"><?= htmlspecialchars((string)$viewDelivRow['content_url']) ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if ($vdCanSubmit): ?>
                    <h3 style="font-size: 0.95rem; font-weight: 700; color: var(--color-burgundy); margin-bottom: 6px;">
                        <?= $viewDelivRow ? 'Submit Corrected Content URL' : 'Submit Published Content URL' ?>
                    </h3>
                    <p style="font-size: 0.8rem; color: var(--text-secondary); margin-bottom: 14px;">
                        Enter your live published link on YouTube, Instagram, TikTok, Facebook, X, or LinkedIn. Do not reuse rejected sample links.
                    </p>

                    <form method="POST" action="" style="display: flex; flex-direction: column; gap: 12px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="submit_url">

                        <div>
                            <input type="url" name="content_url" value="" placeholder="Paste your published content URL here (https://...)" required class="form-input" style="font-family: var(--font-mono); font-size: 0.84rem;">
                        </div>
                        <div>
                            <textarea name="submission_note" rows="2" placeholder="Optional submission note for the brand (e.g. key talking points covered, reel caption details)..." class="form-input" style="font-size:0.82rem;"></textarea>
                        </div>
                        <div>
                            <button type="submit" class="action-btn-primary" style="padding: 10px 18px; white-space: nowrap; font-size: 0.82rem;">
                                <?= $viewDelivRow ? 'Submit Corrected URL' : 'Submit Content' ?>
                            </button>
                        </div>
                    </form>
                    <?php elseif ($viewDelivRow): ?>
                    <div style="padding: 12px 14px; background: <?= $vdBrandRev === 'APPROVED' ? 'var(--status-success-bg)' : '#EFF6FF' ?>; border-radius: var(--radius-sm); border: 1px solid <?= $vdBrandRev === 'APPROVED' ? 'rgba(40,108,56,0.3)' : '#BFDBFE' ?>; font-size: 0.82rem; color: <?= $vdBrandRev === 'APPROVED' ? 'var(--status-success)' : '#1E40AF' ?>;">
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                            <strong><?= $vdBrandRev === 'APPROVED' ? 'Content Approved by Brand — Stage 2 Eligible & Retention Tracking Active' : 'Content Submitted — Awaiting Brand Review' ?></strong>
                            <a href="<?= htmlspecialchars((string)$viewDelivRow['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--color-burgundy); font-weight:700; text-decoration:underline; font-size:0.78rem;">
                                Open Submitted Link &nearr;
                            </a>
                        </div>
                        <div style="font-family:var(--font-mono); font-size:0.76rem; margin-top:6px; word-break:break-all;">
                            <?= htmlspecialchars((string)$viewDelivRow['content_url']) ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div style="padding: 14px; font-size: 0.82rem; color: var(--text-secondary);">
                        Content submission opens automatically as soon as the Brand Sponsor completes escrow funding.
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($isOwnerBrand && !$isAdmin):
                $hasAnyPendingCk = false;
                foreach ([1, 2, 3] as $ckProbeNum) {
                    $ckProbeSt = strtoupper((string)($checkpointByNum[$ckProbeNum]['status'] ?? 'PENDING'));
                    if ($ckProbeSt !== 'VERIFIED') {
                        $hasAnyPendingCk = true;
                        break;
                    }
                }
                $canRunAllChecks = $hasFundedSubmit
                    && $brandDelivReviewSt === 'APPROVED'
                    && !in_array(strtoupper((string)$campaign['status']), ['SETTLED', 'CANCELLED'], true)
                    && $hasAnyPendingCk;
            ?>
            <!-- Right Column for Brand: Compact Verification Checkpoints (Hour 1, Hour 12, Hour 24) + View Snapshots & Run Checks -->
            <div class="card-panel" id="ctBrandVerificationCard" style="padding: 18px;">
                <div class="panel-header" style="margin-bottom: 10px; padding-bottom: 8px; align-items: center;">
                    <div>
                        <h2 style="margin:0; font-size:1.02rem;">Verification Checkpoints</h2>
                        <p style="margin:2px 0 0; font-size:0.76rem;">Hour 1, Hour 12 &amp; Hour 24 retention status</p>
                    </div>
                    <span class="status-pill <?= ((int)($campaign['verified_checks'] ?? 0) >= 3) ? 'ready-for-release' : 'pending' ?>" style="font-size:0.7rem;">
                        <?= (int)($campaign['verified_checks'] ?? 0) ?> / <?= (int)($campaign['total_checks'] ?? 3) ?> Passed
                    </span>
                </div>

                <div class="ct-verif-checkpoints-compact-stack">
                    <?php foreach ($checkpointSpecs as $ckNum => $ckMeta):
                        $lg = $checkpointByNum[$ckNum] ?? null;
                        $rawLogSt = strtoupper((string)($lg['status'] ?? 'PENDING'));
                        $ckUiLabel = $rawLogSt === 'VERIFIED' ? 'PASSED' : (in_array($rawLogSt, ['FAILED', 'INCONCLUSIVE'], true) ? 'FAILED' : 'PENDING');
                        $ckBadgeCls = $ckUiLabel === 'PASSED' ? 'ready-for-release' : ($ckUiLabel === 'FAILED' ? 'rejected' : 'pending');
                        $ckBorderCol = $ckUiLabel === 'PASSED' ? 'rgba(22,163,74,0.38)' : ($ckUiLabel === 'FAILED' ? 'rgba(220,38,38,0.4)' : 'rgba(245,158,11,0.38)');
                        $ckTintBg = $ckUiLabel === 'PASSED' ? 'rgba(22,163,74,0.06)' : ($ckUiLabel === 'FAILED' ? 'rgba(220,38,38,0.06)' : 'rgba(245,158,11,0.04)');
                        $ckTimeStr = !empty($lg['executed_at']) ? date('M d, H:i', strtotime((string)$lg['executed_at'])) : 'Pending';
                        $ckHttpCode = !empty($lg['http_status_code']) ? ('HTTP ' . (int)$lg['http_status_code']) : '—';
                        $ckAccessLabel = $ckUiLabel === 'PASSED'
                            ? 'Accessible & Retained'
                            : ($rawLogSt === 'INCONCLUSIVE' ? 'Unavailable' : ($rawLogSt === 'FAILED' ? 'Removed / Broken' : 'Pending'));
                        $ckFailReason = trim((string)($lg['error_details'] ?? ''));
                        $canRunCk = $hasFundedSubmit
                            && $brandDelivReviewSt === 'APPROVED'
                            && !in_array(strtoupper((string)$campaign['status']), ['SETTLED', 'CANCELLED'], true)
                            && $ckUiLabel !== 'PASSED';
                    ?>
                    <div class="ct-verif-cp-card" style="background:var(--bg-main);background-image:linear-gradient(180deg, <?= $ckTintBg ?> 0%, transparent 36px);border:1px solid <?= $ckBorderCol ?>;">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                            <strong style="font-size:0.8rem;color:var(--text-main);"><?= htmlspecialchars($ckMeta['title']) ?></strong>
                            <span class="status-pill <?= htmlspecialchars($ckBadgeCls) ?>" style="font-size:0.64rem;padding:2px 7px;flex-shrink:0;"><?= htmlspecialchars($ckUiLabel) ?></span>
                        </div>
                        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;font-size:0.71rem;color:var(--text-secondary);padding:6px 8px;border-radius:7px;background:var(--bg-card);border:1px solid var(--border-subtle);">
                            <div><span style="color:var(--text-muted);display:block;font-size:0.62rem;text-transform:uppercase;">HTTP</span><strong style="font-family:var(--font-mono);color:var(--text-main);"><?= htmlspecialchars($ckHttpCode) ?></strong></div>
                            <div><span style="color:var(--text-muted);display:block;font-size:0.62rem;text-transform:uppercase;">Executed</span><strong style="font-family:var(--font-mono);color:var(--text-main);"><?= htmlspecialchars($ckTimeStr) ?></strong></div>
                            <div><span style="color:var(--text-muted);display:block;font-size:0.62rem;text-transform:uppercase;">Access</span><strong style="color:var(--text-main);"><?= htmlspecialchars($ckAccessLabel) ?></strong></div>
                        </div>
                        <?php if ($ckUiLabel === 'FAILED' && $ckFailReason !== ''): ?>
                        <div style="font-size:0.7rem;color:#B91C1C;font-weight:600;"><?= htmlspecialchars($ckFailReason) ?></div>
                        <?php endif; ?>
                        <?php if ($canRunCk): ?>
                        <form method="POST" action="" style="margin:0;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="run_retention_check">
                            <input type="hidden" name="deliverable_id" value="<?= $delivIdCur ?>">
                            <input type="hidden" name="check_number" value="<?= $ckNum ?>">
                            <button type="submit" class="btn-card-details ct-single-run-btn" style="width:100%;justify-content:center;font-size:0.73rem;padding:4px 8px;">
                                <?= $ckUiLabel === 'FAILED' ? 'Retry Check #' . $ckNum : 'Run Check' ?>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="ct-verif-action-bar" style="margin-top:12px;padding-top:10px;border-top:1px solid var(--border-subtle);">
                    <a href="<?= htmlspecialchars($snapshotsHref) ?>" id="ctViewSnapshotsBtn" class="btn-card-details" style="font-size:0.79rem; padding:7px 13px; font-weight:700; color:var(--color-burgundy); border-color:var(--border-subtle); flex:1; justify-content:center;">
                        View Snapshots &rarr;
                    </a>
                    <form method="POST" action="" id="ctRunAllChecksForm" style="margin:0; display:flex; align-items:center; gap:8px; flex:1;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="run_all_retention_checks">
                        <input type="hidden" name="deliverable_id" value="<?= $delivIdCur ?>">
                        <button type="submit" id="ctRunAllChecksBtn" class="action-btn-primary" style="font-size:0.79rem; padding:7px 14px; width:100%; justify-content:center;" <?= $canRunAllChecks ? '' : 'disabled' ?>>
                            Run Checks
                        </button>
                    </form>
                </div>
                <div id="ctRunChecksLoadingStatus" style="display:none; font-size:0.75rem; font-weight:600; color:var(--text-secondary); margin-top:6px;">
                    Running live verification checks...
                </div>
            </div>
            <?php else: ?>
            <!-- Right: Escrow & Settlement (Read-Only for Creators; Controls for Admin) -->
            <div class="card-panel" style="padding: 18px;">
                <div class="panel-header" style="margin-bottom: 12px; padding-bottom: 10px;">
                    <div>
                        <?php if ($role === 'creator'): ?>
                        <h2 style="margin:0;">Escrow &amp; Settlement Status</h2>
                        <p style="margin:2px 0 0;">Read-only escrow custody monitor</p>
                        <?php else: ?>
                        <h2 style="margin:0;">Simulated Escrow Controls</h2>
                        <p style="margin:2px 0 0;">Escrow summary &amp; settlement</p>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                    $escTotalAmt = (float)($milestoneSummary['total_budget'] ?? $campaign['budget'] ?? 0);
                    $escReleasedAmt = (float)($milestoneSummary['released_amount'] ?? 0);
                    $escRemainingAmt = (float)($milestoneSummary['remaining_escrow_balance'] ?? max(0.0, $escTotalAmt - $escReleasedAmt));
                ?>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 9px 12px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <span style="font-size: 0.78rem; color: var(--text-secondary);">Escrow Reference</span>
                        <strong style="font-family: var(--font-mono); color: <?= $escrowState['is_funded'] ? 'var(--color-burgundy)' : 'var(--text-muted)' ?>; font-size: 0.83rem;">
                            <?= $escrowState['is_funded'] ? htmlspecialchars($escrowState['tx_reference'] ?: ('ESC-2026-' . str_pad((string)$campaign['id'], 6, '0', STR_PAD_LEFT))) : 'Not Deposited Yet' ?>
                        </strong>
                    </div>

                    <?php if ($escrowState['is_funded']): ?>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 9px 12px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <span style="font-size: 0.78rem; color: var(--text-secondary);">Payment Method &amp; Date</span>
                        <strong style="color: var(--text-main); font-size: 0.79rem; text-align: right;">
                            <?= htmlspecialchars($escrowState['payment_method'] ?: 'Simulated Escrow') ?>
                            <?php if (!empty($escrowState['deposited_at'])): ?>
                                <div style="font-size: 0.7rem; color: var(--text-muted); font-family: var(--font-mono);"><?= date('M d, Y H:i', strtotime($escrowState['deposited_at'])) ?></div>
                            <?php endif; ?>
                        </strong>
                    </div>
                    <?php endif; ?>

                    <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px;">
                        <div style="padding: 9px 10px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                            <div style="font-size: 0.68rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Total Escrow</div>
                            <div style="font-family: var(--font-mono); font-weight: 800; font-size: 0.86rem; color: var(--text-main); margin-top: 2px;"><?= formatINR($escTotalAmt) ?></div>
                        </div>
                        <div style="padding: 9px 10px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                            <div style="font-size: 0.68rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Released</div>
                            <div style="font-family: var(--font-mono); font-weight: 800; font-size: 0.86rem; color: #15803D; margin-top: 2px;"><?= formatINR($escReleasedAmt) ?></div>
                        </div>
                        <div style="padding: 9px 10px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                            <div style="font-size: 0.68rem; text-transform: uppercase; color: var(--text-muted); font-weight: 700;">Remaining</div>
                            <div style="font-family: var(--font-mono); font-weight: 800; font-size: 0.86rem; color: var(--color-burgundy); margin-top: 2px;"><?= formatINR($escRemainingAmt) ?></div>
                        </div>
                    </div>

                    <?php if ($role === 'creator'):
                        $creatorEscrowStatus = $escrowState['is_funded']
                            ? ['key' => 'ready-for-release', 'label' => 'Brand has secured ' . formatINR($campaign['budget']) . ' in escrow']
                            : DemoDataService::mapCreatorEscrowStatus($effectiveDisplayStatus);
                    ?>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 14px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <span style="font-size: 0.8rem; color: var(--text-secondary);">Escrow Status:</span>
                        <span class="crt-status-badge <?= htmlspecialchars($creatorEscrowStatus['key']) ?>">
                            <?= htmlspecialchars($creatorEscrowStatus['label']) ?>
                        </span>
                    </div>

                    <div style="margin-top: 4px; padding: 14px; background: #F4F8FF; border-radius: var(--radius-md); border: 1px solid #C7DAFA; border-left: 4px solid #F2B705;">
                        <div style="font-size: 0.82rem; color: #061A38; font-weight: 700; margin-bottom: 4px;">
                            Read-Only Escrow Tracking
                        </div>
                        <p style="font-size: 0.78rem; color: var(--text-secondary); margin: 0 0 10px; line-height: 1.5;">
                            Escrow release and settlement are authorized exclusively by the Brand Sponsor or Platform Administrator after retention verification completes.
                        </p>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <a href="<?= BASE_URL ?>/contracts.php?id=<?= (int)$campaign['id'] ?>" class="action-btn-primary" style="font-size: 0.78rem; padding: 8px 14px;">
                                View Full Contract &rarr;
                            </a>
                            <a href="<?= BASE_URL ?>/escrow.php" class="btn-card-details" style="font-size: 0.78rem; padding: 8px 14px;">
                                Transaction History
                            </a>
                        </div>
                    </div>
                    <?php else: ?>
                    <?php
                        $retCheckTrack = $milestoneSummary['retention_tracker'] ?? [];
                        $isUnderRetention = $escrowState['has_active_hold']
                            && (in_array((string)$campaign['status'], ['CONTENT_SUBMITTED', 'VERIFYING'], true)
                                || (!empty($campaign['content_url']) && empty($retCheckTrack['retention_completed']) && $campaign['status'] !== 'READY_FOR_RELEASE'));
                    ?>
                    <div style="display: flex; justify-content: space-between; padding: 12px 14px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle);">
                        <span style="font-size: 0.8rem; color: var(--text-secondary);">Settlement Status:</span>
                        <?php if (!$escrowState['is_funded'] && !$escrowState['is_cancelled']): ?>
                            <strong style="color: var(--status-error); font-size: 0.85rem;">AWAITING DEPOSIT</strong>
                        <?php elseif ($campaign['status'] === 'READY_FOR_RELEASE'): ?>
                            <strong style="color: var(--status-success); font-size: 0.85rem;">ELIGIBLE FOR RELEASE</strong>
                        <?php elseif ($campaign['status'] === 'SETTLED'): ?>
                            <strong style="color: var(--status-success); font-size: 0.85rem;">SETTLED &amp; RELEASED</strong>
                        <?php elseif ($campaign['status'] === 'CANCELLED'): ?>
                            <strong style="color: var(--status-error); font-size: 0.85rem;">REFUNDED &amp; CANCELLED</strong>
                        <?php elseif ($campaign['status'] === 'REVIEW_REQUIRED'): ?>
                            <strong style="color: #CF1322; font-size: 0.85rem;">DISPUTE UNDER MEDIATION</strong>
                        <?php elseif ($isUnderRetention): ?>
                            <strong style="color: var(--status-warning); font-size: 0.85rem;">HELD IN RETENTION</strong>
                        <?php else: ?>
                            <strong style="color: var(--status-success); font-size: 0.85rem;">AMOUNT SECURED</strong>
                        <?php endif; ?>
                    </div>

                    <?php if (!$escrowState['is_funded'] && !$escrowState['is_cancelled']): ?>
                    <div style="padding: 14px; background: rgba(220,38,38,0.08); border-radius: var(--radius-md); border: 1px solid rgba(220,38,38,0.28);">
                        <div style="font-size: 0.84rem; color: #DC2626; font-weight: 700; margin-bottom: 4px;">
                            Awaiting brand escrow deposit
                        </div>
                        <p style="font-size: 0.78rem; color: var(--text-secondary); margin: 0 0 12px; line-height: 1.5;">
                            No active held escrow deposit exists in the ledger yet. Complete the simulated deposit to lock <?= formatINR($campaign['budget']) ?> and enable milestone releases.
                        </p>
                        <?php if ($isOwnerBrand): ?>
                        <button type="button" data-ct-open-fund-modal="1" class="action-btn-primary" style="width: 100%; justify-content: center; background: linear-gradient(135deg, #F59E0B 0%, #FFB800 100%); border: 1px solid #D97706; color: #061A38; font-weight: 800;">
                            Fund Escrow &ndash; <?= formatINR($campaign['budget']) ?>
                        </button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Escrow Release Action (Brand Owner / Admin Only — strictly gated on actual HELD deposit) -->
                    <?php if ($escrowState['has_active_hold'] && $campaign['status'] === 'READY_FOR_RELEASE' && ($isOwnerBrand || $isAdmin)): ?>
                    <div style="margin-top: 8px; padding: 16px; background: var(--status-success-bg); border-radius: var(--radius-md); border: 1px solid rgba(40,108,56,0.3);">
                        <div style="font-size: 0.85rem; color: var(--status-success); font-weight: 700; margin-bottom: 6px;">
                            Retention Criteria Satisfied!
                        </div>
                        <p style="font-size: 0.78rem; color: var(--text-secondary); margin-bottom: 14px;">
                            All 24-hour verification checks have passed. You can now release the simulated escrow to the creator's wallet.
                        </p>
                        <form method="POST" action="">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="release_escrow">
                            <button type="submit" class="action-btn-primary" style="background: var(--status-success); border-color: var(--status-success); width: 100%; justify-content: center; font-size: 0.9rem; padding: 12px;">
                                Release Final Escrow (<?= formatINR((float)($milestoneSummary['remaining_escrow_balance'] ?? $campaign['budget'])) ?>)
                            </button>
                        </form>
                    </div>
                    <?php elseif ($campaign['status'] === 'SETTLED'): ?>
                    <div style="margin-top: 8px; padding: 16px; background: var(--bg-main); border-radius: var(--radius-md); border: 1px solid var(--border-subtle); text-align: center;">
                        <div style="font-size: 0.9rem; font-weight: 700; color: var(--status-success); margin-bottom: 4px;">
                            &check; Escrow Funds Fully Settled
                        </div>
                        <p style="font-size: 0.78rem; color: var(--text-secondary);">
                            Payout of <?= formatINR($campaign['budget']) ?> has been transferred to <?= htmlspecialchars($campaign['creator_name']) ?>.
                        </p>
                    </div>
                    <?php endif; ?>

                    <!-- Escrow Refund Action for Brand / Admin -->
                    <?php if ($escrowState['has_active_hold'] && in_array($campaign['status'], ['FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE']) && ($isOwnerBrand || $isAdmin)): ?>
                    <div style="margin-top: 10px; border-top: 1px solid var(--border-subtle); padding-top: 14px;">
                        <details>
                            <summary style="font-size: 0.78rem; font-weight: 700; color: var(--status-error); cursor: pointer;">
                                Need to Cancel & Refund Escrow?
                            </summary>
                            <form method="POST" action="" style="margin-top: 12px; display: flex; flex-direction: column; gap: 10px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="refund_escrow">
                                <input type="text" name="refund_reason" placeholder="Reason for cancellation (e.g. Creator missed deadline)" required class="form-input" style="font-size: 0.8rem;">
                                <button type="submit" class="btn-card-details" style="color: var(--status-error); border-color: var(--status-error); justify-content: center; font-size: 0.8rem;">
                                    Confirm Simulated Refund (<?= formatINR($campaign['budget']) ?>)
                                </button>
                            </form>
                        </details>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>

                    <!-- Raise Dispute Action for Brand or Creator -->
                    <?php if (in_array($campaign['status'], ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'REVIEW_REQUIRED'])): ?>
                    <div style="margin-top: 8px; border-top: 1px solid var(--border-subtle); padding-top: 12px;">
                        <details>
                            <summary style="font-size: 0.78rem; font-weight: 700; color: #A8071A; cursor: pointer;">
                                &excl; Raise a Platform Dispute
                            </summary>
                            <form method="POST" action="" style="margin-top: 12px; display: flex; flex-direction: column; gap: 10px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="raise_dispute">
                                <select name="dispute_reason" class="form-select" style="font-size: 0.8rem;" required>
                                    <option value="">-- Select Dispute Reason --</option>
                                    <option value="Deliverable Missing Required Talking Points">Deliverable Missing Required Talking Points</option>
                                    <option value="Premature Video Deletion / Unlisted">Premature Video Deletion / Unlisted</option>
                                    <option value="Sponsorship Non-Payment Dispute">Sponsorship Non-Payment Dispute</option>
                                    <option value="Unfair Escrow Refund Request">Unfair Escrow Refund Request</option>
                                    <option value="Deadline Breach Without Notice">Deadline Breach Without Notice</option>
                                    <option value="Other Contract Violation">Other Contract Violation</option>
                                </select>
                                <textarea name="dispute_details" rows="2" placeholder="Describe the dispute context and deliverable evidence..." required class="form-textarea" style="font-size: 0.8rem;"></textarea>
                                <button type="submit" class="btn-card-details" style="color: #A8071A; border-color: #A8071A; justify-content: center; font-size: 0.8rem;">
                                    Submit Dispute to Admin Mediation
                                </button>
                            </form>
                        </details>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($isOwnerBrand && !$isAdmin):
            $escTotalAmt = (float)($milestoneSummary['total_budget'] ?? $campaign['budget'] ?? 0);
            $escReleasedAmt = (float)($milestoneSummary['released_amount'] ?? 0);
            $escRemainingAmt = (float)($milestoneSummary['remaining_escrow_balance'] ?? max(0.0, $escTotalAmt - $escReleasedAmt));
            $retCheckTrack = $milestoneSummary['retention_tracker'] ?? [];
            $isUnderRetention = $escrowState['has_active_hold']
                && (in_array((string)$campaign['status'], ['CONTENT_SUBMITTED', 'VERIFYING'], true)
                    || (!empty($campaign['content_url']) && empty($retCheckTrack['retention_completed']) && $campaign['status'] !== 'READY_FOR_RELEASE'));
        ?>
        <!-- Compact Simulated Escrow Summary & Actions Bar (Preserving All Escrow, Release, Refund & Dispute Functionality) -->
        <div class="card-panel" style="margin-bottom: 20px; padding: 18px;">
            <div class="panel-header" style="margin-bottom: 12px; padding-bottom: 8px;">
                <div>
                    <h2 style="margin:0; font-size:1.02rem;">Simulated Escrow Controls</h2>
                    <p style="margin:2px 0 0; font-size:0.76rem;">Escrow summary, settlement release, refund &amp; mediation controls</p>
                </div>
                <strong style="font-family: var(--font-mono); color: <?= $escrowState['is_funded'] ? 'var(--color-burgundy)' : 'var(--text-muted)' ?>; font-size: 0.84rem;">
                    <?= $escrowState['is_funded'] ? htmlspecialchars($escrowState['tx_reference'] ?: ('ESC-2026-' . str_pad((string)$campaign['id'], 6, '0', STR_PAD_LEFT))) : 'Not Deposited Yet' ?>
                </strong>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:12px;">
                <div style="padding:9px 11px;background:var(--bg-main);border-radius:8px;border:1px solid var(--border-subtle);">
                    <div style="font-size:0.66rem;text-transform:uppercase;color:var(--text-muted);font-weight:700;">Total Escrow</div>
                    <div style="font-family:var(--font-mono);font-weight:800;font-size:0.9rem;color:var(--text-main);margin-top:2px;"><?= formatINR($escTotalAmt) ?></div>
                </div>
                <div style="padding:9px 11px;background:var(--bg-main);border-radius:8px;border:1px solid var(--border-subtle);">
                    <div style="font-size:0.66rem;text-transform:uppercase;color:var(--text-muted);font-weight:700;">Released</div>
                    <div style="font-family:var(--font-mono);font-weight:800;font-size:0.9rem;color:#15803D;margin-top:2px;"><?= formatINR($escReleasedAmt) ?></div>
                </div>
                <div style="padding:9px 11px;background:var(--bg-main);border-radius:8px;border:1px solid var(--border-subtle);">
                    <div style="font-size:0.66rem;text-transform:uppercase;color:var(--text-muted);font-weight:700;">Remaining</div>
                    <div style="font-family:var(--font-mono);font-weight:800;font-size:0.9rem;color:var(--color-burgundy);margin-top:2px;"><?= formatINR($escRemainingAmt) ?></div>
                </div>
                <div style="padding:9px 11px;background:var(--bg-main);border-radius:8px;border:1px solid var(--border-subtle);">
                    <div style="font-size:0.66rem;text-transform:uppercase;color:var(--text-muted);font-weight:700;">Settlement Status</div>
                    <div style="font-size:0.82rem;font-weight:800;margin-top:2px;color:<?= !$escrowState['is_funded'] ? 'var(--status-error)' : ($campaign['status'] === 'READY_FOR_RELEASE' || $campaign['status'] === 'SETTLED' ? 'var(--status-success)' : 'var(--status-warning)') ?>;">
                        <?= !$escrowState['is_funded'] && !$escrowState['is_cancelled'] ? 'AWAITING DEPOSIT' : ($campaign['status'] === 'READY_FOR_RELEASE' ? 'ELIGIBLE FOR RELEASE' : ($campaign['status'] === 'SETTLED' ? 'SETTLED & RELEASED' : ($campaign['status'] === 'CANCELLED' ? 'REFUNDED & CANCELLED' : ($campaign['status'] === 'REVIEW_REQUIRED' ? 'DISPUTE UNDER MEDIATION' : ($isUnderRetention ? 'HELD IN RETENTION' : 'AMOUNT SECURED'))))) ?>
                    </div>
                </div>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <?php if (!$escrowState['is_funded'] && !$escrowState['is_cancelled']): ?>
                <button type="button" data-ct-open-fund-modal="1" class="action-btn-primary" style="background:linear-gradient(135deg,#F59E0B 0%,#FFB800 100%);border:1px solid #D97706;color:#061A38;font-weight:800;font-size:0.8rem;padding:8px 16px;">
                    Fund Escrow &ndash; <?= formatINR($campaign['budget']) ?>
                </button>
                <?php endif; ?>
                <?php if ($escrowState['has_active_hold'] && $campaign['status'] === 'READY_FOR_RELEASE'): ?>
                <form method="POST" action="" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="release_escrow">
                    <button type="submit" class="action-btn-primary" style="background:var(--status-success);border-color:var(--status-success);font-size:0.82rem;padding:8px 16px;">
                        Release Final Escrow (<?= formatINR((float)($milestoneSummary['remaining_escrow_balance'] ?? $campaign['budget'])) ?>)
                    </button>
                </form>
                <?php endif; ?>
                <?php if ($escrowState['has_active_hold'] && in_array($campaign['status'], ['FUNDS_HELD', 'VERIFYING', 'READY_FOR_RELEASE'])): ?>
                <details>
                    <summary style="font-size:0.78rem;font-weight:700;color:var(--status-error);cursor:pointer;">Need to Cancel &amp; Refund Escrow?</summary>
                    <form method="POST" action="" style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="refund_escrow">
                        <input type="text" name="refund_reason" placeholder="Reason for cancellation..." required class="form-input" style="font-size:0.79rem;min-width:220px;">
                        <button type="submit" class="btn-card-details" style="color:var(--status-error);border-color:var(--status-error);font-size:0.78rem;">Confirm Simulated Refund (<?= formatINR($campaign['budget']) ?>)</button>
                    </form>
                </details>
                <?php endif; ?>
                <?php if (in_array($campaign['status'], ['FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'REVIEW_REQUIRED'])): ?>
                <details>
                    <summary style="font-size:0.78rem;font-weight:700;color:#A8071A;cursor:pointer;">&excl; Raise a Platform Dispute</summary>
                    <form method="POST" action="" style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="raise_dispute">
                        <select name="dispute_reason" class="form-select" style="font-size:0.79rem;" required>
                            <option value="">-- Select Dispute Reason --</option>
                            <option value="Deliverable Missing Required Talking Points">Deliverable Missing Required Talking Points</option>
                            <option value="Premature Video Deletion / Unlisted">Premature Video Deletion / Unlisted</option>
                            <option value="Sponsorship Non-Payment Dispute">Sponsorship Non-Payment Dispute</option>
                            <option value="Unfair Escrow Refund Request">Unfair Escrow Refund Request</option>
                            <option value="Deadline Breach Without Notice">Deadline Breach Without Notice</option>
                            <option value="Other Contract Violation">Other Contract Violation</option>
                        </select>
                        <input type="text" name="dispute_details" placeholder="Describe dispute evidence..." required class="form-input" style="font-size:0.79rem;min-width:220px;">
                        <button type="submit" class="btn-card-details" style="color:#A8071A;border-color:#A8071A;font-size:0.78rem;">Submit Dispute</button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
        </div>
        <script>
        (function(){
            var f = document.getElementById('ctRunAllChecksForm');
            var btn = document.getElementById('ctRunAllChecksBtn');
            var st = document.getElementById('ctRunChecksLoadingStatus');
            if (f && btn) {
                f.addEventListener('submit', function(){
                    btn.disabled = true;
                    btn.textContent = 'Running Checks...';
                    if (st) st.style.display = 'block';
                });
            }
            document.querySelectorAll('.ct-single-run-btn').forEach(function(b){
                if (b.form) {
                    b.form.addEventListener('submit', function(){
                        b.disabled = true;
                        b.textContent = 'Running...';
                    });
                }
            });
        })();
        </script>
        <?php endif; ?>

        <!-- Payment Milestones & Post Retention Tracker -->
        <?php
            $msList = $milestoneSummary['milestones'] ?? [];
            $retTrack = $milestoneSummary['retention_tracker'] ?? [];
            $msReleased = (float)($milestoneSummary['released_amount'] ?? 0);
            $msRemaining = (float)($milestoneSummary['remaining_escrow_balance'] ?? (float)$campaign['budget']);
            $msNext = $milestoneSummary['next_milestone'] ?? null;
        ?>
        <div class="card-panel" style="margin-bottom: 24px;">
            <div class="panel-header">
                <div>
                    <h2>Escrow Payment Milestones &amp; Post Retention Tracker</h2>
                    <p>3-stage simulated escrow breakdown, remaining balance, and retention compliance</p>
                </div>
                <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:0.8rem;">
                    <span>Released: <strong style="color:var(--status-success);font-family:var(--font-mono);"><?= formatINR($msReleased) ?></strong></span>
                    <span>Remaining Balance: <strong style="color:var(--color-burgundy);font-family:var(--font-mono);"><?= formatINR($msRemaining) ?></strong></span>
                </div>
            </div>

            <?php if (!empty($retTrack)): ?>
            <div style="padding:12px 16px;background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:var(--radius-md);margin-bottom:16px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
                    <div style="font-size:0.84rem;font-weight:700;color:var(--text-main);">
                        Post Retention Period: <?= (int)($retTrack['required_days'] ?? 0) ?> Days
                        <?php if (!empty($retTrack['publication_date_formatted']) && $retTrack['publication_date_formatted'] !== 'Pending Publish'): ?>
                            <span style="font-weight:500;color:var(--text-secondary);">&bull; Published/Approved <?= htmlspecialchars($retTrack['publication_date_formatted']) ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="status-pill <?= htmlspecialchars((string)($retTrack['badge_class'] ?? 'pending')) ?>">
                        <?= htmlspecialchars((string)($retTrack['status_label'] ?? 'Not Started')) ?>
                        <?php if ((int)($retTrack['required_days'] ?? 0) > 0 && empty($retTrack['retention_completed']) && !empty($retTrack['started'])): ?>
                            (<?= (int)($retTrack['days_remaining'] ?? 0) ?>d left)
                        <?php endif; ?>
                    </span>
                </div>
                <?php if ((int)($retTrack['required_days'] ?? 0) > 0): ?>
                <div style="height:8px;background:#E5E7EB;border-radius:999px;overflow:hidden;">
                    <div style="height:100%;width:<?= (int)($retTrack['completion_pct'] ?? 0) ?>%;background:<?= !empty($retTrack['has_violation']) ? '#CF1322' : (!empty($retTrack['retention_completed']) ? '#16A34A' : '#0B2347') ?>;"></div>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:0.75rem;color:var(--text-secondary);margin-top:6px;">
                    <span>Completed: <strong><?= (int)($retTrack['days_completed'] ?? 0) ?> / <?= (int)($retTrack['required_days'] ?? 0) ?> days</strong> (<?= (int)($retTrack['completion_pct'] ?? 0) ?>%)</span>
                    <span>Remaining: <strong><?= (int)($retTrack['days_remaining'] ?? 0) ?> days</strong><?php if (!empty($retTrack['expected_completion_date'])): ?> &bull; Target: <?= htmlspecialchars($retTrack['expected_completion_date']) ?><?php endif; ?></span>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($msList)): ?>
            <div class="data-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Stage</th>
                            <th>Trigger / Criteria</th>
                            <th>Share</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Release / Expected</th>
                            <?php if ($isOwnerBrand || $isAdmin): ?><th>Action</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($msList as $ms):
                            $msStat = strtoupper((string)($ms['status'] ?? 'PENDING'));
                            $msPill = $msStat === 'RELEASED' ? 'ready-for-release' : ($msStat === 'ELIGIBLE' ? 'verifying' : ($msStat === 'CANCELLED' ? 'cancelled' : 'pending'));
                        ?>
                        <tr>
                            <td style="font-weight:700;color:var(--text-main);">Milestone #<?= (int)($ms['milestone_order'] ?? 0) ?> &mdash; <?= htmlspecialchars((string)($ms['title'] ?? 'Stage')) ?></td>
                            <td style="font-size:0.8rem;color:var(--text-secondary);"><?= htmlspecialchars((string)($ms['trigger_description'] ?? ucwords(strtolower(str_replace('_', ' ', (string)($ms['trigger_event'] ?? '')))))) ?></td>
                            <td style="font-family:var(--font-mono);font-weight:700;"><?= number_format((float)($ms['percentage'] ?? 0), 2) ?>%</td>
                            <td style="font-family:var(--font-mono);font-weight:700;color:var(--color-burgundy);"><?= formatINR((float)($ms['amount'] ?? 0)) ?></td>
                            <td><span class="status-pill <?= htmlspecialchars($msPill) ?>"><?= htmlspecialchars($msStat) ?></span></td>
                            <td style="font-size:0.78rem;color:var(--text-secondary);font-family:var(--font-mono);">
                                <?= !empty($ms['released_at']) ? date('M d, Y H:i', strtotime((string)$ms['released_at'])) : (!empty($msNext) && (int)$msNext['id'] === (int)$ms['id'] ? 'Target: ' . htmlspecialchars((string)($milestoneSummary['expected_release_date'] ?? 'Pending')) : 'Pending') ?>
                            </td>
                            <?php if ($isOwnerBrand || $isAdmin): ?>
                            <td>
                                <?php if ($msStat === 'ELIGIBLE'):
                                    $msFormId = 'ctReleaseMsForm_' . (int)$ms['id'];
                                ?>
                                <form method="POST" action="" id="<?= $msFormId ?>" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="action" value="release_milestone">
                                    <input type="hidden" name="milestone_id" value="<?= (int)$ms['id'] ?>">
                                    <button type="button" class="action-btn-primary" style="padding:5px 12px;font-size:0.76rem;background:var(--status-success);border-color:var(--status-success);" onclick="return ctOpenConfirmModal({formId:'<?= $msFormId ?>',title:'Release Milestone Payout',campaignName:<?= htmlspecialchars(json_encode((string)($campaign['title'] ?? '')), ENT_QUOTES) ?>,amountFormatted:<?= htmlspecialchars(json_encode(formatINR((float)$ms['amount'])), ENT_QUOTES) ?>,message:'Release Milestone #<?= (int)$ms['milestone_order'] ?> payout from simulated escrow?',confirmLabel:'Confirm Release'});">Release</button>
                                </form>
                                <?php elseif ($msStat === 'RELEASED'): ?>
                                    <span style="font-size:0.76rem;color:var(--status-success);font-weight:700;">Settled</span>
                                <?php else: ?>
                                    <span style="font-size:0.76rem;color:var(--text-muted);">Locked</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Verification Logs Audit Table for this campaign -->
        <div class="card-panel">
            <div class="panel-header">
                <div>
                    <h2>Scheduled Retention Verification Audit Log</h2>
                    <p>Timestamps, resolved IP addresses, HTTP response codes, and latency</p>
                </div>
            </div>

            <?php if (empty($logs)): ?>
                <div style="text-align: center; padding: 24px; color: var(--text-muted); font-size: 0.85rem;">
                    No verification probes have run yet. Submit a live URL above to trigger Hour 1 check.
                </div>
            <?php else: ?>
            <div class="data-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Check Interval</th>
                            <th>Status</th>
                            <th>HTTP Code</th>
                            <th>Resolved IP</th>
                            <th>Latency</th>
                            <th>Timestamp</th>
                            <th>Verification Summary</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                        <tr>
                            <td style="font-weight: 700; color: var(--color-burgundy);">
                                <?= htmlspecialchars($log['scheduled_interval'] ?? 'Check #' . $log['check_number']) ?>
                            </td>
                            <td>
                                <span class="status-pill <?= strtolower($log['status']) ?>">
                                    <?= htmlspecialchars($log['status']) ?>
                                </span>
                            </td>
                            <td style="font-family: var(--font-mono); font-weight: 600;">
                                <?= $log['http_status_code'] ? htmlspecialchars((string)$log['http_status_code']) : '<span style="color:var(--text-muted);">&mdash;</span>' ?>
                            </td>
                            <td style="font-family: var(--font-mono); font-size: 0.78rem;">
                                <?= $log['ip_resolved'] ? htmlspecialchars($log['ip_resolved']) : '<span style="color:var(--text-muted);">Pending</span>' ?>
                            </td>
                            <td style="font-family: var(--font-mono); font-size: 0.78rem;">
                                <?= $log['response_time_ms'] ? htmlspecialchars((string)$log['response_time_ms']) . 'ms' : '<span style="color:var(--text-muted);">&mdash;</span>' ?>
                            </td>
                            <td style="font-size: 0.78rem; color: var(--text-muted); font-family: var(--font-mono);">
                                <?= $log['executed_at'] ? date('M d, H:i:s', strtotime($log['executed_at'])) : 'Scheduled' ?>
                            </td>
                            <td style="font-size: 0.8rem; color: var(--text-secondary);">
                                <?= htmlspecialchars($log['summary']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <?php if ($isOwnerBrand && !$escrowState['is_funded'] && !$escrowState['is_cancelled']):
        $ctLiveBreakdown = PaymentGatewayService::calculateFeeAndGstBreakdown((float)($campaign['budget'] ?? 0));
    ?>
    <!-- Simulated Fund Escrow Modal on Campaign Details -->
    <div id="ctFundEscrowModal" style="display:none;position:fixed;inset:0;z-index:2600;background:rgba(6,26,56,0.68);backdrop-filter:blur(4px);align-items:center;justify-content:center;padding:16px;" role="dialog" aria-modal="true" aria-labelledby="ctFundModalTitle">
        <div class="card-panel" style="width:100%;max-width:560px;max-height:92vh;overflow-y:auto;padding:0;border-radius:16px;box-shadow:0 24px 60px rgba(6,26,56,0.34);">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:18px 22px;border-bottom:1px solid var(--border-subtle);">
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <h3 id="ctFundModalTitle" style="margin:0;font-size:1.05rem;font-weight:800;color:var(--text-main);">Fund Campaign Escrow</h3>
                        <span class="status-pill pending" style="font-size:0.65rem;">SIMULATED</span>
                    </div>
                    <p style="margin:4px 0 0;font-size:0.76rem;color:var(--text-secondary);">Simulated prototype checkout &mdash; secures creator escrow &amp; records service fee/GST separately</p>
                </div>
                <button type="button" id="ctFundModalCloseBtn" aria-label="Close modal" style="border:none;background:transparent;font-size:1.5rem;line-height:1;color:var(--text-muted);cursor:pointer;">&times;</button>
            </div>
            <div style="padding:18px 22px;display:flex;flex-direction:column;gap:13px;">
                <div style="background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:12px;padding:12px 14px;display:flex;flex-direction:column;gap:7px;font-size:0.82rem;">
                    <div style="display:flex;justify-content:space-between;gap:10px;"><span style="color:var(--text-secondary);">Campaign Name</span><strong style="color:var(--text-main);text-align:right;"><?= htmlspecialchars((string)$campaign['title']) ?></strong></div>
                    <div style="display:flex;justify-content:space-between;gap:10px;"><span style="color:var(--text-secondary);">Creator Name</span><strong style="color:var(--text-main);text-align:right;"><?= htmlspecialchars((string)($campaign['creator_name'] ?: 'Open / Pending Assignment')) ?></strong></div>
                    <div style="display:flex;justify-content:space-between;gap:10px;"><span style="color:var(--text-secondary);">Available Simulated Balance</span><strong id="ctFundWalletBal" style="font-family:var(--font-mono);color:var(--text-main);">Checking...</strong></div>
                    <div style="display:flex;justify-content:space-between;gap:10px;padding-top:8px;border-top:1px dashed var(--border-subtle);align-items:center;">
                        <span style="color:var(--text-secondary);font-weight:700;">Fixed Campaign Amount</span>
                        <strong id="ctFundFixedBudget" style="font-family:var(--font-mono);font-size:1.08rem;color:var(--color-burgundy);"><?= formatINR($campaign['budget']) ?></strong>
                    </div>
                </div>

                <!-- Transparent Payment Breakdown Card -->
                <div class="ct-pay-breakdown-card" id="ctFundBreakdownCard">
                    <div class="ct-pay-breakdown-head">
                        <span>Payment Breakdown</span>
                        <span style="font-size:0.68rem;font-weight:700;color:#64748B;">PROTOTYPE ASSUMPTION</span>
                    </div>
                    <div class="ct-pay-row">
                        <span>Creator Campaign Amount</span>
                        <strong id="ctFundBreakdownEscrow"><?= $ctLiveBreakdown['collaboration_formatted'] ?></strong>
                    </div>
                    <div class="ct-pay-row">
                        <span class="ct-pay-label-wrap">
                            <span>Platform Service Fee (<span id="ctFundFeePct"><?= number_format((float)$ctLiveBreakdown['platform_fee_pct'], 2) ?></span>%)</span>
                            <span class="ct-pay-info-tip" tabindex="0" title="Charged separately to brand; creator agreed escrow amount is never reduced.">i</span>
                        </span>
                        <strong id="ctFundFeeAmt"><?= $ctLiveBreakdown['platform_fee_formatted'] ?></strong>
                    </div>
                    <div class="ct-pay-row">
                        <span class="ct-pay-label-wrap">
                            <span>GST on Platform Service Fee (<span id="ctFundGstPct"><?= number_format((float)$ctLiveBreakdown['gst_rate_pct'], 2) ?></span>%)</span>
                            <span class="ct-pay-info-tip" tabindex="0" title="Simulated tax calculated strictly on platform service fee, not on creator escrow.">i</span>
                        </span>
                        <strong id="ctFundGstAmt"><?= $ctLiveBreakdown['gst_formatted'] ?></strong>
                    </div>
                    <div class="ct-pay-split-summary">
                        <div class="ct-pay-split-pill">
                            <span>A. Creator Escrow</span>
                            <strong id="ctFundSplitEscrow"><?= $ctLiveBreakdown['collaboration_formatted'] ?></strong>
                        </div>
                        <div class="ct-pay-split-pill">
                            <span>B. Platform Charges</span>
                            <strong id="ctFundSplitCharges"><?= $ctLiveBreakdown['platform_fee_formatted'] ?> + <?= $ctLiveBreakdown['gst_formatted'] ?> GST</strong>
                        </div>
                        <div class="ct-pay-split-pill">
                            <span>C. Brand Pays Total</span>
                            <strong id="ctFundSplitTotal"><?= $ctLiveBreakdown['total_payable_formatted'] ?></strong>
                        </div>
                    </div>
                    <div class="ct-pay-total-gold">
                        <span>Total Amount Payable</span>
                        <strong id="ctFundTotalPayable"><?= $ctLiveBreakdown['total_payable_formatted'] ?></strong>
                    </div>
                </div>

                <!-- Expandable Platform Tax & Billing Details -->
                <details class="ct-pay-tax-details" id="ctFundTaxDetails">
                    <summary>
                        <span>Platform Tax &amp; Billing Details</span>
                        <span style="font-size:0.71rem;color:var(--text-muted);" id="ctFundGstStatusPill"><?= htmlspecialchars($ctLiveBreakdown['gst_status_label']) ?> &#9662;</span>
                    </summary>
                    <div class="ct-pay-tax-body">
                        <div class="ct-pay-row"><span>Platform Legal / Business Name</span><strong id="ctFundLegalName"><?= $ctLiveBreakdown['platform_legal_name'] !== '' ? htmlspecialchars($ctLiveBreakdown['platform_legal_name']) : 'GST details not configured' ?></strong></div>
                        <div class="ct-pay-row"><span>Registered GSTIN</span><strong id="ctFundGstin"><?= $ctLiveBreakdown['gstin_number'] !== '' ? htmlspecialchars($ctLiveBreakdown['gstin_number']) : 'GST details not configured' ?></strong></div>
                        <div class="ct-pay-row"><span>Billing Address</span><strong id="ctFundBillingAddr" style="white-space:normal;max-width:60%;"><?= $ctLiveBreakdown['platform_billing_address'] !== '' ? htmlspecialchars($ctLiveBreakdown['platform_billing_address']) : 'GST details not configured' ?></strong></div>
                        <div class="ct-pay-row"><span>Platform Service Fee Rate</span><strong id="ctFundTaxFeeRate"><?= number_format((float)$ctLiveBreakdown['platform_fee_pct'], 2) ?>%</strong></div>
                        <div class="ct-pay-row"><span>GST Rate</span><strong id="ctFundTaxGstRate"><?= number_format((float)$ctLiveBreakdown['gst_rate_pct'], 2) ?>%</strong></div>
                        <div class="ct-pay-row"><span>Taxable Platform Service Fee</span><strong id="ctFundTaxableFee"><?= $ctLiveBreakdown['platform_fee_formatted'] ?></strong></div>
                        <div class="ct-pay-row"><span>GST Amount</span><strong id="ctFundTaxGstAmt"><?= $ctLiveBreakdown['gst_formatted'] ?></strong></div>
                        <div class="ct-pay-tax-note" id="ctFundTaxNote"><?= htmlspecialchars($ctLiveBreakdown['gst_disclaimer']) ?></div>
                    </div>
                </details>

                <div>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                        <span style="font-size:0.8rem;font-weight:800;color:var(--text-main);">Payment Method Selection</span>
                        <span style="font-size:0.7rem;font-weight:700;color:var(--text-muted);">SIMULATED ONLY</span>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;" id="ctFundMethodTabs">
                        <button type="button" class="btn-card-details ct-pay-tab is-selected" data-ct-pay-ch="UPI" style="justify-content:center;font-size:0.78rem;padding:8px 6px;border-color:#FFB800;background:#FFFBEB;color:#061A38;font-weight:800;">UPI</button>
                        <button type="button" class="btn-card-details ct-pay-tab" data-ct-pay-ch="CARD" style="justify-content:center;font-size:0.78rem;padding:8px 6px;">Debit/Credit Card</button>
                        <button type="button" class="btn-card-details ct-pay-tab" data-ct-pay-ch="NETBANKING" style="justify-content:center;font-size:0.78rem;padding:8px 6px;">Net Banking</button>
                    </div>
                </div>

                <div id="ctFundPanelUPI" style="background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:10px;padding:12px;">
                    <label class="form-label" for="ctFundUpiInput" style="font-size:0.76rem;margin-bottom:4px;">Simulated UPI ID</label>
                    <input type="text" id="ctFundUpiInput" class="form-input" value="kavach.sponsor@upi" placeholder="brand@upi" autocomplete="off">
                    <div style="font-size:0.71rem;color:var(--text-muted);margin-top:4px;">Simulated handle only &mdash; no UPI PIN is collected.</div>
                </div>

                <div id="ctFundPanelCARD" hidden style="background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:10px;padding:12px;">
                    <label class="form-label" for="ctFundCardHolder" style="font-size:0.76rem;margin-bottom:4px;">Simulated Cardholder Name</label>
                    <input type="text" id="ctFundCardHolder" class="form-input" value="<?= htmlspecialchars((string)($user['name'] ?? 'Brand Sponsor')) ?>" placeholder="Sponsor Name" autocomplete="off">
                    <div style="display:grid;grid-template-columns:2fr 1fr;gap:8px;margin-top:8px;">
                        <div>
                            <label class="form-label" for="ctFundCardLast4" style="font-size:0.72rem;margin-bottom:3px;">Demo Card Label (Last 4)</label>
                            <input type="text" id="ctFundCardLast4" class="form-input" value="4242" maxlength="4" placeholder="4242" autocomplete="off">
                        </div>
                        <div>
                            <label class="form-label" for="ctFundCardExp" style="font-size:0.72rem;margin-bottom:3px;">Valid Thru</label>
                            <input type="text" id="ctFundCardExp" class="form-input" value="12/28" maxlength="5" placeholder="MM/YY" autocomplete="off">
                        </div>
                    </div>
                    <div style="font-size:0.71rem;color:var(--text-muted);margin-top:5px;">Academic prototype &mdash; real card numbers &amp; CVVs are never collected or stored.</div>
                </div>

                <div id="ctFundPanelNETBANKING" hidden style="background:var(--bg-main);border:1px solid var(--border-subtle);border-radius:10px;padding:12px;">
                    <label class="form-label" for="ctFundBankSelect" style="font-size:0.76rem;margin-bottom:4px;">Simulated Bank Selection</label>
                    <select id="ctFundBankSelect" class="form-select">
                        <option value="HDFC Bank">HDFC Bank (Simulated)</option>
                        <option value="ICICI Bank">ICICI Bank (Simulated)</option>
                        <option value="State Bank of India">State Bank of India (Simulated)</option>
                        <option value="Axis Bank">Axis Bank (Simulated)</option>
                    </select>
                    <div style="font-size:0.71rem;color:var(--text-muted);margin-top:4px;">Simulated confirmation only &mdash; no banking credentials are requested.</div>
                </div>

                <div id="ctFundErrBox" hidden style="padding:10px 12px;border-radius:9px;background:rgba(220,38,38,0.1);border:1px solid rgba(220,38,38,0.3);color:#DC2626;font-size:0.8rem;font-weight:600;"></div>
                <div id="ctFundOkBox" hidden style="padding:10px 12px;border-radius:9px;background:var(--status-success-bg);border:1px solid rgba(22,163,74,0.35);color:var(--status-success);font-size:0.8rem;font-weight:700;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span id="ctFundOkMsg"></span>
                    <a id="ctFundReceiptBtn" href="<?= BASE_URL ?>/invoice.php?campaign_id=<?= (int)$campaign['id'] ?>&amp;download=1" class="btn-card-details" style="font-size:0.75rem;padding:4px 10px;white-space:nowrap;" hidden>Download Receipt &darr;</a>
                </div>

                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding-top:6px;">
                    <button type="button" id="ctFundSimFailBtn" class="btn-card-details" style="font-size:0.76rem;color:#DC2626;border-color:rgba(220,38,38,0.35);">Simulate Payment Failure</button>
                    <div style="display:flex;gap:8px;">
                        <button type="button" id="ctFundCancelBtn" class="btn-card-details">Cancel</button>
                        <button type="button" id="ctFundConfirmBtn" class="action-btn-primary" style="background:linear-gradient(135deg,#F59E0B 0%,#FFB800 100%);border:1px solid #D97706;color:#061A38;font-weight:800;">Confirm Deposit &ndash; <?= $ctLiveBreakdown['total_payable_formatted'] ?> (Simulated)</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
    (function(){
        var modal = document.getElementById('ctFundEscrowModal');
        if (!modal) return;
        var csrf = <?= json_encode($csrfToken) ?>;
        var currentOrderToken = '';
        var currentTotalPayable = <?= json_encode((float)$ctLiveBreakdown['total_payable_amount']) ?>;
        var selectedChannel = 'UPI';
        var busy = false;

        function setChannel(ch) {
            selectedChannel = ch;
            modal.querySelectorAll('[data-ct-pay-ch]').forEach(function(btn) {
                var act = btn.getAttribute('data-ct-pay-ch') === ch;
                btn.style.borderColor = act ? '#FFB800' : '';
                btn.style.background = act ? '#FFFBEB' : '';
                btn.style.color = act ? '#061A38' : '';
                btn.style.fontWeight = act ? '800' : '600';
            });
            document.getElementById('ctFundPanelUPI').hidden = (ch !== 'UPI');
            document.getElementById('ctFundPanelCARD').hidden = (ch !== 'CARD');
            document.getElementById('ctFundPanelNETBANKING').hidden = (ch !== 'NETBANKING');
        }

        modal.querySelectorAll('[data-ct-pay-ch]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                setChannel(btn.getAttribute('data-ct-pay-ch') || 'UPI');
            });
        });

        function showErr(msg) {
            var e = document.getElementById('ctFundErrBox');
            var ok = document.getElementById('ctFundOkBox');
            ok.hidden = true;
            e.textContent = msg;
            e.hidden = false;
        }

        function syncOrderBreakdown(o) {
            if (!o) return;
            currentTotalPayable = Number(o.total_payable_amount || o.amount || 0);
            var setTxt = function(id, val) { var el = document.getElementById(id); if (el) el.textContent = val; };
            setTxt('ctFundFixedBudget', o.collaboration_formatted || '—');
            setTxt('ctFundBreakdownEscrow', o.collaboration_formatted || '—');
            setTxt('ctFundFeePct', Number(o.platform_fee_pct || 0).toFixed(2));
            setTxt('ctFundFeeAmt', o.platform_fee_formatted || '₹0.00');
            setTxt('ctFundGstPct', Number(o.gst_rate_pct || 0).toFixed(2));
            setTxt('ctFundGstAmt', o.gst_formatted || '₹0.00');
            setTxt('ctFundSplitEscrow', o.collaboration_formatted || '—');
            setTxt('ctFundSplitCharges', (o.platform_fee_formatted || '₹0.00') + ' + ' + (o.gst_formatted || '₹0.00') + ' GST');
            setTxt('ctFundSplitTotal', o.total_payable_formatted || o.amount_formatted || '—');
            setTxt('ctFundTotalPayable', o.total_payable_formatted || o.amount_formatted || '—');
            setTxt('ctFundGstStatusPill', (o.gst_status_label || 'GST details not configured') + ' ▾');
            setTxt('ctFundLegalName', o.platform_legal_name ? o.platform_legal_name : 'GST details not configured');
            setTxt('ctFundGstin', o.gstin_number ? o.gstin_number : 'GST details not configured');
            setTxt('ctFundBillingAddr', o.platform_billing_address ? o.platform_billing_address : 'GST details not configured');
            setTxt('ctFundTaxFeeRate', Number(o.platform_fee_pct || 0).toFixed(2) + '%');
            setTxt('ctFundTaxGstRate', Number(o.gst_rate_pct || 0).toFixed(2) + '%');
            setTxt('ctFundTaxableFee', o.platform_fee_formatted || '₹0.00');
            setTxt('ctFundTaxGstAmt', o.gst_formatted || '₹0.00');
            setTxt('ctFundTaxNote', o.gst_disclaimer || 'GST details not configured — Simulated prototype receipt only.');
            var btn = document.getElementById('ctFundConfirmBtn');
            if (btn) btn.textContent = 'Confirm Deposit – ' + (o.total_payable_formatted || o.amount_formatted || '') + ' (Simulated)';
        }

        function openDepositModal() {
            currentOrderToken = '';
            document.getElementById('ctFundErrBox').hidden = true;
            document.getElementById('ctFundOkBox').hidden = true;
            document.getElementById('ctFundWalletBal').textContent = 'Checking...';
            document.getElementById('ctFundConfirmBtn').disabled = true;
            modal.style.display = 'flex';
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('ajax', '1');
            fd.append('action', 'initiate_escrow_payment');
            fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (!data || !data.success || !data.order) {
                        showErr((data && data.error) || 'Unable to initiate escrow deposit.');
                        return;
                    }
                    currentOrderToken = data.order.order_token || '';
                    document.getElementById('ctFundWalletBal').textContent = data.order.brand_wallet_formatted || 'Available';
                    syncOrderBreakdown(data.order);
                    document.getElementById('ctFundConfirmBtn').disabled = false;
                })
                .catch(function() {
                    showErr('Network error initializing escrow deposit session.');
                });
        }

        function closeDepositModal() { modal.style.display = 'none'; }

        document.querySelectorAll('[data-ct-open-fund-modal="1"]').forEach(function(btn) {
            btn.addEventListener('click', openDepositModal);
        });
        document.getElementById('ctFundModalCloseBtn').addEventListener('click', closeDepositModal);
        document.getElementById('ctFundCancelBtn').addEventListener('click', closeDepositModal);

        function submitDeposit(isFail) {
            if (busy) return;
            if (!currentOrderToken) {
                showErr('Payment session is still initializing or already failed. Close and retry.');
                return;
            }
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('ajax', '1');
            fd.append('action', 'verify_escrow_payment');
            fd.append('order_token', currentOrderToken);
            fd.append('client_total_payable', String(currentTotalPayable.toFixed(2)));
            if (isFail) {
                fd.append('simulate_fail', '1');
                fd.append('failure_reason', 'Simulated deposit failed — brand can retry deposit safely.');
            } else {
                fd.append('selected_payment_channel', selectedChannel);
                if (selectedChannel === 'UPI') {
                    var upi = (document.getElementById('ctFundUpiInput').value || '').trim();
                    if (!/^[a-zA-Z0-9.\-_]{2,40}@[a-zA-Z0-9]{2,20}$/.test(upi)) {
                        showErr('Please enter a valid simulated UPI ID (example: kavach@upi).');
                        return;
                    }
                    fd.append('upi_id', upi);
                } else if (selectedChannel === 'CARD') {
                    var last4 = (document.getElementById('ctFundCardLast4').value || '').replace(/\D/g, '');
                    if (last4.length !== 4) {
                        showErr('Enter 4 demo digits (e.g. 4242).');
                        return;
                    }
                    fd.append('card_last4', last4);
                } else {
                    fd.append('bank_name', document.getElementById('ctFundBankSelect').value || 'HDFC Bank');
                }
            }
            busy = true;
            document.getElementById('ctFundConfirmBtn').disabled = true;
            document.getElementById('ctFundSimFailBtn').disabled = true;
            fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    busy = false;
                    document.getElementById('ctFundConfirmBtn').disabled = false;
                    document.getElementById('ctFundSimFailBtn').disabled = false;
                    if (res && res.success) {
                        document.getElementById('ctFundErrBox').hidden = true;
                        var okBox = document.getElementById('ctFundOkBox');
                        var okMsg = document.getElementById('ctFundOkMsg');
                        var rBtn = document.getElementById('ctFundReceiptBtn');
                        if (okMsg) okMsg.textContent = res.message || 'Funds secured in escrow ledger!';
                        if (rBtn) rBtn.hidden = false;
                        okBox.hidden = false;
                        setTimeout(function() { window.location.reload(); }, 1350);
                    } else {
                        currentOrderToken = '';
                        showErr((res && res.error) || 'Deposit failed. Click Cancel and retry.');
                    }
                })
                .catch(function() {
                    busy = false;
                    document.getElementById('ctFundConfirmBtn').disabled = false;
                    document.getElementById('ctFundSimFailBtn').disabled = false;
                    showErr('Network error verifying simulated escrow deposit.');
                });
        }

        document.getElementById('ctFundConfirmBtn').addEventListener('click', function() { submitDeposit(false); });
        document.getElementById('ctFundSimFailBtn').addEventListener('click', function() { submitDeposit(true); });
    })();
    </script>
    <?php endif; ?>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
