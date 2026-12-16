-- =====================================================================
-- CreatorTrust — Sponsorship Escrow & Content Verification Platform
-- Seed Data: Indian Brands, Creators, Campaigns, Offers, Logs, Escrow Ledger
-- Default Password for all demo accounts: password123
-- Standard bcrypt hash: $2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG
-- Currency: Indian Rupees (₹)
-- =====================================================================

INSERT INTO users (id, name, email, password_hash, role, handle, platform, bio, avatar_url, simulated_balance) VALUES
(1, 'CreatorTrust Security Admin', 'admin@creatortrust.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'admin', '@ct_admin', 'multi', 'Compliance, Risk and Escrow Operations Administrator at CreatorTrust India.', 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150', 1000000.00),
(2, 'Kavach Audio Gear', 'techpulse@brand.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'brand', '@kavachgear', 'multi', 'Premium studio microphones, wireless lavs and noise-canceling hardware for Indian creators. Based in Bengaluru.', 'https://images.unsplash.com/photo-1570295999919-56ceb5ecca61?w=150', 250000.00),
(3, 'ChaiPoint Botanicals', 'nexusclub@college.edu', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'brand', '@chaipoint_in', 'multi', 'Organic herbal chai blends, artisanal wellness infusions & eco-friendly flasks. Based in Gurugram.', 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?w=150', 120000.00),
(4, 'Aarav Sharma', 'sarah_creates@creator.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'creator', '@aarav_tech', 'youtube', 'Consumer tech reviews, audio gear testing & mechanical keyboard builds. 185K subscribers on YouTube. Based in Bengaluru.', 'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?w=150', 72000.00),
(5, 'Pooja Verma', 'alex_vlogs@creator.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'creator', '@pooja_vlogs', 'instagram', 'Short-form lifestyle, desk aesthetics and tech unboxing vlogger. 92K on IG, 310K on YouTube Shorts. Based in New Delhi.', 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150', 34500.00),
(6, 'Rohan Iyer', 'maya_code@creator.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'creator', '@rohan_codes', 'x', 'Open source software engineer, AI workflows & developer career roadmaps. 74K on X / LinkedIn. Based in Chennai.', 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150', 48000.00),
(7, 'TechSutra Labs', 'sponsor@techsutra.org', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'brand', '@techsutra_in', 'multi', 'Developer tooling, cloud monitoring, open source workshops & national student hackathons. Based in Hyderabad.', 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=150', 85000.00),
(8, 'KalaKriti Handlooms', 'support@kalakriti.in', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'brand', '@kalakriti_crafts', 'multi', 'Authentic handloom khadi apparel, sustainable fabrics & artisanal lifestyle craft products. Based in Jaipur.', 'https://images.unsplash.com/photo-1544717305-2782549b5136?w=150', 50000.00),
(9, 'Ananya Sen', 'ananya_sen@creator.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'creator', '@ananya_sen', 'instagram', 'Ethical fashion, sustainable lifestyle & artisanal textile curator. 110K on Instagram. Based in Mumbai.', 'https://images.unsplash.com/photo-1517841905240-472988babdf9?w=150', 28000.00),
(10, 'Vikram Deshmukh', 'vikram_fitness@creator.io', '$2y$10$p81lUd64WuHtljh2ogg27uv4dFL0K3OMzaalbzXjMxjGYNq6uGZOG', 'creator', '@vikram_fitness', 'youtube', 'Calisthenics athlete, workout nutrition & healthy lifestyle tips. 140K subscribers. Based in Pune.', 'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=150', 15000.00);

-- ---------------------------------------------------------------------
-- CAMPAIGNS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO campaigns (id, brand_id, title, description, budget, platform, deliverable_type, retention_hours, deadline, status, selected_creator_id) VALUES
(1, 2, 'Kavach Pro Wireless Mic — 60s Hindi Tech Review', 'Dedicated 60-second in-depth review highlighting noise cancellation, dual transmitter range, and USB-C connectivity. Must include affiliate link in description.', 45000.00, 'youtube', 'Dedicated Video Integration', 24, DATE_ADD(CURRENT_DATE, INTERVAL 14 DAY), 'VERIFYING', 4),
(2, 3, 'ChaiPoint Wellness Elixir Launch — Aesthetic Reel', '30-second aesthetic morning routine reel highlighting organic herbal ingredients and reusable thermal flask.', 22500.00, 'instagram', 'Instagram Reel (30s)', 24, DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY), 'FUNDS_HELD', 5),
(3, 7, 'TechSutra National Hackathon 2026 Promo Thread', 'Promote the annual national hackathon with a tech roadmap thread, open source tools showcase, and event registration link.', 18000.00, 'x', 'Thread / Sponsored Post', 24, DATE_ADD(CURRENT_DATE, INTERVAL 21 DAY), 'OFFERED', 6),
(4, 2, 'Kavach ErgoDesk Setup Tour & Cable Routing', 'Comprehensive desk setup tour integrating motorized standing desk, monitor arms, and studio acoustic foam.', 60000.00, 'youtube', 'Desk Setup Integration', 24, DATE_SUB(CURRENT_DATE, INTERVAL 3 DAY), 'READY_FOR_RELEASE', 4),
(5, 7, 'Campus Coders Open Source Bootcamp Sponsorship', 'Campus webinar sponsorship shoutout, code repo demo, and LinkedIn recap article.', 25000.00, 'linkedin', 'LinkedIn Article & Post', 24, DATE_SUB(CURRENT_DATE, INTERVAL 10 DAY), 'SETTLED', 6),
(6, 8, 'KalaKriti Festive Khadi Kurta Showcase', 'Short aesthetic styling reel showcasing handcrafted khadi kurtas and organic cotton breathable apparel.', 30000.00, 'instagram', 'Instagram Reel & Story Set', 24, DATE_ADD(CURRENT_DATE, INTERVAL 30 DAY), 'DRAFT', NULL);

-- ---------------------------------------------------------------------
-- CAMPAIGN OFFERS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO campaign_offers (id, campaign_id, creator_id, offered_amount, message, status, responded_at) VALUES
(1, 1, 4, 45000.00, 'Namaste Aarav! We love your in-depth audio reviews and want you to review our new Kavach Pro dual wireless lav mic.', 'ACCEPTED', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 2 DAY)),
(2, 2, 5, 22500.00, 'Pooja, your aesthetic morning reels align beautifully with our botanical wellness campaign!', 'ACCEPTED', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)),
(3, 3, 6, 18000.00, 'Rohan, your developer community would love the engineering challenges at TechSutra Hackathon 2026! We would appreciate a detailed launch thread.', 'PENDING', NULL),
(4, 4, 4, 60000.00, 'Second collaboration for Kavach ErgoDesk setup tour.', 'ACCEPTED', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 5 DAY)),
(5, 5, 6, 25000.00, 'Sponsorship package for Open Source Bootcamp.', 'ACCEPTED', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 12 DAY));

