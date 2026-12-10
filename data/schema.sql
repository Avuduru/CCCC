-- ============================================================
-- CCCC Database Schema — the full picture, for reading.
-- You don't need to run it: proxy.php creates and updates the tables itself from the
-- numbered files in data/migrations/ (on the first database use after each deploy).
-- Keep this file in step with them.
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ============================================================
-- Table 1: works
-- One row per unique work of art (anime, game, movie, etc.)
-- `id` is OUR work id: the work's identity, used in its public address
-- (/anime/1234-frieren-...). content_id + content_type is the source id it was first
-- rated under; every source id of a work is in work_sources.
-- A work is saved only when someone rates it.
-- ============================================================
CREATE TABLE IF NOT EXISTS works (
    id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    content_id            VARCHAR(255) NOT NULL,
    content_type          VARCHAR(20) NOT NULL,      -- anime manga movie tv game book manual (checked in proxy.php)
    title                 VARCHAR(500) NOT NULL,
    title_norm            VARCHAR(500) DEFAULT NULL, -- normTitle(title) in lib/works.php, for search
    poster_url            VARCHAR(1000) DEFAULT NULL,
    rater_count           INT UNSIGNED DEFAULT 0,     -- unique raters (not raw export count)
    created_at            DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_content (content_id, content_type),
    INDEX idx_content_type (content_type),
    INDEX idx_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Table 2: work_sources
-- Every source id we know for a work -> our work id. Changing a work's source
-- (RAWG -> IGDB) or merging duplicates adds rows here; the work's id and address stay.
-- (content_type, content_id) is the id exactly as the site sends it.
-- ============================================================
CREATE TABLE IF NOT EXISTS work_sources (
    content_type  VARCHAR(20)  NOT NULL,
    content_id    VARCHAR(255) NOT NULL,
    source        VARCHAR(20)  NOT NULL,   -- anilist kitsu mal tmdb rawg openlibrary manual
    work_id       INT UNSIGNED NOT NULL,
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (content_type, content_id),
    INDEX idx_work (work_id),
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Table 3: classifications
-- One row per person per work.
-- UNIQUE KEY (work_id, ip_hash) enforces "one vote per rater".
-- Re-exporting the same work from the same IP overwrites the row.
-- ============================================================
CREATE TABLE IF NOT EXISTS classifications (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_id         INT UNSIGNED NOT NULL,
    ip_hash         CHAR(64) NOT NULL,               -- HMAC-SHA256 of client IP, keyed with IP_HASH_SECRET (never stored raw)

    -- ── Mawjoodat ratings ────────────────────────────────────
    -- 0 = absent / not present
    -- 1 = red    (cannot skip, integral to content)
    -- 2 = orange (can skip, causes frequent interruptions)
    -- 3 = yellow (can skip easily, rare occurrences)
    kufr            TINYINT UNSIGNED DEFAULT 0,
    sex             TINYINT UNSIGNED DEFAULT 0,
    nudity          TINYINT UNSIGNED DEFAULT 0,
    vices           TINYINT UNSIGNED DEFAULT 0,
    magic           TINYINT UNSIGNED DEFAULT 0,
    lgbt            TINYINT UNSIGNED DEFAULT 0,
    gore            TINYINT UNSIGNED DEFAULT 0,
    addiction       TINYINT UNSIGNED DEFAULT 0,      -- game-only
    lootbox         TINYINT UNSIGNED DEFAULT 0,      -- game-only
    p2w             TINYINT UNSIGNED DEFAULT 0,      -- game-only

    -- ── Mustathniyat badges ───────────────────────────────────
    -- TRUE = this content is ABSENT (a positive quality)
    badge_nomusic       TINYINT(1) DEFAULT 0,
    badge_noprofanity   TINYINT(1) DEFAULT 0,
    badge_noaffairs     TINYINT(1) DEFAULT 0,

    -- ── Session metadata ──────────────────────────────────────
    classifier         VARCHAR(100) DEFAULT '',         -- watermark name entered by user
    classifier_rating  DECIMAL(4,2) DEFAULT NULL,       -- the classifier's own /10 score (optional)
    lang               CHAR(2)      DEFAULT NULL,        -- 'ar' or 'en' (which site the rating came from)
    custom_synopsis    TINYINT(1)   DEFAULT 0,          -- 1 = the classifier wrote their own synopsis
    synopsis           TEXT         DEFAULT NULL,        -- that synopsis (plain text; only when custom)
    guide_version      SMALLINT UNSIGNED DEFAULT NULL,   -- rating-guide version it was made under (GUIDE_VERSION in proxy.php; see the About page changelog)
    finished           ENUM('yes','ongoing','no') DEFAULT NULL,  -- "did you finish it?" (guide v3+; NULL = older rating, counts as finished)
    clean_confirmed    TINYINT(1)   DEFAULT 0,          -- 1 = an empty rating whose rater confirmed the work is free of every category
    orientation     ENUM('horizontal','vertical') DEFAULT 'horizontal',
    action          ENUM('export','copy','rate') DEFAULT 'export',

    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE,
    UNIQUE KEY uq_vote (work_id, ip_hash),           -- one vote per person per work
    INDEX idx_ip_recent (ip_hash, updated_at),       -- per-visitor rate limit
    INDEX idx_work_id (work_id),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Table 4: schema_migrations
-- Which data/migrations files have run (created by lib/db.php).
-- ============================================================
CREATE TABLE IF NOT EXISTS schema_migrations (
    version     INT UNSIGNED PRIMARY KEY,
    name        VARCHAR(200) NOT NULL,
    applied_at  DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Table 5: work_details
-- A work's details for its public page, fetched from its source and refreshed weekly
-- (lib/details.php; JSON). Image URLs only, never images.
-- ============================================================
CREATE TABLE IF NOT EXISTS work_details (
    work_id     INT UNSIGNED PRIMARY KEY,
    data        MEDIUMTEXT NOT NULL,
    fetched_at  DATETIME NOT NULL,
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- «تقدير آلي»: a starter rating written by an AI from published sources and checked by a second AI
-- (method: Docs/ai-ratings/METHOD.md, local). One row per work. Kept apart from classifications, so
-- it never changes visitors' counts or results. A work page shows it only until visitors have a
-- result of their own (lib/ai.php, lib/workpage.php); after that it folds into one line.
--   levels: 0 none · 1 core · 2 recurring · 3 passing (same numbers as classifications)
--   badges: 1 = the work is free of it
--   notes:  JSON {"<category>": {"ar": "…", "en": "…"}} — one short "warn a friend" line per level
CREATE TABLE IF NOT EXISTS ai_ratings (
    work_id             INT UNSIGNED PRIMARY KEY,
    kufr                TINYINT UNSIGNED DEFAULT 0,
    sex                 TINYINT UNSIGNED DEFAULT 0,
    nudity              TINYINT UNSIGNED DEFAULT 0,
    vices               TINYINT UNSIGNED DEFAULT 0,
    magic               TINYINT UNSIGNED DEFAULT 0,
    lgbt                TINYINT UNSIGNED DEFAULT 0,
    gore                TINYINT UNSIGNED DEFAULT 0,
    addiction           TINYINT UNSIGNED DEFAULT 0,
    lootbox             TINYINT UNSIGNED DEFAULT 0,
    p2w                 TINYINT UNSIGNED DEFAULT 0,
    badge_nomusic       TINYINT(1) DEFAULT 0,
    badge_noprofanity   TINYINT(1) DEFAULT 0,
    badge_noaffairs     TINYINT(1) DEFAULT 0,
    notes               TEXT DEFAULT NULL,
    guide_version       SMALLINT UNSIGNED NOT NULL,
    rated_at            DATE NOT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
