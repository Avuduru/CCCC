-- Our own work ids (platform plan, step 2). works.id is the work's identity and will be in
-- its public address (/anime/1234-frieren-...). work_sources maps every source id we know to
-- that work, so switching a source (RAWG -> IGDB) or merging duplicates (the same show in TMDB
-- and AniList) never changes an address.
--
-- A source id is (content_type, content_id), exactly as the site sends it: ids are only unique
-- within a type (Kitsu anime 1 and Kitsu manga 1 are different works, so are TMDB movie 1 and
-- tv 1). `source` names whose id it is (anilist, kitsu, mal, tmdb, rawg, openlibrary, manual),
-- for credits; workSourceName() in lib/works.php must give the same answer as the CASE below.

-- New media types (webtoons, comics...) shouldn't need a database change; proxy.php checks the list.
ALTER TABLE works MODIFY content_type VARCHAR(20) NOT NULL;

CREATE TABLE IF NOT EXISTS work_sources (
    content_type  VARCHAR(20)  NOT NULL,
    content_id    VARCHAR(255) NOT NULL,
    source        VARCHAR(20)  NOT NULL,
    work_id       INT UNSIGNED NOT NULL,
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (content_type, content_id),
    INDEX idx_work (work_id),
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every existing work's own id (anime/manga ids without a prefix are old MyAnimeList ids)
INSERT IGNORE INTO work_sources (content_type, content_id, source, work_id, created_at)
SELECT content_type, content_id,
       CASE
           WHEN content_type IN ('anime', 'manga') AND content_id REGEXP '^(anilist|kitsu|mal):'
               THEN SUBSTRING_INDEX(content_id, ':', 1)
           WHEN content_type IN ('anime', 'manga') THEN 'mal'
           WHEN content_type IN ('movie', 'tv') THEN 'tmdb'
           WHEN content_type = 'game' THEN 'rawg'
           WHEN content_type = 'book' THEN 'openlibrary'
           ELSE 'manual'
       END,
       id, created_at
FROM works;