-- ---------------------------------------------------------------------
-- DELIVERABLES SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO deliverables (id, campaign_id, creator_id, content_url, canonical_url, platform, submitted_at, verification_due_at, current_check_count, required_check_count, status, notes) VALUES
(1, 1, 4, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 13 HOUR), DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 11 HOUR), 2, 3, 'VERIFYING', 'Published on main channel with pinned comment link.'),
(2, 4, 4, 'https://www.youtube.com/watch?v=jNQXAC9IVRw', 'https://www.youtube.com/watch?v=jNQXAC9IVRw', 'youtube', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 28 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 4 HOUR), 3, 3, 'VERIFIED', 'All 3 automated checks passed over 24 hours. Content verified publicly active.'),
(3, 5, 6, 'https://www.linkedin.com/posts/rohan_codes-opensource-bootcamp', 'https://www.linkedin.com/posts/rohan_codes-opensource-bootcamp', 'linkedin', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 11 DAY), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY), 3, 3, 'VERIFIED', 'Full 24-hour retention verified. Settlement completed.');

-- ---------------------------------------------------------------------
-- VERIFICATION LOGS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO verification_logs (id, campaign_id, deliverable_id, check_number, scheduled_at, executed_at, status, http_status_code, ip_resolved, response_time_ms, response_summary, error_details) VALUES
-- Campaign 1 (Currently Verifying, 2 checks passed, check 3 scheduled)
(1, 1, 1, 1, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 12 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 12 HOUR), 'VERIFIED', 200, '142.250.190.46', 240, 'HTTP 200 OK — Public page rendered successfully', NULL),
(2, 1, 1, 2, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 HOUR), 'VERIFIED', 200, '142.250.190.46', 195, 'HTTP 200 OK — Verified live metadata & canonical match', NULL),
(3, 1, 1, 3, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 11 HOUR), NULL, 'PENDING', NULL, NULL, NULL, 'Scheduled for Hour 24 retention verification', NULL),

-- Campaign 4 (Fully Verified - Hour 1, 12, 24 all successful)
(4, 4, 2, 1, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 27 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 27 HOUR), 'VERIFIED', 200, '142.250.190.78', 210, 'HTTP 200 OK — Initial check confirmed', NULL),
(5, 4, 2, 2, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 HOUR), 'VERIFIED', 200, '142.250.190.78', 225, 'HTTP 200 OK — Mid-interval check confirmed live', NULL),
(6, 4, 2, 3, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 4 HOUR), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 4 HOUR), 'VERIFIED', 200, '142.250.190.78', 190, 'HTTP 200 OK — 24-Hour retention criteria fully satisfied', NULL),

