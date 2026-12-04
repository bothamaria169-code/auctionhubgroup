-- ============================================================
-- AUCTION HUB GROUP — ahg_lead_deletions.sql
-- Audit and attribution record for enquiries and applications
-- deleted in Admin → Leads and Admin → Finance & Pre-Auction.
-- Holds no name, email or phone. Keeps the source page and the
-- Google Ads / GA4 attribution of each deleted enquiry.
-- Safe to run more than once. NOT NEEDED on a normal deploy:
-- db_schema.php creates the table on first use. Keep it in step
-- with db_schema.php.
-- ============================================================

CREATE TABLE IF NOT EXISTS lead_deletions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    source          VARCHAR(20)   NOT NULL,
    source_id       INT           NOT NULL,
    lead_type       VARCHAR(20)   NULL,
    source_page     VARCHAR(255)  NULL,
    attribution     TEXT          NULL,
    lead_created_at DATETIME      NULL,
    deleted_by      VARCHAR(150)  NULL,
    deleted_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ld_source (source, source_id),
    INDEX idx_ld_created (lead_created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
