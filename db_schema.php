<?php
// ============================================================
// AUCTION HUB GROUP — db_schema.php
// Tables added in Oct 2026 create themselves on first use, so a git
// deploy needs no SQL step. Same definitions as ahg_admin_activity_log.sql
// and ahg_user_features.sql (kept for manual use) — change both together.
// Requires: config.php (already loaded before this file)
// ============================================================

const AHG_SCHEMA_TABLES = [
    // Buyer handover videos + photos of sold vehicles (home page, Sold page) — winner_stories.php
    'winner_stories' => "
        CREATE TABLE IF NOT EXISTS winner_stories (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            auction_id   INT           NULL,
            title        VARCHAR(200)  NOT NULL DEFAULT '',
            buyer_name   VARCHAR(100)  NULL,
            buyer_town   VARCHAR(100)  NULL,
            quote        VARCHAR(500)  NULL,
            video_path   VARCHAR(255)  NOT NULL DEFAULT '',
            poster_path  VARCHAR(255)  NULL,
            photos       TEXT          NULL,
            is_published TINYINT(1)    NOT NULL DEFAULT 1,
            sort_order   INT           NOT NULL DEFAULT 0,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ws_auction (auction_id),
            INDEX idx_ws_pub (is_published, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'admin_activity_log' => "
        CREATE TABLE IF NOT EXISTS admin_activity_log (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            admin_id    INT          NULL,
            admin_name  VARCHAR(150) NULL,
            action      VARCHAR(50)  NOT NULL,
            auction_id  INT          NULL,
            item_name   VARCHAR(255) NULL,
            details     TEXT         NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_aal_created (created_at),
            INDEX idx_aal_auction (auction_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'watchlist' => "
        CREATE TABLE IF NOT EXISTS watchlist (
            user_id     INT      NOT NULL,
            auction_id  INT      NOT NULL,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, auction_id),
            INDEX idx_watch_auction (auction_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'user_notifications' => "
        CREATE TABLE IF NOT EXISTS user_notifications (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            user_id     INT          NOT NULL,
            type        VARCHAR(30)  NOT NULL,
            auction_id  INT          NULL,
            title       VARCHAR(200) NOT NULL,
            message     VARCHAR(500) NULL,
            link        VARCHAR(255) NULL,
            is_read     TINYINT(1)   NOT NULL DEFAULT 0,
            dedupe_key  VARCHAR(100) NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_notif_dedupe (user_id, dedupe_key),
            INDEX idx_notif_user (user_id, is_read, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'user_email_prefs' => "
        CREATE TABLE IF NOT EXISTS user_email_prefs (
            user_id             INT         NOT NULL PRIMARY KEY,
            outbid_emails       TINYINT(1)  NOT NULL DEFAULT 1,
            watch_emails        TINYINT(1)  NOT NULL DEFAULT 1,
            saved_search_emails TINYINT(1)  NOT NULL DEFAULT 1,
            unsubscribe_token   CHAR(32)    NOT NULL,
            updated_at          DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_prefs_token (unsubscribe_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'saved_searches' => "
        CREATE TABLE IF NOT EXISTS saved_searches (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            user_id       INT          NOT NULL,
            label         VARCHAR(150) NOT NULL,
            filters       TEXT         NOT NULL,
            last_sent_at  DATETIME     NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_saved_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Admin → Stock Import: drafts from Facebook exports / branch uploads
    'stock_drafts' => "
        CREATE TABLE IF NOT EXISTS stock_drafts (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            source       VARCHAR(20)   NOT NULL,
            source_ref   VARCHAR(64)   NOT NULL,
            branch_id    INT           NULL,
            title        VARCHAR(255)  NOT NULL DEFAULT '',
            description  TEXT          NULL,
            year         INT           NULL,
            make_id      INT           NULL,
            mileage      INT           NULL,
            price        DECIMAL(12,2) NULL,
            photos       TEXT          NULL,
            posted_at    DATETIME      NULL,
            status       VARCHAR(12)   NOT NULL DEFAULT 'draft',
            auction_id   INT           NULL,
            created_by   INT           NULL,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_draft_source (source, source_ref),
            INDEX idx_draft_status (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Admin → New stock: saved dealer / branch stock links, re-read every night (cron_dealer_sync.php)
    'dealer_sources' => "
        CREATE TABLE IF NOT EXISTS dealer_sources (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            name         VARCHAR(120)  NOT NULL,
            branch_id    INT           NULL,
            link         VARCHAR(500)  NOT NULL,
            nightly      TINYINT(1)    NOT NULL DEFAULT 1,
            last_run_at  DATETIME      NULL,
            last_ok      TINYINT(1)    NULL,
            last_result  VARCHAR(255)  NULL,
            last_refs    MEDIUMTEXT    NULL,
            gone_refs    MEDIUMTEXT    NULL,
            created_by   INT           NULL,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Website enquiry forms (Contact page, vehicle pages) — leads_helper.php
    'enquiries' => "
        CREATE TABLE IF NOT EXISTS enquiries (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            type         VARCHAR(20)   NOT NULL DEFAULT 'general',
            name         VARCHAR(150)  NOT NULL,
            email        VARCHAR(190)  NULL,
            phone        VARCHAR(30)   NULL,
            auction_id   INT           NULL,
            message      TEXT          NULL,
            source_page  VARCHAR(255)  NULL,
            attribution  TEXT          NULL,
            status       VARCHAR(12)   NOT NULL DEFAULT 'new',
            ip           VARCHAR(45)   NULL,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_enq_created (created_at),
            INDEX idx_enq_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Admin → Leads: where each person is (one row per person, keyed e:email or p:last 9 digits)
    'lead_status' => "
        CREATE TABLE IF NOT EXISTS lead_status (
            lead_key     VARCHAR(200)  NOT NULL PRIMARY KEY,
            stage        VARCHAR(12)   NOT NULL DEFAULT 'new',
            outcome      VARCHAR(30)   NULL,
            note         TEXT          NULL,
            call_back_at DATE          NULL,
            emailed_at   DATETIME      NULL,
            called_at    DATETIME      NULL,
            calls        INT           NOT NULL DEFAULT 0,
            updated_by   VARCHAR(150)  NULL,
            updated_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_lead_stage (stage)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Every email the site sends: sent / failed / skipped (mail_engine.php → Admin → Email Settings)
    'email_log' => "
        CREATE TABLE IF NOT EXISTS email_log (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            kind         VARCHAR(40)   NOT NULL,
            recipient    VARCHAR(190)  NULL,
            subject      VARCHAR(255)  NULL,
            status       VARCHAR(10)   NOT NULL,
            reason       VARCHAR(255)  NULL,
            ref          VARCHAR(60)   NULL,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_el_created (created_at),
            INDEX idx_el_kind_ref (kind, ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Every email / WhatsApp sent to a lead from the Leads page
    'lead_messages' => "
        CREATE TABLE IF NOT EXISTS lead_messages (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            lead_key     VARCHAR(200)  NOT NULL,
            channel      VARCHAR(10)   NOT NULL,
            template     VARCHAR(40)   NULL,
            recipient    VARCHAR(190)  NULL,
            subject      VARCHAR(255)  NULL,
            ok           TINYINT(1)    NOT NULL DEFAULT 1,
            sent_by      VARCHAR(150)  NULL,
            created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_lm_lead (lead_key, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Enquiries and applications deleted from the admin (lead_cleanup_helper.php). No name, email
    // or phone: only what is needed to keep Google Ads / GA4 attribution and an audit trail.
    'lead_deletions' => "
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Finance applications and pre-auction (Buy Now) requests — finance_helper.php.
    // One row per application; the steps, quotation, documents and letters live in `details` (JSON).
    'client_applications' => "
        CREATE TABLE IF NOT EXISTS client_applications (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            kind          VARCHAR(12)   NOT NULL,
            token         CHAR(32)      NOT NULL,
            status        VARCHAR(24)   NOT NULL DEFAULT 'new',
            name          VARCHAR(150)  NOT NULL,
            email         VARCHAR(190)  NOT NULL,
            phone         VARCHAR(30)   NOT NULL,
            user_id       INT           NULL,
            auction_id    INT           NULL,
            vehicle       VARCHAR(255)  NULL,
            price         DECIMAL(12,2) NOT NULL DEFAULT 0,
            amount        DECIMAL(12,2) NOT NULL DEFAULT 0,
            percent       DECIMAL(5,2)  NULL,
            months        INT           NULL,
            buyer_code    VARCHAR(30)   NULL,
            details       MEDIUMTEXT    NULL,
            ip            VARCHAR(45)   NULL,
            created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ca_token (token),
            UNIQUE KEY uq_ca_code (buyer_code),
            INDEX idx_ca_kind_status (kind, status),
            INDEX idx_ca_email (email),
            INDEX idx_ca_auction (auction_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Client documents waiting for an admin to approve them before they are emailed (outbox_helper.php)
    'client_outbox' => "
        CREATE TABLE IF NOT EXISTS client_outbox (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            kind          VARCHAR(40)   NOT NULL,
            tag           VARCHAR(40)   NULL,
            app_id        INT           NULL,
            to_email      VARCHAR(190)  NOT NULL,
            to_name       VARCHAR(190)  NULL,
            extra         TEXT          NULL,
            subject       VARCHAR(255)  NOT NULL,
            title         VARCHAR(255)  NULL,
            body_inner    MEDIUMTEXT    NULL,
            body_html     MEDIUMTEXT    NOT NULL,
            alt_body      TEXT          NULL,
            status        VARCHAR(12)   NOT NULL DEFAULT 'pending',
            error         VARCHAR(255)  NULL,
            created_by    VARCHAR(150)  NULL,
            created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_by    VARCHAR(150)  NULL,
            decided_at    DATETIME      NULL,
            INDEX idx_ob_status (status),
            INDEX idx_ob_app (app_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Admin → Sourcing Leads: vehicles found for sale elsewhere (Facebook, Gumtree, a dealer).
    // A lead is someone to contact, never a listing: it can only become a stock draft once
    // there is a live signed mandate and a passed inspection (sourcing_helper.php → srcGate()).
    'sourcing_leads' => "
        CREATE TABLE IF NOT EXISTS sourcing_leads (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            source          VARCHAR(20)   NOT NULL DEFAULT 'facebook',
            source_url      VARCHAR(2000) NOT NULL,
            url_hash        CHAR(40)      NOT NULL,
            seller_name     VARCHAR(200)  NULL,
            seller_contact  VARCHAR(300)  NULL,
            vehicle_hint    VARCHAR(500)  NULL,
            notes           TEXT          NULL,
            contact_status  VARCHAR(12)   NOT NULL DEFAULT 'new',
            captured_by     INT           NULL,
            draft_id        INT           NULL,
            created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_src_url (url_hash),
            INDEX idx_src_status (contact_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'sourcing_mandates' => "
        CREATE TABLE IF NOT EXISTS sourcing_mandates (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            lead_id      INT          NOT NULL,
            mandate_ref  VARCHAR(200) NOT NULL,
            file_name    VARCHAR(120) NULL,
            signed_at    DATE         NOT NULL,
            expires_at   DATE         NULL,
            added_by     INT          NULL,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_srcm_lead (lead_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'sourcing_inspections' => "
        CREATE TABLE IF NOT EXISTS sourcing_inspections (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            lead_id       INT          NOT NULL,
            inspector     VARCHAR(200) NOT NULL,
            report_ref    VARCHAR(300) NOT NULL,
            passed        TINYINT(1)   NOT NULL,
            inspected_at  DATE         NOT NULL,
            notes         TEXT         NULL,
            added_by      INT          NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_srci_lead (lead_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

// Columns added to existing tables (table => [column => ALTER statement])
const AHG_SCHEMA_COLUMNS = [
    'auctions' => [
        // How a sale happened: online / live / floor / pre_auction / private
        'sale_channel' => "ALTER TABLE auctions ADD COLUMN sale_channel VARCHAR(20) NULL AFTER sold_date",
    ],
    'users' => [
        // Bidders registered by staff for floor/live auctions: no login, no emails
        'is_floor_bidder' => "ALTER TABLE users ADD COLUMN is_floor_bidder TINYINT(1) NOT NULL DEFAULT 0",
        // Which bank the client uses (asked on every client form)
        'bank_name' => "ALTER TABLE users ADD COLUMN bank_name VARCHAR(40) NULL",
    ],
    'stock_drafts' => [
        // Set when a draft was made from a sourcing lead: publishing re-checks the mandate and inspection
        'sourcing_lead_id' => "ALTER TABLE stock_drafts ADD COLUMN sourcing_lead_id INT NULL",
    ],
    'enquiries' => [
        'bank_name' => "ALTER TABLE enquiries ADD COLUMN bank_name VARCHAR(40) NULL AFTER phone",
    ],
    'user_email_prefs' => [
        // Reminders & tips (finish registration, first-bid nudge, review request) — mail_engine.php
        'tips_emails' => "ALTER TABLE user_email_prefs ADD COLUMN tips_emails TINYINT(1) NOT NULL DEFAULT 1 AFTER saved_search_emails",
    ],
];

/**
 * True when every table above exists, creating any that are missing.
 * Checked once per request; returns false (and logs why) if the database
 * user may not create tables — callers then skip the feature quietly.
 */
function ahgSchemaReady(): bool {
    global $pdo;
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $names = array_keys(AHG_SCHEMA_TABLES);
        $st = $pdo->prepare("
            SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (" . implode(',', array_fill(0, count($names), '?')) . ")
        ");
        $st->execute($names);
        $missing = array_diff($names, $st->fetchAll(PDO::FETCH_COLUMN));
        foreach ($missing as $table) {
            $pdo->exec(AHG_SCHEMA_TABLES[$table]);
            error_log("[AHG] db_schema: created table $table");
        }
        $cols = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        foreach (AHG_SCHEMA_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $alter) {
                $cols->execute([$table, $column]);
                if (!$cols->fetchColumn()) {
                    $pdo->exec($alter);
                    error_log("[AHG] db_schema: added column $table.$column");
                }
            }
        }
        $ready = true;
    } catch (PDOException $e) {
        error_log('[AHG] db_schema: ' . $e->getMessage());
        $ready = false;
    }
    return $ready;
}
