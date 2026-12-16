<?php
/**
 * CreatorTrust — Brand Sponsor Dashboard & Operations Portal
 * Unified 13-module SaaS dashboard backed by Core PHP 8, MySQL PDO, and DemoDataService.
 */

require_once __DIR__ . '/includes/auth_helper.php';
require_once __DIR__ . '/includes/format_helper.php';
require_once __DIR__ . '/services/DemoDataService.php';
require_once __DIR__ . '/services/PaymentGatewayService.php';
require_once __DIR__ . '/includes/brand_escrow_card.php';
require_once __DIR__ . '/includes/bank_account_handler.php';

$isJsonOrFile = (
    !empty($_GET['creator_profile_id'])
    || !empty($_GET['offer_detail_id'])
    || !empty($_GET['campaign_work_id'])
    || !empty($_GET['campaign_manage_id'])
    || !empty($_GET['snapshot_file'])
    || !empty($_GET['media_file'])
    || !empty($_GET['evidence_file'])
    || (!empty($_GET['export']) && $_GET['export'] === 'csv')
);

if ($isJsonOrFile && !Auth::check()) {
    if (!empty($_GET['creator_profile_id']) || !empty($_GET['offer_detail_id']) || !empty($_GET['campaign_work_id']) || !empty($_GET['campaign_manage_id'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Authentication required.']);
        exit;
    }
}

$user = Auth::requireAuth();
$role = strtolower((string)($user['role'] ?? 'creator'));
$brandId = (int)($user['id'] ?? 0);

// Strict RBAC: Only Brand (or Admin) allowed in Brand Dashboard
if ($role !== 'brand' && $role !== 'admin') {
    $wantsJson = !empty($_GET['creator_profile_id']) || !empty($_GET['offer_detail_id']) || !empty($_GET['campaign_work_id']) || !empty($_GET['campaign_manage_id'])
        || (($_POST['ajax'] ?? '') === '1') || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');
    if ($wantsJson) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Unauthorized: Brand Sponsor role required.']);
        exit;
    }
    header('Location: ' . BASE_URL . '/dashboard.php?error=unauthorized_role');
    exit;
}

$validTabs = [
    'overview', 'campaigns', 'create', 'creators',
    'applications', 'invitations', 'collaborations', 'deliverables',
    'escrow', 'disputes', 'analytics', 'notifications', 'profile'
];
$tab = strtolower(trim((string)($_GET['tab'] ?? 'overview')));
if (!in_array($tab, $validTabs, true)) {
    $tab = 'overview';
}

// =========================================================================
// JSON ENDPOINT: My Campaigns -> Manage Campaign Modal
// =========================================================================
if ($tab === 'campaigns' && !empty($_GET['campaign_manage_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_manage_id'];
    $payload = DemoDataService::getBrandCampaignManagePayload($cid, $brandId, BASE_URL);
    if (!$payload) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign not found or access denied.']);
        exit;
    }
    echo json_encode($payload);
    exit;
}

// =========================================================================
// JSON ENDPOINT: My Campaigns -> View Creator Work Modal
// =========================================================================
if ($tab === 'campaigns' && !empty($_GET['campaign_work_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['campaign_work_id'];
    $detail = DemoDataService::getBrandCampaignDetail($cid, $brandId);
    if (!$detail || empty($detail['campaign'])) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign not found or access denied.']);
        exit;
    }
    $camp = $detail['campaign'];
    $deliv = $detail['deliverable'];
    $vLogs = $detail['verification_logs'] ?? [];

    // Resolve creator: prefer the actual deliverable submitter, fallback to campaign selected_creator_id or first ACCEPTED offer
    $creatorObj = null;
    $delivCreatorId = !empty($deliv['creator_id']) ? (int)$deliv['creator_id'] : 0;
    if ($delivCreatorId > 0 && $delivCreatorId !== (int)($camp['selected_creator_id'] ?? 0) && Database::isConnected()) {
        $crRow = Database::fetch("SELECT id, name, handle, avatar_url, followers_count, engagement_rate FROM users WHERE id = ? LIMIT 1", [$delivCreatorId]);
        if ($crRow) {
            $fCnt = (int)($crRow['followers_count'] ?? 0);
            $creatorObj = [
                'id' => (int)$crRow['id'],
                'name' => (string)$crRow['name'],
                'handle' => (string)($crRow['handle'] ?? ''),
                'avatar' => crtAvatarUrl($crRow['avatar_url'] ?? '', $crRow['name'], (int)$crRow['id'], BASE_URL),
                'followers' => $fCnt >= 1000000 ? round($fCnt / 1000000, 1) . 'M' : ($fCnt >= 1000 ? round($fCnt / 1000, 1) . 'K' : ($fCnt > 0 ? (string)$fCnt : '—')),
                'engagement' => !empty($crRow['engagement_rate']) ? number_format((float)$crRow['engagement_rate'], 1) . '%' : '—',
            ];
        }
    }
    if (!$creatorObj && !empty($camp['selected_creator_id'])) {
        $fol = (int)($camp['creator_followers'] ?? 0);
        $creatorObj = [
            'id' => (int)$camp['selected_creator_id'],
            'name' => (string)($camp['creator_name'] ?? 'Creator'),
            'handle' => (string)($camp['creator_handle'] ?? ''),
            'avatar' => crtAvatarUrl($camp['creator_avatar'] ?? '', $camp['creator_name'] ?? 'Creator', (int)$camp['selected_creator_id'], BASE_URL),
            'followers' => $fol >= 1000000 ? round($fol / 1000000, 1) . 'M' : ($fol >= 1000 ? round($fol / 1000, 1) . 'K' : ($fol > 0 ? (string)$fol : '—')),
            'engagement' => !empty($camp['creator_engagement']) ? number_format((float)$camp['creator_engagement'], 1) . '%' : '—',
        ];
    }

    // Build 3-Stage Playwright Screenshots (Initial, 12-Hour, 24-Hour) + Link Verification & Retention Status
    $threeStages = [];
    $snapUrl = '';
    $linkStatus = strtoupper((string)($deliv['link_status'] ?? ($deliv['status'] ?? 'PENDING')));
    $linkBadge = ContentVerificationService::formatLinkStatusBadge($linkStatus);
    $retentionStatusLabel = 'Pending';
    $retentionBadgeClass = 'pending';

    if ($deliv) {
        $did = (int)$deliv['id'];
        $campSnaps = [];
        if (Database::isConnected()) {
            try {
                $csRows = Database::query(
                    "SELECT * FROM content_snapshots WHERE deliverable_id = ? ORDER BY check_number ASC, id DESC",
                    [$did]
                );
                foreach ($csRows as $csr) {
                    $rawF = (string)($csr['file_path'] ?: ($csr['file_name'] ?? ''));
                    $absF = ContentVerificationService::resolveValidSnapshotFile($rawF);
                    $bn = $absF ? basename($absF) : null;
                    $capSt = ($csr['capture_status'] ?? 'CAPTURE_UNAVAILABLE') === 'CAPTURED' && $bn ? 'CAPTURED' : ($csr['capture_status'] === 'FAILED' ? 'FAILED' : 'CAPTURE_UNAVAILABLE');
                    $campSnaps[] = [
                        'id' => (int)$csr['id'],
                        'record_id' => (int)($csr['verification_log_id'] ?: $csr['id']),
                        'check_number' => (int)($csr['check_number'] ?? 1),
                        'checkpoint_label' => (string)($csr['checkpoint_label'] ?? ''),
                        'capture_status' => $capSt,
                        'failure_reason' => (string)($csr['failure_reason'] ?? ''),
                        'filename' => $bn,
                        'has_valid_file' => (bool)$bn,
                        'captured_at' => $csr['captured_at'] ?? null,
                        'captured_at_formatted' => !empty($csr['captured_at']) ? date('M d, Y H:i', strtotime((string)$csr['captured_at'])) : 'Pending',
                        'image_url' => $bn ? (BASE_URL . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($bn)) : null,
                        'download_url' => $bn ? (BASE_URL . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($bn) . '&download=1') : null,
                        'http_code' => !empty($csr['http_status_code']) ? (int)$csr['http_status_code'] : null,
                    ];
                }
            } catch (Throwable $ignore) {}
        }

        $threeStageRes = ContentVerificationService::getThreeStageDeliverableDetails($did, $vLogs, $campSnaps);
        foreach (($threeStageRes['stages'] ?? []) as $stItem) {
            $imgUrl = $stItem['image_url'] ?? null;
            if ($imgUrl && str_contains($imgUrl, 'admin.php') && !empty($stItem['filename'])) {
                $imgUrl = BASE_URL . '/brand.php?tab=deliverables&snapshot_file=' . urlencode((string)$stItem['filename']);
            }
            $dlUrl = $imgUrl ? ($imgUrl . '&download=1') : null;
            if (!$snapUrl && $imgUrl) {
                $snapUrl = $imgUrl;
            }
            $threeStages[] = [
                'checkpoint_number' => (int)($stItem['check_number'] ?? 1),
                'stage_title' => (string)($stItem['title'] ?? 'Snapshot'),
                'capture_status' => (string)($stItem['capture_status'] ?? 'PENDING'),
                'captured_at' => (string)($stItem['captured_at_formatted'] ?? ($stItem['scheduled_at_formatted'] ?? 'Pending')),
                'link_status' => (string)($stItem['link_status'] ?? 'PENDING'),
                'failure_reason' => (string)($stItem['failure_reason'] ?? ''),
                'image_url' => $imgUrl,
                'download_url' => $dlUrl,
            ];
        }

        if (!$snapUrl) {
            foreach ($vLogs as $vlEv) {
                $evFiles = DemoDataService::extractEvidenceFiles($vlEv['raw_headers'] ?? null);
                if (!empty($evFiles)) {
                    $snapUrl = BASE_URL . '/brand.php?tab=deliverables&snapshot_file=' . urlencode($evFiles[count($evFiles) - 1]);
                    break;
                }
            }
        }

        $retInfo = DemoDataService::getBrandRetentionChecksData($brandId, ['campaign_id' => $cid], BASE_URL);
        if (!empty($retInfo['items'][0])) {
            $retentionStatusLabel = (string)($retInfo['items'][0]['availability_label'] ?? 'Pending');
            $retentionBadgeClass = (string)($retInfo['items'][0]['badge_class'] ?? 'pending');
        }
    }

    $ytId = null;
    if (!empty($deliv['content_url']) && preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{6,15})/', (string)$deliv['content_url'], $ym)) {
        if (strcasecmp($ym[1], 'dQw4w9WgXcQ') !== 0) {
            $ytId = $ym[1];
        }
    }

    $logsFormatted = array_map(static function ($vl) {
        return [
            'check_number' => (int)($vl['check_number'] ?? 1),
            'status' => strtoupper((string)($vl['status'] ?? 'PENDING')),
            'http_code' => !empty($vl['http_status_code']) ? ('HTTP ' . (int)$vl['http_status_code']) : 'Pending',
            'summary' => (string)($vl['response_summary'] ?? ''),
            'executed_at' => !empty($vl['executed_at']) ? date('M d, Y H:i', strtotime($vl['executed_at'])) : 'Scheduled',
        ];
    }, $vLogs);

    $revHist = [];
    if (!empty($deliv['revision_history'])) {
        $decoded = json_decode((string)$deliv['revision_history'], true);
        if (is_array($decoded)) $revHist = $decoded;
    }

    echo json_encode([
        'campaign_id' => $cid,
        'title' => (string)($camp['title'] ?? ''),
        'campaign_status' => strtoupper((string)($camp['status'] ?? '')),
        'platform' => ucfirst((string)($camp['platform'] ?? 'Social')),
        'category' => (string)($camp['category'] ?? 'General'),
        'deliverable_type' => (string)($camp['deliverable_type'] ?? 'Sponsored Content'),
        'budget_formatted' => formatINR((float)($camp['budget'] ?? 0)),
        'creator' => $creatorObj,
        'deliverable' => $deliv ? [
            'id' => (int)$deliv['id'],
            'content_url' => (string)($deliv['content_url'] ?? ''),
            'platform' => ucfirst((string)($deliv['platform'] ?? ($camp['platform'] ?? 'Social'))),
            'status' => strtoupper((string)($deliv['status'] ?? 'PENDING')),
            'link_status' => $linkStatus,
            'link_status_label' => $linkBadge['label'] ?? 'Verification Pending',
            'retention_status' => $retentionStatusLabel,
            'retention_badge' => $retentionBadgeClass,
            'brand_review_status' => strtoupper((string)($deliv['brand_review_status'] ?? 'PENDING')),
            'brand_review_notes' => (string)($deliv['brand_review_notes'] ?? ''),
            'submitted_at' => !empty($deliv['submitted_at']) ? date('M d, Y H:i', strtotime($deliv['submitted_at'])) : '—',
            'checks_done' => (int)($deliv['current_check_count'] ?? 0),
            'checks_required' => (int)($deliv['required_check_count'] ?? 3),
            'thumbnail_url' => $snapUrl,
            'three_stages' => $threeStages,
            'youtube_id' => $ytId,
            'revision_history' => $revHist,
        ] : null,
        'verification_logs' => $logsFormatted,
    ]);
    exit;
}

// =========================================================================
// JSON ENDPOINT: Discover Creators -> View Profile Modal
// =========================================================================
if (in_array($tab, ['creators', 'campaigns'], true) && !empty($_GET['creator_profile_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)$_GET['creator_profile_id'];
    $profile = DemoDataService::getCreatorPublicProfileForBrand($cid, $brandId);
    if (!$profile) {
        http_response_code(404);
        echo json_encode(['error' => 'Verified creator profile not found.']);
        exit;
    }
    $fol = (int)($profile['followers_count'] ?? 0);
    $profile['followers_formatted'] = $fol >= 1000000 ? round($fol / 1000000, 1) . 'M' : ($fol >= 1000 ? round($fol / 1000, 1) . 'K' : ($fol > 0 ? (string)$fol : '—'));
    $profile['avatar_resolved'] = crtAvatarUrl($profile['avatar_url'] ?? '', $profile['name'] ?? 'Creator', $cid, BASE_URL);
    echo json_encode($profile);
    exit;
}

// =========================================================================
// JSON ENDPOINT: Live Invitable Campaigns & Creator Collaboration History
// =========================================================================
if (in_array($tab, ['creators', 'campaigns', 'invitations'], true) && !empty($_GET['invitable_campaigns_json'])) {
    header('Content-Type: application/json; charset=utf-8');
    $targetCreatorId = (int)($_GET['creator_id'] ?? 0);
    $liveCampaigns = DemoDataService::getBrandInvitableCampaigns($brandId);
    $formattedCampaigns = array_map(static function ($ic) {
        $pLabel = trim((string)($ic['product_name'] ?? ''));
        $tLabel = trim((string)($ic['title'] ?? ''));
        $optTitle = ($pLabel !== '' && stripos($tLabel, $pLabel) === false) ? ($pLabel . ' — ' . $tLabel) : $tLabel;
        $stUpper = strtoupper(trim((string)($ic['status'] ?? 'APPROVED')));
        $stLabel = str_replace('_', ' ', $stUpper);
        $catLabel = trim((string)($ic['category'] ?? 'General'));
        $budFmt = formatINR((float)($ic['budget'] ?? 0));
        return [
            'id' => (int)$ic['id'],
            'title' => $optTitle,
            'budget' => (float)($ic['budget'] ?? 0),
            'budget_formatted' => $budFmt,
            'category' => $catLabel,
            'status' => $stUpper,
            'label' => "{$optTitle} ({$budFmt} • {$catLabel} • {$stLabel})",
        ];
    }, $liveCampaigns);
    $history = [];
    if ($targetCreatorId > 0 && Database::isConnected()) {
        $history = Database::query(
            "SELECT co.campaign_id, co.offer_type, co.status, c.title AS campaign_title, co.offered_amount
             FROM campaign_offers co
             INNER JOIN campaigns c ON co.campaign_id = c.id
             WHERE co.creator_id = ? AND c.brand_id = ?
             ORDER BY co.id DESC",
            [$targetCreatorId, $brandId]
        ) ?: [];
    }
    echo json_encode([
        'success' => true,
        'campaigns' => $formattedCampaigns,
        'history' => $history,
    ]);
    exit;
}

// =========================================================================
// JSON ENDPOINT: Applications -> View Application Details Modal
// =========================================================================
if ($tab === 'applications' && !empty($_GET['offer_detail_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $oid = (int)$_GET['offer_detail_id'];
    $detail = DemoDataService::getBrandApplicationDetail($oid, $brandId);
    if (!$detail) {
        http_response_code(404);
        echo json_encode(['error' => 'Application not found or access denied.']);
        exit;
    }
    $fol = (int)($detail['followers_count'] ?? 0);
    $detail['followers_formatted'] = $fol >= 1000000 ? round($fol / 1000000, 1) . 'M' : ($fol >= 1000 ? round($fol / 1000, 1) . 'K' : ($fol > 0 ? (string)$fol : '—'));
    $detail['budget_formatted'] = formatINR((float)($detail['budget'] ?? $detail['offered_amount'] ?? 0));
    $detail['creator_avatar_resolved'] = crtAvatarUrl($detail['creator_avatar'] ?? '', $detail['creator_name'] ?? 'Creator', (int)$detail['creator_id'], BASE_URL);
    echo json_encode($detail);
    exit;
}

// =========================================================================
// AUTHENTICATED SNAPSHOT IMAGE STREAMER (Brand-Scoped via verification_logs)
// =========================================================================
if ($tab === 'deliverables' && !empty($_GET['snapshot_file'])) {
    $fname = basename((string)$_GET['snapshot_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid snapshot filename.');
    }
    $ownsSnap = Database::fetch(
        "SELECT cs.id FROM content_snapshots cs
         INNER JOIN campaigns c ON cs.campaign_id = c.id
         WHERE (cs.file_name = ? OR cs.file_path = ? OR cs.file_path LIKE ?) AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
        [$fname, $fname, '%/' . $fname, $brandId, $role]
    );
    if (!$ownsSnap) {
        $ownsSnap = Database::fetch(
            "SELECT vl.id FROM verification_logs vl
             INNER JOIN campaigns c ON vl.campaign_id = c.id
             WHERE vl.raw_headers LIKE ? AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
            ['%Evidence-File: ' . $fname . '%', $brandId, $role]
        );
    }
    if (!$ownsSnap) {
        http_response_code(403);
        exit('Unauthorized snapshot access.');
    }
    $baseDir = realpath(__DIR__ . '/uploads/evidence');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Snapshot image not found.');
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
// AUTHENTICATED DELIVERABLE UPLOADED MEDIA STREAMER (Image / Video)
// =========================================================================
if ($tab === 'deliverables' && !empty($_GET['media_file'])) {
    $fname = basename((string)$_GET['media_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid media filename.');
    }
    $ownsMedia = Database::fetch(
        "SELECT d.id, d.uploaded_media_mime FROM deliverables d
         INNER JOIN campaigns c ON d.campaign_id = c.id
         WHERE d.uploaded_media_file = ? AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
        [$fname, $brandId, $role]
    );
    if (!$ownsMedia) {
        http_response_code(403);
        exit('Unauthorized media access.');
    }
    $baseDir = realpath(__DIR__ . '/uploads/evidence');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Uploaded media not found.');
    }
    $mime = DemoDataService::detectAllowedMediaMime($targetPath);
    if ($mime === '' && !empty($ownsMedia['uploaded_media_mime'])) {
        $candMime = strtolower((string)$ownsMedia['uploaded_media_mime']);
        if (in_array($candMime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)) {
            $mime = $candMime;
        }
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)) {
        http_response_code(403);
        exit('Forbidden media file type.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($targetPath));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="' . $fname . '"');
    }
    readfile($targetPath);
    exit;
}

// =========================================================================
// AUTHENTICATED DISPUTE EVIDENCE IMAGE STREAMER (Brand-Scoped)
// =========================================================================
if ($tab === 'disputes' && !empty($_GET['evidence_file'])) {
    $fname = basename((string)$_GET['evidence_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid filename.');
    }
    $ownsEvidence = Database::fetch(
        "SELECT d.id FROM disputes d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE d.evidence_file = ? AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
        [$fname, $brandId, $role]
    );
    if (!$ownsEvidence) {
        http_response_code(403);
        exit('Unauthorized evidence access.');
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
    readfile($targetPath);
    exit;
}

// =========================================================================
// AUTHENTICATED DELIVERABLE UPLOADED MEDIA STREAMER (Image / Video)
// =========================================================================
if ($tab === 'deliverables' && !empty($_GET['media_file'])) {
    $fname = basename((string)$_GET['media_file']);
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $fname)) {
        http_response_code(400);
        exit('Invalid media filename.');
    }
    $ownsMedia = Database::fetch(
        "SELECT d.id, d.uploaded_media_mime FROM deliverables d
         INNER JOIN campaigns c ON d.campaign_id = c.id
         WHERE d.uploaded_media_file = ? AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
        [$fname, $brandId, $role]
    );
    if (!$ownsMedia) {
        http_response_code(403);
        exit('Unauthorized media access.');
    }
    $baseDir = realpath(__DIR__ . '/uploads/evidence');
    $targetPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $fname) : false;
    if (!$baseDir || !$targetPath || strpos($targetPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetPath)) {
        http_response_code(404);
        exit('Uploaded media not found.');
    }
    $mime = DemoDataService::detectAllowedMediaMime($targetPath);
    if ($mime === '' && !empty($ownsMedia['uploaded_media_mime'])) {
        $candMime = strtolower((string)$ownsMedia['uploaded_media_mime']);
        if (in_array($candMime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)) {
            $mime = $candMime;
        }
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)) {
        http_response_code(403);
        exit('Forbidden media file type.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($targetPath));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="' . $fname . '"');
    }
    readfile($targetPath);
    exit;
}

// =========================================================================
// CSV EXPORT: Analytics & Reports
// =========================================================================
if ($tab === 'analytics' && !empty($_GET['export']) && $_GET['export'] === 'csv') {
    $anExport = DemoDataService::getBrandAnalyticsData($brandId);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="CreatorTrust-Brand-Report-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Campaign ID', 'Title', 'Product', 'Category', 'Platform', 'Budget (INR)', 'Applications', 'Deliverable Status', 'Checks Verified', 'Campaign Status', 'Deadline']);
    foreach ($anExport['campaigns'] as $row) {
        fputcsv($out, [
            (int)$row['id'],
            $row['title'] ?? '',
            $row['product_name'] ?? '',
            $row['category'] ?? 'General',
            $row['platform'] ?? '',
            number_format((float)($row['budget'] ?? 0), 2, '.', ''),
            (int)($row['application_count'] ?? 0),
            $row['deliverable_status'] ?? 'NOT_SUBMITTED',
            (int)($row['verified_checks'] ?? 0) . '/' . (int)($row['total_checks'] ?? 3),
            $row['status'] ?? '',
            $row['deadline'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// =========================================================================
// POST ACTION HANDLERS (CSRF Validated + Ownership Enforced)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectTab = $tab;
    $isAjax = (($_POST['ajax'] ?? '') === '1') || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Security token expired. Please reload and try again.']);
            exit;
        }
        $_SESSION['brd_flash'] = ['type' => 'error', 'text' => 'Security token expired. Please reload and try again.'];
        header('Location: ' . BASE_URL . '/brand.php?tab=' . urlencode($redirectTab));
        exit;
    }

    $bAction = trim((string)($_POST['brand_action'] ?? ''));

    if ($bAction === 'create_campaign') {
        $title = trim((string)($_POST['title'] ?? ''));
        $budget = (float)($_POST['budget'] ?? 0);
        $deadline = trim((string)($_POST['deadline'] ?? ''));
        $bannerUrl = '';
        if (!empty($_FILES['banner']['name']) && (int)($_FILES['banner']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = DemoDataService::saveSafeImageUpload($_FILES['banner'], 'assets/uploads/campaigns', 'camp_b' . $brandId);
            if (empty($up['success'])) {
                $_SESSION['brd_flash'] = ['type' => 'error', 'text' => $up['error'] ?? 'Banner upload failed.'];
                header('Location: ' . BASE_URL . '/brand.php?tab=create');
                exit;
            }
            $bannerUrl = $up['relative_path'];
        }
        if ($title === '' || $budget < 500 || $deadline === '') {
            $_SESSION['brd_flash'] = ['type' => 'error', 'text' => 'Please enter a campaign title, budget of at least ₹500, and submission deadline.'];
            $redirectTab = 'create';
        } else {
            $retDays = in_array((int)($_POST['retention_days'] ?? 30), [7, 15, 30, 60, 90], true) ? (int)$_POST['retention_days'] : 30;
            $rawMilestones = [
                1 => [
                    'title' => trim((string)($_POST['milestone_title_1'] ?? 'Application Approval')),
                    'condition_code' => 'APPLICATION_APPROVED',
                    'condition_label' => trim((string)($_POST['milestone_cond_1'] ?? 'Released after creator application/invitation acceptance')),
                    'percentage' => (float)($_POST['milestone_pct_1'] ?? 10),
                ],
                2 => [
                    'title' => trim((string)($_POST['milestone_title_2'] ?? 'Content Submission & Brand Approval')),
                    'condition_code' => 'CONTENT_APPROVED',
                    'condition_label' => trim((string)($_POST['milestone_cond_2'] ?? 'Released after content submission & brand approval')),
                    'percentage' => (float)($_POST['milestone_pct_2'] ?? 40),
                ],
                3 => [
                    'title' => trim((string)($_POST['milestone_title_3'] ?? 'Post Retention & Verification Completed')),
                    'condition_code' => 'RETENTION_COMPLETED',
                    'condition_label' => trim((string)($_POST['milestone_cond_3'] ?? 'Released after required post retention period & verification pass')),
                    'percentage' => (float)($_POST['milestone_pct_3'] ?? 50),
                ],
            ];
            $startDate = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
            $endDate = trim((string)($_POST['end_date'] ?? ''));
            $msValid = DemoDataService::validateAndBuildMilestones($rawMilestones, $budget, [
                'start_date' => $startDate,
                'deadline' => $deadline,
                'end_date' => $endDate,
                'retention_days' => $retDays,
            ]);
            if (empty($msValid['success'])) {
                $_SESSION['brd_flash'] = ['type' => 'error', 'text' => $msValid['error'] ?? 'Milestone percentages must sum to 100%.'];
                $redirectTab = 'create';
            } else {
                $created = DemoDataService::createCampaign([
                    'title' => $title,
                    'product_name' => trim((string)($_POST['product_name'] ?? '')),
                    'description' => trim((string)($_POST['description'] ?? '')),
                    'requirements' => trim((string)($_POST['guidelines'] ?? '')),
                    'guidelines' => trim((string)($_POST['guidelines'] ?? '')),
                    'banner_url' => $bannerUrl,
                    'category' => trim((string)($_POST['category'] ?? 'General')),
                    'platform' => $_POST['platform'] ?? 'youtube',
                    'budget' => $budget,
                    'preferred_payment_method' => $_POST['preferred_payment_method'] ?? 'SIMULATED_ESCROW',
                    'creators_required' => max(1, (int)($_POST['creators_required'] ?? 1)),
                    'follower_range' => trim((string)($_POST['min_followers'] ?? 'Any')),
                    'min_followers' => trim((string)($_POST['min_followers'] ?? '')),
                    'engagement_requirement' => trim((string)($_POST['engagement_requirement'] ?? '')),
                    'target_audience' => trim((string)($_POST['target_audience'] ?? '')),
                    'deliverable_type' => trim((string)($_POST['deliverable_type'] ?? 'Sponsored Deliverable')),
                    'retention_hours' => max(1, (int)($_POST['retention_hours'] ?? 24)),
                    'retention_days' => $retDays,
                    'start_date' => $startDate,
                    'end_date' => $endDate !== '' ? $endDate : date('Y-m-d', strtotime($deadline . " +{$retDays} days")),
                    'deadline' => $deadline,
                    'creator_id' => !empty($_POST['creator_id']) ? (int)$_POST['creator_id'] : null,
                    'milestones' => $msValid['milestones'],
                ], $brandId);
                if (empty($created['id'])) {
                    $_SESSION['brd_flash'] = ['type' => 'error', 'text' => $created['error'] ?? 'Unable to create campaign.'];
                    $redirectTab = 'create';
                } else {
                    $_SESSION['brd_flash'] = ['type' => 'success', 'text' => "Campaign '{$created['title']}' created and published immediately with custom payment milestones!"];
                    $redirectTab = 'campaigns';
                }
            }
        }
    } elseif ($bAction === 'update_campaign') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        $res = DemoDataService::updateBrandCampaign($cid, $brandId, $_POST, $_FILES['banner'] ?? null);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Campaign updated successfully.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to update campaign.'];
        $redirectTab = 'campaigns';
    } elseif ($bAction === 'toggle_campaign_lock') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        $lockState = ((string)($_POST['lock_state'] ?? '1')) === '1';
        $res = DemoDataService::toggleBrandCampaignLock($cid, $brandId, $lockState, (int)$user['id'], $role === 'admin');
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => $lockState ? 'Campaign locked. Editing and application/offer changes are disabled until unlocked.' : 'Campaign unlocked. Editing and application management are restored.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to update campaign lock state.'];
        $redirectTab = 'campaigns';
    } elseif ($bAction === 'send_invitation') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        $crid = (int)($_POST['creator_id'] ?? 0);
        $msg = trim((string)($_POST['message'] ?? ''));
        $res = DemoDataService::inviteCreatorToCampaign($cid, $crid, $brandId, $msg);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            if (!empty($res['success'])) {
                $invitedCamp = DemoDataService::getCampaignById($cid);
                echo json_encode([
                    'success' => true,
                    'offer_id' => (int)($res['offer_id'] ?? 0),
                    'campaign_id' => $cid,
                    'campaign_title' => (string)($invitedCamp['title'] ?? ("Campaign #{$cid}")),
                    'creator_id' => $crid,
                    'offer_type' => 'INVITATION',
                    'status' => 'PENDING',
                    'message' => 'Campaign invitation sent to creator successfully!',
                ]);
            } else {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'error' => $res['error'] ?? 'Unable to send invitation.',
                ]);
            }
            exit;
        }
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Campaign invitation sent to creator successfully!']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to send invitation.'];
        $redirectTab = ($_POST['redirect_tab'] ?? '') ?: 'creators';
    } elseif ($bAction === 'cancel_invitation') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        $res = DemoDataService::cancelBrandInvitation($oid, $brandId);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Pending invitation cancelled.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to cancel invitation.'];
        $redirectTab = 'invitations';
    } elseif ($bAction === 'accept_application') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        $res = DemoDataService::acceptApplication($oid, $brandId);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Creator application accepted! Collaboration moved to Awaiting Payment — fund escrow to activate deliverables.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to accept application.'];
        $redirectTab = ($_POST['redirect_tab'] ?? '') ?: 'applications';
    } elseif ($bAction === 'reject_application') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        $res = DemoDataService::rejectApplication($oid, $brandId);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Creator application marked as Rejected.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to reject application.'];
        $redirectTab = ($_POST['redirect_tab'] ?? '') ?: 'applications';
    } elseif ($bAction === 'review_deliverable') {
        $did = (int)($_POST['deliverable_id'] ?? 0);
        $dec = trim((string)($_POST['decision'] ?? ''));
        $notes = trim((string)($_POST['review_notes'] ?? ''));
        $rejectionReason = trim((string)($_POST['rejection_reason'] ?? ''));
        $res = DemoDataService::reviewBrandDeliverable($did, $brandId, $dec, $notes, $rejectionReason);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => match (strtoupper($dec)) {
                'APPROVED' => 'Content approved! Stage 2 (40%) milestone is now eligible for release.',
                'REJECTED' => 'Content rejected with reason recorded. The creator has been notified to submit a revised URL.',
                default => 'Correction request sent to creator.',
            }]
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to record deliverable review.'];
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'flag_deliverable_admin') {
        $did = (int)($_POST['deliverable_id'] ?? 0);
        $flagReason = trim((string)($_POST['flag_reason'] ?? ''));
        $res = DemoDataService::flagDeliverableForAdminReview($did, $brandId, $flagReason);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Deliverable flagged for Admin Review. Final escrow release is paused pending manual verification.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to flag deliverable for Admin review.'];
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'run_retention_check') {
        $did = (int)($_POST['deliverable_id'] ?? 0);
        $res = DemoDataService::runBrandRetentionCheck($did, $brandId, (int)$user['id']);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => "Retention Check #" . (int)($res['check_number'] ?? 1) . " recorded: " . ($res['availability'] ?? 'Checked') . " (" . ($res['summary'] ?? '') . ")"]
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to run retention check.'];
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'run_auto_verify_capture') {
        $did = (int)($_POST['deliverable_id'] ?? 0);
        $delivOwn = Database::fetch(
            "SELECT d.id FROM deliverables d INNER JOIN campaigns c ON d.campaign_id = c.id WHERE d.id = ? AND (c.brand_id = ? OR ? = 'admin') LIMIT 1",
            [$did, $brandId, $role]
        );
        if (!$delivOwn) {
            $_SESSION['brd_flash'] = ['type' => 'error', 'text' => 'Unauthorized or missing deliverable record.'];
        } else {
            @set_time_limit(45);
            $res = ContentVerificationService::runRetentionRecheck($did, (int)$user['id'], 'MANUAL_RECHECK', true);
            $capLabel = $res['capture_status'] ?? 'PENDING';
            $_SESSION['brd_flash'] = !empty($res['success'])
                ? ['type' => 'success', 'text' => "Link & Snapshot Recheck Completed — Link: " . ($res['link_status'] ?? '') . " | Snapshot: {$capLabel} (" . ($res['summary'] ?? '') . ")"]
                : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to complete verification check.'];
        }
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'run_ssrf_probe') {
        $probeUrl = trim((string)($_POST['test_url'] ?? ''));
        $probeRes = ContentVerificationService::probeUrlAccessibility($probeUrl);
        $_SESSION['brd_ssrf_probe_result'] = [
            'url' => $probeUrl,
            'platform' => (string)($probeRes['platform'] ?? 'unknown'),
            'link_status' => (string)($probeRes['link_status'] ?? 'FAILED'),
            'http_status_code' => (int)($probeRes['http_status_code'] ?? 0),
            'ip_resolved' => (string)($probeRes['ip_resolved'] ?? 'N/A'),
            'latency_ms' => (int)($probeRes['latency_ms'] ?? 0),
            'summary' => (string)($probeRes['summary'] ?? ''),
            'error_details' => (string)($probeRes['error_details'] ?? ''),
            'final_url' => (string)($probeRes['final_url'] ?? $probeUrl),
        ];
        $_SESSION['brd_flash'] = [
            'type' => in_array((string)($probeRes['link_status'] ?? ''), ['VERIFIED', 'INACCESSIBLE'], true) ? 'success' : 'error',
            'text' => 'Verification probe executed: ' . ((string)($probeRes['summary'] ?? 'Completed.')),
        ];
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'upload_deliverable_screenshot') {
        $did = (int)($_POST['deliverable_id'] ?? 0);
        $res = DemoDataService::saveDeliverableScreenshotEvidence($did, $_FILES['screenshot'] ?? [], (int)$user['id'], $role);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => "Verification evidence screenshot uploaded ({$res['filename']})."]
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to upload verification screenshot.'];
        $redirectTab = 'deliverables';
    } elseif ($bAction === 'initiate_escrow_payment') {
        $targetCid = (int)($_POST['campaign_id'] ?? 0);
        $res = PaymentGatewayService::initiatePaymentOrder($targetCid, $brandId);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            if (empty($res['success'])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => $res['error'] ?? 'Unable to initiate escrow payment.']);
                exit;
            }
            $escData = DemoDataService::getBrandEscrowData($brandId, 'all');
            ob_start();
            if (empty($escData['transactions'])) {
                echo '<tr><td colspan="4" style="text-align:center;color:var(--brd-muted);padding:20px;">No transactions match filter.</td></tr>';
            } else {
                foreach ($escData['transactions'] as $tx) {
                    ?>
                    <tr data-brd-searchable="<?= htmlspecialchars(($tx['reference_code'] ?? '') . ' ' . ($tx['campaign_title'] ?? '')) ?>">
                        <td>
                            <div style="font-family:monospace;font-weight:700;font-size:0.78rem;color:var(--brd-navy);"><?= htmlspecialchars($tx['reference_code']) ?></div>
                            <div style="font-size:0.72rem;color:var(--brd-muted);"><?= htmlspecialchars($tx['transaction_type']) ?> &bull; <?= date('M d, H:i', strtotime($tx['created_at'])) ?></div>
                        </td>
                        <td style="font-size:0.8rem;"><?= htmlspecialchars($tx['campaign_title'] ?? 'Campaign') ?></td>
                        <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)$tx['amount']) ?></td>
                        <td><span class="brd-badge <?= strtolower((string)$tx['status']) ?>"><?= htmlspecialchars($tx['status']) ?></span></td>
                    </tr>
                    <?php
                }
            }
            $txHtml = ob_get_clean();
            echo json_encode([
                'success' => true,
                'order' => $res,
                'transactions_html' => $txHtml,
            ]);
            exit;
        }
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Escrow payment initiated (Ref: ' . ($res['tx_reference'] ?? '') . ').']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to initiate escrow payment.'];
        $redirectTab = 'escrow';
    } elseif (in_array($bAction, ['lock_escrow_funds', 'verify_escrow_payment', 'release_milestone', 'fund_escrow', 'release_escrow', 'refund_escrow'], true)) {
        $actionOk = false;
        $actionMsg = '';
        $paymentFailed = false;
        $targetCid = (int)($_POST['campaign_id'] ?? 0);

        if ($bAction === 'lock_escrow_funds' || $bAction === 'fund_escrow') {
            $res = DemoDataService::lockCampaignEscrowFunds($targetCid, $brandId);
            $actionOk = !empty($res['success']);
            $actionMsg = $actionOk
                ? ($res['message'] ?? 'Simulated escrow funded and held in ledger for this campaign.')
                : ($res['error'] ?? 'Unable to reserve simulated escrow funds.');
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code($actionOk ? 200 : 422);
                echo json_encode([
                    'success' => $actionOk,
                    'message' => $actionOk ? $actionMsg : null,
                    'error' => $actionOk ? null : $actionMsg,
                    'campaign_id' => $targetCid,
                    'reference_code' => $res['reference_code'] ?? '',
                    'new_balance' => $res['new_balance'] ?? null,
                    'new_balance_formatted' => $res['new_balance_formatted'] ?? null,
                    'campaign_status' => $res['campaign_status'] ?? 'FUNDS_HELD',
                ]);
                exit;
            }
        } elseif ($bAction === 'verify_escrow_payment') {
            $res = PaymentGatewayService::verifyAndCompletePayment($targetCid, $brandId, $_POST);
            $actionOk = !empty($res['success']);
            $paymentFailed = !empty($res['payment_failed']) || (($res['payment_status'] ?? '') === 'FAILED');
            $actionMsg = $actionOk
                ? ($res['message'] ?? 'Payment verified successfully. Escrow funds are now held.')
                : ($res['error'] ?? 'Unable to verify escrow payment.');
        } elseif ($bAction === 'release_milestone') {
            $mid = (int)($_POST['milestone_id'] ?? 0);
            if ($targetCid <= 0 && $mid > 0 && Database::isConnected()) {
                $mLookup = Database::fetch("SELECT campaign_id FROM campaign_milestones WHERE id = ? LIMIT 1", [$mid]);
                $targetCid = (int)($mLookup['campaign_id'] ?? 0);
            }
            $res = DemoDataService::releaseMilestoneEscrow($mid, (int)$user['id']);
            $actionOk = !empty($res['success']);
            $actionMsg = $actionOk
                ? (!empty($res['settled']) ? 'Final Payment Released Successfully' : ("Milestone payout of " . formatINR((float)($res['amount'] ?? 0)) . " released to creator wallet (Ref: " . ($res['reference_code'] ?? '') . ")."))
                : ($res['error'] ?? 'Unable to release milestone payout.');
        } elseif ($bAction === 'fund_escrow') {
            $res = DemoDataService::fundBrandEscrow($targetCid, $brandId);
            $actionOk = !empty($res['success']);
            $actionMsg = $actionOk
                ? 'Simulated escrow funded and held in ledger for this campaign.'
                : ($res['error'] ?? 'Unable to fund simulated escrow.');
        } elseif ($bAction === 'release_escrow') {
            $res = DemoDataService::releaseBrandEscrow($targetCid, $brandId);
            $actionOk = !empty($res['success']);
            $actionMsg = $actionOk
                ? ($res['message'] ?? 'Final Payment Released Successfully')
                : ($res['error'] ?? 'Unable to release simulated escrow payout.');
        } elseif ($bAction === 'refund_escrow') {
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($reason === '' && ($isAjax || array_key_exists('reason', $_POST))) {
                $actionOk = false;
                $actionMsg = 'Please enter a clear reason for initiating this simulated refund.';
            } else {
                $finalReason = $reason !== '' ? $reason : 'Brand requested eligible simulated escrow refund.';
                $res = DemoDataService::refundBrandEscrow($targetCid, $brandId, $finalReason);
                $actionOk = !empty($res['success']);
                $actionMsg = $actionOk
                    ? ($res['message'] ?? 'Refund request submitted for administrator approval.')
                    : ($res['error'] ?? 'Unable to submit simulated refund request.');
            }
        }

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            $freshWalletRow = Database::isConnected()
                ? Database::fetch("SELECT simulated_balance FROM users WHERE id = ? LIMIT 1", [$brandId])
                : null;
            $walletBal = (float)($freshWalletRow['simulated_balance'] ?? ($user['simulated_balance'] ?? 0));
            $escData = DemoDataService::getBrandEscrowData($brandId, 'all');

            $cardHtml = '';
            foreach ($escData['campaign_escrows'] as $ceItem) {
                if ((int)$ceItem['id'] === $targetCid) {
                    $cardHtml = brdRenderEscrowCampaignCard($ceItem, BASE_URL, Auth::csrfToken());
                    break;
                }
            }

            ob_start();
            if (empty($escData['transactions'])) {
                echo '<tr><td colspan="4" style="text-align:center;color:var(--brd-muted);padding:20px;">No transactions match filter.</td></tr>';
            } else {
                foreach ($escData['transactions'] as $tx) {
                    ?>
                    <tr data-brd-searchable="<?= htmlspecialchars(($tx['reference_code'] ?? '') . ' ' . ($tx['campaign_title'] ?? '')) ?>">
                        <td>
                            <div style="font-family:monospace;font-weight:700;font-size:0.78rem;color:var(--brd-navy);"><?= htmlspecialchars($tx['reference_code']) ?></div>
                            <div style="font-size:0.72rem;color:var(--brd-muted);"><?= htmlspecialchars($tx['transaction_type']) ?> &bull; <?= date('M d, H:i', strtotime($tx['created_at'])) ?></div>
                        </td>
                        <td style="font-size:0.8rem;"><?= htmlspecialchars($tx['campaign_title'] ?? 'Campaign') ?></td>
                        <td style="font-family:monospace;font-weight:700;"><?= formatINR((float)$tx['amount']) ?></td>
                        <td><span class="brd-badge <?= strtolower((string)$tx['status']) ?>"><?= htmlspecialchars($tx['status']) ?></span></td>
                    </tr>
                    <?php
                }
            }
            $txHtml = ob_get_clean();

            ob_start();
            if (empty($escData['creator_payments'])) {
                echo '<tr><td colspan="4" style="text-align:center;color:var(--brd-muted);padding:20px;">No creator payments yet.</td></tr>';
            } else {
                foreach ($escData['creator_payments'] as $cp) {
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($cp['creator_name']) ?></strong><div style="font-size:0.74rem;color:var(--brd-muted);"><?= htmlspecialchars($cp['creator_handle'] ?? '') ?></div></td>
                        <td><?= (int)$cp['total_campaigns'] ?></td>
                        <td style="font-family:monospace;"><?= formatINR((float)$cp['total_held']) ?></td>
                        <td style="font-family:monospace;font-weight:800;color:var(--brd-green);"><?= formatINR((float)$cp['total_paid']) ?></td>
                    </tr>
                    <?php
                }
            }
            $creatorHtml = ob_get_clean();

            if (!$actionOk) {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'error' => $actionMsg,
                    'payment_failed' => $paymentFailed,
                    'campaign_id' => $targetCid,
                    'card_html' => $cardHtml,
                    'transactions_html' => $txHtml,
                    'creator_payments_html' => $creatorHtml,
                    'unread_count' => DemoDataService::getUnreadNotificationCount($brandId),
                ]);
                exit;
            }

            echo json_encode([
                'success' => true,
                'message' => $actionMsg,
                'campaign_id' => $targetCid,
                'card_html' => $cardHtml,
                'transactions_html' => $txHtml,
                'creator_payments_html' => $creatorHtml,
                'unread_count' => DemoDataService::getUnreadNotificationCount($brandId),
                'kpis' => [
                    'wallet' => $walletBal,
                    'wallet_formatted' => formatINR($walletBal),
                    'held' => (float)$escData['total_held'],
                    'held_formatted' => formatINR((float)$escData['total_held']),
                    'released' => (float)$escData['total_released'],
                    'released_formatted' => formatINR((float)$escData['total_released']),
                    'refunded' => (float)$escData['total_refunded'],
                    'refunded_formatted' => formatINR((float)$escData['total_refunded']),
                ],
            ]);
            exit;
        }

        $_SESSION['brd_flash'] = ['type' => $actionOk ? 'success' : 'error', 'text' => $actionMsg];
        $redirectTab = 'escrow';
    } elseif ($bAction === 'raise_dispute') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));
        $details = trim((string)($_POST['details'] ?? ''));
        $res = DemoDataService::raiseBrandDispute($cid, $brandId, $reason, $details, $_FILES['evidence'] ?? null);
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Dispute opened and routed to Admin mediation with your evidence.']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to submit dispute.'];
        $redirectTab = 'disputes';
    } elseif ($bAction === 'mark_notification_read') {
        $nid = (int)($_POST['notif_id'] ?? 0);
        if ($nid > 0 && Database::isConnected()) {
            Database::execute("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?", [$nid, $brandId]);
        }
        $freshUnread = DemoDataService::getUnreadNotificationCount($brandId);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => $freshUnread, 'message' => 'Notification marked as read.']);
            exit;
        }
        $_SESSION['brd_flash'] = ['type' => 'success', 'text' => 'Notification marked as read.'];
        $redirectTab = 'notifications';
    } elseif ($bAction === 'mark_all_notifications_read') {
        DemoDataService::markAllNotificationsRead($brandId);
        $freshUnread = DemoDataService::getUnreadNotificationCount($brandId);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'unread_count' => $freshUnread, 'message' => 'All notifications marked as read.']);
            exit;
        }
        $_SESSION['brd_flash'] = ['type' => 'success', 'text' => 'All notifications marked as read.'];
        $redirectTab = 'notifications';
    } elseif ($bAction === 'dismiss_notification') {
        $nid = (int)($_POST['notif_id'] ?? 0);
        if ($nid > 0) {
            DemoDataService::dismissNotification($nid, $brandId);
        }
        $freshUnread = DemoDataService::getUnreadNotificationCount($brandId);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'notif_id' => $nid, 'unread_count' => $freshUnread, 'message' => 'Notification dismissed.']);
            exit;
        }
        $_SESSION['brd_flash'] = ['type' => 'success', 'text' => 'Notification dismissed.'];
        $redirectTab = 'notifications';
    } elseif ($bAction === 'update_profile') {
        $res = DemoDataService::updateBrandProfile($brandId, $_POST, $_FILES['brand_logo'] ?? null);
        $user = Auth::requireAuth();
        $_SESSION['brd_flash'] = !empty($res['success'])
            ? ['type' => 'success', 'text' => 'Brand profile and company settings updated!']
            : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to save profile.'];
        $redirectTab = 'profile';
    } elseif ($bAction === 'change_password') {
        $cur = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $conf = (string)($_POST['confirm_password'] ?? '');
        if ($new !== $conf) {
            $_SESSION['brd_flash'] = ['type' => 'error', 'text' => 'New password and confirmation do not match.'];
        } else {
            $res = DemoDataService::updateUserPassword($brandId, $cur, $new);
            $_SESSION['brd_flash'] = !empty($res['success'])
                ? ['type' => 'success', 'text' => 'Password changed successfully!']
                : ['type' => 'error', 'text' => $res['error'] ?? 'Unable to update password.'];
        }
        $redirectTab = 'profile';
    }

    $requestedTab = strtolower(trim((string)($_POST['redirect_tab'] ?? '')));
    if ($requestedTab !== '' && in_array($requestedTab, $validTabs, true) && !($bAction === 'create_campaign' && $redirectTab === 'create')) {
        $redirectTab = $requestedTab;
    }
    $redirectUrl = BASE_URL . '/brand.php?tab=' . urlencode($redirectTab);
    $manageId = (int)($_POST['manage_id'] ?? 0);
    if ($manageId > 0 && $redirectTab === 'campaigns') {
        $redirectUrl .= '&manage_id=' . $manageId;
    }
    $retNtype = trim((string)($_POST['redirect_ntype'] ?? ''));
    if ($retNtype !== '' && $redirectTab === 'notifications') {
        $redirectUrl .= '&ntype=' . urlencode($retNtype);
    }
    header('Location: ' . $redirectUrl);
    exit;
}

