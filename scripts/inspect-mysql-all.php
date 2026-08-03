<?php

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=13306;charset=utf8mb4',
    'root',
    'root_secret',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

foreach (['estest', 'gos_scrm_im'] as $db) {
    echo "=== {$db} TABLES ===\n";
    $tables = $pdo->query("SHOW TABLES FROM `{$db}`")->fetchAll(PDO::FETCH_COLUMN);
    if (!$tables) {
        echo "(empty)\n\n";
        continue;
    }
    foreach ($tables as $t) {
        $cnt = $pdo->query("SELECT COUNT(*) FROM `{$db}`.`{$t}`")->fetchColumn();
        echo "{$t}\t{$cnt}\n";
    }
    echo "\n";
}
