-- =====================================================================
-- CreatorTrust — Sponsorship Escrow & Content Verification Platform
-- Database Schema (MySQL 5.7+ / MariaDB 10.2+)
-- Normalized schema with foreign keys, indexes, and audit logging
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS wallet_transactions;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS creator_withdrawals;
DROP TABLE IF EXISTS user_bank_accounts;
DROP TABLE IF EXISTS disputes;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS settlements;
DROP TABLE IF EXISTS escrow_transactions;
DROP TABLE IF EXISTS verification_logs;
DROP TABLE IF EXISTS deliverables;
DROP TABLE IF EXISTS campaign_offers;
DROP TABLE IF EXISTS campaigns;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- 1. USERS TABLE
-- Roles: 'brand', 'creator', 'admin'
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('brand', 'creator', 'admin') NOT NULL DEFAULT 'creator',
    status ENUM('ACTIVE', 'SUSPENDED', 'FLAGGED') NOT NULL DEFAULT 'ACTIVE',
    account_verification_status ENUM('PENDING', 'VERIFIED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    verification_notes VARCHAR(255) NULL,
    verified_by INT UNSIGNED NULL,
    handle VARCHAR(100) NULL,
    platform ENUM('youtube', 'instagram', 'tiktok', 'x', 'linkedin', 'multi') DEFAULT 'multi',
    bio TEXT NULL,
    industry VARCHAR(120) NULL,
    website VARCHAR(255) NULL,
    contact_phone VARCHAR(40) NULL,
    social_links TEXT NULL,
    followers_count INT UNSIGNED NULL,
    engagement_rate DECIMAL(5, 2) NULL,
    niche VARCHAR(100) NULL,
    avatar_url VARCHAR(255) NULL,
    simulated_balance DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    theme_preference ENUM('light', 'dark') NOT NULL DEFAULT 'light',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_user_role (role),
    INDEX idx_user_status (status),
    INDEX idx_user_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. CAMPAIGNS TABLE
-- Lifecycle: PENDING_APPROVAL -> APPROVED -> OFFERED/ACCEPTED -> 
--            FUNDS_HELD -> CONTENT_SUBMITTED -> VERIFYING -> 
--            READY_FOR_RELEASE -> SETTLED (or REJECTED/CANCELLED)
-- ---------------------------------------------------------------------
CREATE TABLE campaigns (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    brand_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    product_name VARCHAR(150) NULL,
    description TEXT NOT NULL,
    requirements TEXT NULL,
    guidelines TEXT NULL,
    banner_url VARCHAR(255) NULL,
    admin_notes TEXT NULL,
    budget DECIMAL(10, 2) NOT NULL,
    commission_pct DECIMAL(5, 2) NOT NULL DEFAULT 10.00,
    refund_requested TINYINT(1) NOT NULL DEFAULT 0,
    refund_reason VARCHAR(255) NULL,
    refund_requested_at TIMESTAMP NULL,
    preferred_payment_method ENUM('SIMULATED_ESCROW','UPI_SIMULATED','BANK_TRANSFER_SIMULATED') NOT NULL DEFAULT 'SIMULATED_ESCROW',
    creators_required INT UNSIGNED NOT NULL DEFAULT 1,
    platform ENUM('youtube', 'instagram', 'tiktok', 'facebook', 'x', 'linkedin') NOT NULL,
    category VARCHAR(100) NOT NULL DEFAULT 'General',
    follower_range VARCHAR(50) NOT NULL DEFAULT 'Any',
    target_audience VARCHAR(255) NULL,
    min_followers VARCHAR(80) NULL,
    engagement_requirement VARCHAR(120) NULL,
    deliverable_type VARCHAR(100) NOT NULL COMMENT 'e.g. 60s Dedicated Reel, 30s Integration, Sponsored Post',
    retention_hours INT UNSIGNED NOT NULL DEFAULT 24 COMMENT 'Verification window duration in hours',
    retention_days INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Post retention period in days (7, 15, 30, 60, 90)',
    start_date DATE NULL,
    end_date DATE NULL,
    deadline DATE NOT NULL,
    status ENUM(
        'DRAFT',
        'PENDING_APPROVAL',
        'APPROVED',
        'AWAITING_PAYMENT',
        'REJECTED',
        'CHANGES_REQUESTED',
        'OFFERED',
        'ACCEPTED',
        'FUNDS_HELD',
        'CONTENT_SUBMITTED',
        'VERIFYING',
        'REVIEW_REQUIRED',
        'READY_FOR_RELEASE',
        'SETTLED',
        'CANCELLED'
    ) NOT NULL DEFAULT 'PENDING_APPROVAL',
    is_locked TINYINT(1) NOT NULL DEFAULT 0,
    locked_at TIMESTAMP NULL,
    locked_by INT UNSIGNED NULL,
    selected_creator_id INT UNSIGNED NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (selected_creator_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_campaign_status (status),
    INDEX idx_campaign_brand (brand_id),
    INDEX idx_campaign_creator (selected_creator_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. CAMPAIGN OFFERS / PARTICIPANTS TABLE
-- Tracks invitations and creator applications
-- ---------------------------------------------------------------------
CREATE TABLE campaign_offers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NOT NULL,
    offer_type ENUM('INVITATION', 'APPLICATION') NOT NULL DEFAULT 'INVITATION',
    offered_amount DECIMAL(10, 2) NOT NULL,
    message TEXT NULL,
    status ENUM('PENDING', 'ACCEPTED', 'DECLINED', 'REJECTED', 'EXPIRED') NOT NULL DEFAULT 'PENDING',
    escrow_status ENUM('NOT_REQUIRED', 'AWAITING_DEPOSIT', 'FUNDED', 'FAILED') NOT NULL DEFAULT 'NOT_REQUIRED',
    responded_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_campaign_creator (campaign_id, creator_id),
    INDEX idx_offer_status (status),
    INDEX idx_offer_type (offer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. DELIVERABLES TABLE
-- Stores submitted content URL, metadata, and validation state
-- ---------------------------------------------------------------------
CREATE TABLE deliverables (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    collaboration_id INT UNSIGNED NULL,
    creator_id INT UNSIGNED NOT NULL,
    content_url VARCHAR(500) NOT NULL,
    canonical_url VARCHAR(500) NULL,
    uploaded_media_file VARCHAR(255) NULL,
    uploaded_media_mime VARCHAR(64) NULL,
    platform ENUM('youtube', 'instagram', 'tiktok', 'facebook', 'x', 'linkedin') NOT NULL,
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    verification_due_at TIMESTAMP NULL,
    verification_completed_at TIMESTAMP NULL,
    current_check_count INT UNSIGNED NOT NULL DEFAULT 0,
    required_check_count INT UNSIGNED NOT NULL DEFAULT 3 COMMENT 'Hour 1, Hour 12, Hour 24',
    status ENUM('PENDING', 'VERIFYING', 'VERIFIED', 'FAILED', 'FLAGGED') NOT NULL DEFAULT 'PENDING',
    brand_review_status ENUM('PENDING', 'APPROVED', 'REJECTED', 'REVISION_REQUESTED') NOT NULL DEFAULT 'PENDING',
    brand_review_notes TEXT NULL,
    rejection_reason VARCHAR(160) NULL,
    reviewed_by INT UNSIGNED NULL,
    revision_history TEXT NULL,
    reviewed_at TIMESTAMP NULL,
    notes TEXT NULL,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_deliverable_campaign (campaign_id),
    INDEX idx_deliverable_collaboration (collaboration_id),
    INDEX idx_deliverable_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. VERIFICATION LOGS TABLE
-- Detailed audit of every HTTP check, headers, response code, and latency
-- ---------------------------------------------------------------------
CREATE TABLE verification_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    deliverable_id INT UNSIGNED NOT NULL,
    collaboration_id INT UNSIGNED NULL,
    check_number TINYINT UNSIGNED NOT NULL COMMENT '1 = Hour 1, 2 = Hour 12, 3 = Hour 24, etc.',
    scheduled_at TIMESTAMP NOT NULL,
    executed_at TIMESTAMP NULL,
    status ENUM('PENDING', 'VERIFIED', 'FAILED', 'INCONCLUSIVE') NOT NULL DEFAULT 'PENDING',
    http_status_code SMALLINT UNSIGNED NULL,
    ip_resolved VARCHAR(45) NULL COMMENT 'Resolved IPv4 or IPv6 address (checked for SSRF)',
    response_time_ms INT UNSIGNED NULL,
    response_summary VARCHAR(255) NULL,
    error_details TEXT NULL,
    raw_headers TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
    INDEX idx_verif_campaign (campaign_id),
    INDEX idx_verif_collaboration (collaboration_id),
    INDEX idx_verif_status (status),
    INDEX idx_verif_scheduled (scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. ESCROW TRANSACTIONS TABLE (Simulated Ledger)
-- Double-entry style simulated ledger tracking deposits, releases, refunds
-- ---------------------------------------------------------------------
CREATE TABLE escrow_transactions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    collaboration_id INT UNSIGNED NULL,
    brand_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NULL,
    milestone_id INT UNSIGNED NULL,
    transaction_type ENUM('PAYMENT_INITIATED', 'PAYMENT_FAILED', 'DEPOSIT_SIMULATED', 'RELEASE_SIMULATED', 'REFUND_SIMULATED') NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    gross_amount DECIMAL(10, 2) NULL,
    commission_amount DECIMAL(10, 2) NULL,
    commission_pct DECIMAL(5, 2) NULL,
    status ENUM('INITIATED', 'FAILED', 'HELD', 'RELEASED', 'REFUNDED') NOT NULL DEFAULT 'HELD',
    reference_code VARCHAR(64) NOT NULL UNIQUE,
    payment_mode VARCHAR(40) NULL,
    gateway_order_id VARCHAR(120) NULL,
    gateway_payment_id VARCHAR(120) NULL,
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_escrow_campaign (campaign_id),
    INDEX idx_escrow_collaboration (collaboration_id),
    INDEX idx_escrow_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6b. CAMPAIGN MILESTONES TABLE (3-Stage Payment Schedule)
-- Enforces 100% split across campaign stages without duplicate stage rows
-- ---------------------------------------------------------------------
CREATE TABLE campaign_milestones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    milestone_order TINYINT UNSIGNED NOT NULL,
    title VARCHAR(140) NOT NULL,
    condition_code ENUM('APPLICATION_APPROVED','CONTENT_APPROVED','RETENTION_COMPLETED','CUSTOM') NOT NULL DEFAULT 'CUSTOM',
    condition_label VARCHAR(255) NOT NULL,
    percentage DECIMAL(5, 2) NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    status ENUM('PENDING','ELIGIBLE','RELEASED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    escrow_tx_id INT UNSIGNED NULL,
    released_by INT UNSIGNED NULL,
    released_at TIMESTAMP NULL,
    expected_release_date DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (escrow_tx_id) REFERENCES escrow_transactions(id) ON DELETE SET NULL,
    FOREIGN KEY (released_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_camp_milestone_order (campaign_id, milestone_order),
    INDEX idx_ms_campaign_status (campaign_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. SETTLEMENTS TABLE
-- Records payouts released from escrow to creator (Full or Milestone)
-- ---------------------------------------------------------------------
CREATE TABLE settlements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    milestone_id INT UNSIGNED NULL,
    settlement_scope ENUM('FULL','MILESTONE') NOT NULL DEFAULT 'FULL',
    escrow_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NOT NULL,
    settled_amount DECIMAL(10, 2) NOT NULL,
    withdrawal_status ENUM('AVAILABLE', 'LOCKED') NOT NULL DEFAULT 'AVAILABLE',
    unlocked_at TIMESTAMP NULL,
    settled_by INT UNSIGNED NOT NULL COMMENT 'User ID of brand or admin who confirmed release',
    settled_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    notes TEXT NULL,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (escrow_id) REFERENCES escrow_transactions(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (settled_by) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_settlements_campaign (campaign_id),
    INDEX idx_settlements_creator_wstat (creator_id, withdrawal_status),
    UNIQUE KEY uniq_settlement_milestone (milestone_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7b. USER BANK ACCOUNTS TABLE (Simulated Linked Bank Accounts)
-- Sensitive account numbers are stored encrypted at rest; masked only in UI
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_bank_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    bank_name VARCHAR(120) NOT NULL,
    account_holder_name VARCHAR(120) NOT NULL,
    account_number_encrypted VARCHAR(255) NOT NULL,
    account_number_hash VARCHAR(64) NOT NULL,
    account_last4 VARCHAR(4) NOT NULL,
    account_masked VARCHAR(32) NOT NULL,
    ifsc_code VARCHAR(11) NOT NULL,
    registered_mobile VARCHAR(20) NOT NULL,
    account_type ENUM('SAVINGS', 'CURRENT') NOT NULL DEFAULT 'SAVINGS',
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    verification_status ENUM('SIMULATED_VERIFIED') NOT NULL DEFAULT 'SIMULATED_VERIFIED',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_uba_user_acct (user_id, account_number_hash),
    INDEX idx_uba_user (user_id),
    INDEX idx_uba_user_primary (user_id, is_primary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7c. CREATOR WITHDRAWALS TABLE
-- Tracks simulated creator withdrawals tied to released settlements/stages
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS creator_withdrawals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    creator_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NULL,
    settlement_id INT UNSIGNED NULL,
    milestone_id INT UNSIGNED NULL,
    bank_account_id INT UNSIGNED NULL,
    payment_stage VARCHAR(80) NOT NULL DEFAULT 'Wallet Payout',
    amount DECIMAL(12, 2) NOT NULL,
    reference_code VARCHAR(64) NOT NULL UNIQUE,
    idempotency_key VARCHAR(80) NULL,
    payout_method VARCHAR(40) NOT NULL DEFAULT 'SIMULATED_WALLET',
    bank_summary VARCHAR(160) NULL,
    status ENUM('PENDING', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'COMPLETED',
    notes VARCHAR(255) NULL,
    withdrawn_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
    FOREIGN KEY (settlement_id) REFERENCES settlements(id) ON DELETE SET NULL,
    FOREIGN KEY (milestone_id) REFERENCES campaign_milestones(id) ON DELETE SET NULL,
    FOREIGN KEY (bank_account_id) REFERENCES user_bank_accounts(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_cw_idempotency (idempotency_key),
    INDEX idx_cw_creator (creator_id),
    INDEX idx_cw_settlement (settlement_id),
    INDEX idx_cw_bank (bank_account_id),
    INDEX idx_cw_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7d. WALLET TRANSACTIONS TABLE (Unified Brand & Creator Wallet Ledger)
-- Records simulated top-ups, escrow holds/releases, payouts, refunds, withdrawals
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wallet_transactions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NULL,
    bank_account_id INT UNSIGNED NULL,
    related_escrow_tx_id INT UNSIGNED NULL,
    related_withdrawal_id INT UNSIGNED NULL,
    reference_code VARCHAR(64) NOT NULL UNIQUE,
    idempotency_key VARCHAR(96) NULL,
    transaction_type ENUM('MONEY_ADDED', 'ESCROW_HOLD', 'ESCROW_RELEASE', 'CREATOR_PAYMENT', 'BANK_WITHDRAWAL', 'REFUND') NOT NULL,
    direction ENUM('CREDIT', 'DEBIT') NOT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    balance_after DECIMAL(12, 2) NULL,
    payment_method VARCHAR(60) NOT NULL DEFAULT 'SIMULATED_WALLET',
    bank_masked VARCHAR(160) NULL,
    status ENUM('COMPLETED', 'PENDING', 'FAILED') NOT NULL DEFAULT 'COMPLETED',
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
    FOREIGN KEY (bank_account_id) REFERENCES user_bank_accounts(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_wt_idempotency (idempotency_key),
    INDEX idx_wt_user_created (user_id, created_at),
    INDEX idx_wt_type (transaction_type),
    INDEX idx_wt_status (status),
    INDEX idx_wt_bank (bank_account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. NOTIFICATIONS TABLE
-- In-app notifications for state changes, offers, verifications
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    type ENUM('offer', 'campaign', 'verification', 'escrow', 'settlement', 'system', 'dispute') NOT NULL DEFAULT 'system',
    link VARCHAR(255) NULL,
    related_campaign_id INT UNSIGNED NULL,
    related_invitation_id INT UNSIGNED NULL,
    event_key VARCHAR(120) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_notif_user_event (user_id, event_key),
    INDEX idx_notif_user_unread (user_id, is_read),
    INDEX idx_notif_campaign (related_campaign_id),
    INDEX idx_notif_invitation (related_invitation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. DISPUTES TABLE
-- Tracks dispute cases between brands and creators for admin mediation
-- ---------------------------------------------------------------------
CREATE TABLE disputes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    deliverable_id INT UNSIGNED NULL,
    raised_by INT UNSIGNED NOT NULL,
    against_user_id INT UNSIGNED NOT NULL,
    reason VARCHAR(255) NOT NULL,
    details TEXT NOT NULL,
    evidence_file VARCHAR(255) NULL,
    status ENUM('OPEN', 'UNDER_REVIEW', 'RESOLVED_CREATOR', 'RESOLVED_BRAND', 'DISMISSED') NOT NULL DEFAULT 'OPEN',
    resolution_notes TEXT NULL,
    resolved_by INT UNSIGNED NULL,
    resolved_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (raised_by) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (against_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_dispute_status (status),
    INDEX idx_dispute_campaign (campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. AUDIT LOGS TABLE
-- Immutable security audit log tracking critical platform operations
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type ENUM('campaign', 'escrow', 'deliverable', 'verification', 'settlement', 'user', 'system', 'offer', 'dispute') NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    action VARCHAR(100) NOT NULL,
    old_value TEXT NULL,
    new_value TEXT NULL,
    user_id INT UNSIGNED NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. LINK VERIFICATIONS, CONTENT SNAPSHOTS & VERIFICATION JOBS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS link_verifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    deliverable_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NOT NULL,
    platform VARCHAR(40) NOT NULL,
    submitted_url VARCHAR(500) NOT NULL,
    final_url VARCHAR(500) NULL,
    link_status ENUM('VERIFIED','INVALID_LINK','INACCESSIBLE','PENDING','FAILED') NOT NULL DEFAULT 'PENDING',
    http_status_code SMALLINT UNSIGNED NULL,
    ip_resolved VARCHAR(45) NULL,
    latency_ms INT UNSIGNED NULL,
    verification_source ENUM('AUTO_SUBMIT','MANUAL_RECHECK','CRON_WORKER','SYSTEM_PROBE') NOT NULL DEFAULT 'AUTO_SUBMIT',
    summary VARCHAR(255) NULL,
    error_details TEXT NULL,
    checked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_lv_deliv (deliverable_id),
    INDEX idx_lv_camp (campaign_id),
    INDEX idx_lv_status (link_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS content_snapshots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    deliverable_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NOT NULL,
    verification_log_id INT UNSIGNED NULL,
    checkpoint_label VARCHAR(80) NOT NULL DEFAULT 'Initial Submission',
    check_number TINYINT UNSIGNED NOT NULL DEFAULT 1,
    capture_source ENUM('PLAYWRIGHT_AUTO','MANUAL_FALLBACK','SYSTEM_PROBE') NOT NULL DEFAULT 'PLAYWRIGHT_AUTO',
    capture_status ENUM('CAPTURED','CAPTURE_UNAVAILABLE','FAILED') NOT NULL DEFAULT 'CAPTURE_UNAVAILABLE',
    failure_reason VARCHAR(255) NULL,
    file_path VARCHAR(255) NULL,
    file_name VARCHAR(160) NULL,
    file_size INT UNSIGNED NULL,
    mime_type VARCHAR(64) NULL,
    event_key VARCHAR(120) NULL,
    page_title VARCHAR(255) NULL,
    final_url VARCHAR(500) NULL,
    http_status_code SMALLINT UNSIGNED NULL,
    visual_hash VARCHAR(64) NULL,
    baseline_snapshot_id INT UNSIGNED NULL,
    similarity_pct DECIMAL(5, 2) NULL,
    comparison_status ENUM('BASELINE', 'MATCHED', 'MINOR_CHANGE', 'VISUALLY_MODIFIED', 'UNAVAILABLE') NULL DEFAULT NULL,
    comparison_notes VARCHAR(255) NULL,
    captured_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (verification_log_id) REFERENCES verification_logs(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_snapshot_event (deliverable_id, event_key),
    INDEX idx_cs_camp (campaign_id),
    INDEX idx_cs_status (capture_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS verification_jobs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    deliverable_id INT UNSIGNED NOT NULL,
    job_type ENUM('INITIAL_VERIFY','RETENTION_RECHECK','SCREENSHOT_CAPTURE') NOT NULL DEFAULT 'INITIAL_VERIFY',
    status ENUM('PENDING','RUNNING','COMPLETED','UNAVAILABLE','FAILED') NOT NULL DEFAULT 'PENDING',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    result_summary VARCHAR(255) NULL,
    scheduled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at TIMESTAMP NULL,
    completed_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (deliverable_id) REFERENCES deliverables(id) ON DELETE CASCADE,
    INDEX idx_vj_status_sched (status, scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. ESCROW PAYMENT ORDERS TABLE (Razorpay Test Mode / Demo Mode)
-- Tracks collaboration payment initiation, gateway verification & failures
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS escrow_payment_orders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    brand_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NULL,
    amount DECIMAL(10, 2) NOT NULL,
    base_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    platform_fee_pct DECIMAL(5, 2) NOT NULL DEFAULT 5.00,
    platform_fee_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    gst_rate_pct DECIMAL(5, 2) NOT NULL DEFAULT 18.00,
    gst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    total_payable_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(10) NOT NULL DEFAULT 'INR',
    gateway ENUM('RAZORPAY_TEST', 'DEMO_SIMULATED') NOT NULL DEFAULT 'DEMO_SIMULATED',
    payment_method VARCHAR(60) NOT NULL DEFAULT 'DEMO_PAYMENT',
    gateway_order_id VARCHAR(120) NULL,
    gateway_payment_id VARCHAR(120) NULL,
    gateway_signature VARCHAR(255) NULL,
    order_token VARCHAR(96) NOT NULL UNIQUE,
    tx_reference VARCHAR(64) NOT NULL UNIQUE,
    invoice_number VARCHAR(64) NULL,
    status ENUM('INITIATED', 'SUCCESS', 'FAILED') NOT NULL DEFAULT 'INITIATED',
    failure_reason VARCHAR(255) NULL,
    verified_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_epo_camp_status (campaign_id, status),
    INDEX idx_epo_brand (brand_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. PLATFORM SETTINGS TABLE (Configurable Tax & Commission Rates)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS platform_settings (
    setting_key VARCHAR(64) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL,
    description VARCHAR(255) NULL,
    updated_by INT UNSIGNED NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. PLATFORM REVENUE & GST LEDGER TABLE
-- Separate financial entries for platform commission, GST & reversals
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS platform_revenue_ledger (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    payment_order_id INT UNSIGNED NULL,
    milestone_id INT UNSIGNED NULL,
    escrow_tx_id INT UNSIGNED NULL,
    brand_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NULL,
    entry_type ENUM('PLATFORM_COMMISSION', 'GST_COLLECTED', 'COMMISSION_REVERSED', 'GST_REVERSED') NOT NULL,
    base_amount DECIMAL(10, 2) NOT NULL,
    rate_pct DECIMAL(5, 2) NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    payment_mode VARCHAR(32) NOT NULL DEFAULT 'DEMO_SIMULATED',
    is_demo TINYINT(1) NOT NULL DEFAULT 1,
    reference_code VARCHAR(64) NOT NULL,
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (payment_order_id) REFERENCES escrow_payment_orders(id) ON DELETE SET NULL,
    FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_prl_order_type (payment_order_id, entry_type),
    UNIQUE KEY uniq_prl_milestone_type (milestone_id, entry_type),
    UNIQUE KEY uniq_prl_reference (reference_code),
    INDEX idx_prl_type_date (entry_type, created_at),
    INDEX idx_prl_camp (campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 15. PAYMENT INVOICES TABLE
-- Stores itemized collaboration + platform fee + GST receipts
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS payment_invoices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(64) NOT NULL UNIQUE,
    campaign_id INT UNSIGNED NOT NULL,
    payment_order_id INT UNSIGNED NULL UNIQUE,
    brand_id INT UNSIGNED NOT NULL,
    creator_id INT UNSIGNED NULL,
    collaboration_amount DECIMAL(10, 2) NOT NULL,
    platform_fee_pct DECIMAL(5, 2) NOT NULL,
    platform_fee_amount DECIMAL(10, 2) NOT NULL,
    gst_rate_pct DECIMAL(5, 2) NOT NULL,
    gst_amount DECIMAL(10, 2) NOT NULL,
    total_payable_amount DECIMAL(10, 2) NOT NULL,
    payment_mode ENUM('RAZORPAY_TEST', 'DEMO_SIMULATED') NOT NULL DEFAULT 'DEMO_SIMULATED',
    is_demo TINYINT(1) NOT NULL DEFAULT 1,
    tax_disclaimer VARCHAR(255) NOT NULL,
    status ENUM('PAID', 'REFUNDED') NOT NULL DEFAULT 'PAID',
    issued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (payment_order_id) REFERENCES escrow_payment_orders(id) ON DELETE SET NULL,
    FOREIGN KEY (brand_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (creator_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_pi_camp (campaign_id),
    INDEX idx_pi_brand (brand_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 16. ADMIN REPORTS TABLE (Campaign & Brand Governance Reports)
-- Separates administrator issue reporting from direct suspension/deletion
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_reports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type ENUM('campaign', 'brand') NOT NULL,
    campaign_id INT UNSIGNED NULL,
    brand_user_id INT UNSIGNED NULL,
    reported_by_admin_id INT UNSIGNED NOT NULL,
    reason VARCHAR(140) NOT NULL,
    explanation TEXT NULL,
    evidence_file VARCHAR(255) NULL,
    review_status ENUM('OPEN', 'UNDER_REVIEW', 'RESOLVED', 'DISMISSED') NOT NULL DEFAULT 'OPEN',
    admin_resolution_notes TEXT NULL,
    reviewed_by_admin_id INT UNSIGNED NULL,
    reviewed_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (brand_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (reported_by_admin_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by_admin_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_adm_rep_entity (entity_type, campaign_id, brand_user_id),
    INDEX idx_adm_rep_status (review_status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