$tabTitles = [
    'overview' => 'Brand Overview',
    'campaigns' => 'My Campaigns',
    'create' => 'Create Campaign',
    'creators' => 'Discover Creators',
    'applications' => 'Creator Applications',
    'invitations' => 'Campaign Invitations',
    'collaborations' => 'Active Collaborations',
    'deliverables' => 'Deliverables & Verification',
    'escrow' => 'Escrow & Payments',
    'disputes' => 'Disputes & Mediation',
    'analytics' => 'Analytics & Reports',
    'notifications' => 'Notifications',
    'profile' => 'Brand Profile & Settings',
];
$pageTitle = ($tabTitles[$tab] ?? 'Brand Portal') . ' — CreatorTrust';
$activePage = match ($tab) {
    'campaigns' => 'campaigns',
    'create' => 'campaigns_create',
    'creators' => 'creators',
    'applications', 'invitations' => 'offers',
    'escrow' => 'escrow',
    'notifications' => 'notifications',
    'profile' => 'profile',
    default => 'overview',
};

$flash = $_SESSION['brd_flash'] ?? null;
unset($_SESSION['brd_flash']);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="content-area">
        <?php if ($flash && !empty($flash['text'])): ?>
        <div class="brd-alert <?= $flash['type'] === 'success' ? 'success' : 'error' ?>">
            <span><?= htmlspecialchars($flash['text']) ?></span>
        </div>
        <?php endif; ?>

        <?php
        if ($tab === 'overview') {
            require __DIR__ . '/includes/brand_overview.php';
        } elseif (in_array($tab, ['campaigns', 'create', 'creators', 'applications', 'invitations', 'collaborations'], true)) {
            require __DIR__ . '/includes/brand_modules_part1.php';
        } else {
            require __DIR__ . '/includes/brand_modules_part2.php';
        }
        ?>

        <?php if (in_array($tab, ['creators', 'campaigns'], true)):
            if (!isset($invitableCampaigns)) {
                $invitableCampaigns = DemoDataService::getBrandInvitableCampaigns($brandId);
            }
        ?>
        <!-- Creator Profile Modal (Shared across Discover Creators & My Campaigns View Details) -->
        <div class="brd-modal-backdrop" id="brdCreatorProfileModal" role="dialog" aria-modal="true" aria-labelledby="brdProfileModalHeading">
            <div class="brd-modal" style="max-width:720px;">
                <div class="brd-modal-header">
                    <h3 class="brd-modal-title" id="brdProfileModalHeading">Verified Creator Profile</h3>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdCreatorProfileModal">&times;</button>
                </div>
                <div class="brd-modal-body" id="brdCreatorProfileBody"></div>
            </div>
        </div>

        <!-- Invite Creator to Campaign Modal -->
        <div class="brd-modal-backdrop" id="brdInviteModal" role="dialog" aria-modal="true" aria-labelledby="brdInviteModalHeading">
            <div class="brd-modal" style="max-width:560px;">
                <div class="brd-modal-header">
                    <h3 class="brd-modal-title" id="brdInviteModalHeading">Invite Creator to Campaign</h3>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdInviteModal">&times;</button>
                </div>
                <div class="brd-modal-body">
                    <div style="background:#F4F8FF;border:1px solid var(--brd-border);border-radius:10px;padding:10px 12px;font-size:0.85rem;margin-bottom:12px;">
                        Inviting Creator: <strong id="brdInviteCreatorLabel" style="color:var(--brd-navy);"></strong>
                    </div>
                    <div id="brdInviteExistingBox" style="margin-bottom:12px;" hidden></div>

                    <div id="brdInviteEmptyState" <?= empty($invitableCampaigns) ? '' : 'hidden' ?>>
                        <p style="font-size:0.86rem;color:var(--brd-muted);margin:0 0 14px;">You do not have an unassigned approved campaign available for invitations right now.</p>
                        <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;">
                            <button type="button" class="brd-btn-outline" data-brd-close-modal="brdInviteModal">&larr; Back</button>
                            <a href="<?= BASE_URL ?>/brand.php?tab=create" class="brd-btn-gold">+ Create New Campaign</a>
                        </div>
                    </div>
                    <form method="POST" action="<?= BASE_URL ?>/brand.php?tab=creators" id="brdInviteForm" <?= empty($invitableCampaigns) ? 'hidden' : '' ?> style="display:flex;flex-direction:column;gap:14px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Auth::csrfToken()) ?>">
                        <input type="hidden" name="brand_action" value="send_invitation">
                        <input type="hidden" name="redirect_tab" value="creators">
                        <input type="hidden" name="creator_id" id="brdInviteCreatorId">

                        <div>
                            <label class="brd-label" for="brdInviteCampaignSelect">Select Campaign *</label>
                            <select name="campaign_id" id="brdInviteCampaignSelect" required class="brd-select">
                                <?php foreach ($invitableCampaigns as $ic):
                                    $pLabel = trim((string)($ic['product_name'] ?? ''));
                                    $tLabel = trim((string)($ic['title'] ?? ''));
                                    $optTitle = ($pLabel !== '' && stripos($tLabel, $pLabel) === false) ? ($pLabel . ' — ' . $tLabel) : $tLabel;
                                    $catLbl = trim((string)($ic['category'] ?? 'General'));
                                    $stLbl = str_replace('_', ' ', strtoupper((string)($ic['status'] ?? 'APPROVED')));
                                    $fullOptLabel = $optTitle . ' (' . formatINR((float)$ic['budget']) . ' • ' . $catLbl . ' • ' . $stLbl . ')';
                                ?>
                                <option value="<?= (int)$ic['id'] ?>" data-base-label="<?= htmlspecialchars($fullOptLabel) ?>">
                                    <?= htmlspecialchars($fullOptLabel) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label class="brd-label" for="brdInviteMessage">Invitation Message</label>
                            <textarea name="message" id="brdInviteMessage" rows="3" placeholder="Share campaign highlights, timeline expectations, and why you chose this creator..." class="brd-textarea"></textarea>
                        </div>

                        <div id="brdInviteFormErr" class="brd-alert error" hidden style="margin:0;"></div>

                        <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                            <a href="<?= BASE_URL ?>/brand.php?tab=invitations" class="brd-btn-outline brd-btn-sm">Manage Sent Invites</a>
                            <div style="display:flex;gap:8px;">
                                <button type="button" class="brd-btn-outline" data-brd-close-modal="brdInviteModal">Cancel</button>
                                <button type="submit" class="brd-btn-gold" id="brdInviteSubmitBtn">Send Invitation &rarr;</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- In-App Escrow Release Confirmation Modal -->
        <div class="brd-modal-backdrop" id="brdEscrowReleaseModal" role="dialog" aria-modal="true" aria-labelledby="brdRelModalTitle">
            <div class="brd-modal" style="max-width:520px;">
                <div class="brd-modal-header">
                    <div>
                        <h3 class="brd-modal-title" id="brdRelModalTitle">Confirm Simulated Escrow Release</h3>
                        <p style="margin:2px 0 0;font-size:0.75rem;color:var(--brd-muted);">Server-verified ledger settlement &mdash; simulated platform funds only</p>
                    </div>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdEscrowReleaseModal">&times;</button>
                </div>
                <div class="brd-modal-body">
                    <div class="brd-esc-modal-summary">
                        <div class="brd-esc-modal-row">
                            <span>Campaign</span>
                            <strong id="brdRelCampName">—</strong>
                        </div>
                        <div class="brd-esc-modal-row">
                            <span>Creator Recipient</span>
                            <strong id="brdRelCreatorName">—</strong>
                        </div>
                        <div class="brd-esc-modal-row">
                            <span>Milestone / Scope</span>
                            <strong id="brdRelMilestoneTitle">—</strong>
                        </div>
                        <div class="brd-esc-modal-row">
                            <span>Current Escrow Status</span>
                            <span id="brdRelEscrowStatus" class="brd-badge held">HELD</span>
                        </div>
                        <div id="brdRelBreakdownWrap" style="margin-top:10px;padding:10px 12px;border-radius:10px;background:rgba(15,23,42,0.03);border:1px solid var(--brd-border-soft);font-size:0.78rem;display:none;">
                            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>Total Agreed Payout</span><strong id="brdRelTotalPayout">—</strong></div>
                            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>Already Released / Remaining</span><strong id="brdRelPaidRem">—</strong></div>
                            <div id="brdRelStageBreakdown" style="margin-top:6px;padding-top:6px;border-top:1px dashed var(--brd-border-soft);"></div>
                            <div id="brdRelCheckpoints" style="margin-top:6px;padding-top:6px;border-top:1px dashed var(--brd-border-soft);"></div>
                        </div>
                        <div class="brd-esc-modal-amount-box">
                            <span>Exact Simulated Release Amount</span>
                            <strong id="brdRelAmount">—</strong>
                        </div>
                        <p id="brdRelMilestoneDesc" class="brd-esc-modal-note"></p>
                    </div>
                    <div class="brd-esc-sim-notice">
                        <strong>Simulated Escrow Ledger &mdash;</strong> Confirming this action updates the CreatorTrust MySQL escrow ledger and transfers simulated funds to the creator's platform wallet. No real bank or UPI transfer occurs.
                    </div>
                    <div id="brdRelErrorBox" class="brd-alert error" style="display:none;margin-bottom:12px;"></div>
                    <form id="brdEscrowReleaseForm" method="POST" action="<?= BASE_URL ?>/brand.php?tab=escrow">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Auth::csrfToken()) ?>">
                        <input type="hidden" name="brand_action" id="brdRelActionInput" value="release_milestone">
                        <input type="hidden" name="campaign_id" id="brdRelCampIdInput" value="0">
                        <input type="hidden" name="milestone_id" id="brdRelMsIdInput" value="0">
                        <div style="display:flex;justify-content:flex-end;gap:10px;">
                            <button type="button" class="brd-btn-outline" data-brd-close-modal="brdEscrowReleaseModal">Cancel</button>
                            <button type="submit" class="brd-btn-success" id="brdRelConfirmBtn">Confirm Release</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- In-App Escrow Refund Modal -->
        <div class="brd-modal-backdrop" id="brdEscrowRefundModal" role="dialog" aria-modal="true" aria-labelledby="brdRefModalTitle">
            <div class="brd-modal" style="max-width:520px;">
                <div class="brd-modal-header">
                    <div>
                        <h3 class="brd-modal-title" id="brdRefModalTitle">Initiate Simulated Escrow Refund</h3>
                        <p style="margin:2px 0 0;font-size:0.75rem;color:var(--brd-muted);">Returns only un-released held balance to your simulated Brand wallet</p>
                    </div>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdEscrowRefundModal">&times;</button>
                </div>
                <div class="brd-modal-body">
                    <div class="brd-esc-modal-summary">
                        <div class="brd-esc-modal-row">
                            <span>Campaign</span>
                            <strong id="brdRefCampName">—</strong>
                        </div>
                        <div class="brd-esc-modal-row">
                            <span>Assigned Creator</span>
                            <strong id="brdRefCreatorName">—</strong>
                        </div>
                        <div class="brd-esc-modal-row">
                            <span>Campaign / Escrow State</span>
                            <strong id="brdRefStatusLabel">—</strong>
                        </div>
                        <div class="brd-esc-modal-amount-box refund">
                            <span>Eligible Refundable Balance</span>
                            <strong id="brdRefAmount">—</strong>
                        </div>
                    </div>
                    <div id="brdRefErrorBox" class="brd-alert error" style="display:none;margin-bottom:12px;"></div>
                    <form id="brdEscrowRefundForm" method="POST" action="<?= BASE_URL ?>/brand.php?tab=escrow">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Auth::csrfToken()) ?>">
                        <input type="hidden" name="brand_action" value="refund_escrow">
                        <input type="hidden" name="campaign_id" id="brdRefCampIdInput" value="0">
                        <div style="margin-bottom:12px;">
                            <label class="brd-label" for="brdRefReasonSelect">Refund Reason Preset</label>
                            <select id="brdRefReasonSelect" class="brd-select">
                                <option value="">Select reason or type custom below...</option>
                                <option value="Deliverable deadline missed without submission">Deliverable deadline missed without submission</option>
                                <option value="Campaign cancelled before creator fulfillment">Campaign cancelled before creator fulfillment</option>
                                <option value="Creator requested mutual cancellation">Creator requested mutual cancellation</option>
                                <option value="Deliverable guidelines unfulfilled after revision">Deliverable guidelines unfulfilled after revision</option>
                            </select>
                        </div>
                        <div style="margin-bottom:14px;">
                            <label class="brd-label" for="brdRefReasonText">Refund Reason &amp; Audit Notes *</label>
                            <textarea name="reason" id="brdRefReasonText" rows="3" required class="brd-textarea" placeholder="Explain why eligible held escrow is being refunded..."></textarea>
                        </div>
                        <div class="brd-esc-sim-notice">
                            <strong>Simulated Refund Approval Policy &mdash;</strong> Your refund request will enter the Admin Refund Review Queue. Once approved, remaining unreleased funds return to your simulated Brand balance.
                        </div>
                        <div style="display:flex;justify-content:flex-end;gap:10px;">
                            <button type="button" class="brd-btn-outline" data-brd-close-modal="brdEscrowRefundModal">Cancel</button>
                            <button type="submit" class="brd-btn-danger" id="brdRefConfirmBtn">Submit Refund Request</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- In-App Payment Gateway & Escrow Funding Modal -->
        <div class="brd-modal-backdrop" id="brdPaymentModal" role="dialog" aria-modal="true" aria-labelledby="brdPayModalTitle">
            <div class="brd-modal" style="max-width:560px;">
                <div class="brd-modal-header">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <h3 class="brd-modal-title" id="brdPayModalTitle">Deposit to Escrow</h3>
                            <span class="brd-badge held" style="font-size:0.65rem;">SIMULATED</span>
                        </div>
                        <p style="margin:2px 0 0;font-size:0.75rem;color:var(--brd-muted);">Server-verified simulated balance deposit &amp; escrow ledger lock (no real money transfer)</p>
                    </div>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdPaymentModal">&times;</button>
                </div>
                <div class="brd-modal-body">
                    <div id="brdPayLoading" style="text-align:center;padding:24px;color:var(--brd-muted);font-size:0.86rem;">
                        Initializing secure payment session...
                    </div>
                    <div id="brdPayContent" style="display:none;">
                        <div class="brd-esc-modal-summary">
                            <div class="brd-esc-modal-row">
                                <span>Collaboration ID</span>
                                <strong id="brdPayCollabId">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Campaign Name</span>
                                <strong id="brdPayCampName">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Creator Name</span>
                                <strong id="brdPayCreatorName">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Payment Method</span>
                                <strong id="brdPayMethodLabel">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Payment Status</span>
                                <span id="brdPayStatusBadge" class="brd-badge pending">INITIATED</span>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Transaction Reference</span>
                                <strong id="brdPayTxRef" style="font-family:monospace;">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Fixed Campaign Amount</span>
                                <strong id="brdPayCollabAmount" style="font-family:monospace;color:var(--brd-navy);">—</strong>
                            </div>
                            <div class="brd-esc-modal-row">
                                <span>Brand Available Wallet Balance</span>
                                <strong id="brdPayWalletBal" style="font-family:monospace;">—</strong>
                            </div>
                        </div>

                        <div class="ct-pay-breakdown-card" style="margin-bottom:12px;">
                            <div class="ct-pay-breakdown-head">
                                <span>Payment Breakdown</span>
                                <span style="font-size:0.68rem;font-weight:700;color:#64748B;">PROTOTYPE ASSUMPTION</span>
                            </div>
                            <div class="ct-pay-row">
                                <span>Creator Campaign Amount</span>
                                <strong id="brdPayCollabBreakdown">—</strong>
                            </div>
                            <div class="ct-pay-row">
                                <span class="ct-pay-label-wrap">
                                    <span>Platform Service Fee (<span id="brdPayFeePct">5.00</span>%)</span>
                                    <span class="ct-pay-info-tip" tabindex="0" title="Charged separately to brand; creator agreed escrow amount is never reduced.">i</span>
                                </span>
                                <strong id="brdPayFeeAmount">—</strong>
                            </div>
                            <div class="ct-pay-row">
                                <span class="ct-pay-label-wrap">
                                    <span>GST on Platform Service Fee (<span id="brdPayGstPct">18.00</span>%)</span>
                                    <span class="ct-pay-info-tip" tabindex="0" title="Simulated tax calculated strictly on platform service fee, not on creator escrow.">i</span>
                                </span>
                                <strong id="brdPayGstAmount">—</strong>
                            </div>
                            <div class="ct-pay-split-summary">
                                <div class="ct-pay-split-pill">
                                    <span>A. Creator Escrow</span>
                                    <strong id="brdPaySplitEscrow">—</strong>
                                </div>
                                <div class="ct-pay-split-pill">
                                    <span>B. Platform Charges</span>
                                    <strong id="brdPaySplitCharges">—</strong>
                                </div>
                                <div class="ct-pay-split-pill">
                                    <span>C. Brand Pays Total</span>
                                    <strong id="brdPaySplitTotal">—</strong>
                                </div>
                            </div>
                            <div class="ct-pay-total-gold">
                                <span>Total Amount Payable</span>
                                <strong id="brdPayAmount">—</strong>
                            </div>
                        </div>

                        <details class="ct-pay-tax-details" id="brdPayTaxDetails" style="margin-bottom:12px;">
                            <summary>
                                <span>Platform Tax &amp; Billing Details</span>
                                <span style="font-size:0.71rem;color:var(--brd-muted);" id="brdPayGstStatusPill">GST details not configured &#9662;</span>
                            </summary>
                            <div class="ct-pay-tax-body">
                                <div class="ct-pay-row"><span>Platform Legal / Business Name</span><strong id="brdPayLegalName">GST details not configured</strong></div>
                                <div class="ct-pay-row"><span>Registered GSTIN</span><strong id="brdPayGstin">GST details not configured</strong></div>
                                <div class="ct-pay-row"><span>Billing Address</span><strong id="brdPayBillingAddr" style="white-space:normal;max-width:60%;">GST details not configured</strong></div>
                                <div class="ct-pay-row"><span>Platform Service Fee Rate</span><strong id="brdPayTaxFeeRate">5.00%</strong></div>
                                <div class="ct-pay-row"><span>GST Rate</span><strong id="brdPayTaxGstRate">18.00%</strong></div>
                                <div class="ct-pay-row"><span>Taxable Platform Service Fee</span><strong id="brdPayTaxableFee">—</strong></div>
                                <div class="ct-pay-row"><span>GST Amount</span><strong id="brdPayTaxGstAmt">—</strong></div>
                                <div class="ct-pay-tax-note" id="brdPayTaxDisclaimer">GST details not configured — Simulated prototype receipt only; not a legally valid GST tax invoice.</div>
                            </div>
                        </details>

                        <!-- Simulated Checkout Method Selector -->
                        <div class="brd-pay-method-box">
                            <div class="brd-pay-method-head">
                                <span>Select Payment Method</span>
                                <span class="brd-badge held" style="font-size:0.65rem;">SIMULATED</span>
                            </div>
                            <div class="brd-pay-tabs" role="tablist" aria-label="Payment Method">
                                <button type="button" class="brd-pay-tab active" data-brd-pay-channel="UPI" role="tab" aria-selected="true">UPI (Simulated)</button>
                                <button type="button" class="brd-pay-tab" data-brd-pay-channel="CARD" role="tab" aria-selected="false">Debit / Credit Card</button>
                                <button type="button" class="brd-pay-tab" data-brd-pay-channel="NETBANKING" role="tab" aria-selected="false">Net Banking</button>
                            </div>

                            <div class="brd-pay-panel" data-brd-pay-panel="UPI">
                                <div class="brd-pay-upi-grid">
                                    <div>
                                        <label class="brd-label" for="brdPayUpiInput" style="margin-bottom:4px;">Enter UPI ID / VPA *</label>
                                        <input type="text" id="brdPayUpiInput" class="brd-input" value="brand.sponsor@upi" placeholder="yourname@upi" autocomplete="off">
                                        <div style="font-size:0.72rem;color:var(--brd-muted);margin-top:5px;">Scan simulated QR or verify UPI handle to lock escrow funds in ledger.</div>
                                    </div>
                                    <div class="brd-pay-qr-box" aria-label="Simulated UPI QR Code">
                                        <svg width="64" height="64" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                            <rect width="64" height="64" rx="8" fill="#FFFFFF"/>
                                            <rect x="6" y="6" width="18" height="18" rx="3" stroke="#061A38" stroke-width="3"/>
                                            <rect x="11" y="11" width="8" height="8" fill="#061A38"/>
                                            <rect x="40" y="6" width="18" height="18" rx="3" stroke="#061A38" stroke-width="3"/>
                                            <rect x="45" y="11" width="8" height="8" fill="#061A38"/>
                                            <rect x="6" y="40" width="18" height="18" rx="3" stroke="#061A38" stroke-width="3"/>
                                            <rect x="11" y="45" width="8" height="8" fill="#061A38"/>
                                            <rect x="28" y="8" width="6" height="6" fill="#061A38"/>
                                            <rect x="28" y="18" width="6" height="10" fill="#F2B705"/>
                                            <rect x="8" y="28" width="12" height="6" fill="#061A38"/>
                                            <rect x="26" y="32" width="12" height="12" rx="2" fill="#061A38"/>
                                            <rect x="42" y="28" width="14" height="6" fill="#061A38"/>
                                            <rect x="40" y="40" width="8" height="8" fill="#061A38"/>
                                            <rect x="50" y="42" width="8" height="16" fill="#061A38"/>
                                            <rect x="30" y="50" width="16" height="8" fill="#061A38"/>
                                        </svg>
                                        <span>Sim QR</span>
                                    </div>
                                </div>
                            </div>

                            <div class="brd-pay-panel" data-brd-pay-panel="CARD" hidden>
                                <div class="brd-form-grid-2" style="gap:10px;">
                                    <div style="grid-column:1 / -1;">
                                        <label class="brd-label" for="brdPayCardHolder" style="margin-bottom:4px;">Cardholder Name *</label>
                                        <input type="text" id="brdPayCardHolder" class="brd-input" value="Kavach Brand Sponsor" placeholder="Name on card" autocomplete="off">
                                    </div>
                                    <div style="grid-column:1 / -1;">
                                        <label class="brd-label" for="brdPayCardNumber" style="margin-bottom:4px;">Test Card Number (Client-Only Validation) *</label>
                                        <input type="text" id="brdPayCardNumber" class="brd-input" value="4242 4242 4242 4242" maxlength="19" placeholder="4242 4242 4242 4242" autocomplete="off">
                                    </div>
                                    <div>
                                        <label class="brd-label" for="brdPayCardExpiry" style="margin-bottom:4px;">Expiry (MM/YY) *</label>
                                        <input type="text" id="brdPayCardExpiry" class="brd-input" value="12/28" maxlength="5" placeholder="MM/YY" autocomplete="off">
                                    </div>
                                    <div>
                                        <label class="brd-label" for="brdPayCardCvv" style="margin-bottom:4px;">CVV (Not Stored) *</label>
                                        <input type="password" id="brdPayCardCvv" class="brd-input" value="123" maxlength="4" placeholder="123" autocomplete="off">
                                    </div>
                                </div>
                                <div style="font-size:0.71rem;color:var(--brd-muted);margin-top:6px;">Security note: Raw card number and CVV are validated locally only and are never transmitted or stored in MySQL.</div>
                            </div>

                            <div class="brd-pay-panel" data-brd-pay-panel="NETBANKING" hidden>
                                <label class="brd-label" for="brdPayBankSelect" style="margin-bottom:4px;">Choose Bank Portal (Simulated) *</label>
                                <select id="brdPayBankSelect" class="brd-select">
                                    <option value="HDFC Bank">HDFC Bank (Corporate / Sponsor)</option>
                                    <option value="ICICI Bank">ICICI Bank (Business Banking)</option>
                                    <option value="State Bank of India">State Bank of India (SBI YONO Business)</option>
                                    <option value="Axis Bank">Axis Bank (Axis Direct)</option>
                                    <option value="Kotak Mahindra Bank">Kotak Mahindra Bank</option>
                                </select>
                                <div style="font-size:0.72rem;color:var(--brd-muted);margin-top:6px;">Simulated Net Banking authorization reserves escrow balance without external banking credentials.</div>
                            </div>
                        </div>

                        <div class="brd-esc-sim-notice" id="brdPayNoticeText">
                            <strong>Escrow Checkout &mdash;</strong> Funds are locked in CreatorTrust escrow only after server-side payment verification completes.
                        </div>
                        <div id="brdPayErrorBox" class="brd-alert error" style="display:none;margin-bottom:12px;"></div>
                        <div id="brdPaySuccessBox" class="brd-alert success" style="display:none;margin-bottom:12px;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                            <span id="brdPaySuccessText"></span>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <a id="brdPayInvoiceLink" href="#" class="brd-btn-navy brd-btn-sm" style="display:none;white-space:nowrap;">View Receipt &rarr;</a>
                                <a id="brdPayDownloadLink" href="#" class="brd-btn-outline brd-btn-sm" style="display:none;white-space:nowrap;">Download Receipt &darr;</a>
                            </div>
                        </div>
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:14px;">
                            <button type="button" class="brd-btn-outline brd-btn-sm" id="brdPaySimFailBtn" style="color:var(--brd-red);border-color:#fca5a5;">Simulate Payment Failure</button>
                            <div style="display:flex;gap:10px;">
                                <button type="button" class="brd-btn-outline" data-brd-close-modal="brdPaymentModal">Cancel</button>
                                <button type="button" class="brd-btn-deposit" id="brdPayConfirmBtn">Confirm Deposit (Simulated)</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Generic In-App Action Confirmation Modal (Replaces browser confirm()) -->
        <div class="brd-modal-backdrop" id="brdConfirmActionModal" role="dialog" aria-modal="true" aria-labelledby="brdConfirmModalTitle">
            <div class="brd-modal" style="max-width:460px;">
                <div class="brd-modal-header">
                    <h3 class="brd-modal-title" id="brdConfirmModalTitle">Confirm Action</h3>
                    <button type="button" class="brd-modal-close" data-brd-close-modal="brdConfirmActionModal">&times;</button>
                </div>
                <div class="brd-modal-body">
                    <p id="brdConfirmModalMsg" style="font-size:0.88rem;color:var(--brd-text);line-height:1.55;margin:0 0 18px;"></p>
                    <div style="display:flex;justify-content:flex-end;gap:10px;">
                        <button type="button" class="brd-btn-outline" data-brd-close-modal="brdConfirmActionModal">Cancel</button>
                        <button type="button" class="brd-btn-navy" id="brdConfirmActionProceed">Confirm</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Animated Toast Container -->
        <div class="brd-toast-container" id="brdToastContainer" aria-live="polite" aria-atomic="true"></div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
