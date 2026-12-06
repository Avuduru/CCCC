<?php
// Database connection + numbered migrations. Included by proxy.php; never served (Caddyfile
// blocks /lib).

/**
 * Simple .env loader
 */
function loadEnv($path)
{
    if (!file_exists($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0)
            continue;

        list($name, $value) = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);

        if (!array_key_exists($name, $_SERVER) && !array_key_exists($name, $_ENV)) {
            putenv(sprintf('%s=%s', $name, $value));
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

/**
 * Connect to MySQL/MariaDB using credentials from the environment, and bring the schema up to
 * date (runMigrations). Returns a PDO instance, or null if the DB isn't configured or reachable.
 */
function getDB()
{
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $pdo = connectDB();
    if ($pdo) runMigrations($pdo);
    return $pdo;
}

function connectDB()
{
    $host = getenv('DB_HOST') ?: '';
    $name = getenv('DB_NAME') ?: '';
    $user = getenv('DB_USER') ?: '';
    $pass = getenv('DB_PASS') ?: '';

    if (!$host || !$name || !$user) {
        return null; // DB not configured — fall back gracefully
    }

    try {
        $port = '3306';
        if (strpos($host, ':') !== false) {
            [$host, $port] = explode(':', $host, 2);
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        $opts = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];
        // Encrypt the connection. CranL's DB certificate is self-signed and regenerated, so it
        // can't be verified or pinned: this protects against eavesdropping, not impersonation.
        // DB_TLS: "prefer" (default) falls back to plain if TLS fails, "require" never does,
        // "off" skips TLS (local dev DBs without it).
        $tls = strtolower(getenv('DB_TLS') ?: 'prefer');
        if ($tls !== 'off') {
            $tlsOpts = $opts + [
                PDO::MYSQL_ATTR_SSL_CA                 => '',
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
            ];
            try {
                return new PDO($dsn, $user, $pass, $tlsOpts);
            } catch (PDOException $e) {
                if ($tls === 'require') throw $e;
                error_log('CCCC DB TLS failed, using a plain connection: ' . $e->getMessage());
            }
        }
        return new PDO($dsn, $user, $pass, $opts);
    } catch (PDOException $e) {
        // Log to error_log but never expose credentials to the client
        error_log('CCCC DB connection failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Numbered migrations: data/migrations/NNN_name.sql (statements separated by ";" at a line end)
 * or NNN_name.php (returns function (PDO $pdo)). Each runs once, in order; schema_migrations
 * records which ran. Write them so running one twice is harmless (IF NOT EXISTS, INSERT IGNORE):
 * MariaDB can't roll back table changes, so a migration that fails halfway is simply run again.
 *
 * Runs on the first database use after each deploy (a deploy empties the temp dir that holds the
 * "done" flag), under a database lock so two requests never run them at once. A failure is logged
 * and retried after 10 minutes; the site keeps working on the old schema meanwhile.
 * Returns true when the schema is up to date.
 */
function migrationFiles()
{
    $files = [];
    foreach (glob(__DIR__ . '/../data/migrations/[0-9][0-9][0-9]_*') ?: [] as $f) {
        if (preg_match('/^(\d{3})_[a-z0-9_]+\.(sql|php)$/', basename($f), $m)) $files[(int)$m[1]] = $f;
    }
    ksort($files);
    return $files;
}

function sqlStatements($sql)
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', preg_split('/;\s*(?:\n|$)/', $sql)), 'strlen'));
}

function runMigrations(PDO $pdo)
{
    $files = migrationFiles();
    if (!$files) return true;
    $flag = sys_get_temp_dir() . '/cccc-schema-' . max(array_keys($files)) . '-'
          . substr(md5((getenv('DB_HOST') ?: '') . '|' . (getenv('DB_NAME') ?: '')), 0, 12);
    if (is_file($flag)) return true;
    if (is_file("$flag.failed") && filemtime("$flag.failed") > time() - 600) return false;

    $locked = false;
    try {
        $locked = (int)$pdo->query("SELECT GET_LOCK('cccc_migrations', 5)")->fetchColumn() === 1;
        if (!$locked) return false;   // another request is running them; it'll finish the job
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
                        version     INT UNSIGNED PRIMARY KEY,
                        name        VARCHAR(200) NOT NULL,
                        applied_at  DATETIME DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = array_flip(array_map('intval', $pdo->query("SELECT version FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($files as $version => $file) {
            if (isset($done[$version])) continue;
            if (str_ends_with($file, '.php')) {
                $run = require $file;
                $run($pdo);
            } else {
                foreach (sqlStatements(file_get_contents($file)) as $stmt) $pdo->exec($stmt);
            }
            $pdo->prepare("INSERT INTO schema_migrations (version, name) VALUES (?, ?)")->execute([$version, basename($file)]);
            error_log('CCCC migration applied: ' . basename($file));
        }
        @touch($flag);
        @unlink("$flag.failed");
        return true;
    } catch (Throwable $e) {
        error_log('CCCC migration failed (site continues on the old schema): ' . $e->getMessage());
        @touch("$flag.failed");
        return false;
    } finally {
        if ($locked) {
            try { $pdo->query("SELECT RELEASE_LOCK('cccc_migrations')")->fetchColumn(); } catch (Throwable $e) {}
        }
    }
}

/** The latest migration applied to the database (for stats), or null. */
function schemaVersion(PDO $pdo)
{
    try {
        $v = $pdo->query("SELECT MAX(version) FROM schema_migrations")->fetchColumn();
        return $v === null ? null : (int)$v;
    } catch (PDOException $e) {
        return null;
    }
}
