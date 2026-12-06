-- A work's details for its public page (cover URL, dates, episodes, synopsis…), fetched from its
-- source and refreshed weekly by lib/details.php. JSON, shape described there. Images are never
-- stored, only their URLs at the source. Kept in the database (not the temp dir) so a deploy
-- doesn't make every page fetch from the sources again.
CREATE TABLE IF NOT EXISTS work_details (
    work_id     INT UNSIGNED PRIMARY KEY,
    data        MEDIUMTEXT NOT NULL,
    fetched_at  DATETIME NOT NULL,
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
