<?php
/**
 * CreatorTrust — Admin Operations & Platform Governance Console
 * Navy + White + Light Blue-Grey + Gold SaaS Dashboard
 * Integrates all 12 Admin modules backed by existing MySQL/PDO & DemoDataService.
 */

$pageTitle = 'Admin Operations Console — CreatorTrust';
$activePage = 'admin';

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/PaymentGatewayService.php';

$isJsonOrFileRequest = (
    !empty($_GET['user_profile_id'])
    || !empty($_GET['brand_inspect_id'])
    || !empty($_GET['creator_inspect_id'])
    || !empty($_GET['collab_inspect_id'])
    || !empty($_GET['campaign_view_id'])
    || !empty($_GET['campaign_preview_id'])
    || !empty($_GET['campaign_details_id'])
    || !empty($_GET['campaign_collabs_id'])
    || !empty($_GET['verif_timeline_id'])
    || !empty($_GET['evidence_file'])
    || !empty($_GET['report_evidence_file'])
    || (!empty($_POST['ajax']) && $_POST['ajax'] === '1')
);
$user = $isJsonOrFileRequest ? Auth::requireAdmin(true) : Auth::requireAuth();
$role = $user['role'] ?? 'brand';
$csrfToken = Auth::csrfToken();

// Role-based Access Control: Admin only (preserve existing Brand/Creator block screen)
if ($role !== 'admin') {
    http_response_code(403);
    require_once __DIR__ . '/includes/header.php';
    require_once __DIR__ . '/includes/sidebar.php';
    echo "<div class='main-wrapper'>";
    require_once __DIR__ . '/includes/navbar.php';
    echo "<main class='content-area'><div class='card-panel' style='text-align:center; padding: 48px;'>
        <h2 style='color: var(--color-burgundy); margin-bottom: 12px;'>Access Restricted</h2>
        <p style='color: var(--text-secondary); margin-bottom: 24px;'>The Admin Console is restricted to Administrator accounts.</p>
        <a href='" . BASE_URL . "/dashboard.php' class='action-btn-primary'>&larr; Return to Dashboard</a>
    </div></main>";
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

$validTabs = [
    'overview', 'users', 'brands', 'creators', 'campaigns', 'collaborations', 'offers',
    'verification', 'escrow', 'revenue', 'refunds', 'disputes',
    'reports', 'notifications', 'audit', 'settings'
];
$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, $validTabs, true)) {
    $tab = 'overview';
}

// =========================================================================
// AUTHENTICATED USER PROFILE JSON ENDPOINT (Users & Roles -> Profile)
// =========================================================================
if ($tab === 'users' && !empty($_GET['user_profile_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $uid = (int)$_GET['user_profile_id'];
    $details = ($uid > 0) ? DemoDataService::getUserProfileDetails($uid) : null;
    if (!$details) {
        http_response_code(404);
        echo json_encode(['error' => 'User account not found in database.']);
        exit;
    }
    $uRow = $details['user'];
    $ytIdExtract = static function (?string $url): ?string {
        if (empty($url)) return null;
        if (preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', $url, $m)) {
            return $m[1];
        }
        return null;
    };

    $campaignsFormatted = array_map(function ($c) use ($ytIdExtract) {
        $ytId = $ytIdExtract($c['deliverable_url'] ?? '');
        return [
            'id' => (int)$c['id'],
            'title' => $c['title'] ?? '',
            'brand_name' => $c['brand_name'] ?: 'Brand Sponsor',
            'creator_name' => $c['creator_name'] ?: 'Unassigned',
            'category' => $c['category'] ?? 'General',
            'status' => str_replace('_', ' ', $c['status'] ?? ''),
            'platform' => ucfirst($c['platform'] ?? 'Multi'),
            'budget_formatted' => formatINR((float)($c['budget'] ?? 0)),
            'deadline' => !empty($c['deadline']) ? date('M d, Y', strtotime($c['deadline'])) : '—',
            'thumbnail_url' => $ytId ? "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg" : null,
        ];
    }, $details['campaigns']);

    $previewsFormatted = array_map(function ($d) use ($ytIdExtract) {
        $url = $d['content_url'] ?? '';
        $ytId = $ytIdExtract($url);
        return [
            'id' => (int)$d['id'],
            'campaign_id' => (int)$d['campaign_id'],
            'campaign_title' => $d['campaign_title'] ?? ('Campaign #' . $d['campaign_id']),
            'brand_name' => $d['brand_name'] ?: 'Brand Sponsor',
            'platform' => ucfirst($d['platform'] ?? 'Web'),
            'content_url' => $url,
            'host' => parse_url($url, PHP_URL_HOST) ?: 'external-link',
            'status' => strtoupper($d['status'] ?? 'PENDING'),
            'submitted_at' => !empty($d['submitted_at']) ? date('M d, Y H:i', strtotime($d['submitted_at'])) : '—',
            'youtube_id' => $ytId,
            'thumbnail_url' => $ytId ? "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg" : null,
            'embed_url' => $ytId ? "https://www.youtube-nocookie.com/embed/{$ytId}" : null,
        ];
    }, $details['content_previews'] ?? []);

    $formatCheck = static function (?array $chk): ?array {
        if (!$chk) return null;
        $num = (int)($chk['check_number'] ?? 1);
        $stageMap = [0 => 'Initial', 1 => 'Hour 1', 2 => 'Hour 12', 3 => 'Hour 24 Final'];
        return [
            'stage' => $stageMap[$num] ?? ('Check #' . $num),
            'status' => strtoupper($chk['status'] ?? 'PENDING'),
            'http_code' => $chk['http_status_code'] ? ('HTTP ' . $chk['http_status_code']) : 'Pending',
            'ip' => $chk['ip_resolved'] ?: '—',
            'latency' => !empty($chk['response_time_ms']) ? ($chk['response_time_ms'] . ' ms') : '—',
            'summary' => $chk['response_summary'] ?: 'Automated check logged.',
            'executed_at' => !empty($chk['executed_at']) ? date('M d, Y H:i', strtotime($chk['executed_at'])) : 'Scheduled',
        ];
    };

    $evidenceFormatted = array_map(function ($ev) use ($ytIdExtract, $formatCheck) {
        $d = $ev['deliverable'];
        $url = $d['content_url'] ?? '';
        $ytId = $ytIdExtract($url);
        return [
            'campaign_id' => (int)$d['campaign_id'],
            'campaign_title' => $d['campaign_title'] ?? ('Campaign #' . $d['campaign_id']),
            'platform' => ucfirst($d['platform'] ?? 'Web'),
            'content_url' => $url,
            'submitted_at' => !empty($d['submitted_at']) ? date('M d, Y H:i', strtotime($d['submitted_at'])) : '—',
            'deliverable_status' => strtoupper($d['status'] ?? 'PENDING'),
            'thumbnail_url' => $ytId ? "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg" : null,
            'total_checks' => (int)($ev['total_checks'] ?? 0),
            'latest_check' => $formatCheck($ev['latest_check'] ?? null),
            'previous_check' => $formatCheck($ev['previous_check'] ?? null),
        ];
    }, $details['verification_evidence'] ?? []);

    $modHistory = array_map(function ($m) {
        return [
            'note' => $m['new_value'] ?? '',
            'old_status' => $m['old_value'] ?? '',
            'at' => !empty($m['created_at']) ? date('M d, Y H:i', strtotime($m['created_at'])) : '',
        ];
    }, $details['moderation_history'] ?? []);

    echo json_encode([
        'id' => (int)$uRow['id'],
        'name' => $uRow['name'] ?? '',
        'email' => $uRow['email'] ?? '',
        'avatar_url' => admAvatarUrl($uRow),
        'role' => strtoupper($uRow['role'] ?? 'creator'),
        'status' => strtoupper((string)($uRow['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE',
        'platform' => ucfirst($uRow['platform'] ?? 'Multi'),
        'handle' => $uRow['handle'] ?: '—',
        'simulated_balance' => formatINR((float)($uRow['simulated_balance'] ?? 0)),
        'registered_at' => !empty($uRow['created_at']) ? date('M d, Y H:i', strtotime($uRow['created_at'])) : 'Seed Record',
        'bio' => $uRow['bio'] ?: 'No profile bio recorded.',
        'latest_moderation' => $modHistory[0] ?? null,
        'moderation_history' => $modHistory,
        'campaign_summary' => [
            'total' => (int)$details['campaign_summary']['total'],
            'active' => (int)$details['campaign_summary']['active'],
            'settled' => (int)$details['campaign_summary']['settled'],
            'total_volume' => formatINR((float)$details['campaign_summary']['total_volume']),
            'volume_label' => $details['campaign_summary']['volume_label'] ?? 'Total Volume',
        ],
        'campaigns' => $campaignsFormatted,
        'content_previews' => $previewsFormatted,
        'verification_evidence' => $evidenceFormatted,
    ]);
    exit;
}

// =========================================================================
// AUTHENTICATED BRAND / CREATOR / COLLABORATION INSPECTION ENDPOINTS
// =========================================================================
if ($tab === 'brands' && !empty($_GET['brand_inspect_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $bid = (int)$_GET['brand_inspect_id'];
    $data = ($bid > 0) ? DemoDataService::getAdminBrandInspectData($bid) : null;
    if (!$data) {
        http_response_code(404);
        echo json_encode(['error' => 'Brand account not found in database.']);
        exit;
    }
    echo json_encode($data);
    exit;
}

if ($tab === 'creators' && !empty($_GET['creator_inspect_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['creator_inspect_id'];
    $data = ($cid > 0) ? DemoDataService::getAdminCreatorInspectData($cid) : null;
    if (!$data) {
        http_response_code(404);
        echo json_encode(['error' => 'Creator account not found in database.']);
        exit;
    }
    echo json_encode($data);
    exit;
}

if ($tab === 'collaborations' && !empty($_GET['collab_inspect_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['collab_inspect_id'];
    $data = ($cid > 0) ? DemoDataService::getAdminCollaborationInspectData($cid) : null;
    if (!$data) {
        http_response_code(404);
        echo json_encode(['error' => 'Collaboration record not found in database.']);
        exit;
    }
    echo json_encode($data);
    exit;
}
// =========================================================================
if ($tab === 'campaigns' && !empty($_GET['campaign_preview_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_preview_id'];
    $preview = ($cid > 0) ? DemoDataService::getAdminCampaignPreviewData($cid) : null;
    if (!$preview) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign preview not found in database.']);
        exit;
    }
    echo json_encode($preview);
    exit;
}

if ($tab === 'campaigns' && !empty($_GET['campaign_details_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_details_id'];
    $details = ($cid > 0) ? DemoDataService::getAdminCampaignFullDetails($cid) : null;
    if (!$details) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign details not found in database.']);
        exit;
    }
    echo json_encode($details);
    exit;
}

if ($tab === 'campaigns' && !empty($_GET['campaign_collabs_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_collabs_id'];
    $collabs = ($cid > 0) ? DemoDataService::getAdminCampaignCollaborations($cid) : null;
    if (!$collabs) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign collaborations not found in database.']);
        exit;
    }
    echo json_encode($collabs);
    exit;
}

if ($tab === 'campaigns' && !empty($_GET['campaign_view_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_view_id'];
    $details = ($cid > 0) ? DemoDataService::getAdminCampaignDetails($cid) : null;
    if (!$details || empty($details['campaign'])) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign record not found in database.']);
        exit;
    }

    $c = $details['campaign'];
    $offers = $details['offers'] ?? [];
    $appCount = count(array_filter($offers, fn($o) => ($o['offer_type'] ?? '') === 'APPLICATION'));
    $invCount = count(array_filter($offers, fn($o) => ($o['offer_type'] ?? '') === 'INVITATION'));
    $acceptedOffer = null;
    foreach ($offers as $o) {
        if (($o['status'] ?? '') === 'ACCEPTED') {
            $acceptedOffer = $o;
            break;
        }
    }

    $deliv = $details['deliverable'];
    $vLogs = $details['verification_logs'] ?? [];
    $latestProbe = $vLogs[0] ?? null;
    $txs = $details['escrow_transactions'] ?? [];
    $latestTx = $txs[0] ?? null;
    $settlement = $details['settlement'];
    $govLogs = $details['governance_logs'] ?? [];

    echo json_encode([
        'id' => (int)$c['id'],
        'title' => $c['title'] ?? '',
        'brand_name' => $c['brand_name'] ?? 'Brand Sponsor',
        'creator_name' => $c['creator_name'] ?? 'Unassigned',
        'category' => $c['category'] ?? 'General',
        'platform' => ucfirst($c['platform'] ?? 'Multi'),
        'deliverable_type' => $c['deliverable_type'] ?? '',
        'description' => $c['description'] ?? 'No campaign description provided.',
        'requirements' => $c['requirements'] ?? '—',
        'budget_formatted' => formatINR((float)($c['budget'] ?? 0)),
        'start_date' => !empty($c['created_at']) ? date('M d, Y', strtotime($c['created_at'])) : '—',
        'deadline' => !empty($c['deadline']) ? date('M d, Y', strtotime($c['deadline'])) : '—',
        'status' => $c['status'] ?? 'PENDING_APPROVAL',
        'status_label' => str_replace('_', ' ', $c['status'] ?? 'PENDING_APPROVAL'),
        'admin_notes' => $c['admin_notes'] ?? '',
        'application_details' => [
            'total_offers' => count($offers),
            'applications' => $appCount,
            'invitations' => $invCount,
            'accepted_creator' => $acceptedOffer['creator_name'] ?? ($c['creator_name'] !== 'Unassigned' ? $c['creator_name'] : 'Pending Selection'),
            'accepted_at' => !empty($acceptedOffer['responded_at']) ? date('M d, Y H:i', strtotime($acceptedOffer['responded_at'])) : null,
            'latest_governance' => !empty($govLogs[0]) ? (($govLogs[0]['action'] ?? '') . ' — ' . ($govLogs[0]['new_value'] ?? '')) : null,
        ],
        'deliverable_verification' => [
            'submitted' => !empty($deliv),
            'content_url' => $deliv['content_url'] ?? ($c['content_url'] ?? ''),
            'deliverable_status' => $deliv['status'] ?? 'NOT_SUBMITTED',
            'checks_done' => (int)($deliv['current_check_count'] ?? ($c['verified_checks'] ?? 0)),
            'checks_required' => (int)($deliv['required_check_count'] ?? ($c['total_checks'] ?? 3)),
            'latest_http_code' => $latestProbe['http_status_code'] ?? null,
            'latest_summary' => $latestProbe['response_summary'] ?? null,
        ],
        'escrow_payment' => [
            'tx_count' => count($txs),
            'latest_reference' => $latestTx['reference_code'] ?? 'Not Funded',
            'latest_type' => $latestTx['transaction_type'] ?? '—',
            'escrow_status' => $latestTx['status'] ?? 'UNFUNDED',
            'settled' => !empty($settlement),
            'settled_amount' => !empty($settlement) ? formatINR((float)$settlement['settled_amount']) : null,
            'settled_at' => !empty($settlement['settled_at']) ? date('M d, Y H:i', strtotime($settlement['settled_at'])) : null,
        ],
    ]);
    exit;
}

// =========================================================================
// AUTHENTICATED VERIFICATION EVIDENCE IMAGE STREAMER
// =========================================================================
if ($tab === 'verification' && !empty($_GET['evidence_file'])) {
    $fname = basename((string)$_GET['evidence_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid evidence filename.');
    }
    $baseDir = realpath(__DIR__ . '/uploads/evidence');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Evidence file not found.');
    }
    $imgInfo = @getimagesize($targetPath);
    $mime = $imgInfo['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Forbidden file type.');
    }
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="' . $fname . '"');
    }
    readfile($targetPath);
    exit;
}

// =========================================================================
// AUTHENTICATED ADMIN REPORT EVIDENCE STREAMER
// =========================================================================
if ($tab === 'reports' && !empty($_GET['report_evidence_file'])) {
    $fname = basename((string)$_GET['report_evidence_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid report evidence filename.');
    }
    $baseDir = realpath(__DIR__ . '/uploads/reports');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Report evidence file not found.');
    }
    $ext = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
    $mime = '';
    if ($ext === 'pdf') {
        $mime = 'application/pdf';
    } else {
        $imgInfo = @getimagesize($targetPath);
        $mime = $imgInfo['mime'] ?? '';
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
        http_response_code(403);
        exit('Forbidden file type.');
    }
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    readfile($targetPath);
    exit;
}

// =========================================================================
// AUTHENTICATED VERIFICATION TIMELINE ENDPOINT (Verification -> View Evidence)
// =========================================================================
if ($tab === 'verification' && !empty($_GET['verif_timeline_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['verif_timeline_id'];
    $camp = ($cid > 0) ? DemoDataService::getCampaignById($cid) : null;
    if (!$camp) {
        http_response_code(404);
        echo json_encode(['error' => 'Deliverable campaign record not found.']);
        exit;
    }

    $delivRows = array_values(array_filter(DemoDataService::getDeliverables(), fn($d) => (int)($d['campaign_id'] ?? 0) === $cid));
    $deliv = $delivRows[0] ?? null;
    $vLogs = DemoDataService::getVerificationLogs($cid);

    $linkVerifRow = null;
    foreach (ContentVerificationService::getLinkVerifications(null, null) as $lvCandidate) {
        if ((int)($lvCandidate['campaign_id'] ?? 0) === $cid) {
            $linkVerifRow = $lvCandidate;
            break;
        }
    }
    $snapOverview = ContentVerificationService::getContentSnapshotsOverview(null, null, BASE_URL);
    $campSnaps = array_values(array_filter($snapOverview['all_snapshots'] ?? [], fn($s) => (int)($s['campaign_id'] ?? 0) === $cid));
    $delivIdResolved = (int)($linkVerifRow['deliverable_id'] ?? ($deliv['id'] ?? 0));
    $threeStageData = ContentVerificationService::getThreeStageDeliverableDetails($delivIdResolved, $vLogs, $campSnaps);

    $ytId = null;
    $contentUrl = $deliv['content_url'] ?? ($camp['content_url'] ?? '');
    if (!empty($contentUrl) && preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', $contentUrl, $m)) {
        $ytId = $m[1];
    }

    $allEvidence = [];
    $timeline = array_map(function ($vl) use (&$allEvidence) {
        $chkNum = (int)($vl['check_number'] ?? 0);
        $isManual = ($chkNum === 99);
        $stageLabel = $isManual ? 'Manual Admin Review' : ContentVerificationService::checkpointLabelForNumber($chkNum);
        $evFiles = DemoDataService::extractEvidenceFiles($vl['raw_headers'] ?? null);
        $evUrls = [];
        foreach ($evFiles as $ef) {
            if (ContentVerificationService::resolveValidSnapshotFile($ef) === null) {
                continue;
            }
            $u = BASE_URL . '/admin.php?tab=verification&evidence_file=' . urlencode($ef);
            $evUrls[] = ['filename' => $ef, 'url' => $u, 'download_url' => $u . '&download=1'];
            $allEvidence[] = [
                'stage' => $stageLabel,
                'check_number' => $chkNum,
                'filename' => $ef,
                'url' => $u,
                'download_url' => $u . '&download=1',
                'captured_at' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime($vl['executed_at'])) : 'Initial',
            ];
        }
        return [
            'stage' => $stageLabel,
            'source' => $isManual ? 'Manual Admin Review' : 'Automated Bot Probe',
            'is_manual' => $isManual,
            'check_number' => $chkNum,
            'status' => strtoupper($vl['status'] ?? 'PENDING'),
            'http_code' => $vl['http_status_code'] ? (string)$vl['http_status_code'] : '—',
            'ip_resolved' => $vl['ip_resolved'] ?: '—',
            'latency' => !empty($vl['response_time_ms']) ? ($vl['response_time_ms'] . ' ms') : '—',
            'scheduled_at' => !empty($vl['scheduled_at']) ? date('M d, Y H:i', strtotime($vl['scheduled_at'])) : '—',
            'executed_at' => !empty($vl['executed_at']) ? date('M d, Y H:i:s', strtotime($vl['executed_at'])) : 'Scheduled / Pending',
            'summary' => $vl['summary'] ?? '',
            'raw_headers' => $vl['raw_headers'] ?? '',
            'error_details' => $vl['error_details'] ?? '',
            'evidence_files' => $evUrls,
        ];
    }, $vLogs);

    $lvBadgeInfo = ContentVerificationService::formatLinkStatusBadge((string)($linkVerifRow['link_status'] ?? ($deliv['link_status'] ?? 'PENDING')));
    $admCapSt = strtoupper((string)($linkVerifRow['capture_status'] ?? ($deliv['capture_status'] ?? 'PENDING')));
    $admCapOut = strtoupper((string)($linkVerifRow['capture_outcome'] ?? ($deliv['capture_outcome'] ?? '')));
    $admLinkSt = strtoupper((string)($linkVerifRow['link_status'] ?? ($deliv['link_status'] ?? 'PENDING')));
    $admCapMeta = ContentVerificationService::formatCaptureOutcomeBadge($admCapSt, $admCapOut, $admLinkSt, !empty($linkVerifRow['has_valid_snapshot']));
    $admDiagRaw = (string)($linkVerifRow['capture_diagnostics'] ?? ($deliv['capture_diagnostics'] ?? ''));
    $admDiagArr = $admDiagRaw !== '' ? json_decode($admDiagRaw, true) : null;
    echo json_encode([
        'campaign_id' => $cid,
        'deliverable_id' => $delivIdResolved,
        'campaign_title' => $camp['title'] ?? ('Campaign #' . $cid),
        'creator_name' => $deliv['creator_name'] ?? ($camp['creator_name'] ?? 'Creator'),
        'brand_name' => $deliv['brand_name'] ?? ($camp['brand_name'] ?? 'Brand'),
        'platform' => ucfirst($deliv['platform'] ?? ($camp['platform'] ?? 'Web')),
        'content_url' => $contentUrl,
        'canonical_url' => (string)($linkVerifRow['canonical_url'] ?? ($deliv['canonical_url'] ?? $contentUrl)),
        'deliverable_status' => strtoupper($deliv['status'] ?? 'PENDING'),
        'link_status' => $admLinkSt,
        'link_status_label' => $lvBadgeInfo['label'],
        'link_http_code' => !empty($linkVerifRow['link_http_code']) ? (int)$linkVerifRow['link_http_code'] : null,
        'link_last_checked_at' => !empty($linkVerifRow['link_last_checked_at']) ? date('M d, Y H:i', strtotime((string)$linkVerifRow['link_last_checked_at'])) : 'Pending',
        'link_verification_summary' => (string)($linkVerifRow['link_verification_summary'] ?? ($deliv['link_verification_summary'] ?? '')),
        'capture_status' => $admCapSt,
        'capture_outcome' => $admCapMeta['key'],
        'capture_state_meta' => $admCapMeta,
        'capture_reason' => (string)($linkVerifRow['capture_reason'] ?? ($deliv['capture_reason'] ?? '')),
        'capture_diagnostics' => is_array($admDiagArr) ? $admDiagArr : null,
        'instagram_graph_status' => class_exists('InstagramGraphService') ? InstagramGraphService::getIntegrationStatus() : null,
        'has_valid_snapshot' => !empty($linkVerifRow['has_valid_snapshot']),
        'latest_snapshot' => $linkVerifRow['latest_snapshot'] ?? null,
        'retention_status' => strtoupper((string)($linkVerifRow['retention_status'] ?? ($deliv['retention_status'] ?? 'PENDING'))),
        'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime($deliv['submitted_at'])) : '—',
        'admin_notes' => $deliv['notes'] ?? ($camp['admin_notes'] ?? ''),
        'thumbnail_url' => $ytId ? "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg" : null,
        'embed_url' => $ytId ? "https://www.youtube-nocookie.com/embed/{$ytId}" : null,
        'three_stages' => $threeStageData['stages'],
        'older_snapshots' => $threeStageData['older_snapshots'],
        'capturable_snapshots' => $threeStageData['capturable_snapshots'],
        'comparison' => $threeStageData['comparison'],
        'content_snapshots' => $campSnaps,
        'evidence_gallery' => $allEvidence,
        'previous_evidence' => count($allEvidence) >= 2 ? $allEvidence[0] : null,
        'latest_evidence' => count($allEvidence) >= 1 ? $allEvidence[count($allEvidence) - 1] : null,
        'timeline' => $timeline,
    ]);
    exit;
}

$dateFrom = isset($_GET['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($_GET['date_from'])) ? trim($_GET['date_from']) : '';
$dateTo = isset($_GET['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($_GET['date_to'])) ? trim($_GET['date_to']) : '';
$matchesDateFilter = static function (array $row, string $field = 'created_at') use ($dateFrom, $dateTo): bool {
    $d = substr((string)($row[$field] ?? ''), 0, 10);
    if ($d === '') {
        return $dateFrom === '' && $dateTo === '';
    }
    if ($dateFrom !== '' && $d < $dateFrom) {
        return false;
    }
    if ($dateTo !== '' && $d > $dateTo) {
        return false;
    }
    return true;
};

// =========================================================================
// CSV EXPORT HANDLER (Must run before any HTML output)
// =========================================================================
if ($tab === 'reports' && !empty($_GET['export'])) {
    $exportType = $_GET['export'];
    $filename = "creatortrust_{$exportType}_" . date('Ymd_His') . ".csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');

    if ($exportType === 'campaigns') {
        fputcsv($out, ['ID', 'Title', 'Brand', 'Creator', 'Platform', 'Category', 'Budget (INR)', 'Status', 'Deadline', 'Created At']);
        foreach (array_filter(DemoDataService::getCampaigns(), fn($r) => $matchesDateFilter($r)) as $c) {
            fputcsv($out, [
                $c['id'], $c['title'], $c['brand_name'] ?? '', $c['creator_name'] ?? 'Unassigned',
                $c['platform'], $c['category'] ?? 'General', $c['budget'], $c['status'], $c['deadline'], $c['created_at']
            ]);
        }
    } elseif ($exportType === 'escrow') {
        fputcsv($out, ['Tx ID', 'Reference Code', 'Campaign', 'Brand', 'Creator', 'Type', 'Amount (INR)', 'Status', 'Notes', 'Created At']);
        foreach (array_filter(DemoDataService::getEscrowTransactions(), fn($r) => $matchesDateFilter($r)) as $t) {
            fputcsv($out, [
                $t['id'], $t['reference_code'] ?? '', $t['campaign_title'] ?? '', $t['brand_name'] ?? '',
                $t['creator_name'] ?? '', $t['transaction_type'] ?? '', $t['amount'], $t['status'], $t['notes'] ?? '', $t['created_at']
            ]);
        }
    } elseif ($exportType === 'refunds') {
        fputcsv($out, ['Tx ID', 'Reference Code', 'Campaign', 'Brand', 'Amount (INR)', 'Status', 'Notes', 'Created At']);
        $refundTxs = array_filter(DemoDataService::getEscrowTransactions(), fn($t) => (($t['transaction_type'] ?? '') === 'REFUND_SIMULATED' || ($t['status'] ?? '') === 'REFUNDED') && $matchesDateFilter($t));
        foreach ($refundTxs as $t) {
            fputcsv($out, [
                $t['id'], $t['reference_code'] ?? '', $t['campaign_title'] ?? '', $t['brand_name'] ?? '',
                $t['amount'], $t['status'], $t['notes'] ?? '', $t['created_at']
            ]);
        }
    } elseif ($exportType === 'disputes') {
        fputcsv($out, ['Dispute ID', 'Campaign', 'Brand', 'Creator', 'Amount (INR)', 'Reason', 'Status', 'Resolution Notes', 'Created At']);
        foreach (array_filter(DemoDataService::getDisputes(), fn($r) => $matchesDateFilter($r)) as $d) {
            fputcsv($out, [
                $d['id'], $d['campaign_title'] ?? '', $d['brand_name'] ?? '', $d['creator_name'] ?? '',
                $d['budget'] ?? 0, $d['reason'] ?? '', $d['status'] ?? '', $d['resolution_notes'] ?? '', $d['created_at'] ?? ''
            ]);
        }
    } elseif ($exportType === 'users') {
        fputcsv($out, ['User ID', 'Name', 'Email', 'Role', 'Status', 'Platform', 'Handle', 'Simulated Balance (INR)', 'Joined']);
        foreach (array_filter(DemoDataService::getUsers(), fn($r) => $matchesDateFilter($r)) as $u) {
            fputcsv($out, [
                $u['id'], $u['name'], $u['email'], $u['role'], $u['status'] ?? 'ACTIVE',
                $u['platform'] ?? '', $u['handle'] ?? '', $u['simulated_balance'] ?? 0, $u['created_at'] ?? ''
            ]);
        }
    }

    DemoDataService::addAuditLog('system', (int)$user['id'], 'REPORT_EXPORTED', "Admin exported {$exportType} CSV report" . ($dateFrom || $dateTo ? " ({$dateFrom} to {$dateTo})" : ''), (int)$user['id']);
    fclose($out);
    exit;
}

// =========================================================================
// ADMIN POST ACTIONS (Preserves all existing actions + adds module actions)
// =========================================================================
$message = null;
$messageType = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        $message = "Session security token expired. Please try again.";
        $messageType = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. Simplified User Account Actions (Suspend / Reactivate)
        if ($action === 'update_user_status') {
            $isAjax = !empty($_POST['ajax']);
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $newStatus = strtoupper(trim($_POST['new_status'] ?? 'ACTIVE'));
            $intent = strtolower(trim($_POST['intent'] ?? ''));
            if ($intent === '') {
                $intent = ($newStatus === 'SUSPENDED') ? 'suspend' : 'reactivate';
            }
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            $targetUser = ($targetUserId > 0) ? DemoDataService::getUserById($targetUserId) : null;
            $statusAfter = strtoupper((string)($targetUser['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';

            if (!$targetUser) {
                $message = "Target user account not found.";
                $messageType = "error";
            } elseif ($targetUserId === (int)$user['id']) {
                $message = "You cannot suspend or modify your own current administrator account.";
                $messageType = "error";
            } elseif (strtolower($targetUser['role'] ?? '') === 'admin') {
                $message = "Protected administrator accounts cannot be suspended.";
                $messageType = "error";
            } else {
                $actRes = DemoDataService::performUserAccountAction($targetUserId, $intent, $adminNotes, (int)$user['id']);
                $message = !empty($actRes['success'])
                    ? (string)$actRes['message']
                    : (string)($actRes['error'] ?? 'Could not update user account.');
                $messageType = !empty($actRes['success']) ? "success" : "error";
                if (!empty($actRes['success'])) {
                    $statusAfter = (string)($actRes['status'] ?? $statusAfter);
                }
            }

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code($messageType === 'success' ? 200 : 400);
                echo json_encode([
                    'success' => $messageType === 'success',
                    'message' => $message,
                    'user_id' => $targetUserId,
                    'user_name' => $targetUser['name'] ?? '',
                    'status' => $statusAfter,
                ]);
                exit;
            }
        }
        // 1b. Admin Review of Reported Brand / Creator Account
        elseif ($action === 'mark_reported_reviewed') {
            $targetUid = (int)($_POST['target_user_id'] ?? 0);
            $revNotes = trim((string)($_POST['review_notes'] ?? ''));
            $revRes = DemoDataService::markReportedAccountReviewed($targetUid, $revNotes, (int)$user['id']);
            $message = !empty($revRes['success'])
                ? ($revRes['message'] ?? 'Account review recorded cleanly.')
                : ($revRes['error'] ?? 'Could not record review.');
            $messageType = !empty($revRes['success']) ? 'success' : 'error';
        }
        // 2. Campaign Approval
        elseif ($action === 'approve_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            $ok = DemoDataService::approveCampaign($campaignId, (int)$user['id'], $adminNotes);
            $message = $ok ? "Campaign #{$campaignId} approved and opened for creator applications." : "Failed to approve campaign.";
            $messageType = $ok ? "success" : "error";
        }
        // 3. Campaign Request Changes
        elseif ($action === 'request_changes_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            if (empty($adminNotes)) {
                $message = "Please provide admin notes specifying required updates.";
                $messageType = "error";
            } else {
                DemoDataService::requestChangesCampaign($campaignId, (int)$user['id'], $adminNotes);
                $message = "Changes requested for Campaign #{$campaignId}. Brand sponsor notified.";
                $messageType = "success";
            }
        }
        // 4. Campaign Rejection & Cancellation
        elseif ($action === 'reject_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            if (empty($adminNotes)) {
                $message = "Please provide an explanation for rejecting this campaign.";
                $messageType = "error";
            } else {
                DemoDataService::rejectCampaign($campaignId, (int)$user['id'], $adminNotes);
                $message = "Campaign #{$campaignId} rejected. Simulated escrow refunded to brand.";
                $messageType = "success";
            }
        } elseif ($action === 'suspend_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $reason = trim((string)($_POST['admin_notes'] ?? '')) ?: 'Suspended by administrator for policy review';
            if ($campaignId > 0) {
                DemoDataService::updateCampaignStatus($campaignId, 'REVIEW_REQUIRED');
                if (Database::isConnected()) {
                    Database::execute("UPDATE campaigns SET admin_notes = ? WHERE id = ?", [$reason, $campaignId]);
                }
                DemoDataService::addAuditLog('campaign', $campaignId, 'CAMPAIGN_SUSPENDED', $reason, (int)$user['id']);
                $cRow = DemoDataService::getCampaignById($campaignId);
                if ($cRow && !empty($cRow['brand_id'])) {
                    DemoDataService::insertNotificationSafe(
                        (int)$cRow['brand_id'],
                        'Campaign Suspended by Admin',
                        "Campaign \"{$cRow['title']}\" was placed under review/suspension: {$reason}",
                        'campaign',
                        'brand.php?tab=campaigns',
                        $campaignId
                    );
                }
                $message = "Campaign #{$campaignId} suspended cleanly and brand notified.";
                $messageType = "success";
            } else {
                $message = "Invalid campaign ID.";
                $messageType = "error";
            }
        } elseif ($action === 'reactivate_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $notes = trim((string)($_POST['admin_notes'] ?? ''));
            $ok = DemoDataService::reactivateCampaign($campaignId, (int)$user['id'], $notes);
            $message = $ok
                ? "Campaign #{$campaignId} reactivated to its active workflow status and brand notified."
                : "Campaign #{$campaignId} could not be reactivated (invalid state or missing record).";
            $messageType = $ok ? "success" : "error";
        } elseif ($action === 'flag_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $reason = trim((string)($_POST['admin_notes'] ?? ''));
            if ($campaignId <= 0 || $reason === '') {
                $message = "Please specify a clear policy reason before flagging or suspending a campaign.";
                $messageType = "error";
            } else {
                DemoDataService::updateCampaignStatus($campaignId, 'REVIEW_REQUIRED');
                if (Database::isConnected()) {
                    Database::execute("UPDATE campaigns SET admin_notes = ? WHERE id = ?", [$reason, $campaignId]);
                }
                DemoDataService::addAuditLog('campaign', $campaignId, 'CAMPAIGN_FLAGGED', $reason, (int)$user['id']);
                $cRow = DemoDataService::getCampaignById($campaignId);
                if ($cRow && !empty($cRow['brand_id'])) {
                    DemoDataService::insertNotificationSafe(
                        (int)$cRow['brand_id'],
                        'Campaign Flagged for Policy Review',
                        "Campaign \"{$cRow['title']}\" was flagged/suspended by Admin: {$reason}",
                        'campaign',
                        'brand.php?tab=campaigns',
                        $campaignId
                    );
                }
                $message = "Campaign #{$campaignId} flagged & placed under admin review cleanly.";
                $messageType = "success";
            }
        } elseif ($action === 'cancel_campaign') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $reason = trim($_POST['admin_notes'] ?? 'Cancelled by administrator');
            $ok = DemoDataService::cancelCampaign($campaignId, (int)$user['id'], $reason);
            $message = $ok ? "Campaign #{$campaignId} cancelled and any held escrow refunded." : "Campaign #{$campaignId} could not be cancelled (already settled or closed).";
            $messageType = $ok ? "success" : "error";
        } elseif ($action === 'submit_admin_report') {
            $entityType = strtolower(trim((string)($_POST['entity_type'] ?? '')));
            $reason = trim((string)($_POST['reason'] ?? ''));
            $explanation = trim((string)($_POST['explanation'] ?? ''));
            $uploadedEvidence = null;
            $uploadErr = null;

            if (!empty($_FILES['evidence_file']) && ($_FILES['evidence_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $fErr = (int)$_FILES['evidence_file']['error'];
                $fSize = (int)($_FILES['evidence_file']['size'] ?? 0);
                $fTmp = (string)($_FILES['evidence_file']['tmp_name'] ?? '');
                if ($fErr !== UPLOAD_ERR_OK || !is_uploaded_file($fTmp)) {
                    $uploadErr = 'Evidence upload failed. Please try a valid PNG, JPG, WEBP, or PDF file.';
                } elseif ($fSize > 5 * 1024 * 1024) {
                    $uploadErr = 'Supporting evidence file must be 5 MB or smaller.';
                } else {
                    $origName = (string)($_FILES['evidence_file']['name'] ?? 'evidence');
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    $allowedExts = ['png', 'jpg', 'jpeg', 'webp', 'pdf'];
                    $finfoMime = function_exists('finfo_open') ? (string)@finfo_file(finfo_open(FILEINFO_MIME_TYPE), $fTmp) : '';
                    $allowedMimes = ['image/png', 'image/jpeg', 'image/webp', 'application/pdf'];
                    if (!in_array($ext, $allowedExts, true) || ($finfoMime !== '' && !in_array($finfoMime, $allowedMimes, true))) {
                        $uploadErr = 'Unsupported evidence file format. Allowed: PNG, JPG, WEBP, PDF.';
                    } else {
                        $dir = __DIR__ . '/uploads/reports';
                        if (!is_dir($dir)) {
                            @mkdir($dir, 0755, true);
                        }
                        $safeName = 'rpt_' . bin2hex(random_bytes(8)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
                        if (@move_uploaded_file($fTmp, $dir . DIRECTORY_SEPARATOR . $safeName)) {
                            $uploadedEvidence = $safeName;
                        } else {
                            $uploadErr = 'Could not store uploaded evidence file on server.';
                        }
                    }
                }
            }

            if ($uploadErr !== null) {
                $message = $uploadErr;
                $messageType = "error";
            } else {
                $repRes = DemoDataService::submitAdminReport([
                    'entity_type' => $entityType,
                    'campaign_id' => (int)($_POST['campaign_id'] ?? 0),
                    'brand_user_id' => (int)($_POST['brand_user_id'] ?? 0),
                    'reason' => $reason,
                    'explanation' => $explanation,
                    'evidence_file' => $uploadedEvidence,
                ], (int)$user['id']);
                if (!empty($repRes['success'])) {
                    $rNum = (int)$repRes['report_id'];
                    $message = "Report #RPT-{$rNum} submitted cleanly to Admin Reports. No account or campaign was suspended automatically.";
                    $messageType = "success";
                } else {
                    $message = (string)($repRes['error'] ?? 'Could not submit report.');
                    $messageType = "error";
                }
            }
        } elseif ($action === 'update_admin_report_status') {
            $repId = (int)($_POST['report_id'] ?? 0);
            $newSt = strtoupper(trim((string)($_POST['review_status'] ?? 'UNDER_REVIEW')));
            $notes = trim((string)($_POST['admin_resolution_notes'] ?? ''));
            $ok = DemoDataService::updateAdminReportStatus($repId, $newSt, (int)$user['id'], $notes);
            $message = $ok
                ? "Report #RPT-{$repId} status updated to {$newSt}."
                : "Could not update Report #RPT-{$repId}.";
            $messageType = $ok ? "success" : "error";
        }
        // 5. Dispute Resolution
        elseif ($action === 'resolve_dispute') {
            $disputeId = (int)($_POST['dispute_id'] ?? 0);
            $resolution = $_POST['resolution'] ?? 'RESOLVED_CREATOR';
            $notes = trim($_POST['notes'] ?? 'Resolved by administrator');
            $ok = DemoDataService::resolveDispute($disputeId, $resolution, $notes, (int)$user['id']);
            $message = $ok
                ? "Dispute #{$disputeId} resolved as '{$resolution}'. Recorded in simulated escrow ledger and audit log."
                : "Failed to resolve dispute.";
            $messageType = $ok ? "success" : "error";
        }
        // 6. Campaign Status Override (Governance only — never falsify escrow/settlement states)
        elseif ($action === 'override_status') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $newStatus = strtoupper(trim((string)($_POST['new_status'] ?? 'APPROVED')));
            if (in_array($newStatus, ['FUNDS_HELD', 'SETTLED', 'CONTENT_SUBMITTED', 'VERIFYING'], true)) {
                $message = "Cannot manually mark a collaboration as '{$newStatus}'. Escrow funding, deliverable submission, and payouts must occur through verified transactions.";
                $messageType = "error";
            } else {
                DemoDataService::updateCampaignStatus($campaignId, $newStatus);
                DemoDataService::addAuditLog('campaign', $campaignId, 'CAMPAIGN_STATUS_OVERRIDDEN', "Status updated to {$newStatus}", (int)$user['id']);
                $message = "Campaign #{$campaignId} status updated to '{$newStatus}'.";
                $messageType = "success";
            }
        }
        // 7. Manual Content Verification Review
        elseif ($action === 'manual_verify_deliverable') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $decision = strtoupper(trim($_POST['decision'] ?? 'VERIFIED'));
            $notes = trim($_POST['review_notes'] ?? '');
            if (in_array($decision, ['FAILED', 'FLAGGED'], true) && $notes === '') {
                $message = "Please enter a rejection reason or remarks before flagging Campaign #{$campaignId}.";
                $messageType = "error";
            } else {
                $ok = DemoDataService::manualReviewDeliverable($campaignId, $decision, (int)$user['id'], $notes);
                $message = $ok ? "Manual review recorded ({$decision}) for Campaign #{$campaignId}." : "Could not record verification review.";
                $messageType = $ok ? "success" : "error";
            }
        } elseif ($action === 'run_verification_check') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $res = DemoDataService::runVerificationCheckpoint($campaignId, (int)$user['id']);
            if (!empty($res['success'])) {
                $message = "Checkpoint #{$res['check_number']} executed ({$res['status']}): {$res['summary']}";
                $messageType = ($res['status'] === 'VERIFIED') ? 'success' : 'error';
            } else {
                $message = $res['error'] ?? "Could not execute verification checkpoint.";
                $messageType = "error";
            }
        } elseif ($action === 'run_auto_verify_capture') {
            $did = (int)($_POST['deliverable_id'] ?? 0);
            @set_time_limit(45);
            $res = ContentVerificationService::runRetentionRecheck($did, (int)$user['id'], 'MANUAL_RECHECK', true);
            $message = !empty($res['success'])
                ? ("Auto Link & Playwright Capture finished — Link: " . ($res['link_status'] ?? '') . " | Snapshot: " . ($res['capture_status'] ?? '') . " (" . ($res['summary'] ?? '') . ")")
                : ($res['error'] ?? "Unable to run automated capture.");
            $messageType = !empty($res['success']) ? "success" : "error";
        } elseif ($action === 'run_cron_retention_worker') {
            @set_time_limit(90);
            $stats = ContentVerificationService::runScheduledWorker(true, null);
            $message = "Retention Worker Completed — Processed: {$stats['processed']} | Captured: {$stats['captured']} | Unavailable: {$stats['unavailable']} | Removed/Failed: {$stats['failed']}.";
            $messageType = "success";
        } elseif ($action === 'upload_evidence_screenshot') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $deliverableIdPost = (int)($_POST['deliverable_id'] ?? 0);
            $checkNum = max(1, (int)($_POST['check_number'] ?? 1));
            $file = $_FILES['screenshot'] ?? [];
            $res = $deliverableIdPost > 0
                ? DemoDataService::saveDeliverableScreenshotEvidence($deliverableIdPost, $file, (int)$user['id'], 'admin')
                : DemoDataService::saveUploadedEvidenceFile($campaignId, $checkNum, $file, (int)$user['id']);
            if (!empty($res['success'])) {
                $message = "Verification screenshot uploaded securely ({$res['filename']}) for Campaign #{$campaignId}.";
                $messageType = "success";
            } else {
                $message = $res['error'] ?? "Failed to upload screenshot.";
                $messageType = "error";
            }
        }
        // 8. Admin Escrow Hold & Release
        elseif ($action === 'hold_escrow') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $notes = trim($_POST['hold_notes'] ?? 'Simulated escrow hold placed by administrator.');
            $ok = DemoDataService::holdEscrow($campaignId, (int)$user['id'], $notes);
            $message = $ok ? "Simulated escrow held for Campaign #{$campaignId}." : "Escrow is already held or campaign is ineligible for Campaign #{$campaignId}.";
            $messageType = $ok ? "success" : "error";
        } elseif ($action === 'release_escrow') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $ok = DemoDataService::releaseEscrow($campaignId, (int)$user['id']);
            $message = $ok ? "Simulated escrow released for Campaign #{$campaignId}." : "Escrow was already released or is ineligible for Campaign #{$campaignId}.";
            $messageType = $ok ? "success" : "error";
        } elseif ($action === 'release_milestone') {
            $milestoneId = (int)($_POST['milestone_id'] ?? 0);
            $res = DemoDataService::releaseMilestoneEscrow($milestoneId, (int)$user['id']);
            $message = !empty($res['success'])
                ? ("Milestone payout of " . formatINR((float)($res['amount'] ?? 0)) . " released (Ref: " . ($res['reference_code'] ?? '') . ").")
                : ($res['error'] ?? "Unable to release milestone payout.");
            $messageType = !empty($res['success']) ? "success" : "error";
        }
        // 9. Admin Refund Approval / Rejection
        elseif ($action === 'approve_refund') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $reason = trim($_POST['refund_reason'] ?? 'Approved by administrator');
            $ok = DemoDataService::refundEscrow($campaignId, (int)$user['id'], $reason);
            $message = $ok ? "Simulated escrow refund processed for Campaign #{$campaignId}." : "Escrow was already refunded or is ineligible for Campaign #{$campaignId}.";
            $messageType = $ok ? "success" : "error";
        } elseif ($action === 'reject_refund') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $reason = trim($_POST['refund_reason'] ?? 'Refund criteria not met');
            if ($reason === '') {
                $message = "Please provide a reason for rejecting the refund request.";
                $messageType = "error";
            } else {
                $rejRes = DemoDataService::rejectRefundRequest($campaignId, (int)$user['id'], $reason);
                $message = !empty($rejRes['success'])
                    ? "Refund request rejected for Campaign #{$campaignId} and restored to {$rejRes['restored_status']}."
                    : ($rejRes['error'] ?? "Could not decline refund request.");
                $messageType = !empty($rejRes['success']) ? "success" : "error";
            }
        }
        // 10. Notifications Management
        elseif ($action === 'mark_notif_read') {
            $nid = (int)($_POST['notif_id'] ?? 0);
            if ($nid > 0) DemoDataService::markNotificationRead($nid, (int)$user['id']);
            if (!empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => DemoDataService::getUnreadNotificationCount((int)$user['id']), 'message' => 'Notification marked as read.']);
                exit;
            }
            $message = "Notification marked as read.";
            $messageType = "success";
        } elseif ($action === 'mark_notif_unread') {
            $nid = (int)($_POST['notif_id'] ?? 0);
            if ($nid > 0) DemoDataService::markNotificationUnread($nid, (int)$user['id']);
            $message = "Notification marked as unread.";
            $messageType = "success";
        } elseif ($action === 'mark_all_notifs_read') {
            DemoDataService::markAllNotificationsRead((int)$user['id']);
            if (!empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'unread_count' => 0, 'message' => 'All notifications marked as read.']);
                exit;
            }
            $message = "All administrator notifications marked as read.";
            $messageType = "success";
        } elseif ($action === 'dismiss_notif') {
            $nid = (int)($_POST['notif_id'] ?? 0);
            if ($nid > 0) {
                DemoDataService::dismissNotification($nid, (int)$user['id']);
            }
            if (!empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json; charset=utf-8');
                $freshUnread = DemoDataService::getUnreadNotificationCount((int)$user['id']);
                echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => $freshUnread, 'message' => 'Notification dismissed.']);
                exit;
            }
            $message = "Notification dismissed.";
            $messageType = "success";
        }
        // 11. Admin Profile & Password Settings
        elseif ($action === 'update_admin_profile') {
            $newName = trim($_POST['name'] ?? '');
            $newHandle = trim($_POST['handle'] ?? '');
            $newBio = trim($_POST['bio'] ?? '');
            if (empty($newName)) {
                $message = "Administrator name cannot be empty.";
                $messageType = "error";
            } else {
                $ok = DemoDataService::updateUser((int)$user['id'], [
                    'name' => $newName,
                    'handle' => $newHandle,
                    'bio' => $newBio
                ]);
                $user = Auth::user();
                DemoDataService::addAuditLog('user', (int)$user['id'], 'ADMIN_PROFILE_UPDATED', "Profile details updated", (int)$user['id']);
                $message = $ok ? "Administrator profile updated successfully." : "Failed to update profile.";
                $messageType = $ok ? "success" : "error";
            }
        } elseif ($action === 'update_admin_password') {
            $currPw = $_POST['current_password'] ?? '';
            $newPw = $_POST['new_password'] ?? '';
            $confPw = $_POST['confirm_password'] ?? '';
            if ($newPw !== $confPw) {
                $message = "New passwords do not match.";
                $messageType = "error";
            } else {
                $res = DemoDataService::updateUserPassword((int)$user['id'], $currPw, $newPw);
                $message = $res['success'] ? "Administrator password updated securely." : ($res['error'] ?? "Password update failed.");
                $messageType = $res['success'] ? "success" : "error";
            }
        }
        // 12. Configurable Platform Service Fee, GST & Billing Details (prototype defaults: 5% Fee, 18% GST on Fee)
        elseif ($action === 'update_tax_settings') {
            $curTaxCfg = PaymentGatewayService::getPlatformTaxSettings();
            $feePct = isset($_POST['platform_fee_pct']) ? (float)$_POST['platform_fee_pct'] : (float)$curTaxCfg['platform_fee_pct'];
            $gstPct = isset($_POST['gst_rate_pct']) ? (float)$_POST['gst_rate_pct'] : (float)$curTaxCfg['gst_rate_pct'];
            $legalName = isset($_POST['platform_legal_name']) ? (string)$_POST['platform_legal_name'] : (string)($curTaxCfg['platform_legal_name'] ?? '');
            $gstin = isset($_POST['gstin_number']) ? (string)$_POST['gstin_number'] : (string)($curTaxCfg['gstin_number'] ?? '');
            $billingAddr = isset($_POST['platform_billing_address']) ? (string)$_POST['platform_billing_address'] : (string)($curTaxCfg['platform_billing_address'] ?? '');
            $calcMode = isset($_POST['fee_calc_mode']) ? (string)$_POST['fee_calc_mode'] : (string)($curTaxCfg['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP');
            $demoMode = array_key_exists('gst_demo_mode', $_POST) ? !empty($_POST['gst_demo_mode']) : !empty($curTaxCfg['gst_demo_mode']);
            $res = PaymentGatewayService::updatePlatformTaxSettings(
                (int)$user['id'],
                $gstPct,
                $feePct,
                $demoMode,
                $gstin,
                $legalName,
                $billingAddr,
                $calcMode
            );
            $message = !empty($res['success'])
                ? "Platform Service Fee ({$res['settings']['platform_fee_pct']}%) & GST ({$res['settings']['gst_rate_pct']}%) configuration saved. Applies to new funding transactions."
                : ($res['error'] ?? 'Failed to update platform fee and GST configuration.');
            $messageType = !empty($res['success']) ? 'success' : 'error';
        }
        // 13. Admin Notification Center Preferences
        elseif ($action === 'save_notif_settings') {
            $res = DemoDataService::saveAdminNotificationPreferences($_POST, (int)$user['id']);
            $message = !empty($res['success'])
                ? "Notification Center category preferences saved cleanly."
                : ($res['error'] ?? "Could not save notification preferences.");
            $messageType = !empty($res['success']) ? 'success' : 'error';
        }
    }
}

// =========================================================================
// HELPER FUNCTIONS FOR PRESENTATION & DATA PAGINATION
// =========================================================================
function admStatusBadgeClass(string $status): string {
    $s = strtoupper($status);
    if (in_array($s, ['ACTIVE', 'APPROVED', 'SETTLED', 'VERIFIED', 'RELEASED', 'READY_FOR_RELEASE', 'ACCEPTED', 'RESOLVED_CREATOR', 'RESOLVED_BRAND', 'PAID', 'PLATFORM_COMMISSION'], true)) {
        return 'green';
    }
    if (in_array($s, ['PENDING', 'PENDING_APPROVAL', 'AWAITING_PAYMENT', 'INITIATED', 'VERIFYING', 'HELD', 'FUNDS_HELD', 'OFFERED', 'UNDER_REVIEW', 'CHANGES_REQUESTED', 'FLAGGED', 'INCONCLUSIVE', 'GST_COLLECTED'], true)) {
        return 'amber';
    }
    if (in_array($s, ['SUSPENDED', 'REJECTED', 'FAILED', 'OPEN', 'CANCELLED', 'REFUNDED', 'REVIEW_REQUIRED', 'DECLINED', 'COMMISSION_REVERSED', 'GST_REVERSED'], true)) {
        return 'red';
    }
    return 'navy';
}

function admAvatarUrl(array $u): string {
    if (!empty($u['avatar_url'])) {
        return $u['avatar_url'];
    }
    return 'https://ui-avatars.com/api/?background=DCEAFF&color=061A38&bold=true&name=' . urlencode($u['name'] ?? 'CT');
}

function admExtractYoutubeThumb(?string $url): ?string {
    if (empty($url)) return null;
    if (preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', $url, $m)) {
        return "https://img.youtube.com/vi/{$m[1]}/hqdefault.jpg";
    }
    return null;
}

function admPlatformIconSvg(string $platform, string $url = ''): array {
    $p = strtolower(trim($platform));
    $u = strtolower($url);
    if ($p === 'youtube' || str_contains($u, 'youtube.com') || str_contains($u, 'youtu.be')) {
        return [
            'label' => 'YouTube',
            'color' => '#DC2626',
            'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M23.5 6.2a3 3 0 0 0-2.1-2.1C19.5 3.6 12 3.6 12 3.6s-7.5 0-9.4.5A3 3 0 0 0 .5 6.2 31.2 31.2 0 0 0 0 12a31.2 31.2 0 0 0 .5 5.8 3 3 0 0 0 2.1 2.1c1.9.5 9.4.5 9.4.5s7.5 0 9.4-.5a3 3 0 0 0 2.1-2.1A31.2 31.2 0 0 0 24 12a31.2 31.2 0 0 0-.5-5.8zM9.6 15.6V8.4l6.2 3.6-6.2 3.6z"/></svg>',
        ];
    }
    if ($p === 'instagram' || str_contains($u, 'instagram.com')) {
        return [
            'label' => 'Instagram',
            'color' => '#C026D3',
            'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1"/></svg>',
        ];
    }
    if ($p === 'tiktok' || str_contains($u, 'tiktok.com')) {
        return [
            'label' => 'TikTok',
            'color' => '#0F172A',
            'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 12a4 4 0 1 0 4 4V4a5 5 0 0 0 5 5"/></svg>',
        ];
    }
    if ($p === 'x' || $p === 'twitter' || str_contains($u, 'x.com') || str_contains($u, 'twitter.com')) {
        return [
            'label' => 'X / Twitter',
            'color' => '#0F172A',
            'svg' => '<svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.2 2.25h3.5l-7.6 8.7 9 11.8h-7l-5.5-7.2-6.3 7.2H.8l8.1-9.3L.3 2.25h7.2l5 6.6 5.7-6.6z"/></svg>',
        ];
    }
    if ($p === 'facebook' || str_contains($u, 'facebook.com') || str_contains($u, 'fb.watch')) {
        return [
            'label' => 'Facebook',
            'color' => '#2563EB',
            'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14 13.5h2.5l1-4H14v-2c0-1.03 0-2 2-2h1.5V2.14c-.33-.04-1.56-.14-2.86-.14-2.72 0-4.64 1.66-4.64 4.7v2.8H7v4h3V22h4v-8.5z"/></svg>',
        ];
    }
    if ($p === 'linkedin' || str_contains($u, 'linkedin.com')) {
        return [
            'label' => 'LinkedIn',
            'color' => '#1D4ED8',
            'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="20" rx="3"/><line x1="7" y1="10" x2="7" y2="17"/><line x1="7" y1="7" x2="7" y2="7.01"/><path d="M11 17v-4a3 3 0 0 1 6 0v4"/></svg>',
        ];
    }
    return [
        'label' => ucfirst($platform !== '' ? $platform : 'Web'),
        'color' => '#475569',
        'svg' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>',
    ];
}

function admPaginate(array $items, string $paramName = 'page', int $perPage = 10): array {
    $total = count($items);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($totalPages, (int)($_GET[$paramName] ?? 1)));
    $offset = ($page - 1) * $perPage;
    return [
        'items' => array_slice($items, $offset, $perPage),
        'total' => $total,
        'page' => $page,
        'totalPages' => $totalPages,
        'perPage' => $perPage
    ];
}

// =========================================================================
// LOAD DATABASE RECORDS & FILTERS
// =========================================================================
$allUsers = DemoDataService::getUsers();
$allCampaigns = DemoDataService::getCampaigns();
$metrics = DemoDataService::getEscrowMetrics();
$disputes = DemoDataService::getDisputes();
$allOffers = DemoDataService::getOffers();
$deliverables = DemoDataService::getDeliverables();
$logs = DemoDataService::getVerificationLogs();
$transactions = DemoDataService::getEscrowTransactions();
$adminNotifs = DemoDataService::getNotifications((int)$user['id']);
$platformNotifs = DemoDataService::getAllPlatformNotifications(80);
$unreadNotifCount = count(array_filter($adminNotifs, fn($n) => empty($n['is_read'])));

// Overview Counts
$creatorUsersCount = count(array_filter($allUsers, fn($u) => strtolower((string)($u['role'] ?? '')) === 'creator'));
$brandUsersCount = count(array_filter($allUsers, fn($u) => strtolower((string)($u['role'] ?? '')) === 'brand'));
$directoryUsers = array_values(array_filter($allUsers, fn($u) => in_array(strtolower((string)($u['role'] ?? '')), ['brand', 'creator'], true)));
$directoryUsersCount = count($directoryUsers);
$pendingCampCount = count(array_filter($allCampaigns, fn($c) => ($c['status'] ?? '') === 'PENDING_APPROVAL'));
$openDisputesCount = count(array_filter($disputes, fn($d) => in_array($d['status'] ?? '', ['OPEN', 'UNDER_REVIEW'], true)));
$failedVerifCount = count(array_filter($deliverables, fn($d) => in_array($d['status'] ?? '', ['FAILED', 'FLAGGED'], true)));
$pendingVerifTotal = (int)$metrics['pending_verifications'] + $failedVerifCount;
$pendingRefundCandidates = array_values(array_filter($allCampaigns, function ($c) {
    return !empty($c['refund_requested']) || in_array($c['status'] ?? '', ['CHANGES_REQUESTED', 'REVIEW_REQUIRED'], true);
}));
$refundTransactions = array_values(array_filter($transactions, fn($t) => ($t['transaction_type'] ?? '') === 'REFUND_SIMULATED' || ($t['status'] ?? '') === 'REFUNDED'));
$pendingRefundCount = count($pendingRefundCandidates);

// Tab-specific filters
$userSub = strtolower(trim((string)($_GET['sub'] ?? 'all')));
if (!in_array($userSub, ['all', 'creators', 'brands'], true)) {
    $userSub = 'all';
}
$hasExplicitRoleFilter = array_key_exists('role_filter', $_GET);
$userRoleFilter = strtolower(trim($_GET['role_filter'] ?? ''));
if (!$hasExplicitRoleFilter && $userRoleFilter === '' && $userSub === 'brands') $userRoleFilter = 'brand';
if (!$hasExplicitRoleFilter && $userRoleFilter === '' && $userSub === 'creators') $userRoleFilter = 'creator';
if ($userRoleFilter === 'creator') $userSub = 'creators';
elseif ($userRoleFilter === 'brand') $userSub = 'brands';

$userStatusFilter = strtoupper(trim($_GET['status_filter'] ?? ''));
if (!in_array($userStatusFilter, ['ACTIVE', 'SUSPENDED'], true)) {
    $userStatusFilter = '';
}
$userSearch = trim($_GET['user_search'] ?? '');
$userViewMode = strtolower(trim((string)($_GET['view'] ?? 'card')));
if (!in_array($userViewMode, ['card', 'table'], true)) {
    $userViewMode = 'card';
}

$userFilters = [];
if (in_array($userRoleFilter, ['brand', 'creator', 'admin'], true)) $userFilters['role'] = $userRoleFilter;
if (!empty($userStatusFilter)) $userFilters['status'] = $userStatusFilter;
if (!empty($userSearch)) $userFilters['search'] = $userSearch;
$filteredUsers = DemoDataService::getUsers($userFilters);
// All Users tab displays every registered Brand and Creator account unless role_filter=admin is explicitly requested
if ($userRoleFilter === '') {
    $filteredUsers = array_values(array_filter($filteredUsers, fn($u) => in_array(strtolower((string)($u['role'] ?? '')), ['brand', 'creator'], true)));
} else {
    $filteredUsers = array_values($filteredUsers);
}

$admInitialsFn = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    if (empty($parts) || $parts[0] === '') return 'CT';
    if (count($parts) === 1) return strtoupper(substr($parts[0], 0, 2));
    return strtoupper(substr($parts[0], 0, 1) . substr($parts[count($parts) - 1], 0, 1));
};
$admUsersPayload = [];
if ($tab === 'users') {
    foreach ($directoryUsers as $du) {
        $duName = (string)($du['name'] ?? '');
        $duRole = strtolower((string)($du['role'] ?? 'creator'));
        $duStatus = strtoupper((string)($du['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
        $duPlatRaw = trim((string)($du['platform'] ?? ''));
        $duPlat = $duPlatRaw !== '' ? ucfirst($duPlatRaw) : 'Multi';
        $duHandle = trim((string)($du['handle'] ?? ''));
        $hasAvatar = !empty(trim((string)($du['avatar_url'] ?? '')));
        $admUsersPayload[] = [
            'id' => (int)$du['id'],
            'name' => $duName,
            'email' => (string)($du['email'] ?? ''),
            'role' => $duRole,
            'status' => $duStatus,
            'platform' => $duPlat,
            'handle' => $duHandle,
            'has_avatar' => $hasAvatar,
            'avatar_url' => $hasAvatar ? (string)$du['avatar_url'] : '',
            'initials' => $admInitialsFn($duName),
            'joined_date' => !empty($du['created_at']) ? date('M d, Y', strtotime((string)$du['created_at'])) : 'Seed',
            'is_self' => ((int)$du['id'] === (int)$user['id']),
        ];
    }
}

$campStatusFilter = $_GET['camp_status'] ?? '';
$campSearch = trim($_GET['camp_search'] ?? '');
$campFilters = [];
if (!empty($campStatusFilter)) $campFilters['status'] = $campStatusFilter;
if (!empty($campSearch)) $campFilters['search'] = $campSearch;
$filteredCampaigns = DemoDataService::getCampaigns($campFilters);

$offerTypeFilter = $_GET['offer_type'] ?? '';
$offerStatusFilter = $_GET['offer_status'] ?? '';
$filteredOffers = array_values(array_filter($allOffers, function ($o) use ($offerTypeFilter, $offerStatusFilter) {
    if ($offerTypeFilter && strtoupper($o['offer_type'] ?? '') !== strtoupper($offerTypeFilter)) return false;
    if ($offerStatusFilter && strtoupper($o['status'] ?? '') !== strtoupper($offerStatusFilter)) return false;
    return true;
}));

$verifStatusFilter = $_GET['verif_status'] ?? '';
$verifSearch = trim($_GET['verif_search'] ?? '');
$delivStatusFilter = $_GET['deliv_status'] ?? '';
$filteredDeliverables = array_values(array_filter($deliverables, function ($d) use ($delivStatusFilter, $verifSearch) {
    if ($delivStatusFilter && strtoupper($d['status'] ?? '') !== strtoupper($delivStatusFilter)) return false;
    if ($verifSearch !== '') {
        $q = strtolower($verifSearch);
        if (!str_contains(strtolower($d['campaign_title'] ?? ''), $q) &&
            !str_contains(strtolower($d['creator_name'] ?? ''), $q) &&
            !str_contains(strtolower($d['content_url'] ?? ''), $q)) {
            return false;
        }
    }
    return true;
}));
$filteredLogs = array_values(array_filter($logs, function ($l) use ($verifStatusFilter, $verifSearch) {
    if ($verifStatusFilter && strtoupper($l['status'] ?? '') !== strtoupper($verifStatusFilter)) return false;
    if ($verifSearch !== '') {
        $q = strtolower($verifSearch);
        if (!str_contains(strtolower($l['campaign_title'] ?? ''), $q) &&
            !str_contains(strtolower($l['summary'] ?? ''), $q)) {
            return false;
        }
    }
    return true;
}));

$centralFinGlobal = DemoDataService::getCentralizedFinanceLedger();
$escrowStatusFilter = $_GET['escrow_status'] ?? '';
$escrowTypeFilter = $_GET['escrow_type'] ?? '';
$escrowSearch = trim($_GET['escrow_search'] ?? '');
$filteredTransactions = array_values(array_filter($centralFinGlobal['transaction_history'] ?? $transactions, function ($t) use ($escrowStatusFilter, $escrowTypeFilter, $escrowSearch) {
    if ($escrowStatusFilter && strtoupper($t['status'] ?? '') !== strtoupper($escrowStatusFilter)) return false;
    if ($escrowTypeFilter && strtoupper($t['transaction_type'] ?? '') !== strtoupper($escrowTypeFilter)) return false;
    if ($escrowSearch !== '') {
        $q = strtolower($escrowSearch);
        if (!str_contains(strtolower($t['reference_code'] ?? ''), $q) &&
            !str_contains(strtolower($t['campaign_title'] ?? ''), $q) &&
            !str_contains(strtolower($t['brand_name'] ?? ''), $q) &&
            !str_contains(strtolower($t['creator_name'] ?? ''), $q)) {
            return false;
        }
    }
    return true;
}));

// Dispute filter and case selection
$dispSub = $_GET['disp_sub'] ?? 'all';
$selectedCaseId = isset($_GET['case_id']) ? (int)$_GET['case_id'] : null;
$filteredDisputes = $disputes;
if ($dispSub === 'open') {
    $filteredDisputes = array_values(array_filter($disputes, fn($d) => in_array($d['status'] ?? '', ['OPEN', 'UNDER_REVIEW'], true)));
} elseif ($dispSub === 'resolved') {
    $filteredDisputes = array_values(array_filter($disputes, fn($d) => in_array($d['status'] ?? '', ['RESOLVED_CREATOR', 'RESOLVED_BRAND', 'DISMISSED'], true)));
}
if (!$selectedCaseId && !empty($filteredDisputes)) {
    $firstOpen = array_filter($filteredDisputes, fn($d) => in_array($d['status'] ?? '', ['OPEN', 'UNDER_REVIEW'], true));
    $selectedCaseId = !empty($firstOpen) ? (int)reset($firstOpen)['id'] : (int)$filteredDisputes[0]['id'];
}
$activeCase = null;
if ($selectedCaseId) {
    foreach ($disputes as $d) {
        if ((int)$d['id'] === $selectedCaseId) {
            $activeCase = $d;
            break;
        }
    }
}

$auditEntity = $_GET['entity'] ?? 'all';
$auditSearch = trim($_GET['audit_search'] ?? '');
$auditLogs = DemoDataService::getAuditLogs($auditEntity !== 'all' ? $auditEntity : null, 150);
if ($auditSearch !== '') {
    $q = strtolower($auditSearch);
    $auditLogs = array_values(array_filter($auditLogs, fn($a) =>
        str_contains(strtolower($a['action'] ?? ''), $q) ||
        str_contains(strtolower($a['new_value'] ?? ''), $q) ||
        str_contains(strtolower($a['actor_name'] ?? ''), $q)
    ));
}
$totalAuditCount = DemoDataService::getAuditLogCount();

$notifFilter = $_GET['notif_type'] ?? 'all';
$notifScope = $_GET['notif_scope'] ?? 'all';
$notifReadFilter = $_GET['notif_read'] ?? 'all';
$displayNotifs = ($notifScope === 'admin') ? $adminNotifs : $platformNotifs;
if ($notifFilter !== 'all') {
    $displayNotifs = array_values(array_filter($displayNotifs, fn($n) => strtolower($n['type'] ?? '') === strtolower($notifFilter)));
}
if ($notifReadFilter === 'unread') {
    $displayNotifs = array_values(array_filter($displayNotifs, fn($n) => empty($n['is_read'])));
} elseif ($notifReadFilter === 'read') {
    $displayNotifs = array_values(array_filter($displayNotifs, fn($n) => !empty($n['is_read'])));
}

// Charts & Analytics Data (MySQL-driven)
$chartsData = ($tab === 'overview' || $tab === 'reports') ? DemoDataService::getAdminDashboardChartsData($dateFrom ?: null, $dateTo ?: null) : null;
$analyticsData = ($tab === 'reports') ? DemoDataService::getAdminAnalyticsData($dateFrom ?: null, $dateTo ?: null) : null;
$recentActivity = ($tab === 'overview') ? DemoDataService::getRecentActivity() : [];
$admCookieTheme = strtolower(trim((string)($_COOKIE['ct_theme'] ?? '')));
if ($admCookieTheme === 'dark' || $admCookieTheme === 'light') {
    $admThemeCur = $admCookieTheme;
} else {
    $admThemeCur = (strtolower((string)($user['theme_preference'] ?? 'light')) === 'dark') ? 'dark' : 'light';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($admThemeCur) ?>" data-ct-user-id="<?= (int)$user['id'] ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <script>(function(){try{var t=localStorage.getItem('ct_global_theme');if(t!=='dark'&&t!=='light'){var m=document.cookie.match(/(?:^|;\s*)ct_theme=(light|dark)/);if(m)t=m[1];}if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();</script>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23061A38'/%3E%3Cpath d='M16 5l9 3.5V16c0 5.6-3.8 9.9-9 11.4C10.8 25.9 7 21.6 7 16V8.5L16 5z' fill='none' stroke='%23F2B705' stroke-width='2.2'/%3E%3Cpath d='M12 16l2.8 2.8 5.2-5.4' fill='none' stroke='%23FFFFFF' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <meta name="description" content="CreatorTrust Admin Operations Console">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/assets/css/admin.css') ?: time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/theme.css?v=<?= @filemtime(__DIR__ . '/assets/css/theme.css') ?: time() ?>">
    <script src="<?= BASE_URL ?>/assets/js/chart.umd.min.js"></script>
</head>
<body data-theme="<?= htmlspecialchars($admThemeCur) ?>" class="admin-shell-body">

<!-- ========================================================================= -->
<!-- STICKY NAVY TOP HEADER + HORIZONTAL ADMIN NAVIGATION BAR -->
<!-- ========================================================================= -->
<?php
    $admIsOverview = ($tab === 'overview');
    $admIsUsers = ($tab === 'users');
    $admIsCampaignsGrp = in_array($tab, ['campaigns', 'offers'], true);
    $admIsCollabs = ($tab === 'collaborations');
    $admIsVerif = ($tab === 'verification');
    $admIsTransGrp = in_array($tab, ['escrow', 'revenue', 'refunds', 'disputes'], true);
    $admIsReportsGrp = in_array($tab, ['reports', 'audit'], true);
    $admIsSettings = ($tab === 'settings');
?>
<div class="adm-top-shell">
    <header class="adm-topbar">
        <div class="adm-topbar-left">
            <button type="button" class="adm-mobile-toggle" id="admHorizNavToggle" aria-expanded="false" aria-controls="admHorizNav" aria-label="Toggle Navigation">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <line x1="3" y1="12" x2="21" y2="12"></line>
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <line x1="3" y1="18" x2="21" y2="18"></line>
                </svg>
            </button>

            <a href="<?= BASE_URL ?>/admin.php?tab=overview" class="adm-brand">
                <div class="adm-brand-icon">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <path d="m9 12 2 2 4-4"/>
                    </svg>
                </div>
                <div class="adm-brand-text">Creator<span>Trust</span></div>
            </a>
            <span class="adm-console-tag">Admin Portal</span>
        </div>

        <div class="adm-topbar-search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <input type="text" id="adminGlobalSearch" placeholder="Quick filter current view rows..." autocomplete="off">
        </div>

        <div class="adm-topbar-right">
            <div class="ct-nav-theme-switch" data-ct-theme-picker data-endpoint="<?= BASE_URL ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($csrfToken) ?>" role="group" aria-label="Color theme switcher">
                <button type="button" class="ct-nav-theme-btn <?= $admThemeCur === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $admThemeCur === 'light' ? 'true' : 'false' ?>" title="Light Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                </button>
                <button type="button" class="ct-nav-theme-btn <?= $admThemeCur === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $admThemeCur === 'dark' ? 'true' : 'false' ?>" title="Dark Mode">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                </button>
            </div>
            <?php $admHeaderNotifs = DemoDataService::getLatestHeaderNotifications((int)$user['id'], 6); ?>
            <div class="adm-notif-dropdown-wrap" id="admNotifDropdownWrap">
                <button type="button" class="adm-bell-btn" id="admNotifBellToggle" aria-expanded="false" aria-haspopup="true" title="Notifications">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                    <?php if ($unreadNotifCount > 0): ?>
                        <span class="adm-bell-count" id="admHeaderNotifBadge"><?= $unreadNotifCount ?></span>
                    <?php else: ?>
                        <span class="adm-bell-count" id="admHeaderNotifBadge" style="display:none;">0</span>
                    <?php endif; ?>
                </button>
                <div class="adm-notif-dropdown" id="admNotifDropdown" hidden data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-endpoint="<?= BASE_URL ?>/admin.php?tab=notifications" data-poll-url="<?= BASE_URL ?>/notifications_poll.php">
                    <div class="adm-notif-drop-head">
                        <span>Admin Alerts (<span id="admDropUnreadCount"><?= $unreadNotifCount ?></span>)</span>
                        <button type="button" class="adm-notif-drop-action" id="admDropMarkAllRead" <?= $unreadNotifCount === 0 ? 'disabled' : '' ?>>Mark All Read</button>
                    </div>
                    <div class="adm-notif-drop-list" id="admNotifDropList">
                        <?php if (empty($admHeaderNotifs)): ?>
                        <div class="adm-notif-drop-empty">No unread administrator alerts.</div>
                        <?php else: foreach ($admHeaderNotifs as $an):
                            $aUnread = empty($an['is_read']);
                            $aRawLink = trim((string)($an['link'] ?? ''));
                            $aLink = ($aRawLink !== '' && $aRawLink !== '#') ? (str_starts_with($aRawLink, 'http') ? $aRawLink : BASE_URL . '/' . ltrim($aRawLink, '/')) : (BASE_URL . '/admin.php?tab=notifications');
                        ?>
                        <div class="adm-notif-drop-item <?= $aUnread ? 'unread' : '' ?>" data-notif-item="<?= (int)$an['id'] ?>">
                            <a href="<?= htmlspecialchars($aLink) ?>" class="adm-notif-drop-link" data-notif-open="<?= (int)$an['id'] ?>">
                                <div class="adm-notif-drop-title"><?= htmlspecialchars((string)($an['title'] ?? 'Alert')) ?></div>
                                <div class="adm-notif-drop-msg"><?= htmlspecialchars((string)($an['message'] ?? '')) ?></div>
                                <div class="adm-notif-drop-time"><?= !empty($an['created_at']) ? date('M d, H:i', strtotime($an['created_at'])) : 'Recent' ?></div>
                            </a>
                            <div class="adm-notif-drop-btns">
                                <?php if ($aUnread): ?>
                                <button type="button" class="adm-notif-mini-btn" data-adm-drop-read="<?= (int)$an['id'] ?>" title="Mark Read">&check;</button>
                                <?php endif; ?>
                                <button type="button" class="adm-notif-mini-btn" data-adm-drop-dismiss="<?= (int)$an['id'] ?>" title="Dismiss">&times;</button>
                            </div>
                        </div>
                        <?php endforeach; endif; ?>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications" class="adm-notif-drop-foot">View All Notifications &rarr;</a>
                </div>
            </div>

            <div class="adm-profile-dropdown-wrap" id="admProfileDropdownWrap">
                <button type="button" class="adm-account-menu" id="admProfileMenuToggle" aria-expanded="false" aria-haspopup="true" title="Administrator Account Menu">
                    <img src="<?= htmlspecialchars(admAvatarUrl($user)) ?>" alt="Admin Avatar" class="adm-account-avatar">
                    <div class="adm-account-meta">
                        <span class="adm-account-name"><?= htmlspecialchars($user['name'] ?? 'Admin') ?></span>
                        <span class="adm-account-role">ADMIN</span>
                    </div>
                    <svg class="adm-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                </button>
                <div class="adm-profile-dropdown" id="admProfileDropdown" hidden>
                    <div class="adm-profile-drop-head">
                        <div style="font-weight:700;font-size:0.84rem;color:var(--adm-navy);"><?= htmlspecialchars($user['name'] ?? 'Administrator') ?></div>
                        <div style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($user['email'] ?? '') ?></div>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=settings" class="adm-profile-drop-item"><span>Profile &amp; Security</span><span>&rarr;</span></a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications" class="adm-profile-drop-item"><span>Notification Center</span><?php if ($unreadNotifCount > 0): ?><span class="adm-nav-drop-pill"><?= $unreadNotifCount ?></span><?php endif; ?></a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=audit" class="adm-profile-drop-item"><span>Audit Logs</span><span>&rarr;</span></a>
                    <a href="<?= BASE_URL ?>/auth/logout.php" class="adm-profile-drop-item danger"><span>Sign Out</span><span>&rarr;</span></a>
                </div>
            </div>
        </div>
    </header>

    <nav class="adm-subnav" id="admHorizNav" aria-label="Admin Primary Navigation">
        <div class="adm-subnav-inner">
            <ul class="adm-nav-list">
                <li class="adm-nav-item-wrap">
                    <a href="<?= BASE_URL ?>/admin.php?tab=overview" class="adm-nav-link <?= $admIsOverview ? 'active' : '' ?>">Overview</a>
                </li>

                <li class="adm-nav-item-wrap">
                    <a href="<?= BASE_URL ?>/admin.php?tab=users" class="adm-nav-link <?= $admIsUsers ? 'active' : '' ?>">
                        <span>Users</span>
                        <span class="adm-nav-mini-badge"><?= $directoryUsersCount ?></span>
                    </a>
                </li>

                <li class="adm-nav-item-wrap adm-has-dropdown" data-adm-nav-dropdown>
                    <button type="button" class="adm-nav-link adm-nav-trigger <?= $admIsCampaignsGrp ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Campaigns</span>
                        <svg class="adm-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="adm-nav-dropdown" hidden>
                        <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-nav-subitem <?= $tab === 'campaigns' ? 'active' : '' ?>">
                            <span>Campaign Governance</span>
                        </a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=offers" class="adm-nav-subitem <?= $tab === 'offers' ? 'active' : '' ?>">Applications &amp; Invitations</a>
                    </div>
                </li>

                <li class="adm-nav-item-wrap">
                    <a href="<?= BASE_URL ?>/admin.php?tab=collaborations" class="adm-nav-link <?= $admIsCollabs ? 'active' : '' ?>">Collaborations</a>
                </li>

                <li class="adm-nav-item-wrap adm-has-dropdown" data-adm-nav-dropdown>
                    <button type="button" class="adm-nav-link adm-nav-trigger <?= $admIsTransGrp ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Escrow &amp; Finance</span>
                        <?php if (($pendingRefundCount + $openDisputesCount) > 0): ?><span class="adm-nav-mini-badge"><?= $pendingRefundCount + $openDisputesCount ?></span><?php endif; ?>
                        <svg class="adm-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="adm-nav-dropdown" hidden>
                        <?php $finSubNav = strtolower((string)($_GET['fin_view'] ?? 'all')); ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-nav-subitem <?= $tab === 'escrow' && $finSubNav === 'all' ? 'active' : '' ?>">Escrow &amp; Finance Overview</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=escrow" class="adm-nav-subitem <?= $tab === 'escrow' && $finSubNav === 'escrow' ? 'active' : '' ?>">Escrow Held</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=payouts" class="adm-nav-subitem <?= $tab === 'escrow' && $finSubNav === 'payouts' ? 'active' : '' ?>">Creator Payouts</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=earnings" class="adm-nav-subitem <?= ($tab === 'escrow' && $finSubNav === 'earnings') || $tab === 'revenue' ? 'active' : '' ?>">Platform Earnings</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=refunds" class="adm-nav-subitem <?= $tab === 'refunds' ? 'active' : '' ?>">
                            <span>Refund Management</span>
                            <?php if ($pendingRefundCount > 0): ?><span class="adm-nav-drop-pill"><?= $pendingRefundCount ?></span><?php endif; ?>
                        </a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=disputes" class="adm-nav-subitem <?= $tab === 'disputes' ? 'active' : '' ?>">
                            <span>Dispute Management</span>
                            <?php if ($openDisputesCount > 0): ?><span class="adm-nav-drop-pill"><?= $openDisputesCount ?></span><?php endif; ?>
                        </a>
                    </div>
                </li>

                <li class="adm-nav-item-wrap">
                    <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-nav-link <?= $admIsVerif ? 'active' : '' ?>">
                        <span>Verification</span>
                        <?php if ($pendingVerifTotal > 0): ?><span class="adm-nav-mini-badge"><?= $pendingVerifTotal ?></span><?php endif; ?>
                    </a>
                </li>

                <li class="adm-nav-item-wrap adm-has-dropdown" data-adm-nav-dropdown>
                    <button type="button" class="adm-nav-link adm-nav-trigger <?= $admIsReportsGrp ? 'active' : '' ?>" aria-expanded="false" aria-haspopup="true">
                        <span>Reports</span>
                        <svg class="adm-nav-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="adm-nav-dropdown" hidden>
                        <a href="<?= BASE_URL ?>/admin.php?tab=reports" class="adm-nav-subitem <?= $tab === 'reports' ? 'active' : '' ?>">Reports &amp; Analytics</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=audit" class="adm-nav-subitem <?= $tab === 'audit' ? 'active' : '' ?>">Audit Trail</a>
                        <a href="<?= BASE_URL ?>/index.php" class="adm-nav-subitem">Public Site &rarr;</a>
                    </div>
                </li>

                <li class="adm-nav-item-wrap">
                    <a href="<?= BASE_URL ?>/admin.php?tab=settings" class="adm-nav-link <?= $admIsSettings ? 'active' : '' ?>">Settings</a>
                </li>
            </ul>
        </div>
    </nav>
</div>

<!-- ========================================================================= -->
<!-- MAIN WORKSPACE (#EDF3FB Light Blue-Grey Background) -->
<!-- ========================================================================= -->
<main class="adm-main">
    <input type="hidden" id="admPageCsrfToken" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
    <?php if ($message): ?>
    <div class="adm-flash <?= $messageType === 'success' ? 'success' : 'error' ?>">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
        <span><?= htmlspecialchars($message) ?></span>
    </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- A. DASHBOARD OVERVIEW -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'overview'):
        $ovKpis = DemoDataService::getAdminOverviewSummaryKpis();
        $verCountsArr = $chartsData['verification_overview']['counts'] ?? [0, 0, 0, 0];
        $verTotalItems = max(1, array_sum($verCountsArr));
        $verPassPct = (int)round(((int)$verCountsArr[0] / $verTotalItems) * 100);
        $ringDash = round(2 * 3.14159 * 28, 1);
        $ringOffset = round($ringDash * (1 - ($verPassPct / 100)), 1);
    ?>
        <!-- Welcome Banner -->
        <section class="adm-welcome-banner">
            <div>
                <div class="adm-welcome-kicker">Administrator Command Center &bull; Live MySQL Sync</div>
                <h1>Welcome to CreatorTrust</h1>
                <p>Govern brands, creators, campaign lifecycles, automated verification captures, and simulated escrow from one connected console.</p>
                <div class="adm-welcome-actions">
                    <a href="<?= BASE_URL ?>/admin.php?tab=collaborations" class="adm-btn adm-btn-gold">
                        Monitor Collaborations (<?= (int)$ovKpis['active_collaborations'] ?>) &rarr;
                    </a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-btn adm-btn-outline">
                        Review Verifications (<?= $pendingVerifTotal ?>)
                    </a>
                </div>
            </div>

            <div class="adm-welcome-visuals">
                <div class="adm-welcome-photo-wrap">
                    <img src="<?= BASE_URL ?>/assets/images/hero-collab.jpg" alt="Brand and Creator Collaboration" class="adm-welcome-photo">
                </div>
            </div>
        </section>

        <!-- 6 Minimal Database-Driven Summary Cards -->
        <section class="adm-kpi-grid" aria-label="Platform Key Metrics">
            <a href="<?= BASE_URL ?>/admin.php?tab=users" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Total Registered Users</span>
                    <div class="adm-kpi-icon">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                    </div>
                </div>
                <div class="adm-kpi-val"><?= (int)$ovKpis['total_users'] ?></div>
                <div class="adm-kpi-sub">All platform accounts &rarr;</div>
            </a>

            <a href="<?= BASE_URL ?>/admin.php?tab=brands" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Total Active Brands</span>
                    <div class="adm-kpi-icon gold">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                    </div>
                </div>
                <div class="adm-kpi-val"><?= (int)$ovKpis['active_brands'] ?></div>
                <div class="adm-kpi-sub"><?= (int)$ovKpis['total_brands'] ?> registered brands &rarr;</div>
            </a>

            <a href="<?= BASE_URL ?>/admin.php?tab=creators" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Total Registered Creators</span>
                    <div class="adm-kpi-icon">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>
                    </div>
                </div>
                <div class="adm-kpi-val"><?= (int)$ovKpis['total_creators'] ?></div>
                <div class="adm-kpi-sub"><?= (int)$ovKpis['active_creators'] ?> active creators &rarr;</div>
            </a>

            <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Published Campaigns</span>
                    <div class="adm-kpi-icon gold">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                    </div>
                </div>
                <div class="adm-kpi-val"><?= (int)$ovKpis['published_campaigns'] ?></div>
                <div class="adm-kpi-sub"><?= (int)$ovKpis['completed_collaborations'] ?> settled &rarr;</div>
            </a>

            <a href="<?= BASE_URL ?>/admin.php?tab=collaborations" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Active Collaborations</span>
                    <div class="adm-kpi-icon">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    </div>
                </div>
                <div class="adm-kpi-val"><?= (int)$ovKpis['active_collaborations'] ?></div>
                <div class="adm-kpi-sub">Live lifecycle pipeline &rarr;</div>
            </a>

            <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-kpi-card">
                <div class="adm-kpi-top">
                    <span class="adm-kpi-title">Escrow Funds Held (Sim)</span>
                    <div class="adm-kpi-icon gold"><span style="font-weight:800;font-size:0.95rem;">₹</span></div>
                </div>
                <div class="adm-kpi-val"><?= formatINR($centralFinGlobal['escrow_held']) ?></div>
                <div class="adm-kpi-sub">Payouts: <?= formatINR($centralFinGlobal['creator_payouts']) ?> &bull; Fees: <?= formatINR($centralFinGlobal['platform_earnings']) ?></div>
            </a>
        </section>

        <!-- A. Platform Growth & B. Campaign Activity -->
        <section class="adm-analytics-grid">
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>A. Platform Growth</h3>
                        <p>Registered Brands (<?= (int)($chartsData['registrations']['counts'][0] ?? 0) ?>) vs Creators (<?= (int)($chartsData['registrations']['counts'][1] ?? 0) ?>) by month</p>
                    </div>
                    <div style="display:flex;gap:6px;">
                        <a href="<?= BASE_URL ?>/admin.php?tab=brands" class="adm-btn adm-btn-outline adm-btn-xs">Brands</a>
                        <a href="<?= BASE_URL ?>/admin.php?tab=creators" class="adm-btn adm-btn-outline adm-btn-xs">Creators</a>
                    </div>
                </div>
                <div class="adm-chart-box"><canvas id="chartPlatformGrowth"></canvas></div>
                <?php if (empty($chartsData['platform_growth']['has_history'])): ?>
                <div class="adm-chart-empty-note">Showing current active cohort — multi-month growth curves appear automatically as historical monthly registrations accumulate.</div>
                <?php endif; ?>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>B. Campaign Activity</h3>
                        <p>Published, active collaborations &amp; completed campaigns</p>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=reports" class="adm-btn adm-btn-outline adm-btn-sm">Analytics &rarr;</a>
                </div>
                <form method="GET" action="" class="adm-filter-bar" style="margin-bottom: 12px;">
                    <input type="hidden" name="tab" value="overview">
                    <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" class="adm-input" aria-label="Dashboard From Date" style="padding: 5px 8px; font-size: 0.78rem;">
                    <span style="font-size: 0.78rem; color: var(--adm-muted);">to</span>
                    <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" class="adm-input" aria-label="Dashboard To Date" style="padding: 5px 8px; font-size: 0.78rem;">
                    <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                    <?php if ($dateFrom !== '' || $dateTo !== ''): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=overview" class="adm-btn adm-btn-outline adm-btn-sm">Clear</a>
                    <?php endif; ?>
                </form>
                <div class="adm-chart-box"><canvas id="chartMonthlyCampaigns"></canvas></div>
            </div>
        </section>

        <!-- C. Collaboration Distribution, D. Escrow Overview, E. Verification Overview -->
        <section class="adm-analytics-grid-3">
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>C. Collaboration Distribution</h3>
                        <p>Invitations, deposits, held &amp; settled deals</p>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=collaborations" class="adm-btn adm-btn-outline adm-btn-xs">Pipeline</a>
                </div>
                <div class="adm-chart-box" style="height:210px;"><canvas id="chartCollabDistribution"></canvas></div>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>D. Escrow &amp; Ledger Overview</h3>
                        <p>Simulated held, payouts, refunds, fees &amp; GST</p>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-btn adm-btn-outline adm-btn-xs">Ledger</a>
                </div>
                <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:8px;margin-bottom:10px;">
                    <div style="background:var(--adm-bg);padding:9px 11px;border-radius:8px;">
                        <div style="font-size:0.67rem;font-weight:700;color:var(--adm-muted);text-transform:uppercase;">Escrow Held</div>
                        <div style="font-size:0.96rem;font-weight:800;color:var(--adm-navy);"><?= formatINR($centralFinGlobal['escrow_held']) ?></div>
                    </div>
                    <div style="background:var(--adm-bg);padding:9px 11px;border-radius:8px;">
                        <div style="font-size:0.67rem;font-weight:700;color:var(--adm-muted);text-transform:uppercase;">Released Payouts</div>
                        <div style="font-size:0.96rem;font-weight:800;color:var(--adm-green);"><?= formatINR($centralFinGlobal['creator_payouts']) ?></div>
                    </div>
                    <div style="background:var(--adm-bg);padding:9px 11px;border-radius:8px;">
                        <div style="font-size:0.67rem;font-weight:700;color:var(--adm-muted);text-transform:uppercase;">Platform Fees</div>
                        <div style="font-size:0.96rem;font-weight:800;color:var(--adm-navy);"><?= formatINR($centralFinGlobal['platform_earnings']) ?></div>
                    </div>
                    <div style="background:var(--adm-bg);padding:9px 11px;border-radius:8px;">
                        <div style="font-size:0.67rem;font-weight:700;color:var(--adm-muted);text-transform:uppercase;">Refunded / GST</div>
                        <div style="font-size:0.86rem;font-weight:800;color:var(--adm-red);"><?= formatINR($centralFinGlobal['total_refunded']) ?> <span style="color:var(--adm-muted);font-weight:600;">/ <?= formatINR($centralFinGlobal['total_gst_payable']) ?></span></div>
                    </div>
                </div>
                <div class="adm-chart-box" style="height:125px;"><canvas id="chartOverviewEscrow"></canvas></div>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>E. Verification Overview</h3>
                        <p>Verified, pending, retained &amp; flagged</p>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-btn adm-btn-outline adm-btn-xs">Inspect</a>
                </div>
                <div style="display:flex;align-items:center;gap:14px;margin-bottom:10px;">
                    <svg width="70" height="70" viewBox="0 0 70 70" style="flex-shrink:0;">
                        <circle cx="35" cy="35" r="28" fill="none" stroke="var(--adm-border)" stroke-width="6"/>
                        <circle cx="35" cy="35" r="28" fill="none" stroke="#15803D" stroke-width="6" stroke-linecap="round" stroke-dasharray="<?= $ringDash ?>" stroke-dashoffset="<?= $ringOffset ?>" transform="rotate(-90 35 35)"/>
                        <text x="35" y="39" text-anchor="middle" fill="var(--adm-navy)" font-size="13" font-weight="800"><?= $verPassPct ?>%</text>
                    </svg>
                    <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:6px;flex:1;">
                        <div style="background:var(--adm-green-bg);padding:7px 9px;border-radius:7px;">
                            <div style="font-size:0.95rem;font-weight:800;color:var(--adm-green);"><?= (int)($verCountsArr[0] ?? 0) ?></div>
                            <div style="font-size:0.67rem;font-weight:700;color:var(--adm-green);">Verified</div>
                        </div>
                        <div style="background:var(--adm-gold-tint);padding:7px 9px;border-radius:7px;">
                            <div style="font-size:0.95rem;font-weight:800;color:var(--adm-amber);"><?= (int)($verCountsArr[1] ?? 0) ?></div>
                            <div style="font-size:0.67rem;font-weight:700;color:var(--adm-amber);">Pending</div>
                        </div>
                        <div style="background:var(--adm-light-blue);padding:7px 9px;border-radius:7px;">
                            <div style="font-size:0.95rem;font-weight:800;color:var(--adm-navy);"><?= (int)($verCountsArr[2] ?? 0) ?></div>
                            <div style="font-size:0.67rem;font-weight:700;color:var(--adm-navy);">Retained</div>
                        </div>
                        <div style="background:var(--adm-red-bg);padding:7px 9px;border-radius:7px;">
                            <div style="font-size:0.95rem;font-weight:800;color:var(--adm-red);"><?= (int)($verCountsArr[3] ?? 0) ?></div>
                            <div style="font-size:0.67rem;font-weight:700;color:var(--adm-red);">Removed/Err</div>
                        </div>
                    </div>
                </div>
                <div class="adm-chart-box" style="height:125px;"><canvas id="chartOverviewVerification"></canvas></div>
            </div>
        </section>

        <!-- D. Recent Activity & E. Pending Actions -->
        <section class="adm-two-col">
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>D. Recent Activity</h3>
                        <p>User Registry Summary &amp; latest audit events</p>
                    </div>
                    <a href="<?= BASE_URL ?>/admin.php?tab=audit" class="adm-btn adm-btn-outline adm-btn-sm">Audit Trail &rarr;</a>
                </div>
                <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; font-size: 0.78rem; color: var(--adm-muted);">
                    <span><strong style="color: var(--adm-navy);"><?= $brandUsersCount ?></strong> Brands</span>
                    <span>&bull;</span>
                    <span><strong style="color: var(--adm-navy);"><?= $creatorUsersCount ?></strong> Creators</span>
                    <span>&bull;</span>
                    <a href="<?= BASE_URL ?>/admin.php?tab=users" style="color: var(--adm-navy); font-weight: 700;">Manage Directory &rarr;</a>
                </div>
                <div style="display: flex; flex-direction: column; gap: 8px;">
                    <?php foreach (array_slice($recentActivity, 0, 5) as $act): ?>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 9px 12px; background: var(--adm-bg); border-radius: 8px; font-size: 0.82rem;">
                        <div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            <strong style="color: var(--adm-navy);"><?= htmlspecialchars($act['title']) ?></strong>
                            <span style="color: var(--adm-muted); font-size: 0.75rem; margin-left: 6px;"><?= htmlspecialchars($act['meta']) ?></span>
                        </div>
                        <span style="font-family: 'JetBrains Mono', monospace; font-size: 0.72rem; color: var(--adm-muted); white-space: nowrap;">
                            <?= htmlspecialchars($act['time']) ?>
                        </span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>E. Pending Actions</h3>
                        <p>Items requiring administrator attention</p>
                    </div>
                </div>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; background: var(--adm-bg); border-radius: 8px;">
                        <?php $awaitingPayCnt = count(array_filter($allCampaigns, fn($c) => ($c['status'] ?? '') === 'AWAITING_PAYMENT')); ?>
                        <div>
                            <div style="font-weight: 700; font-size: 0.86rem; color: var(--adm-navy);">Escrow Payment Queue</div>
                            <div style="font-size: 0.75rem; color: var(--adm-muted);"><?= $awaitingPayCnt ?> collaboration(s) awaiting brand payment</div>
                        </div>
                        <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-btn <?= $awaitingPayCnt > 0 ? 'adm-btn-gold' : 'adm-btn-outline' ?> adm-btn-sm">Monitor</a>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; background: var(--adm-bg); border-radius: 8px;">
                        <div>
                            <div style="font-weight: 700; font-size: 0.86rem; color: var(--adm-navy);">Content Verifications</div>
                            <div style="font-size: 0.75rem; color: var(--adm-muted);"><?= $pendingVerifTotal ?> deliverable(s) queued for audit</div>
                        </div>
                        <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-btn <?= $pendingVerifTotal > 0 ? 'adm-btn-gold' : 'adm-btn-outline' ?> adm-btn-sm">Verify</a>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; background: var(--adm-bg); border-radius: 8px;">
                        <div>
                            <div style="font-weight: 700; font-size: 0.86rem; color: var(--adm-navy);">Dispute Mediation</div>
                            <div style="font-size: 0.75rem; color: var(--adm-muted);"><?= $openDisputesCount ?> open case(s)</div>
                        </div>
                        <a href="<?= BASE_URL ?>/admin.php?tab=disputes" class="adm-btn <?= $openDisputesCount > 0 ? 'adm-btn-gold' : 'adm-btn-outline' ?> adm-btn-sm">Open Cases</a>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; background: var(--adm-bg); border-radius: 8px;">
                        <div>
                            <div style="font-weight: 700; font-size: 0.86rem; color: var(--adm-navy);">Refund Queue</div>
                            <div style="font-size: 0.75rem; color: var(--adm-muted);"><?= $pendingRefundCount ?> eligible campaign(s) for review</div>
                        </div>
                        <a href="<?= BASE_URL ?>/admin.php?tab=refunds" class="adm-btn <?= $pendingRefundCount > 0 ? 'adm-btn-gold' : 'adm-btn-outline' ?> adm-btn-sm">Inspect</a>
                    </div>
                </div>
            </div>
        </section>

        <!-- F. Brand Invitation & Escrow Activity Monitoring -->
        <?php
            $ovInvList = array_values(array_filter($allOffers, fn($o) => strtoupper((string)($o['offer_type'] ?? '')) === 'INVITATION'));
            $ovInvPend = count(array_filter($ovInvList, fn($o) => strtoupper((string)($o['status'] ?? '')) === 'PENDING'));
            $ovInvAcc = count(array_filter($ovInvList, fn($o) => strtoupper((string)($o['status'] ?? '')) === 'ACCEPTED'));
            $ovInvDec = count(array_filter($ovInvList, fn($o) => in_array(strtoupper((string)($o['status'] ?? '')), ['DECLINED', 'REJECTED'], true)));
            $ovMonitorEvents = DemoDataService::getAdminActivityMonitor(15);
        ?>
        <section class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>F. Invitation Activity &amp; Escrow Monitor</h3>
                    <p>Unified live event monitor across invitations, applications, checkout payment methods, TX references, and campaign activations</p>
                </div>
                <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                    <span class="adm-pill navy"><?= count($ovInvList) ?> Sent</span>
                    <span class="adm-pill amber"><?= $ovInvPend ?> Pending</span>
                    <span class="adm-pill green"><?= $ovInvAcc ?> Accepted</span>
                    <span class="adm-pill red"><?= $ovInvDec ?> Rejected / Declined</span>
                    <a href="<?= BASE_URL ?>/admin.php?tab=offers&amp;offer_type=INVITATION" class="adm-btn adm-btn-outline adm-btn-sm">All Invitations &rarr;</a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-btn adm-btn-outline adm-btn-sm">Escrow Monitor &rarr;</a>
                </div>
            </div>
            <?php if (empty($ovMonitorEvents)): ?>
                <div class="adm-empty" style="padding: 18px 12px;">
                    <p style="margin: 0;">No invitation or escrow payment events recorded yet.</p>
                </div>
            <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>Event Description</th>
                                <th>Brand &amp; Creator</th>
                                <th>Campaign</th>
                                <th>Amount</th>
                                <th>Payment Method</th>
                                <th>TX Reference</th>
                                <th>Timestamp</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ovMonitorEvents as $ev): ?>
                            <tr>
                                <td style="font-weight: 700; color: var(--adm-navy);"><?= htmlspecialchars($ev['event_description']) ?></td>
                                <td>
                                    <div style="font-weight: 600;"><?= htmlspecialchars($ev['brand_name']) ?></div>
                                    <div style="font-size: 0.74rem; color: var(--adm-muted);">&rarr; <?= htmlspecialchars($ev['creator_name']) ?><?= $ev['creator_handle'] !== '' ? ' (' . htmlspecialchars($ev['creator_handle']) . ')' : '' ?></div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= (int)$ev['campaign_id'] ?>" style="font-weight: 600; color: var(--adm-navy); text-decoration: underline;">
                                        <?= htmlspecialchars($ev['campaign_title']) ?>
                                    </a>
                                </td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($ev['amount']) ?></td>
                                <td style="font-size: 0.76rem; color: var(--adm-muted);"><?= htmlspecialchars($ev['payment_method']) ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.74rem;"><?= htmlspecialchars($ev['tx_reference']) ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.75rem; color: var(--adm-muted);">
                                    <?= !empty($ev['event_time']) ? date('M d, Y H:i', strtotime($ev['event_time'])) : '—' ?>
                                </td>
                                <td><span class="adm-pill <?= admStatusBadgeClass($ev['status']) ?>"><?= htmlspecialchars($ev['status']) ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- B. USERS & ROLES (Unified Directory: All Users / Creators / Brands) -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'users'):
        $usersPage = admPaginate($filteredUsers, 'page', 9);
        $activeDirCnt = count(array_filter($directoryUsers, fn($du) => strtoupper((string)($du['status'] ?? 'ACTIVE')) !== 'SUSPENDED'));
        $suspDirCnt = $directoryUsersCount - $activeDirCnt;
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div class="adm-doodle-badge" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
                <div>
                    <h2>Platform Users &amp; Account Access</h2>
                    <p>Manage registered brand sponsors and creator accounts from one unified directory</p>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <span class="adm-pill green" id="admUsersActiveBadge"><?= $activeDirCnt ?> Active</span>
                <span class="adm-pill red" id="admUsersSuspBadge" <?= $suspDirCnt === 0 ? 'hidden' : '' ?>><?= $suspDirCnt ?> Suspended</span>
            </div>
        </div>

        <div class="adm-card" id="admUsersContainer" data-initial-role="<?= htmlspecialchars($userRoleFilter === '' ? 'all' : $userRoleFilter) ?>" data-initial-view="<?= htmlspecialchars($userViewMode) ?>" data-initial-page="<?= (int)$usersPage['page'] ?>">
            <div class="adm-users-controls-row">
                <div class="adm-users-role-tabs" role="tablist" aria-label="Filter users by role">
                    <a href="<?= BASE_URL ?>/admin.php?tab=users&sub=all&view=<?= urlencode($userViewMode) ?>"
                       class="adm-role-tab <?= $userRoleFilter === '' ? 'active' : '' ?>"
                       data-role-tab="all"
                       role="tab"
                       aria-selected="<?= $userRoleFilter === '' ? 'true' : 'false' ?>">
                        <span>All Users</span>
                        <span class="adm-role-tab-count" id="admTabCountAll"><?= $directoryUsersCount ?></span>
                    </a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=users&sub=creators&view=<?= urlencode($userViewMode) ?>"
                       class="adm-role-tab <?= $userRoleFilter === 'creator' ? 'active' : '' ?>"
                       data-role-tab="creator"
                       role="tab"
                       aria-selected="<?= $userRoleFilter === 'creator' ? 'true' : 'false' ?>">
                        <span>Creators</span>
                        <span class="adm-role-tab-count" id="admTabCountCreator"><?= $creatorUsersCount ?></span>
                    </a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=users&sub=brands&view=<?= urlencode($userViewMode) ?>"
                       class="adm-role-tab <?= $userRoleFilter === 'brand' ? 'active' : '' ?>"
                       data-role-tab="brand"
                       role="tab"
                       aria-selected="<?= $userRoleFilter === 'brand' ? 'true' : 'false' ?>">
                        <span>Brands</span>
                        <span class="adm-role-tab-count" id="admTabCountBrand"><?= $brandUsersCount ?></span>
                    </a>
                </div>

                <div class="adm-view-toggle" role="group" aria-label="Switch users layout view">
                    <button type="button"
                            class="adm-view-toggle-btn <?= $userViewMode === 'card' ? 'active' : '' ?>"
                            data-users-view-btn="card"
                            aria-pressed="<?= $userViewMode === 'card' ? 'true' : 'false' ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
                        <span>Card View</span>
                    </button>
                    <button type="button"
                            class="adm-view-toggle-btn <?= $userViewMode === 'table' ? 'active' : '' ?>"
                            data-users-view-btn="table"
                            aria-pressed="<?= $userViewMode === 'table' ? 'true' : 'false' ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                        <span>Table View</span>
                    </button>
                </div>
            </div>

            <form method="GET" action="" class="adm-users-filter-bar" id="admUsersFilterForm">
                <input type="hidden" name="tab" value="users">
                <input type="hidden" name="sub" id="admUsersSubHidden" value="<?= htmlspecialchars($userSub) ?>">
                <input type="hidden" name="view" id="admUsersViewHidden" value="<?= htmlspecialchars($userViewMode) ?>">
                <input type="text"
                       name="user_search"
                       id="admUsersSearchInput"
                       value="<?= htmlspecialchars($userSearch) ?>"
                       placeholder="Search by user name, email, or @handle..."
                       class="adm-input adm-users-search-input">
                <select name="status_filter" id="admUsersStatusFilter" class="adm-select">
                    <option value="">All Account Statuses</option>
                    <option value="ACTIVE" <?= $userStatusFilter === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                    <option value="SUSPENDED" <?= $userStatusFilter === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
                </select>
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                <button type="button"
                        id="admUsersResetBtn"
                        class="adm-btn adm-btn-outline adm-btn-sm"
                        <?= ($userSearch === '' && $userStatusFilter === '' && $userRoleFilter === '') ? 'hidden' : '' ?>>Reset</button>
            </form>

            <!-- CARD VIEW -->
            <div id="admUsersCardView" class="adm-users-card-grid" <?= ($userViewMode !== 'card' || empty($usersPage['items'])) ? 'hidden' : '' ?>>
                <?php foreach ($usersPage['items'] as $u):
                    $uId = (int)$u['id'];
                    $uName = (string)($u['name'] ?? '');
                    $uEmail = (string)($u['email'] ?? '');
                    $uRole = strtolower((string)($u['role'] ?? 'creator'));
                    $uStatus = strtoupper((string)($u['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
                    $dispLabel = ($uStatus === 'SUSPENDED') ? 'Suspended' : 'Active';
                    $dispBadge = ($uStatus === 'SUSPENDED') ? 'red' : 'green';
                    $roleBadgeCls = ($uRole === 'brand') ? 'role-brand' : 'role-creator';
                    $uPlat = ucfirst((string)($u['platform'] ?: 'Multi'));
                    $uHandle = trim((string)($u['handle'] ?? ''));
                    $uSocial = $uHandle !== '' ? ($uPlat . ' • ' . $uHandle) : $uPlat;
                    $uJoined = !empty($u['created_at']) ? date('M d, Y', strtotime((string)$u['created_at'])) : 'Seed';
                    $uInitials = $admInitialsFn($uName);
                    $uAvatarRaw = trim((string)($u['avatar_url'] ?? ''));
                ?>
                <article class="adm-usr-card" id="adm-user-card-<?= $uId ?>" data-user-card-id="<?= $uId ?>">
                    <div class="adm-usr-card-head">
                        <div class="adm-usr-card-identity">
                            <div class="adm-usr-avatar-wrap">
                                <span class="adm-usr-initials"><?= htmlspecialchars($uInitials) ?></span>
                                <?php if ($uAvatarRaw !== ''): ?>
                                    <img src="<?= htmlspecialchars($uAvatarRaw) ?>"
                                         alt="<?= htmlspecialchars($uName) ?>"
                                         class="adm-usr-avatar-img"
                                         onerror="this.style.display='none';">
                                <?php endif; ?>
                            </div>
                            <div class="adm-usr-text-col">
                                <div class="adm-usr-name" title="<?= htmlspecialchars($uName) ?>"><?= htmlspecialchars($uName) ?></div>
                                <div class="adm-usr-email" title="<?= htmlspecialchars($uEmail) ?>"><?= htmlspecialchars($uEmail) ?></div>
                            </div>
                        </div>
                        <span class="adm-pill <?= $roleBadgeCls ?>"><?= ucfirst(htmlspecialchars($uRole)) ?></span>
                    </div>

                    <div class="adm-usr-card-meta">
                        <div class="adm-usr-meta-row">
                            <span class="adm-usr-meta-lbl">Social Media</span>
                            <span class="adm-usr-meta-val mono" title="<?= htmlspecialchars($uSocial) ?>"><?= htmlspecialchars($uSocial) ?></span>
                        </div>
                        <div class="adm-usr-meta-row">
                            <span class="adm-usr-meta-lbl">Joined Date</span>
                            <span class="adm-usr-meta-val mono"><?= htmlspecialchars($uJoined) ?></span>
                        </div>
                        <div class="adm-usr-meta-row">
                            <span class="adm-usr-meta-lbl">Status</span>
                            <span data-user-status-wrap="<?= $uId ?>">
                                <span class="adm-pill <?= $dispBadge ?>" data-user-status-pill="<?= $uId ?>"><?= $dispLabel ?></span>
                            </span>
                        </div>
                    </div>

                    <div class="adm-usr-card-actions" data-user-actions="<?= $uId ?>">
                        <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenUserProfile(<?= $uId ?>)">Profile</button>
                        <?php if ($uId === (int)$user['id']): ?>
                            <span style="font-size: 0.74rem; color: var(--adm-muted); text-align:center; flex:1;">Current Session</span>
                        <?php elseif ($uRole === 'admin'): ?>
                            <span style="font-size: 0.74rem; color: var(--adm-muted); text-align:center; flex:1;">Protected Admin</span>
                        <?php elseif ($uStatus === 'SUSPENDED'): ?>
                            <button type="button" class="adm-btn adm-btn-success adm-btn-sm" onclick="admOpenUserActionModal(<?= $uId ?>, <?= htmlspecialchars(json_encode($uName), ENT_QUOTES) ?>, 'ACTIVE', 'SUSPENDED', 'reactivate')">Activate</button>
                        <?php else: ?>
                            <button type="button" class="adm-btn adm-btn-danger adm-btn-sm" onclick="admOpenUserActionModal(<?= $uId ?>, <?= htmlspecialchars(json_encode($uName), ENT_QUOTES) ?>, 'SUSPENDED', 'ACTIVE', 'suspend')">Suspend</button>
                        <?php endif; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>

            <!-- TABLE VIEW -->
            <div id="admUsersTableView" class="adm-table-wrap" <?= ($userViewMode !== 'table' || empty($usersPage['items'])) ? 'hidden' : '' ?>>
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>User / Profile</th>
                            <th>Role</th>
                            <th>Social Media</th>
                            <th>Joined Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="admUsersTableBody">
                        <?php foreach ($usersPage['items'] as $u):
                            $uId = (int)$u['id'];
                            $uName = (string)($u['name'] ?? '');
                            $uEmail = (string)($u['email'] ?? '');
                            $uStatus = strtoupper((string)($u['status'] ?? 'ACTIVE')) === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
                            $uRole = strtolower($u['role'] ?? 'creator');
                            $dispLabel = ($uStatus === 'SUSPENDED') ? 'Suspended' : 'Active';
                            $dispBadge = ($uStatus === 'SUSPENDED') ? 'red' : 'green';
                            $roleBadgeCls = $uRole === 'admin' ? 'gold' : ($uRole === 'brand' ? 'role-brand' : 'role-creator');
                            $uInitials = $admInitialsFn($uName);
                        ?>
                        <tr id="adm-user-row-<?= $uId ?>">
                            <td>
                                <div class="adm-user-cell">
                                    <div class="adm-usr-avatar-wrap sm">
                                        <span class="adm-usr-initials sm"><?= htmlspecialchars($uInitials) ?></span>
                                        <?php $uAvatarTbl = trim((string)($u['avatar_url'] ?? '')); if ($uAvatarTbl !== ''): ?>
                                            <img src="<?= htmlspecialchars($uAvatarTbl) ?>" alt="<?= htmlspecialchars($uName) ?>" class="adm-usr-avatar-img" onerror="this.style.display='none';">
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <div class="adm-usr-name"><?= htmlspecialchars($uName) ?></div>
                                        <div class="adm-usr-email"><?= htmlspecialchars($uEmail) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td><span class="adm-pill <?= $roleBadgeCls ?>"><?= ucfirst(htmlspecialchars($uRole)) ?></span></td>
                            <td>
                                <div style="font-weight: 600;"><?= ucfirst(htmlspecialchars($u['platform'] ?? 'Multi')) ?></div>
                                <div style="font-size: 0.76rem; color: var(--adm-muted); font-family: 'JetBrains Mono', monospace;"><?= htmlspecialchars($u['handle'] ?: '—') ?></div>
                            </td>
                            <td style="font-size: 0.78rem; color: var(--adm-muted); font-family: 'JetBrains Mono', monospace;">
                                <?= !empty($u['created_at']) ? date('M d, Y', strtotime($u['created_at'])) : 'Seed' ?>
                            </td>
                            <td>
                                <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-status-wrap="<?= $uId ?>">
                                    <span class="adm-pill <?= $dispBadge ?>" data-user-status-pill="<?= $uId ?>"><?= $dispLabel ?></span>
                                </div>
                            </td>
                            <td>
                                <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;" data-user-actions="<?= $uId ?>">
                                    <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenUserProfile(<?= $uId ?>)">Profile</button>
                                    <?php if ($uId === (int)$user['id']): ?>
                                        <span style="font-size: 0.74rem; color: var(--adm-muted);">Current Session</span>
                                    <?php elseif ($uRole === 'admin'): ?>
                                        <span style="font-size: 0.74rem; color: var(--adm-muted);">Protected Admin</span>
                                    <?php elseif ($uStatus === 'SUSPENDED'): ?>
                                        <button type="button" class="adm-btn adm-btn-success adm-btn-sm" onclick="admOpenUserActionModal(<?= $uId ?>, <?= htmlspecialchars(json_encode($uName), ENT_QUOTES) ?>, 'ACTIVE', 'SUSPENDED', 'reactivate')">Activate</button>
                                    <?php else: ?>
                                        <button type="button" class="adm-btn adm-btn-danger adm-btn-sm" onclick="admOpenUserActionModal(<?= $uId ?>, <?= htmlspecialchars(json_encode($uName), ENT_QUOTES) ?>, 'SUSPENDED', 'ACTIVE', 'suspend')">Suspend</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- EMPTY STATE -->
            <div class="adm-empty" id="admUsersEmptyState" <?= !empty($usersPage['items']) ? 'hidden' : '' ?>>
                <h3>No Matching Users Found</h3>
                <p>Adjust your search keyword, role tab, or account status filter to view accounts.</p>
            </div>

            <!-- PAGINATION -->
            <div class="adm-pagination" id="admUsersPagination" <?= $usersPage['totalPages'] <= 1 ? 'hidden' : '' ?>>
                <span id="admUsersPageSummary">Showing page <?= $usersPage['page'] ?> of <?= $usersPage['totalPages'] ?> (<?= $usersPage['total'] ?> accounts)</span>
                <div class="adm-page-btns" id="admUsersPageBtns">
                    <?php for ($p = 1; $p <= $usersPage['totalPages']; $p++): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=users&sub=<?= urlencode($userSub) ?>&role_filter=<?= urlencode($userRoleFilter) ?>&status_filter=<?= urlencode($userStatusFilter) ?>&user_search=<?= urlencode($userSearch) ?>&view=<?= urlencode($userViewMode) ?>&page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $usersPage['page'] ? 'active' : '' ?>" data-users-page="<?= $p ?>"><?= $p ?></a>
                    <?php endfor; ?>
                </div>
            </div>

            <script type="application/json" id="admUsersDatasetJson"><?= json_encode($admUsersPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- B2. DEDICATED BRAND MANAGEMENT & CREATOR MANAGEMENT SECTIONS -->
    <!-- ===================================================================== -->
    <?php if (in_array($tab, ['brands', 'creators'], true)):
        require __DIR__ . '/includes/admin_brands_creators_view.php';
    endif; ?>

    <!-- ===================================================================== -->
    <!-- C. CAMPAIGN GOVERNANCE & FINANCIAL MANAGEMENT -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'campaigns'):
        $viewCampId = (int)($_GET['view_campaign_id'] ?? 0);
        $viewBrandId = (int)($_GET['view_brand_id'] ?? 0);
        $fromBrandId = (int)($_GET['from_brand'] ?? 0);
        $fromCampId = (int)($_GET['from_campaign'] ?? 0);
        $globalTaxCfg = PaymentGatewayService::getPlatformTaxSettings();
        $campDetailData = ($viewCampId > 0) ? DemoDataService::getAdminCampaignDetailPageData($viewCampId) : null;
        $brandProfileData = ($viewBrandId > 0 && !$campDetailData) ? DemoDataService::getAdminBrandProfileData($viewBrandId) : null;
    ?>
        <?php if ($campDetailData):
            $ov = $campDetailData['overview'];
            $req = $campDetailData['requirements'];
            $fin = $campDetailData['financial'];
            $accCols = $campDetailData['accepted_collaborations'] ?? [];
            $pendApps = $campDetailData['pending_applications'] ?? [];
            $apStats = $campDetailData['application_stats'] ?? [];
            $timeline = $campDetailData['timeline'] ?? [];
            $cReports = $campDetailData['reports'] ?? [];
            $cSt = (string)($ov['status'] ?? 'APPROVED');
            $cCid = (int)$ov['id'];
            $cBrandId = (int)($ov['brand_id'] ?? 0);
            $brandUrl = BASE_URL . '/admin.php?tab=campaigns&view_brand_id=' . $cBrandId . '&from_campaign=' . $cCid;
        ?>
            <div class="adm-back-bar">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-btn adm-btn-outline adm-btn-sm">&larr; Back to Campaign Monitoring</a>
                    <?php if ($fromBrandId > 0): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=campaigns&view_brand_id=<?= $fromBrandId ?>" class="adm-btn adm-btn-outline adm-btn-sm">&larr; Back to Brand Profile</a>
                    <?php endif; ?>
                </div>
                <span class="adm-pill navy">Campaign ID #<?= $cCid ?></span>
            </div>

            <div class="adm-hero-card">
                <div class="adm-hero-id">
                    <?php if (!empty($ov['brand_avatar'])): ?>
                        <img src="<?= htmlspecialchars(admAvatarUrl(['avatar_url' => $ov['brand_avatar'], 'name' => $ov['brand_name']])) ?>" alt="<?= htmlspecialchars($ov['brand_name']) ?>" class="adm-hero-logo">
                    <?php else: ?>
                        <div class="adm-hero-logo-ini"><?= strtoupper(substr((string)($ov['brand_name'] ?? 'B'), 0, 1)) ?></div>
                    <?php endif; ?>
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                            <span class="adm-pill <?= admStatusBadgeClass($cSt) ?>"><?= htmlspecialchars((string)$ov['status_label']) ?></span>
                            <span class="adm-pill slate"><?= htmlspecialchars((string)$ov['platform']) ?></span>
                            <span class="adm-pill navy"><?= htmlspecialchars((string)$ov['category']) ?></span>
                            <?php if (count($cReports) > 0): ?>
                                <span class="adm-pill amber"><?= count($cReports) ?> Admin Report(s)</span>
                            <?php endif; ?>
                        </div>
                        <h2 style="margin:0 0 4px;font-size:1.3rem;font-weight:800;"><?= htmlspecialchars((string)$ov['title']) ?></h2>
                        <div class="adm-camp-byline">
                            Sponsored by
                            <?php if ($cBrandId > 0): ?>
                                <a href="<?= $brandUrl ?>" class="adm-camp-brand-link"><?= htmlspecialchars((string)$ov['brand_name']) ?></a>
                            <?php else: ?>
                                <strong><?= htmlspecialchars((string)$ov['brand_name']) ?></strong>
                            <?php endif; ?>
                            <?php if (!empty($ov['brand_handle'])): ?> &middot; <?= htmlspecialchars((string)$ov['brand_handle']) ?><?php endif; ?>
                            <?php if (!empty($ov['brand_industry'])): ?> &middot; <?= htmlspecialchars((string)$ov['brand_industry']) ?><?php endif; ?>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <button type="button" class="adm-btn adm-btn-amber adm-btn-sm" onclick="admOpenReportModal('campaign', <?= $cCid ?>, <?= htmlspecialchars(json_encode((string)$ov['title']), ENT_QUOTES) ?>)">&#9873; Report Campaign</button>
                </div>
            </div>

            <div class="adm-page-grid">
                <!-- A. Campaign Overview -->
                <div class="adm-sec-card" style="margin-bottom:0;">
                    <div class="adm-sec-card-head">
                        <h3>A. Campaign Overview</h3>
                        <span class="adm-sec-sub">Core metadata &amp; sponsor details</span>
                    </div>
                    <div class="adm-kv-grid cols-2">
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Campaign ID</div>
                            <div class="adm-kv-val">#<?= $cCid ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Brand Sponsor</div>
                            <div class="adm-kv-val">
                                <?php if ($cBrandId > 0): ?>
                                    <a href="<?= $brandUrl ?>" class="adm-camp-brand-link"><?= htmlspecialchars((string)$ov['brand_name']) ?></a>
                                <?php else: ?>
                                    <?= htmlspecialchars((string)$ov['brand_name']) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Platform &amp; Category</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$ov['platform']) ?> &middot; <?= htmlspecialchars((string)$ov['category']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Target Audience</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$ov['target_audience']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Created Date</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$ov['created_at']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Submission Deadline</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$ov['deadline']) ?></div>
                        </div>
                        <div class="adm-kv-box" style="grid-column:1 / -1;">
                            <div class="adm-kv-lbl">Campaign Duration &amp; Status</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$ov['duration']) ?> &middot; <?= htmlspecialchars((string)$ov['status_label']) ?></div>
                        </div>
                    </div>
                    <div class="adm-desc-box">
                        <div class="adm-kv-lbl" style="margin-bottom:4px;">Description</div>
                        <?= nl2br(htmlspecialchars((string)$ov['description'])) ?>
                    </div>
                    <div class="adm-desc-box">
                        <div class="adm-kv-lbl" style="margin-bottom:4px;">Campaign Objectives</div>
                        <?= nl2br(htmlspecialchars((string)$ov['objectives'])) ?>
                    </div>
                </div>

                <!-- B. Campaign Requirements -->
                <div class="adm-sec-card" style="margin-bottom:0;">
                    <div class="adm-sec-card-head">
                        <h3>B. Campaign Requirements</h3>
                        <span class="adm-sec-sub">Deliverables, format &amp; retention criteria</span>
                    </div>
                    <div class="adm-kv-grid cols-2">
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Required Deliverables</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$req['deliverables_required']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Content Format</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$req['content_format']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Creator Slots</div>
                            <div class="adm-kv-val"><?= (int)$req['creator_slots'] ?> creator slot(s)</div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Social Media Platform</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$req['platform']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Post-Retention Requirement</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$req['retention_requirement']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Creator Eligibility</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$req['min_followers']) ?> &middot; <?= htmlspecialchars((string)$req['engagement_requirement']) ?></div>
                        </div>
                    </div>
                    <div class="adm-desc-box">
                        <div class="adm-kv-lbl" style="margin-bottom:4px;">Additional Instructions</div>
                        <?= nl2br(htmlspecialchars((string)$req['additional_instructions'])) ?>
                    </div>
                    <div class="adm-kv-box" style="margin-top:12px;">
                        <div class="adm-kv-lbl">Preferred Settlement Mode</div>
                        <div class="adm-kv-val"><?= htmlspecialchars((string)$req['preferred_payment_method']) ?></div>
                    </div>
                </div>
            </div>

            <!-- C. Financial Overview -->
            <div class="adm-sec-card">
                <div class="adm-sec-card-head">
                    <h3>C. Financial Overview (Simulated Escrow Ledger)</h3>
                    <span class="adm-pill <?= admStatusBadgeClass((string)($fin['payment_status'] ?? 'PENDING')) ?>"><?= htmlspecialchars((string)($fin['payment_status'] ?? 'Awaiting Funding')) ?></span>
                </div>
                <div class="adm-kv-grid cols-4">
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Campaign Budget</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['total_budget_formatted']) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Platform Fee (<?= number_format((float)$fin['platform_fee_pct'], 1) ?>%)</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['platform_fee_formatted']) ?></div>
                        <div class="adm-camp-subval"><?= !empty($fin['fee_is_estimated']) ? 'Configured Projection' : 'Recorded Fee' ?><?= ($fin['gst_amount'] ?? 0) > 0 ? ' + GST ' . htmlspecialchars((string)$fin['gst_formatted']) : '' ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Creator Payout Allocation</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['creator_payout_formatted']) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Escrow Funded Amount</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['brand_funded_formatted']) ?></div>
                        <div class="adm-camp-subval"><?= htmlspecialchars((string)($fin['latest_reference'] ?: 'No deposit reference')) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Escrow Held</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['escrow_held_formatted']) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Released Amount</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['escrow_released_formatted']) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Refund Amount</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['refunds_formatted']) ?></div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Remaining Balance</div>
                        <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$fin['remaining_balance_formatted']) ?></div>
                    </div>
                </div>
                <?php if (!empty($fin['milestones'])): ?>
                    <div style="margin-top:12px;display:flex;flex-wrap:wrap;gap:6px;">
                        <?php foreach ($fin['milestones'] as $ms): ?>
                            <span class="adm-pill <?= admStatusBadgeClass((string)($ms['status'] ?? 'PENDING')) ?>">
                                Stage <?= (int)($ms['milestone_order'] ?? 1) ?>: <?= htmlspecialchars((string)($ms['title'] ?? 'Milestone')) ?> (<?= number_format((float)($ms['percentage'] ?? 0), 0) ?>% &middot; <?= formatINR((float)($ms['amount'] ?? 0)) ?>) &mdash; <?= htmlspecialchars((string)($ms['status'] ?? 'PENDING')) ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- D. Creator Work & Collaborations -->
            <div class="adm-sec-card">
                <div class="adm-sec-card-head">
                    <h3>D. Creator Work &amp; Collaborations (<?= (int)($apStats['total_accepted_collaborators'] ?? count($accCols)) ?> Accepted &middot; <?= (int)($apStats['total_applications'] ?? 0) ?> Applications &middot; <?= (int)($apStats['invitations_sent'] ?? 0) ?> Invitations)</h3>
                    <span class="adm-sec-sub">Live collaboration assignments, deliverables, verification checks &amp; payout tracking</span>
                </div>

                <div class="adm-kv-grid cols-4" style="margin-bottom:16px;">
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Total Applications</div>
                        <div class="adm-kv-val"><?= (int)($apStats['total_applications'] ?? 0) ?> (<?= (int)($apStats['accepted_applications'] ?? 0) ?> Accepted)</div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Pending / Rejected Apps</div>
                        <div class="adm-kv-val"><?= (int)($apStats['pending_applications'] ?? 0) ?> Pending &middot; <?= (int)($apStats['rejected_applications'] ?? 0) ?> Rejected</div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Direct Invitations</div>
                        <div class="adm-kv-val"><?= (int)($apStats['invitations_sent'] ?? 0) ?> Sent (<?= (int)($apStats['accepted_invitations'] ?? 0) ?> Accepted)</div>
                    </div>
                    <div class="adm-kv-box">
                        <div class="adm-kv-lbl">Collaborations</div>
                        <div class="adm-kv-val"><?= (int)($apStats['active_collaborations'] ?? 0) ?> Active &middot; <?= (int)($apStats['completed_collaborations'] ?? 0) ?> Completed</div>
                    </div>
                </div>

                <h4 style="margin:0 0 10px;font-size:0.82rem;text-transform:uppercase;letter-spacing:0.05em;color:var(--adm-muted);">Accepted Collaborations (<?= count($accCols) ?>)</h4>
                <?php if (empty($accCols)): ?>
                    <div class="adm-desc-box" style="margin-top:0;margin-bottom:14px;">No creator has been accepted onto this campaign yet.</div>
                <?php else: ?>
                    <div class="adm-creator-grid" style="margin-bottom:18px;">
                        <?php foreach ($accCols as $col): ?>
                        <div class="adm-creator-card">
                            <div class="adm-collab-item-head">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <?php if (!empty($col['creator_avatar'])): ?>
                                        <img src="<?= htmlspecialchars(admAvatarUrl(['avatar_url' => $col['creator_avatar'], 'name' => $col['creator_name']])) ?>" alt="<?= htmlspecialchars($col['creator_name']) ?>" class="adm-avatar">
                                    <?php else: ?>
                                        <div class="adm-avatar-ini"><?= strtoupper(substr((string)$col['creator_name'], 0, 1)) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div style="font-weight:800;font-size:0.9rem;"><?= htmlspecialchars((string)$col['creator_name']) ?></div>
                                        <div class="adm-camp-byline">
                                            <?= htmlspecialchars((string)$col['creator_email']) ?> &middot; <?= htmlspecialchars((string)$col['creator_handle']) ?> (<?= htmlspecialchars((string)$col['creator_platform']) ?>)
                                        </div>
                                    </div>
                                </div>
                                <div style="display:flex;gap:5px;flex-wrap:wrap;">
                                    <span class="adm-pill <?= admStatusBadgeClass((string)$col['application_status']) ?>"><?= htmlspecialchars((string)$col['application_status']) ?></span>
                                    <span class="adm-pill <?= admStatusBadgeClass((string)$col['payment_status']) ?>"><?= htmlspecialchars((string)$col['payment_status']) ?></span>
                                </div>
                            </div>
                            <div class="adm-kv-grid cols-2">
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Acceptance Date</div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$col['accepted_at']) ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Agreed Payout</div>
                                    <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$col['agreed_payout']) ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Assigned Deliverables</div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$col['assigned_deliverables']) ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Submission Status</div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$col['submission_status']) ?><?= $col['submitted_at'] !== '—' ? ' · ' . htmlspecialchars((string)$col['submitted_at']) : '' ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Verification Status</div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$col['verification_status']) ?> &middot; Retention <?= htmlspecialchars((string)($col['retention_progress'] ?? ((int)$col['checks_done'] . '/' . (int)$col['checks_required']))) ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Completion Status</div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$col['completion_status']) ?></div>
                                </div>
                            </div>
                            <?php if (!empty($col['content_url'])): ?>
                                <div style="margin-top:10px;font-size:0.8rem;">
                                    <strong>Submitted URL:</strong>
                                    <a href="<?= htmlspecialchars((string)$col['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="adm-camp-brand-link"><?= htmlspecialchars((string)$col['content_url']) ?></a>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($col['retention_checkpoints'])): ?>
                                <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:5px;">
                                    <?php foreach ($col['retention_checkpoints'] as $chk): ?>
                                        <span class="adm-pill <?= admStatusBadgeClass((string)$chk['status']) ?>">
                                            Check #<?= (int)$chk['check_number'] ?>: <?= htmlspecialchars((string)$chk['status']) ?><?= !empty($chk['http_status_code']) ? ' (HTTP ' . (int)$chk['http_status_code'] . ')' : '' ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h4 style="margin:0 0 10px;font-size:0.82rem;text-transform:uppercase;letter-spacing:0.05em;color:var(--adm-muted);">Pending &amp; Other Applications / Invitations (<?= count($pendApps) ?>)</h4>
                <?php if (empty($pendApps)): ?>
                    <div class="adm-desc-box" style="margin-top:0;">No pending or declined applications for this campaign.</div>
                <?php else: ?>
                    <div class="adm-creator-grid">
                        <?php foreach ($pendApps as $app): ?>
                        <div class="adm-creator-card">
                            <div class="adm-collab-item-head">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <?php if (!empty($app['creator_avatar'])): ?>
                                        <img src="<?= htmlspecialchars(admAvatarUrl(['avatar_url' => $app['creator_avatar'], 'name' => $app['creator_name']])) ?>" alt="<?= htmlspecialchars($app['creator_name']) ?>" class="adm-avatar">
                                    <?php else: ?>
                                        <div class="adm-avatar-ini"><?= strtoupper(substr((string)$app['creator_name'], 0, 1)) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div style="font-weight:800;font-size:0.88rem;"><?= htmlspecialchars((string)$app['creator_name']) ?></div>
                                        <div class="adm-camp-byline">
                                            <?= htmlspecialchars((string)$app['creator_email']) ?> &middot; <?= htmlspecialchars((string)$app['creator_handle']) ?> (<?= htmlspecialchars((string)$app['creator_platform']) ?>)
                                        </div>
                                    </div>
                                </div>
                                <span class="adm-pill <?= admStatusBadgeClass((string)$app['application_status']) ?>"><?= htmlspecialchars((string)$app['offer_type']) ?> &middot; <?= htmlspecialchars((string)$app['application_status']) ?></span>
                            </div>
                            <div class="adm-kv-grid cols-2">
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl"><?= ($app['offer_type'] ?? 'APPLICATION') === 'INVITATION' ? 'Invitation Date &amp; Status' : 'Application Date &amp; Status' ?></div>
                                    <div class="adm-kv-val"><?= htmlspecialchars((string)$app['applied_at']) ?> &middot; <?= htmlspecialchars((string)$app['application_status']) ?></div>
                                </div>
                                <div class="adm-kv-box">
                                    <div class="adm-kv-lbl">Proposed Amount</div>
                                    <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$app['agreed_payout']) ?></div>
                                </div>
                            </div>
                            <?php if (!empty($app['pitch_message'])): ?>
                                <div class="adm-desc-box"><?= htmlspecialchars((string)$app['pitch_message']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- E. Campaign Activity Timeline -->
            <div class="adm-sec-card">
                <div class="adm-sec-card-head">
                    <h3>E. Campaign Activity Timeline</h3>
                    <span class="adm-sec-sub"><?= count($timeline) ?> recorded lifecycle event(s) from MySQL</span>
                </div>
                <?php if (empty($timeline)): ?>
                    <div class="adm-desc-box" style="margin-top:0;">No activity events recorded yet.</div>
                <?php else: ?>
                    <div class="adm-timeline-list" style="max-height:360px;">
                        <?php foreach ($timeline as $ev): ?>
                        <div class="adm-timeline-row">
                            <div>
                                <strong><?= htmlspecialchars((string)$ev['event']) ?></strong>
                                <?php if (!empty($ev['detail'])): ?>
                                    <div class="adm-camp-byline"><?= htmlspecialchars((string)$ev['detail']) ?></div>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
                                <span class="adm-pill <?= admStatusBadgeClass((string)($ev['badge'] ?? 'navy')) ?>"><?= htmlspecialchars((string)$ev['timestamp']) ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Report & Governance Footer -->
            <div class="adm-report-footer-card">
                <div>
                    <strong style="font-size:0.94rem;">Campaign Governance &amp; Reporting</strong>
                    <div class="adm-camp-byline">Submitting a report logs an Admin Review entry in Reports &amp; Analytics without automatically suspending or deleting the campaign.</div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <button type="button" class="adm-btn adm-btn-amber adm-btn-sm" onclick="admOpenReportModal('campaign', <?= $cCid ?>, <?= htmlspecialchars(json_encode((string)$ov['title']), ENT_QUOTES) ?>)">&#9873; Report Campaign</button>
                    <?php if (!in_array($cSt, ['SETTLED', 'CANCELLED', 'REJECTED'], true)): ?>
                        <?php if (in_array($cSt, ['REVIEW_REQUIRED', 'PENDING_APPROVAL', 'CHANGES_REQUESTED'], true)): ?>
                            <button type="button" class="adm-btn adm-btn-green adm-btn-sm" onclick="admOpenReactivateCampaignModal(<?= $cCid ?>, <?= htmlspecialchars(json_encode((string)$ov['title']), ENT_QUOTES) ?>)">Reactivate Campaign</button>
                        <?php else: ?>
                            <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenFlagCampaignModal(<?= $cCid ?>, <?= htmlspecialchars(json_encode((string)$ov['title']), ENT_QUOTES) ?>)">Flag / Suspend</button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($brandProfileData):
            $bi = $brandProfileData['brand_info'];
            $bs = $brandProfileData['stats'];
            $bh = $brandProfileData['campaign_history'] ?? [];
            $bc = $brandProfileData['collaboration_summary'];
            $bf = $brandProfileData['financial_summary'];
            $bReports = $brandProfileData['reports'] ?? [];
            $bId = (int)$bi['id'];
        ?>
            <div class="adm-back-bar">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-btn adm-btn-outline adm-btn-sm">&larr; Back to Campaign Monitoring</a>
                    <?php if ($fromCampId > 0): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=campaigns&view_campaign_id=<?= $fromCampId ?>" class="adm-btn adm-btn-outline adm-btn-sm">&larr; Back to Campaign Details</a>
                    <?php endif; ?>
                </div>
                <span class="adm-pill navy">Brand Account #<?= $bId ?></span>
            </div>

            <div class="adm-hero-card">
                <div class="adm-hero-id">
                    <?php if (!empty($bi['avatar_url'])): ?>
                        <img src="<?= htmlspecialchars(admAvatarUrl(['avatar_url' => $bi['avatar_url'], 'name' => $bi['name']])) ?>" alt="<?= htmlspecialchars($bi['name']) ?>" class="adm-hero-logo">
                    <?php else: ?>
                        <div class="adm-hero-logo-ini"><?= strtoupper(substr((string)($bi['name'] ?? 'B'), 0, 1)) ?></div>
                    <?php endif; ?>
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                            <span class="adm-pill <?= admStatusBadgeClass((string)$bi['account_status']) ?>"><?= htmlspecialchars((string)$bi['account_status']) ?></span>
                            <span class="adm-pill <?= admStatusBadgeClass((string)$bi['verification_status']) ?>">Verification: <?= htmlspecialchars((string)$bi['verification_status']) ?></span>
                            <span class="adm-pill slate"><?= htmlspecialchars((string)$bi['industry']) ?></span>
                            <?php if (count($bReports) > 0): ?>
                                <span class="adm-pill amber"><?= count($bReports) ?> Admin Report(s)</span>
                            <?php endif; ?>
                        </div>
                        <h2 style="margin:0 0 4px;font-size:1.3rem;font-weight:800;"><?= htmlspecialchars((string)$bi['name']) ?></h2>
                        <div class="adm-camp-byline">
                            <?= htmlspecialchars((string)$bi['email']) ?> &middot; <?= htmlspecialchars((string)$bi['platform']) ?> (<?= htmlspecialchars((string)$bi['handle']) ?>) &middot; Registered <?= htmlspecialchars((string)$bi['registered_at']) ?>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <button type="button" class="adm-btn adm-btn-amber adm-btn-sm" onclick="admOpenReportModal('brand', <?= $bId ?>, <?= htmlspecialchars(json_encode((string)$bi['name']), ENT_QUOTES) ?>)">&#9873; Report Brand</button>
                </div>
            </div>

            <div class="adm-page-grid">
                <!-- A. Brand Information -->
                <div class="adm-sec-card" style="margin-bottom:0;">
                    <div class="adm-sec-card-head">
                        <h3>A. Brand Information</h3>
                        <span class="adm-sec-sub">Account &amp; verified contact profile</span>
                    </div>
                    <div class="adm-kv-grid cols-2">
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Brand Name</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['name']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Registered Email</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['email']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Contact &amp; Website</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['contact_phone']) ?> &middot; <?= htmlspecialchars((string)$bi['website']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Social Platform &amp; Handle</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['platform']) ?> &middot; <?= htmlspecialchars((string)$bi['handle']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Registration Date</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['registered_at']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Account &amp; Verification Status</div>
                            <div class="adm-kv-val"><?= htmlspecialchars((string)$bi['account_status']) ?> &middot; <?= htmlspecialchars((string)$bi['verification_status']) ?></div>
                        </div>
                    </div>
                    <?php if (!empty($bi['social_links'])):
                        $slRaw = trim((string)$bi['social_links']);
                        $slDecoded = json_decode($slRaw, true);
                        $slEntries = is_array($slDecoded)
                            ? array_filter($slDecoded, fn($v) => is_string($v) && trim($v) !== '')
                            : [];
                    ?>
                        <div class="adm-desc-box">
                            <div class="adm-kv-lbl" style="margin-bottom:6px;">Social Links</div>
                            <?php if (!empty($slEntries)): ?>
                                <div style="display:flex;flex-wrap:wrap;gap:8px;">
                                    <?php foreach ($slEntries as $platKey => $platUrl):
                                        $safeUrl = filter_var(trim($platUrl), FILTER_VALIDATE_URL);
                                    ?>
                                        <?php if ($safeUrl): ?>
                                            <a href="<?= htmlspecialchars($safeUrl) ?>" target="_blank" rel="noopener noreferrer" class="adm-pill navy" style="text-decoration:none;">
                                                <?= ucfirst(htmlspecialchars((string)$platKey)) ?>: <?= htmlspecialchars($safeUrl) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="adm-pill slate"><?= ucfirst(htmlspecialchars((string)$platKey)) ?>: <?= htmlspecialchars(trim($platUrl)) ?></span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <?= htmlspecialchars($slRaw) ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- B & D. Brand Campaign Stats + Collaboration & Financial Summary -->
                <div class="adm-sec-card" style="margin-bottom:0;">
                    <div class="adm-sec-card-head">
                        <h3>B. Campaign Statistics &amp; D. Simulated Escrow Summary</h3>
                        <span class="adm-sec-sub">Simulated Escrow Ledger</span>
                    </div>
                    <div class="adm-kv-grid cols-3" style="margin-bottom:12px;">
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Total Campaigns</div>
                            <div class="adm-kv-val"><?= (int)$bs['total_campaigns'] ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Active</div>
                            <div class="adm-kv-val"><?= (int)$bs['active_campaigns'] ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Completed</div>
                            <div class="adm-kv-val"><?= (int)$bs['completed_campaigns'] ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Pending</div>
                            <div class="adm-kv-val"><?= (int)$bs['pending_campaigns'] ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Flagged / Suspended</div>
                            <div class="adm-kv-val"><?= (int)$bs['flagged_campaigns'] ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Collaborations (Done / Pending)</div>
                            <div class="adm-kv-val"><?= (int)$bc['total'] ?> total (<?= (int)$bc['completed'] ?> / <?= (int)$bc['pending'] ?>)</div>
                        </div>
                    </div>
                    <div class="adm-kv-grid cols-2">
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Total Escrow Funded (Sim)</div>
                            <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$bf['total_funded_formatted']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Total Released Payouts (Sim)</div>
                            <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$bf['total_released_formatted']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Outstanding Escrow Balance</div>
                            <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$bf['outstanding_escrow_formatted']) ?></div>
                        </div>
                        <div class="adm-kv-box">
                            <div class="adm-kv-lbl">Simulated Wallet Balance</div>
                            <div class="adm-kv-val adm-camp-money"><?= htmlspecialchars((string)$bi['simulated_balance_formatted']) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- C. Campaign History -->
            <div class="adm-sec-card">
                <div class="adm-sec-card-head">
                    <h3>C. Brand Campaign History (<?= count($bh) ?>)</h3>
                    <span class="adm-sec-sub">Click any campaign below to open its full Campaign Details view</span>
                </div>
                <?php if (empty($bh)): ?>
                    <div class="adm-desc-box" style="margin-top:0;">This brand has not created any campaigns yet.</div>
                <?php else: ?>
                    <div class="adm-table-wrap">
                        <table id="admBrandCampaignHistoryTable" class="adm-table">
                            <thead>
                                <tr>
                                    <th>Campaign Title</th>
                                    <th>Platform</th>
                                    <th>Budget</th>
                                    <th>Status</th>
                                    <th>Creation Date</th>
                                    <th>Deliverables Progress</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bh as $hc):
                                    $hcUrl = BASE_URL . '/admin.php?tab=campaigns&view_campaign_id=' . (int)$hc['id'] . '&from_brand=' . $bId;
                                ?>
                                <tr class="adm-camp-row-click" data-href="<?= htmlspecialchars($hcUrl) ?>" tabindex="0" role="link" aria-label="View campaign <?= htmlspecialchars((string)$hc['title']) ?>">
                                    <td>
                                        <a href="<?= htmlspecialchars($hcUrl) ?>" class="adm-camp-title-text" style="text-decoration:none;display:inline-block;" onclick="event.stopPropagation();"><?= htmlspecialchars((string)$hc['title']) ?></a>
                                        <div class="adm-camp-subval"><?= htmlspecialchars((string)$hc['category']) ?></div>
                                    </td>
                                    <td><?= htmlspecialchars((string)$hc['platform']) ?></td>
                                    <td class="adm-camp-money"><?= htmlspecialchars((string)$hc['budget_formatted']) ?></td>
                                    <td><span class="adm-pill <?= admStatusBadgeClass((string)$hc['status']) ?>"><?= htmlspecialchars((string)$hc['status_label']) ?></span></td>
                                    <td><?= htmlspecialchars((string)$hc['created_at']) ?></td>
                                    <td><?= htmlspecialchars((string)$hc['deliverables_progress']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Brand Report Footer -->
            <div class="adm-report-footer-card">
                <div>
                    <strong style="font-size:0.94rem;">Report Brand Account</strong>
                    <div class="adm-camp-byline">Submitting a brand report creates an audit-logged entry in Admin Reports without suspending the brand automatically.</div>
                </div>
                <button type="button" class="adm-btn adm-btn-amber adm-btn-sm" onclick="admOpenReportModal('brand', <?= $bId ?>, <?= htmlspecialchars(json_encode((string)$bi['name']), ENT_QUOTES) ?>)">&#9873; Report Brand</button>
            </div>

        <?php else:
            $allCampEnriched = DemoDataService::getAdminCampaignsSummaryList();
            $filteredCampEnriched = DemoDataService::getAdminCampaignsSummaryList([
                'status' => $campStatusFilter,
                'search' => $campSearch,
            ]);
            $campPage = admPaginate($filteredCampEnriched, 'page', 10);
            $fundedCampCnt = count(array_filter($allCampEnriched, fn($c) => ($c['financial']['escrow_held'] ?? 0) > 0 || ($c['financial']['escrow_released'] ?? 0) > 0));
            $revCampCnt = count(array_filter($allCampEnriched, fn($c) => ($c['status'] ?? '') === 'REVIEW_REQUIRED'));
        ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div class="adm-doodle-badge" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                </div>
                <div>
                    <h2>Campaign Monitoring &amp; Governance</h2>
                    <p>Click any campaign row for complete Campaign Details, or click a Brand name to open its Brand Profile</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                <span class="adm-pill green"><?= $fundedCampCnt ?> Funded / Settled</span>
                <?php if ($revCampCnt > 0): ?><span class="adm-pill amber"><?= $revCampCnt ?> Flagged / Review</span><?php endif; ?>
                <span class="adm-pill navy"><?= count($allCampEnriched) ?> Total Campaigns</span>
            </div>
        </div>

        <div class="adm-card">
            <form method="GET" action="" class="adm-filter-bar">
                <input type="hidden" name="tab" value="campaigns">
                <input type="text" name="camp_search" value="<?= htmlspecialchars($campSearch) ?>" placeholder="Search campaigns by title, brand, category, or platform..." class="adm-input" style="flex: 1; min-width: 240px;">
                <select name="camp_status" class="adm-select">
                    <option value="">All Campaign Statuses</option>
                    <?php foreach (['APPROVED', 'AWAITING_PAYMENT', 'OFFERED', 'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING', 'READY_FOR_RELEASE', 'SETTLED', 'REVIEW_REQUIRED', 'CANCELLED', 'REJECTED', 'PENDING_APPROVAL'] as $stOpt): ?>
                        <option value="<?= $stOpt ?>" <?= $campStatusFilter === $stOpt ? 'selected' : '' ?>><?= str_replace('_', ' ', $stOpt) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                <?php if ($campSearch || $campStatusFilter): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=campaigns" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($campPage['items'])): ?>
                <div class="adm-empty">
                    <h3>No Campaigns Found</h3>
                    <p>No campaigns match your active filter criteria.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table id="admCampaignsTable" class="adm-table">
                    <thead>
                        <tr>
                            <th>Campaign &amp; Brand</th>
                            <th>Deliverables / Work Progress</th>
                            <th>Applications / Accepted</th>
                            <th>Budget</th>
                            <th>Platform Fee</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($campPage['items'] as $camp):
                            $cStatus = strtoupper((string)($camp['status'] ?? 'APPROVED'));
                            $cCid = (int)$camp['id'];
                            $cBrandId = (int)($camp['brand_id'] ?? 0);
                            $cAppsTotal = (int)($camp['applications_total'] ?? 0);
                            $cAppsPending = (int)($camp['applications_pending'] ?? 0);
                            $cAccCnt = (int)($camp['accepted_count'] ?? 0);
                            $cSubCnt = (int)($camp['submitted_count'] ?? 0);
                            $cCompCnt = (int)($camp['completed_count'] ?? 0);
                            $cPendWork = (int)($camp['pending_work_count'] ?? 0);
                            $cVChecks = (int)($camp['verified_checks'] ?? 0);
                            $cTChecks = max(1, (int)($camp['total_checks'] ?? 3));
                            $fin = $camp['financial'] ?? [];
                            $retDays = (int)($camp['retention_days'] ?? 0);
                            $retHours = (int)($camp['retention_hours'] ?? 24);
                            $retTag = $retDays > 0 ? "{$retDays}d retention" : "{$retHours}h retention";
                            $detailUrl = BASE_URL . '/admin.php?tab=campaigns&view_campaign_id=' . $cCid;
                            $brandUrl = BASE_URL . '/admin.php?tab=campaigns&view_brand_id=' . $cBrandId;
                        ?>
                        <tr id="adm-camp-row-<?= $cCid ?>" class="adm-camp-row-click" data-href="<?= htmlspecialchars($detailUrl) ?>" tabindex="0" role="link" aria-label="Open details for <?= htmlspecialchars((string)$camp['title']) ?>">
                            <td style="min-width:240px;max-width:340px;">
                                <div class="adm-camp-title-text"><?= htmlspecialchars((string)$camp['title']) ?></div>
                                <div class="adm-camp-byline">
                                    by
                                    <?php if ($cBrandId > 0): ?>
                                        <a href="<?= htmlspecialchars($brandUrl) ?>" class="adm-camp-brand-link" onclick="event.stopPropagation();"><?= htmlspecialchars((string)$camp['brand_name']) ?></a>
                                    <?php else: ?>
                                        <strong><?= htmlspecialchars((string)$camp['brand_name']) ?></strong>
                                    <?php endif; ?>
                                    &middot; <?= ucfirst(htmlspecialchars((string)($camp['platform'] ?? 'Multi'))) ?>
                                    &middot; <?= htmlspecialchars((string)($camp['category'] ?? 'General')) ?>
                                </div>
                            </td>
                            <td style="min-width:185px;">
                                <div style="font-weight:600;font-size:0.81rem;">
                                    <?= htmlspecialchars((string)($camp['deliverable_type'] ?: 'Sponsored Deliverable')) ?>
                                </div>
                                <div class="adm-camp-subval">
                                    <?php if ($cSubCnt > 0): ?>
                                        <?= $cCompCnt ?> completed &middot; <?= $cSubCnt ?> submitted (<?= $cVChecks ?>/<?= $cTChecks ?> checks)
                                    <?php elseif ($cPendWork > 0): ?>
                                        <?= $cPendWork ?> pending submission &middot; <?= $retTag ?>
                                    <?php else: ?>
                                        <?= (int)($camp['creators_required'] ?? 1) ?> slot(s) &middot; <?= $retTag ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <?php
                                $cInvTot = (int)($camp['invitations_count'] ?? 0);
                                $cInvAcc = (int)($camp['invitations_accepted'] ?? 0);
                            ?>
                            <td style="white-space:nowrap;">
                                <div style="font-size:0.81rem;">
                                    <strong><?= $cAppsTotal ?></strong> apps &middot; <strong><?= $cAccCnt ?></strong> accepted
                                </div>
                                <div class="adm-camp-subval">
                                    <?php if ($cAppsPending > 0): ?>
                                        <?= $cAppsPending ?> pending app(s)<?= $cInvTot > 0 ? " &middot; {$cInvTot} invite(s)" : '' ?>
                                    <?php elseif ($cInvTot > 0): ?>
                                        <?= $cInvTot ?> invite(s) (<?= $cInvAcc ?> accepted)
                                    <?php else: ?>
                                        0 pending &middot; 0 invite(s)
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="adm-camp-money"><?= formatINR((float)($fin['total_budget'] ?? $camp['budget'])) ?></div>
                                <div class="adm-camp-subval">
                                    <?php if (($fin['escrow_released'] ?? 0) > 0 && ($fin['remaining_balance'] ?? 0) <= 0.01): ?>
                                        Released: <?= formatINR((float)$fin['escrow_released']) ?>
                                    <?php elseif (($fin['escrow_held'] ?? 0) > 0): ?>
                                        Held: <?= formatINR((float)$fin['escrow_held']) ?>
                                    <?php elseif (($fin['refunds_amount'] ?? 0) > 0): ?>
                                        Refunded: <?= formatINR((float)$fin['refunds_amount']) ?>
                                    <?php else: ?>
                                        <?= htmlspecialchars((string)($fin['payment_status'] ?? 'Unfunded')) ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="adm-camp-money"><?= formatINR((float)($fin['platform_fee_amount'] ?? 0)) ?></div>
                                <div class="adm-camp-subval">
                                    <?= number_format((float)($fin['platform_fee_pct'] ?? 5.0), 1) ?>%
                                    (<?= !empty($fin['fee_is_estimated']) ? 'Est.' : 'Recorded' ?>)
                                    &middot; Payout <?= formatINR((float)($fin['creator_payout'] ?? $camp['budget'])) ?>
                                </div>
                            </td>
                            <td>
                                <span class="adm-pill <?= admStatusBadgeClass($cStatus) ?>">
                                    <?= htmlspecialchars(str_replace('_', ' ', $cStatus)) ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($campPage['totalPages'] > 1): ?>
            <div class="adm-pagination">
                <span>Showing page <?= $campPage['page'] ?> of <?= $campPage['totalPages'] ?> (<?= $campPage['total'] ?> campaigns)</span>
                <div class="adm-page-btns">
                    <?php for ($p = 1; $p <= $campPage['totalPages']; $p++): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=campaigns&camp_status=<?= urlencode($campStatusFilter) ?>&camp_search=<?= urlencode($campSearch) ?>&page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $campPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- C2. ACTIVE COLLABORATIONS MONITOR -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'collaborations'):
        require __DIR__ . '/includes/admin_collaborations_view.php';
    endif; ?>

    <!-- ===================================================================== -->
    <!-- D. APPLICATIONS & INVITATIONS -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'offers'):
        $offersPage = admPaginate($filteredOffers, 'page', 12);
        $appsCount = count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? '') === 'APPLICATION'));
        $invCount = count(array_filter($allOffers, fn($o) => ($o['offer_type'] ?? '') === 'INVITATION'));
        $accOffersCount = count(array_filter($allOffers, fn($o) => ($o['status'] ?? '') === 'ACCEPTED'));
        $pendOffersCount = count(array_filter($allOffers, fn($o) => ($o['status'] ?? '') === 'PENDING'));
        $decOffersCount = count(array_filter($allOffers, fn($o) => in_array(strtoupper((string)($o['status'] ?? '')), ['DECLINED', 'REJECTED'], true)));
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Platform Applications &amp; Brand Invitations</h2>
                    <p>Audit creator campaign pitches, brand invitations, and acceptance statuses</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <span class="adm-pill navy"><?= $appsCount ?> Applications</span>
                <span class="adm-pill gold"><?= $invCount ?> Invitations</span>
                <span class="adm-pill green"><?= $accOffersCount ?> Accepted</span>
                <span class="adm-pill amber"><?= $pendOffersCount ?> Pending</span>
                <span class="adm-pill red"><?= $decOffersCount ?> Rejected / Declined</span>
            </div>
        </div>

        <div class="adm-card">
            <form method="GET" action="" class="adm-filter-bar">
                <input type="hidden" name="tab" value="offers">
                <select name="offer_type" class="adm-select">
                    <option value="">All Proposal Types</option>
                    <option value="APPLICATION" <?= $offerTypeFilter === 'APPLICATION' ? 'selected' : '' ?>>Creator Applications</option>
                    <option value="INVITATION" <?= $offerTypeFilter === 'INVITATION' ? 'selected' : '' ?>>Brand Invitations</option>
                </select>
                <select name="offer_status" class="adm-select">
                    <option value="">All Statuses</option>
                    <?php foreach (['PENDING', 'ACCEPTED', 'DECLINED', 'REJECTED', 'EXPIRED'] as $os): ?>
                        <option value="<?= $os ?>" <?= $offerStatusFilter === $os ? 'selected' : '' ?>><?= $os ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                <?php if ($offerTypeFilter || $offerStatusFilter): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=offers" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($offersPage['items'])): ?>
                <div class="adm-empty">
                    <h3>No Applications or Invitations Match</h3>
                    <p>Try clearing your filter selection to view all collaboration records.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Campaign</th>
                            <th>Brand</th>
                            <th>Creator</th>
                            <th>Amount</th>
                            <th>Pitch / Message</th>
                            <th>Status</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($offersPage['items'] as $off):
                            $isApp = ($off['offer_type'] ?? 'INVITATION') === 'APPLICATION';
                        ?>
                        <tr>
                            <td><span class="adm-pill <?= $isApp ? 'navy' : 'gold' ?>"><?= $isApp ? 'APPLICATION' : 'INVITATION' ?></span></td>
                            <td>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $off['campaign_id'] ?>" style="font-weight: 600; color: var(--adm-navy); text-decoration: underline;">
                                    <?= htmlspecialchars($off['campaign_title'] ?? $off['title'] ?? 'Campaign #' . $off['campaign_id']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($off['brand_name'] ?? 'Brand Sponsor') ?></td>
                            <td>
                                <div style="font-weight: 600;"><?= htmlspecialchars($off['creator_name'] ?? 'Creator') ?></div>
                                <div style="font-size: 0.74rem; color: var(--adm-muted);"><?= htmlspecialchars($off['creator_handle'] ?? '') ?></div>
                            </td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($off['offered_amount'] ?? 0) ?></td>
                            <td style="max-width: 240px; font-size: 0.8rem; color: var(--adm-muted);"><?= htmlspecialchars(function_exists('crtParseApplicationDetails') ? crtParseApplicationDetails($off['message'] ?? '')['pitch'] : ($off['message'] ?? '—')) ?></td>
                            <td><span class="adm-pill <?= admStatusBadgeClass($off['status'] ?? 'PENDING') ?>"><?= htmlspecialchars($off['status']) ?></span></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.76rem; color: var(--adm-muted);">
                                <?= date('M d, H:i', strtotime($off['created_at'])) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($offersPage['totalPages'] > 1): ?>
            <div class="adm-pagination">
                <span>Page <?= $offersPage['page'] ?> of <?= $offersPage['totalPages'] ?> (<?= $offersPage['total'] ?> records)</span>
                <div class="adm-page-btns">
                    <?php for ($p = 1; $p <= $offersPage['totalPages']; $p++): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=offers&offer_type=<?= urlencode($offerTypeFilter) ?>&offer_status=<?= urlencode($offerStatusFilter) ?>&page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $offersPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- E. CONTENT VERIFICATION (Clean SaaS Minimal 7-Column View) -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'verification'):
        $admLinkVerifs = ContentVerificationService::getLinkVerifications(null, null);
        $filteredLinkVerifs = array_values(array_filter($admLinkVerifs, function ($alv) use ($delivStatusFilter, $verifSearch) {
            if ($delivStatusFilter !== '') {
                $target = strtoupper($delivStatusFilter);
                $matchesAny = (
                    strtoupper((string)($alv['deliverable_status'] ?? '')) === $target ||
                    strtoupper((string)($alv['link_status'] ?? '')) === $target ||
                    strtoupper((string)($alv['capture_status'] ?? '')) === $target ||
                    strtoupper((string)($alv['retention_status'] ?? '')) === $target
                );
                if (!$matchesAny) return false;
            }
            if ($verifSearch !== '') {
                $q = strtolower($verifSearch);
                $hay = strtolower(
                    ($alv['campaign_title'] ?? '') . ' ' .
                    ($alv['creator_name'] ?? '') . ' ' .
                    ($alv['creator_handle'] ?? '') . ' ' .
                    ($alv['content_url'] ?? '') . ' ' .
                    ($alv['platform'] ?? '')
                );
                if (!str_contains($hay, $q)) return false;
            }
            return true;
        }));
        $verifPage = admPaginate($filteredLinkVerifs, 'vpage', 6);
        $verifTotal = $verifPage['total'];
        $verifCurPage = $verifPage['page'];
        $verifTotalPages = $verifPage['totalPages'];
        $verifStartIdx = $verifTotal > 0 ? (($verifCurPage - 1) * $verifPage['perPage']) + 1 : 0;
        $verifEndIdx = min($verifTotal, $verifCurPage * $verifPage['perPage']);
        $verifiedLinksCount = count(array_filter($admLinkVerifs, fn($l) => strtoupper((string)($l['link_status'] ?? '')) === 'VERIFIED'));
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Content Verification &amp; Verification Logs</h2>
                    <p>Review creator submissions, automated capture status, and retention checks</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                <span class="adm-pill navy"><?= count($admLinkVerifs) ?> Links</span>
                <span class="adm-pill green"><?= $verifiedLinksCount ?> Verified</span>
                <?php if ($failedVerifCount > 0): ?>
                    <span class="adm-pill red"><?= $failedVerifCount ?> Alerts</span>
                <?php endif; ?>
            </div>
        </div>

        <div class="adm-verif-card">
            <div class="adm-verif-toolbar">
                <form method="GET" action="" class="adm-verif-filter-form">
                    <input type="hidden" name="tab" value="verification">
                    <input type="text" name="verif_search" value="<?= htmlspecialchars($verifSearch) ?>" placeholder="Search by campaign, creator, or URL..." class="adm-input" aria-label="Search verification records">
                    <select name="deliv_status" class="adm-select" aria-label="Filter Verification Status">
                        <option value="">All Statuses</option>
                        <?php foreach ([
                            'VERIFIED' => 'Verified',
                            'PENDING' => 'Pending',
                            'CAPTURED' => 'Captured',
                            'RETAINED' => 'Retained',
                            'INVALID_LINK' => 'Invalid Link',
                            'INACCESSIBLE' => 'Inaccessible',
                            'FLAGGED' => 'Flagged',
                            'FAILED' => 'Failed',
                            'REMOVED' => 'Removed',
                        ] as $optVal => $optLbl): ?>
                            <option value="<?= $optVal ?>" <?= strtoupper($delivStatusFilter) === $optVal ? 'selected' : '' ?>><?= $optLbl ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                    <?php if ($verifSearch !== '' || $delivStatusFilter !== ''): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
                    <?php endif; ?>
                </form>
                <div style="display: flex; align-items: center; gap: 10px;">
                    <span style="font-size:0.77rem;color:var(--adm-muted);font-weight:600;"><?= $verifTotal ?> record<?= $verifTotal === 1 ? '' : 's' ?></span>
                    <form method="POST" action="" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="run_cron_retention_worker">
                        <button type="submit" class="adm-btn adm-btn-outline adm-btn-xs">Run Due Checks</button>
                    </form>
                </div>
            </div>

            <?php if (empty($verifPage['items'])): ?>
                <div class="adm-empty" style="padding: 36px 20px;">
                    <h3>No Verification Records Found</h3>
                    <p>Adjust your search or filter, or wait for creators to submit deliverables.</p>
                </div>
            <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-verif-table">
                        <thead>
                            <tr>
                                <th>Campaign &amp; Creator</th>
                                <th>Submitted Link</th>
                                <th>Link Status</th>
                                <th>Capture Status</th>
                                <th>Retention Status</th>
                                <th>Last Checked</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($verifPage['items'] as $alv):
                                $alvBadge = ContentVerificationService::formatLinkStatusBadge((string)($alv['link_status'] ?? 'PENDING'));
                                $lvPillCls = $alvBadge['badge'] === 'approved' ? 'green' : ($alvBadge['badge'] === 'rejected' ? 'red' : 'amber');
                                $lvShortLabel = match ($alvBadge['label']) {
                                    'Verification Pending' => 'Pending',
                                    'Verification Failed' => 'Failed',
                                    default => $alvBadge['label'],
                                };

                                $capSt = strtoupper((string)($alv['capture_status'] ?? 'PENDING'));
                                $capMeta = $alv['capture_state_meta'] ?? ContentVerificationService::formatCaptureOutcomeBadge(
                                    $capSt,
                                    $alv['capture_outcome'] ?? null,
                                    (string)($alv['link_status'] ?? 'PENDING'),
                                    !empty($alv['has_valid_snapshot'])
                                );
                                $capPillCls = !empty($capMeta['screenshot_captured']) ? 'green' : (($capMeta['key'] ?? '') === 'FAILED' ? 'red' : 'amber');
                                $capLabel = (string)($capMeta['short_label'] ?? 'Pending');

                                $retSt = strtoupper((string)($alv['retention_status'] ?? 'PENDING'));
                                $retPillCls = $retSt === 'RETAINED' ? 'green' : ($retSt === 'REMOVED' ? 'red' : 'amber');
                                $retLabel = match ($retSt) {
                                    'RETAINED' => 'Retained',
                                    'REMOVED' => 'Removed',
                                    'UNAVAILABLE' => 'Unavailable',
                                    default => 'Pending',
                                };

                                $platMeta = admPlatformIconSvg((string)($alv['platform'] ?? ''), (string)($alv['content_url'] ?? ''));
                                $lastCheckedRaw = $alv['link_last_checked_at'] ?? null;
                                $lastCheckedStr = !empty($lastCheckedRaw) ? date('M d, H:i', strtotime((string)$lastCheckedRaw)) : 'Pending';
                            ?>
                            <tr>
                                <td>
                                    <div class="adm-verif-camp-name"><?= htmlspecialchars((string)$alv['campaign_title']) ?></div>
                                    <div class="adm-verif-creator-name"><?= htmlspecialchars((string)$alv['creator_name']) ?></div>
                                </td>
                                <td>
                                    <div class="adm-verif-link-cell">
                                        <span class="adm-verif-plat-icon" title="<?= htmlspecialchars($platMeta['label']) ?>" style="color:<?= $platMeta['color'] ?>;">
                                            <?= $platMeta['svg'] ?>
                                        </span>
                                        <a href="<?= htmlspecialchars((string)$alv['content_url']) ?>" target="_blank" rel="noopener noreferrer" class="adm-verif-url" title="<?= htmlspecialchars((string)$alv['content_url']) ?>">
                                            <?= htmlspecialchars((string)$alv['content_url']) ?>
                                        </a>
                                    </div>
                                </td>
                                <td><span class="adm-pill adm-pill-sm <?= $lvPillCls ?>"><?= htmlspecialchars($lvShortLabel) ?></span></td>
                                <td><span class="adm-pill adm-pill-sm <?= $capPillCls ?>"><?= htmlspecialchars($capLabel) ?></span></td>
                                <td><span class="adm-pill adm-pill-sm <?= $retPillCls ?>"><?= htmlspecialchars($retLabel) ?></span></td>
                                <td><span class="adm-verif-ts"><?= htmlspecialchars($lastCheckedStr) ?></span></td>
                                <td style="text-align: right;">
                                    <div class="adm-verif-actions">
                                        <?php if ($capSt === 'CAPTURED' && !empty($alv['has_valid_snapshot']) && !empty($alv['latest_snapshot'])):
                                            $snapPayload = [
                                                'campaign_id' => (int)$alv['campaign_id'],
                                                'campaign_title' => (string)$alv['campaign_title'],
                                                'creator_name' => (string)$alv['creator_name'],
                                                'content_url' => (string)$alv['content_url'],
                                                'stage' => (string)($alv['latest_snapshot']['stage'] ?? 'Initial Snapshot'),
                                                'captured_at' => (string)($alv['latest_snapshot']['captured_at_formatted'] ?? '—'),
                                                'image_url' => (string)($alv['latest_snapshot']['image_url'] ?? ''),
                                                'download_url' => (string)($alv['latest_snapshot']['download_url'] ?? ''),
                                            ];
                                        ?>
                                            <button type="button" class="adm-btn adm-btn-gold adm-btn-xs" onclick="admOpenSnapshotViewer(<?= htmlspecialchars(json_encode($snapPayload, JSON_UNESCAPED_SLASHES), ENT_QUOTES) ?>)">View Snapshot</button>
                                        <?php endif; ?>
                                        <form method="POST" action="" style="margin:0;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="run_auto_verify_capture">
                                            <input type="hidden" name="deliverable_id" value="<?= (int)$alv['deliverable_id'] ?>">
                                            <button type="submit" class="adm-btn adm-btn-navy adm-btn-xs">Verify &amp; Capture</button>
                                        </form>
                                        <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenVerificationEvidence(<?= (int)$alv['campaign_id'] ?>)">Inspect</button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="adm-verif-pagination">
                    <span>Showing <?= $verifStartIdx ?>&ndash;<?= $verifEndIdx ?> of <?= $verifTotal ?> &bull; Page <?= $verifCurPage ?> of <?= $verifTotalPages ?></span>
                    <div class="adm-verif-page-actions">
                        <?php
                            $prevQuery = http_build_query(['tab' => 'verification', 'verif_search' => $verifSearch, 'deliv_status' => $delivStatusFilter, 'vpage' => max(1, $verifCurPage - 1)]);
                            $nextQuery = http_build_query(['tab' => 'verification', 'verif_search' => $verifSearch, 'deliv_status' => $delivStatusFilter, 'vpage' => min($verifTotalPages, $verifCurPage + 1)]);
                        ?>
                        <a href="<?= BASE_URL ?>/admin.php?<?= htmlspecialchars($prevQuery) ?>" class="adm-verif-page-btn <?= $verifCurPage <= 1 ? 'disabled' : '' ?>" <?= $verifCurPage <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>&larr; Previous</a>
                        <a href="<?= BASE_URL ?>/admin.php?<?= htmlspecialchars($nextQuery) ?>" class="adm-verif-page-btn <?= $verifCurPage >= $verifTotalPages ? 'disabled' : '' ?>" <?= $verifCurPage >= $verifTotalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Next &rarr;</a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- F. ESCROW & FINANCE MANAGEMENT (Auto Milestones + 10% Commission + Exceptions) -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'escrow'):
        $txPage = admPaginate($filteredTransactions, 'page', 10);
        $finView = strtolower((string)($_GET['fin_view'] ?? 'all'));
        if (!in_array($finView, ['all', 'escrow', 'payouts', 'earnings'], true)) {
            $finView = 'all';
        }
        $finData = DemoDataService::getAdminFinanceSectionData();
        $finEscrow = $finData['escrow'];
        $finPayouts = $finData['payouts'];
        $finEarnings = $finData['earnings'];
        $revStats = $finData['rev_stats'];
        $taxCfg = $revStats['tax_settings'];
        $commPctConfigured = (float)$finEarnings['commission_pct'];
        $fundingQueue = $finEscrow['funding_queue'];
        $exceptionCases = DemoDataService::getAdminEscrowExceptionCases();
        $escRevMonths = $finEarnings['revenue_by_month'] ?? [];
        $campCommRows = $finEarnings['campaign_commissions'] ?? [];
        $exampleSplit = PaymentGatewayService::calculateCampaignSplit(46000.0, $commPctConfigured);
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Admin Finance &mdash; Escrow, Payouts &amp; Earnings</h2>
                    <p>Three separate financial categories: held escrow funds, creator payouts released, and platform commission revenue</p>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <span class="adm-pill navy">Commission: <?= number_format($commPctConfigured, 1) ?>%</span>
                <span class="adm-pill gold">Simulated Escrow Ledger</span>
            </div>
        </div>

        <!-- Clean Navigation Sub-Tabs for 3 Distinct Financial Categories -->
        <nav class="adm-fin-tabs" aria-label="Admin Finance Categories">
            <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-fin-tab <?= $finView === 'all' ? 'active' : '' ?>">All Sections</a>
            <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=escrow" class="adm-fin-tab <?= $finView === 'escrow' ? 'active' : '' ?>"><span class="adm-fin-tab-dot" style="background:#D97706;"></span>1. Escrow</a>
            <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=payouts" class="adm-fin-tab <?= $finView === 'payouts' ? 'active' : '' ?>"><span class="adm-fin-tab-dot" style="background:#15803D;"></span>2. Payouts</a>
            <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=earnings" class="adm-fin-tab <?= $finView === 'earnings' ? 'active' : '' ?>"><span class="adm-fin-tab-dot" style="background:#3B82F6;"></span>3. Earnings</a>
        </nav>

        <!-- Escrow Explainer Box (Concise Single Source Note) -->
        <div class="adm-card" style="padding: 13px 18px; border-left: 4px solid var(--adm-navy);">
            <p style="font-size: 0.81rem; color: var(--adm-muted); line-height: 1.5; margin: 0;">
                Escrow is a simulated secure fund-holding system. Campaign funds are reserved from the brand's simulated balance and released to creators when campaign milestones are successfully completed.
            </p>
        </div>

        <!-- 4 Visually Distinct Summary Cards (Escrow | Payouts | Earnings | Pending Refunds) -->
        <div class="adm-kpi-grid-4">
            <div class="adm-kpi-card adm-fin-card-escrow">
                <div class="adm-kpi-top"><span class="adm-kpi-title">1. Escrow Held Balance</span><div class="adm-kpi-icon gold">₹</div></div>
                <div class="adm-kpi-val"><?= formatINR($finEscrow['total_held']) ?></div>
                <div class="adm-kpi-sub">Reserved from brand balances</div>
            </div>
            <div class="adm-kpi-card adm-fin-card-payouts">
                <div class="adm-kpi-top"><span class="adm-kpi-title">2. Creator Payouts Released</span><div class="adm-kpi-icon green">✓</div></div>
                <div class="adm-kpi-val" style="color:var(--adm-green);"><?= formatINR($finPayouts['total_released']) ?></div>
                <div class="adm-kpi-sub"><?= (int)$finPayouts['released_count'] ?> payouts &bull; Pending: <?= formatINR($finPayouts['pending_payout_total']) ?></div>
            </div>
            <div class="adm-kpi-card adm-fin-card-earnings">
                <div class="adm-kpi-top"><span class="adm-kpi-title">3. Platform Commission Earned</span><div class="adm-kpi-icon navy">%</div></div>
                <div class="adm-kpi-val" style="color:var(--adm-navy);"><?= formatINR($finEarnings['total_commission_earned']) ?></div>
                <div class="adm-kpi-sub"><?= number_format($commPctConfigured, 1) ?>% fee &bull; Sim GST: <?= formatINR($centralFinGlobal['total_gst_payable']) ?></div>
            </div>
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Pending Refunds</span><div class="adm-kpi-icon red">!</div></div>
                <div class="adm-kpi-val"><?= (int)$finEscrow['pending_refunds_count'] ?></div>
                <div class="adm-kpi-sub"><?= formatINR($finEscrow['pending_refunds_amount']) ?> pending &bull; Refunded: <?= formatINR($finEscrow['total_refunds']) ?></div>
            </div>
        </div>

        <!-- ================================================================ -->
        <!-- SECTION 1: ESCROW (Held Balances, Pending & Partially Released)  -->
        <!-- ================================================================ -->
        <?php if ($finView === 'all' || $finView === 'escrow'): ?>
        <section class="adm-card adm-fin-card-escrow" id="admFinanceSectionEscrow">
            <div class="adm-card-head">
                <div>
                    <span class="adm-fin-section-tag escrow">Section 1 &bull; Simulated Escrow</span>
                    <h3>Escrow &mdash; Campaign-Wise Held Balances &amp; Funding Queue</h3>
                    <p>Holding funds means reserving the brand's simulated campaign balance in escrow. Shows held, pending, and partially released amounts per campaign.</p>
                </div>
                <div style="text-align:right;font-size:0.78rem;">
                    <div>Currently Held: <strong style="color:var(--adm-navy);"><?= formatINR($finEscrow['total_held']) ?></strong></div>
                    <div style="color:var(--adm-muted);">Pending Funding: <strong><?= formatINR($finEscrow['pending_funding']) ?></strong> &bull; Partial Released: <strong><?= formatINR($finEscrow['partially_released_total']) ?></strong></div>
                </div>
            </div>
            <?php if (empty($fundingQueue)): ?>
                <p style="font-size:0.83rem;color:var(--adm-muted);margin:0;">No active campaigns in escrow queue.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size:0.8rem;">
                    <thead>
                        <tr>
                            <th>Campaign &amp; Brand</th>
                            <th>Gross Budget</th>
                            <th>Held in Escrow</th>
                            <th>Partially Released / Pending</th>
                            <th>Funding Status</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($fundingQueue, 0, 12) as $fq): ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars((string)$fq['title']) ?></strong>
                                <div style="font-size:0.72rem;color:var(--adm-muted);"><?= htmlspecialchars((string)($fq['brand_name'] ?? 'Brand')) ?> &bull; <?= htmlspecialchars($fq['creator_name'] ?: 'Creator Unassigned') ?></div>
                            </td>
                            <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR((float)$fq['budget']) ?></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--adm-navy);"><?= formatINR((float)$fq['remaining_escrow']) ?></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.75rem;color:var(--adm-muted);">
                                Released: <?= formatINR((float)$fq['released_gross']) ?><br>
                                Pending: <?= formatINR((float)($fq['funding_status'] === 'Awaiting Funding' ? $fq['budget'] : $fq['remaining_escrow'])) ?>
                            </td>
                            <td><span class="adm-pill <?= htmlspecialchars($fq['funding_badge']) ?>"><?= htmlspecialchars($fq['funding_status']) ?></span></td>
                            <td style="text-align:right;white-space:nowrap;">
                                <?php if ($fq['funding_status'] === 'Awaiting Funding'): ?>
                                    <form method="POST" action="" id="admReserveForm_<?= (int)$fq['id'] ?>" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="hold_escrow">
                                        <input type="hidden" name="campaign_id" value="<?= (int)$fq['id'] ?>">
                                        <button type="button" class="adm-btn adm-btn-navy adm-btn-xs" onclick="admOpenConfirmModal({formId:'admReserveForm_<?= (int)$fq['id'] ?>',title:'Reserve Funds in Simulated Escrow',campaignName:<?= htmlspecialchars(json_encode((string)$fq['title']), ENT_QUOTES) ?>,amountFormatted:<?= htmlspecialchars(json_encode(formatINR((float)$fq['budget'])), ENT_QUOTES) ?>,message:'Reserve the brand\'s simulated campaign balance in escrow so verified milestones can disburse automatically.',confirmLabel:'Reserve Escrow',confirmClass:'adm-btn adm-btn-navy adm-btn-sm'})">Reserve Escrow</button>
                                    </form>
                                <?php else: ?>
                                    <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenCampaignModal(<?= (int)$fq['id'] ?>)">Inspect</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- ================================================================ -->
        <!-- SECTION 2: PAYOUTS (Creator Payments, History & Milestones)       -->
        <!-- ================================================================ -->
        <?php if ($finView === 'all' || $finView === 'payouts'): ?>
        <section class="adm-card adm-fin-card-payouts" id="admFinanceSectionPayouts">
            <div class="adm-card-head">
                <div>
                    <span class="adm-fin-section-tag payouts">Section 2 &bull; Creator Payouts</span>
                    <h3>Payouts &mdash; Creator-Wise Payment History &amp; Pending Milestones</h3>
                    <p>Actual creator disbursements released from escrow and upcoming milestone payouts (never double-counted)</p>
                </div>
                <div style="text-align:right;font-size:0.78rem;">
                    <div>Total Released: <strong style="color:var(--adm-green);"><?= formatINR($finPayouts['total_released']) ?></strong></div>
                    <div style="color:var(--adm-muted);">Pending Milestone Net Payouts: <strong><?= formatINR($finPayouts['pending_payout_total']) ?></strong></div>
                </div>
            </div>

            <div class="adm-two-col" style="margin-bottom:0;">
                <div>
                    <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;color:var(--adm-muted);margin-bottom:8px;">Creator-Wise Payment History</div>
                    <?php if (empty($finPayouts['creator_history'])): ?>
                        <p style="font-size:0.8rem;color:var(--adm-muted);margin:0;">No creator collaborations with payouts recorded yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap">
                        <table class="adm-table" style="font-size:0.78rem;">
                            <thead><tr><th>Creator</th><th>Campaigns</th><th>Released</th><th>Pending Net</th><th>Last Payout</th></tr></thead>
                            <tbody>
                                <?php foreach (array_slice($finPayouts['creator_history'], 0, 10) as $ch): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string)$ch['creator_name']) ?></strong><div style="font-size:0.71rem;color:var(--adm-muted);"><?= htmlspecialchars((string)($ch['creator_handle'] ?? ucfirst((string)($ch['platform'] ?? 'Social')))) ?></div></td>
                                    <td><?= (int)$ch['campaigns_count'] ?></td>
                                    <td style="font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--adm-green);"><?= formatINR((float)$ch['payouts_released']) ?></td>
                                    <td style="font-family:'JetBrains Mono',monospace;color:#B45309;"><?= formatINR((float)$ch['pending_payouts']) ?></td>
                                    <td style="font-size:0.73rem;color:var(--adm-muted);"><?= !empty($ch['last_payout_at']) ? date('M d, Y', strtotime((string)$ch['last_payout_at'])) : 'Pending' ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <div>
                    <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;color:var(--adm-muted);margin-bottom:8px;">Pending &amp; Recent Milestone Payouts</div>
                    <?php if (empty($finPayouts['milestone_payouts'])): ?>
                        <p style="font-size:0.8rem;color:var(--adm-muted);margin:0;">No milestone payout schedules recorded yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap">
                        <table class="adm-table" style="font-size:0.77rem;">
                            <thead><tr><th>Campaign &amp; Stage</th><th>Creator</th><th>Net Payout</th><th>Payment Status</th></tr></thead>
                            <tbody>
                                <?php foreach (array_slice($finPayouts['milestone_payouts'], 0, 10) as $mp):
                                    $mpSt = strtoupper((string)($mp['milestone_status'] ?? 'PENDING'));
                                    $mpPill = $mpSt === 'RELEASED' ? 'green' : ($mpSt === 'ELIGIBLE' ? 'navy' : ($mpSt === 'CANCELLED' ? 'red' : 'amber'));
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars((string)$mp['campaign_title']) ?></strong>
                                        <div style="font-size:0.71rem;color:var(--adm-muted);">S<?= (int)$mp['milestone_order'] ?>: <?= htmlspecialchars((string)$mp['stage_title']) ?> (<?= number_format((float)$mp['percentage'], 0) ?>%)</div>
                                    </td>
                                    <td><?= htmlspecialchars((string)($mp['creator_name'] ?: 'Unassigned')) ?></td>
                                    <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR((float)$mp['net_payout']) ?></td>
                                    <td><span class="adm-pill <?= $mpPill ?>"><?= htmlspecialchars($mpSt === 'ELIGIBLE' ? 'AUTO-ELIGIBLE' : $mpSt) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- ================================================================ -->
        <!-- SECTION 3: EARNINGS (Platform Commission %, Per-Campaign & Chart) -->
        <!-- ================================================================ -->
        <?php if ($finView === 'all' || $finView === 'earnings'): ?>
        <section class="adm-card adm-fin-card-earnings" id="admFinanceSectionEarnings">
            <div class="adm-card-head">
                <div>
                    <span class="adm-fin-section-tag earnings">Section 3 &bull; Platform Earnings</span>
                    <h3>Earnings &mdash; Commission Earned Per Campaign &amp; Rate Configuration</h3>
                    <p>Commission earned on eligible creator payouts at <?= number_format($commPctConfigured, 1) ?>%.</p>
                </div>
            </div>

            <div class="adm-two-col" style="margin-bottom:0;">
                <div>
                    <?php if (empty($escRevMonths)): ?>
                        <div class="adm-empty" style="padding: 24px 16px;">
                            <h3>No Commission Earned Yet</h3>
                            <p>Commission revenue entries appear automatically when creator milestone payouts release.</p>
                        </div>
                    <?php else: ?>
                        <div class="adm-chart-box" style="height:200px;margin-bottom:14px;"><canvas id="chartAdminCommissionEscrow"></canvas></div>
                    <?php endif; ?>

                    <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;color:var(--adm-muted);margin:10px 0 8px;">Commission Earned Per Campaign</div>
                    <?php if (empty($campCommRows)): ?>
                        <p style="font-size:0.8rem;color:var(--adm-muted);margin:0;">No campaign commission earnings recorded yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap">
                        <table class="adm-table" style="font-size:0.77rem;">
                            <thead><tr><th>Campaign</th><th>Gross Budget</th><th>Commission</th><th>Creator Payout</th></tr></thead>
                            <tbody>
                                <?php foreach (array_slice($campCommRows, 0, 10) as $cc): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string)$cc['campaign_title']) ?></strong><div style="font-size:0.71rem;color:var(--adm-muted);"><?= number_format((float)$cc['commission_pct'], 1) ?>% rate</div></td>
                                    <td style="font-family:'JetBrains Mono',monospace;"><?= formatINR((float)$cc['gross_budget']) ?></td>
                                    <td style="font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--adm-green);"><?= formatINR((float)$cc['commission_earned']) ?></td>
                                    <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR((float)$cc['creator_payout']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <div>
                    <div class="adm-surface-subtle" style="border:1px solid var(--adm-border);border-radius:10px;padding:16px;">
                        <h4 style="margin:0 0 6px;font-size:0.94rem;color:var(--adm-navy);">Configure Platform Fee, GST &amp; Billing Details</h4>
                        <p style="margin:0 0 12px;font-size:0.79rem;color:var(--adm-muted);">Prototype defaults: 5% Service Fee + 18% GST on Fee. Rate changes apply strictly to new escrow funding transactions.</p>
                        <?php $escTaxPreview12k = PaymentGatewayService::calculateFeeAndGstBreakdown(12000.0, $admFinData['rev_stats']['tax_settings'] ?? null); ?>
                        <form method="POST" action="" style="display:flex;flex-direction:column;gap:10px;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="update_tax_settings">
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                                <div>
                                    <label class="adm-label" for="escCommPctInput">Platform Service Fee (%)</label>
                                    <input id="escCommPctInput" type="number" step="0.5" min="0" max="25" name="platform_fee_pct" value="<?= htmlspecialchars(number_format((float)($escTaxPreview12k['platform_fee_pct'] ?? 5.0), 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                                </div>
                                <div>
                                    <label class="adm-label" for="escGstPctInput">GST on Service Fee (%)</label>
                                    <input id="escGstPctInput" type="number" step="0.5" min="0" max="28" name="gst_rate_pct" value="<?= htmlspecialchars(number_format((float)($escTaxPreview12k['gst_rate_pct'] ?? 18.0), 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                                </div>
                            </div>
                            <div class="adm-surface-elevated" style="border:1px solid var(--adm-border);border-radius:9px;padding:12px;font-size:0.78rem;">
                                <div style="font-weight:700;color:var(--adm-navy);margin-bottom:6px;">Sample ₹12,000 Checkout Breakdown</div>
                                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(105px,1fr));gap:8px;">
                                    <div><span style="color:var(--adm-muted);font-size:0.68rem;display:block;">Creator Escrow</span><strong><?= $escTaxPreview12k['collaboration_formatted'] ?></strong></div>
                                    <div><span style="color:var(--adm-muted);font-size:0.68rem;display:block;">Service Fee (<span id="escPreviewFeePct"><?= number_format((float)$escTaxPreview12k['platform_fee_pct'], 1) ?></span>%)</span><strong id="escPreviewFee"><?= $escTaxPreview12k['platform_fee_formatted'] ?></strong></div>
                                    <div><span style="color:var(--adm-muted);font-size:0.68rem;display:block;">GST (<span id="escPreviewGstPct"><?= number_format((float)$escTaxPreview12k['gst_rate_pct'], 1) ?></span>%)</span><strong id="escPreviewGst"><?= $escTaxPreview12k['gst_formatted'] ?></strong></div>
                                    <div><span style="color:var(--adm-muted);font-size:0.68rem;display:block;">Brand Payable</span><strong id="escPreviewTotal" style="color:var(--adm-green);"><?= $escTaxPreview12k['total_payable_formatted'] ?></strong></div>
                                </div>
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                                <a href="<?= BASE_URL ?>/admin.php?tab=settings#admFeeGstConfigCard" style="font-size:0.76rem;font-weight:700;color:var(--adm-navy);">Configure GSTIN &amp; Billing Address &rarr;</a>
                                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Save Rates</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- Admin Intervention Queue ONLY for Exceptional Cases -->
        <div class="adm-card" style="border-left: 4px solid <?= !empty($exceptionCases) ? 'var(--adm-red)' : 'var(--adm-green)' ?>;">
            <div class="adm-card-head">
                <div>
                    <h3>Exception &amp; Admin Intervention Queue (<?= count($exceptionCases) ?>)</h3>
                    <p>Admin approval is required only for Refund Requests, Link Unavailable, Broken/Invalid Links, Retention Failures, and Disputes.</p>
                </div>
            </div>
            <?php if (empty($exceptionCases)): ?>
                <div class="adm-empty" style="padding:20px 16px;">
                    <h3>Zero Exceptional Interventions Pending</h3>
                    <p>All active collaborations have clean links, compliant retention, and automated milestone payouts.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size:0.8rem;">
                    <thead><tr><th>Exception Type</th><th>Campaign &amp; Parties</th><th>Amount</th><th>Details</th><th style="text-align:right;">Admin Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($exceptionCases as $ex): ?>
                        <tr>
                            <td><span class="adm-pill <?= htmlspecialchars($ex['badge']) ?>"><?= htmlspecialchars($ex['category_label']) ?></span></td>
                            <td>
                                <strong><?= htmlspecialchars($ex['campaign_title']) ?></strong>
                                <div style="font-size:0.72rem;color:var(--adm-muted);"><?= htmlspecialchars($ex['brand_name']) ?> &rarr; <?= htmlspecialchars($ex['creator_name']) ?></div>
                            </td>
                            <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR((float)$ex['amount']) ?></td>
                            <td style="font-size:0.77rem;color:var(--adm-muted);max-width:260px;"><?= htmlspecialchars($ex['reason']) ?></td>
                            <td style="text-align:right;white-space:nowrap;">
                                <?php if ($ex['category_code'] === 'DISPUTE'): ?>
                                    <a href="<?= BASE_URL ?>/admin.php?tab=disputes&amp;case_id=<?= (int)($ex['dispute_id'] ?? 0) ?>" class="adm-btn adm-btn-gold adm-btn-xs">Resolve Dispute</a>
                                <?php else: ?>
                                    <div style="display:inline-flex;gap:5px;">
                                        <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admOpenVerificationEvidence(<?= (int)$ex['campaign_id'] ?>)">Inspect</button>
                                        <?php if (!empty($ex['has_held'])): ?>
                                            <button type="button" class="adm-btn adm-btn-gold adm-btn-xs" onclick="admOpenRefundModal(<?= (int)$ex['campaign_id'] ?>, <?= htmlspecialchars(json_encode($ex['campaign_title']), ENT_QUOTES) ?>, 'approve_refund')">Approve Refund</button>
                                            <button type="button" class="adm-btn adm-btn-danger adm-btn-xs" onclick="admOpenRefundModal(<?= (int)$ex['campaign_id'] ?>, <?= htmlspecialchars(json_encode($ex['campaign_title']), ENT_QUOTES) ?>, 'reject_refund')">Reject</button>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Invitation & Escrow Activity Monitor -->
        <?php $escMonitorEvents = DemoDataService::getAdminActivityMonitor(20); ?>
        <div class="adm-card" id="admEscrowActivityMonitor">
            <div class="adm-card-head">
                <div>
                    <h3>Invitation &amp; Escrow Activity Monitor</h3>
                    <p>End-to-end audit log across creator invitations, applications, checkout payment methods, TX references, and campaign activations</p>
                </div>
                <span class="adm-pill navy"><?= count($escMonitorEvents) ?> Recent Events</span>
            </div>
            <?php if (empty($escMonitorEvents)): ?>
                <p style="font-size:0.83rem;color:var(--adm-muted);margin:0;">No invitation or escrow payment activity recorded yet.</p>
            <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.8rem;">
                        <thead>
                            <tr>
                                <th>Event Description</th>
                                <th>Brand</th>
                                <th>Creator</th>
                                <th>Campaign</th>
                                <th>Amount</th>
                                <th>Payment Method</th>
                                <th>TX Reference</th>
                                <th>Timestamp</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($escMonitorEvents as $ev): ?>
                            <tr>
                                <td style="font-weight:700;color:var(--adm-navy);"><?= htmlspecialchars($ev['event_description']) ?></td>
                                <td><?= htmlspecialchars($ev['brand_name']) ?></td>
                                <td><?= htmlspecialchars($ev['creator_name']) ?></td>
                                <td><a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= (int)$ev['campaign_id'] ?>" style="font-weight:600;color:var(--adm-navy);text-decoration:underline;"><?= htmlspecialchars($ev['campaign_title']) ?></a></td>
                                <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR($ev['amount']) ?></td>
                                <td style="font-size:0.75rem;color:var(--adm-muted);"><?= htmlspecialchars($ev['payment_method']) ?></td>
                                <td style="font-family:'JetBrains Mono',monospace;font-size:0.74rem;"><?= htmlspecialchars($ev['tx_reference']) ?></td>
                                <td style="font-family:'JetBrains Mono',monospace;font-size:0.74rem;color:var(--adm-muted);"><?= !empty($ev['event_time']) ? date('M d, Y H:i', strtotime($ev['event_time'])) : '—' ?></td>
                                <td><span class="adm-pill <?= admStatusBadgeClass($ev['status']) ?>"><?= htmlspecialchars($ev['status']) ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Transaction History & Ledger Records -->
        <div class="adm-card">
            <div class="adm-card-head">
                <div>
                    <h3>Transaction History &amp; Ledger Records</h3>
                    <p>Immutable simulated escrow ledger with separate gross, platform commission, and creator payout tracking</p>
                </div>
            </div>

            <div class="adm-filter-bar">
                <input type="text" id="admEscrowSearchInput" value="<?= htmlspecialchars($escrowSearch) ?>" placeholder="Search reference, campaign, brand, or creator..." class="adm-input" style="flex: 1; min-width: 220px;" onkeydown="if(event.key==='Enter'){event.preventDefault();admFilterEscrow();}">
                <select id="admEscrowTypeSelect" onchange="admFilterEscrow()" class="adm-select" aria-label="Filter Transaction Type">
                    <option value="">All Transaction Types</option>
                    <option value="DEPOSIT_SIMULATED" <?= $escrowTypeFilter === 'DEPOSIT_SIMULATED' ? 'selected' : '' ?>>Escrow Hold (Deposit)</option>
                    <option value="RELEASE_SIMULATED" <?= $escrowTypeFilter === 'RELEASE_SIMULATED' ? 'selected' : '' ?>>Creator Payout (Release)</option>
                    <option value="REFUND_SIMULATED" <?= $escrowTypeFilter === 'REFUND_SIMULATED' ? 'selected' : '' ?>>Refund</option>
                    <option value="PAYMENT_INITIATED" <?= $escrowTypeFilter === 'PAYMENT_INITIATED' ? 'selected' : '' ?>>Payment Initiated</option>
                    <option value="PAYMENT_FAILED" <?= $escrowTypeFilter === 'PAYMENT_FAILED' ? 'selected' : '' ?>>Payment Failed</option>
                </select>
                <select id="admEscrowStatusSelect" onchange="admFilterEscrow()" class="adm-select" aria-label="Filter Ledger Statuses">
                    <option value="">All Ledger Statuses</option>
                    <option value="HELD" <?= $escrowStatusFilter === 'HELD' ? 'selected' : '' ?>>HELD</option>
                    <option value="INITIATED" <?= $escrowStatusFilter === 'INITIATED' ? 'selected' : '' ?>>INITIATED</option>
                    <option value="FAILED" <?= $escrowStatusFilter === 'FAILED' ? 'selected' : '' ?>>FAILED</option>
                    <option value="RELEASED" <?= $escrowStatusFilter === 'RELEASED' ? 'selected' : '' ?>>RELEASED</option>
                    <option value="REFUNDED" <?= $escrowStatusFilter === 'REFUNDED' ? 'selected' : '' ?>>REFUNDED</option>
                </select>
                <button type="button" onclick="admFilterEscrow()" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
                <?php if ($escrowStatusFilter || $escrowTypeFilter || $escrowSearch): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=<?= urlencode($finView) ?>" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
                <?php endif; ?>
            </div>
            <script>
            function admFilterEscrow() {
                var q = document.getElementById('admEscrowSearchInput').value.trim();
                var st = document.getElementById('admEscrowStatusSelect').value;
                var tp = document.getElementById('admEscrowTypeSelect').value;
                window.location.href = '<?= BASE_URL ?>/admin.php?tab=escrow&fin_view=<?= urlencode($finView) ?>&escrow_status=' + encodeURIComponent(st) + '&escrow_type=' + encodeURIComponent(tp) + '&escrow_search=' + encodeURIComponent(q);
            }
            </script>

            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size:0.8rem;">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Campaign &amp; Parties</th>
                            <th>Type</th>
                            <th>Gross Amount</th>
                            <th>Commission</th>
                            <th>Creator Payout</th>
                            <th>Status</th>
                            <th>Timestamp</th>
                            <th>Inspect</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($txPage['items'] as $tx):
                            $grossDisp = isset($tx['gross_amount']) ? (float)$tx['gross_amount'] : (float)$tx['amount'];
                            $commDisp = isset($tx['commission_amount']) ? (float)$tx['commission_amount'] : 0.0;
                            $payoutDisp = isset($tx['creator_payout']) ? (float)$tx['creator_payout'] : (float)$tx['amount'];
                            $receiptPayload = json_encode([
                                'Receipt Reference' => $tx['reference_code'] ?? 'ESC-2026',
                                'Transaction Type' => $tx['transaction_type'] ?? 'HOLD',
                                'Campaign' => $tx['campaign_title'] ?? ('Campaign #' . ($tx['campaign_id'] ?? '')),
                                'Brand' => $tx['brand_name'] ?? 'Brand',
                                'Creator' => $tx['creator_name'] ?? 'Escrow Reserve',
                                'Gross Amount' => formatINR($grossDisp),
                                'Platform Commission' => formatINR($commDisp) . ($commDisp > 0 && !empty($tx['commission_pct']) ? ' (' . number_format((float)$tx['commission_pct'], 1) . '%)' : ''),
                                'Creator Payout / Amount' => formatINR($payoutDisp),
                                'Ledger Status' => $tx['status'] ?? 'HELD',
                                'Timestamp' => date('M d, Y H:i:s', strtotime($tx['created_at'])),
                                'Ledger Notes' => $tx['notes'] ?? 'Recorded in CreatorTrust simulated escrow ledger.'
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                        ?>
                        <tr>
                            <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700; color: var(--adm-navy);"><?= htmlspecialchars($tx['reference_code'] ?? 'ESC-2026') ?></td>
                            <td>
                                <strong><?= htmlspecialchars($tx['campaign_title'] ?? ('Campaign #' . ($tx['campaign_id'] ?? ''))) ?></strong>
                                <div style="font-size:0.72rem;color:var(--adm-muted);"><?= htmlspecialchars($tx['brand_name'] ?? 'Brand') ?> &rarr; <?= htmlspecialchars($tx['creator_name'] ?? 'Escrow Reserve') ?></div>
                            </td>
                            <td><span class="adm-pill navy"><?= htmlspecialchars($tx['transaction_type'] ?? 'HOLD') ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;"><?= formatINR($grossDisp) ?></td>
                            <td style="font-family:'JetBrains Mono',monospace;color:<?= $commDisp > 0 ? 'var(--adm-green)' : 'var(--adm-muted)' ?>;"><?= $commDisp > 0 ? formatINR($commDisp) : '—' ?></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR($payoutDisp) ?></td>
                            <td><span class="adm-pill <?= admStatusBadgeClass($tx['status'] ?? 'HELD') ?>"><?= htmlspecialchars($tx['status'] ?? 'HELD') ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.74rem;color:var(--adm-muted);"><?= date('M d, H:i', strtotime($tx['created_at'])) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-xs" onclick="admShowRecordModal('Simulated Escrow Receipt', <?= htmlspecialchars($receiptPayload, ENT_QUOTES) ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($txPage['totalPages'] > 1): ?>
            <div class="adm-pagination">
                <span>Page <?= $txPage['page'] ?> of <?= $txPage['totalPages'] ?> (<?= $txPage['total'] ?> ledger records)</span>
                <div class="adm-page-btns">
                    <?php for ($p = 1; $p <= $txPage['totalPages']; $p++): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=escrow&amp;fin_view=<?= urlencode($finView) ?>&amp;escrow_status=<?= urlencode($escrowStatusFilter) ?>&amp;escrow_type=<?= urlencode($escrowTypeFilter) ?>&amp;escrow_search=<?= urlencode($escrowSearch) ?>&amp;page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $txPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php if (!empty($escRevMonths)): ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var ctxC = document.getElementById('chartAdminCommissionEscrow');
            if (!ctxC || typeof Chart === 'undefined') return;
            new Chart(ctxC.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: <?= json_encode(array_column($escRevMonths, 'month_label')) ?>,
                    datasets: [{
                        label: 'Platform Commission Earned (₹)',
                        data: <?= json_encode(array_map(fn($r) => (float)$r['net_commission'], $escRevMonths)) ?>,
                        backgroundColor: '#15803D',
                        borderRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'bottom' } },
                    scales: { y: { beginAtZero: true } }
                }
            });
        });
        </script>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- F2. PLATFORM EARNINGS & COMMISSION SUMMARY (Synchronized to Central Ledger) -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'revenue'):
        $revStats = PaymentGatewayService::getAdminPlatformRevenueStats();
        $tCfg = $revStats['tax_settings'];
        $revMonths = $revStats['revenue_by_month'] ?? [];
        $campCommRowsRev = $revStats['campaign_commissions'] ?? [];
        $commRateRev = (float)($tCfg['platform_fee_pct'] ?? 10.0);
        $revExampleSplit = PaymentGatewayService::calculateCampaignSplit(46000.0, $commRateRev);
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Platform Commission &amp; Earnings</h2>
                    <p>Synchronized commission analytics from the centralized simulated escrow ledger (<?= number_format($commRateRev, 1) ?>% default commission)</p>
                </div>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-btn adm-btn-outline adm-btn-sm">&larr; Full Finance Dashboard</a>
                <span class="adm-pill gold">Simulated Escrow Ledger</span>
            </div>
        </div>

        <div class="adm-kpi-grid-4">
            <div class="adm-kpi-card adm-fin-card-escrow">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Escrow Held</span><div class="adm-kpi-icon gold">₹</div></div>
                <div class="adm-kpi-val"><?= formatINR((float)$centralFinGlobal['escrow_held']) ?></div>
                <div class="adm-kpi-sub">Reserved from brand balances</div>
            </div>
            <div class="adm-kpi-card adm-fin-card-payouts">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Creator Payouts Released</span><div class="adm-kpi-icon green">✓</div></div>
                <div class="adm-kpi-val" style="color:var(--adm-green);"><?= formatINR((float)$centralFinGlobal['creator_payouts']) ?></div>
                <div class="adm-kpi-sub"><?= (int)$centralFinGlobal['released_count'] ?> successful releases</div>
            </div>
            <div class="adm-kpi-card adm-fin-card-earnings">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Platform Commission Earned</span><div class="adm-kpi-icon navy">%</div></div>
                <div class="adm-kpi-val" style="color:var(--adm-navy);"><?= formatINR((float)$centralFinGlobal['platform_earnings']) ?></div>
                <div class="adm-kpi-sub"><?= number_format($commRateRev, 1) ?>% fee &bull; Simulated GST Payable (excl.): <?= formatINR((float)($centralFinGlobal['total_gst_payable'] ?? 0)) ?></div>
            </div>
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Total Refunded</span><div class="adm-kpi-icon red">↺</div></div>
                <div class="adm-kpi-val"><?= formatINR((float)$centralFinGlobal['total_refunded']) ?></div>
                <div class="adm-kpi-sub"><?= (int)$centralFinGlobal['refunds_count'] ?> refunds &bull; Reversed fee: <?= formatINR((float)$centralFinGlobal['reversed_commission']) ?></div>
            </div>
        </div>

        <div class="adm-two-col">
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Monthly Platform Commission</h3>
                        <p>Commission earned on released creator payouts</p>
                    </div>
                </div>
                <?php if (empty($revMonths)): ?>
                    <div class="adm-empty" style="padding:28px;">
                        <h3>No Monthly Commission Recorded Yet</h3>
                        <p>Commission entries appear automatically when creator payouts release.</p>
                    </div>
                <?php else: ?>
                    <div class="adm-chart-box" style="margin-bottom:14px;"><canvas id="chartAdminRevenueMonthly"></canvas></div>
                    <div class="adm-table-wrap">
                        <table class="adm-table" style="font-size:0.78rem;">
                            <thead><tr><th>Month</th><th>Creator Payouts</th><th>Gross Commission</th><th>Reversed</th><th>Net Commission</th></tr></thead>
                            <tbody>
                                <?php foreach ($revMonths as $rm): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($rm['month_label']) ?></strong></td>
                                    <td style="font-family:monospace;"><?= formatINR((float)($rm['creator_payout'] ?? 0)) ?></td>
                                    <td style="font-family:monospace;"><?= formatINR((float)$rm['gross_commission']) ?></td>
                                    <td style="font-family:monospace;color:var(--adm-red);"><?= formatINR((float)$rm['reversed_commission']) ?></td>
                                    <td style="font-family:monospace;font-weight:800;color:var(--adm-green);"><?= formatINR((float)$rm['net_commission']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Configure Platform Service Fee, GST &amp; Tax Profile</h3>
                        <p>Applies to new escrow deposits only; completed transactions keep their original snapshot</p>
                    </div>
                </div>
                <?php $revTax12k = PaymentGatewayService::calculateFeeAndGstBreakdown(12000.0, $tCfg); ?>
                <form method="POST" action="" style="display:flex;flex-direction:column;gap:12px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_tax_settings">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div>
                            <label class="adm-label" for="admFeePctInput">Platform Service Fee (%)</label>
                            <input id="admFeePctInput" type="number" step="0.5" min="0" max="25" name="platform_fee_pct" value="<?= htmlspecialchars(number_format((float)($tCfg['platform_fee_pct'] ?? 5.0), 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                        </div>
                        <div>
                            <label class="adm-label" for="admGstPctInput">GST Rate on Fee (%)</label>
                            <input id="admGstPctInput" type="number" step="0.5" min="0" max="28" name="gst_rate_pct" value="<?= htmlspecialchars(number_format((float)($tCfg['gst_rate_pct'] ?? 18.0), 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div>
                            <label class="adm-label" for="admRevLegalName">Platform Legal / Business Name</label>
                            <input id="admRevLegalName" type="text" name="platform_legal_name" value="<?= htmlspecialchars((string)($tCfg['platform_legal_name'] ?? '')) ?>" placeholder="Leave blank if unconfigured" class="adm-input" style="width:100%;">
                        </div>
                        <div>
                            <label class="adm-label" for="admRevGstin">Registered GSTIN</label>
                            <input id="admRevGstin" type="text" name="gstin_number" value="<?= htmlspecialchars((string)($tCfg['gstin_number'] ?? '')) ?>" placeholder="Leave blank if unconfigured" class="adm-input" style="width:100%;font-family:monospace;">
                        </div>
                    </div>
                    <div>
                        <label class="adm-label" for="admRevBillingAddr">Billing Address</label>
                        <input id="admRevBillingAddr" type="text" name="platform_billing_address" value="<?= htmlspecialchars((string)($tCfg['platform_billing_address'] ?? '')) ?>" placeholder="Leave blank if unconfigured" class="adm-input" style="width:100%;">
                    </div>
                    <div class="adm-surface-subtle" style="font-size:0.78rem;color:var(--adm-muted);padding:12px;border-radius:8px;border:1px solid var(--adm-border);">
                        <strong>Preview on ₹12,000 Escrow (<span id="revPreviewRates"><?= number_format((float)$revTax12k['platform_fee_pct'], 1) ?>% Fee + <?= number_format((float)$revTax12k['gst_rate_pct'], 1) ?>% GST</span>):</strong>
                        Creator Escrow: <strong><?= $revTax12k['collaboration_formatted'] ?></strong> &bull;
                        Fee: <strong id="revPreviewFee" style="color:var(--adm-green);"><?= $revTax12k['platform_fee_formatted'] ?></strong> &bull;
                        GST: <strong id="revPreviewGst"><?= $revTax12k['gst_formatted'] ?></strong> &bull;
                        Brand Payable: <strong id="revPreviewTotal"><?= $revTax12k['total_payable_formatted'] ?></strong>
                    </div>
                    <div style="display:flex;justify-content:flex-end;">
                        <button type="submit" class="adm-btn adm-btn-gold">Save Fee &amp; GST Configuration</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-card-head">
                <div>
                    <h3>Campaign-Wise Commission &amp; Payout Breakdown (<?= count($campCommRowsRev) ?>)</h3>
                    <p>Synchronized directly with Transaction History and Escrow Payouts</p>
                </div>
            </div>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size:0.78rem;">
                    <thead><tr><th>Campaign &amp; Parties</th><th>Gross Budget</th><th>Commission</th><th>Creator Payout</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php if (empty($campCommRowsRev)): ?>
                        <tr><td colspan="5" style="text-align:center;color:var(--adm-muted);padding:20px;">No payout transactions recorded yet.</td></tr>
                        <?php else: foreach ($campCommRowsRev as $cc): ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars((string)$cc['campaign_title']) ?></strong>
                                <div style="font-size:0.72rem;color:var(--adm-muted);"><?= htmlspecialchars((string)$cc['brand_name']) ?> &rarr; <?= htmlspecialchars((string)$cc['creator_name']) ?></div>
                            </td>
                            <td style="font-family:monospace;"><?= formatINR((float)$cc['gross_budget']) ?></td>
                            <td style="font-family:monospace;color:var(--adm-green);font-weight:700;"><?= formatINR((float)$cc['commission_earned']) ?> <span style="font-size:0.71rem;color:var(--adm-muted);">(<?= number_format((float)$cc['commission_pct'], 1) ?>%)</span></td>
                            <td style="font-family:monospace;font-weight:800;"><?= formatINR((float)$cc['creator_payout']) ?></td>
                            <td><span class="adm-pill <?= admStatusBadgeClass((string)$cc['campaign_status']) ?>"><?= htmlspecialchars((string)$cc['campaign_status']) ?></span></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if (!empty($revMonths)): ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var ctxRev = document.getElementById('chartAdminRevenueMonthly');
            if (!ctxRev || typeof Chart === 'undefined') return;
            var labels = <?= json_encode(array_column($revMonths, 'month_label')) ?>;
            var commData = <?= json_encode(array_map(fn($r) => (float)$r['net_commission'], $revMonths)) ?>;
            new Chart(ctxRev.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'Platform Commission Earned (₹)', data: commData, backgroundColor: '#15803D', borderRadius: 6 }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'bottom' } },
                    scales: { y: { beginAtZero: true } }
                }
            });
        });
        </script>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- G. REFUND MANAGEMENT -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'refunds'):
        $totalRefundedSum = array_sum(array_map(fn($t) => (float)$t['amount'], $refundTransactions));
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Refund Management &amp; Brand Reimbursement</h2>
                    <p>Review refund-eligible campaigns and approve or decline simulated escrow refunds</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px;">
                <span class="adm-pill amber"><?= count($pendingRefundCandidates) ?> Eligible / Under Review</span>
                <span class="adm-pill green"><?= formatINR($totalRefundedSum) ?> Refunded</span>
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-card-head">
                <div>
                    <h3>Active Refund Review Queue</h3>
                    <p>Campaigns currently held or flagged for admin review where brand refund may apply</p>
                </div>
            </div>

            <?php if (empty($pendingRefundCandidates)): ?>
                <div class="adm-empty">
                    <h3>No Pending Refund Requests</h3>
                    <p>All held escrow contracts are progressing normally with zero refund requests queued.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Campaign</th>
                            <th>Brand Sponsor</th>
                            <th>Escrow Amount</th>
                            <th>Current State</th>
                            <th>Reason / Admin Notes</th>
                            <th>Refund Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingRefundCandidates as $prc): ?>
                        <tr>
                            <td>
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= (int)$prc['id'] ?>" style="font-weight: 700; color: var(--adm-navy); text-decoration: underline;">
                                    <?= htmlspecialchars($prc['title']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($prc['brand_name'] ?? 'Brand') ?></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($prc['budget']) ?></td>
                            <td><span class="adm-pill <?= admStatusBadgeClass($prc['status']) ?>"><?= htmlspecialchars(str_replace('_', ' ', $prc['status'])) ?></span></td>
                            <td style="font-size: 0.8rem; color: var(--adm-muted); max-width: 240px;">
                                <?= htmlspecialchars($prc['admin_notes'] ?: 'Held in active contract / review required') ?>
                            </td>
                            <td>
                                <?php
                                $refModalPayload = json_encode([
                                    'Campaign' => $prc['title'] ?? '',
                                    'Brand Sponsor' => $prc['brand_name'] ?? 'Brand',
                                    'Creator' => $prc['creator_name'] ?? 'Unassigned',
                                    'Escrow Amount' => formatINR($prc['budget']),
                                    'Current State' => str_replace('_', ' ', $prc['status']),
                                    'Escrow Ref' => 'ESC-2026-' . str_pad((string)$prc['id'], 6, '0', STR_PAD_LEFT),
                                    'Admin / Reason Notes' => $prc['admin_notes'] ?: 'Held in active contract / review required'
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                ?>
                                <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                    <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admShowRecordModal('Refund Request Details', <?= htmlspecialchars($refModalPayload, ENT_QUOTES) ?>)">View Request</button>
                                    <button type="button" class="adm-btn adm-btn-gold adm-btn-sm" onclick="admOpenRefundModal(<?= (int)$prc['id'] ?>, <?= htmlspecialchars(json_encode($prc['title'] ?? ''), ENT_QUOTES) ?>, 'approve_refund')">Approve Refund</button>
                                    <button type="button" class="adm-btn adm-btn-danger adm-btn-sm" onclick="admOpenRefundModal(<?= (int)$prc['id'] ?>, <?= htmlspecialchars(json_encode($prc['title'] ?? ''), ENT_QUOTES) ?>, 'reject_refund')">Reject Refund</button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="adm-card">
            <div class="adm-card-head">
                <div>
                    <h3>Processed Refund History</h3>
                    <p>Completed REFUND_SIMULATED ledger records stored in MySQL</p>
                </div>
            </div>
            <?php if (empty($refundTransactions)): ?>
                <div class="adm-empty">
                    <h3>No Processed Refunds Recorded</h3>
                    <p>Approved simulated refunds will appear here with reference codes and timestamps.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead><tr><th>Ref Code</th><th>Campaign</th><th>Brand</th><th>Amount</th><th>Notes</th><th>Processed</th></tr></thead>
                    <tbody>
                        <?php foreach ($refundTransactions as $rt): ?>
                        <tr>
                            <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= htmlspecialchars($rt['reference_code'] ?? '') ?></td>
                            <td><?= htmlspecialchars($rt['campaign_title'] ?? '') ?></td>
                            <td><?= htmlspecialchars($rt['brand_name'] ?? '') ?></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($rt['amount']) ?></td>
                            <td style="font-size: 0.8rem; color: var(--adm-muted);"><?= htmlspecialchars($rt['notes'] ?? '') ?></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.76rem;"><?= date('M d, Y H:i', strtotime($rt['created_at'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- H. DISPUTE MANAGEMENT -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'disputes'): ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Dispute Mediation Console</h2>
                    <p>Review brand and creator claims, verify submitted URLs, and issue escrow rulings</p>
                </div>
            </div>
            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                <a href="<?= BASE_URL ?>/admin.php?tab=disputes&disp_sub=all" class="adm-btn adm-btn-outline adm-btn-sm <?= $dispSub === 'all' ? 'active' : '' ?>">All Cases (<?= count($disputes) ?>)</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=disputes&disp_sub=open" class="adm-btn adm-btn-outline adm-btn-sm <?= $dispSub === 'open' ? 'active' : '' ?>">Open (<?= $openDisputesCount ?>)</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=disputes&disp_sub=resolved" class="adm-btn adm-btn-outline adm-btn-sm <?= $dispSub === 'resolved' ? 'active' : '' ?>">Resolved (<?= count($disputes) - $openDisputesCount ?>)</a>
            </div>
        </div>

        <div class="adm-card">
            <?php if (empty($disputes)): ?>
                <div class="adm-empty">
                    <h3>No Dispute Cases Recorded</h3>
                    <p>All brand-creator campaigns and simulated escrow releases are operating without disagreements.</p>
                </div>
            <?php else: ?>
                <?php if ($activeCase):
                    $isCaseOpen = in_array($activeCase['status'], ['OPEN', 'UNDER_REVIEW'], true);
                    $caseYtThumb = admExtractYoutubeThumb($activeCase['content_url'] ?? '');
                    $caseLogs = DemoDataService::getVerificationLogs((int)$activeCase['campaign_id']);
                    $caseEvidenceJson = json_encode([
                        'Case Reference' => '#CT-DSP-' . str_pad((string)$activeCase['id'], 3, '0', STR_PAD_LEFT),
                        'Campaign' => $activeCase['campaign_title'] ?? '',
                        'Deliverable URL' => $activeCase['content_url'] ?? 'Not submitted',
                        'Latest Probe Status' => $caseLogs[0]['status'] ?? 'No probes logged',
                        'Latest HTTP Status' => $caseLogs[0]['http_status_code'] ?? '—',
                        'Latest IP Resolved' => $caseLogs[0]['ip_resolved'] ?? '—',
                        'Raw Probe Headers' => $caseLogs[0]['raw_headers'] ?? 'No raw HTTP headers captured in MySQL.'
                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                ?>
                <div class="adm-case-box" id="case-details">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap;">
                        <div>
                            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 6px;">
                                <span class="adm-pill <?= admStatusBadgeClass($activeCase['status']) ?>"><?= htmlspecialchars(str_replace('_', ' ', $activeCase['status'])) ?></span>
                                <span style="font-family: 'JetBrains Mono', monospace; font-size: 0.8rem; color: var(--adm-muted);">
                                    Case #CT-DSP-<?= str_pad((string)$activeCase['id'], 3, '0', STR_PAD_LEFT) ?>
                                </span>
                            </div>
                            <h3 style="font-size: 1.2rem; font-weight: 800; color: var(--adm-navy); margin-bottom: 4px;"><?= htmlspecialchars($activeCase['reason']) ?></h3>
                            <div style="font-size: 0.82rem; color: var(--adm-muted);">
                                Raised by <strong><?= htmlspecialchars($activeCase['raised_by_name'] ?? 'User') ?></strong> (<?= ucfirst($activeCase['raised_by_role'] ?? 'party') ?>)
                                against <strong><?= htmlspecialchars($activeCase['against_user_name'] ?? 'User') ?></strong>
                                &bull; <?= date('M d, Y H:i', strtotime($activeCase['created_at'])) ?>
                            </div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 0.72rem; font-weight: 700; color: var(--adm-muted); text-transform: uppercase;">Disputed Escrow</div>
                            <div style="font-size: 1.4rem; font-weight: 800; color: var(--adm-navy); font-family: 'JetBrains Mono', monospace;"><?= formatINR($activeCase['budget']) ?></div>
                        </div>
                    </div>

                    <div class="adm-case-grid">
                        <div class="adm-case-panel">
                            <div style="font-size: 0.74rem; font-weight: 700; color: var(--adm-navy); text-transform: uppercase; margin-bottom: 8px;">Claim Explanation &amp; Submitted Evidence</div>
                            <p style="font-size: 0.86rem; color: var(--adm-text); margin-bottom: 12px; line-height: 1.55;">
                                <?= htmlspecialchars($activeCase['details']) ?>
                            </p>
                            <div style="display: flex; gap: 12px; align-items: center; background: var(--adm-bg); padding: 10px; border-radius: 8px; border: 1px solid var(--adm-border);">
                                <?php if ($caseYtThumb): ?>
                                    <img src="<?= htmlspecialchars($caseYtThumb) ?>" alt="YouTube Deliverable Thumbnail" style="width: 96px; height: 64px; object-fit: cover; border-radius: 6px; flex-shrink: 0;">
                                <?php else: ?>
                                    <div style="width: 72px; height: 56px; border-radius: 6px; background: var(--adm-navy); color: var(--adm-gold); font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 0.72rem; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">URL</div>
                                <?php endif; ?>
                                <div style="overflow: hidden; flex: 1;">
                                    <div style="font-size: 0.72rem; font-weight: 700; color: var(--adm-muted); text-transform: uppercase;">Submitted Deliverable</div>
                                    <?php if (!empty($activeCase['content_url'])): ?>
                                        <a href="<?= htmlspecialchars($activeCase['content_url']) ?>" target="_blank" rel="noopener noreferrer" style="font-size: 0.78rem; font-family: 'JetBrains Mono', monospace; color: var(--adm-navy); text-decoration: underline; word-break: break-all;">
                                            <?= htmlspecialchars($activeCase['content_url']) ?>
                                        </a>
                                    <?php else: ?>
                                        <div style="font-size: 0.8rem; color: var(--adm-muted); font-style: italic;">No live URL submitted yet.</div>
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$activeCase['campaign_id'] ?>)">Review Evidence</button>
                            </div>
                        </div>

                        <div class="adm-case-panel">
                            <div style="font-size: 0.74rem; font-weight: 700; color: var(--adm-navy); text-transform: uppercase; margin-bottom: 8px;">Campaign Parties &amp; Verification History</div>
                            <div style="margin-bottom: 10px;">
                                <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= (int)$activeCase['campaign_id'] ?>" style="font-weight: 700; color: var(--adm-navy); text-decoration: underline;">
                                    <?= htmlspecialchars($activeCase['campaign_title']) ?>
                                </a>
                                <div style="font-size: 0.78rem; color: var(--adm-muted);">
                                    Brand: <strong><?= htmlspecialchars($activeCase['brand_name'] ?? 'Brand') ?></strong> &bull;
                                    Creator: <strong><?= htmlspecialchars($activeCase['creator_name'] ?? 'Creator') ?></strong>
                                </div>
                            </div>
                            <div style="font-size: 0.76rem; color: var(--adm-muted); margin-bottom: 8px;">
                                Escrow Ref: <strong style="font-family: 'JetBrains Mono', monospace; color: var(--adm-navy);"><?= htmlspecialchars($activeCase['escrow_reference'] ?? ('ESC-2026-' . str_pad((string)$activeCase['campaign_id'], 6, '0', STR_PAD_LEFT))) ?></strong>
                            </div>
                            <div style="font-size: 0.76rem; color: var(--adm-text); background: var(--adm-bg); padding: 8px 10px; border-radius: 6px;">
                                <strong>Verification History:</strong> <?= count($caseLogs) ?> check(s) logged
                                <?php if (!empty($caseLogs)): ?>
                                    &bull; Latest: <span class="adm-pill <?= admStatusBadgeClass($caseLogs[0]['status']) ?>"><?= htmlspecialchars($caseLogs[0]['status']) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if ($isCaseOpen): ?>
                    <form id="admDisputeResolveForm" method="POST" action="" style="background: var(--adm-white); border: 1px solid var(--adm-border); border-radius: 10px; padding: 16px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="resolve_dispute">
                        <input type="hidden" name="dispute_id" value="<?= (int)$activeCase['id'] ?>">
                        <input type="hidden" name="resolution" id="admDisputeResolutionInput" value="">
                        <div style="font-size: 0.82rem; font-weight: 700; color: var(--adm-navy); margin-bottom: 8px;">Admin Notes &amp; Binding Ruling:</div>
                        <input type="text" id="admDisputeNotesInput" name="notes" placeholder="Enter administrative mediation rationale and evidence summary..." required class="adm-input" style="width: 100%; margin-bottom: 12px;">
                        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                            <button type="button" class="adm-btn adm-btn-gold adm-btn-sm" onclick="admOpenConfirmModal({formId:'admDisputeResolveForm',title:'Release Escrow to Creator',campaignName:<?= htmlspecialchars(json_encode((string)($activeCase['campaign_title'] ?? 'Campaign')), ENT_QUOTES) ?>,amountFormatted:<?= htmlspecialchars(json_encode(formatINR((float)$activeCase['budget'])), ENT_QUOTES) ?>,message:'Release simulated escrow payout to the creator and close this dispute.',confirmLabel:'Release to Creator',confirmClass:'adm-btn adm-btn-gold adm-btn-sm',beforeSubmit:function(){if(!document.getElementById('admDisputeNotesInput').value.trim()){admShowToast('Please enter mediation notes first.','error');return false;}document.getElementById('admDisputeResolutionInput').value='RESOLVED_CREATOR';return true;}})">
                                Release to Creator (<?= formatINR($activeCase['budget']) ?>)
                            </button>
                            <button type="button" class="adm-btn adm-btn-danger adm-btn-sm" onclick="admOpenConfirmModal({formId:'admDisputeResolveForm',title:'Refund Escrow to Brand',campaignName:<?= htmlspecialchars(json_encode((string)($activeCase['campaign_title'] ?? 'Campaign')), ENT_QUOTES) ?>,amountFormatted:<?= htmlspecialchars(json_encode(formatINR((float)$activeCase['budget'])), ENT_QUOTES) ?>,message:'Refund remaining simulated escrow balance back to the Brand Sponsor and close this dispute.',confirmLabel:'Confirm Refund',confirmClass:'adm-btn adm-btn-danger adm-btn-sm',beforeSubmit:function(){if(!document.getElementById('admDisputeNotesInput').value.trim()){admShowToast('Please enter mediation notes first.','error');return false;}document.getElementById('admDisputeResolutionInput').value='RESOLVED_BRAND';return true;}})">
                                Refund Brand (<?= formatINR($activeCase['budget']) ?>)
                            </button>
                            <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenConfirmModal({formId:'admDisputeResolveForm',title:'Dismiss Dispute Claim',campaignName:<?= htmlspecialchars(json_encode((string)($activeCase['campaign_title'] ?? 'Campaign')), ENT_QUOTES) ?>,amountFormatted:null,message:'Dismiss this dispute claim and record your mediation rationale.',confirmLabel:'Dismiss Claim',confirmClass:'adm-btn adm-btn-outline adm-btn-sm',beforeSubmit:function(){if(!document.getElementById('admDisputeNotesInput').value.trim()){admShowToast('Please enter mediation notes first.','error');return false;}document.getElementById('admDisputeResolutionInput').value='DISMISSED';return true;}})">
                                Dismiss Claim
                            </button>
                        </div>
                    </form>
                    <?php else: ?>
                    <div class="adm-flash success" style="margin-bottom: 0;">
                        <span>
                            <strong>Case Settled (<?= htmlspecialchars(str_replace('_', ' ', $activeCase['status'])) ?>):</strong>
                            <?= htmlspecialchars($activeCase['resolution_notes'] ?? 'No notes recorded.') ?>
                            <?php if (!empty($activeCase['resolved_by_name']) || !empty($activeCase['resolved_at'])): ?>
                                <span style="font-size: 0.78rem; color: var(--adm-muted); margin-left: 6px;">
                                    &mdash; <?= htmlspecialchars($activeCase['resolved_by_name'] ?? 'Admin') ?><?= !empty($activeCase['resolved_at']) ? ' on ' . date('M d, Y H:i', strtotime($activeCase['resolved_at'])) : '' ?>
                                </span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <h3 style="font-size: 1rem; font-weight: 700; color: var(--adm-navy); margin-bottom: 12px;">Registered Disputes &amp; Disagreements (<?= count($filteredDisputes) ?>)</h3>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr><th>Case ID</th><th>Campaign</th><th>Brand</th><th>Creator</th><th>Amount</th><th>Reason</th><th>Status</th><th>Date</th><th>Action</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($filteredDisputes as $disp):
                                $isSelected = ($activeCase && (int)$disp['id'] === (int)$activeCase['id']);
                                $dispModal = json_encode([
                                    'Case ID' => '#CT-DSP-' . str_pad((string)$disp['id'], 3, '0', STR_PAD_LEFT),
                                    'Campaign' => $disp['campaign_title'] ?? '',
                                    'Brand' => $disp['brand_name'] ?? 'Brand',
                                    'Creator' => $disp['creator_name'] ?? 'Creator',
                                    'Disputed Escrow' => formatINR($disp['budget'] ?? 0),
                                    'Reason' => $disp['reason'] ?? '',
                                    'Complaint Details' => $disp['details'] ?? '',
                                    'Status' => str_replace('_', ' ', $disp['status'] ?? ''),
                                    'Resolution Remarks' => $disp['resolution_notes'] ?? 'Pending mediation',
                                    'Resolved Timestamp' => !empty($disp['resolved_at']) ? date('M d, Y H:i', strtotime($disp['resolved_at'])) : 'Open',
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                            ?>
                            <tr class="<?= $isSelected ? 'row-active' : '' ?>">
                                <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;">#CT-DSP-<?= str_pad((string)$disp['id'], 3, '0', STR_PAD_LEFT) ?></td>
                                <td><?= htmlspecialchars($disp['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($disp['brand_name'] ?? 'Brand') ?></td>
                                <td><?= htmlspecialchars($disp['creator_name'] ?? 'Creator') ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($disp['budget']) ?></td>
                                <td style="max-width: 190px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?= htmlspecialchars($disp['reason']) ?></td>
                                <td><span class="adm-pill <?= admStatusBadgeClass($disp['status']) ?>"><?= htmlspecialchars(str_replace('_', ' ', $disp['status'])) ?></span></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.76rem;"><?= date('M d, Y', strtotime($disp['created_at'])) ?></td>
                                <td>
                                    <div style="display: flex; gap: 5px; flex-wrap: wrap;">
                                        <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admShowRecordModal('Dispute Complaint Summary', <?= htmlspecialchars($dispModal, ENT_QUOTES) ?>)">View Dispute</button>
                                        <a href="<?= BASE_URL ?>/admin.php?tab=disputes&disp_sub=<?= urlencode($dispSub) ?>&case_id=<?= (int)$disp['id'] ?>#case-details" class="adm-btn adm-btn-sm <?= $isSelected ? 'adm-btn-gold' : 'adm-btn-outline' ?>">
                                            <?= $isSelected ? 'Reviewing' : 'Review Case' ?>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- I. REPORTS & ANALYTICS (With CSV Exports) -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'reports'):
        $dateQuerySuffix = ($dateFrom !== '' ? '&date_from=' . urlencode($dateFrom) : '') . ($dateTo !== '' ? '&date_to=' . urlencode($dateTo) : '');
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Platform Reports &amp; Analytics</h2>
                    <p>Date-filtered creator earnings, brand expenditure, and exportable CSV datasets</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <a href="<?= BASE_URL ?>/admin.php?tab=reports&export=campaigns<?= $dateQuerySuffix ?>" class="adm-btn adm-btn-gold adm-btn-sm">Export Campaigns CSV</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=reports&export=escrow<?= $dateQuerySuffix ?>" class="adm-btn adm-btn-outline adm-btn-sm">Escrow CSV</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=reports&export=refunds<?= $dateQuerySuffix ?>" class="adm-btn adm-btn-outline adm-btn-sm">Refunds CSV</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=reports&export=disputes<?= $dateQuerySuffix ?>" class="adm-btn adm-btn-outline adm-btn-sm">Disputes CSV</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=reports&export=users<?= $dateQuerySuffix ?>" class="adm-btn adm-btn-outline adm-btn-sm">Users CSV</a>
            </div>
        </div>

        <div class="adm-card">
            <form method="GET" action="" class="adm-filter-bar" style="margin-bottom: 0;">
                <input type="hidden" name="tab" value="reports">
                <label style="font-size: 0.8rem; font-weight: 700; color: var(--adm-navy);">Date Range:</label>
                <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" class="adm-input" aria-label="From Date">
                <span style="font-size: 0.8rem; color: var(--adm-muted);">to</span>
                <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" class="adm-input" aria-label="To Date">
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Apply Filter</button>
                <?php if ($dateFrom !== '' || $dateTo !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=reports" class="adm-btn adm-btn-outline adm-btn-sm">Clear Dates</a>
                <?php endif; ?>
            </form>
        </div>

        <?php
            $centralReports = ($dateFrom !== '' || $dateTo !== '')
                ? DemoDataService::getCentralizedFinanceLedger($dateFrom ?: null, $dateTo ?: null)
                : $centralFinGlobal;
            $repEscAmounts = $chartsData['escrow_overview']['amounts'] ?? [$centralReports['escrow_held'], $centralReports['creator_payouts'], $centralReports['total_refunded']];
            $repVerCounts = $chartsData['verification_status']['counts'] ?? [0, 0, 0];
            $repCampCreated = array_sum($chartsData['monthly_campaigns']['created'] ?? [0]);
            $repVerTotal = array_sum($repVerCounts);
            $repVerRate = $repVerTotal > 0 ? round(($repVerCounts[0] / $repVerTotal) * 100) : 0;
        ?>
        <section class="adm-kpi-grid-4">
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Escrow Held (Sim)</span><div class="adm-kpi-icon">#</div></div>
                <div class="adm-kpi-val"><?= formatINR((float)$centralReports['escrow_held']) ?></div>
                <div class="adm-kpi-sub"><?= (int)$repCampCreated ?> campaigns &bull; <?= $repVerRate ?>% checks passed</div>
            </div>
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Creator Payouts Released</span><div class="adm-kpi-icon green">✓</div></div>
                <div class="adm-kpi-val" style="color:var(--adm-green);"><?= formatINR((float)$centralReports['creator_payouts']) ?></div>
                <div class="adm-kpi-sub"><?= (int)$centralReports['released_count'] ?> eligible payout releases</div>
            </div>
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Platform Commission Earned</span><div class="adm-kpi-icon gold">₹</div></div>
                <div class="adm-kpi-val"><?= formatINR((float)$centralReports['platform_earnings']) ?></div>
                <div class="adm-kpi-sub"><?= number_format((float)$centralReports['commission_pct'], 1) ?>% commission on payouts</div>
            </div>
            <div class="adm-kpi-card">
                <div class="adm-kpi-top"><span class="adm-kpi-title">Total Refunded (Sim)</span><div class="adm-kpi-icon red">₹</div></div>
                <div class="adm-kpi-val"><?= formatINR((float)$centralReports['total_refunded']) ?></div>
                <div class="adm-kpi-sub">Returned to brand sponsors</div>
            </div>
        </section>

        <section class="adm-two-col">
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Creator Earnings Report</h3>
                        <p>Settled earnings and simulated wallet balances per creator</p>
                    </div>
                </div>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead><tr><th>Creator</th><th>Platform</th><th>Settled Deals</th><th>Campaign Earnings</th><th>Wallet Balance</th></tr></thead>
                        <tbody>
                            <?php foreach ($analyticsData['creators'] ?? [] as $cr): ?>
                            <tr>
                                <td>
                                    <div class="adm-user-cell">
                                        <img src="<?= htmlspecialchars(admAvatarUrl($cr)) ?>" alt="Creator" class="adm-avatar">
                                        <div>
                                            <div style="font-weight: 700;"><?= htmlspecialchars($cr['name']) ?></div>
                                            <div style="font-size: 0.74rem; color: var(--adm-muted);"><?= htmlspecialchars($cr['handle'] ?? '') ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td><?= ucfirst(htmlspecialchars($cr['platform'] ?? 'Multi')) ?></td>
                                <td style="font-weight: 700;"><?= (int)$cr['settled_count'] ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($cr['earned_total']) ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; color: var(--adm-green); font-weight: 700;"><?= formatINR($cr['simulated_balance']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Brand Expenditure Report</h3>
                        <p>Total committed sponsorship spend and settled payouts by brand</p>
                    </div>
                </div>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead><tr><th>Brand Sponsor</th><th>Campaigns</th><th>Committed Volume</th><th>Settled Spend</th></tr></thead>
                        <tbody>
                            <?php foreach ($analyticsData['brands'] ?? [] as $br): ?>
                            <tr>
                                <td>
                                    <div class="adm-user-cell">
                                        <img src="<?= htmlspecialchars(admAvatarUrl($br)) ?>" alt="Brand" class="adm-avatar">
                                        <div>
                                            <div style="font-weight: 700;"><?= htmlspecialchars($br['name']) ?></div>
                                            <div style="font-size: 0.74rem; color: var(--adm-muted);"><?= htmlspecialchars($br['handle'] ?? '') ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td style="font-weight: 700;"><?= (int)$br['total_campaigns'] ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; font-weight: 700;"><?= formatINR($br['total_committed']) ?></td>
                                <td style="font-family: 'JetBrains Mono', monospace; color: var(--adm-navy); font-weight: 700;"><?= formatINR($br['total_settled']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="adm-charts-grid">
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Platform Growth</h3><p>Monthly Brand vs Creator registrations</p></div></div>
                <div class="adm-chart-box"><canvas id="chartPlatformGrowth"></canvas></div>
            </div>
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Collaboration Distribution</h3><p>Active lifecycle stage breakdown</p></div></div>
                <div class="adm-chart-box"><canvas id="chartCollabDistribution"></canvas></div>
            </div>
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Monthly Campaign Activity</h3><p>Campaigns created vs settled within selected dates</p></div></div>
                <div class="adm-chart-box"><canvas id="chartMonthlyCampaigns"></canvas></div>
            </div>
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Escrow &amp; Payment Distribution</h3><p>Simulated Held vs Released vs Refunded vs Fees (GST: <?= formatINR($centralReports['total_gst_payable']) ?>)</p></div></div>
                <div class="adm-chart-box"><canvas id="chartReportEscrow"></canvas></div>
            </div>
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Verification Outcomes</h3><p>Verified vs pending vs failed probe checks</p></div></div>
                <div class="adm-chart-box"><canvas id="chartReportVerification"></canvas></div>
            </div>
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Refund &amp; Dispute Statistics</h3><p>Monthly refunds &amp; dispute mediation statuses</p></div></div>
                <div class="adm-chart-box"><canvas id="chartReportDisputes"></canvas></div>
            </div>
        </section>
        <?php if (!empty($chartsData['monthly_refunds']['labels'])): ?>
        <div class="adm-card">
            <div class="adm-card-head"><div><h3>Monthly Refund Trend (Simulated INR)</h3><p>Refund totals processed over selected range</p></div></div>
            <div class="adm-chart-box"><canvas id="chartReportRefunds"></canvas></div>
        </div>
        <?php endif; ?>

        <?php
            $repEntityFilter = isset($_GET['rep_entity']) && in_array($_GET['rep_entity'], ['campaign', 'brand'], true) ? $_GET['rep_entity'] : null;
            $repStatusFilter = isset($_GET['rep_status']) && in_array(strtoupper($_GET['rep_status']), ['OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'], true) ? strtoupper($_GET['rep_status']) : null;
            $submittedReports = DemoDataService::getAdminReportsList($repEntityFilter, $repStatusFilter);
        ?>
        <div class="adm-card" id="admSubmittedReports" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Submitted Campaign &amp; Brand Reports (<?= count($submittedReports) ?>)</h3>
                    <p>Governance reports submitted from Campaign Details and Brand Profiles &mdash; reporting preserves accounts until explicitly reviewed</p>
                </div>
                <form method="GET" action="" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <input type="hidden" name="tab" value="reports">
                    <?php if ($dateFrom !== ''): ?><input type="hidden" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>"><?php endif; ?>
                    <?php if ($dateTo !== ''): ?><input type="hidden" name="date_to" value="<?= htmlspecialchars($dateTo) ?>"><?php endif; ?>
                    <select name="rep_entity" class="adm-select" style="font-size:0.78rem;">
                        <option value="">All Entities</option>
                        <option value="campaign" <?= $repEntityFilter === 'campaign' ? 'selected' : '' ?>>Campaigns Only</option>
                        <option value="brand" <?= $repEntityFilter === 'brand' ? 'selected' : '' ?>>Brands Only</option>
                    </select>
                    <select name="rep_status" class="adm-select" style="font-size:0.78rem;">
                        <option value="">All Review Statuses</option>
                        <?php foreach (['OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'] as $rst): ?>
                            <option value="<?= $rst ?>" <?= $repStatusFilter === $rst ? 'selected' : '' ?>><?= str_replace('_', ' ', $rst) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="adm-btn adm-btn-gold adm-btn-xs">Filter Reports</button>
                </form>
            </div>
            <?php if (empty($submittedReports)): ?>
                <div class="adm-empty" style="padding:26px;">
                    <h3>No Reports Submitted</h3>
                    <p>Reports filed via Report Campaign or Report Brand will appear here with review tracking and audit links.</p>
                </div>
            <?php else: ?>
                <div class="adm-table-wrap">
                    <table id="admReportsTable" class="adm-table" style="font-size:0.8rem;">
                        <thead>
                            <tr>
                                <th>Report ID</th>
                                <th>Entity Type</th>
                                <th>Reported Target</th>
                                <th>Reason &amp; Explanation</th>
                                <th>Submitted By &amp; Date</th>
                                <th>Review Status</th>
                                <th>Update Review</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($submittedReports as $sr):
                                $srId = (int)$sr['id'];
                                $srType = strtolower((string)($sr['entity_type'] ?? 'campaign'));
                                $srTargetUrl = $srType === 'campaign'
                                    ? (BASE_URL . '/admin.php?tab=campaigns&view_campaign_id=' . (int)$sr['campaign_id'])
                                    : (BASE_URL . '/admin.php?tab=campaigns&view_brand_id=' . (int)$sr['brand_user_id']);
                                $srTargetTitle = $srType === 'campaign'
                                    ? ((string)($sr['campaign_title'] ?? ('Campaign #' . (int)$sr['campaign_id'])))
                                    : ((string)($sr['brand_name'] ?? ('Brand #' . (int)$sr['brand_user_id'])));
                                $srStatus = strtoupper((string)($sr['review_status'] ?? 'OPEN'));
                            ?>
                            <tr>
                                <td style="font-family:'JetBrains Mono',monospace;font-weight:700;">#RPT-<?= str_pad((string)$srId, 3, '0', STR_PAD_LEFT) ?></td>
                                <td><span class="adm-pill <?= $srType === 'campaign' ? 'navy' : 'gold' ?>"><?= strtoupper($srType) ?></span></td>
                                <td style="min-width:170px;">
                                    <a href="<?= htmlspecialchars($srTargetUrl) ?>" class="adm-camp-brand-link"><?= htmlspecialchars($srTargetTitle) ?></a>
                                    <?php if ($srType === 'campaign' && !empty($sr['brand_name'])): ?>
                                        <div class="adm-camp-subval">by <?= htmlspecialchars((string)$sr['brand_name']) ?></div>
                                    <?php elseif (!empty($sr['brand_email'])): ?>
                                        <div class="adm-camp-subval"><?= htmlspecialchars((string)$sr['brand_email']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="max-width:280px;">
                                    <div style="font-weight:700;"><?= htmlspecialchars((string)$sr['reason']) ?></div>
                                    <?php if (!empty($sr['explanation'])): ?>
                                        <div class="adm-camp-subval" style="white-space:normal;"><?= htmlspecialchars((string)$sr['explanation']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($sr['evidence_file'])): ?>
                                        <div style="margin-top:4px;">
                                            <a href="<?= BASE_URL ?>/admin.php?tab=reports&report_evidence_file=<?= urlencode((string)$sr['evidence_file']) ?>" target="_blank" rel="noopener noreferrer" class="adm-camp-brand-link" style="font-size:0.74rem;">View Supporting Evidence</a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-weight:600;"><?= htmlspecialchars((string)($sr['admin_name'] ?? 'Admin')) ?></div>
                                    <div class="adm-camp-subval"><?= !empty($sr['created_at']) ? date('M d, Y H:i', strtotime((string)$sr['created_at'])) : '—' ?></div>
                                </td>
                                <td>
                                    <span class="adm-pill <?= admStatusBadgeClass($srStatus === 'RESOLVED' ? 'VERIFIED' : ($srStatus === 'DISMISSED' ? 'REJECTED' : ($srStatus === 'UNDER_REVIEW' ? 'VERIFYING' : 'PENDING'))) ?>">
                                        <?= htmlspecialchars(str_replace('_', ' ', $srStatus)) ?>
                                    </span>
                                    <?php if (!empty($sr['reviewer_name'])): ?>
                                        <div class="adm-camp-subval">by <?= htmlspecialchars((string)$sr['reviewer_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="POST" action="<?= BASE_URL ?>/admin.php?tab=reports#admSubmittedReports" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="update_admin_report_status">
                                        <input type="hidden" name="report_id" value="<?= $srId ?>">
                                        <select name="review_status" class="adm-select" style="font-size:0.74rem;padding:4px 8px;">
                                            <?php foreach (['OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED'] as $rstOpt): ?>
                                                <option value="<?= $rstOpt ?>" <?= $srStatus === $rstOpt ? 'selected' : '' ?>><?= str_replace('_', ' ', $rstOpt) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="adm-btn adm-btn-outline adm-btn-xs">Save</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- J. NOTIFICATIONS CENTER -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'notifications'):
        $notifPage = admPaginate($displayNotifs, 'page', 12);
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Platform &amp; Admin Notifications</h2>
                    <p>Registrations, campaign submissions, verification alerts, escrow events, and dispute filings</p>
                </div>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="mark_all_notifs_read">
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">&check; Mark All Read</button>
            </form>
        </div>

        <div class="adm-card">
            <div class="adm-filter-bar">
                <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=all&notif_type=all&notif_read=<?= urlencode($notifReadFilter) ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifScope === 'all' && $notifFilter === 'all' ? 'active' : '' ?>">All Platform Events</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=admin&notif_type=all&notif_read=<?= urlencode($notifReadFilter) ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifScope === 'admin' ? 'active' : '' ?>">Admin Inbox (<?= $unreadNotifCount ?> unread)</a>
                <?php foreach (['campaign', 'offer', 'verification', 'escrow', 'dispute', 'system'] as $nt): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=<?= urlencode($notifScope) ?>&notif_type=<?= $nt ?>&notif_read=<?= urlencode($notifReadFilter) ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifFilter === $nt ? 'active' : '' ?>"><?= ucfirst($nt) ?></a>
                <?php endforeach; ?>
                <span style="margin-left: auto; display: flex; gap: 6px;">
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=<?= urlencode($notifScope) ?>&notif_type=<?= urlencode($notifFilter) ?>&notif_read=all" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifReadFilter === 'all' ? 'active' : '' ?>">All</a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=<?= urlencode($notifScope) ?>&notif_type=<?= urlencode($notifFilter) ?>&notif_read=unread" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifReadFilter === 'unread' ? 'active' : '' ?>">Unread</a>
                    <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=<?= urlencode($notifScope) ?>&notif_type=<?= urlencode($notifFilter) ?>&notif_read=read" class="adm-btn adm-btn-outline adm-btn-sm <?= $notifReadFilter === 'read' ? 'active' : '' ?>">Read</a>
                </span>
            </div>

            <?php if (empty($notifPage['items'])): ?>
                <div class="adm-empty">
                    <h3>No Notifications Available</h3>
                    <p>No notifications match the selected category filter.</p>
                </div>
            <?php else: ?>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <?php foreach ($notifPage['items'] as $n):
                        $isUnread = empty($n['is_read']);
                        $fallbackTabMap = [
                            'campaign' => 'campaigns',
                            'offer' => 'offers',
                            'verification' => 'verification',
                            'escrow' => 'escrow',
                            'settlement' => 'escrow',
                            'dispute' => 'disputes',
                            'system' => 'users',
                        ];
                        $rawLink = trim((string)($n['link'] ?? ''));
                        if ($rawLink !== '') {
                            $nLink = str_starts_with($rawLink, 'http') ? $rawLink : BASE_URL . '/' . ltrim($rawLink, '/');
                        } else {
                            $nLink = BASE_URL . '/admin.php?tab=' . ($fallbackTabMap[strtolower($n['type'] ?? 'system')] ?? 'overview');
                        }
                    ?>
                    <div class="adm-notif-row <?= $isUnread ? 'unread' : '' ?>" style="display: flex; justify-content: space-between; align-items: center; gap: 14px; padding: 14px 16px; border-radius: 10px; border: 1px solid var(--adm-border); border-left: 4px solid <?= $isUnread ? 'var(--adm-gold)' : 'var(--adm-border)' ?>; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px; flex-wrap: wrap;">
                                <span class="adm-pill <?= admStatusBadgeClass($n['type'] === 'dispute' ? 'OPEN' : ($n['type'] === 'verification' ? 'VERIFYING' : 'APPROVED')) ?>"><?= strtoupper(htmlspecialchars($n['type'] ?? 'SYSTEM')) ?></span>
                                <strong style="color: var(--adm-navy); font-size: 0.92rem;"><?= htmlspecialchars($n['title']) ?></strong>
                                <?php if (!empty($n['recipient_name'])): ?>
                                    <span style="font-size: 0.74rem; color: var(--adm-muted);">To: <?= htmlspecialchars($n['recipient_name']) ?></span>
                                <?php endif; ?>
                            </div>
                            <p style="font-size: 0.84rem; color: var(--adm-muted);"><?= htmlspecialchars($n['message']) ?></p>
                        </div>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span style="font-family: 'JetBrains Mono', monospace; font-size: 0.74rem; color: var(--adm-muted);">
                                <?= !empty($n['created_at']) ? date('M d, H:i', strtotime($n['created_at'])) : 'Recent' ?>
                            </span>
                            <a href="<?= htmlspecialchars($nLink) ?>" class="adm-btn adm-btn-outline adm-btn-sm">Open</a>
                            <?php if ($isUnread): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="mark_notif_read">
                                <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Mark Read</button>
                            </form>
                            <?php else: ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="mark_notif_unread">
                                <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                                <button type="submit" class="adm-btn adm-btn-outline adm-btn-sm">Mark Unread</button>
                            </form>
                            <?php endif; ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="dismiss_notif">
                                <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                                <button type="submit" class="adm-btn adm-btn-outline adm-btn-sm" style="color: var(--adm-muted);">Dismiss</button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($notifPage['totalPages'] > 1): ?>
                <div class="adm-pagination">
                    <span>Page <?= $notifPage['page'] ?> of <?= $notifPage['totalPages'] ?></span>
                    <div class="adm-page-btns">
                        <?php for ($p = 1; $p <= $notifPage['totalPages']; $p++): ?>
                            <a href="<?= BASE_URL ?>/admin.php?tab=notifications&notif_scope=<?= urlencode($notifScope) ?>&notif_type=<?= urlencode($notifFilter) ?>&notif_read=<?= urlencode($notifReadFilter) ?>&page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $notifPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                        <?php endfor; ?>
                    </div>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- K. AUDIT TRAIL -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'audit'):
        $auditPage = admPaginate($auditLogs, 'page', 15);
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Platform Security &amp; Audit Trail</h2>
                    <p>Immutable chronological record of admin actions, campaign transitions, escrow updates, and IP logs (<?= $totalAuditCount ?> total)</p>
                </div>
            </div>
            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=all" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'all' ? 'active' : '' ?>">All</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=campaign" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'campaign' ? 'active' : '' ?>">Campaigns</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=escrow" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'escrow' ? 'active' : '' ?>">Escrow</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=dispute" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'dispute' ? 'active' : '' ?>">Disputes</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=user" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'user' ? 'active' : '' ?>">Users</a>
                <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=verification" class="adm-btn adm-btn-outline adm-btn-sm <?= $auditEntity === 'verification' ? 'active' : '' ?>">Verification</a>
            </div>
        </div>

        <div class="adm-card">
            <form method="GET" action="" class="adm-filter-bar">
                <input type="hidden" name="tab" value="audit">
                <input type="hidden" name="entity" value="<?= htmlspecialchars($auditEntity) ?>">
                <input type="text" name="audit_search" value="<?= htmlspecialchars($auditSearch) ?>" placeholder="Search action, details, or actor name..." class="adm-input" style="flex: 1; min-width: 220px;">
                <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Search</button>
                <?php if ($auditSearch): ?>
                    <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=<?= urlencode($auditEntity) ?>" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($auditPage['items'])): ?>
                <div class="adm-empty">
                    <h3>No Audit Events Found</h3>
                    <p>No audit log entries match the selected entity type or search filter.</p>
                </div>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr><th>Entity</th><th>Action</th><th>Actor</th><th>Details / Transition</th><th>IP Address</th><th>Timestamp</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($auditPage['items'] as $al): ?>
                        <tr>
                            <td>
                                <span class="adm-pill navy"><?= htmlspecialchars($al['entity_type']) ?></span>
                                <span style="font-family: 'JetBrains Mono', monospace; font-size: 0.75rem; color: var(--adm-muted); margin-left: 4px;">#<?= (int)$al['entity_id'] ?></span>
                            </td>
                            <td style="font-weight: 700; color: var(--adm-navy);"><?= htmlspecialchars($al['action']) ?></td>
                            <td>
                                <div style="font-weight: 600; font-size: 0.82rem;"><?= htmlspecialchars($al['actor_name'] ?? 'System / Actor #' . ($al['user_id'] ?? '0')) ?></div>
                                <?php if (!empty($al['actor_role'])): ?>
                                    <div style="font-size: 0.7rem; color: var(--adm-muted); text-transform: uppercase;"><?= htmlspecialchars($al['actor_role']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="font-size: 0.82rem; color: var(--adm-muted); max-width: 320px;"><?= htmlspecialchars($al['new_value'] ?? '') ?></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: var(--adm-muted);"><?= htmlspecialchars($al['ip_address'] ?? '127.0.0.1') ?></td>
                            <td style="font-family: 'JetBrains Mono', monospace; font-size: 0.76rem; color: var(--adm-muted); white-space: nowrap;">
                                <?= date('M d, Y \a\t H:i:s', strtotime($al['created_at'])) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($auditPage['totalPages'] > 1): ?>
            <div class="adm-pagination">
                <span>Page <?= $auditPage['page'] ?> of <?= $auditPage['totalPages'] ?> (<?= $auditPage['total'] ?> events)</span>
                <div class="adm-page-btns">
                    <?php for ($p = 1; $p <= $auditPage['totalPages']; $p++): ?>
                        <a href="<?= BASE_URL ?>/admin.php?tab=audit&entity=<?= urlencode($auditEntity) ?>&audit_search=<?= urlencode($auditSearch) ?>&page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $auditPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php $admVerifMon = DemoDataService::getAdminMilestoneAndRetentionMonitoring(); ?>
        <!-- Admin Monitoring: Stored Verification Snapshots -->
        <div class="adm-card" style="margin-top: 18px;">
            <div class="adm-card-head">
                <div>
                    <h3>Content Verification Snapshots (<?= count($admVerifMon['snapshots']) ?>)</h3>
                    <p>Stored evidence screenshots with Campaign ID, Creator ID, Checkpoint, and Verification Result</p>
                </div>
            </div>
            <?php if (empty($admVerifMon['snapshots'])): ?>
                <p style="font-size: 0.83rem; color: var(--adm-muted); margin: 0;">No stored verification snapshot images found yet.</p>
            <?php else: ?>
            <div class="adm-table-wrap">
                <table class="adm-table" style="font-size: 0.78rem;">
                    <thead><tr><th>Camp / Creator ID</th><th>Post URL</th><th>Checkpoint</th><th>Availability</th><th>Screenshot Path</th><th>Timestamp</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($admVerifMon['snapshots'], 0, 20) as $asn): ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;">#<?= (int)$asn['campaign_id'] ?> / #<?= (int)$asn['creator_id'] ?></td>
                            <td style="max-width:190px;word-break:break-all;"><a href="<?= htmlspecialchars($asn['post_url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);"><?= htmlspecialchars($asn['post_url']) ?></a></td>
                            <td><strong><?= htmlspecialchars($asn['checkpoint']) ?></strong></td>
                            <td><span class="adm-pill <?= $asn['availability_key'] === 'retained' ? 'green' : ($asn['availability_key'] === 'removed' ? 'red' : 'amber') ?>"><?= htmlspecialchars($asn['availability_status']) ?></span></td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.73rem;"><?= htmlspecialchars((string)$asn['screenshot_path']) ?></td>
                            <td style="font-size:0.74rem;color:var(--adm-muted);"><?= htmlspecialchars($asn['verified_at_formatted']) ?></td>
                            <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$asn['campaign_id'] ?>)">Inspect</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin Monitoring: Failed Verification Attempts & Retention Violations -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:18px;">
            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Failed / Unavailable Probes (<?= count($admVerifMon['failed_attempts']) ?>)</h3>
                        <p>Verification probes that detected removed or inaccessible URLs</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['failed_attempts'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No failed or unavailable verification attempts recorded.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign</th><th>Checkpoint</th><th>Status</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['failed_attempts'], 0, 12) as $afa): ?>
                            <tr>
                                <td><strong>#<?= (int)$afa['campaign_id'] ?></strong> <?= htmlspecialchars($afa['campaign_title']) ?></td>
                                <td><?= htmlspecialchars($afa['checkpoint']) ?></td>
                                <td><span class="adm-pill <?= $afa['availability_key'] === 'removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($afa['availability_status']) ?></span></td>
                                <td style="color:var(--adm-muted);"><?= htmlspecialchars($afa['verification_result']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-card" style="margin:0;">
                <div class="adm-card-head">
                    <div>
                        <h3>Retention Violations (<?= count($admVerifMon['retention_violations']) ?>)</h3>
                        <p>Deliverables violating post retention availability during active tracking</p>
                    </div>
                </div>
                <?php if (empty($admVerifMon['retention_violations'])): ?>
                    <p style="font-size:0.82rem;color:var(--adm-muted);margin:0;">No active post retention violations.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table" style="font-size:0.76rem;">
                        <thead><tr><th>Campaign &amp; Creator</th><th>Retention Progress</th><th>Alert</th><th>Inspect</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($admVerifMon['retention_violations'], 0, 12) as $arv): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($arv['campaign_title']) ?></strong><div style="color:var(--adm-muted);"><?= htmlspecialchars($arv['creator_name']) ?></div></td>
                                <td style="font-family:'JetBrains Mono',monospace;"><?= (int)$arv['days_completed'] ?> / <?= (int)$arv['required_days'] ?>d (<?= (int)$arv['days_remaining'] ?>d left)</td>
                                <td><span class="adm-pill <?= $arv['availability'] === 'Removed' ? 'red' : 'amber' ?>"><?= htmlspecialchars($arv['status_label']) ?></span></td>
                                <td><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admOpenVerificationEvidence(<?= (int)$arv['campaign_id'] ?>)">Review</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ===================================================================== -->
    <!-- L. ADMIN SETTINGS -->
    <!-- ===================================================================== -->
    <?php if ($tab === 'settings'):
        $cfg = require __DIR__ . '/config/config.php';
        $allowedHosts = $cfg['verification']['allowed_hosts'] ?? ['youtube.com', 'instagram.com', 'tiktok.com', 'x.com', 'linkedin.com'];
    ?>
        <div class="adm-module-banner">
            <div class="adm-module-banner-left">
                <div>
                    <h2>Administrator Settings &amp; Platform Policies</h2>
                    <p>Manage admin profile, update security password, and review verification &amp; refund governance rules</p>
                </div>
            </div>
            <span class="adm-pill green"><?= Database::isConnected() ? 'MySQL Live (PDO)' : 'Fallback Mode' ?></span>
        </div>

        <section class="ct-theme-card">
            <div>
                <h3 style="margin:0;font-size:1rem;font-weight:800;">Interface Theme Preference</h3>
                <p style="margin:3px 0 0;font-size:0.82rem;color:var(--adm-muted);">Switch between Light Mode and Dark Mode across all Admin Console modules (persisted to your account).</p>
            </div>
            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;">
                <div class="ct-theme-picker" data-ct-theme-picker data-endpoint="<?= BASE_URL ?>/theme_preference.php" data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-status-target="admThemeStatusText" role="group" aria-label="Admin Theme Switch">
                    <button type="button" class="ct-theme-option <?= $admThemeCur === 'light' ? 'active' : '' ?>" data-theme-choice="light" aria-pressed="<?= $admThemeCur === 'light' ? 'true' : 'false' ?>">&#9728; Light Mode</button>
                    <button type="button" class="ct-theme-option <?= $admThemeCur === 'dark' ? 'active' : '' ?>" data-theme-choice="dark" aria-pressed="<?= $admThemeCur === 'dark' ? 'true' : 'false' ?>">&#9790; Dark Mode</button>
                </div>
                <div class="ct-theme-status-note" id="admThemeStatusText">Active: <?= ucfirst($admThemeCur) ?> Mode</div>
            </div>
        </section>

        <section class="adm-two-col">
            <!-- Profile Form -->
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Administrator Profile</h3>
                        <p>Update display name, handle, and operational bio stored in MySQL</p>
                    </div>
                </div>
                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 14px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_admin_profile">
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Full Name</label>
                        <input type="text" name="name" required value="<?= htmlspecialchars($user['name'] ?? '') ?>" class="adm-input" style="width: 100%;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Email Address</label>
                        <input type="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" disabled class="adm-input adm-input-readonly" style="width: 100%;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Admin Handle</label>
                        <input type="text" name="handle" value="<?= htmlspecialchars($user['handle'] ?? '@ct_admin') ?>" class="adm-input" style="width: 100%;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Role Bio</label>
                        <textarea name="bio" rows="3" class="adm-input" style="width: 100%;"><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
                    </div>
                    <button type="submit" class="adm-btn adm-btn-gold">Save Profile</button>
                </form>
            </div>

            <!-- Password Management -->
            <div class="adm-card">
                <div class="adm-card-head">
                    <div>
                        <h3>Password &amp; Security</h3>
                        <p>Update administrator login password using Bcrypt hashing</p>
                    </div>
                </div>
                <form method="POST" action="" style="display: flex; flex-direction: column; gap: 14px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_admin_password">
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Current Password</label>
                        <input type="password" name="current_password" required class="adm-input" style="width: 100%;" placeholder="Enter current password">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">New Password (min. 6 characters)</label>
                        <input type="password" name="new_password" required minlength="6" class="adm-input" style="width: 100%;" placeholder="Enter new password">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px;">Confirm New Password</label>
                        <input type="password" name="confirm_password" required minlength="6" class="adm-input" style="width: 100%;" placeholder="Confirm new password">
                    </div>
                    <button type="submit" class="adm-btn adm-btn-gold">Update Password</button>
                </form>
            </div>
        </section>

        <section class="adm-two-col">
            <div class="adm-card" id="admFeeGstConfigCard">
                <div class="adm-card-head"><div><h3>Platform Fee, GST &amp; Billing Policy</h3><p>Configure central checkout charges, GST rate, legal entity details, and calculation mode for new transactions</p></div></div>
                <?php $admSettingsTax = PaymentGatewayService::getPlatformTaxSettings(); ?>
                <form method="POST" action="" style="display:flex;flex-direction:column;gap:11px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_tax_settings">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div>
                            <label class="adm-label" for="admSetCommPct">Platform Service Fee (%)</label>
                            <input id="admSetCommPct" type="number" step="0.5" min="0" max="25" name="platform_fee_pct" value="<?= htmlspecialchars(number_format((float)$admSettingsTax['platform_fee_pct'], 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                        </div>
                        <div>
                            <label class="adm-label" for="admSetGstPct">GST on Service Fee (%)</label>
                            <input id="admSetGstPct" type="number" step="0.5" min="0" max="28" name="gst_rate_pct" value="<?= htmlspecialchars(number_format((float)$admSettingsTax['gst_rate_pct'], 2, '.', '')) ?>" required class="adm-input" style="width:100%;">
                        </div>
                    </div>
                    <div>
                        <label class="adm-label" for="admSetFeeCalcMode">Fee Calculation Mode</label>
                        <select id="admSetFeeCalcMode" name="fee_calc_mode" class="adm-select" style="width:100%;">
                            <option value="BRAND_PAYS_ON_TOP" <?= ($admSettingsTax['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP') === 'BRAND_PAYS_ON_TOP' ? 'selected' : '' ?>>Brand Pays Fee + GST Separately (Creator Escrow 100% Preserved)</option>
                        </select>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div>
                            <label class="adm-label" for="admSetLegalName">Platform Legal / Business Name</label>
                            <input id="admSetLegalName" type="text" name="platform_legal_name" value="<?= htmlspecialchars((string)($admSettingsTax['platform_legal_name'] ?? '')) ?>" placeholder="Unconfigured if blank" class="adm-input" style="width:100%;">
                        </div>
                        <div>
                            <label class="adm-label" for="admSetGstin">Registered GSTIN</label>
                            <input id="admSetGstin" type="text" name="gstin_number" value="<?= htmlspecialchars((string)($admSettingsTax['gstin_number'] ?? '')) ?>" placeholder="Unconfigured if blank" class="adm-input" style="width:100%;font-family:monospace;">
                        </div>
                    </div>
                    <div>
                        <label class="adm-label" for="admSetBillingAddr">Billing Address</label>
                        <input id="admSetBillingAddr" type="text" name="platform_billing_address" value="<?= htmlspecialchars((string)($admSettingsTax['platform_billing_address'] ?? '')) ?>" placeholder="Unconfigured if blank" class="adm-input" style="width:100%;">
                    </div>
                    <label style="display:flex;align-items:center;gap:8px;font-size:0.8rem;color:var(--adm-muted);cursor:pointer;">
                        <input type="checkbox" name="gst_demo_mode" value="1" <?= !empty($admSettingsTax['gst_demo_mode']) ? 'checked' : '' ?>>
                        <span>Simulated / Prototype Tax Mode (label receipts as simulated prototype receipts)</span>
                    </label>
                    <div style="display:flex;justify-content:flex-end;">
                        <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Save Fee &amp; GST Policy</button>
                    </div>
                </form>
            </div>

            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Verification Policies</h3><p>Active URL validation &amp; SSRF protection rules</p></div></div>
                <ul style="list-style: none; display: flex; flex-direction: column; gap: 10px; font-size: 0.86rem;">
                    <li><strong>HTTPS Enforced:</strong> Non-HTTPS submission schemes are rejected automatically.</li>
                    <li><strong>Allowed Domains:</strong> <?= htmlspecialchars(implode(', ', array_slice($allowedHosts, 0, 8))) ?></li>
                    <li><strong>Retention Checkpoints:</strong> Initial Submission &rarr; 1h &rarr; 12h &rarr; 24h Final.</li>
                </ul>
            </div>
        </section>

        <section class="adm-two-col">
            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Notification Center Preferences</h3><p>Configure which platform governance alerts create administrator notifications in MySQL</p></div></div>
                <?php $admNotifPrefs = DemoDataService::getAdminNotificationPreferences(); ?>
                <form method="POST" action="" style="display:flex;flex-direction:column;gap:10px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_notif_settings">
                    <label style="display:flex;align-items:center;gap:9px;font-size:0.84rem;cursor:pointer;">
                        <input type="checkbox" name="notif_registrations" value="1" <?= !empty($admNotifPrefs['notif_registrations']) ? 'checked' : '' ?>>
                        <span><strong>New Brand &amp; Creator Registrations</strong> (Account signups &amp; moderation logs)</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:9px;font-size:0.84rem;cursor:pointer;">
                        <input type="checkbox" name="notif_reports" value="1" <?= !empty($admNotifPrefs['notif_reports']) ? 'checked' : '' ?>>
                        <span><strong>Campaign Flags, Invitations &amp; Collaboration Events</strong></span>
                    </label>
                    <label style="display:flex;align-items:center;gap:9px;font-size:0.84rem;cursor:pointer;">
                        <input type="checkbox" name="notif_verification" value="1" <?= !empty($admNotifPrefs['notif_verification']) ? 'checked' : '' ?>>
                        <span><strong>Verification Issues &amp; Deliverable Submissions</strong></span>
                    </label>
                    <label style="display:flex;align-items:center;gap:9px;font-size:0.84rem;cursor:pointer;">
                        <input type="checkbox" name="notif_escrow" value="1" <?= !empty($admNotifPrefs['notif_escrow']) ? 'checked' : '' ?>>
                        <span><strong>Simulated Escrow Deposits, Releases &amp; Exceptions</strong></span>
                    </label>
                    <label style="display:flex;align-items:center;gap:9px;font-size:0.84rem;cursor:pointer;">
                        <input type="checkbox" name="notif_disputes" value="1" <?= !empty($admNotifPrefs['notif_disputes']) ? 'checked' : '' ?>>
                        <span><strong>Brand &amp; Creator Dispute Escalations</strong></span>
                    </label>
                    <div style="display:flex;justify-content:flex-end;margin-top:6px;">
                        <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Save Notification Settings</button>
                    </div>
                </form>
            </div>

            <div class="adm-card">
                <div class="adm-card-head"><div><h3>Refund &amp; Exception Policy</h3><p>Governance controls active on this administrator account</p></div></div>
                <ul style="list-style: none; display: flex; flex-direction: column; gap: 10px; font-size: 0.86rem;">
                    <li><strong>Automatic Normal Milestones:</strong> Qualified milestone releases settle automatically without waiting for admin approval.</li>
                    <li><strong>Exception Gateways:</strong> Admin review is required for refunds, failed/unavailable links, retention violations, and disputes.</li>
                    <li><strong>Simulated Escrow Policy:</strong> All holds, releases, and refunds record double-entry rows in MySQL without live banking transfers.</li>
                </ul>
            </div>
        </section>
    <?php endif; ?>

    <!-- Footer -->
    <footer class="adm-footer">
        <div>&copy; <?= date('Y') ?> <strong>CreatorTrust</strong> &mdash; Admin Operations Console (Simulated Escrow Ledger)</div>
        <div style="display: flex; gap: 14px;">
            <a href="<?= BASE_URL ?>/admin.php?tab=reports">Analytics &amp; CSV</a>
            <a href="<?= BASE_URL ?>/admin.php?tab=audit">Audit Trail</a>
            <a href="<?= BASE_URL ?>/docs/index.php">Documentation</a>
        </div>
    </footer>
</main>

<!-- In-Page Toast Feedback -->
<div class="adm-toast-container" id="admToastContainer" aria-live="polite"></div>

<!-- Shared Record Detail Modal -->
<div class="adm-modal-backdrop" id="admModalBackdrop" role="dialog" aria-modal="true" aria-labelledby="admModalTitle">
    <div class="adm-modal" id="admModalCard">
        <div class="adm-modal-head">
            <h3 id="admModalTitle">Record Details</h3>
            <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admCloseModal()">Close</button>
        </div>
        <div class="adm-modal-body" id="admModalBody"></div>
    </div>
</div>

<!-- Full-Size Playwright Snapshot Zoom & Preview Modal -->
<div class="adm-snap-backdrop" id="admSnapViewerBackdrop" role="dialog" aria-modal="true" aria-labelledby="admSnapViewerTitle">
    <div class="adm-snap-dialog" id="admSnapViewerDialog">
        <div class="adm-snap-head">
            <div>
                <div style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.06em;color:#F2B705;font-weight:700;" id="admSnapViewerStage">Playwright Evidence Capture</div>
                <h3 id="admSnapViewerTitle" style="margin:2px 0 0;font-size:1rem;color:#FFFFFF;">Screenshot Preview</h3>
            </div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" style="background:rgba(255,255,255,0.12);color:#fff;border-color:rgba(255,255,255,0.22);" id="admSnapZoomOut" title="Zoom Out">-</button>
                <span id="admSnapZoomPct" style="font-size:0.74rem;font-weight:700;min-width:44px;text-align:center;color:#F8FAFC;">Fit</span>
                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" style="background:rgba(255,255,255,0.12);color:#fff;border-color:rgba(255,255,255,0.22);" id="admSnapZoomIn" title="Zoom In">+</button>
                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" style="background:rgba(255,255,255,0.12);color:#fff;border-color:rgba(255,255,255,0.22);" id="admSnapReset100">100%</button>
                <button type="button" class="adm-btn adm-btn-gold adm-btn-xs" id="admSnapFitBtn">Fit to Screen</button>
                <button type="button" class="adm-btn adm-btn-outline adm-btn-xs" style="background:rgba(255,255,255,0.16);color:#fff;border-color:rgba(255,255,255,0.3);" onclick="admCloseSnapshotViewer()">Close</button>
            </div>
        </div>
        <div class="adm-snap-meta-bar">
            <div id="admSnapViewerMeta"></div>
            <a id="admSnapViewerUrl" href="#" target="_blank" rel="noopener noreferrer" style="color:#1E40AF;font-weight:600;max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;"></a>
        </div>
        <div class="adm-snap-canvas is-fit" id="admSnapCanvas">
            <div class="adm-snap-state" id="admSnapState">Loading captured Playwright screenshot...</div>
            <img id="admSnapViewerImg" class="adm-snap-img" src="" alt="Playwright Capture Preview" style="display:none;">
        </div>
        <div class="adm-snap-foot">
            <span style="font-size:0.75rem;color:var(--adm-muted);" id="admSnapViewerTs">Captured: —</span>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="adm-btn adm-btn-outline adm-btn-sm" id="admSnapOpenInspectBtn" style="display:none;">3-Stage History &amp; Compare</button>
                <a id="admSnapDownloadBtn" href="#" class="adm-btn adm-btn-gold adm-btn-sm" style="display:none;">Download Screenshot</a>
            </div>
        </div>
    </div>
</div>

<script>
var ADM_CSRF_TOKEN = <?= json_encode($csrfToken) ?>;
var ADM_BASE_URL = <?= json_encode(BASE_URL) ?>;

function admShowToast(message, type) {
    var container = document.getElementById('admToastContainer');
    if (!container) return;
    var toast = document.createElement('div');
    toast.className = 'adm-toast ' + (type === 'error' ? 'error' : 'success');
    var text = document.createElement('span');
    text.textContent = message;
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
    closeBtn.textContent = 'Dismiss';
    closeBtn.onclick = function () { toast.remove(); };
    toast.appendChild(text);
    toast.appendChild(closeBtn);
    container.appendChild(toast);
    setTimeout(function () {
        if (toast.parentNode) toast.remove();
    }, 4500);
}

<?php if (!empty($message)): ?>
document.addEventListener('DOMContentLoaded', function () {
    admShowToast(<?= json_encode($message, JSON_HEX_TAG | JSON_HEX_AMP) ?>, <?= json_encode($messageType === 'error' ? 'error' : 'success') ?>);
});
<?php endif; ?>

function admEscHtml(str) {
    return String(str == null ? '' : str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function admSafeUrl(url) {
    var s = String(url == null ? '' : url).trim();
    if (!s) return '#';
    if (/^https?:\/\//i.test(s) || (s.charAt(0) === '/' && s.charAt(1) !== '/')) {
        return s;
    }
    return '#';
}

function admRenderModalError(bodyEl, msg, withCloseBtn) {
    bodyEl.innerHTML = '';
    var box = document.createElement('div');
    box.className = 'adm-flash error';
    box.textContent = String(msg || 'Record not found.');
    bodyEl.appendChild(box);
    if (withCloseBtn) {
        var wrap = document.createElement('div');
        wrap.style.cssText = 'display:flex;justify-content:flex-end;margin-top:12px;';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'adm-btn adm-btn-outline adm-btn-sm';
        btn.textContent = 'Close';
        btn.onclick = admCloseModal;
        wrap.appendChild(btn);
        bodyEl.appendChild(wrap);
    }
}

function admOpenConfirmModal(opts) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) { card.classList.remove('wide'); card.classList.remove('profile-wide'); }
    titleEl.textContent = (opts && opts.title) ? opts.title : 'Confirm Action';
    bodyEl.innerHTML = '';

    if (opts && (opts.campaignName || opts.amountFormatted)) {
        var box = document.createElement('div');
        box.className = 'adm-inspect-stat-box';
        box.style.marginBottom = '12px';
        if (opts.campaignName) {
            var cRow = document.createElement('div');
            cRow.style.fontSize = '0.84rem';
            cRow.style.fontWeight = '700';
            cRow.textContent = 'Campaign: ' + opts.campaignName;
            box.appendChild(cRow);
        }
        if (opts.amountFormatted) {
            var aRow = document.createElement('div');
            aRow.style.fontSize = '0.92rem';
            aRow.style.fontWeight = '800';
            aRow.style.color = '#15803D';
            aRow.style.marginTop = '4px';
            aRow.textContent = 'Transaction Amount: ' + opts.amountFormatted;
            box.appendChild(aRow);
        }
        bodyEl.appendChild(box);
    }

    var p = document.createElement('p');
    p.style.fontSize = '0.85rem';
    p.style.lineHeight = '1.5';
    p.style.margin = '0 0 14px';
    p.textContent = (opts && opts.message) ? opts.message : 'Please confirm this action.';
    bodyEl.appendChild(p);

    var footer = document.createElement('div');
    footer.style.display = 'flex';
    footer.style.justifyContent = 'flex-end';
    footer.style.gap = '8px';
    footer.style.marginTop = '12px';

    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.onclick = admCloseModal;

    var confirmBtn = document.createElement('button');
    confirmBtn.type = 'button';
    confirmBtn.className = (opts && opts.confirmClass) ? opts.confirmClass : 'adm-btn adm-btn-gold adm-btn-sm';
    confirmBtn.textContent = (opts && opts.confirmLabel) ? opts.confirmLabel : 'Confirm';
    confirmBtn.onclick = function () {
        if (opts && typeof opts.beforeSubmit === 'function') {
            if (opts.beforeSubmit() === false) {
                admCloseModal();
                return;
            }
        }
        confirmBtn.disabled = true;
        cancelBtn.disabled = true;
        confirmBtn.innerHTML = '<span style="display:inline-block;width:12px;height:12px;border:2px solid currentColor;border-top-color:transparent;border-radius:50%;animation:admSpin 0.6s linear infinite;"></span> Processing...';
        var formEl = (opts && opts.formId) ? document.getElementById(opts.formId) : (opts ? opts.form : null);
        if (formEl) {
            formEl.submit();
        } else {
            admCloseModal();
        }
    };

    footer.appendChild(cancelBtn);
    footer.appendChild(confirmBtn);
    bodyEl.appendChild(footer);
    backdrop.classList.add('is-open');
}

function admShowRecordModal(title, recordObj) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) card.classList.remove('wide');
    titleEl.textContent = title || 'Record Details';
    bodyEl.innerHTML = '';

    Object.keys(recordObj || {}).forEach(function (k) {
        var val = recordObj[k];
        var row = document.createElement('div');
        row.style.marginBottom = '10px';
        var label = document.createElement('div');
        label.style.fontSize = '0.72rem';
        label.style.fontWeight = '700';
        label.style.textTransform = 'uppercase';
        label.style.color = '#64748B';
        label.style.marginBottom = '3px';
        label.textContent = k;
        row.appendChild(label);

        if (typeof val === 'string' && (val.indexOf('\n') !== -1 || k.toLowerCase().indexOf('header') !== -1)) {
            var pre = document.createElement('div');
            pre.className = 'adm-modal-pre';
            pre.textContent = val;
            row.appendChild(pre);
        } else {
            var txt = document.createElement('div');
            txt.style.fontSize = '0.86rem';
            txt.style.color = '#142B49';
            txt.style.wordBreak = 'break-word';
            txt.textContent = (val === null || val === undefined || val === '') ? '—' : String(val);
            row.appendChild(txt);
        }
        bodyEl.appendChild(row);
    });

    backdrop.classList.add('is-open');
}

function admCloseModal() {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    if (card) {
        card.classList.remove('wide');
        card.classList.remove('profile-wide');
    }
    if (backdrop) backdrop.classList.remove('is-open');
}

function admRefreshUserRowUI(userId, userName, newStatus) {
    var statusUp = String(newStatus || 'ACTIVE').toUpperCase() === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
    document.querySelectorAll('[data-user-status-wrap="' + userId + '"]').forEach(function (statusWrap) {
        statusWrap.innerHTML = '';
        var pill = document.createElement('span');
        pill.className = 'adm-pill ' + (statusUp === 'SUSPENDED' ? 'red' : 'green');
        pill.setAttribute('data-user-status-pill', String(userId));
        pill.textContent = statusUp === 'SUSPENDED' ? 'Suspended' : 'Active';
        statusWrap.appendChild(pill);
    });
    document.querySelectorAll('[data-user-actions="' + userId + '"]').forEach(function (actionsWrap) {
        actionsWrap.innerHTML = '';

        var profBtn = document.createElement('button');
        profBtn.type = 'button';
        profBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
        profBtn.textContent = 'Profile';
        profBtn.onclick = function () { admOpenUserProfile(userId); };
        actionsWrap.appendChild(profBtn);

        if (statusUp === 'SUSPENDED') {
            var reactBtn = document.createElement('button');
            reactBtn.type = 'button';
            reactBtn.className = 'adm-btn adm-btn-success adm-btn-sm';
            reactBtn.textContent = 'Activate';
            reactBtn.onclick = function () { admOpenUserActionModal(userId, userName, 'ACTIVE', 'SUSPENDED', 'reactivate'); };
            actionsWrap.appendChild(reactBtn);
        } else {
            var suspBtn = document.createElement('button');
            suspBtn.type = 'button';
            suspBtn.className = 'adm-btn adm-btn-danger adm-btn-sm';
            suspBtn.textContent = 'Suspend';
            suspBtn.onclick = function () { admOpenUserActionModal(userId, userName, 'SUSPENDED', 'ACTIVE', 'suspend'); };
            actionsWrap.appendChild(suspBtn);
        }
    });
    if (typeof window.admSyncUserStatus === 'function') {
        window.admSyncUserStatus(userId, statusUp);
    }
}

function admOpenUserActionModal(userId, userName, targetStatus, currentStatus, intent) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) {
        card.classList.remove('wide');
        card.classList.remove('profile-wide');
    }

    var mode = (intent === 'suspend' || String(targetStatus).toUpperCase() === 'SUSPENDED') ? 'suspend' : 'reactivate';
    var cfg = {
        suspend: {
            title: 'Suspend User Account — ' + userName + ' (#' + userId + ')',
            desc: 'Temporarily restrict this user from signing in or accessing protected dashboards while preserving campaigns and financial records.',
            btnText: 'Confirm Suspend',
            btnClass: 'adm-btn adm-btn-danger adm-btn-sm',
            requireReason: false,
            errMsg: '',
            placeholder: 'Optional suspension reason (default: Temporarily suspended by administrator)...'
        },
        reactivate: {
            title: 'Activate User Account — ' + userName + ' (#' + userId + ')',
            desc: 'Restore platform login access for this suspended account so they can sign in cleanly again.',
            btnText: 'Confirm Activate',
            btnClass: 'adm-btn adm-btn-success adm-btn-sm',
            requireReason: false,
            errMsg: '',
            placeholder: 'Optional activation note...'
        }
    }[mode];

    titleEl.textContent = cfg.title;
    bodyEl.innerHTML = '';

    var p = document.createElement('p');
    p.style.fontSize = '0.86rem';
    p.style.color = '#142B49';
    p.style.marginBottom = '12px';
    p.style.lineHeight = '1.5';
    p.textContent = cfg.desc;
    bodyEl.appendChild(p);

    var lbl = document.createElement('label');
    lbl.style.display = 'block';
    lbl.style.fontSize = '0.74rem';
    lbl.style.fontWeight = '700';
    lbl.style.textTransform = 'uppercase';
    lbl.style.color = '#64748B';
    lbl.style.marginBottom = '6px';
    lbl.textContent = cfg.requireReason ? 'Reason (Required)' : 'Admin Notes (Optional)';
    bodyEl.appendChild(lbl);

    var textarea = document.createElement('textarea');
    textarea.id = 'admUserActionNotes';
    textarea.className = 'adm-modal-textarea';
    textarea.placeholder = cfg.placeholder;
    bodyEl.appendChild(textarea);

    var errEl = document.createElement('div');
    errEl.id = 'admActionError';
    errEl.className = 'adm-inline-error';
    bodyEl.appendChild(errEl);

    var footer = document.createElement('div');
    footer.style.display = 'flex';
    footer.style.justifyContent = 'flex-end';
    footer.style.gap = '8px';
    footer.style.marginTop = '14px';
    footer.style.paddingTop = '12px';
    footer.style.borderTop = '1px solid var(--adm-border)';

    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.onclick = admCloseModal;

    var confirmBtn = document.createElement('button');
    confirmBtn.type = 'button';
    confirmBtn.className = cfg.btnClass;
    confirmBtn.textContent = cfg.btnText;
    confirmBtn.onclick = function () {
        var noteVal = textarea.value.trim();
        if (cfg.requireReason && !noteVal) {
            errEl.textContent = cfg.errMsg || 'A reason is required.';
            textarea.focus();
            return;
        }
        errEl.textContent = '';
        confirmBtn.disabled = true;
        confirmBtn.innerHTML = '<span class="adm-inline-spinner"></span> Processing...';

        var fd = new FormData();
        fd.append('csrf_token', ADM_CSRF_TOKEN);
        fd.append('action', 'update_user_status');
        fd.append('user_id', String(userId));
        fd.append('new_status', targetStatus);
        fd.append('intent', mode);
        fd.append('admin_notes', noteVal || (targetStatus === 'SUSPENDED' ? 'Account suspended by administrator' : 'Account reactivated by administrator'));
        fd.append('ajax', '1');

        fetch(ADM_BASE_URL + '/admin.php?tab=users', {
            method: 'POST',
            credentials: 'same-origin',
            body: fd
        })
        .then(function (resp) {
            return resp.json().then(function (data) { return { ok: resp.ok, data: data }; });
        })
        .then(function (res) {
            confirmBtn.disabled = false;
            confirmBtn.textContent = cfg.btnText;
            if (!res.ok || !res.data.success) {
                var msg = (res.data && res.data.message) ? res.data.message : 'Unable to update user status.';
                errEl.textContent = msg;
                admShowToast(msg, 'error');
                return;
            }
            admCloseModal();
            admRefreshUserRowUI(userId, res.data.user_name || userName, res.data.status || targetStatus);
            admShowToast(res.data.message, 'success');
        })
        .catch(function () {
            confirmBtn.disabled = false;
            confirmBtn.textContent = cfg.btnText;
            var msg = 'Network error while updating account status.';
            errEl.textContent = msg;
            admShowToast(msg, 'error');
        });
    };

    footer.appendChild(cancelBtn);
    footer.appendChild(confirmBtn);
    bodyEl.appendChild(footer);

    backdrop.classList.add('is-open');
    setTimeout(function () { textarea.focus(); }, 30);
}

function admOpenCampaignView(campaignId) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) card.classList.add('wide');
    titleEl.textContent = 'Campaign Details — Loading...';
    bodyEl.innerHTML = '<div style="padding:18px 0;font-size:0.88rem;color:#64748B;">Fetching campaign governance record from MySQL...</div>';
    backdrop.classList.add('is-open');

    fetch(ADM_BASE_URL + '/admin.php?tab=campaigns&campaign_view_id=' + encodeURIComponent(campaignId), { credentials: 'same-origin' })
        .then(function (resp) {
            return resp.json().then(function (data) { return { ok: resp.ok, data: data }; });
        })
        .then(function (res) {
            if (!res.ok || !res.data || res.data.error) {
                var errTxt = (res.data && res.data.error) ? res.data.error : 'Campaign record could not be loaded.';
                titleEl.textContent = 'Campaign Not Found';
                admRenderModalError(bodyEl, errTxt, true);
                admShowToast(errTxt, 'error');
                return;
            }

            var c = res.data;
            titleEl.textContent = 'Campaign #' + c.id + ' — ' + c.title;
            bodyEl.innerHTML = '';

            var grid = document.createElement('div');
            grid.style.display = 'grid';
            grid.style.gridTemplateColumns = 'repeat(2, minmax(0, 1fr))';
            grid.style.gap = '10px';
            grid.style.marginBottom = '14px';
            bodyEl.appendChild(grid);

            function addCell(label, val) {
                var cell = document.createElement('div');
                cell.style.background = '#EDF3FB';
                cell.style.padding = '9px 11px';
                cell.style.borderRadius = '8px';
                var l = document.createElement('div');
                l.style.fontSize = '0.7rem';
                l.style.fontWeight = '700';
                l.style.textTransform = 'uppercase';
                l.style.color = '#64748B';
                l.textContent = label;
                var v = document.createElement('div');
                v.style.fontSize = '0.85rem';
                v.style.fontWeight = '700';
                v.style.color = '#142B49';
                v.style.marginTop = '2px';
                v.textContent = val || '—';
                cell.appendChild(l);
                cell.appendChild(v);
                grid.appendChild(cell);
            }

            addCell('Campaign ID & Title', '#' + c.id + ' — ' + c.title);
            addCell('Status', c.status_label);
            addCell('Brand Sponsor', c.brand_name);
            addCell('Assigned Creator', c.creator_name);
            addCell('Category', c.category);
            addCell('Social Media Platform', c.platform + (c.deliverable_type ? ' (' + c.deliverable_type + ')' : ''));
            addCell('Budget', c.budget_formatted);
            addCell('Start Date & Deadline', c.start_date + ' → ' + c.deadline);

            function addSection(heading, lines) {
                var box = document.createElement('div');
                box.style.background = 'var(--adm-bg)';
                box.style.border = '1px solid var(--adm-border)';
                box.style.borderRadius = '8px';
                box.style.padding = '10px 12px';
                box.style.marginBottom = '10px';
                var h = document.createElement('div');
                h.style.fontSize = '0.72rem';
                h.style.fontWeight = '700';
                h.style.textTransform = 'uppercase';
                h.style.color = 'var(--adm-navy)';
                h.style.marginBottom = '4px';
                h.textContent = heading;
                box.appendChild(h);
                lines.forEach(function (ln) {
                    var d = document.createElement('div');
                    d.style.fontSize = '0.82rem';
                    d.style.color = 'var(--adm-text)';
                    d.style.lineHeight = '1.5';
                    d.style.wordBreak = 'break-word';
                    d.textContent = ln;
                    box.appendChild(d);
                });
                bodyEl.appendChild(box);
            }

            addSection('Campaign Description & Brief Requirements', [
                c.description,
                'Requirements: ' + c.requirements
            ]);

            var appLines = [
                'Offers & Pitches: ' + c.application_details.total_offers + ' total (' + c.application_details.applications + ' applications, ' + c.application_details.invitations + ' invitations)',
                'Selected / Accepted Creator: ' + c.application_details.accepted_creator + (c.application_details.accepted_at ? ' (' + c.application_details.accepted_at + ')' : '')
            ];
            if (c.admin_notes) appLines.push('Admin Notes: ' + c.admin_notes);
            if (c.application_details.latest_governance) appLines.push('Governance Log: ' + c.application_details.latest_governance);
            addSection('Application & Approval Details', appLines);

            var verLines = [
                'Deliverable Status: ' + c.deliverable_verification.deliverable_status + ' (' + c.deliverable_verification.checks_done + '/' + c.deliverable_verification.checks_required + ' checks)',
                'Content URL: ' + (c.deliverable_verification.content_url || 'Not submitted yet')
            ];
            if (c.deliverable_verification.latest_http_code || c.deliverable_verification.latest_summary) {
                verLines.push('Latest Probe: HTTP ' + (c.deliverable_verification.latest_http_code || '—') + ' — ' + (c.deliverable_verification.latest_summary || ''));
            }
            addSection('Deliverable & Verification Status', verLines);

            var escLines = [
                'Escrow Status: ' + c.escrow_payment.escrow_status + ' | Ref: ' + c.escrow_payment.latest_reference + ' (' + c.escrow_payment.latest_type + ')'
            ];
            if (c.escrow_payment.settled) {
                escLines.push('Settled Amount: ' + c.escrow_payment.settled_amount + ' on ' + (c.escrow_payment.settled_at || '—'));
            }
            addSection('Escrow & Payment Status', escLines);

            // Status-appropriate Governance Actions
            var actionWrap = document.createElement('div');
            actionWrap.style.marginTop = '12px';
            actionWrap.style.paddingTop = '12px';
            actionWrap.style.borderTop = '1px solid var(--adm-border)';

            function buildPostForm(actionName, btnLabel, btnClass, extraInputs) {
                var f = document.createElement('form');
                f.method = 'POST';
                f.action = ADM_BASE_URL + '/admin.php?tab=campaigns';
                f.style.display = 'inline';
                var inputs = Object.assign({
                    csrf_token: ADM_CSRF_TOKEN,
                    action: actionName,
                    campaign_id: String(c.id)
                }, extraInputs || {});
                Object.keys(inputs).forEach(function (k) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = k;
                    inp.value = inputs[k];
                    f.appendChild(inp);
                });
                var b = document.createElement('button');
                b.type = 'submit';
                b.className = btnClass;
                b.textContent = btnLabel;
                f.appendChild(b);
                return f;
            }

            if (['SETTLED', 'CLOSED', 'CANCELLED', 'REJECTED'].indexOf(String(c.status || '').toUpperCase()) === -1) {
                var noteInput = document.createElement('input');
                noteInput.type = 'text';
                noteInput.className = 'adm-input';
                noteInput.placeholder = 'Optional moderation notes / reason for suspending or removing campaign...';
                noteInput.style.width = '100%';
                noteInput.style.marginBottom = '8px';
                actionWrap.appendChild(noteInput);

                var modalErr = document.createElement('div');
                modalErr.className = 'adm-inline-error';
                modalErr.style.marginBottom = '8px';
                actionWrap.appendChild(modalErr);

                var btnBar = document.createElement('div');
                btnBar.style.display = 'flex';
                btnBar.style.gap = '8px';
                btnBar.style.flexWrap = 'wrap';
                btnBar.style.justifyContent = 'space-between';

                var leftBtns = document.createElement('div');
                leftBtns.style.display = 'flex';
                leftBtns.style.gap = '6px';
                leftBtns.style.flexWrap = 'wrap';

                var fSusp = buildPostForm('suspend_campaign', 'Suspend Campaign', 'adm-btn adm-btn-amber adm-btn-sm', { admin_notes: '' });
                fSusp.onsubmit = function () { fSusp.admin_notes.value = noteInput.value.trim() || 'Suspended by administrator'; return true; };

                var fRem = buildPostForm('cancel_campaign', 'Remove Campaign', 'adm-btn adm-btn-danger adm-btn-sm', { admin_notes: '' });
                fRem.onsubmit = function () { fRem.admin_notes.value = noteInput.value.trim() || 'Removed by administrator'; return true; };

                leftBtns.appendChild(fSusp);
                leftBtns.appendChild(fRem);

                var closeOnly = document.createElement('button');
                closeOnly.type = 'button';
                closeOnly.className = 'adm-btn adm-btn-outline adm-btn-sm';
                closeOnly.textContent = 'Close & Return';
                closeOnly.onclick = admCloseModal;

                btnBar.appendChild(leftBtns);
                btnBar.appendChild(closeOnly);
                actionWrap.appendChild(btnBar);
            } else {
                var stdBar = document.createElement('div');
                stdBar.style.display = 'flex';
                stdBar.style.justifyContent = 'space-between';
                stdBar.style.alignItems = 'center';
                stdBar.style.flexWrap = 'wrap';
                stdBar.style.gap = '8px';

                var quickLinks = document.createElement('div');
                quickLinks.style.display = 'flex';
                quickLinks.style.gap = '8px';
                quickLinks.style.flexWrap = 'wrap';

                if (c.status === 'READY_FOR_RELEASE') {
                    quickLinks.appendChild(buildPostForm('release_escrow', 'Release Escrow Payout', 'adm-btn adm-btn-gold adm-btn-sm'));
                }
                if (['SETTLED', 'CANCELLED', 'REJECTED', 'CLOSED'].indexOf(c.status) === -1) {
                    quickLinks.appendChild(buildPostForm('cancel_campaign', 'Cancel Campaign', 'adm-btn adm-btn-danger adm-btn-sm', { admin_notes: 'Cancelled via Campaign Governance View' }));
                }
                if (c.status === 'VERIFYING' || c.status === 'CONTENT_SUBMITTED' || c.status === 'REVIEW_REQUIRED') {
                    var verLink = document.createElement('a');
                    verLink.href = ADM_BASE_URL + '/admin.php?tab=verification';
                    verLink.className = 'adm-btn adm-btn-outline adm-btn-sm';
                    verLink.textContent = 'Inspect Verification';
                    quickLinks.appendChild(verLink);
                }
                var fullLink = document.createElement('a');
                fullLink.href = ADM_BASE_URL + '/campaigns/view.php?id=' + c.id;
                fullLink.className = 'adm-btn adm-btn-outline adm-btn-sm';
                fullLink.textContent = 'Full Campaign Page';
                quickLinks.appendChild(fullLink);

                var retBtn = document.createElement('button');
                retBtn.type = 'button';
                retBtn.className = 'adm-btn adm-btn-gold adm-btn-sm';
                retBtn.textContent = 'Close & Return';
                retBtn.onclick = admCloseModal;

                stdBar.appendChild(quickLinks);
                stdBar.appendChild(retBtn);
                actionWrap.appendChild(stdBar);
            }

            bodyEl.appendChild(actionWrap);
        })
        .catch(function () {
            titleEl.textContent = 'Campaign Load Error';
            bodyEl.innerHTML = '<div style="padding:12px 0;color:#B91C1C;font-size:0.86rem;">Failed to retrieve campaign details from server.</div><div style="display:flex;justify-content:flex-end;margin-top:12px;"><button type="button" class="adm-btn adm-btn-outline adm-btn-sm" onclick="admCloseModal()">Close</button></div>';
            admShowToast('Failed to load campaign details.', 'error');
        });
}

function admOpenUserProfile(userId) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) {
        card.classList.remove('wide');
        card.classList.add('profile-wide');
    }
    titleEl.textContent = 'User Profile — Loading...';
    bodyEl.innerHTML = '<div style="padding:18px 0;font-size:0.88rem;color:#64748B;">Fetching user details from MySQL...</div>';
    backdrop.classList.add('is-open');

    fetch(ADM_BASE_URL + '/admin.php?tab=users&user_profile_id=' + encodeURIComponent(userId), { credentials: 'same-origin' })
        .then(function (resp) {
            if (!resp.ok) throw new Error('Unable to load user profile');
            return resp.json();
        })
        .then(function (u) {
            titleEl.textContent = 'User Profile — ' + u.name + ' (#' + u.id + ')';
            bodyEl.innerHTML = '';

            function statusClass(s) {
                s = String(s || '').toUpperCase();
                if (['ACTIVE', 'VERIFIED', 'SETTLED', 'APPROVED', 'READY FOR RELEASE'].indexOf(s) !== -1) return 'green';
                if (['FLAGGED', 'VERIFYING', 'PENDING', 'INCONCLUSIVE'].indexOf(s) !== -1) return 'amber';
                if (['SUSPENDED', 'FAILED', 'REJECTED', 'CANCELLED', 'REVIEW REQUIRED'].indexOf(s) !== -1) return 'red';
                return 'navy';
            }

            // 1. PROFILE HEADER
            var header = document.createElement('div');
            header.className = 'adm-prof-header';

            var ident = document.createElement('div');
            ident.className = 'adm-prof-identity';

            var avatar = document.createElement('img');
            avatar.className = 'adm-prof-avatar';
            avatar.src = u.avatar_url;
            avatar.alt = u.name;
            avatar.onerror = function () {
                this.onerror = null;
                this.src = 'https://ui-avatars.com/api/?background=061A38&color=F2B705&bold=true&name=' + encodeURIComponent(u.name || 'CT');
            };
            ident.appendChild(avatar);

            var identMeta = document.createElement('div');
            var nm = document.createElement('div');
            nm.style.fontSize = '1.08rem';
            nm.style.fontWeight = '800';
            nm.style.color = '#061A38';
            nm.textContent = u.name;
            var em = document.createElement('div');
            em.style.fontSize = '0.82rem';
            em.style.color = '#475569';
            em.textContent = u.email;

            var badges = document.createElement('div');
            badges.className = 'adm-prof-meta-badges';
            var rPill = document.createElement('span');
            rPill.className = 'adm-pill ' + (u.role === 'ADMIN' ? 'gold' : 'navy');
            rPill.textContent = u.role;
            var sPill = document.createElement('span');
            var isSusp = String(u.status || '').toUpperCase() === 'SUSPENDED';
            sPill.className = 'adm-pill ' + (isSusp ? 'red' : 'green');
            sPill.textContent = isSusp ? 'Suspended' : 'Active';
            badges.appendChild(rPill);
            badges.appendChild(sPill);
            var pBadge = document.createElement('span');
            pBadge.style.fontSize = '0.76rem';
            pBadge.style.fontWeight = '600';
            pBadge.style.color = '#142B49';
            pBadge.textContent = u.platform + ' • ' + u.handle;
            badges.appendChild(pBadge);

            identMeta.appendChild(nm);
            identMeta.appendChild(em);
            identMeta.appendChild(badges);
            ident.appendChild(identMeta);
            header.appendChild(ident);

            var rightMeta = document.createElement('div');
            rightMeta.style.textAlign = 'right';
            rightMeta.style.fontSize = '0.76rem';
            rightMeta.style.color = '#475569';
            rightMeta.innerHTML = '<div>Joined: <strong style="color:#061A38;"></strong></div><div>Balance: <strong style="color:#15803D;font-family:\'JetBrains Mono\',monospace;"></strong></div>';
            rightMeta.querySelectorAll('strong')[0].textContent = u.registered_at;
            rightMeta.querySelectorAll('strong')[1].textContent = u.simulated_balance;
            header.appendChild(rightMeta);

            bodyEl.appendChild(header);

            // Preserve Bio & Moderation History
            if (u.bio) {
                var bioBox = document.createElement('div');
                bioBox.style.fontSize = '0.83rem';
                bioBox.style.color = 'var(--adm-text)';
                bioBox.style.background = 'var(--adm-bg)';
                bioBox.style.border = '1px solid var(--adm-border)';
                bioBox.style.borderRadius = '8px';
                bioBox.style.padding = '9px 12px';
                bioBox.style.marginBottom = '12px';
                var bioLbl = document.createElement('strong');
                bioLbl.style.color = 'var(--adm-navy)';
                bioLbl.textContent = 'Profile Bio: ';
                bioBox.appendChild(bioLbl);
                bioBox.appendChild(document.createTextNode(u.bio));
                bodyEl.appendChild(bioBox);
            }

            if (u.moderation_history && u.moderation_history.length > 0) {
                var modWrap = document.createElement('div');
                modWrap.style.padding = '10px 12px';
                modWrap.style.borderRadius = '8px';
                modWrap.style.background = 'var(--adm-amber-bg)';
                modWrap.style.border = '1px solid rgba(242,183,5,0.45)';
                modWrap.style.marginBottom = '14px';
                modWrap.style.fontSize = '0.8rem';
                modWrap.style.color = 'var(--adm-amber)';
                var mh = document.createElement('div');
                mh.style.fontWeight = '700';
                mh.style.marginBottom = '4px';
                mh.textContent = 'Account Status & Activity History';
                modWrap.appendChild(mh);
                u.moderation_history.forEach(function (m) {
                    var line = document.createElement('div');
                    line.textContent = (m.at || 'Logged') + ': ' + (m.note || 'Status updated');
                    modWrap.appendChild(line);
                });
                bodyEl.appendChild(modWrap);
            }

            // 5. CAMPAIGN SUMMARY (Compact Stat Cards)
            var statsGrid = document.createElement('div');
            statsGrid.className = 'adm-prof-stats';
            [
                ['Total Campaigns', String(u.campaign_summary.total)],
                ['Active Campaigns', String(u.campaign_summary.active)],
                ['Completed / Settled', String(u.campaign_summary.settled)],
                [u.campaign_summary.volume_label || 'Total Volume', u.campaign_summary.total_volume]
            ].forEach(function (pair) {
                var sc = document.createElement('div');
                sc.className = 'adm-prof-stat-card';
                var sl = document.createElement('div');
                sl.className = 'adm-prof-stat-label';
                sl.textContent = pair[0];
                var sv = document.createElement('div');
                sv.className = 'adm-prof-stat-val';
                sv.textContent = pair[1];
                sc.appendChild(sl);
                sc.appendChild(sv);
                statsGrid.appendChild(sc);
            });
            bodyEl.appendChild(statsGrid);

            // Lightbox / Larger Preview Container inside Modal (used by Content Preview & Verification Evidence)
            var lightbox = document.createElement('div');
            lightbox.className = 'adm-prof-lightbox';
            lightbox.id = 'admProfLightbox';
            bodyEl.appendChild(lightbox);

            function openProfLightbox(titleTxt, imgUrl, embedUrl, externalUrl) {
                lightbox.innerHTML = '';
                var topRow = document.createElement('div');
                topRow.style.display = 'flex';
                topRow.style.justifyContent = 'space-between';
                topRow.style.alignItems = 'center';
                topRow.style.marginBottom = '8px';
                var lt = document.createElement('strong');
                lt.style.fontSize = '0.84rem';
                lt.style.color = '#F2B705';
                lt.textContent = titleTxt;
                var lc = document.createElement('button');
                lc.type = 'button';
                lc.className = 'adm-btn adm-btn-outline adm-btn-sm';
                lc.textContent = 'Close Preview';
                lc.onclick = function () { lightbox.classList.remove('is-open'); lightbox.innerHTML = ''; };
                topRow.appendChild(lt);
                topRow.appendChild(lc);
                lightbox.appendChild(topRow);

                if (embedUrl) {
                    var iframe = document.createElement('iframe');
                    iframe.src = embedUrl;
                    iframe.style.width = '100%';
                    iframe.style.height = '300px';
                    iframe.style.border = '0';
                    iframe.style.borderRadius = '8px';
                    iframe.allowFullscreen = true;
                    lightbox.appendChild(iframe);
                } else if (imgUrl) {
                    var bigImg = document.createElement('img');
                    bigImg.src = imgUrl;
                    bigImg.alt = titleTxt;
                    bigImg.style.width = '100%';
                    bigImg.style.maxHeight = '320px';
                    bigImg.style.objectFit = 'contain';
                    bigImg.style.borderRadius = '8px';
                    lightbox.appendChild(bigImg);
                }

                if (externalUrl) {
                    var linkBar = document.createElement('div');
                    linkBar.style.marginTop = '8px';
                    linkBar.style.textAlign = 'right';
                    var ext = document.createElement('a');
                    ext.href = externalUrl;
                    ext.target = '_blank';
                    ext.rel = 'noopener noreferrer';
                    ext.className = 'adm-btn adm-btn-gold adm-btn-sm';
                    ext.textContent = 'Open Original Post';
                    linkBar.appendChild(ext);
                    lightbox.appendChild(linkBar);
                }
                lightbox.classList.add('is-open');
                lightbox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }

            // 2. SOCIAL MEDIA & CONTENT PREVIEW
            var contentSec = document.createElement('div');
            contentSec.className = 'adm-prof-section';
            var contentHead = document.createElement('div');
            contentHead.className = 'adm-prof-section-head';
            contentHead.innerHTML = '<span>Social Media &amp; Content Previews</span><span style="color:#64748B;font-weight:600;">' + (u.content_previews ? u.content_previews.length : 0) + ' submitted post(s)</span>';
            contentSec.appendChild(contentHead);

            if (!u.content_previews || u.content_previews.length === 0) {
                var emptyCP = document.createElement('div');
                emptyCP.style.padding = '12px';
                emptyCP.style.background = 'var(--adm-bg)';
                emptyCP.style.border = '1px solid var(--adm-border)';
                emptyCP.style.borderRadius = '8px';
                emptyCP.style.fontSize = '0.82rem';
                emptyCP.style.color = 'var(--adm-muted)';
                emptyCP.textContent = 'No social media deliverable links submitted for this account yet.';
                contentSec.appendChild(emptyCP);
            } else {
                var cpGrid = document.createElement('div');
                cpGrid.className = 'adm-prof-grid-2';
                u.content_previews.forEach(function (cp) {
                    var cardEl = document.createElement('div');
                    cardEl.className = 'adm-prof-card';

                    var thumbBox = document.createElement('div');
                    thumbBox.className = 'adm-prof-thumb-box';
                    if (cp.thumbnail_url) {
                        var img = document.createElement('img');
                        img.src = cp.thumbnail_url;
                        img.alt = cp.campaign_title;
                        thumbBox.appendChild(img);
                    } else {
                        var fb = document.createElement('div');
                        fb.className = 'adm-prof-thumb-fallback';
                        fb.innerHTML = '<div style="font-size:0.68rem;font-weight:700;color:#F2B705;text-transform:uppercase;"></div><div style="font-family:\'JetBrains Mono\',monospace;font-size:0.78rem;margin-top:4px;word-break:break-all;"></div>';
                        fb.querySelectorAll('div')[0].textContent = cp.platform + ' Post';
                        fb.querySelectorAll('div')[1].textContent = cp.host;
                        thumbBox.appendChild(fb);
                    }
                    var cpStatus = document.createElement('span');
                    cpStatus.className = 'adm-pill ' + statusClass(cp.status);
                    cpStatus.style.position = 'absolute';
                    cpStatus.style.top = '8px';
                    cpStatus.style.right = '8px';
                    cpStatus.textContent = cp.status;
                    thumbBox.appendChild(cpStatus);
                    cardEl.appendChild(thumbBox);

                    var cb = document.createElement('div');
                    cb.className = 'adm-prof-card-body';
                    var ct = document.createElement('div');
                    ct.style.fontWeight = '700';
                    ct.style.fontSize = '0.82rem';
                    ct.style.color = 'var(--adm-navy)';
                    ct.textContent = cp.campaign_title;
                    var cm = document.createElement('div');
                    cm.style.fontSize = '0.72rem';
                    cm.style.color = 'var(--adm-muted)';
                    cm.textContent = cp.platform + ' • Submitted ' + cp.submitted_at;

                    var btnRow = document.createElement('div');
                    btnRow.style.display = 'flex';
                    btnRow.style.gap = '6px';
                    btnRow.style.marginTop = 'auto';
                    btnRow.style.paddingTop = '4px';

                    if (cp.content_url) {
                        var viewPost = document.createElement('a');
                        viewPost.href = cp.content_url;
                        viewPost.target = '_blank';
                        viewPost.rel = 'noopener noreferrer';
                        viewPost.className = 'adm-btn adm-btn-gold adm-btn-sm';
                        viewPost.textContent = 'View Post';
                        btnRow.appendChild(viewPost);
                    }
                    if (cp.embed_url || cp.thumbnail_url) {
                        var embedBtn = document.createElement('button');
                        embedBtn.type = 'button';
                        embedBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
                        embedBtn.textContent = cp.embed_url ? 'Embed Preview' : 'Larger Preview';
                        embedBtn.onclick = function () {
                            openProfLightbox(cp.campaign_title, cp.thumbnail_url, cp.embed_url, cp.content_url);
                        };
                        btnRow.appendChild(embedBtn);
                    }

                    cb.appendChild(ct);
                    cb.appendChild(cm);
                    cb.appendChild(btnRow);
                    cardEl.appendChild(cb);
                    cpGrid.appendChild(cardEl);
                });
                contentSec.appendChild(cpGrid);
            }
            bodyEl.appendChild(contentSec);

            // 3. CAMPAIGN PORTFOLIO
            var portSec = document.createElement('div');
            portSec.className = 'adm-prof-section';
            var portHead = document.createElement('div');
            portHead.className = 'adm-prof-section-head';
            portHead.innerHTML = '<span>Campaign Portfolio</span><span style="color:#64748B;font-weight:600;">Showing up to 6 recent deals</span>';
            portSec.appendChild(portHead);

            if (!u.campaigns || u.campaigns.length === 0) {
                var emptyC = document.createElement('div');
                emptyC.style.padding = '12px';
                emptyC.style.background = 'var(--adm-bg)';
                emptyC.style.border = '1px solid var(--adm-border)';
                emptyC.style.borderRadius = '8px';
                emptyC.style.fontSize = '0.82rem';
                emptyC.style.color = 'var(--adm-muted)';
                emptyC.textContent = 'No sponsorship campaigns associated with this account yet.';
                portSec.appendChild(emptyC);
            } else {
                var portGrid = document.createElement('div');
                portGrid.className = 'adm-prof-grid-2';
                u.campaigns.forEach(function (c) {
                    var pc = document.createElement('div');
                    pc.className = 'adm-prof-card';

                    var pThumb = document.createElement('div');
                    pThumb.className = 'adm-prof-thumb-box';
                    pThumb.style.height = '92px';
                    if (c.thumbnail_url) {
                        var pImg = document.createElement('img');
                        pImg.src = c.thumbnail_url;
                        pImg.alt = c.title;
                        pThumb.appendChild(pImg);
                    } else {
                        var pFb = document.createElement('div');
                        pFb.className = 'adm-prof-thumb-fallback';
                        pFb.innerHTML = '<div style="font-size:0.68rem;font-weight:700;color:#F2B705;text-transform:uppercase;"></div><div style="font-size:0.78rem;margin-top:2px;color:#E2E8F0;"></div>';
                        pFb.querySelectorAll('div')[0].textContent = c.platform;
                        pFb.querySelectorAll('div')[1].textContent = c.category || 'Sponsorship Brief';
                        pThumb.appendChild(pFb);
                    }
                    var stPill = document.createElement('span');
                    stPill.className = 'adm-pill ' + statusClass(c.status);
                    stPill.style.position = 'absolute';
                    stPill.style.top = '8px';
                    stPill.style.right = '8px';
                    stPill.textContent = c.status;
                    pThumb.appendChild(stPill);
                    pc.appendChild(pThumb);

                    var pcb = document.createElement('div');
                    pcb.className = 'adm-prof-card-body';
                    var pt = document.createElement('div');
                    pt.style.fontWeight = '700';
                    pt.style.fontSize = '0.82rem';
                    pt.style.color = 'var(--adm-navy)';
                    pt.textContent = '#' + c.id + ' ' + c.title;
                    var pSub = document.createElement('div');
                    pSub.style.fontSize = '0.73rem';
                    pSub.style.color = 'var(--adm-muted)';
                    pSub.textContent = 'Brand: ' + (c.brand_name || 'Brand Sponsor') + ' • Deadline: ' + c.deadline;
                    var pFoot = document.createElement('div');
                    pFoot.style.display = 'flex';
                    pFoot.style.justifyContent = 'space-between';
                    pFoot.style.alignItems = 'center';
                    pFoot.style.marginTop = 'auto';
                    pFoot.innerHTML = '<span style="font-family:\'JetBrains Mono\',monospace;font-weight:700;font-size:0.8rem;color:var(--adm-text);"></span>';
                    pFoot.querySelector('span').textContent = c.budget_formatted;

                    pcb.appendChild(pt);
                    pcb.appendChild(pSub);
                    pcb.appendChild(pFoot);
                    pc.appendChild(pcb);
                    portGrid.appendChild(pc);
                });
                portSec.appendChild(portGrid);
            }
            bodyEl.appendChild(portSec);

            // 4. VERIFICATION EVIDENCE (Real Checkpoints, Previous vs Latest Comparison & Preview)
            var evSec = document.createElement('div');
            evSec.className = 'adm-prof-section';
            var evHead = document.createElement('div');
            evHead.className = 'adm-prof-section-head';
            evHead.innerHTML = '<span>Verification Evidence &amp; Retention Checks</span><span style="color:#64748B;font-weight:600;">Database probe logs</span>';
            evSec.appendChild(evHead);

            if (!u.verification_evidence || u.verification_evidence.length === 0) {
                var emptyEv = document.createElement('div');
                emptyEv.style.padding = '12px';
                emptyEv.style.background = 'var(--adm-bg)';
                emptyEv.style.border = '1px solid var(--adm-border)';
                emptyEv.style.borderRadius = '8px';
                emptyEv.style.fontSize = '0.82rem';
                emptyEv.style.color = 'var(--adm-muted)';
                emptyEv.textContent = 'No verification logs or deliverable evidence recorded for this user yet.';
                evSec.appendChild(emptyEv);
            } else {
                u.verification_evidence.slice(0, 4).forEach(function (ev) {
                    var box = document.createElement('div');
                    box.className = 'adm-prof-evidence-box';

                    var top = document.createElement('div');
                    top.style.display = 'flex';
                    top.style.justifyContent = 'space-between';
                    top.style.alignItems = 'center';
                    top.style.gap = '10px';
                    top.style.flexWrap = 'wrap';

                    var leftT = document.createElement('div');
                    var evTitle = document.createElement('strong');
                    evTitle.style.color = '#061A38';
                    evTitle.style.fontSize = '0.83rem';
                    evTitle.textContent = ev.campaign_title;
                    var evMeta = document.createElement('div');
                    evMeta.style.fontSize = '0.72rem';
                    evMeta.style.color = '#64748B';
                    evMeta.textContent = 'Submitted: ' + ev.submitted_at + ' • Checkpoints Logged: ' + ev.total_checks;
                    leftT.appendChild(evTitle);
                    leftT.appendChild(evMeta);

                    var rightActions = document.createElement('div');
                    rightActions.style.display = 'flex';
                    rightActions.style.gap = '6px';
                    rightActions.style.alignItems = 'center';
                    var dPill = document.createElement('span');
                    dPill.className = 'adm-pill ' + statusClass(ev.deliverable_status);
                    dPill.textContent = ev.deliverable_status;
                    rightActions.appendChild(dPill);

                    if (ev.thumbnail_url) {
                        var zoomBtn = document.createElement('button');
                        zoomBtn.type = 'button';
                        zoomBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
                        zoomBtn.textContent = 'Larger Preview';
                        zoomBtn.onclick = function () {
                            openProfLightbox('Deliverable Preview — ' + ev.campaign_title, ev.thumbnail_url, null, ev.content_url);
                        };
                        rightActions.appendChild(zoomBtn);
                    }
                    top.appendChild(leftT);
                    top.appendChild(rightActions);
                    box.appendChild(top);

                    // Previous vs Latest Check Comparison (whenever probe logs exist)
                    if (ev.latest_check || ev.previous_check) {
                        var cmp = document.createElement('div');
                        cmp.className = 'adm-prof-compare-grid';

                        function buildChkCell(heading, chk) {
                            var c = document.createElement('div');
                            c.className = 'adm-prof-compare-cell';
                            var h = document.createElement('div');
                            h.style.fontWeight = '700';
                            h.style.color = '#061A38';
                            h.style.marginBottom = '3px';
                            h.textContent = heading;
                            c.appendChild(h);
                            if (!chk) {
                                var empty = document.createElement('div');
                                empty.style.color = '#64748B';
                                empty.textContent = 'Only one checkpoint recorded so far.';
                                c.appendChild(empty);
                            } else {
                                var d1 = document.createElement('div');
                                d1.textContent = chk.stage + ' • ' + chk.status + ' (' + chk.http_code + ')';
                                var d2 = document.createElement('div');
                                d2.style.color = '#64748B';
                                d2.textContent = chk.executed_at + (chk.latency !== '—' ? ' • ' + chk.latency : '');
                                var d3 = document.createElement('div');
                                d3.style.color = '#475569';
                                d3.style.marginTop = '2px';
                                d3.textContent = chk.summary;
                                c.appendChild(d1);
                                c.appendChild(d2);
                                c.appendChild(d3);
                            }
                            return c;
                        }

                        cmp.appendChild(buildChkCell('Previous Checkpoint', ev.previous_check));
                        cmp.appendChild(buildChkCell('Latest Checkpoint', ev.latest_check));
                        box.appendChild(cmp);
                    } else {
                        var noLogs = document.createElement('div');
                        noLogs.style.fontSize = '0.75rem';
                        noLogs.style.color = '#64748B';
                        noLogs.style.marginTop = '6px';
                        noLogs.textContent = 'No automated verification probe checkpoints executed yet.';
                        box.appendChild(noLogs);
                    }

                    evSec.appendChild(box);
                });
            }
            bodyEl.appendChild(evSec);

            var footerBar = document.createElement('div');
            footerBar.style.display = 'flex';
            footerBar.style.justifyContent = 'flex-end';
            footerBar.style.paddingTop = '10px';
            footerBar.style.borderTop = '1px solid var(--adm-border)';
            var backBtn = document.createElement('button');
            backBtn.type = 'button';
            backBtn.className = 'adm-btn adm-btn-gold adm-btn-sm';
            backBtn.textContent = 'Close & Return to Users';
            backBtn.onclick = admCloseModal;
            footerBar.appendChild(backBtn);
            bodyEl.appendChild(footerBar);
        })
        .catch(function () {
            titleEl.textContent = 'Profile Error';
            bodyEl.innerHTML = '<div style="padding:12px 0;color:#B91C1C;font-size:0.86rem;">Failed to load user profile from database.</div>';
            admShowToast('Failed to load user profile from database.', 'error');
        });
}

function admOpenVerificationReviewModal(campaignId, campaignTitle, decision) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) { card.classList.remove('wide'); card.classList.remove('profile-wide'); }
    var isFlag = (decision === 'FLAGGED');
    titleEl.textContent = (isFlag ? 'Flag Deliverable for Review' : 'Reject Deliverable') + ' — #' + campaignId;
    bodyEl.innerHTML = '';

    var p = document.createElement('p');
    p.style.fontSize = '0.86rem';
    p.style.color = '#142B49';
    p.style.marginBottom = '10px';
    p.textContent = (isFlag ? 'Flagging ' : 'Rejecting ') + '"' + campaignTitle + '" records your manual review in verification_logs, moves the campaign to REVIEW_REQUIRED, and notifies both parties.';
    bodyEl.appendChild(p);

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = ADM_BASE_URL + '/admin.php?tab=verification';

    [['csrf_token', ADM_CSRF_TOKEN], ['action', 'manual_verify_deliverable'], ['campaign_id', String(campaignId)], ['decision', decision]].forEach(function (pair) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = pair[0]; h.value = pair[1];
        form.appendChild(h);
    });

    var ta = document.createElement('textarea');
    ta.name = 'review_notes';
    ta.className = 'adm-modal-textarea';
    ta.placeholder = isFlag ? 'Enter reason for flagging this post for review...' : 'Enter reason for rejecting this deliverable...';
    form.appendChild(ta);

    var errEl = document.createElement('div');
    errEl.className = 'adm-inline-error';
    form.appendChild(errEl);

    form.onsubmit = function () {
        if (!ta.value.trim()) {
            errEl.textContent = 'Admin remarks are required.';
            ta.focus();
            return false;
        }
        return true;
    };

    var foot = document.createElement('div');
    foot.style.display = 'flex'; foot.style.justifyContent = 'flex-end'; foot.style.gap = '8px'; foot.style.marginTop = '12px';
    var cancel = document.createElement('button');
    cancel.type = 'button'; cancel.className = 'adm-btn adm-btn-outline adm-btn-sm'; cancel.textContent = 'Cancel';
    cancel.onclick = admCloseModal;
    var sub = document.createElement('button');
    sub.type = 'submit';
    sub.className = isFlag ? 'adm-btn adm-btn-amber adm-btn-sm' : 'adm-btn adm-btn-danger adm-btn-sm';
    sub.textContent = isFlag ? 'Submit Flag' : 'Confirm Reject';
    foot.appendChild(cancel); foot.appendChild(sub);
    form.appendChild(foot);
    bodyEl.appendChild(form);
    backdrop.classList.add('is-open');
    setTimeout(function () { ta.focus(); }, 30);
}

var admSnapZoomState = { scale: 1, fit: true };

function admApplySnapshotZoom() {
    var canvas = document.getElementById('admSnapCanvas');
    var img = document.getElementById('admSnapViewerImg');
    var pct = document.getElementById('admSnapZoomPct');
    if (!canvas || !img || !pct) return;
    if (admSnapZoomState.fit) {
        canvas.classList.add('is-fit');
        img.style.transform = 'none';
        img.style.width = '';
        pct.textContent = 'Fit';
    } else {
        canvas.classList.remove('is-fit');
        img.style.transform = 'scale(' + admSnapZoomState.scale.toFixed(2) + ')';
        pct.textContent = Math.round(admSnapZoomState.scale * 100) + '%';
    }
}

function admCloseSnapshotViewer() {
    var bd = document.getElementById('admSnapViewerBackdrop');
    if (bd) bd.classList.remove('is-open');
}

function admOpenSnapshotViewer(info) {
    var bd = document.getElementById('admSnapViewerBackdrop');
    var stEl = document.getElementById('admSnapViewerStage');
    var tiEl = document.getElementById('admSnapViewerTitle');
    var mtEl = document.getElementById('admSnapViewerMeta');
    var urlEl = document.getElementById('admSnapViewerUrl');
    var tsEl = document.getElementById('admSnapViewerTs');
    var dlBtn = document.getElementById('admSnapDownloadBtn');
    var inspBtn = document.getElementById('admSnapOpenInspectBtn');
    var stateEl = document.getElementById('admSnapState');
    var img = document.getElementById('admSnapViewerImg');
    if (!bd || !img || !stateEl) return;

    info = info || {};
    stEl.textContent = info.stage || 'Playwright Screenshot Capture';
    tiEl.textContent = info.campaign_title || 'Screenshot Preview';
    mtEl.textContent = 'Creator: ' + (info.creator_name || 'Creator');
    urlEl.href = info.content_url || '#';
    urlEl.textContent = info.content_url || '';
    urlEl.style.display = info.content_url ? 'inline-block' : 'none';
    tsEl.textContent = 'Captured: ' + (info.captured_at || '—');

    if (info.download_url) {
        dlBtn.href = info.download_url;
        dlBtn.style.display = 'inline-flex';
    } else {
        dlBtn.style.display = 'none';
    }
    if (info.campaign_id) {
        inspBtn.style.display = 'inline-flex';
        inspBtn.onclick = function () {
            admCloseSnapshotViewer();
            admOpenVerificationEvidence(info.campaign_id);
        };
    } else {
        inspBtn.style.display = 'none';
    }

    admSnapZoomState.fit = true;
    admSnapZoomState.scale = 1;
    admApplySnapshotZoom();

    img.style.display = 'none';
    img.src = '';
    stateEl.style.display = 'block';
    stateEl.textContent = 'Loading captured Playwright screenshot...';

    if (!info.image_url) {
        stateEl.textContent = 'Screenshot unavailable — no captured evidence file exists.';
        bd.classList.add('is-open');
        return;
    }

    img.onload = function () {
        stateEl.style.display = 'none';
        img.style.display = 'block';
        admApplySnapshotZoom();
    };
    img.onerror = function () {
        img.style.display = 'none';
        stateEl.style.display = 'block';
        stateEl.textContent = 'Screenshot unavailable — image file could not be loaded.';
    };
    img.src = info.image_url;
    bd.classList.add('is-open');
}

(function initSnapViewerControls() {
    var zi = document.getElementById('admSnapZoomIn');
    var zo = document.getElementById('admSnapZoomOut');
    var z100 = document.getElementById('admSnapReset100');
    var fitBtn = document.getElementById('admSnapFitBtn');
    var bd = document.getElementById('admSnapViewerBackdrop');
    if (zi) zi.onclick = function () {
        admSnapZoomState.fit = false;
        admSnapZoomState.scale = Math.min(2.5, +(admSnapZoomState.scale + 0.25).toFixed(2));
        admApplySnapshotZoom();
    };
    if (zo) zo.onclick = function () {
        admSnapZoomState.fit = false;
        admSnapZoomState.scale = Math.max(0.4, +(admSnapZoomState.scale - 0.25).toFixed(2));
        admApplySnapshotZoom();
    };
    if (z100) z100.onclick = function () {
        admSnapZoomState.fit = false;
        admSnapZoomState.scale = 1;
        admApplySnapshotZoom();
    };
    if (fitBtn) fitBtn.onclick = function () {
        admSnapZoomState.fit = true;
        admApplySnapshotZoom();
    };
    if (bd) bd.addEventListener('click', function (e) {
        if (e.target === bd) admCloseSnapshotViewer();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && bd && bd.classList.contains('is-open')) {
            admCloseSnapshotViewer();
        }
    });
})();

function admOpenVerificationEvidence(campaignId) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) { card.classList.remove('profile-wide'); card.classList.add('wide'); }
    titleEl.textContent = 'Inspect Verification — Loading...';
    bodyEl.innerHTML = '<div style="padding:18px 0;font-size:0.86rem;color:#64748B;">Fetching verification details from MySQL...</div>';
    backdrop.classList.add('is-open');

    fetch(ADM_BASE_URL + '/admin.php?tab=verification&verif_timeline_id=' + encodeURIComponent(campaignId), { credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
            if (!res.ok || !res.d || res.d.error) {
                titleEl.textContent = 'Evidence Not Found';
                bodyEl.innerHTML = '<div style="color:#B91C1C;font-size:0.86rem;">Verification details unavailable.</div>';
                return;
            }
            var v = res.d;
            titleEl.textContent = 'Inspect Verification — ' + v.campaign_title;
            bodyEl.innerHTML = '';

            var makeStatusBadge = function (label, statusKey) {
                var s = String(statusKey || '').toUpperCase();
                var cls = (s === 'VERIFIED' || s === 'CAPTURED' || s === 'RETAINED') ? 'green' : ((s === 'FAILED' || s === 'INVALID_LINK' || s === 'REMOVED') ? 'red' : 'amber');
                var sp = document.createElement('span');
                sp.className = 'adm-pill adm-pill-sm ' + cls;
                sp.textContent = label;
                return sp;
            };

            // 1. Technical Summary Cards (All HTTP / Validation / Capture Errors live cleanly here)
            var sumGrid = document.createElement('div');
            sumGrid.className = 'adm-inspect-summary-grid';

            var linkBox = document.createElement('div');
            linkBox.className = 'adm-inspect-stat-box';
            var lLbl = document.createElement('div');
            lLbl.className = 'adm-inspect-stat-lbl';
            lLbl.textContent = 'Link Check' + (v.link_http_code ? (' • HTTP ' + v.link_http_code) : '');
            linkBox.appendChild(lLbl);
            linkBox.appendChild(makeStatusBadge(v.link_status_label || v.link_status || 'Pending', v.link_status));
            if (v.link_verification_summary) {
                var lDet = document.createElement('div');
                lDet.className = 'adm-inspect-stat-detail';
                lDet.textContent = v.link_verification_summary;
                linkBox.appendChild(lDet);
            }
            sumGrid.appendChild(linkBox);

            var capBox = document.createElement('div');
            capBox.className = 'adm-inspect-stat-box';
            var cLbl = document.createElement('div');
            cLbl.className = 'adm-inspect-stat-lbl';
            cLbl.textContent = 'Capture Status' + (v.capture_state_meta && v.capture_state_meta.url_accessible && !v.capture_state_meta.screenshot_captured ? ' • URL Accessible Only' : '');
            capBox.appendChild(cLbl);
            var capPretty = (v.capture_state_meta && v.capture_state_meta.label)
                ? v.capture_state_meta.label
                : (v.capture_status === 'CAPTURED' ? 'Screenshot Captured' : (v.capture_status === 'CAPTURE_UNAVAILABLE' ? 'Capture Unavailable' : (v.capture_status === 'FAILED' ? 'Capture Failed' : 'Pending')));
            capBox.appendChild(makeStatusBadge(capPretty, v.capture_status));
            if (v.capture_reason) {
                var cDet = document.createElement('div');
                cDet.className = 'adm-inspect-stat-detail';
                cDet.textContent = v.capture_reason;
                capBox.appendChild(cDet);
            }
            if (v.capture_diagnostics && v.capture_diagnostics.normalized_url) {
                var diagInfo = document.createElement('div');
                diagInfo.className = 'adm-inspect-stat-detail';
                diagInfo.style.fontFamily = 'monospace';
                diagInfo.style.fontSize = '0.7rem';
                diagInfo.textContent = 'Canonical: ' + v.capture_diagnostics.normalized_url
                    + ' • Attempts: ' + (v.capture_diagnostics.attempts || 1)
                    + (v.capture_diagnostics.duration_ms ? (' (' + v.capture_diagnostics.duration_ms + 'ms)') : '');
                capBox.appendChild(diagInfo);
            }
            sumGrid.appendChild(capBox);

            var retBox = document.createElement('div');
            retBox.className = 'adm-inspect-stat-box';
            var rLbl = document.createElement('div');
            rLbl.className = 'adm-inspect-stat-lbl';
            rLbl.textContent = 'Retention • Last: ' + (v.link_last_checked_at || 'Pending');
            retBox.appendChild(rLbl);
            var retPretty = v.retention_status === 'RETAINED' ? 'Retained' : (v.retention_status === 'REMOVED' ? 'Removed' : (v.retention_status === 'UNAVAILABLE' ? 'Unavailable' : 'Pending'));
            retBox.appendChild(makeStatusBadge(retPretty, v.retention_status));
            var rDet = document.createElement('div');
            rDet.className = 'adm-inspect-stat-detail';
            rDet.textContent = 'Platform: ' + (v.platform || 'Web') + ' • Deliverable: ' + (v.deliverable_status || 'PENDING');
            retBox.appendChild(rDet);
            sumGrid.appendChild(retBox);

            bodyEl.appendChild(sumGrid);

            var meta = document.createElement('div');
            meta.className = 'adm-inspect-stat-detail';
            meta.style.marginBottom = '10px';
            meta.style.fontSize = '0.8rem';
            meta.textContent = 'Creator: ' + v.creator_name + ' • Brand: ' + v.brand_name + ' • Submitted: ' + v.submitted_at;
            bodyEl.appendChild(meta);

            // Quick Actions row inside Inspect
            var actRow = document.createElement('div');
            actRow.style.display = 'flex'; actRow.style.gap = '8px'; actRow.style.flexWrap = 'wrap'; actRow.style.marginBottom = '12px';

            if (v.content_url) {
                var uA = document.createElement('a');
                uA.href = v.content_url; uA.target = '_blank'; uA.rel = 'noopener noreferrer';
                uA.className = 'adm-btn adm-btn-gold adm-btn-sm';
                uA.textContent = 'Open Deliverable URL';
                actRow.appendChild(uA);
            }

            if (v.deliverable_id) {
                var vcForm = document.createElement('form');
                vcForm.method = 'POST';
                vcForm.action = ADM_BASE_URL + '/admin.php?tab=verification';
                vcForm.style.margin = '0';
                [['csrf_token', ADM_CSRF_TOKEN], ['action', 'run_auto_verify_capture'], ['deliverable_id', String(v.deliverable_id)]].forEach(function (pair) {
                    var hi = document.createElement('input');
                    hi.type = 'hidden'; hi.name = pair[0]; hi.value = pair[1];
                    vcForm.appendChild(hi);
                });
                var vcBtn = document.createElement('button');
                vcBtn.type = 'submit';
                vcBtn.className = 'adm-btn adm-btn-navy adm-btn-sm';
                vcBtn.textContent = 'Verify & Capture';
                vcForm.appendChild(vcBtn);
                actRow.appendChild(vcForm);
            }

            var rcForm = document.createElement('form');
            rcForm.method = 'POST';
            rcForm.action = ADM_BASE_URL + '/admin.php?tab=verification';
            rcForm.style.margin = '0';
            [['csrf_token', ADM_CSRF_TOKEN], ['action', 'run_verification_check'], ['campaign_id', String(campaignId)]].forEach(function (pair) {
                var hi = document.createElement('input');
                hi.type = 'hidden'; hi.name = pair[0]; hi.value = pair[1];
                rcForm.appendChild(hi);
            });
            var rcBtn = document.createElement('button');
            rcBtn.type = 'submit';
            rcBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
            rcBtn.textContent = 'Run Next Checkpoint';
            rcForm.appendChild(rcBtn);
            actRow.appendChild(rcForm);

            var appForm = document.createElement('form');
            appForm.method = 'POST';
            appForm.action = ADM_BASE_URL + '/admin.php?tab=verification';
            appForm.style.margin = '0';
            [['csrf_token', ADM_CSRF_TOKEN], ['action', 'manual_verify_deliverable'], ['campaign_id', String(campaignId)], ['decision', 'VERIFIED'], ['review_notes', 'Approved after administrator inspection']].forEach(function (pair) {
                var hi = document.createElement('input');
                hi.type = 'hidden'; hi.name = pair[0]; hi.value = pair[1];
                appForm.appendChild(hi);
            });
            var appBtn = document.createElement('button');
            appBtn.type = 'submit';
            appBtn.className = 'adm-btn adm-btn-success adm-btn-sm';
            appBtn.textContent = 'Approve Deliverable';
            appForm.appendChild(appBtn);
            actRow.appendChild(appForm);

            var flgBtn = document.createElement('button');
            flgBtn.type = 'button'; flgBtn.className = 'adm-btn adm-btn-amber adm-btn-sm'; flgBtn.textContent = 'Flag';
            flgBtn.onclick = function () { admOpenVerificationReviewModal(campaignId, v.campaign_title || '', 'FLAGGED'); };
            actRow.appendChild(flgBtn);

            var rejBtn = document.createElement('button');
            rejBtn.type = 'button'; rejBtn.className = 'adm-btn adm-btn-danger adm-btn-sm'; rejBtn.textContent = 'Reject';
            rejBtn.onclick = function () { admOpenVerificationReviewModal(campaignId, v.campaign_title || '', 'FAILED'); };
            actRow.appendChild(rejBtn);

            bodyEl.appendChild(actRow);

            if (!v.has_valid_snapshot && v.deliverable_id) {
                var fbBox = document.createElement('div');
                fbBox.style.cssText = 'padding:10px 12px;border-radius:8px;background:#FFFBEB;border:1px solid #FDE68A;margin-bottom:12px;font-size:0.79rem;';
                var fbMsg = document.createElement('div');
                fbMsg.style.cssText = 'color:#92400E;font-weight:700;margin-bottom:6px;';
                fbMsg.textContent = 'Admin Fallback Evidence Upload (When Automated Capture Fails)';
                fbBox.appendChild(fbMsg);
                if (v.instagram_graph_status && v.platform && v.platform.toLowerCase() === 'instagram') {
                    var igNote = document.createElement('div');
                    igNote.style.cssText = 'color:#78350F;font-size:0.73rem;margin-bottom:8px;';
                    igNote.textContent = 'Instagram Graph API: ' + (v.instagram_graph_status.status_note || '');
                    fbBox.appendChild(igNote);
                }
                var upForm = document.createElement('form');
                upForm.method = 'POST';
                upForm.action = ADM_BASE_URL + '/admin.php?tab=verification';
                upForm.enctype = 'multipart/form-data';
                upForm.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;';
                [['csrf_token', ADM_CSRF_TOKEN], ['action', 'upload_evidence_screenshot'], ['campaign_id', String(campaignId)], ['deliverable_id', String(v.deliverable_id)], ['check_number', '99']].forEach(function (pair) {
                    var hi = document.createElement('input');
                    hi.type = 'hidden'; hi.name = pair[0]; hi.value = pair[1];
                    upForm.appendChild(hi);
                });
                var fIn = document.createElement('input');
                fIn.type = 'file'; fIn.name = 'screenshot'; fIn.accept = 'image/png,image/jpeg,image/webp'; fIn.required = true;
                fIn.className = 'adm-input'; fIn.style.cssText = 'max-width:240px;padding:4px 6px;font-size:0.74rem;background:#fff;';
                upForm.appendChild(fIn);
                var upBtn = document.createElement('button');
                upBtn.type = 'submit'; upBtn.className = 'adm-btn adm-btn-navy adm-btn-sm'; upBtn.textContent = 'Upload Manual Evidence';
                upForm.appendChild(upBtn);
                fbBox.appendChild(upForm);
                bodyEl.appendChild(fbBox);
            }

            if (v.admin_notes) {
                var nBox = document.createElement('div');
                nBox.style.padding = '8px 10px'; nBox.style.background = 'var(--adm-amber-bg)'; nBox.style.borderRadius = '6px';
                nBox.style.fontSize = '0.8rem'; nBox.style.color = 'var(--adm-amber)'; nBox.style.marginBottom = '12px';
                nBox.textContent = 'Stored Admin Notes: ' + v.admin_notes;
                bodyEl.appendChild(nBox);
            }

            // 2. Three-Stage Playwright Screenshot History (Initial, 12-Hour, 24-Hour) + Compare Snapshots
            var tsHead = document.createElement('div');
            tsHead.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;';
            var tsTitle = document.createElement('div');
            tsTitle.style.cssText = 'font-size:0.75rem;font-weight:800;text-transform:uppercase;color:var(--adm-navy);';
            tsTitle.textContent = 'Three-Stage Screenshot History & Retention Comparison';
            tsHead.appendChild(tsTitle);
            if (v.comparison) {
                var cStat = document.createElement('span');
                var ov = v.comparison.overall_status || 'IN_PROGRESS';
                cStat.className = 'adm-pill adm-pill-sm ' + (ov === 'RETAINED_ALL_3' ? 'green' : (ov === 'ALERT_OR_FAILURE' ? 'red' : 'amber'));
                cStat.textContent = String(v.comparison.completed_stages || 0) + '/3 Stages Captured';
                tsHead.appendChild(cStat);
            }
            bodyEl.appendChild(tsHead);

            if (v.comparison && v.comparison.headline) {
                var cmpBanner = document.createElement('div');
                var ovCls = v.comparison.overall_status === 'RETAINED_ALL_3' ? 'is-ok' : (v.comparison.overall_status === 'ALERT_OR_FAILURE' ? 'is-alert' : '');
                cmpBanner.className = 'adm-compare-banner ' + ovCls;
                var bStrong = document.createElement('div');
                bStrong.style.fontWeight = '700';
                bStrong.textContent = v.comparison.headline;
                cmpBanner.appendChild(bStrong);
                (v.comparison.notes || []).forEach(function (nt) {
                    var li = document.createElement('div');
                    li.style.fontSize = '0.75rem';
                    li.style.marginTop = '3px';
                    li.textContent = '• ' + nt;
                    cmpBanner.appendChild(li);
                });
                bodyEl.appendChild(cmpBanner);
            }

            if (v.three_stages && v.three_stages.length > 0) {
                var stGrid = document.createElement('div');
                stGrid.className = 'adm-stage-grid';
                v.three_stages.forEach(function (st) {
                    var cardCls = st.image_url ? 'is-captured' : ((st.schedule_state === 'FAILED' || st.schedule_state === 'MISSED' || st.link_status === 'FAILED') ? 'is-alert' : 'is-pending');
                    var sc = document.createElement('div');
                    sc.className = 'adm-stage-card ' + cardCls;
                    sc.setAttribute('data-stage-check', String(st.check_number));

                    var topRow = document.createElement('div');
                    topRow.style.cssText = 'display:flex;justify-content:space-between;align-items:flex-start;gap:6px;';
                    var titleWrap = document.createElement('div');
                    var stTitle = document.createElement('div');
                    stTitle.style.cssText = 'font-size:0.84rem;font-weight:800;color:var(--adm-navy);';
                    stTitle.textContent = String(st.check_number) + '. ' + st.title;
                    var stSub = document.createElement('div');
                    stSub.className = 'adm-inspect-stat-detail';
                    stSub.style.marginTop = '1px';
                    stSub.textContent = st.subtitle || '';
                    titleWrap.appendChild(stTitle);
                    titleWrap.appendChild(stSub);
                    topRow.appendChild(titleWrap);

                    var capBadgeLabel = st.image_url ? 'Captured' : ((st.capture_state_meta && st.capture_state_meta.short_label) ? st.capture_state_meta.short_label : (st.schedule_state === 'MISSED' ? 'Missed' : (st.schedule_state === 'SCHEDULED' ? 'Scheduled' : (st.capture_status === 'FAILED' ? 'Failed' : (st.capture_status === 'CAPTURE_UNAVAILABLE' ? 'Unavailable' : 'Pending')))));
                    var capBadgeCls = st.image_url ? 'green' : ((st.schedule_state === 'FAILED' || st.schedule_state === 'MISSED' || st.capture_status === 'FAILED') ? 'red' : 'amber');
                    var cBadge = document.createElement('span');
                    cBadge.className = 'adm-pill adm-pill-sm ' + capBadgeCls;
                    cBadge.textContent = capBadgeLabel;
                    topRow.appendChild(cBadge);
                    sc.appendChild(topRow);

                    var metaLines = document.createElement('div');
                    metaLines.className = 'adm-inspect-stat-detail';
                    metaLines.style.marginTop = '0';
                    var linkLbl = st.link_status === 'VERIFIED' ? 'Link Available' : (st.link_status === 'FAILED' ? 'Link Failed / Missing' : (st.link_status === 'INACCESSIBLE' ? 'Inaccessible' : 'Pending Check'));
                    metaLines.textContent = linkLbl + (st.http_code ? (' (HTTP ' + st.http_code + ')') : '') + ' • ' + (st.image_url ? ('Captured: ' + st.captured_at_formatted) : ('Scheduled: ' + (st.scheduled_at_formatted || '—')));
                    sc.appendChild(metaLines);

                    if (st.image_url) {
                        var tw = document.createElement('div');
                        tw.className = 'adm-stage-thumb-wrap';
                        var img = document.createElement('img');
                        img.src = st.image_url;
                        img.alt = st.title;
                        img.className = 'adm-stage-thumb';
                        img.onerror = function () {
                            tw.innerHTML = '<div style="padding:12px;text-align:center;font-size:0.75rem;color:#B91C1C;">Screenshot unavailable</div>';
                        };
                        var snapInfo = {
                            campaign_id: v.campaign_id,
                            campaign_title: v.campaign_title,
                            creator_name: v.creator_name,
                            content_url: v.content_url,
                            stage: st.title,
                            captured_at: st.captured_at_formatted,
                            image_url: st.image_url,
                            download_url: st.download_url
                        };
                        tw.onclick = function () { admOpenSnapshotViewer(snapInfo); };
                        sc.appendChild(tw);
                        tw.appendChild(img);

                        var btnBar = document.createElement('div');
                        btnBar.style.cssText = 'display:flex;gap:6px;margin-top:auto;';
                        var vBtn = document.createElement('button');
                        vBtn.type = 'button';
                        vBtn.className = 'adm-btn adm-btn-navy adm-btn-xs';
                        vBtn.textContent = 'View';
                        vBtn.onclick = function () { admOpenSnapshotViewer(snapInfo); };
                        var da = document.createElement('a');
                        da.href = st.download_url;
                        da.className = 'adm-btn adm-btn-gold adm-btn-xs';
                        da.textContent = 'Download';
                        btnBar.appendChild(vBtn);
                        btnBar.appendChild(da);
                        sc.appendChild(btnBar);
                    } else {
                        var empBox = document.createElement('div');
                        empBox.className = 'adm-stage-empty';
                        var eMsg = document.createElement('strong');
                        eMsg.style.color = (st.schedule_state === 'MISSED' || st.schedule_state === 'FAILED') ? '#B91C1C' : '#475569';
                        eMsg.textContent = st.schedule_state === 'SCHEDULED'
                            ? 'Awaiting Scheduled Capture'
                            : (st.schedule_state === 'MISSED' ? 'Missed Scheduled Check' : 'Screenshot Unavailable');
                        var eDet = document.createElement('span');
                        eDet.textContent = st.failure_reason || (st.schedule_state === 'SCHEDULED' ? ('Runs automatically at ' + st.scheduled_at_formatted) : 'No actual screenshot saved for this stage.');
                        empBox.appendChild(eMsg);
                        empBox.appendChild(eDet);
                        sc.appendChild(empBox);
                    }
                    stGrid.appendChild(sc);
                });
                bodyEl.appendChild(stGrid);
            }

            // Side-by-Side Compare Snapshots Feature
            var cmpBox = document.createElement('div');
            cmpBox.className = 'adm-inspect-stat-box';
            cmpBox.style.marginBottom = '12px';
            cmpBox.id = 'admCompareSnapshotsPanel';
            var cmpHdr = document.createElement('div');
            cmpHdr.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;';
            var cmpLbl = document.createElement('div');
            cmpLbl.style.cssText = 'font-size:0.75rem;font-weight:800;text-transform:uppercase;color:var(--adm-navy);';
            cmpLbl.textContent = 'Compare Snapshots (Side-by-Side Retention Verification)';
            cmpHdr.appendChild(cmpLbl);
            cmpBox.appendChild(cmpHdr);

            var capturable = v.capturable_snapshots || [];
            if (capturable.length >= 2) {
                var selBar = document.createElement('div');
                selBar.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:8px;';
                var leftSel = document.createElement('select');
                leftSel.className = 'adm-select';
                leftSel.setAttribute('aria-label', 'Select Earlier Snapshot');
                var rightSel = document.createElement('select');
                rightSel.className = 'adm-select';
                rightSel.setAttribute('aria-label', 'Select Newer Snapshot');
                capturable.forEach(function (cs, idx) {
                    var o1 = document.createElement('option');
                    o1.value = String(idx); o1.textContent = 'Left: ' + cs.label;
                    leftSel.appendChild(o1);
                    var o2 = document.createElement('option');
                    o2.value = String(idx); o2.textContent = 'Right: ' + cs.label;
                    rightSel.appendChild(o2);
                });
                leftSel.value = '0';
                rightSel.value = String(capturable.length - 1);
                selBar.appendChild(leftSel);
                selBar.appendChild(rightSel);
                cmpBox.appendChild(selBar);

                var pairGrid = document.createElement('div');
                pairGrid.className = 'adm-compare-grid';
                cmpBox.appendChild(pairGrid);

                var renderComparePair = function () {
                    pairGrid.innerHTML = '';
                    var sA = capturable[parseInt(leftSel.value, 10) || 0];
                    var sB = capturable[parseInt(rightSel.value, 10) || 0];
                    [
                        { tag: 'Earlier / Baseline', snap: sA },
                        { tag: 'Newer / Comparison', snap: sB }
                    ].forEach(function (entry) {
                        var pane = document.createElement('div');
                        pane.className = 'adm-compare-pane';
                        var pt = document.createElement('div');
                        pt.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:6px;font-size:0.76rem;font-weight:700;';
                        pt.textContent = entry.tag + ': ' + entry.snap.stage;
                        var pSub = document.createElement('div');
                        pSub.className = 'adm-inspect-stat-detail';
                        pSub.style.cssText = 'margin:0 0 6px;font-size:0.72rem;';
                        pSub.textContent = entry.snap.captured_at_formatted + (entry.snap.http_code ? (' • HTTP ' + entry.snap.http_code) : '');
                        var im = document.createElement('img');
                        im.src = entry.snap.image_url;
                        im.alt = entry.snap.stage;
                        im.className = 'adm-compare-img';
                        im.onerror = function () {
                            im.style.display = 'none';
                            var errD = document.createElement('div');
                            errD.className = 'adm-stage-empty';
                            errD.textContent = 'Screenshot unavailable';
                            pane.appendChild(errD);
                        };
                        im.onclick = function () {
                            admOpenSnapshotViewer({
                                campaign_id: v.campaign_id,
                                campaign_title: v.campaign_title,
                                creator_name: v.creator_name,
                                content_url: v.content_url,
                                stage: entry.snap.stage,
                                captured_at: entry.snap.captured_at_formatted,
                                image_url: entry.snap.image_url,
                                download_url: entry.snap.download_url
                            });
                        };
                        pane.appendChild(pt);
                        pane.appendChild(pSub);
                        pane.appendChild(im);
                        pairGrid.appendChild(pane);
                    });
                };
                leftSel.onchange = renderComparePair;
                rightSel.onchange = renderComparePair;
                renderComparePair();
            } else {
                var cHint = document.createElement('div');
                cHint.className = 'adm-inspect-stat-detail';
                cHint.textContent = capturable.length === 1
                    ? '1 screenshot is currently captured. Side-by-side comparison becomes active automatically once a 12-Hour or 24-Hour capture completes.'
                    : 'No valid screenshot captures exist yet to compare side by side.';
                cmpBox.appendChild(cHint);
            }
            bodyEl.appendChild(cmpBox);

            // Older / Additional Capture History (if any Check #4+, Manual Fallback, or Archived Captures exist)
            var olderSnaps = (v.older_snapshots || []).filter(function (os) { return Boolean(os.image_url); });
            if (olderSnaps.length > 0) {
                var oldHead = document.createElement('div');
                oldHead.style.cssText = 'font-size:0.73rem;font-weight:800;text-transform:uppercase;margin-bottom:6px;color:#061A38;';
                oldHead.textContent = 'Older & Additional Capture History (' + olderSnaps.length + ')';
                bodyEl.appendChild(oldHead);
                var oldGrid = document.createElement('div');
                oldGrid.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-bottom:12px;';
                olderSnaps.forEach(function (os) {
                    var oc = document.createElement('div');
                    oc.className = 'adm-inspect-stat-box';
                    var ol = document.createElement('div');
                    ol.style.cssText = 'font-size:0.74rem;font-weight:700;margin-bottom:6px;';
                    ol.textContent = (os.stage || 'Snapshot') + ' • ' + (os.captured_at_formatted || '');
                    oc.appendChild(ol);
                    var oImg = document.createElement('img');
                    oImg.src = os.image_url;
                    oImg.alt = os.stage || 'Archive Snapshot';
                    oImg.style.cssText = 'width:100%;height:120px;object-fit:cover;border-radius:6px;margin-bottom:6px;cursor:pointer;';
                    var osInfo = {
                        campaign_id: v.campaign_id,
                        campaign_title: v.campaign_title,
                        creator_name: v.creator_name,
                        content_url: v.content_url,
                        stage: os.stage,
                        captured_at: os.captured_at_formatted,
                        image_url: os.image_url,
                        download_url: os.download_url
                    };
                    oImg.onclick = function () { admOpenSnapshotViewer(osInfo); };
                    oc.appendChild(oImg);
                    var obar = document.createElement('div');
                    obar.style.cssText = 'display:flex;gap:6px;';
                    var ovb = document.createElement('button');
                    ovb.type = 'button'; ovb.className = 'adm-btn adm-btn-outline adm-btn-xs'; ovb.textContent = 'View';
                    ovb.onclick = function () { admOpenSnapshotViewer(osInfo); };
                    var odb = document.createElement('a');
                    odb.href = os.download_url; odb.className = 'adm-btn adm-btn-gold adm-btn-xs'; odb.textContent = 'Download';
                    obar.appendChild(ovb); obar.appendChild(odb);
                    oc.appendChild(obar);
                    oldGrid.appendChild(oc);
                });
                bodyEl.appendChild(oldGrid);
            }

            // 3. Fallback Manual Screenshot Upload Form
            var upBox = document.createElement('form');
            upBox.method = 'POST';
            upBox.action = ADM_BASE_URL + '/admin.php?tab=verification';
            upBox.enctype = 'multipart/form-data';
            upBox.className = 'adm-inspect-stat-box';
            upBox.style.marginBottom = '12px';

            var upTitle = document.createElement('div');
            upTitle.style.fontSize = '0.75rem'; upTitle.style.fontWeight = '700'; upTitle.style.marginBottom = '6px';
            upTitle.textContent = 'Upload Fallback Verification Evidence (PNG / JPG / WEBP, max 4 MB)';
            upBox.appendChild(upTitle);

            [['csrf_token', ADM_CSRF_TOKEN], ['action', 'upload_evidence_screenshot'], ['campaign_id', String(campaignId)]].forEach(function (pair) {
                var hIn = document.createElement('input');
                hIn.type = 'hidden'; hIn.name = pair[0]; hIn.value = pair[1];
                upBox.appendChild(hIn);
            });

            var upRow = document.createElement('div');
            upRow.style.display = 'flex'; upRow.style.gap = '8px'; upRow.style.flexWrap = 'wrap'; upRow.style.alignItems = 'center';

            var chkSel = document.createElement('select');
            chkSel.name = 'check_number';
            chkSel.className = 'adm-select';
            [['1', 'Initial / 1h Check'], ['2', '12h Check'], ['3', '24h Final Check'], ['99', 'Manual Admin Review']].forEach(function (opt) {
                var o = document.createElement('option');
                o.value = opt[0]; o.textContent = opt[1];
                chkSel.appendChild(o);
            });

            var fileIn = document.createElement('input');
            fileIn.type = 'file';
            fileIn.name = 'screenshot';
            fileIn.accept = 'image/png,image/jpeg,image/webp';
            fileIn.required = true;
            fileIn.style.fontSize = '0.78rem';

            var upBtn = document.createElement('button');
            upBtn.type = 'submit';
            upBtn.className = 'adm-btn adm-btn-gold adm-btn-sm';
            upBtn.textContent = 'Upload Screenshot';

            upRow.appendChild(chkSel); upRow.appendChild(fileIn); upRow.appendChild(upBtn);
            upBox.appendChild(upRow);
            bodyEl.appendChild(upBox);

            // 4. Technical Probe & Verification Timeline
            var h = document.createElement('div');
            h.style.fontSize = '0.73rem'; h.style.fontWeight = '800'; h.style.textTransform = 'uppercase'; h.style.marginBottom = '8px';
            h.textContent = 'Technical Verification Log & Checkpoint History';
            bodyEl.appendChild(h);

            if (!v.timeline || v.timeline.length === 0) {
                var emp = document.createElement('div');
                emp.className = 'adm-inspect-stat-detail';
                emp.textContent = 'No automated verification probe checkpoints logged yet.';
                bodyEl.appendChild(emp);
            } else {
                v.timeline.forEach(function (item) {
                    var row = document.createElement('div');
                    row.className = 'adm-tl-item ' + (item.is_manual ? 'manual' : (item.status === 'VERIFIED' ? 'verified' : (item.status === 'FAILED' ? 'failed' : '')));
                    row.style.marginBottom = '8px'; row.style.padding = '9px 11px';
                    var top = document.createElement('div');
                    top.style.display = 'flex'; top.style.justifyContent = 'space-between'; top.style.fontWeight = '700';
                    top.textContent = item.stage + ' [' + item.source + '] — ' + item.status + ' (HTTP ' + item.http_code + ')';
                    var sub = document.createElement('div');
                    sub.className = 'adm-inspect-stat-detail';
                    sub.textContent = 'Executed: ' + item.executed_at + ' • IP: ' + item.ip_resolved + ' • Latency: ' + item.latency;
                    var sum = document.createElement('div');
                    sum.style.marginTop = '4px'; sum.style.fontSize = '0.76rem';
                    sum.textContent = item.summary + (item.error_details ? (' — ' + item.error_details) : '');
                    row.appendChild(top); row.appendChild(sub); row.appendChild(sum);
                    if (item.evidence_files && item.evidence_files.length > 0) {
                        var evRow = document.createElement('div');
                        evRow.style.display = 'flex'; evRow.style.gap = '6px'; evRow.style.flexWrap = 'wrap'; evRow.style.marginTop = '6px';
                        item.evidence_files.forEach(function (ef) {
                            var a = document.createElement('a');
                            a.href = ef.url; a.target = '_blank'; a.rel = 'noopener noreferrer';
                            a.className = 'adm-btn adm-btn-outline adm-btn-xs';
                            a.textContent = 'View (' + ef.filename + ')';
                            evRow.appendChild(a);
                        });
                        row.appendChild(evRow);
                    }
                    if (item.raw_headers) {
                        var pre = document.createElement('div');
                        pre.className = 'adm-modal-pre'; pre.style.marginTop = '6px';
                        pre.textContent = item.raw_headers;
                        row.appendChild(pre);
                    }
                    bodyEl.appendChild(row);
                });
            }

            var foot = document.createElement('div');
            foot.style.display = 'flex'; foot.style.justifyContent = 'flex-end'; foot.style.marginTop = '12px';
            var cls = document.createElement('button');
            cls.type = 'button'; cls.className = 'adm-btn adm-btn-outline adm-btn-sm'; cls.textContent = 'Close';
            cls.onclick = admCloseModal;
            foot.appendChild(cls);
            bodyEl.appendChild(foot);
        });
}

function admCampStatusClass(st) {
    var s = String(st || '').toUpperCase().trim().replace(/\s+/g, '_');
    if (['SETTLED', 'APPROVED', 'READY_FOR_RELEASE', 'VERIFIED', 'COMPLETED', 'PAID', 'ACTIVE', 'RETAINED', 'CAPTURED'].indexOf(s) !== -1) return 'green';
    if (['CANCELLED', 'REJECTED', 'FAILED', 'REMOVED', 'INACCESSIBLE', 'INVALID_LINK', 'FORFEITED', 'REFUNDED'].indexOf(s) !== -1) return 'red';
    if (['REVIEW_REQUIRED', 'AWAITING_PAYMENT', 'PENDING', 'PENDING_APPROVAL', 'CHANGES_REQUESTED', 'DISPUTED', 'PARTIALLY_RELEASED'].indexOf(s) !== -1) return 'amber';
    if (['FUNDS_HELD', 'VERIFYING', 'OFFERED', 'ACCEPTED', 'CONTENT_SUBMITTED', 'VERIFICATION_PENDING'].indexOf(s) !== -1) return 'navy';
    return 'slate';
}

function admCampNormalizeAvatar(src) {
    var s = String(src || '').trim();
    if (!s) return '';
    if (/^(https?:)?\/\//i.test(s) || s.indexOf('data:') === 0) return s;
    if (s.charAt(0) === '/') return (s.indexOf(ADM_BASE_URL) === 0 ? s : (ADM_BASE_URL + s));
    return ADM_BASE_URL + '/' + s;
}

function admCampAvatarEl(src, nameStr, clsImg) {
    var ini = (String(nameStr || 'C').trim().charAt(0) || 'C').toUpperCase();
    var clean = admCampNormalizeAvatar(src);
    if (!clean) {
        return admCampEl('div', 'adm-avatar-ini', ini);
    }
    var wrap = admCampEl('span', '');
    wrap.style.cssText = 'display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;';
    var img = document.createElement('img');
    img.src = clean;
    img.alt = nameStr || 'User';
    img.className = clsImg || 'adm-preview-avatar';
    img.onerror = function () {
        if (wrap.parentNode) {
            wrap.parentNode.replaceChild(admCampEl('div', 'adm-avatar-ini', ini), wrap);
        }
    };
    wrap.appendChild(img);
    return wrap;
}

function admCampFormatMoney(val) {
    if (typeof val === 'string' && val.trim().charAt(0) === '₹') return val.trim();
    var num = Number(String(val || 0).replace(/[^0-9.-]/g, ''));
    if (!isFinite(num)) num = 0;
    return '₹' + num.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function admCampEl(tag, cls, txt) {
    var el = document.createElement(tag);
    if (cls) el.className = cls;
    if (txt !== undefined && txt !== null) el.textContent = String(txt);
    return el;
}

function admCampKv(label, val, sub, cls) {
    var box = admCampEl('div', 'adm-det-kv');
    box.appendChild(admCampEl('div', 'adm-det-kv-lbl', label));
    box.appendChild(admCampEl('div', 'adm-det-kv-val' + (cls ? ' ' + cls : ''), val || '—'));
    if (sub) box.appendChild(admCampEl('div', 'adm-camp-byline', sub));
    return box;
}

function admCampLoading(titleText, subtitleText) {
    admCloseModal();
    var card = document.getElementById('admModalCard');
    if (card) {
        card.classList.remove('wide', 'profile-wide');
        card.classList.add('wide');
    }
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!bodyEl) return null;
    if (titleEl) titleEl.textContent = titleText || 'Loading...';
    bodyEl.innerHTML = '';
    var wrap = admCampEl('div', 'adm-modal-summary');
    wrap.appendChild(admCampEl('div', 'adm-camp-byline', subtitleText || 'Fetching live campaign records from MySQL...'));
    bodyEl.appendChild(wrap);
    var bd = document.getElementById('admModalBackdrop');
    if (bd) bd.classList.add('is-open');
    return bodyEl;
}

function admOpenCampaignPreview(campaignId) {
    var bodyEl = admCampLoading('Creator Campaign Preview', 'Loading public campaign brief...');
    if (!bodyEl) return;
    fetch(ADM_BASE_URL + '/admin.php?tab=campaigns&campaign_preview_id=' + encodeURIComponent(String(campaignId)), {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function (res) { return res.json(); })
    .then(function (data) {
        var c = (data && data.campaign) ? data.campaign : data;
        if (!c || c.error || !c.id) {
            bodyEl.innerHTML = '';
            bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', (data && data.error) ? data.error : 'Unable to load campaign preview.'));
            return;
        }
        var titleEl = document.getElementById('admModalTitle');
        if (titleEl) titleEl.textContent = 'Creator View — ' + (c.title || ('Campaign #' + campaignId));
        bodyEl.innerHTML = '';

        var hero = admCampEl('div', 'adm-preview-hero');
        hero.appendChild(admCampAvatarEl(c.brand_avatar, c.brand_name || 'Brand', 'adm-preview-avatar'));
        var hMeta = admCampEl('div', '');
        hMeta.style.flex = '1';
        hMeta.appendChild(admCampEl('h4', '', c.title || 'Campaign'));
        var by = 'Sponsored by ' + (c.brand_name || 'Brand') + (c.brand_handle ? (' (' + c.brand_handle + ')') : '') + (c.brand_industry ? (' · ' + c.brand_industry) : '');
        hMeta.appendChild(admCampEl('div', 'adm-camp-byline', by));
        var badges = admCampEl('div', '');
        badges.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;';
        badges.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(c.status), c.status_label || c.status || 'Active'));
        if (c.platform) badges.appendChild(admCampEl('span', 'adm-pill slate', c.platform));
        if (c.category) badges.appendChild(admCampEl('span', 'adm-pill navy', c.category));
        hMeta.appendChild(badges);
        hero.appendChild(hMeta);
        bodyEl.appendChild(hero);

        var grid = admCampEl('div', 'adm-det-grid');
        grid.style.marginBottom = '14px';
        grid.appendChild(admCampKv('Campaign Budget', c.budget_formatted || '—', 'Fixed sponsorship allocation', 'adm-camp-money'));
        grid.appendChild(admCampKv('Submission Deadline', c.deadline || 'Flexible', c.duration || 'Standard campaign window'));
        grid.appendChild(admCampKv('Required Deliverable', c.deliverables_required || 'Content Deliverable', c.content_format || c.platform || ''));
        grid.appendChild(admCampKv('Post Retention Window', c.retention_requirement || 'Standard', c.engagement_requirement || ''));
        grid.appendChild(admCampKv('Target Audience', c.target_audience || 'General Audience', c.min_followers || ''));
        grid.appendChild(admCampKv('Primary Platform', c.platform || 'Multi-platform', c.category || 'General'));
        bodyEl.appendChild(grid);

        var descSec = admCampEl('div', 'adm-det-section');
        descSec.appendChild(admCampEl('h5', '', 'Campaign Brief & Description'));
        var descP = admCampEl('p', '', c.description || 'No detailed campaign description provided.');
        descP.style.cssText = 'margin:0;font-size:0.86rem;line-height:1.55;white-space:pre-line;';
        descSec.appendChild(descP);
        bodyEl.appendChild(descSec);

        if (c.objectives || c.requirements) {
            var objSec = admCampEl('div', 'adm-det-section');
            objSec.appendChild(admCampEl('h5', '', 'Creator Objectives & Deliverable Requirements'));
            if (c.objectives) {
                var obP = admCampEl('p', '', c.objectives);
                obP.style.cssText = 'margin:0 0 8px;font-size:0.84rem;line-height:1.5;white-space:pre-line;';
                objSec.appendChild(obP);
            }
            if (c.requirements) {
                var reqP = admCampEl('p', 'adm-muted', c.requirements);
                reqP.style.cssText = 'margin:0;font-size:0.82rem;line-height:1.5;white-space:pre-line;';
                objSec.appendChild(reqP);
            }
            bodyEl.appendChild(objSec);
        }

        var note = admCampEl('div', 'adm-camp-byline', 'Creator Preview Mode: Internal platform commission, escrow balances, and admin audit records are hidden here.');
        note.style.marginBottom = '10px';
        bodyEl.appendChild(note);

        var actions = admCampEl('div', 'adm-modal-actions');
        var detBtn = admCampEl('button', 'adm-btn adm-btn-navy adm-btn-sm', 'Open Admin Details');
        detBtn.type = 'button';
        detBtn.onclick = function () { admOpenCampaignFullDetails(campaignId); };
        var closeBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-sm', 'Close');
        closeBtn.type = 'button';
        closeBtn.onclick = admCloseModal;
        actions.appendChild(detBtn);
        actions.appendChild(closeBtn);
        bodyEl.appendChild(actions);
    })
    .catch(function () {
        bodyEl.innerHTML = '';
        bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', 'Network error loading creator campaign preview.'));
    });
}

function admOpenCampaignFullDetails(campaignId) {
    var bodyEl = admCampLoading('Campaign Administration Details', 'Loading financial ledger, applications, deliverables, and audit history...');
    if (!bodyEl) return;
    var card = document.getElementById('admModalCard');
    if (card) { card.classList.remove('wide'); card.classList.add('profile-wide'); }

    fetch(ADM_BASE_URL + '/admin.php?tab=campaigns&campaign_details_id=' + encodeURIComponent(String(campaignId)), {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function (res) { return res.json(); })
    .then(function (data) {
        var d = (data && data.details) ? data.details : data;
        if (!d || d.error || !d.campaign_info) {
            bodyEl.innerHTML = '';
            bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', (data && data.error) ? data.error : 'Unable to load campaign administration details.'));
            return;
        }
        var ci = d.campaign_info || {};
        var fi = d.financial_info || {};
        var ap = d.application_stats || {};
        var dw = Array.isArray(d.deliverables_work) ? d.deliverables_work : [];
        var ah = Array.isArray(d.activity_history) ? d.activity_history : [];

        var titleEl = document.getElementById('admModalTitle');
        if (titleEl) titleEl.textContent = 'Admin Details — ' + (ci.title || ('Campaign #' + campaignId));
        bodyEl.innerHTML = '';

        // A. Campaign Information
        var secA = admCampEl('div', 'adm-det-section');
        secA.appendChild(admCampEl('h5', '', 'A. Campaign Information'));
        var gridA = admCampEl('div', 'adm-det-grid');
        gridA.appendChild(admCampKv('Campaign ID & Status', '#' + (ci.id || campaignId) + ' · ' + (ci.status_label || ci.status || '—'), ci.platform ? (ci.platform + ' · ' + (ci.category || 'General')) : ''));
        gridA.appendChild(admCampKv('Brand Sponsor', ci.brand_name || '—', (ci.brand_handle || '') + (ci.brand_email ? (' · ' + ci.brand_email) : '')));
        gridA.appendChild(admCampKv('Created / Updated', ci.created_at || '—', 'Updated: ' + (ci.updated_at || '—')));
        gridA.appendChild(admCampKv('Deliverable Scope', ci.deliverable_type || 'Standard Deliverable', ci.category || 'General'));
        secA.appendChild(gridA);
        if (ci.admin_notes) {
            var notesP = admCampEl('div', 'adm-camp-byline', 'Governance Note: ' + ci.admin_notes);
            notesP.style.marginTop = '8px';
            secA.appendChild(notesP);
        }
        bodyEl.appendChild(secA);

        // B. Financial Information
        var secB = admCampEl('div', 'adm-det-section');
        secB.appendChild(admCampEl('h5', '', 'B. Financial Information (Single-Source Escrow Ledger)'));
        var gridB = admCampEl('div', 'adm-det-grid');
        var feeSub = (fi.fee_is_estimated ? 'Projected ' : 'Recorded ') + (fi.platform_fee_pct || 0) + '% (' + (fi.fee_mode === 'DEDUCTED_FROM_BUDGET' ? 'Legacy Deducted' : 'Brand-Funded On Top') + ')';
        gridB.appendChild(admCampKv('Campaign Budget', fi.total_budget_formatted || '₹0.00', 'Total brand funded: ' + (fi.brand_funded_formatted || '₹0.00'), 'adm-camp-money'));
        gridB.appendChild(admCampKv('Platform Fee & GST', fi.platform_fee_formatted || '₹0.00', feeSub + (fi.gst_amount > 0 ? (' + GST ' + fi.gst_formatted) : ''), 'adm-camp-money'));
        gridB.appendChild(admCampKv('Creator Payout Allocation', fi.creator_payout_formatted || '₹0.00', 'Escrow released: ' + (fi.escrow_released_formatted || '₹0.00'), 'adm-camp-money'));
        gridB.appendChild(admCampKv('Escrow Held / Remaining', fi.remaining_balance_formatted || '₹0.00', 'Held: ' + (fi.escrow_held_formatted || '₹0.00') + ' · Refunded: ' + (fi.refunds_formatted || '₹0.00'), 'adm-camp-money'));
        gridB.appendChild(admCampKv('Platform Revenue Earned', fi.platform_revenue_earned_formatted || '₹0.00', 'Recorded commission ledger', 'adm-camp-money'));
        gridB.appendChild(admCampKv('Payment Status', fi.payment_status || 'Unfunded', (fi.payment_method ? (fi.payment_method + ' · ') : '') + (fi.latest_reference || 'No escrow reference')));
        secB.appendChild(gridB);

        if (Array.isArray(fi.milestones) && fi.milestones.length > 0) {
            var msWrap = admCampEl('div', '');
            msWrap.style.cssText = 'margin-top:10px;display:flex;flex-wrap:wrap;gap:6px;';
            fi.milestones.forEach(function (ms) {
                var txt = 'Stage ' + (ms.milestone_order || '') + ': ' + (ms.title || 'Milestone') + ' (' + (ms.percentage || 0) + '% · ₹' + Number(ms.amount || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ') — ' + (ms.status || 'PENDING');
                msWrap.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(ms.status), txt));
            });
            secB.appendChild(msWrap);
        }
        bodyEl.appendChild(secB);

        // C. Application Statistics
        var secC = admCampEl('div', 'adm-det-section');
        secC.appendChild(admCampEl('h5', '', 'C. Application Statistics'));
        var gridC = admCampEl('div', 'adm-det-grid');
        gridC.appendChild(admCampKv('Total Applications', String(ap.total_applications || 0), 'Direct brand invitations: ' + (ap.invitations_sent || 0)));
        gridC.appendChild(admCampKv('Accepted / Pending / Rejected', (ap.accepted_applications || 0) + ' Accepted', 'Pending: ' + (ap.pending_applications || 0) + ' · Rejected: ' + (ap.rejected_applications || 0)));
        gridC.appendChild(admCampKv('Collaborations', (ap.active_collaborations || 0) + ' Active', 'Completed: ' + (ap.completed_collaborations || 0)));
        secC.appendChild(gridC);
        bodyEl.appendChild(secC);

        // D. Creator Work & Deliverables
        var secD = admCampEl('div', 'adm-det-section');
        secD.appendChild(admCampEl('h5', '', 'D. Creator Work & Deliverables (' + dw.length + ')'));
        if (dw.length === 0) {
            secD.appendChild(admCampEl('div', 'adm-camp-byline', 'No creator deliverables submitted yet for this campaign.'));
        } else {
            var dList = admCampEl('div', 'adm-collab-list');
            dw.forEach(function (w) {
                var item = admCampEl('div', 'adm-collab-item');
                var rowTop = admCampEl('div', '');
                rowTop.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;';
                var left = admCampEl('div', '');
                left.appendChild(admCampEl('strong', '', (w.creator_name || 'Creator') + (w.creator_handle ? (' (' + w.creator_handle + ')') : '')));
                left.appendChild(admCampEl('div', 'adm-camp-byline', 'Assigned: ' + (w.assigned_deliverables || 'Deliverable') + ' · Submitted: ' + (w.submitted_at || '—')));
                rowTop.appendChild(left);
                var right = admCampEl('div', '');
                right.style.cssText = 'display:flex;gap:5px;flex-wrap:wrap;';
                right.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(w.link_status), 'Link: ' + (w.link_status || 'PENDING')));
                right.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(w.capture_status), 'Capture: ' + (w.capture_status || 'PENDING') + ' (' + (w.snapshots_count || 0) + ')'));
                right.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(w.retention_status), 'Retention: ' + (w.retention_status || 'PENDING') + ' (' + (w.checks_done || 0) + '/' + (w.checks_required || 3) + ')'));
                rowTop.appendChild(right);
                item.appendChild(rowTop);
                if (w.content_url) {
                    var link = document.createElement('a');
                    link.href = w.content_url;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.className = 'adm-camp-byline';
                    link.style.display = 'inline-block';
                    link.style.marginTop = '6px';
                    link.textContent = w.content_url;
                    item.appendChild(link);
                }
                dList.appendChild(item);
            });
            secD.appendChild(dList);
        }
        bodyEl.appendChild(secD);

        // E. Activity History
        var secE = admCampEl('div', 'adm-det-section');
        secE.appendChild(admCampEl('h5', '', 'E. Activity History'));
        if (ah.length === 0) {
            secE.appendChild(admCampEl('div', 'adm-camp-byline', 'No campaign activity events recorded yet.'));
        } else {
            var tl = admCampEl('div', 'adm-timeline-list');
            ah.slice(0, 12).forEach(function (ev) {
                var r = admCampEl('div', 'adm-timeline-row');
                var l = admCampEl('div', '');
                l.appendChild(admCampEl('strong', '', ev.event || 'Event'));
                if (ev.detail) l.appendChild(admCampEl('div', 'adm-camp-byline', ev.detail));
                r.appendChild(l);
                var rt = admCampEl('div', '');
                rt.style.cssText = 'display:flex;align-items:center;gap:6px;flex-shrink:0;';
                if (ev.badge) rt.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(ev.badge), ev.badge));
                rt.appendChild(admCampEl('span', 'adm-camp-byline', ev.timestamp || ''));
                r.appendChild(rt);
                tl.appendChild(r);
            });
            secE.appendChild(tl);
        }
        bodyEl.appendChild(secE);

        // Governance Footer Actions
        var footer = admCampEl('div', 'adm-modal-actions');
        var colBtn = admCampEl('button', 'adm-btn adm-btn-blue adm-btn-sm', 'View Collabs');
        colBtn.type = 'button';
        colBtn.onclick = function () { admOpenCampaignCollabs(campaignId); };
        footer.appendChild(colBtn);

        var stUpper = String(ci.status || '').toUpperCase();
        if (stUpper !== 'REVIEW_REQUIRED' && stUpper !== 'CANCELLED' && stUpper !== 'SETTLED' && stUpper !== 'COMPLETED') {
            var flBtn = admCampEl('button', 'adm-btn adm-btn-amber adm-btn-sm', 'Flag / Suspend');
            flBtn.type = 'button';
            flBtn.onclick = function () { admOpenFlagCampaignModal(campaignId, ci.title || ('Campaign #' + campaignId)); };
            footer.appendChild(flBtn);
        } else if (stUpper === 'REVIEW_REQUIRED') {
            var rxBtn = admCampEl('button', 'adm-btn adm-btn-green adm-btn-sm', 'Reactivate');
            rxBtn.type = 'button';
            rxBtn.onclick = function () { admOpenReactivateCampaignModal(campaignId, ci.title || ('Campaign #' + campaignId)); };
            footer.appendChild(rxBtn);
        }

        var closeBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-sm', 'Close');
        closeBtn.type = 'button';
        closeBtn.onclick = admCloseModal;
        footer.appendChild(closeBtn);
        bodyEl.appendChild(footer);
    })
    .catch(function () {
        bodyEl.innerHTML = '';
        bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', 'Network error loading campaign details.'));
    });
}

function admOpenCampaignCollabs(campaignId) {
    var bodyEl = admCampLoading('Campaign Collaborations', 'Loading creators, deliverables, verification progress, and payout statuses...');
    if (!bodyEl) return;
    var card = document.getElementById('admModalCard');
    if (card) { card.classList.remove('wide'); card.classList.add('profile-wide'); }

    fetch(ADM_BASE_URL + '/admin.php?tab=campaigns&campaign_collabs_id=' + encodeURIComponent(String(campaignId)), {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function (res) { return res.json(); })
    .then(function (data) {
        var p = (data && data.payload) ? data.payload : data;
        if (!p || p.error || !Array.isArray(p.collaborations)) {
            bodyEl.innerHTML = '';
            bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', (data && data.error) ? data.error : 'Unable to load campaign collaborations.'));
            return;
        }
        var list = Array.isArray(p.collaborations) ? p.collaborations : [];
        var titleEl = document.getElementById('admModalTitle');
        if (titleEl) titleEl.textContent = 'Collaborations — ' + (p.campaign_title || ('Campaign #' + campaignId));
        bodyEl.innerHTML = '';

        var hdr = admCampEl('div', 'adm-modal-summary');
        hdr.appendChild(admCampEl('strong', '', (p.campaign_title || 'Campaign') + ' · ' + list.length + ' collaboration(s)'));
        hdr.appendChild(admCampEl('div', 'adm-camp-byline', 'by ' + (p.brand_name || 'Brand') + ' · Status: ' + (p.campaign_status || 'ACTIVE')));
        bodyEl.appendChild(hdr);

        if (list.length === 0) {
            bodyEl.appendChild(admCampEl('div', 'adm-det-section', 'No creators have applied, been invited, or started collaborating on this campaign yet.'));
        } else {
            var wrap = admCampEl('div', 'adm-collab-list');
            list.forEach(function (col) {
                var cardEl = admCampEl('div', 'adm-collab-item');
                var top = admCampEl('div', '');
                top.style.cssText = 'display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;';
                var idBox = admCampEl('div', '');
                idBox.style.cssText = 'display:flex;align-items:center;gap:10px;';
                var avNode = admCampAvatarEl(col.creator_avatar, col.creator_name || 'Creator', 'adm-preview-avatar');
                var avImg = avNode.querySelector && avNode.querySelector('img');
                if (avImg) avImg.style.cssText = 'width:40px;height:40px;border-radius:50%;object-fit:cover;';
                idBox.appendChild(avNode);
                var cMeta = admCampEl('div', '');
                cMeta.appendChild(admCampEl('strong', '', col.creator_name || 'Creator'));
                var sub = (col.creator_platform || 'Social') + (col.creator_handle ? (' · ' + col.creator_handle) : '') + (col.followers_count ? (' · ' + Number(col.followers_count).toLocaleString('en-IN') + ' followers') : '');
                cMeta.appendChild(admCampEl('div', 'adm-camp-byline', sub));
                idBox.appendChild(cMeta);
                top.appendChild(idBox);

                var stBox = admCampEl('div', '');
                stBox.style.cssText = 'display:flex;gap:5px;flex-wrap:wrap;align-items:center;';
                stBox.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(col.collaboration_status), col.collaboration_status || 'PENDING'));
                stBox.appendChild(admCampEl('span', 'adm-pill ' + admCampStatusClass(col.payment_status), col.payment_status || 'PENDING'));
                top.appendChild(stBox);
                cardEl.appendChild(top);

                var grid = admCampEl('div', 'adm-det-grid');
                grid.style.marginTop = '10px';
                grid.appendChild(admCampKv('Agreed Payout', admCampFormatMoney(col.agreed_payout), (col.offer_type || 'APPLICATION') + ' · ' + (col.payment_status || 'PENDING'), 'adm-camp-money'));
                grid.appendChild(admCampKv('Deliverables Assigned', col.deliverables_assigned || 'Standard Deliverable', col.submitted_work || 'No submission yet'));
                grid.appendChild(admCampKv('Verification Progress', col.verification_progress || 'Not Verified', 'Brand review: ' + (col.brand_review_status || 'PENDING')));
                grid.appendChild(admCampKv('Retention Status', col.retention_status || 'Not Started', col.submitted_at ? ('Submitted: ' + col.submitted_at) : 'Awaiting submission'));
                cardEl.appendChild(grid);

                var rowFoot = admCampEl('div', '');
                rowFoot.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:10px;flex-wrap:wrap;';
                if (col.content_url) {
                    var urlA = document.createElement('a');
                    urlA.href = col.content_url;
                    urlA.target = '_blank';
                    urlA.rel = 'noopener noreferrer';
                    urlA.className = 'adm-camp-byline';
                    urlA.textContent = 'Published Link: ' + col.content_url;
                    rowFoot.appendChild(urlA);
                } else {
                    rowFoot.appendChild(admCampEl('span', 'adm-camp-byline', 'No public content URL submitted yet.'));
                }
                if (col.creator_id) {
                    var profBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-xs', 'Creator Profile');
                    profBtn.type = 'button';
                    profBtn.onclick = function () { admOpenUserProfile(col.creator_id); };
                    rowFoot.appendChild(profBtn);
                }
                cardEl.appendChild(rowFoot);
                wrap.appendChild(cardEl);
            });
            bodyEl.appendChild(wrap);
        }

        var actions = admCampEl('div', 'adm-modal-actions');
        var detBtn = admCampEl('button', 'adm-btn adm-btn-navy adm-btn-sm', 'Campaign Details');
        detBtn.type = 'button';
        detBtn.onclick = function () { admOpenCampaignFullDetails(campaignId); };
        var closeBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-sm', 'Close');
        closeBtn.type = 'button';
        closeBtn.onclick = admCloseModal;
        actions.appendChild(detBtn);
        actions.appendChild(closeBtn);
        bodyEl.appendChild(actions);
    })
    .catch(function () {
        bodyEl.innerHTML = '';
        bodyEl.appendChild(admCampEl('div', 'adm-modal-summary', 'Network error loading campaign collaborations.'));
    });
}

function admOpenFlagCampaignModal(campaignId, campaignTitle) {
    admCloseModal();
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = 'Flag / Suspend Campaign';

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = ADM_BASE_URL + '/admin.php?tab=campaigns';

    var hdr = document.createElement('div');
    hdr.className = 'adm-modal-summary';
    var h = document.createElement('strong');
    h.textContent = campaignTitle || ('Campaign #' + campaignId);
    var sub = document.createElement('p');
    sub.className = 'adm-muted';
    sub.style.cssText = 'font-size:0.82rem;margin:4px 0 0;';
    sub.textContent = 'Places the campaign into REVIEW REQUIRED, pauses new creator applications, records an audit log entry, and notifies the brand sponsor.';
    hdr.appendChild(h);
    hdr.appendChild(sub);
    form.appendChild(hdr);

    [['csrf_token', ADM_CSRF_TOKEN], ['campaign_id', String(campaignId)]].forEach(function (pair) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = pair[0]; inp.value = pair[1];
        form.appendChild(inp);
    });

    var modeLbl = document.createElement('label');
    modeLbl.className = 'adm-label';
    modeLbl.style.cssText = 'display:block;margin-bottom:6px;';
    modeLbl.textContent = 'Governance Action *';
    form.appendChild(modeLbl);

    var modeSel = document.createElement('select');
    modeSel.name = 'action';
    modeSel.className = 'adm-input';
    modeSel.style.cssText = 'width:100%;margin-bottom:12px;';
    var optFlag = document.createElement('option');
    optFlag.value = 'flag_campaign';
    optFlag.textContent = 'Flag for Policy Review (Pause Discovery)';
    var optSusp = document.createElement('option');
    optSusp.value = 'suspend_campaign';
    optSusp.textContent = 'Suspend Campaign (Compliance Hold)';
    modeSel.appendChild(optFlag);
    modeSel.appendChild(optSusp);
    form.appendChild(modeSel);

    var lbl = document.createElement('label');
    lbl.className = 'adm-label';
    lbl.style.cssText = 'display:block;margin-bottom:6px;';
    lbl.textContent = 'Policy Reason / Administrator Remarks *';
    form.appendChild(lbl);

    var ta = document.createElement('textarea');
    ta.name = 'admin_notes';
    ta.rows = 3;
    ta.required = true;
    ta.className = 'adm-modal-textarea';
    ta.placeholder = 'Enter clear policy or compliance findings for the brand...';
    form.appendChild(ta);

    var actions = document.createElement('div');
    actions.className = 'adm-modal-actions';
    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button'; cancelBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.onclick = admCloseModal;
    var subBtn = document.createElement('button');
    subBtn.type = 'submit'; subBtn.className = 'adm-btn adm-btn-amber adm-btn-sm';
    subBtn.textContent = 'Confirm Flag / Suspend';
    actions.appendChild(cancelBtn);
    actions.appendChild(subBtn);
    form.appendChild(actions);

    bodyEl.innerHTML = '';
    bodyEl.appendChild(form);
    var bd = document.getElementById('admModalBackdrop');
    if (bd) bd.classList.add('is-open');
    setTimeout(function () { ta.focus(); }, 30);
}

function admOpenReportModal(entityType, targetId, targetLabel) {
    admCloseModal();
    var card = document.getElementById('admModalCard');
    if (card) { card.classList.remove('wide', 'profile-wide'); }
    var isBrand = String(entityType).toLowerCase() === 'brand';
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = isBrand ? 'Report Brand Account' : 'Report Campaign';

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = window.location.href;
    form.enctype = 'multipart/form-data';

    var hdr = admCampEl('div', 'adm-modal-summary');
    hdr.appendChild(admCampEl('strong', '', targetLabel || ((isBrand ? 'Brand #' : 'Campaign #') + targetId)));
    hdr.appendChild(admCampEl('div', 'adm-camp-byline', 'Submits a formal governance report to Admin Reports. Does NOT automatically suspend or delete this ' + (isBrand ? 'brand account.' : 'campaign.')));
    form.appendChild(hdr);

    [
        ['csrf_token', ADM_CSRF_TOKEN],
        ['action', 'submit_admin_report'],
        ['entity_type', isBrand ? 'brand' : 'campaign'],
        [isBrand ? 'brand_user_id' : 'campaign_id', String(targetId)]
    ].forEach(function (pair) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = pair[0]; inp.value = pair[1];
        form.appendChild(inp);
    });

    var rLbl = admCampEl('label', 'adm-label', 'Report Reason *');
    rLbl.style.cssText = 'display:block;margin-bottom:6px;';
    form.appendChild(rLbl);

    var rSel = document.createElement('select');
    rSel.name = 'reason';
    rSel.required = true;
    rSel.className = 'adm-select';
    rSel.style.cssText = 'width:100%;margin-bottom:12px;';
    var ph = document.createElement('option');
    ph.value = '';
    ph.textContent = 'Select a report reason...';
    rSel.appendChild(ph);
    [
        'Misleading campaign information',
        'Inappropriate or prohibited content',
        'Fraudulent or suspicious activity',
        'Incorrect budget or payment information',
        'Violation of platform policies',
        'Other'
    ].forEach(function (optTxt) {
        var op = document.createElement('option');
        op.value = optTxt;
        op.textContent = optTxt;
        rSel.appendChild(op);
    });
    form.appendChild(rSel);

    var eLbl = admCampEl('label', 'adm-label', 'Additional Explanation (Optional)');
    eLbl.style.cssText = 'display:block;margin-bottom:6px;';
    form.appendChild(eLbl);

    var ta = document.createElement('textarea');
    ta.name = 'explanation';
    ta.rows = 3;
    ta.className = 'adm-modal-textarea';
    ta.placeholder = 'Provide investigation context, timeline notes, or observed policy concerns...';
    form.appendChild(ta);

    var fLbl = admCampEl('label', 'adm-label', 'Supporting Evidence (Optional · PNG, JPG, WEBP, PDF up to 5 MB)');
    fLbl.style.cssText = 'display:block;margin:10px 0 6px;';
    form.appendChild(fLbl);

    var fInp = document.createElement('input');
    fInp.type = 'file';
    fInp.name = 'evidence_file';
    fInp.accept = '.png,.jpg,.jpeg,.webp,.pdf,image/png,image/jpeg,image/webp,application/pdf';
    fInp.className = 'adm-input';
    fInp.style.cssText = 'width:100%;padding:7px 10px;margin-bottom:12px;';
    form.appendChild(fInp);

    var actions = admCampEl('div', 'adm-modal-actions');
    var cancelBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-sm', 'Cancel');
    cancelBtn.type = 'button';
    cancelBtn.onclick = admCloseModal;
    var subBtn = admCampEl('button', 'adm-btn adm-btn-amber adm-btn-sm', 'Submit Report');
    subBtn.type = 'submit';
    actions.appendChild(cancelBtn);
    actions.appendChild(subBtn);
    form.appendChild(actions);

    form.addEventListener('submit', function () {
        subBtn.disabled = true;
        subBtn.textContent = 'Submitting...';
    });

    bodyEl.innerHTML = '';
    bodyEl.appendChild(form);
    var bd = document.getElementById('admModalBackdrop');
    if (bd) bd.classList.add('is-open');
    setTimeout(function () { rSel.focus(); }, 30);
}

(function admInitClickableRows() {
    function bindRows() {
        var rows = document.querySelectorAll('.adm-camp-row-click[data-href]');
        rows.forEach(function (tr) {
            if (tr.dataset.rowBound === '1') return;
            tr.dataset.rowBound = '1';
            tr.addEventListener('click', function (ev) {
                if (ev.target && ev.target.closest('a, button, input, select, textarea, label')) {
                    return;
                }
                var href = tr.getAttribute('data-href');
                if (href) {
                    window.location.href = href;
                }
            });
            tr.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    if (ev.target && ev.target.closest('a, button, input, select, textarea')) return;
                    ev.preventDefault();
                    var href = tr.getAttribute('data-href');
                    if (href) {
                        window.location.href = href;
                    }
                }
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindRows);
    } else {
        bindRows();
    }
})();

function admOpenReactivateCampaignModal(campaignId, campaignTitle) {
    admCloseModal();
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = 'Reactivate Campaign';

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = ADM_BASE_URL + '/admin.php?tab=campaigns';

    var hdr = document.createElement('div');
    hdr.className = 'adm-modal-summary';
    var h = document.createElement('strong');
    h.textContent = campaignTitle || ('Campaign #' + campaignId);
    var sub = document.createElement('p');
    sub.className = 'adm-muted';
    sub.style.cssText = 'font-size:0.82rem;margin:4px 0 0;';
    sub.textContent = 'Restores the campaign to its accurate workflow state based on live escrow and deliverable records, writes an audit trail entry, and notifies the brand sponsor.';
    hdr.appendChild(h);
    hdr.appendChild(sub);
    form.appendChild(hdr);

    [['csrf_token', ADM_CSRF_TOKEN], ['action', 'reactivate_campaign'], ['campaign_id', String(campaignId)]].forEach(function (pair) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = pair[0]; inp.value = pair[1];
        form.appendChild(inp);
    });

    var lbl = document.createElement('label');
    lbl.className = 'adm-label';
    lbl.style.cssText = 'display:block;margin-bottom:6px;';
    lbl.textContent = 'Reactivation Note *';
    form.appendChild(lbl);

    var ta = document.createElement('textarea');
    ta.name = 'admin_notes';
    ta.rows = 2;
    ta.required = true;
    ta.className = 'adm-modal-textarea';
    ta.value = 'Compliance review cleared by administrator; campaign reactivated.';
    form.appendChild(ta);

    var actions = document.createElement('div');
    actions.className = 'adm-modal-actions';
    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button'; cancelBtn.className = 'adm-btn adm-btn-outline adm-btn-sm';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.onclick = admCloseModal;
    var subBtn = document.createElement('button');
    subBtn.type = 'submit'; subBtn.className = 'adm-btn adm-btn-green adm-btn-sm';
    subBtn.textContent = 'Confirm Reactivation';
    actions.appendChild(cancelBtn);
    actions.appendChild(subBtn);
    form.appendChild(actions);

    bodyEl.innerHTML = '';
    bodyEl.appendChild(form);
    var bd = document.getElementById('admModalBackdrop');
    if (bd) bd.classList.add('is-open');
    setTimeout(function () { ta.focus(); }, 30);
}

function admOpenReportModal(entityType, targetId, targetLabel) {
    admCloseModal();
    var card = document.getElementById('admModalCard');
    if (card) { card.classList.remove('wide', 'profile-wide'); }
    var isBrand = String(entityType).toLowerCase() === 'brand';
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!bodyEl) return;
    if (titleEl) titleEl.textContent = isBrand ? 'Report Brand Account' : 'Report Campaign';

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = window.location.href;
    form.enctype = 'multipart/form-data';

    var hdr = admCampEl('div', 'adm-modal-summary');
    hdr.appendChild(admCampEl('strong', '', targetLabel || ((isBrand ? 'Brand #' : 'Campaign #') + targetId)));
    hdr.appendChild(admCampEl('div', 'adm-camp-byline', 'Submits a formal governance report to Admin Reports. Does NOT automatically suspend or delete this ' + (isBrand ? 'brand account.' : 'campaign.')));
    form.appendChild(hdr);

    [
        ['csrf_token', ADM_CSRF_TOKEN],
        ['action', 'submit_admin_report'],
        ['entity_type', isBrand ? 'brand' : 'campaign'],
        [isBrand ? 'brand_user_id' : 'campaign_id', String(targetId)]
    ].forEach(function (pair) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = pair[0]; inp.value = pair[1];
        form.appendChild(inp);
    });

    var rLbl = admCampEl('label', 'adm-label', 'Report Reason *');
    rLbl.style.cssText = 'display:block;margin-bottom:6px;';
    form.appendChild(rLbl);

    var rSel = document.createElement('select');
    rSel.name = 'reason';
    rSel.required = true;
    rSel.className = 'adm-select';
    rSel.style.cssText = 'width:100%;margin-bottom:12px;';
    var ph = document.createElement('option');
    ph.value = '';
    ph.textContent = 'Select a report reason...';
    rSel.appendChild(ph);
    [
        'Misleading campaign information',
        'Inappropriate or prohibited content',
        'Fraudulent or suspicious activity',
        'Incorrect budget or payment information',
        'Violation of platform policies',
        'Other'
    ].forEach(function (optTxt) {
        var op = document.createElement('option');
        op.value = optTxt;
        op.textContent = optTxt;
        rSel.appendChild(op);
    });
    form.appendChild(rSel);

    var eLbl = admCampEl('label', 'adm-label', 'Additional Explanation (Optional)');
    eLbl.style.cssText = 'display:block;margin-bottom:6px;';
    form.appendChild(eLbl);

    var ta = document.createElement('textarea');
    ta.name = 'explanation';
    ta.rows = 3;
    ta.className = 'adm-modal-textarea';
    ta.placeholder = 'Provide investigation context, timeline notes, or observed policy concerns...';
    form.appendChild(ta);

    var fLbl = admCampEl('label', 'adm-label', 'Supporting Evidence (Optional · PNG, JPG, WEBP, PDF up to 5 MB)');
    fLbl.style.cssText = 'display:block;margin:10px 0 6px;';
    form.appendChild(fLbl);

    var fInp = document.createElement('input');
    fInp.type = 'file';
    fInp.name = 'evidence_file';
    fInp.accept = '.png,.jpg,.jpeg,.webp,.pdf,image/png,image/jpeg,image/webp,application/pdf';
    fInp.className = 'adm-input';
    fInp.style.cssText = 'width:100%;padding:7px 10px;margin-bottom:12px;';
    form.appendChild(fInp);

    var actions = admCampEl('div', 'adm-modal-actions');
    var cancelBtn = admCampEl('button', 'adm-btn adm-btn-outline adm-btn-sm', 'Cancel');
    cancelBtn.type = 'button';
    cancelBtn.onclick = admCloseModal;
    var subBtn = admCampEl('button', 'adm-btn adm-btn-amber adm-btn-sm', 'Submit Report');
    subBtn.type = 'submit';
    actions.appendChild(cancelBtn);
    actions.appendChild(subBtn);
    form.appendChild(actions);

    form.addEventListener('submit', function () {
        subBtn.disabled = true;
        subBtn.textContent = 'Submitting...';
    });

    bodyEl.innerHTML = '';
    bodyEl.appendChild(form);
    var bd = document.getElementById('admModalBackdrop');
    if (bd) bd.classList.add('is-open');
    setTimeout(function () { rSel.focus(); }, 30);
}

(function admInitClickableRows() {
    function bindRows() {
        var rows = document.querySelectorAll('.adm-camp-row-click[data-href]');
        rows.forEach(function (tr) {
            if (tr.dataset.rowBound === '1') return;
            tr.dataset.rowBound = '1';
            tr.addEventListener('click', function (ev) {
                if (ev.target && ev.target.closest('a, button, input, select, textarea, label')) {
                    return;
                }
                var href = tr.getAttribute('data-href');
                if (href) {
                    window.location.href = href;
                }
            });
            tr.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    if (ev.target && ev.target.closest('a, button, input, select, textarea')) return;
                    ev.preventDefault();
                    var href = tr.getAttribute('data-href');
                    if (href) {
                        window.location.href = href;
                    }
                }
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindRows);
    } else {
        bindRows();
    }
})();

function admOpenBrandScope(brandId, scope) {
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    var bd = document.getElementById('admModalBackdrop');
    if (!bodyEl || !bd) return;
    if (titleEl) titleEl.textContent = 'Loading Brand Records...';
    bodyEl.innerHTML = '<div style="padding:24px;text-align:center;color:var(--adm-muted);">Querying live MySQL records...</div>';
    bd.classList.add('open');

    fetch(ADM_BASE_URL + '/admin.php?tab=brands&brand_inspect_id=' + encodeURIComponent(brandId), { credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
            if (!res.ok || !res.d || res.d.error) {
                if (titleEl) titleEl.textContent = 'Unable to Load Brand';
                admRenderModalError(bodyEl, (res.d && res.d.error) || 'Record not found.', false);
                return;
            }
            var data = res.d;
            var u = data.user || {};
            bodyEl.innerHTML = '';
            if (scope === 'campaigns') {
                if (titleEl) titleEl.textContent = 'Brand Campaigns — ' + (u.name || 'Brand');
                var list = data.campaigns || [];
                if (!list.length) {
                    bodyEl.innerHTML = '<div class="adm-empty"><p>No campaigns created by this brand yet.</p></div>';
                    return;
                }
                var tbl = document.createElement('table');
                tbl.className = 'adm-table';
                tbl.innerHTML = '<thead><tr><th>Campaign</th><th>Budget</th><th>Apps</th><th>Status</th><th>Inspect</th></tr></thead><tbody></tbody>';
                var tb = tbl.querySelector('tbody');
                list.forEach(function (c) {
                    var tr = document.createElement('tr');
                    var cid = parseInt(c.id, 10) || 0;
                    tr.innerHTML = '<td><strong>' + admEscHtml(c.title || '') + '</strong><div style="font-size:0.73rem;color:var(--adm-muted);">' + admEscHtml(c.category || 'General') + ' &bull; ' + admEscHtml(c.platform || '') + '</div></td>'
                        + '<td style="font-family:monospace;font-weight:700;">₹' + Number(c.budget || 0).toLocaleString('en-IN') + '</td>'
                        + '<td>' + (parseInt(c.app_count, 10) || 0) + '</td>'
                        + '<td><span class="adm-pill navy">' + admEscHtml(String(c.status || '').replace(/_/g, ' ')) + '</span></td>'
                        + '<td><a class="adm-btn adm-btn-outline adm-btn-xs" href="' + admEscHtml(ADM_BASE_URL) + '/campaigns/view.php?id=' + cid + '">Open</a></td>';
                    tb.appendChild(tr);
                });
                bodyEl.appendChild(tbl);
            } else if (scope === 'collaborations') {
                if (titleEl) titleEl.textContent = 'Brand Collaborations — ' + (u.name || 'Brand');
                var clList = data.collaborations || [];
                if (!clList.length) {
                    bodyEl.innerHTML = '<div class="adm-empty"><p>No collaborations recorded for this brand yet.</p></div>';
                    return;
                }
                var tbl2 = document.createElement('table');
                tbl2.className = 'adm-table';
                tbl2.innerHTML = '<thead><tr><th>Campaign</th><th>Creator</th><th>Escrow Ref</th><th>Amount</th><th>Status</th></tr></thead><tbody></tbody>';
                var tb2 = tbl2.querySelector('tbody');
                clList.forEach(function (c) {
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td><strong>' + admEscHtml(c.title || '') + '</strong></td>'
                        + '<td>' + admEscHtml(c.creator_name || 'Pending Selection') + '</td>'
                        + '<td style="font-family:monospace;font-size:0.76rem;">' + admEscHtml(c.escrow_ref || 'Not Deposited') + '</td>'
                        + '<td style="font-family:monospace;font-weight:700;">₹' + Number(c.budget || 0).toLocaleString('en-IN') + '</td>'
                        + '<td><span class="adm-pill navy">' + admEscHtml(String(c.status || '').replace(/_/g, ' ')) + '</span></td>';
                    tb2.appendChild(tr);
                });
                bodyEl.appendChild(tbl2);
            } else {
                if (titleEl) titleEl.textContent = 'Review Reported Brand — ' + (u.name || 'Brand');
                var repList = data.reports || [];
                var info = document.createElement('div');
                info.style.cssText = 'display:flex;flex-direction:column;gap:8px;margin-bottom:14px;';
                if (!repList.length) {
                    info.innerHTML = '<div class="adm-muted">No open disputes against this brand. Review flagged campaigns from Campaigns Governance.</div>';
                } else {
                    repList.forEach(function (r) {
                        var card = document.createElement('div');
                        card.className = 'adm-modal-summary';
                        card.innerHTML = '<strong>' + admEscHtml(r.campaign_title || 'Dispute') + ' (' + admEscHtml(r.status || '') + ')</strong><div style="font-size:0.8rem;color:var(--adm-muted);margin-top:4px;">Reason: ' + admEscHtml(r.reason || '') + '</div>';
                        info.appendChild(card);
                    });
                }
                bodyEl.appendChild(info);
                var f = document.createElement('form');
                f.method = 'POST';
                f.action = ADM_BASE_URL + '/admin.php?tab=brands';
                [['csrf_token', ADM_CSRF_TOKEN], ['action', 'mark_reported_reviewed'], ['target_user_id', String(brandId)]].forEach(function (p) {
                    var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i);
                });
                var ta = document.createElement('textarea');
                ta.name = 'review_notes'; ta.rows = 3; ta.required = true; ta.className = 'adm-modal-textarea';
                ta.placeholder = 'Enter account review findings...';
                f.appendChild(ta);
                var act = document.createElement('div');
                act.className = 'adm-modal-actions';
                var btn = document.createElement('button');
                btn.type = 'submit'; btn.className = 'adm-btn adm-btn-gold adm-btn-sm'; btn.textContent = 'Save Review Audit';
                act.appendChild(btn);
                f.appendChild(act);
                bodyEl.appendChild(f);
            }
        });
}

function admOpenCreatorScope(creatorId, scope) {
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    var bd = document.getElementById('admModalBackdrop');
    if (!bodyEl || !bd) return;
    if (titleEl) titleEl.textContent = 'Loading Creator Records...';
    bodyEl.innerHTML = '<div style="padding:24px;text-align:center;color:var(--adm-muted);">Querying live MySQL records...</div>';
    bd.classList.add('open');

    fetch(ADM_BASE_URL + '/admin.php?tab=creators&creator_inspect_id=' + encodeURIComponent(creatorId), { credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
            if (!res.ok || !res.d || res.d.error) {
                if (titleEl) titleEl.textContent = 'Unable to Load Creator';
                admRenderModalError(bodyEl, (res.d && res.d.error) || 'Record not found.', false);
                return;
            }
            var data = res.d;
            var u = data.user || {};
            bodyEl.innerHTML = '';
            if (scope === 'verification' || scope === 'content') {
                if (titleEl) titleEl.textContent = (scope === 'verification' ? 'Creator Verification — ' : 'Submitted Content — ') + (u.name || 'Creator');
                var delivs = data.deliverables || [];
                if (!delivs.length) {
                    bodyEl.innerHTML = '<div class="adm-empty"><p>No content deliverables submitted by this creator yet.</p></div>';
                    return;
                }
                var tbl = document.createElement('table');
                tbl.className = 'adm-table';
                tbl.innerHTML = '<thead><tr><th>Campaign &amp; Brand</th><th>Submitted URL</th><th>Verification</th><th>Capture</th><th>Retention</th></tr></thead><tbody></tbody>';
                var tb = tbl.querySelector('tbody');
                delivs.forEach(function (d) {
                    var tr = document.createElement('tr');
                    var safeHref = admSafeUrl(d.content_url || '#');
                    tr.innerHTML = '<td><strong>' + admEscHtml(d.campaign_title || '') + '</strong><div style="font-size:0.72rem;color:var(--adm-muted);">' + admEscHtml(d.brand_name || '') + '</div></td>'
                        + '<td style="max-width:190px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><a href="' + admEscHtml(safeHref) + '" target="_blank" rel="noopener noreferrer" style="color:var(--adm-navy);text-decoration:underline;">' + admEscHtml(d.content_url || '—') + '</a></td>'
                        + '<td><span class="adm-pill navy">' + admEscHtml(d.link_status || d.status || 'PENDING') + '</span></td>'
                        + '<td><span class="adm-pill gold">' + admEscHtml(d.capture_status || 'PENDING') + '</span></td>'
                        + '<td><span class="adm-pill green">' + admEscHtml(d.retention_status || 'PENDING') + '</span></td>';
                    tb.appendChild(tr);
                });
                bodyEl.appendChild(tbl);
            } else if (scope === 'collaborations') {
                if (titleEl) titleEl.textContent = 'Collaboration History — ' + (u.name || 'Creator');
                var colList = data.collaborations || [];
                if (!colList.length) {
                    bodyEl.innerHTML = '<div class="adm-empty"><p>No invitations or applications found for this creator yet.</p></div>';
                    return;
                }
                var tbl2 = document.createElement('table');
                tbl2.className = 'adm-table';
                tbl2.innerHTML = '<thead><tr><th>Campaign</th><th>Brand</th><th>Type</th><th>Amount</th><th>Offer / Escrow</th></tr></thead><tbody></tbody>';
                var tb2 = tbl2.querySelector('tbody');
                colList.forEach(function (c) {
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td><strong>' + admEscHtml(c.campaign_title || '') + '</strong></td>'
                        + '<td>' + admEscHtml(c.brand_name || '') + '</td>'
                        + '<td>' + admEscHtml(c.offer_type || '') + '</td>'
                        + '<td style="font-family:monospace;font-weight:700;">₹' + Number(c.offered_amount || c.budget || 0).toLocaleString('en-IN') + '</td>'
                        + '<td><span class="adm-pill navy">' + admEscHtml(c.offer_status || '') + ' / ' + admEscHtml(c.campaign_status || '') + '</span></td>';
                    tb2.appendChild(tr);
                });
                bodyEl.appendChild(tbl2);
            } else {
                if (titleEl) titleEl.textContent = 'Review Reported Creator — ' + (u.name || 'Creator');
                var repList = data.reports || [];
                var box = document.createElement('div');
                box.style.cssText = 'display:flex;flex-direction:column;gap:8px;margin-bottom:14px;';
                if (!repList.length) {
                    box.innerHTML = '<div class="adm-muted">No open disputes reported against this creator.</div>';
                } else {
                    repList.forEach(function (r) {
                        var card = document.createElement('div');
                        card.className = 'adm-modal-summary';
                        card.innerHTML = '<strong>' + admEscHtml(r.campaign_title || 'Dispute') + ' (' + admEscHtml(r.status || '') + ')</strong><div style="font-size:0.8rem;color:var(--adm-muted);margin-top:4px;">Reason: ' + admEscHtml(r.reason || '') + '</div>';
                        box.appendChild(card);
                    });
                }
                bodyEl.appendChild(box);
                var f = document.createElement('form');
                f.method = 'POST';
                f.action = ADM_BASE_URL + '/admin.php?tab=creators';
                [['csrf_token', ADM_CSRF_TOKEN], ['action', 'mark_reported_reviewed'], ['target_user_id', String(creatorId)]].forEach(function (p) {
                    var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i);
                });
                var ta = document.createElement('textarea');
                ta.name = 'review_notes'; ta.rows = 3; ta.required = true; ta.className = 'adm-modal-textarea';
                ta.placeholder = 'Enter creator moderation review remarks...';
                f.appendChild(ta);
                var act = document.createElement('div');
                act.className = 'adm-modal-actions';
                var btn = document.createElement('button');
                btn.type = 'submit'; btn.className = 'adm-btn adm-btn-gold adm-btn-sm'; btn.textContent = 'Save Review Audit';
                act.appendChild(btn);
                f.appendChild(act);
                bodyEl.appendChild(f);
            }
        });
}

function admOpenCollabInspect(campaignId) {
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    var bd = document.getElementById('admModalBackdrop');
    if (!bodyEl || !bd) return;
    if (titleEl) titleEl.textContent = 'Inspect Collaboration Lifecycle';
    bodyEl.innerHTML = '<div style="padding:24px;text-align:center;color:var(--adm-muted);">Loading live collaboration, escrow, and verification records...</div>';
    bd.classList.add('open');

    fetch(ADM_BASE_URL + '/admin.php?tab=collaborations&collab_inspect_id=' + encodeURIComponent(campaignId), { credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
            if (!res.ok || !res.d || res.d.error) {
                admRenderModalError(bodyEl, (res.d && res.d.error) || 'Unable to load collaboration.', false);
                return;
            }
            var data = res.d;
            var c = data.campaign || {};
            var st = String(c.status || 'APPROVED').toUpperCase();
            var stageMap = { 'OFFERED': 1, 'ACCEPTED': 2, 'AWAITING_PAYMENT': 2, 'FUNDS_HELD': 3, 'CONTENT_SUBMITTED': 4, 'VERIFYING': 5, 'REVIEW_REQUIRED': 5, 'READY_FOR_RELEASE': 6, 'SETTLED': 7 };
            var curStep = stageMap[st] || 0;
            var labels = ['1. Invited', '2. Accepted / Deposit', '3. Funds Held', '4. Content Submitted', '5. Verifying', '6. Ready Release', '7. Settled'];

            var stepperHtml = '<div class="adm-collab-stepper">' + labels.map(function (lb, idx) {
                var num = idx + 1;
                var cls = num < curStep ? 'done' : (num === curStep ? 'current' : '');
                return '<div class="adm-collab-step ' + cls + '">' + lb + '</div>';
            }).join('') + '</div>';

            var esc = data.escrow_state || {};
            var txs = data.escrow_transactions || [];
            var invs = data.invoices || [];
            var deliv = data.deliverable;

            var html = '<div class="adm-modal-summary"><strong>' + admEscHtml(c.title || '') + '</strong>'
                + '<div style="font-size:0.8rem;color:var(--adm-muted);margin-top:4px;">Brand: <strong>' + admEscHtml(c.brand_name || '') + '</strong> &rarr; Creator: <strong>' + admEscHtml(c.creator_name || 'Pending Selection') + '</strong> &bull; Fixed Budget: <strong>₹' + Number(c.budget || 0).toLocaleString('en-IN') + '</strong></div>'
                + '<div style="font-size:0.77rem;color:var(--adm-muted);margin-top:4px;">Escrow Reference: <code>' + admEscHtml(esc.tx_reference || 'Not Deposited Yet') + '</code>' + (invs[0] ? (' &bull; Invoice: <code>' + admEscHtml(invs[0].invoice_number || '') + '</code>') : '') + '</div>'
                + '</div>'
                + stepperHtml;

            if (deliv) {
                var safeDelivUrl = admSafeUrl(deliv.content_url || '#');
                html += '<div class="adm-modal-section" style="margin-bottom:12px;"><h4>Deliverable &amp; Verification</h4><div style="font-size:0.8rem;">URL: <a href="' + admEscHtml(safeDelivUrl) + '" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;color:var(--adm-navy);">' + admEscHtml(deliv.content_url || '') + '</a> &bull; Status: <strong>' + admEscHtml(deliv.status || 'PENDING') + '</strong></div></div>';
            }
            html += '<div class="adm-modal-section"><h4>Transaction Ledger History (' + txs.length + ')</h4>';
            if (!txs.length) {
                html += '<div class="adm-muted" style="font-size:0.8rem;">No simulated escrow transactions recorded yet (Awaiting Brand Deposit).</div>';
            } else {
                html += '<div class="adm-table-wrap"><table class="adm-table" style="font-size:0.78rem;"><thead><tr><th>Ref</th><th>Type</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>'
                    + txs.map(function (tx) {
                        return '<tr><td style="font-family:monospace;">' + admEscHtml(tx.reference_code || '') + '</td><td>' + admEscHtml(tx.transaction_type || '') + '</td><td style="font-family:monospace;font-weight:700;">₹' + Number(tx.amount || 0).toLocaleString('en-IN') + '</td><td>' + admEscHtml(tx.status || '') + '</td><td>' + admEscHtml(tx.created_at || '') + '</td></tr>';
                    }).join('')
                    + '</tbody></table></div>';
            }
            html += '</div>';
            bodyEl.innerHTML = html;
        });
}

function admOpenRefundModal(campaignId, campaignTitle, actionType) {
    var backdrop = document.getElementById('admModalBackdrop');
    var card = document.getElementById('admModalCard');
    var titleEl = document.getElementById('admModalTitle');
    var bodyEl = document.getElementById('admModalBody');
    if (!backdrop || !titleEl || !bodyEl) return;

    if (card) { card.classList.remove('wide'); card.classList.remove('profile-wide'); }
    var isApprove = (actionType === 'approve_refund');
    titleEl.textContent = (isApprove ? 'Approve Simulated Refund' : 'Reject Refund Request') + ' — #' + campaignId;
    bodyEl.innerHTML = '';

    var p = document.createElement('p');
    p.style.fontSize = '0.86rem'; p.style.color = '#142B49'; p.style.marginBottom = '10px';
    p.textContent = isApprove
        ? 'Approving returns simulated escrow funds for "' + campaignTitle + '" to the brand wallet and prevents duplicate refunds.'
        : 'Rejecting declines reimbursement for "' + campaignTitle + '" and records your rationale in the audit log.';
    bodyEl.appendChild(p);

    var form = document.createElement('form');
    form.method = 'POST';
    form.action = ADM_BASE_URL + '/admin.php?tab=refunds';
    [['csrf_token', ADM_CSRF_TOKEN], ['action', actionType], ['campaign_id', String(campaignId)]].forEach(function (pair) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = pair[0]; h.value = pair[1];
        form.appendChild(h);
    });

    var ta = document.createElement('textarea');
    ta.name = 'refund_reason';
    ta.className = 'adm-modal-textarea';
    ta.placeholder = isApprove ? 'Enter refund approval reason...' : 'Enter reason for rejecting refund request...';
    ta.value = isApprove ? 'Deliverable not fulfilled' : '';
    form.appendChild(ta);

    var errEl = document.createElement('div');
    errEl.className = 'adm-inline-error';
    form.appendChild(errEl);

    form.onsubmit = function () {
        if (!ta.value.trim()) {
            errEl.textContent = 'Please provide a reason.';
            ta.focus();
            return false;
        }
        return true;
    };

    var foot = document.createElement('div');
    foot.style.display = 'flex'; foot.style.justifyContent = 'flex-end'; foot.style.gap = '8px'; foot.style.marginTop = '12px';
    var cancel = document.createElement('button');
    cancel.type = 'button'; cancel.className = 'adm-btn adm-btn-outline adm-btn-sm'; cancel.textContent = 'Cancel';
    cancel.onclick = admCloseModal;
    var sub = document.createElement('button');
    sub.type = 'submit';
    sub.className = isApprove ? 'adm-btn adm-btn-gold adm-btn-sm' : 'adm-btn adm-btn-danger adm-btn-sm';
    sub.textContent = isApprove ? 'Confirm Refund' : 'Confirm Reject';
    foot.appendChild(cancel); foot.appendChild(sub);
    form.appendChild(foot);
    bodyEl.appendChild(form);
    backdrop.classList.add('is-open');
    setTimeout(function () { ta.focus(); }, 30);
}

document.addEventListener('DOMContentLoaded', function () {
    var modalBackdrop = document.getElementById('admModalBackdrop');
    if (modalBackdrop) {
        modalBackdrop.addEventListener('click', function (e) {
            if (e.target === modalBackdrop) admCloseModal();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') admCloseModal();
        });
    }

    var admProfileToggle = document.getElementById('admProfileMenuToggle');
    var admProfileDrop = document.getElementById('admProfileDropdown');

    // 0. Admin Header Bell Notification Dropdown + Profile Menu + Live Poll
    var admBellToggle = document.getElementById('admNotifBellToggle');
    var admNotifDrop = document.getElementById('admNotifDropdown');

    function closeAllHeaderMenus(exceptId) {
        if (admNotifDrop && exceptId !== 'notif' && !admNotifDrop.hidden) {
            admNotifDrop.hidden = true;
            if (admBellToggle) admBellToggle.setAttribute('aria-expanded', 'false');
        }
        if (admProfileDrop && exceptId !== 'profile' && !admProfileDrop.hidden) {
            admProfileDrop.hidden = true;
            if (admProfileToggle) admProfileToggle.setAttribute('aria-expanded', 'false');
        }
    }

    if (admProfileToggle && admProfileDrop) {
        admProfileToggle.addEventListener('click', function (e) {
            e.stopPropagation();
            closeAdmDrops(null);
            closeAllHeaderMenus('profile');
            var nextOpen = admProfileDrop.hidden;
            admProfileDrop.hidden = !nextOpen;
            admProfileToggle.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
        });
    }

    if (admBellToggle && admNotifDrop) {
        var admCsrf = admNotifDrop.getAttribute('data-csrf') || '';
        var admEndpoint = admNotifDrop.getAttribute('data-endpoint') || 'admin.php?tab=notifications';
        var admPollUrl = admNotifDrop.getAttribute('data-poll-url') || '';
        function syncAdmBadges(cnt) {
            var c = Math.max(0, Number(cnt || 0));
            var b = document.getElementById('admHeaderNotifBadge');
            if (b) { b.style.display = c > 0 ? '' : 'none'; b.textContent = String(c); }
            var dc = document.getElementById('admDropUnreadCount');
            if (dc) dc.textContent = String(c);
            var ma = document.getElementById('admDropMarkAllRead');
            if (ma) ma.disabled = c <= 0;
        }
        function postAdmNotif(act, nid) {
            var fd = new FormData();
            fd.append('csrf_token', admCsrf);
            fd.append('action', act);
            if (nid) fd.append('notif_id', String(nid));
            fd.append('ajax', '1');
            return fetch(admEndpoint, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
        }
        admBellToggle.addEventListener('click', function (e) {
            e.stopPropagation();
            closeAdmDrops(null);
            closeAllHeaderMenus('notif');
            var isOpen = !admNotifDrop.hidden;
            admNotifDrop.hidden = isOpen;
            admBellToggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
        });
        document.addEventListener('click', function (e) {
            if (!admNotifDrop.hidden && !admNotifDrop.contains(e.target) && e.target !== admBellToggle && !admBellToggle.contains(e.target)) {
                admNotifDrop.hidden = true;
                admBellToggle.setAttribute('aria-expanded', 'false');
            }
            if (admProfileDrop && !admProfileDrop.hidden && !admProfileDrop.contains(e.target) && e.target !== admProfileToggle && !admProfileToggle.contains(e.target)) {
                admProfileDrop.hidden = true;
                admProfileToggle.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeAllHeaderMenus('');
            }
        });
        if (admPollUrl) {
            function pollAdminNotifications() {
                if (document.visibilityState === 'hidden') return;
                fetch(admPollUrl, { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) {
                        if (!d || !d.success) return;
                        syncAdmBadges(d.unread_count);
                    })
                    .catch(function () {});
            }
            setInterval(pollAdminNotifications, 15000);
        }
        admNotifDrop.addEventListener('click', function (e) {
            var rBtn = e.target.closest('[data-adm-drop-read]');
            if (rBtn) {
                e.preventDefault();
                e.stopPropagation();
                var rid = rBtn.getAttribute('data-adm-drop-read');
                postAdmNotif('mark_notif_read', rid).then(function (data) {
                    if (data && data.success) {
                        var item = admNotifDrop.querySelector('[data-notif-item="' + rid + '"]');
                        if (item) item.classList.remove('unread');
                        rBtn.remove();
                        syncAdmBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            var dBtn = e.target.closest('[data-adm-drop-dismiss]');
            if (dBtn) {
                e.preventDefault();
                e.stopPropagation();
                var did = dBtn.getAttribute('data-adm-drop-dismiss');
                postAdmNotif('dismiss_notif', did).then(function (data) {
                    if (data && data.success) {
                        var item = admNotifDrop.querySelector('[data-notif-item="' + did + '"]');
                        if (item) item.remove();
                        syncAdmBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            var oLink = e.target.closest('[data-notif-open]');
            if (oLink) {
                var oid = oLink.getAttribute('data-notif-open');
                if (oid) postAdmNotif('mark_notif_read', oid).catch(function () {});
            }
        });
        var admMa = document.getElementById('admDropMarkAllRead');
        if (admMa) {
            admMa.addEventListener('click', function (e) {
                e.preventDefault();
                postAdmNotif('mark_all_notifs_read', 0).then(function (data) {
                    if (data && data.success) {
                        admNotifDrop.querySelectorAll('.adm-notif-drop-item.unread').forEach(function (el) { el.classList.remove('unread'); });
                        admNotifDrop.querySelectorAll('[data-adm-drop-read]').forEach(function (el) { el.remove(); });
                        syncAdmBadges(data.unread_count);
                    }
                }).catch(function () {});
            });
        }
    }

    // 1. Horizontal Top Navigation Dropdowns + Responsive Drawer
    var toggle = document.getElementById('admHorizNavToggle');
    var navEl = document.getElementById('admHorizNav');
    var admDrops = Array.prototype.slice.call(document.querySelectorAll('[data-adm-nav-dropdown]'));
    var admCloseTimers = new WeakMap();

    function cancelAdmTimer(w) {
        var tid = admCloseTimers.get(w);
        if (tid) {
            clearTimeout(tid);
            admCloseTimers.delete(w);
        }
    }

    function setAdmDropdownState(w, openState, pinned) {
        cancelAdmTimer(w);
        var t = w.querySelector('.adm-nav-trigger');
        var m = w.querySelector('.adm-nav-dropdown');
        w.classList.toggle('open', openState);
        w.dataset.pinned = (openState && pinned) ? '1' : '0';
        if (t) t.setAttribute('aria-expanded', openState ? 'true' : 'false');
        if (m) m.hidden = !openState;
    }

    function closeAdmDrops(exceptWrap) {
        admDrops.forEach(function (w) {
            if (w === exceptWrap) return;
            setAdmDropdownState(w, false, false);
        });
    }

    admDrops.forEach(function (w) {
        var t = w.querySelector('.adm-nav-trigger');
        var m = w.querySelector('.adm-nav-dropdown');
        if (!t || !m) return;

        t.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (typeof closeAllHeaderMenus === 'function') closeAllHeaderMenus('');
            var isPinnedOpen = w.classList.contains('open') && w.dataset.pinned === '1';
            var openNow = !isPinnedOpen;
            closeAdmDrops(w);
            setAdmDropdownState(w, openNow, openNow);
        });

        w.addEventListener('mouseenter', function () {
            if (window.innerWidth > 1024) {
                cancelAdmTimer(w);
                if (typeof closeAllHeaderMenus === 'function') closeAllHeaderMenus('');
                closeAdmDrops(w);
                setAdmDropdownState(w, true, w.dataset.pinned === '1');
            }
        });

        m.addEventListener('mouseenter', function () {
            if (window.innerWidth > 1024) {
                cancelAdmTimer(w);
            }
        });

        w.addEventListener('mouseleave', function () {
            if (window.innerWidth > 1024 && w.dataset.pinned !== '1') {
                cancelAdmTimer(w);
                var tid = setTimeout(function () {
                    if (w.dataset.pinned !== '1') {
                        setAdmDropdownState(w, false, false);
                    }
                }, 240);
                admCloseTimers.set(w, tid);
            }
        });

        m.querySelectorAll('a').forEach(function (subLink) {
            subLink.addEventListener('click', function () {
                closeAdmDrops(null);
                if (navEl && navEl.classList.contains('open')) {
                    navEl.classList.remove('open');
                    if (toggle) toggle.setAttribute('aria-expanded', 'false');
                }
            });
        });
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-adm-nav-dropdown]')) closeAdmDrops(null);
        if (navEl && navEl.classList.contains('open') && !e.target.closest('.adm-top-shell')) {
            navEl.classList.remove('open');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAdmDrops(null);
            if (navEl && navEl.classList.contains('open')) {
                navEl.classList.remove('open');
                if (toggle) toggle.setAttribute('aria-expanded', 'false');
            }
        }
    });
    if (toggle && navEl) {
        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            var isOpen = navEl.classList.toggle('open');
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
    }

    // 2. Quick Client-Side Filter + Unified Users Directory Controller
    var search = document.getElementById('adminGlobalSearch');
    var usersContainer = document.getElementById('admUsersContainer');
    var usersJsonEl = document.getElementById('admUsersDatasetJson');

    if (usersContainer && usersJsonEl) {
        (function () {
            var allDirUsers = [];
            try { allDirUsers = JSON.parse(usersJsonEl.textContent || '[]') || []; } catch (err) { allDirUsers = []; }

            var perPage = 9;
            var urlParams = new URLSearchParams(window.location.search);
            var storedView = null;
            try { storedView = localStorage.getItem('ct_admin_users_view'); } catch (e) {}
            var activeRole = usersContainer.getAttribute('data-initial-role') || 'all';
            var activeView = urlParams.has('view')
                ? (urlParams.get('view') === 'table' ? 'table' : 'card')
                : ((storedView === 'table' || storedView === 'card') ? storedView : (usersContainer.getAttribute('data-initial-view') || 'card'));
            var currentPage = Math.max(1, parseInt(usersContainer.getAttribute('data-initial-page') || '1', 10) || 1);

            var searchInput = document.getElementById('admUsersSearchInput');
            var statusSelect = document.getElementById('admUsersStatusFilter');
            var filterForm = document.getElementById('admUsersFilterForm');
            var resetBtn = document.getElementById('admUsersResetBtn');
            var subHidden = document.getElementById('admUsersSubHidden');
            var viewHidden = document.getElementById('admUsersViewHidden');
            var cardGrid = document.getElementById('admUsersCardView');
            var tableWrap = document.getElementById('admUsersTableView');
            var tableBody = document.getElementById('admUsersTableBody');
            var emptyEl = document.getElementById('admUsersEmptyState');
            var pagWrap = document.getElementById('admUsersPagination');
            var pagSummary = document.getElementById('admUsersPageSummary');
            var pagBtns = document.getElementById('admUsersPageBtns');
            var roleTabs = Array.prototype.slice.call(document.querySelectorAll('[data-role-tab]'));
            var viewBtns = Array.prototype.slice.call(document.querySelectorAll('[data-users-view-btn]'));

            function escH(str) {
                return String(str == null ? '' : str)
                    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            }

            function syncUrlState() {
                try {
                    var subMap = { all: 'all', creator: 'creators', brand: 'brands' };
                    var p = new URLSearchParams(window.location.search);
                    p.set('tab', 'users');
                    p.set('sub', subMap[activeRole] || 'all');
                    p.set('view', activeView);
                    if (activeRole === 'creator' || activeRole === 'brand') {
                        p.set('role_filter', activeRole);
                    } else {
                        p.delete('role_filter');
                    }
                    var stVal = statusSelect ? statusSelect.value : '';
                    if (stVal) p.set('status_filter', stVal); else p.delete('status_filter');
                    var qVal = searchInput ? searchInput.value.trim() : '';
                    if (qVal) p.set('user_search', qVal); else p.delete('user_search');
                    if (currentPage > 1) p.set('page', String(currentPage)); else p.delete('page');
                    window.history.replaceState(null, '', window.location.pathname + '?' + p.toString());
                } catch (e) {}
            }

            function updateRoleAndSummaryCounts() {
                var allCnt = allDirUsers.length;
                var crCnt = 0, brCnt = 0, actCnt = 0, suspCnt = 0;
                allDirUsers.forEach(function (u) {
                    if (u.role === 'creator') crCnt++;
                    else if (u.role === 'brand') brCnt++;
                    if (u.status === 'SUSPENDED') suspCnt++;
                    else actCnt++;
                });
                var elAll = document.getElementById('admTabCountAll');
                var elCr = document.getElementById('admTabCountCreator');
                var elBr = document.getElementById('admTabCountBrand');
                var elAct = document.getElementById('admUsersActiveBadge');
                var elSusp = document.getElementById('admUsersSuspBadge');
                if (elAll) elAll.textContent = String(allCnt);
                if (elCr) elCr.textContent = String(crCnt);
                if (elBr) elBr.textContent = String(brCnt);
                if (elAct) elAct.textContent = actCnt + ' Active';
                if (elSusp) {
                    elSusp.textContent = suspCnt + ' Suspended';
                    elSusp.hidden = (suspCnt === 0);
                }
            }

            function getFilteredUsers() {
                var q = (searchInput ? searchInput.value : '').toLowerCase().trim();
                var st = statusSelect ? statusSelect.value.toUpperCase().trim() : '';
                return allDirUsers.filter(function (u) {
                    if (activeRole === 'creator' && u.role !== 'creator') return false;
                    if (activeRole === 'brand' && u.role !== 'brand') return false;
                    if (st === 'ACTIVE' && u.status === 'SUSPENDED') return false;
                    if (st === 'SUSPENDED' && u.status !== 'SUSPENDED') return false;
                    if (q) {
                        var hay = (u.name + ' ' + u.email + ' ' + (u.handle || '') + ' ' + (u.platform || '')).toLowerCase();
                        if (hay.indexOf(q) === -1) return false;
                    }
                    return true;
                });
            }

            function buildActionHtml(u) {
                var html = '<button type="button" class="adm-btn adm-btn-outline adm-btn-sm" data-prof-uid="' + u.id + '">Profile</button>';
                if (u.is_self) {
                    html += '<span style="font-size:0.74rem;color:var(--adm-muted);text-align:center;flex:1;">Current Session</span>';
                } else if (u.status === 'SUSPENDED') {
                    html += '<button type="button" class="adm-btn adm-btn-success adm-btn-sm" data-act-uid="' + u.id + '" data-act-intent="reactivate">Activate</button>';
                } else {
                    html += '<button type="button" class="adm-btn adm-btn-danger adm-btn-sm" data-act-uid="' + u.id + '" data-act-intent="suspend">Suspend</button>';
                }
                return html;
            }

            function renderUsersUI() {
                var filtered = getFilteredUsers();
                var total = filtered.length;
                var totalPages = Math.max(1, Math.ceil(total / perPage));
                if (currentPage > totalPages) currentPage = totalPages;
                if (currentPage < 1) currentPage = 1;
                var startIdx = (currentPage - 1) * perPage;
                var pageItems = filtered.slice(startIdx, startIdx + perPage);

                // Sync role tab active state
                roleTabs.forEach(function (tabEl) {
                    var r = tabEl.getAttribute('data-role-tab');
                    var isAct = (r === activeRole);
                    tabEl.classList.toggle('active', isAct);
                    tabEl.setAttribute('aria-selected', isAct ? 'true' : 'false');
                });
                if (subHidden) {
                    subHidden.value = activeRole === 'creator' ? 'creators' : (activeRole === 'brand' ? 'brands' : 'all');
                }
                if (viewHidden) viewHidden.value = activeView;

                // Sync view toggle active state
                viewBtns.forEach(function (vb) {
                    var v = vb.getAttribute('data-users-view-btn');
                    var isAct = (v === activeView);
                    vb.classList.toggle('active', isAct);
                    vb.setAttribute('aria-pressed', isAct ? 'true' : 'false');
                });

                // Sync reset button visibility
                var hasFilter = !!(activeRole !== 'all' || (statusSelect && statusSelect.value) || (searchInput && searchInput.value.trim()));
                if (resetBtn) resetBtn.hidden = !hasFilter;

                if (pageItems.length === 0) {
                    if (cardGrid) { cardGrid.innerHTML = ''; cardGrid.hidden = true; }
                    if (tableBody) tableBody.innerHTML = '';
                    if (tableWrap) tableWrap.hidden = true;
                    if (emptyEl) emptyEl.hidden = false;
                    if (pagWrap) pagWrap.hidden = true;
                    syncUrlState();
                    return;
                }

                if (emptyEl) emptyEl.hidden = true;

                // Render Card View
                if (cardGrid) {
                    cardGrid.innerHTML = pageItems.map(function (u) {
                        var isSusp = u.status === 'SUSPENDED';
                        var roleCls = u.role === 'brand' ? 'role-brand' : 'role-creator';
                        var roleLabel = u.role === 'brand' ? 'Brand' : 'Creator';
                        var stCls = isSusp ? 'red' : 'green';
                        var stLabel = isSusp ? 'Suspended' : 'Active';
                        var socialStr = u.handle ? (u.platform + ' • ' + u.handle) : u.platform;
                        var avatarHtml = '<span class="adm-usr-initials">' + escH(u.initials) + '</span>' +
                            (u.has_avatar ? '<img src="' + escH(u.avatar_url) + '" alt="' + escH(u.name) + '" class="adm-usr-avatar-img" onerror="this.style.display=\'none\';">' : '');
                        return '<article class="adm-usr-card" id="adm-user-card-' + u.id + '" data-user-card-id="' + u.id + '">' +
                            '<div class="adm-usr-card-head">' +
                                '<div class="adm-usr-card-identity">' +
                                    '<div class="adm-usr-avatar-wrap">' + avatarHtml + '</div>' +
                                    '<div class="adm-usr-text-col">' +
                                        '<div class="adm-usr-name" title="' + escH(u.name) + '">' + escH(u.name) + '</div>' +
                                        '<div class="adm-usr-email" title="' + escH(u.email) + '">' + escH(u.email) + '</div>' +
                                    '</div>' +
                                '</div>' +
                                '<span class="adm-pill ' + roleCls + '">' + roleLabel + '</span>' +
                            '</div>' +
                            '<div class="adm-usr-card-meta">' +
                                '<div class="adm-usr-meta-row"><span class="adm-usr-meta-lbl">Social Media</span><span class="adm-usr-meta-val mono" title="' + escH(socialStr) + '">' + escH(socialStr) + '</span></div>' +
                                '<div class="adm-usr-meta-row"><span class="adm-usr-meta-lbl">Joined Date</span><span class="adm-usr-meta-val mono">' + escH(u.joined_date) + '</span></div>' +
                                '<div class="adm-usr-meta-row"><span class="adm-usr-meta-lbl">Status</span><span data-user-status-wrap="' + u.id + '"><span class="adm-pill ' + stCls + '" data-user-status-pill="' + u.id + '">' + stLabel + '</span></span></div>' +
                            '</div>' +
                            '<div class="adm-usr-card-actions" data-user-actions="' + u.id + '">' + buildActionHtml(u) + '</div>' +
                        '</article>';
                    }).join('');
                    cardGrid.hidden = (activeView !== 'card');
                }

                // Render Table View
                if (tableBody && tableWrap) {
                    tableBody.innerHTML = pageItems.map(function (u) {
                        var isSusp = u.status === 'SUSPENDED';
                        var roleCls = u.role === 'brand' ? 'role-brand' : 'role-creator';
                        var roleLabel = u.role === 'brand' ? 'Brand' : 'Creator';
                        var stCls = isSusp ? 'red' : 'green';
                        var stLabel = isSusp ? 'Suspended' : 'Active';
                        var tblAvatarHtml = '<div class="adm-usr-avatar-wrap sm"><span class="adm-usr-initials sm">' + escH(u.initials) + '</span>' +
                            (u.has_avatar ? '<img src="' + escH(u.avatar_url) + '" alt="' + escH(u.name) + '" class="adm-usr-avatar-img" onerror="this.style.display=\'none\';">' : '') +
                            '</div>';
                        return '<tr id="adm-user-row-' + u.id + '">' +
                            '<td>' +
                                '<div class="adm-user-cell">' +
                                    tblAvatarHtml +
                                    '<div><div class="adm-usr-name">' + escH(u.name) + '</div><div class="adm-usr-email">' + escH(u.email) + '</div></div>' +
                                '</div>' +
                            '</td>' +
                            '<td><span class="adm-pill ' + roleCls + '">' + roleLabel + '</span></td>' +
                            '<td><div style="font-weight:600;">' + escH(u.platform) + '</div><div style="font-size:0.76rem;color:var(--adm-muted);font-family:\'JetBrains Mono\',monospace;">' + escH(u.handle || '—') + '</div></td>' +
                            '<td style="font-size:0.78rem;color:var(--adm-muted);font-family:\'JetBrains Mono\',monospace;">' + escH(u.joined_date) + '</td>' +
                            '<td><div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;" data-user-status-wrap="' + u.id + '"><span class="adm-pill ' + stCls + '" data-user-status-pill="' + u.id + '">' + stLabel + '</span></div></td>' +
                            '<td><div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;" data-user-actions="' + u.id + '">' + buildActionHtml(u) + '</div></td>' +
                        '</tr>';
                    }).join('');
                    tableWrap.hidden = (activeView !== 'table');
                }

                // Bind action buttons cleanly via delegation
                // Render Pagination
                if (pagWrap && pagSummary && pagBtns) {
                    if (totalPages <= 1) {
                        pagWrap.hidden = true;
                    } else {
                        pagWrap.hidden = false;
                        pagSummary.textContent = 'Showing page ' + currentPage + ' of ' + totalPages + ' (' + total + ' accounts)';
                        var pHtml = '';
                        if (currentPage > 1) {
                            pHtml += '<button type="button" class="adm-btn adm-btn-outline adm-btn-sm" data-users-page="' + (currentPage - 1) + '">Prev</button>';
                        }
                        for (var p = 1; p <= totalPages; p++) {
                            pHtml += '<button type="button" class="adm-btn adm-btn-outline adm-btn-sm ' + (p === currentPage ? 'active' : '') + '" data-users-page="' + p + '">' + p + '</button>';
                        }
                        if (currentPage < totalPages) {
                            pHtml += '<button type="button" class="adm-btn adm-btn-outline adm-btn-sm" data-users-page="' + (currentPage + 1) + '">Next</button>';
                        }
                        pagBtns.innerHTML = pHtml;
                    }
                }
                syncUrlState();
            }

            // Event Delegation for Profile / Suspend / Activate buttons inside both views
            usersContainer.addEventListener('click', function (e) {
                var profBtn = e.target.closest('[data-prof-uid]');
                if (profBtn) {
                    var uid = parseInt(profBtn.getAttribute('data-prof-uid'), 10);
                    if (uid) admOpenUserProfile(uid);
                    return;
                }
                var actBtn = e.target.closest('[data-act-uid]');
                if (actBtn) {
                    var aUid = parseInt(actBtn.getAttribute('data-act-uid'), 10);
                    var intent = actBtn.getAttribute('data-act-intent');
                    var targetUser = allDirUsers.find(function (x) { return x.id === aUid; });
                    var uName = targetUser ? targetUser.name : ('User #' + aUid);
                    if (intent === 'suspend') {
                        admOpenUserActionModal(aUid, uName, 'SUSPENDED', 'ACTIVE', 'suspend');
                    } else {
                        admOpenUserActionModal(aUid, uName, 'ACTIVE', 'SUSPENDED', 'reactivate');
                    }
                    return;
                }
                var pgBtn = e.target.closest('[data-users-page]');
                if (pgBtn) {
                    e.preventDefault();
                    currentPage = parseInt(pgBtn.getAttribute('data-users-page'), 10) || 1;
                    renderUsersUI();
                }
            });

            // Role Filter Tabs (zero-reload)
            roleTabs.forEach(function (tabEl) {
                tabEl.addEventListener('click', function (e) {
                    e.preventDefault();
                    activeRole = tabEl.getAttribute('data-role-tab') || 'all';
                    currentPage = 1;
                    renderUsersUI();
                });
            });

            // Card / Table View Toggle (preserves current filter, search & page)
            viewBtns.forEach(function (vb) {
                vb.addEventListener('click', function () {
                    activeView = vb.getAttribute('data-users-view-btn') === 'table' ? 'table' : 'card';
                    try { localStorage.setItem('ct_admin_users_view', activeView); } catch (e) {}
                    renderUsersUI();
                });
            });

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    if (search && search.value !== searchInput.value) search.value = searchInput.value;
                    currentPage = 1;
                    renderUsersUI();
                });
            }
            if (statusSelect) {
                statusSelect.addEventListener('change', function () {
                    currentPage = 1;
                    renderUsersUI();
                });
            }
            if (filterForm) {
                filterForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    currentPage = 1;
                    renderUsersUI();
                });
            }
            if (resetBtn) {
                resetBtn.addEventListener('click', function () {
                    activeRole = 'all';
                    if (searchInput) searchInput.value = '';
                    if (search) search.value = '';
                    if (statusSelect) statusSelect.value = '';
                    currentPage = 1;
                    renderUsersUI();
                });
            }
            if (search) {
                if (searchInput && searchInput.value && !search.value) search.value = searchInput.value;
                search.addEventListener('input', function (e) {
                    if (searchInput) searchInput.value = e.target.value;
                    currentPage = 1;
                    renderUsersUI();
                });
            }

            window.admSyncUserStatus = function (userId, newStatus) {
                var st = String(newStatus || 'ACTIVE').toUpperCase() === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE';
                allDirUsers.forEach(function (u) {
                    if (u.id === userId) u.status = st;
                });
                updateRoleAndSummaryCounts();
                renderUsersUI();
            };

            updateRoleAndSummaryCounts();
            renderUsersUI();
        })();
    } else if (search) {
        search.addEventListener('input', function (e) {
            var q = e.target.value.toLowerCase().trim();
            document.querySelectorAll('.adm-table tbody tr').forEach(function (row) {
                row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
            document.querySelectorAll('.adm-preview-card').forEach(function (card) {
                card.style.display = card.textContent.toLowerCase().includes(q) ? 'flex' : 'none';
            });
        });
    }

    // 3. Database-Driven Charts (Overview & Reports)
    <?php if ($chartsData !== null): ?>
    if (typeof Chart !== 'undefined') {
        var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : {
            text: '#142B49', muted: '#64748B', grid: 'rgba(148,163,184,0.2)', navyBar: '#061A38', borderColor: '#FFFFFF'
        };
        Chart.defaults.color = pal.muted;
        Chart.defaults.font.family = "'Inter', sans-serif";
        Chart.defaults.font.size = 11;

        var cData = <?= json_encode($chartsData, JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        function initChart(id, cfg) {
            var el = document.getElementById(id);
            if (!el) return;
            new Chart(el, cfg);
        }

        // Platform Growth (Brands & Creators monthly trend)
        if (cData.platform_growth) {
            initChart('chartPlatformGrowth', {
                type: 'line',
                data: {
                    labels: cData.platform_growth.labels.length ? cData.platform_growth.labels : ['Current Cohort'],
                    datasets: [
                        { label: 'Brands', data: cData.platform_growth.brands.length ? cData.platform_growth.brands : [cData.registrations.counts[0] || 0], borderColor: '#F2B705', backgroundColor: 'rgba(242,183,5,0.16)', borderWidth: 2.5, fill: true, tension: 0.35, pointRadius: 4 },
                        { label: 'Creators', data: cData.platform_growth.creators.length ? cData.platform_growth.creators : [cData.registrations.counts[1] || 0], borderColor: '#2563EB', backgroundColor: 'rgba(37,99,235,0.14)', borderWidth: 2.5, fill: true, tension: 0.35, pointRadius: 4 }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { labels: { color: pal.text, font: { weight: '600' } } } },
                    scales: {
                        x: { grid: { display: false }, ticks: { color: pal.muted } },
                        y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { precision: 0, color: pal.muted } }
                    }
                }
            });
        }

        // Monthly Campaign Activity (Overview & Reports)
        initChart('chartMonthlyCampaigns', {
            type: 'bar',
            data: {
                labels: cData.monthly_campaigns.labels.length ? cData.monthly_campaigns.labels : ['No Data'],
                datasets: [
                    { label: 'Created', data: cData.monthly_campaigns.created, backgroundColor: pal.navyBar || '#061A38', dataCtThemeNavyBar: true, borderRadius: 6 },
                    { label: 'Settled', data: cData.monthly_campaigns.settled, backgroundColor: '#F2B705', borderRadius: 6 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: pal.text, font: { weight: '600' } } } },
                scales: {
                    x: { grid: { display: false }, ticks: { color: pal.muted } },
                    y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { precision: 0, color: pal.muted } }
                }
            }
        });

        // Collaboration Distribution Doughnut (Overview & Reports)
        if (cData.collaboration_distribution) {
            initChart('chartCollabDistribution', {
                type: 'doughnut',
                data: {
                    labels: cData.collaboration_distribution.labels,
                    datasets: [{ data: cData.collaboration_distribution.counts, backgroundColor: ['#F2B705', '#D97706', '#2563EB', '#15803D'], borderWidth: 2, borderColor: pal.borderColor || '#FFFFFF' }]
                },
                options: { responsive: true, maintainAspectRatio: false, cutout: '64%', plugins: { legend: { position: 'bottom', labels: { color: pal.text, font: { weight: '600' } } } } }
            });
        }

        // Compact Escrow & Verification Charts on Overview
        initChart('chartOverviewEscrow', {
            type: 'bar',
            data: {
                labels: cData.escrow_overview.labels,
                datasets: [{ label: 'INR (Simulated)', data: cData.escrow_overview.amounts, backgroundColor: ['#F2B705', '#15803D', '#B91C1C', '#2563EB'], borderRadius: 6 }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { grid: { display: false }, ticks: { color: pal.muted } }, y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { color: pal.muted } } }
            }
        });

        if (cData.verification_overview) {
            initChart('chartOverviewVerification', {
                type: 'bar',
                data: {
                    labels: ['Verified', 'Pending', 'Retained', 'Removed'],
                    datasets: [{ label: 'Deliverables', data: cData.verification_overview.counts, backgroundColor: ['#15803D', '#F2B705', '#2563EB', '#B91C1C'], borderRadius: 6 }]
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { x: { grid: { display: false }, ticks: { color: pal.muted } }, y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { precision: 0, color: pal.muted } } }
                }
            });
        }

        // Reports Tab Charts
        initChart('chartReportEscrow', {
            type: 'doughnut',
            data: {
                labels: cData.escrow_overview.labels,
                datasets: [{ data: cData.escrow_overview.amounts, backgroundColor: ['#F2B705', '#15803D', '#B91C1C', '#2563EB'], borderWidth: 2, borderColor: pal.borderColor || '#FFFFFF' }]
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '64%', plugins: { legend: { position: 'bottom', labels: { color: pal.text, font: { weight: '600' } } } } }
        });
        initChart('chartReportDisputes', {
            type: 'bar',
            data: {
                labels: cData.dispute_stats.labels,
                datasets: [{ label: 'Disputes', data: cData.dispute_stats.counts, backgroundColor: ['#B91C1C', '#15803D', pal.navyBar || '#061A38', '#64748B'], borderRadius: 5 }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { grid: { display: false }, ticks: { color: pal.muted } },
                    y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { precision: 0, color: pal.muted } }
                }
            }
        });
        initChart('chartReportVerification', {
            type: 'doughnut',
            data: {
                labels: cData.verification_status.labels,
                datasets: [{ data: cData.verification_status.counts, backgroundColor: ['#15803D', '#F2B705', '#B91C1C'], borderWidth: 2, borderColor: pal.borderColor || '#FFFFFF' }]
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '64%', plugins: { legend: { position: 'bottom', labels: { color: pal.text, font: { weight: '600' } } } } }
        });
        initChart('chartReportRefunds', {
            type: 'line',
            data: {
                labels: cData.monthly_refunds.labels,
                datasets: [{ label: 'Refunded (INR)', data: cData.monthly_refunds.amounts, borderColor: '#B91C1C', backgroundColor: 'rgba(185,28,28,0.12)', fill: true, tension: 0.3 }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: pal.text, font: { weight: '600' } } } },
                scales: {
                    x: { grid: { display: false }, ticks: { color: pal.muted } },
                    y: { beginAtZero: true, grid: { color: pal.grid }, ticks: { color: pal.muted } }
                }
            }
        });
    }
    <?php endif; ?>

    function bindTaxPreview(feeInputId, gstInputId, onUpdate) {
        var feeEl = document.getElementById(feeInputId);
        var gstEl = document.getElementById(gstInputId);
        if (!feeEl || !gstEl) return;
        function fmtInr(n) {
            return '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function recalc() {
            var fp = Math.max(0, Math.min(25, parseFloat(feeEl.value || '0') || 0));
            var gp = Math.max(0, Math.min(28, parseFloat(gstEl.value || '0') || 0));
            var base = 12000;
            var fee = Math.round(base * (fp / 100) * 100) / 100;
            var gst = Math.round(fee * (gp / 100) * 100) / 100;
            var total = Math.round((base + fee + gst) * 100) / 100;
            onUpdate(fp, gp, fmtInr(fee), fmtInr(gst), fmtInr(total));
        }
        feeEl.addEventListener('input', recalc);
        gstEl.addEventListener('input', recalc);
    }

    bindTaxPreview('escCommPctInput', 'escGstPctInput', function(fp, gp, feeStr, gstStr, totStr) {
        var fpEl = document.getElementById('escPreviewFeePct');
        var gpEl = document.getElementById('escPreviewGstPct');
        var fEl = document.getElementById('escPreviewFee');
        var gEl = document.getElementById('escPreviewGst');
        var tEl = document.getElementById('escPreviewTotal');
        if (fpEl) fpEl.textContent = fp.toFixed(1);
        if (gpEl) gpEl.textContent = gp.toFixed(1);
        if (fEl) fEl.textContent = feeStr;
        if (gEl) gEl.textContent = gstStr;
        if (tEl) tEl.textContent = totStr;
    });

    bindTaxPreview('admFeePctInput', 'admGstPctInput', function(fp, gp, feeStr, gstStr, totStr) {
        var rEl = document.getElementById('revPreviewRates');
        var fEl = document.getElementById('revPreviewFee');
        var gEl = document.getElementById('revPreviewGst');
        var tEl = document.getElementById('revPreviewTotal');
        if (rEl) rEl.textContent = fp.toFixed(1) + '% Fee + ' + gp.toFixed(1) + '% GST';
        if (fEl) fEl.textContent = feeStr;
        if (gEl) gEl.textContent = gstStr;
        if (tEl) tEl.textContent = totStr;
    });
});
</script>
<script src="<?= BASE_URL ?>/assets/js/theme.js?v=<?= @filemtime(__DIR__ . '/assets/js/theme.js') ?: time() ?>"></script>
</body>
</html>
