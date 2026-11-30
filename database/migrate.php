<?php
/**
 * database/migrate.php — applies pending SQL migrations to the local database.
 *
 * Schema is defined by the .sql files in database/migrations/, applied in
 * filename order. Every applied file is recorded in the `schema_migrations`
 * table, so re-running only applies what is new.
 *
 * Usage:
 *   php database/migrate.php              apply pending migrations
 *   php database/migrate.php --status     list applied / pending, run nothing
 *   php database/migrate.php --seed       apply pending, then (re)run seeds/
 *   php database/migrate.php --fresh      DROP the database, recreate, apply all
 *   php database/migrate.php --fresh --seed   full rebuild with sample data
 *
 * Credentials come from ../config.php (copy config.php.example first).
 */

$configPath = __DIR__ . '/../config.php';
if (!file_exists($configPath)) {
    fwrite(STDERR, "Missing config.php — copy config.php.example to config.php first.\n");
    exit(1);
}
require $configPath;

// The app's Clock (DEMO_TODAY / APP_TODAY): checked now, so a wrong date
// stops the run before any migration is applied. The seeds use it below.
require_once __DIR__ . '/../app/core/Clock.php';
try {
    \app\core\Clock::overriddenDate();
} catch (\RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$host   = defined('DB_HOST') ? DB_HOST : '127.0.0.1';
$user   = defined('DB_USER') ? DB_USER : 'root';
$pass   = defined('DB_PASS') ? DB_PASS : '';
$dbName = defined('DB_NAME') ? DB_NAME : 'staffsync_db';

$args   = array_slice($argv, 1);
$seed   = in_array('--seed', $args, true);
$status = in_array('--status', $args, true);
$fresh  = in_array('--fresh', $args, true);

try {
    $pdo = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to MySQL ({$user}@{$host}): {$e->getMessage()}\n");
    fwrite(STDERR, "Is MySQL running? For XAMPP: sudo /opt/lampp/lampp startmysql\n");
    exit(1);
}

$preservedUsers = [];
if ($fresh) {
    try {
        $pdo->exec("USE `$dbName`");
        $stmt = $pdo->query("SELECT * FROM staff");
        if ($stmt) {
            $preservedUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo "Preserved " . count($preservedUsers) . " staff row(s).\n";
        }
    } catch (PDOException $e) {
        // Ignore if db or table doesn't exist yet
    }

    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
    echo "Dropped database `$dbName`.\n";
}

$pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$dbName`");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS schema_migrations (
        filename   VARCHAR(255) PRIMARY KEY,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$applied = array_flip(
    $pdo->query("SELECT filename FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN)
);

$migrations = glob(__DIR__ . '/migrations/*.sql');
sort($migrations);

if ($status) {
    echo "\nMigrations (" . count($migrations) . "):\n";
    foreach ($migrations as $file) {
        $name = basename($file);
        echo (isset($applied[$name]) ? "  [x] " : "  [ ] ") . $name . "\n";
    }
    echo "\n";
    exit(0);
}

$ran = 0;
foreach ($migrations as $file) {
    $name = basename($file);
    if (isset($applied[$name])) {
        continue;
    }
    echo "  applying  $name ... ";
    try {
        $pdo->exec(file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (filename) VALUES (?)")->execute([$name]);
        echo "ok\n";
        $ran++;
    } catch (PDOException $e) {
        echo "FAILED\n";
        fwrite(STDERR, "    {$e->getMessage()}\n");
        exit(1);
    }
}
echo $ran ? "Applied $ran migration(s).\n" : "Nothing to migrate.\n";

if ($seed || $fresh) {
    // The seeds' dates (CURDATE(), NOW() - INTERVAL ...) follow the app's
    // Clock: with a demo or test date set (DEMO_TODAY / APP_TODAY), MariaDB's
    // session clock is moved to that date, so every seed sees the same
    // "today" the app will. The department's timezone first, as in
    // bootstrap.php and Database::init(), so the date can't slip at midnight.
    date_default_timezone_set('Asia/Colombo');
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    if (\app\core\Clock::isOverridden()) {
        $pdo->exec('SET timestamp = ' . \app\core\Clock::now()->format('U.u'));
        echo "\nSeeding with today = " . \app\core\Clock::today() . " (the app's Clock).";
    }

    $seeds = glob(__DIR__ . '/seeds/*.sql');
    sort($seeds);
    echo "\nSeeding (" . count($seeds) . "):\n";
    foreach ($seeds as $file) {
        echo "  seeding   " . basename($file) . " ... ";
        try {
            $pdo->exec(file_get_contents($file));
            echo "ok\n";
        } catch (PDOException $e) {
            echo "FAILED\n";
            fwrite(STDERR, "    {$e->getMessage()}\n");
            exit(1);
        }
    }
}

// NOTE (gap): this restore list predates migration 016 — it does not carry
// `phone` or `status` back over. A preserved `pending` user therefore comes
// back with status's column default ('active') and `role` forced to
// 'timetable_officer' below, silently bypassing the Coordinator approval
// step. Fine for this dev/demo reset tool, but worth fixing before relying
// on `--fresh` with real pending signups.
if ($fresh && !empty($preservedUsers)) {
    echo "\nRestoring preserved staff rows...\n";
    $pdo->exec("USE `$dbName`");
    $stmt = $pdo->prepare(
        "INSERT IGNORE INTO staff
            (code, email, password, name, role, academic_rank, position,
             department, designation, office, extension, bio, availability_status, created_at)
         VALUES
            (:code, :email, :password, :name, :role, :academic_rank, :position,
             :department, :designation, :office, :extension, :bio, :availability_status, :created_at)"
    );
    $restored = 0;
    foreach ($preservedUsers as $u) {
        try {
            $stmt->execute([
                'code' => $u['code'],
                'email' => $u['email'],
                'password' => $u['password'],
                'name' => $u['name'] ?? $u['code'],
                'role' => $u['role'] ?? 'timetable_officer',
                'academic_rank' => $u['academic_rank'] ?? null,
                'position' => $u['position'] ?? null,
                'department' => $u['department'] ?? null,
                'designation' => $u['designation'] ?? null,
                'office' => $u['office'] ?? null,
                'extension' => $u['extension'] ?? null,
                'bio' => $u['bio'] ?? null,
                'availability_status' => $u['availability_status'] ?? 'available',
                'created_at' => $u['created_at']
            ]);
            $restored++;
        } catch (PDOException $e) {
            // ignore
        }
    }
    echo "Restored $restored staff row(s).\n";
}

echo "\nDone.\n";