-- Campaign 5 (Settled verification historical logs)
(7, 5, 3, 1, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 11 DAY), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 11 DAY), 'VERIFIED', 200, '108.174.10.10', 310, 'HTTP 200 OK — Initial post active', NULL),
(8, 5, 3, 2, DATE_SUB(DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY), INTERVAL 12 HOUR), DATE_SUB(DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY), INTERVAL 12 HOUR), 'VERIFIED', 200, '108.174.10.10', 290, 'HTTP 200 OK — Midpoint check passed', NULL),
(9, 5, 3, 3, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY), DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY), 'VERIFIED', 200, '108.174.10.10', 305, 'HTTP 200 OK — Retention satisfied', NULL);

-- ---------------------------------------------------------------------
-- ESCROW TRANSACTIONS SEED DATA (Simulated Ledger in ₹ INR)
-- ---------------------------------------------------------------------
INSERT INTO escrow_transactions (id, campaign_id, brand_id, creator_id, transaction_type, amount, status, reference_code, notes) VALUES
(1, 1, 2, 4, 'DEPOSIT_SIMULATED', 45000.00, 'HELD', 'ESC-2026-001092', 'Simulated deposit locked for Kavach Pro Mic review'),
(2, 2, 3, 5, 'DEPOSIT_SIMULATED', 22500.00, 'HELD', 'ESC-2026-001093', 'Simulated deposit locked upon offer acceptance'),
(3, 4, 2, 4, 'DEPOSIT_SIMULATED', 60000.00, 'HELD', 'ESC-2026-001088', 'Simulated deposit held pending final retention check'),
(4, 5, 7, 6, 'DEPOSIT_SIMULATED', 25000.00, 'RELEASED', 'ESC-2026-001075', 'Simulated deposit held for Open Source Bootcamp'),
(5, 5, 7, 6, 'RELEASE_SIMULATED', 25000.00, 'RELEASED', 'REL-2026-000542', 'Simulated escrow release upon verified 24h retention');

-- ---------------------------------------------------------------------
-- SETTLEMENTS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO settlements (id, campaign_id, escrow_id, creator_id, settled_amount, settled_by, settled_at, notes) VALUES
(1, 5, 5, 6, 25000.00, 7, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 9 DAY), 'Settled by TechSutra Labs after verified LinkedIn post delivery.');

-- ---------------------------------------------------------------------
-- NOTIFICATIONS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO notifications (id, user_id, title, message, type, link, is_read) VALUES
(1, 4, 'Verification Check #2 Passed', 'Your submitted YouTube video for Kavach Pro Wireless Mic passed the 12-hour retention verification.', 'verification', 'campaigns/view.php?id=1', 0),
(2, 2, 'Campaign Ready for Release', 'Campaign "Kavach ErgoDesk Setup Tour & Cable Routing" has fulfilled its 24h retention. You can now release escrow.', 'escrow', 'campaigns/view.php?id=4', 0),
(3, 5, 'New Sponsorship Offer', 'ChaiPoint Botanicals invited you to collaborate on ChaiPoint Wellness Elixir Launch (₹22,500.00).', 'offer', 'campaigns/offers.php', 1),
(4, 6, 'Settlement Paid', 'Simulated settlement of ₹25,000.00 was released for Campus Coders Open Source Bootcamp Sponsorship.', 'settlement', 'escrow.php', 1),
(5, 1, 'Automated Verifier Run', 'Verification cron executed 3 checks with 100% success rate.', 'system', 'admin.php', 0);

-- ---------------------------------------------------------------------
-- DISPUTES SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO disputes (id, campaign_id, raised_by, against_user_id, reason, details, status, resolution_notes, resolved_by, resolved_at) VALUES
(1, 1, 2, 4, 'Clarification on coupon code pinning', 'Brand requested confirmation that the special launch coupon code was added to top pinned comment. Creator verified and pinned code.', 'RESOLVED_CREATOR', 'Admin verified link is active in pinned comment. Dispute amicably settled.', 1, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 6 HOUR));

-- ---------------------------------------------------------------------
-- AUDIT LOGS SEED DATA
-- ---------------------------------------------------------------------
INSERT INTO audit_logs (id, entity_type, entity_id, action, old_value, new_value, user_id, ip_address) VALUES
(1, 'campaign', 1, 'STATUS_CHANGE', 'ACCEPTED', 'FUNDS_HELD', 2, '127.0.0.1'),
(2, 'escrow', 1, 'SIMULATED_DEPOSIT', NULL, 'Amount: ₹45,000.00 | Ref: ESC-2026-001092', 2, '127.0.0.1'),
(3, 'deliverable', 1, 'URL_SUBMITTED', NULL, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 4, '127.0.0.1'),
(4, 'verification', 1, 'CHECK_EXECUTED', 'PENDING', 'VERIFIED (HTTP 200) - Hour 1', 1, 'SYSTEM_CLI'),
(5, 'verification', 2, 'CHECK_EXECUTED', 'PENDING', 'VERIFIED (HTTP 200) - Hour 12', 1, 'SYSTEM_CLI'),
(6, 'settlement', 5, 'ESCROW_RELEASED', NULL, '₹25,000.00 released to Rohan Iyer', 7, '127.0.0.1');
