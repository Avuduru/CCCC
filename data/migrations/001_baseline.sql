-- The database as it was before numbered migrations (2026-12). On the live database this
-- changes nothing; on an empty one it creates the two original tables. The columns and the
-- index at the end used to be added by proxy.php on the first rating save.

CREATE TABLE IF NOT EXISTS works (
    id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    content_id            VARCHAR(255) NOT NULL,
    content_type          ENUM('anime','manga','movie','tv','game','book','manual') NOT NULL,
    title                 VARCHAR(500) NOT NULL,
    poster_url            VARCHAR(1000) DEFAULT NULL,
    rater_count           INT UNSIGNED DEFAULT 0,
    created_at            DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_content (content_id, content_type),
    INDEX idx_content_type (content_type),
    INDEX idx_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS classifications (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_id         INT UNSIGNED NOT NULL,
    ip_hash         CHAR(64) NOT NULL,
    kufr            TINYINT UNSIGNED DEFAULT 0,
    sex             TINYINT UNSIGNED DEFAULT 0,
    nudity          TINYINT UNSIGNED DEFAULT 0,
    vices           TINYINT UNSIGNED DEFAULT 0,
    magic           TINYINT UNSIGNED DEFAULT 0,
    lgbt            TINYINT UNSIGNED DEFAULT 0,
    gore            TINYINT UNSIGNED DEFAULT 0,
    addiction       TINYINT UNSIGNED DEFAULT 0,
    lootbox         TINYINT UNSIGNED DEFAULT 0,
    p2w             TINYINT UNSIGNED DEFAULT 0,
    badge_nomusic       TINYINT(1) DEFAULT 0,
    badge_noprofanity   TINYINT(1) DEFAULT 0,
    badge_noaffairs     TINYINT(1) DEFAULT 0,
    classifier      VARCHAR(100) DEFAULT '',
    orientation     ENUM('horizontal','vertical') DEFAULT 'horizontal',
    action          ENUM('export','copy','rate') DEFAULT 'export',
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE,
    UNIQUE KEY uq_vote (work_id, ip_hash),
    INDEX idx_work_id (work_id),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE classifications
    ADD COLUMN IF NOT EXISTS classifier_rating DECIMAL(4,2) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS lang CHAR(2) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS custom_synopsis TINYINT(1) DEFAULT 0,
    ADD COLUMN IF NOT EXISTS synopsis TEXT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS guide_version SMALLINT UNSIGNED DEFAULT NULL;

CREATE INDEX IF NOT EXISTS idx_ip_recent ON classifications (ip_hash, updated_at);
