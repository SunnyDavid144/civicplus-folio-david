<?php

/**
 * Migration runner.
 * Usage: php scripts/migrate.php
 *
 * Connects to the SQLite DB, ensures the migrations tracking table exists,
 * then runs any .sql files in migrations/ that haven't been executed yet,
 * in alphabetical order.
 */

$dbPath     = __DIR__ . '/../db.sqlite';
$migrationsDir = __DIR__ . '/../migrations';

// Connect
$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('PRAGMA foreign_keys = ON');

// Bootstrap the migrations tracking table if it doesn't exist yet.
// We do this by running the first migration file directly rather than
// assuming the table is already there.
$bootstrapFile = $migrationsDir . '/001_create_migrations_table.sql';
if (!file_exists($bootstrapFile)) {
    fwrite(STDERR, "Error: missing {$bootstrapFile}\n");
    exit(1);
}
$pdo->exec(file_get_contents($bootstrapFile));

// Fetch already-run migrations.
$stmt = $pdo->query('SELECT filename FROM migrations');
$ran  = array_column($stmt->fetchAll(), 'filename');
$ran  = array_flip($ran); // use as a set for O(1) lookup

// Collect and sort all .sql files in the migrations directory.
$files = glob($migrationsDir . '/*.sql');
if ($files === false) {
    fwrite(STDERR, "Error: could not read migrations directory.\n");
    exit(1);
}
sort($files); // alphabetical order

$count = 0;

foreach ($files as $filepath) {
    $filename = basename($filepath);

    if (isset($ran[$filename])) {
        echo "  skip  {$filename}\n";
        continue;
    }

    echo "  run   {$filename} ... ";

    $sql = file_get_contents($filepath);
    if ($sql === false) {
        fwrite(STDERR, "\nError: could not read {$filepath}\n");
        exit(1);
    }

    // Wrap each migration in a transaction so a failure leaves the DB clean.
    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);

        $insert = $pdo->prepare('INSERT INTO migrations (filename) VALUES (?)');
        $insert->execute([$filename]);

        $pdo->commit();
        echo "done\n";
        $count++;
    } catch (PDOException $e) {
        $pdo->rollBack();
        fwrite(STDERR, "\nError running {$filename}: " . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($count === 0) {
    echo "Nothing to migrate.\n";
} else {
    echo "{$count} migration(s) applied.\n";
}
