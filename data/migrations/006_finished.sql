-- Guide v3: the tool asks "did you finish it?" before a card can be saved, and an empty rating needs
-- the rater to confirm the work is free of every category. lib/community.php uses both: only raters
-- who finished can say a category isn't in a work, or give the "free of" badges.
--   finished: 'yes' | 'ongoing' (caught up with a work still coming out) | 'no' | NULL (older ratings)
ALTER TABLE classifications
    ADD COLUMN IF NOT EXISTS finished ENUM('yes','ongoing','no') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS clean_confirmed TINYINT(1) DEFAULT 0;
