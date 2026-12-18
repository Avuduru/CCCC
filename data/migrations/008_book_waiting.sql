-- Books someone rated that no book source had when they looked: entered by hand from the book search
-- ("add it yourself"), so the work is saved as a manual one. Once a day a few of them are looked up
-- again (lib/books.php, bookWaitRun):
--   found for sure (the link they pasted, or a single exact title match) -> the work becomes a normal
--   book with that source id (status 'linked');
--   a likely match that isn't certain -> 'unsure', with the candidate, for the owner to confirm:
--   set status to 'confirm' (link it) or 'reject' (keep waiting, never offer that candidate again);
--   the owner answers on the home dashboard (proxy.php type=book_check, locked by OWNER_KEY);
--   confirmed, but that book already has its own work (rated under its real id) -> 'duplicate': the
--   same book on two works, left for a later merge (ratings are never moved or deleted here);
--   nothing yet -> tried again later, less often each time; 'gave_up' after BOOK_WAIT_TRIES tries.
CREATE TABLE IF NOT EXISTS book_waiting (
    work_id          INT UNSIGNED NOT NULL PRIMARY KEY,
    title            VARCHAR(500) NOT NULL,
    link             VARCHAR(1000) NULL,
    status           VARCHAR(12)  NOT NULL DEFAULT 'waiting',   -- waiting | unsure | confirm | reject | linked | duplicate | gave_up
    candidate        VARCHAR(255) NULL,                         -- unsure/confirm: the source id we think it is
    candidate_title  VARCHAR(500) NULL,
    candidate_author VARCHAR(300) NULL,
    rejected         TEXT NULL,                                 -- source ids the owner said it isn't (space-separated)
    tries            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_try         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_due (status, next_try),
    FOREIGN KEY (work_id) REFERENCES works(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
