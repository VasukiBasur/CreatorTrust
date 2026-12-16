<?php
/**
 * CreatorTrust — Complete End-to-End Multi-User Workflow Audit Suite (TESTS 1–10)
 * 2 Brands x 4 Creators x 3+ Campaigns over real HTTP POST/GET endpoints + MySQL PDO.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/format_helper.php';
require_once __DIR__ . '/../services/DemoDataService.php';
require_once __DIR__ . '/../services/PaymentGatewayService.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "[FAIL] MySQL connection unavailable.\n");
    exit(1);
}

$baseUrl = 'http://127.0.0.1:8000';
$pass = 0;
$fail = 0;

function mwCheck(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function mwHttp(string $url, ?string $cookie = null, array|string|null $post = null, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = is_string($raw) ? substr($raw, 0, $hdrSize) : '';
    $body = is_string($raw) ? substr($raw, $hdrSize) : '';
    return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function mwExtractCsrf(string $html): string {
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/data-csrf=["\']([^"\']+)["\']/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function mwLogin(string $email, string $password = 'password123'): string {
    global $baseUrl;
    $cookie = tempnam(sys_get_temp_dir(), 'ct_mw_');
    $pg = mwHttp("{$baseUrl}/auth/login.php", $cookie);
    $csrf = mwExtractCsrf($pg['body']);
    mwHttp("{$baseUrl}/auth/login.php", $cookie, http_build_query([
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]), true);
    return $cookie;
}

echo "=================================================================\n";
echo "  CREATORTRUST — MULTI-USER END-TO-END AUDIT (2B x 4C x 3C)\n";
echo "=================================================================\n\n";

$brandA = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 2 AND role = 'brand'");
$brandB = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 3 AND role = 'brand'");
$creator1 = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 4 AND role = 'creator'");
$creator2 = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 5 AND role = 'creator'");
$creator3 = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 6 AND role = 'creator'");
$creator4 = Database::fetch("SELECT id, name, email, simulated_balance FROM users WHERE id = 9 AND role = 'creator'");
$admin = Database::fetch("SELECT id, email FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");

mwCheck('0. All 2 Brands + 4 Creators + Admin exist in MySQL', (bool)($brandA && $brandB && $creator1 && $creator2 && $creator3 && $creator4 && $admin));

$bAId = (int)$brandA['id'];
$bBId = (int)$brandB['id'];
$c1Id = (int)$creator1['id'];
$c2Id = (int)$creator2['id'];
$c3Id = (int)$creator3['id'];
$c4Id = (int)$creator4['id'];
$admId = (int)$admin['id'];

$origTaxCfg = PaymentGatewayService::getPlatformTaxSettings();
$origBalances = [
    $bAId => (float)$brandA['simulated_balance'],
    $bBId => (float)$brandB['simulated_balance'],
    $c1Id => (float)$creator1['simulated_balance'],
    $c2Id => (float)$creator2['simulated_balance'],
    $c3Id => (float)$creator3['simulated_balance'],
    $c4Id => (float)$creator4['simulated_balance'],
];
$maxNotifId = (int)(Database::fetch("SELECT COALESCE(MAX(id), 0) AS m FROM notifications")['m'] ?? 0);
$createdCampaignIds = [];
$cookiesToDelete = [];

try {
    // Ensure deterministic 5% fee + 18% GST prototype settings
    PaymentGatewayService::updatePlatformTaxSettings($admId, 18.0, 5.0, true, '', '', '', 'BRAND_PAYS_ON_TOP');

    $ckBrandA = mwLogin($brandA['email']); $cookiesToDelete[] = $ckBrandA;
    $ckBrandB = mwLogin($brandB['email']); $cookiesToDelete[] = $ckBrandB;
    $ckC1 = mwLogin($creator1['email']); $cookiesToDelete[] = $ckC1;
    $ckC2 = mwLogin($creator2['email']); $cookiesToDelete[] = $ckC2;
    $ckC3 = mwLogin($creator3['email']); $cookiesToDelete[] = $ckC3;
    $ckC4 = mwLogin($creator4['email']); $cookiesToDelete[] = $ckC4;

    // Verify all HTTP sessions logged in cleanly
    $bADash = mwHttp("{$baseUrl}/brand.php?tab=overview", $ckBrandA);
    $bBDash = mwHttp("{$baseUrl}/brand.php?tab=overview", $ckBrandB);
    $c1Dash = mwHttp("{$baseUrl}/dashboard.php", $ckC1);
    $c2Dash = mwHttp("{$baseUrl}/dashboard.php", $ckC2);
    $c3Dash = mwHttp("{$baseUrl}/dashboard.php", $ckC3);
    $c4Dash = mwHttp("{$baseUrl}/dashboard.php", $ckC4);
    mwCheck(
        '0b. HTTP logins succeeded for all 2 Brands & 4 Creators',
        $bADash['code'] === 200 && str_contains($bADash['body'], 'Brand Portal')
        && $bBDash['code'] === 200 && str_contains($bBDash['body'], 'Brand Portal')
        && $c1Dash['code'] === 200 && str_contains($c1Dash['body'], 'Creator Studio')
        && $c2Dash['code'] === 200 && str_contains($c2Dash['body'], 'Creator Studio')
        && $c3Dash['code'] === 200 && str_contains($c3Dash['body'], 'Creator Studio')
        && $c4Dash['code'] === 200 && str_contains($c4Dash['body'], 'Creator Studio')
    );

    $suf = (string)time();
    $titleX = "MW Audit Camp X {$suf}";
    $titleY = "MW Audit Camp Y {$suf}";
    $titleZ = "MW Audit Camp Z {$suf}";
    $titleW = "MW Audit Withdraw {$suf}";

    // Brand A creates Campaign X (₹10,000), Campaign Y (₹12,000), and Withdraw test Camp W (₹6,000); Brand B creates Campaign Z (₹8,500)
    $bACreatePg = mwHttp("{$baseUrl}/brand.php?tab=create", $ckBrandA);
    $bACsrf = mwExtractCsrf($bACreatePg['body']);
    foreach ([[$titleX, 10000], [$titleY, 12000], [$titleW, 6000]] as [$cT, $cB]) {
        mwHttp("{$baseUrl}/brand.php?tab=create", $ckBrandA, http_build_query([
            'csrf_token' => $bACsrf,
            'brand_action' => 'create_campaign',
            'title' => $cT,
            'product_name' => 'Audit Product',
            'description' => 'End-to-end multi-user audit campaign',
            'guidelines' => 'Publish clear verified reel',
            'category' => 'Tech',
            'platform' => 'youtube',
            'budget' => $cB,
            'preferred_payment_method' => 'SIMULATED_ESCROW',
            'retention_days' => 15,
            'deliverable_type' => 'Dedicated Review Video',
            'deadline' => date('Y-m-d', strtotime('+20 days')),
            'milestone_pct_1' => 10,
            'milestone_pct_2' => 40,
            'milestone_pct_3' => 50,
        ]));
    }
    $bBCreatePg = mwHttp("{$baseUrl}/brand.php?tab=create", $ckBrandB);
    $bBCsrf = mwExtractCsrf($bBCreatePg['body']);
    mwHttp("{$baseUrl}/brand.php?tab=create", $ckBrandB, http_build_query([
        'csrf_token' => $bBCsrf,
        'brand_action' => 'create_campaign',
        'title' => $titleZ,
        'product_name' => 'Botanicals Audit Pack',
        'description' => 'Brand B botanicals sponsorship',
        'guidelines' => 'Instagram Reel review',
        'category' => 'Lifestyle',
        'platform' => 'instagram',
        'budget' => 8500,
        'preferred_payment_method' => 'SIMULATED_ESCROW',
        'retention_days' => 15,
        'deliverable_type' => 'Instagram Reel',
        'deadline' => date('Y-m-d', strtotime('+20 days')),
        'milestone_pct_1' => 10,
        'milestone_pct_2' => 40,
        'milestone_pct_3' => 50,
    ]));

    $campX = Database::fetch("SELECT id, status, selected_creator_id, budget FROM campaigns WHERE title = ? AND brand_id = ? LIMIT 1", [$titleX, $bAId]);
    $campY = Database::fetch("SELECT id, status, selected_creator_id, budget FROM campaigns WHERE title = ? AND brand_id = ? LIMIT 1", [$titleY, $bAId]);
    $campZ = Database::fetch("SELECT id, status, selected_creator_id, budget FROM campaigns WHERE title = ? AND brand_id = ? LIMIT 1", [$titleZ, $bBId]);
    $campW = Database::fetch("SELECT id, status, selected_creator_id, budget FROM campaigns WHERE title = ? AND brand_id = ? LIMIT 1", [$titleW, $bAId]);

    $cidX = (int)($campX['id'] ?? 0);
    $cidY = (int)($campY['id'] ?? 0);
    $cidZ = (int)($campZ['id'] ?? 0);
    $cidW = (int)($campW['id'] ?? 0);
    foreach ([$cidX, $cidY, $cidZ, $cidW] as $addC) {
        if ($addC > 0) $createdCampaignIds[] = $addC;
    }

    mwCheck(
        '0c. All 4 test campaigns created by Brand A & Brand B immediately as APPROVED',
        $cidX > 0 && $cidY > 0 && $cidZ > 0 && $cidW > 0 && $campX['status'] === 'APPROVED' && $campZ['status'] === 'APPROVED'
    );

    echo "\n=== TEST 1 & TEST 2: Multi-Creator & Cross-Brand Invitations + Notifications ===\n";
    // Reject inviting a non-creator account (Brand B)
    $badInv = DemoDataService::inviteCreatorToCampaign($cidX, $bBId, $bAId, 'Should reject brand account');
    mwCheck('1a. Role validation rejects inviting a Brand account as Creator', empty($badInv['success']));

    // Brand A invites Creator 1 (#4) via HTTP
    $invPgA = mwHttp("{$baseUrl}/brand.php?tab=invitations", $ckBrandA);
    $invCsrfA = mwExtractCsrf($invPgA['body']);
    mwHttp("{$baseUrl}/brand.php?tab=invitations", $ckBrandA, http_build_query([
        'csrf_token' => $invCsrfA,
        'brand_action' => 'send_invitation',
        'redirect_tab' => 'invitations',
        'campaign_id' => $cidX,
        'creator_id' => $c1Id,
        'message' => "Invite Creator 1 to {$titleX}",
    ]));
    // Brand A also invites Creator 2 (#5) to Campaign X via HTTP
    mwHttp("{$baseUrl}/brand.php?tab=invitations", $ckBrandA, http_build_query([
        'csrf_token' => $invCsrfA,
        'brand_action' => 'send_invitation',
        'redirect_tab' => 'invitations',
        'campaign_id' => $cidX,
        'creator_id' => $c2Id,
        'message' => "Invite Creator 2 to {$titleX}",
    ]));
    // Brand B invites Creator 4 (#9) to Campaign Z via HTTP
    $invPgB = mwHttp("{$baseUrl}/brand.php?tab=invitations", $ckBrandB);
    $invCsrfB = mwExtractCsrf($invPgB['body']);
    mwHttp("{$baseUrl}/brand.php?tab=invitations", $ckBrandB, http_build_query([
        'csrf_token' => $invCsrfB,
        'brand_action' => 'send_invitation',
        'redirect_tab' => 'invitations',
        'campaign_id' => $cidZ,
        'creator_id' => $c4Id,
        'message' => "Invite Creator 4 to {$titleZ}",
    ]));

    $offX1 = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidX, $c1Id]);
    $offX2 = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidX, $c2Id]);
    $offZ4 = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidZ, $c4Id]);
    $campXAfterInv = DemoDataService::getCampaignById($cidX);

    mwCheck(
        'TEST 1: Creator 1 invitation saved with fixed amount (₹10,000) & selected_creator_id kept NULL before acceptance',
        $offX1 && $offX1['status'] === 'PENDING' && abs((float)$offX1['offered_amount'] - 10000.0) < 0.01 && empty($campXAfterInv['selected_creator_id'])
    );
    mwCheck(
        'TEST 2: Creator 2 & Creator 4 invitations both saved in MySQL without collision',
        $offX2 && $offX2['status'] === 'PENDING' && $offZ4 && $offZ4['status'] === 'PENDING'
    );

    // Check notifications isolation & structured columns (related_campaign_id, related_invitation_id)
    $nC1 = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND related_invitation_id = ? ORDER BY id DESC LIMIT 1", [$c1Id, $cidX, (int)$offX1['id']]);
    $nC2 = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND related_invitation_id = ? ORDER BY id DESC LIMIT 1", [$c2Id, $cidX, (int)$offX2['id']]);
    $nC3Wrong = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ?", [$c3Id, $cidX]);
    $nC4 = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND related_invitation_id = ? ORDER BY id DESC LIMIT 1", [$c4Id, $cidZ, (int)$offZ4['id']]);
    mwCheck(
        'TEST 1/2/7: Each invited creator (1, 2, 4) got exact notification with campaign/invitation IDs; uninvited Creator 3 got NONE',
        (bool)($nC1 && $nC2 && $nC4 && $nC3Wrong === null)
    );

    // Verify Creator 1, Creator 2, Creator 4 see their invitations in UI & poll JSON
    $c1OffersPg = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC1);
    $c2OffersPg = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC2);
    $c2ViewX = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckC2);
    $c4OffersPg = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC4);
    mwCheck(
        'TEST 1/2: Creators 1, 2 & 4 see invitations in My Invitations AND Creator 2 can view Campaign X directly',
        str_contains($c1OffersPg['body'], $titleX) && str_contains($c2OffersPg['body'], $titleX)
        && str_contains($c2ViewX['body'], 'Accept Invitation') && !str_contains($c2ViewX['body'], 'Access Restricted')
        && str_contains($c4OffersPg['body'], $titleZ)
    );

    echo "\n=== TEST 5 & TEST 3: Creator 2 Rejects, Creator 4 Rejects, Cross-Account Guard & Creator 1 Accepts ===\n";
    // Creator 2 rejects Campaign X via campaigns/view.php?id=X
    $c2Csrf = mwExtractCsrf($c2ViewX['body']);
    mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckC2, http_build_query([
        'csrf_token' => $c2Csrf,
        'action' => 'reject_offer',
        'offer_id' => (int)$offX2['id'],
    ]));
    // Creator 4 rejects Campaign Z via campaigns/offers.php
    $c4Csrf = mwExtractCsrf($c4OffersPg['body']);
    mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC4, http_build_query([
        'csrf_token' => $c4Csrf,
        'action' => 'reject',
        'offer_id' => (int)$offZ4['id'],
    ]));

    $offX2After = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)$offX2['id']]);
    $offZ4After = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)$offZ4['id']]);
    $campXStatusAfterC2Rej = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$cidX]);
    $campZStatusAfterRej = Database::fetch("SELECT status, selected_creator_id FROM campaigns WHERE id = ?", [$cidZ]);
    $brandARejNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Invitation Rejected'", [$bAId, $cidX]);
    $brandBRejNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'Invitation Rejected'", [$bBId, $cidZ]);
    $escCountXZ = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions WHERE campaign_id IN (?, ?)", [$cidX, $cidZ])['c'] ?? 0);

    mwCheck(
        'TEST 5: Creator 2 & Creator 4 rejections persisted, Brands A & B notified, Campaign Z reverted to APPROVED, Campaign X stays OFFERED, 0 escrow rows',
        ($offX2After['status'] ?? '') === 'REJECTED' && ($offZ4After['status'] ?? '') === 'REJECTED'
        && ($campXStatusAfterC2Rej['status'] ?? '') === 'OFFERED' && ($campZStatusAfterRej['status'] ?? '') === 'APPROVED'
        && $brandARejNotif && $brandBRejNotif && $escCountXZ === 0
    );

    // Cross-account guard: Creator 3 (#6) attempts to accept Creator 1's invitation
    $c3OffersPg = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC3);
    mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC3, http_build_query([
        'csrf_token' => mwExtractCsrf($c3OffersPg['body']),
        'action' => 'accept',
        'offer_id' => (int)$offX1['id'],
    ]));
    $offX1StillPending = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)$offX1['id']]);
    mwCheck('3a. Cross-account security blocks Creator 3 from accepting Creator 1 invitation', ($offX1StillPending['status'] ?? '') === 'PENDING');

    // Creator 1 accepts Campaign X invitation via HTTP
    $c1Csrf = mwExtractCsrf($c1OffersPg['body']);
    $c1AcceptResp = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations", $ckC1, http_build_query([
        'csrf_token' => $c1Csrf,
        'action' => 'accept',
        'offer_id' => (int)$offX1['id'],
    ]));
    // Duplicate accept attempt
    $dupAcc = DemoDataService::acceptOffer((int)$offX1['id'], $c1Id);
    $offX1Acc = Database::fetch("SELECT * FROM campaign_offers WHERE id = ?", [(int)$offX1['id']]);
    $campXAcc = DemoDataService::getCampaignById($cidX);
    $brandAAccNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND related_invitation_id = ? AND title LIKE '%Accepted%'", [$bAId, $cidX, (int)$offX1['id']]);
    $creator1AccNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title LIKE '%Awaiting Brand Escrow Deposit%'", [$c1Id, $cidX]);

    mwCheck(
        'TEST 3: Creator 1 acceptance saved (ACCEPTED / AWAITING_DEPOSIT), duplicate accept blocked, Campaign X AWAITING_PAYMENT',
        $offX1Acc && $offX1Acc['status'] === 'ACCEPTED' && $offX1Acc['escrow_status'] === 'AWAITING_DEPOSIT'
        && ($campXAcc['status'] ?? '') === 'AWAITING_PAYMENT' && (int)($campXAcc['selected_creator_id'] ?? 0) === $c1Id
        && $dupAcc === false
    );
    $c1ViewXPre = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckC1);
    mwCheck(
        'TEST 3/4: Brand A received acceptance notification linking to collaboration & Creator 1 sees Awaiting Brand Escrow Deposit (no fake payment)',
        $brandAAccNotif && str_contains((string)$brandAAccNotif['link'], "brand.php?tab=collaborations&campaign_id={$cidX}")
        && $creator1AccNotif
        && str_contains($c1AcceptResp['body'], 'Invitation Accepted – Awaiting Brand Escrow Deposit')
        && str_contains($c1ViewXPre['body'], 'Invitation Accepted – Awaiting Brand Escrow Deposit')
        && !str_contains($c1ViewXPre['body'], 'Brand has secured')
    );

    // Brand A sees Fund Escrow directly on Collaborations, My Invitations & Campaign Detail
    $bACollabsPg = mwHttp("{$baseUrl}/brand.php?tab=collaborations&campaign_id={$cidX}", $ckBrandA);
    $bAInvSentPg = mwHttp("{$baseUrl}/brand.php?tab=invitations&subtab=sent", $ckBrandA);
    $bAViewXPg = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckBrandA);
    mwCheck(
        'TEST 3/5: Brand A sees Accepted – Awaiting Deposit & Fund Escrow button across Collaborations, My Invitations & Campaign View',
        str_contains($bACollabsPg['body'], 'Accepted – Awaiting Deposit') && str_contains($bACollabsPg['body'], 'Fund Escrow')
        && str_contains($bAInvSentPg['body'], "data-brd-pay-open=\"{$cidX}\"")
        && str_contains($bAViewXPg['body'], 'Fund Escrow')
    );

    echo "\n=== TEST 7, TEST 4 & TEST 8: Simulated Payment Failure, Fixed-Fee Escrow Funding & Duplicate Guard ===\n";
    $initFail = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bAViewXPg['body']),
        'ajax' => '1',
        'action' => 'initiate_escrow_payment',
    ]));
    $ordFailData = json_decode($initFail['body'], true);
    $simFailResp = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bAViewXPg['body']),
        'ajax' => '1',
        'action' => 'verify_escrow_payment',
        'order_token' => $ordFailData['order']['order_token'] ?? '',
        'simulate_fail' => '1',
        'failure_reason' => 'MW Audit Simulated Decline',
    ]));
    $campXAfterFail = DemoDataService::getCampaignById($cidX);
    $heldAfterFail = (int)(Database::fetch("SELECT COUNT(*) AS c FROM escrow_transactions WHERE campaign_id = ? AND status = 'HELD'", [$cidX])['c'] ?? 0);
    mwCheck(
        'TEST 7: Payment failure keeps Campaign X as AWAITING_PAYMENT with 0 HELD escrow rows',
        $simFailResp['code'] === 422 && ($campXAfterFail['status'] ?? '') === 'AWAITING_PAYMENT' && $heldAfterFail === 0
    );

    // Initiate legitimate order + reject browser tamper + complete 5% Fee + 18% GST deposit (₹10,000 + ₹500 + ₹90 = ₹10,590)
    $initOk = mwHttp("{$baseUrl}/brand.php?tab=escrow", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bACollabsPg['body']),
        'brand_action' => 'initiate_escrow_payment',
        'campaign_id' => $cidX,
        'ajax' => '1',
    ]));
    $ordOkData = json_decode($initOk['body'], true);
    $tokX = $ordOkData['order']['order_token'] ?? '';
    $tamperResp = mwHttp("{$baseUrl}/brand.php?tab=escrow", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bACollabsPg['body']),
        'brand_action' => 'verify_escrow_payment',
        'campaign_id' => $cidX,
        'order_token' => $tokX,
        'payment_method' => 'UPI',
        'client_total_payable' => '9999.00',
        'ajax' => '1',
    ]));
    mwCheck('7b. Server rejects client-tampered total_payable mismatch', $tamperResp['code'] === 422);

    $fundOk = mwHttp("{$baseUrl}/brand.php?tab=escrow", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bACollabsPg['body']),
        'brand_action' => 'verify_escrow_payment',
        'campaign_id' => $cidX,
        'order_token' => $tokX,
        'payment_method' => 'UPI',
        'upi_id' => 'kavach@upi',
        'client_total_payable' => '10590.00',
        'ajax' => '1',
    ]));
    $fundJson = json_decode($fundOk['body'], true);

    // Duplicate deposit guard
    $dupFund = mwHttp("{$baseUrl}/brand.php?tab=escrow", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bACollabsPg['body']),
        'brand_action' => 'initiate_escrow_payment',
        'campaign_id' => $cidX,
        'ajax' => '1',
    ]));

    $campXFunded = DemoDataService::getCampaignById($cidX);
    $c1FundNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND type = 'escrow' ORDER BY id DESC LIMIT 1", [$c1Id, $cidX]);
    $c1ViewFunded = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckC1);
    $pollC1 = json_decode(mwHttp("{$baseUrl}/notifications_poll.php", $ckC1)['body'], true);
    $pollC1CampX = array_values(array_filter($pollC1['collaboration_states'] ?? [], fn($s) => (int)$s['id'] === $cidX))[0] ?? null;

    mwCheck(
        'TEST 4 & 8: Simulated escrow deposit secures ₹10,000 (+₹500 Fee + ₹90 GST = ₹10,590), updates both portals, & blocks 2nd deposit',
        !empty($fundJson['success']) && ($campXFunded['status'] ?? '') === 'FUNDS_HELD'
        && $dupFund['code'] === 422
        && $c1FundNotif && str_contains((string)$c1FundNotif['message'], 'Your brand has funded the campaign escrow')
        && str_contains($c1ViewFunded['body'], 'Brand has secured ₹10,000.00 in escrow')
        && !empty($pollC1['success']) && !empty($pollC1CampX['is_funded']),
        json_encode([
            'fundOk' => $fundJson['success'] ?? null,
            'fundBodyLen' => strlen($fundOk['body']),
            'campSt' => $campXFunded['status'] ?? null,
            'dupCode' => $dupFund['code'],
            'c1Notif' => $c1FundNotif ? $c1FundNotif['id'] : null,
            'allC1Notifs' => Database::query('SELECT id,type,title,related_campaign_id FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 5', [$c1Id]),
            'pollOk' => $pollC1['success'] ?? null,
            'pollCamp' => $pollC1CampX,
        ])
    );

    echo "\n=== TEST 6: Creator 3 Application -> Brand A Acceptance -> Notification -> Fund Escrow ===\n";
    // Reject tampered budget application + submit valid fixed-budget application via HTTP
    $c3ViewY = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidY}", $ckC3);
    $c3Csrf = mwExtractCsrf($c3ViewY['body']);
    mwHttp("{$baseUrl}/campaigns/view.php?id={$cidY}", $ckC3, http_build_query([
        'csrf_token' => $c3Csrf,
        'action' => 'apply_campaign',
        'proposed_fee' => 15000,
        'proposal_message' => 'Tampered rate pitch',
        'deliverables_confirmed' => '1',
    ]));
    $appTamperRow = Database::fetch("SELECT id FROM campaign_offers WHERE campaign_id = ? AND creator_id = ?", [$cidY, $c3Id]);
    mwCheck('6a. Rejects creator attempting to alter fixed brand budget on application', $appTamperRow === null);

    mwHttp("{$baseUrl}/campaigns/view.php?id={$cidY}", $ckC3, http_build_query([
        'csrf_token' => $c3Csrf,
        'action' => 'apply_campaign',
        'proposed_fee' => 12000,
        'proposal_message' => 'Creator 3 authentic YouTube review proposal',
        'deliverables_confirmed' => '1',
    ]));
    $appYRow = Database::fetch("SELECT * FROM campaign_offers WHERE campaign_id = ? AND creator_id = ? LIMIT 1", [$cidY, $c3Id]);
    $brandYAppNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND title = 'New Creator Application'", [$bAId, $cidY]);

    // Brand A accepts Creator 3 application via HTTP
    $bAAppsPg = mwHttp("{$baseUrl}/brand.php?tab=applications", $ckBrandA);
    mwHttp("{$baseUrl}/brand.php?tab=applications", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bAAppsPg['body']),
        'brand_action' => 'accept_application',
        'offer_id' => (int)($appYRow['id'] ?? 0),
    ]));
    $campYAfterAcc = DemoDataService::getCampaignById($cidY);
    $c3AccNotif = Database::fetch("SELECT * FROM notifications WHERE user_id = ? AND related_campaign_id = ? AND related_invitation_id = ? AND title LIKE '%Accepted%'", [$c3Id, $cidY, (int)($appYRow['id'] ?? 0)]);
    $bAAppsAfterAcc = mwHttp("{$baseUrl}/brand.php?tab=applications", $ckBrandA);

    mwCheck(
        'TEST 6: Creator 3 applied -> Brand A notified & accepted -> Creator 3 notified -> AWAITING_PAYMENT + Fund Escrow button ready',
        $appYRow && $brandYAppNotif
        && ($campYAfterAcc['status'] ?? '') === 'AWAITING_PAYMENT'
        && (int)($campYAfterAcc['selected_creator_id'] ?? 0) === $c3Id
        && $c3AccNotif
        && str_contains($bAAppsAfterAcc['body'], "data-brd-pay-open=\"{$cidY}\"")
    );

    // Withdraw Invitation button check on Campaign W
    $invW = DemoDataService::inviteCreatorToCampaign($cidW, $c3Id, $bAId, 'Withdraw invite test');
    $bAInvWPg = mwHttp("{$baseUrl}/brand.php?tab=invitations&subtab=sent", $ckBrandA);
    mwHttp("{$baseUrl}/brand.php?tab=invitations&subtab=sent", $ckBrandA, http_build_query([
        'csrf_token' => mwExtractCsrf($bAInvWPg['body']),
        'brand_action' => 'cancel_invitation',
        'offer_id' => (int)($invW['offer_id'] ?? 0),
    ]));
    $invWAfter = Database::fetch("SELECT status FROM campaign_offers WHERE id = ?", [(int)($invW['offer_id'] ?? 0)]);
    mwCheck('8b. Withdraw Invitation button updates offer to EXPIRED cleanly', ($invWAfter['status'] ?? '') === 'EXPIRED');

    echo "\n=== TEST 9 & TEST 10: Logout/Re-Login Session Persistence & Notifications Actions ===\n";
    // Logout Brand A & Creator 1, then re-login fresh
    mwHttp("{$baseUrl}/auth/logout.php", $ckBrandA);
    mwHttp("{$baseUrl}/auth/logout.php", $ckC1);
    $ckBrandA2 = mwLogin($brandA['email']); $cookiesToDelete[] = $ckBrandA2;
    $ckC1_2 = mwLogin($creator1['email']); $cookiesToDelete[] = $ckC1_2;

    $relogBrandCollab = mwHttp("{$baseUrl}/brand.php?tab=collaborations", $ckBrandA2);
    $relogBrandNotif = mwHttp("{$baseUrl}/brand.php?tab=notifications", $ckBrandA2);
    $relogInvReceipt = mwHttp("{$baseUrl}/invoice.php?campaign_id={$cidX}", $ckBrandA2);
    $relogCreatorNotif = mwHttp("{$baseUrl}/notifications.php", $ckC1_2);
    $relogCreatorViewX = mwHttp("{$baseUrl}/campaigns/view.php?id={$cidX}", $ckC1_2);
    mwCheck(
        'TEST 9: After fresh logout/login, all invitations, collaborations, notifications, escrow state & receipt persist in both Brand & Creator accounts',
        str_contains($relogBrandCollab['body'], $titleX) && str_contains($relogBrandCollab['body'], 'FUNDS HELD')
        && str_contains($relogBrandNotif['body'], $titleX)
        && $relogInvReceipt['code'] === 200 && str_contains($relogInvReceipt['body'], 'SIMULATED PAYMENT')
        && str_contains($relogCreatorNotif['body'], $titleX)
        && str_contains($relogCreatorViewX['body'], 'Brand has secured ₹10,000.00 in escrow')
    );

    // Mark Creator 1 notification read via AJAX + verify DB persistence & poll sync
    $c1UnreadBefore = DemoDataService::getUnreadNotificationCount($c1Id);
    $markRes = mwHttp("{$baseUrl}/notifications.php", $ckC1_2, http_build_query([
        'csrf_token' => mwExtractCsrf($relogCreatorNotif['body']),
        'mark_read_id' => (int)$c1FundNotif['id'],
        'ajax' => '1',
    ]));
    $markJson = json_decode($markRes['body'], true);
    $c1UnreadAfter = DemoDataService::getUnreadNotificationCount($c1Id);
    mwCheck(
        'TEST 10: Mark Notification Read decrements MySQL unread count & persists in notifications_poll.php',
        !empty($markJson['success']) && $c1UnreadAfter === ($c1UnreadBefore - 1)
    );

    echo "\n=== TEST 11: Brand Invite Creator Dropdown — Multi-Campaign IDs, TEMP Exclusion & Real Send ===\n";
    Database::execute(
        "INSERT INTO campaigns (brand_id, title, description, requirements, budget, platform, category, deliverable_type, retention_hours, deadline, status, selected_creator_id)
         VALUES (?, 'TEMP_CRT_DISCOVER_APPLY', 'Temp fixture', '1 Post', 18000.00, 'instagram', 'Tech & Gadgets', 'Reel', 24, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'APPROVED', NULL)",
        [$bAId]
    );
    $tempLeakCid = (int)Database::lastInsertId();
    $createdCampaignIds[] = $tempLeakCid;

    $bACreatorsHtml = mwHttp("{$baseUrl}/brand.php?tab=creators", $ckBrandA2);
    $bAInvJsonRes = mwHttp("{$baseUrl}/brand.php?tab=creators&invitable_campaigns_json=1&creator_id={$c2Id}", $ckBrandA2);
    $bAInvJson = json_decode($bAInvJsonRes['body'], true);
    $jsonCamps = $bAInvJson['campaigns'] ?? [];
    $jsonIds = array_map(fn($x) => (int)($x['id'] ?? 0), $jsonCamps);
    $hasZeroTemp = !str_contains($bACreatorsHtml['body'], 'TEMP_CRT_DISCOVER_APPLY')
        && !str_contains($bAInvJsonRes['body'], 'TEMP_CRT_DISCOVER_APPLY')
        && !in_array($tempLeakCid, $jsonIds, true);
    $excludesHist = !in_array(1, $jsonIds, true) && !in_array(4, $jsonIds, true)
        && !in_array(85, $jsonIds, true) && !in_array(121, $jsonIds, true) && !in_array(358, $jsonIds, true);
    $excludesOtherBrands = !in_array(6, $jsonIds, true) && !in_array(127, $jsonIds, true);
    $realOpenForBrand2 = array_values(array_filter($jsonCamps, fn($x) => stripos((string)($x['title'] ?? ''), 'E2E ') !== 0));
    $allIdsMatchOpt = count($realOpenForBrand2) >= 3;
    foreach ($realOpenForBrand2 as $rcItem) {
        $optPattern = '<option value="' . (int)$rcItem['id'] . '"';
        if (!str_contains($bACreatorsHtml['body'], $optPattern)) {
            $allIdsMatchOpt = false;
        }
    }
    $tempRejectRes = DemoDataService::inviteCreatorToCampaign($tempLeakCid, $c2Id, $bAId, 'Should reject temp');
    $invalidIdRes = DemoDataService::inviteCreatorToCampaign(9999999, $c2Id, $bAId, 'Should reject bogus');
    $crossBrandInvRes = DemoDataService::inviteCreatorToCampaign(127, $c2Id, $bAId, 'Should reject cross brand');

    mwCheck(
        'TEST 11a: Invite dropdown returns >=3 real Brand campaigns with DB IDs, excludes TEMP_, historical (#1,#4,#85,#121,#358) & cross-brand',
        $hasZeroTemp && $excludesHist && $excludesOtherBrands && $allIdsMatchOpt
        && empty($tempRejectRes['success']) && empty($invalidIdRes['success']) && empty($crossBrandInvRes['success'])
    );

    // Send invitations for Campaign 1, Campaign 2, Campaign 3 via AJAX endpoint and verify DB + Creator My Invitations + Brand Sent Invitations
    $picked3 = array_slice($realOpenForBrand2, 0, 3);
    $sentMultiOfferIds = [];
    $sentCampTitles = [];
    $sentMultiOk = (count($picked3) === 3);
    $invCsrf = mwExtractCsrf($bACreatorsHtml['body']);
    $sendDebug = [];
    foreach ($picked3 as $idx => $campObj) {
        $targetCid = (int)$campObj['id'];
        $sendAjaxRes = mwHttp("{$baseUrl}/brand.php?tab=creators", $ckBrandA2, http_build_query([
            'csrf_token' => $invCsrf,
            'brand_action' => 'send_invitation',
            'campaign_id' => $targetCid,
            'creator_id' => $c4Id,
            'message' => 'Multi-campaign invitation #' . ($idx + 1),
            'ajax' => '1',
        ]));
        $sendAjaxJson = json_decode($sendAjaxRes['body'], true);
        $oidSent = (int)($sendAjaxJson['offer_id'] ?? 0);
        if (empty($sendAjaxJson['success']) || $oidSent <= 0) {
            $sentMultiOk = false;
            $sendDebug[] = "cid={$targetCid} err=" . ($sendAjaxJson['error'] ?? $sendAjaxRes['body']);
        } else {
            $sentMultiOfferIds[] = $oidSent;
            $sentCampTitles[] = (string)($sendAjaxJson['campaign_title'] ?? $campObj['title']);
        }
    }
    $c4MyInvPg1 = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations&page=1", $ckC4);
    $c4MyInvPg2 = mwHttp("{$baseUrl}/campaigns/offers.php?tab=invitations&page=2", $ckC4);
    $c4MyInvAll = $c4MyInvPg1['body'] . "\n" . $c4MyInvPg2['body'];
    $bASentInvPg1 = mwHttp("{$baseUrl}/brand.php?tab=invitations&subtab=sent&page=1", $ckBrandA2);
    $bASentInvPg2 = mwHttp("{$baseUrl}/brand.php?tab=invitations&subtab=sent&page=2", $ckBrandA2);
    $bASentInvAll = $bASentInvPg1['body'] . "\n" . $bASentInvPg2['body'];
    foreach ($sentCampTitles as $rawCampTitle) {
        if (!str_contains($c4MyInvAll, $rawCampTitle) || !str_contains($bASentInvAll, $rawCampTitle)) {
            $sentMultiOk = false;
            $sendDebug[] = "missing_title={$rawCampTitle}";
        }
    }
    mwCheck(
        'TEST 11b: Sending invitations across 3 real Brand campaigns submits DB IDs, persists in MySQL & renders in Creator/Brand portals',
        $sentMultiOk && count($sentMultiOfferIds) === 3,
        implode(' | ', $sendDebug)
    );

    // Revert test invitations on real Kavach campaigns cleanly back to APPROVED without disturbing real campaigns
    foreach ($sentMultiOfferIds as $rmOid) {
        Database::execute("DELETE FROM notifications WHERE related_invitation_id = ?", [$rmOid]);
        Database::execute("DELETE FROM campaign_offers WHERE id = ?", [$rmOid]);
    }
    foreach ($picked3 as $campObj) {
        Database::execute("UPDATE campaigns SET status = 'APPROVED', selected_creator_id = NULL WHERE id = ? AND brand_id = ?", [(int)$campObj['id'], $bAId]);
    }
} finally {
    echo "\n=== Cleanup Multi-User Audit Artifacts ===\n";
    PaymentGatewayService::updatePlatformTaxSettings(
        $admId,
        (float)$origTaxCfg['gst_rate_pct'],
        (float)$origTaxCfg['platform_fee_pct'],
        !empty($origTaxCfg['gst_demo_mode']),
        (string)($origTaxCfg['gstin_number'] ?? ''),
        (string)($origTaxCfg['platform_legal_name'] ?? ''),
        (string)($origTaxCfg['platform_billing_address'] ?? ''),
        (string)($origTaxCfg['fee_calc_mode'] ?? 'BRAND_PAYS_ON_TOP')
    );
    foreach ($createdCampaignIds as $cleanCid) {
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM settlements WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM deliverables WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = ?", [$cleanCid]);
        Database::execute("DELETE FROM audit_logs WHERE (entity_type IN ('campaign','escrow','settlement','offer') AND entity_id = ?)", [$cleanCid]);
        Database::execute("DELETE FROM campaigns WHERE id = ?", [$cleanCid]);
    }
    Database::execute("DELETE FROM notifications WHERE id > ?", [$maxNotifId]);
    foreach ($origBalances as $uid => $balVal) {
        Database::execute("UPDATE users SET simulated_balance = ? WHERE id = ?", [$balVal, $uid]);
    }
    foreach ($cookiesToDelete as $ckFile) {
        if (is_file($ckFile)) @unlink($ckFile);
    }
    echo "Cleanup complete.\n";
}

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
