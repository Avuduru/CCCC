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
