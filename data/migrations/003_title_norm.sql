-- A search-friendly copy of each title (normTitle() in lib/works.php): lower case, no Arabic
-- diacritics, أ/إ/آ -> ا, ة -> ه, ى -> ي ... so "إدمانيّات" finds "ادمانيات".
-- Filled for existing works by 004, and on every new work by proxy.php.
-- If normTitle() ever changes, add a migration that sets title_norm = NULL and fills it again.
ALTER TABLE works ADD COLUMN IF NOT EXISTS title_norm VARCHAR(500) DEFAULT NULL AFTER title;
