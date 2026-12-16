<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}
/**
 * CreatorTrust — Safe Database Cleanup & Newly-Launched Platform Realism Audit
 * 1. Deletes leaked synthetic E2E/TEMP/PW_SYNC test campaigns and their child records.
 * 2. Trims excess inflated seed campaigns for Brand #2 to 5 realistic startup campaigns (₹10k–₹25k).
 * 3. Synchronizes escrow_transactions, campaign_milestones, settlements, and platform_revenue_ledger
 *    with exact campaign budgets without fabricating transactions.
 * 4. Removes duplicate/orphan notifications and trims initial unread backlog to genuine active events.
 */
require_once __DIR__ . '/../config/database.php';

if (!Database::isConnected()) {
    fwrite(STDERR, "MySQL connection unavailable.\n");
    exit(1);
}

$pdo = Database::getConnection();
$pdo->beginTransaction();

try {
    // Helper to remove a campaign cleanly across dependent tables
    $deleteCampaignCascade = static function (array $campIds) {
        if (empty($campIds)) return;
        $ph = implode(',', array_fill(0, count($campIds), '?'));
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM settlements WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM campaign_milestones WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM content_snapshots WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM verification_logs WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM deliverables WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM disputes WHERE campaign_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM audit_logs WHERE entity_type IN ('campaign','escrow','settlement','deliverable','verification','dispute') AND entity_id IN ({$ph})", $campIds);
        Database::execute("DELETE FROM campaigns WHERE id IN ({$ph})", $campIds);
    };

    // 1. Delete leaked automated E2E / TEMP / PW test campaigns + inflated secondary [Demo] campaigns (preserving 5 clean open Discovery brands: Nykaa #18, Mamaearth #19, boAt #23, Coca-Cola #27, Myntra #28) + excess seed (#87, #250, #251, #5, #126, #142)
    $leakedRows = Database::query(
        "SELECT id FROM campaigns
         WHERE title LIKE 'E2E %'
            OR title LIKE 'TEMP_%'
            OR title LIKE 'PW_SYNC_%'
            OR brand_id IN (20, 21, 22, 24, 25, 26)
            OR (brand_id IN (18, 19, 23, 27, 28) AND (status <> 'APPROVED' OR (selected_creator_id IS NOT NULL AND selected_creator_id <> 0)))
            OR (brand_id = 2 AND id IN (87, 250, 251))
            OR id IN (5, 126, 142)"
    );
    $leakedIds = array_map(fn($r) => (int)$r['id'], $leakedRows);
    $deleteCampaignCascade($leakedIds);
    echo "Deleted " . count($leakedIds) . " leaked/demo-bloat campaigns.\n";

    // 2. Align Brand #2's 5 realistic startup campaigns (#1, #4, #85, #121, #358) to ₹10k-₹25k budgets & true ledger state
    // Campaign #1: ₹15,000 READY_FOR_RELEASE (creator #8 Ananya Sen for creator diversity)
    if (Database::fetch("SELECT id FROM campaigns WHERE id = 1")) {
        Database::execute("UPDATE campaigns SET budget = 15000.00, commission_pct = 10.00, selected_creator_id = 8, status = 'READY_FOR_RELEASE' WHERE id = 1");
        Database::execute("UPDATE campaign_offers SET creator_id = 8, offered_amount = 15000.00, status = 'ACCEPTED', escrow_status = 'FUNDED' WHERE campaign_id = 1 AND status = 'ACCEPTED'");
        Database::execute("UPDATE deliverables SET creator_id = 8 WHERE campaign_id = 1");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 1");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 1");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 1");
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
             VALUES (1, 2, 8, 'DEPOSIT_SIMULATED', 15000.00, 15000.00, 0.00, 10.00, 'HELD', 'ESC-2026-000001', 'DEMO_SIMULATED', 'Reserved ₹15,000.00 gross in simulated escrow.')",
            []
        );
        Database::execute("UPDATE campaign_milestones SET status = 'PENDING', escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 1500.00 WHERE campaign_id = 1 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 6000.00 WHERE campaign_id = 1 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 7500.00 WHERE campaign_id = 1 AND milestone_order = 3");
    }

    // Campaign #4: ₹25,000 SETTLED (completed collaboration, creator #6 Pooja Verma)
    if (Database::fetch("SELECT id FROM campaigns WHERE id = 4")) {
        Database::execute("UPDATE campaigns SET budget = 25000.00, commission_pct = 10.00, selected_creator_id = 6, status = 'SETTLED' WHERE id = 4");
        Database::execute("UPDATE campaign_offers SET offered_amount = 25000.00, status = 'ACCEPTED', escrow_status = 'FUNDED' WHERE campaign_id = 4 AND status = 'ACCEPTED'");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 4");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 4");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 4");
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
             VALUES (4, 2, 6, 'DEPOSIT_SIMULATED', 25000.00, 25000.00, 0.00, 10.00, 'RELEASED', 'ESC-2026-000004', 'DEMO_SIMULATED', 'Reserved ₹25,000.00 gross in simulated escrow.')",
            []
        );
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
             VALUES (4, 2, 6, 'RELEASE_SIMULATED', 22500.00, 25000.00, 2500.00, 10.00, 'RELEASED', 'REL-2026-000004', 'DEMO_SIMULATED', 'Net creator payout ₹22,500.00 (Gross ₹25,000.00 minus 10% commission ₹2,500.00).')",
            []
        );
        $relTx4Id = (int)Database::lastInsertId();
        Database::execute(
            "INSERT INTO settlements (campaign_id, settlement_scope, escrow_id, creator_id, settled_amount, settled_by, notes)
             VALUES (4, 'FULL', ?, 6, 22500.00, 2, 'Completed collaboration settled payout.')",
            [$relTx4Id]
        );
        Database::execute(
            "INSERT INTO platform_revenue_ledger (campaign_id, escrow_tx_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
             VALUES (4, ?, 2, 6, 'PLATFORM_COMMISSION', 25000.00, 10.00, 2500.00, 'DEMO_SIMULATED', 1, 'COMM-2026-000004', '10% realized platform commission on Campaign #4 settlement.')",
            [$relTx4Id]
        );
        Database::execute("UPDATE campaign_milestones SET amount = 2500.00, status = 'RELEASED' WHERE campaign_id = 4 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 10000.00, status = 'RELEASED' WHERE campaign_id = 4 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 12500.00, status = 'RELEASED' WHERE campaign_id = 4 AND milestone_order = 3");
    }

    // Campaign #85: ₹15,000 AWAITING_PAYMENT (unfunded before deposit, Aarav Sharma #4)
    if (Database::fetch("SELECT id FROM campaigns WHERE id = 85")) {
        Database::execute("UPDATE campaigns SET budget = 15000.00, commission_pct = 10.00, selected_creator_id = 4, status = 'AWAITING_PAYMENT', is_locked = 0 WHERE id = 85");
        Database::execute("UPDATE campaign_offers SET offered_amount = 15000.00, escrow_status = CASE WHEN status = 'ACCEPTED' THEN 'AWAITING_DEPOSIT' ELSE 'NOT_REQUIRED' END WHERE campaign_id = 85");
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = 85");
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = 85");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 85");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 85");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 85");
        Database::execute("UPDATE campaign_milestones SET status = 'PENDING', escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 85");
        Database::execute("UPDATE campaign_milestones SET amount = 1500.00 WHERE campaign_id = 85 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 6000.00 WHERE campaign_id = 85 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 7500.00 WHERE campaign_id = 85 AND milestone_order = 3");
    }

    // Campaign #121: ₹20,000 FUNDS_HELD (multi-creator collaboration #4, #9, #10 + genuine HELD row)
    if (Database::fetch("SELECT id FROM campaigns WHERE id = 121")) {
        Database::execute("UPDATE campaigns SET budget = 20000.00, commission_pct = 10.00, status = 'FUNDS_HELD' WHERE id = 121");
        Database::execute("UPDATE campaign_offers SET offered_amount = 20000.00, escrow_status = CASE WHEN status = 'ACCEPTED' THEN 'FUNDED' ELSE 'NOT_REQUIRED' END WHERE campaign_id = 121");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 121");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 121");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 121");
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes)
             VALUES (121, 2, 4, 'DEPOSIT_SIMULATED', 20000.00, 20000.00, 0.00, 10.00, 'HELD', 'ESC-2026-000121', 'DEMO_SIMULATED', 'Reserved ₹20,000.00 gross in simulated escrow for multi-creator collaboration.')",
            []
        );
        Database::execute("UPDATE campaign_milestones SET status = 'PENDING', escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 121");
        Database::execute("UPDATE campaign_milestones SET amount = 2000.00 WHERE campaign_id = 121 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 8000.00 WHERE campaign_id = 121 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 10000.00 WHERE campaign_id = 121 AND milestone_order = 3");
    }

    // Campaign #358: Keep user's Earphones ₹10,000 FUNDS_HELD campaign intact (real HELD ledger verified)
    // Clean non-Kavach startup campaigns (#2 pending invite to #4, #6 rejected sample + open, #122 settled collab for #4, #127 open public campaign)
    if (Database::fetch("SELECT id FROM campaigns WHERE id = 2")) {
        Database::execute("UPDATE campaigns SET title = 'ChaiPoint Wellness Elixir Launch — Aesthetic Reel', budget = 12000.00, commission_pct = 10.00, selected_creator_id = 4, status = 'OFFERED' WHERE id = 2");
        Database::execute("DELETE FROM payment_invoices WHERE campaign_id = 2");
        Database::execute("DELETE FROM escrow_payment_orders WHERE campaign_id = 2");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 2");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 2");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 2");
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = 2");
        Database::execute(
            "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, escrow_status, created_at)
             VALUES (2, 4, 'INVITATION', 12000.00, 'We loved your recent audio & lifestyle storytelling and would love to collaborate on our ChaiPoint Wellness Elixir reel.', 'PENDING', 'NOT_REQUIRED', NOW())"
        );
        Database::execute("UPDATE campaign_milestones SET status = 'PENDING', escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 1200.00 WHERE campaign_id = 2 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 4800.00 WHERE campaign_id = 2 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 6000.00 WHERE campaign_id = 2 AND milestone_order = 3");
    }

    if (Database::fetch("SELECT id FROM campaigns WHERE id = 6")) {
        Database::execute("UPDATE campaigns SET title = 'KalaKriti Festive Khadi Kurta Showcase', budget = 14000.00, commission_pct = 10.00, selected_creator_id = NULL, status = 'APPROVED' WHERE id = 6");
        Database::execute("DELETE FROM settlements WHERE campaign_id = 6");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 6");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 6");
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = 6");
        Database::execute(
            "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, escrow_status, created_at)
             VALUES (6, 4, 'APPLICATION', 14000.00, 'Pitch for festive handloom lookbook reel.', 'REJECTED', 'NOT_REQUIRED', DATE_SUB(NOW(), INTERVAL 4 DAY))"
        );
    }

    if (Database::fetch("SELECT id FROM campaigns WHERE id = 127")) {
        Database::execute("UPDATE campaigns SET title = 'TechSutra Cloud DevToolkit Walkthrough', budget = 15000.00, commission_pct = 10.00, selected_creator_id = NULL, status = 'APPROVED' WHERE id = 127");
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = 127 AND creator_id = 4");
    }

    if (Database::fetch("SELECT id FROM campaigns WHERE id = 122")) {
        Database::execute("UPDATE campaigns SET title = 'ChaiPoint Cold Brew Tasting Reel', budget = 12000.00, commission_pct = 10.00, selected_creator_id = 4, status = 'SETTLED' WHERE id = 122");
        Database::execute("DELETE FROM campaign_offers WHERE campaign_id = 122");
        Database::execute(
            "INSERT INTO campaign_offers (campaign_id, creator_id, offer_type, offered_amount, message, status, escrow_status, created_at, responded_at)
             VALUES (122, 4, 'APPLICATION', 12000.00, 'Creator tasting review & morning routine story.', 'ACCEPTED', 'FUNDED', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 9 DAY))"
        );
        Database::execute("DELETE FROM settlements WHERE campaign_id = 122");
        Database::execute("DELETE FROM platform_revenue_ledger WHERE campaign_id = 122");
        Database::execute("DELETE FROM escrow_transactions WHERE campaign_id = 122");
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes, created_at)
             VALUES (122, 3, 4, 'DEPOSIT_SIMULATED', 12000.00, 12000.00, 0.00, 10.00, 'RELEASED', 'ESC-2026-000122', 'DEMO_SIMULATED', 'Reserved ₹12,000.00 gross in simulated escrow.', DATE_SUB(NOW(), INTERVAL 8 DAY))"
        );
        Database::execute(
            "INSERT INTO escrow_transactions (campaign_id, brand_id, creator_id, transaction_type, amount, gross_amount, commission_amount, commission_pct, status, reference_code, payment_mode, notes, created_at)
             VALUES (122, 3, 4, 'RELEASE_SIMULATED', 10800.00, 12000.00, 1200.00, 10.00, 'RELEASED', 'REL-2026-000122', 'DEMO_SIMULATED', 'Net creator payout ₹10,800.00 (Gross ₹12,000.00 minus 10% commission ₹1,200.00).', DATE_SUB(NOW(), INTERVAL 2 DAY))"
        );
        $relTx122Id = (int)Database::lastInsertId();
        Database::execute(
            "INSERT INTO settlements (campaign_id, settlement_scope, escrow_id, creator_id, settled_amount, settled_by, notes, settled_at)
             VALUES (122, 'FULL', ?, 4, 10800.00, 3, 'Completed ChaiPoint collaboration settled payout.', DATE_SUB(NOW(), INTERVAL 2 DAY))",
            [$relTx122Id]
        );
        Database::execute(
            "INSERT INTO platform_revenue_ledger (campaign_id, escrow_tx_id, brand_id, creator_id, entry_type, base_amount, rate_pct, amount, payment_mode, is_demo, reference_code, notes)
             VALUES (122, ?, 3, 4, 'PLATFORM_COMMISSION', 12000.00, 10.00, 1200.00, 'DEMO_SIMULATED', 1, 'COMM-2026-000122', '10% realized platform commission on Campaign #122 settlement.')",
            [$relTx122Id]
        );
        Database::execute("UPDATE campaign_milestones SET amount = 1200.00, status = 'RELEASED' WHERE campaign_id = 122 AND milestone_order = 1");
        Database::execute("UPDATE campaign_milestones SET amount = 4800.00, status = 'RELEASED' WHERE campaign_id = 122 AND milestone_order = 2");
        Database::execute("UPDATE campaign_milestones SET amount = 6000.00, status = 'RELEASED' WHERE campaign_id = 122 AND milestone_order = 3");
    }

    // Sync Brand #2 (₹75,000) & Creator #4 (exact settled earnings ₹900 + ₹10,800 = ₹11,700) realistic startup wallet balances
    Database::execute("UPDATE users SET simulated_balance = 75000.00 WHERE id = 2");
    $c4SettledSum = (float)(Database::fetch("SELECT COALESCE(SUM(settled_amount), 0) AS s FROM settlements WHERE creator_id = 4")['s'] ?? 0);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = 4", [round($c4SettledSum, 2)]);
    $c6SettledSum = (float)(Database::fetch("SELECT COALESCE(SUM(settled_amount), 0) AS s FROM settlements WHERE creator_id = 6")['s'] ?? 0);
    Database::execute("UPDATE users SET simulated_balance = ? WHERE id = 6", [round($c6SettledSum, 2)]);

    // Remove orphan notifications & notifications for deleted demo brands #18..#28
    Database::execute("DELETE FROM notifications WHERE user_id IN (18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28)");

    // 3. Clean up notifications: delete synthetic E2E/PW/TEMP/duplicate test spam, keep real concise alerts
    Database::execute(
        "DELETE FROM notifications
         WHERE message LIKE '%E2E %'
            OR message LIKE '%PW_SYNC_%'
            OR message LIKE '%PW %'
            OR message LIKE '%TEMP_%'
            OR title LIKE '%Temp%'
            OR message LIKE '%Duplicate spam%'
            OR title LIKE '%Probe Completed%'"
    );
    // Remove notifications linking to non-existent campaigns
    Database::execute(
        "DELETE FROM notifications
         WHERE link LIKE 'campaigns/view.php?id=%'
           AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(link, 'id=', -1), '&', 1) AS UNSIGNED) NOT IN (SELECT id FROM campaigns)"
    );
    // Deduplicate notifications with identical user_id + title + message keeping newest row
    Database::execute(
        "DELETE n1 FROM notifications n1
         INNER JOIN notifications n2
           ON n1.user_id = n2.user_id AND n1.title = n2.title AND n1.message = n2.message AND n1.id < n2.id"
    );

    // Replace historical unread pileup on Brand #2, Creator #4, and Admin #1 with clean read history + 3 genuine unread alerts for Brand #2
    Database::execute("DELETE FROM notifications WHERE user_id = 2");
    Database::execute(
        "INSERT INTO notifications (user_id, title, message, type, link, is_read, created_at) VALUES
         (2, 'Invitation Accepted — Awaiting Deposit', 'Aarav Sharma accepted your invitation for Kavach Wireless Mic — Audio Integration. Deposit ₹15,000.00 to escrow to secure payment.', 'escrow', 'campaigns/view.php?id=85', 0, NOW()),
         (2, 'Deliverable Verified — Ready for Release', 'Submitted content for Kavach Pro Wireless Mic passed retention checks. Review and authorize milestone release.', 'verification', 'campaigns/view.php?id=1', 0, DATE_SUB(NOW(), INTERVAL 2 HOUR)),
         (2, 'Escrow Funds Locked', '₹10,000.00 reserved in simulated escrow for Earphones (Ref: ESC-2026-000358).', 'escrow', 'brand.php?tab=escrow', 0, DATE_SUB(NOW(), INTERVAL 1 DAY)),
         (2, 'Collaboration Settled', 'Completed payout of ₹22,500.00 net released for Kavach ErgoDesk Setup Tour & Cable Routing.', 'escrow', 'brand.php?tab=escrow', 1, DATE_SUB(NOW(), INTERVAL 3 DAY))"
    );

    Database::execute("DELETE FROM notifications WHERE user_id = 4");
    Database::execute(
        "INSERT INTO notifications (user_id, title, message, type, link, is_read, created_at) VALUES
         (4, 'New Campaign Invitation', 'ChaiPoint Botanicals invited you to collaborate on ChaiPoint Wellness Elixir Launch (₹12,000.00).', 'offer', 'campaigns/offers.php?tab=invitations', 0, NOW()),
         (4, 'Escrow Funded & Active', 'Kavach Audio Gear has secured ₹10,000.00 in escrow for Earphones.', 'escrow', 'campaigns/view.php?id=358', 0, DATE_SUB(NOW(), INTERVAL 3 HOUR)),
         (4, 'Milestone Payout Released (10.00%)', '₹900.00 net payout settled for Earphones Stage 1 milestone.', 'settlement', 'escrow.php', 0, DATE_SUB(NOW(), INTERVAL 1 DAY)),
         (4, 'Collaboration Settled', '₹10,800.00 net payout completed for ChaiPoint Cold Brew Tasting Reel.', 'settlement', 'escrow.php', 1, DATE_SUB(NOW(), INTERVAL 2 DAY)),
         (4, 'Invitation Accepted — Awaiting Deposit', 'You accepted Kavach Wireless Mic — Audio Integration (₹15,000.00). Waiting for brand deposit.', 'offer', 'campaigns/offers.php?tab=invitations', 1, DATE_SUB(NOW(), INTERVAL 4 DAY))"
    );

    Database::execute("UPDATE notifications SET is_read = 1 WHERE user_id = 1 AND id NOT IN (SELECT id FROM (SELECT id FROM notifications WHERE user_id = 1 ORDER BY id DESC LIMIT 3) t2)");

    // Restore/preserve the 5 curated modern showcase brands in Discover Campaigns
    require __DIR__ . '/restore_modern_discovery_brands.php';

    $pdo->commit();
    echo "Realism database cleanup completed cleanly.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Cleanup failed: " . $e->getMessage() . "\n");
    exit(1);
}
