<?php

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=13306;charset=utf8mb4',
    'root',
    'root_secret',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

echo "=== DATABASES ===\n";
foreach ($pdo->query('SHOW DATABASES') as $r) {
    echo $r[0], "\n";
}

$candidates = [];
foreach ($pdo->query('SHOW DATABASES') as $r) {
    $db = $r[0];
    if (in_array($db, ['information_schema', 'mysql', 'performance_schema', 'sys'], true)) {
        continue;
    }
    $stmt = $pdo->query("SHOW TABLES FROM `{$db}`");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        if (preg_match('/product/i', $t)) {
            $candidates[] = "{$db}.{$t}";
        }
    }
}

echo "\n=== PRODUCT-LIKE TABLES ===\n";
foreach ($candidates as $c) {
    echo $c, "\n";
}

if ($candidates) {
    $first = $candidates[0];
    [$db, $table] = explode('.', $first, 2);
    echo "\n=== DESC {$first} ===\n";
    foreach ($pdo->query("DESCRIBE `{$db}`.`{$table}`") as $col) {
        echo $col['Field'], "\t", $col['Type'], "\n";
    }
    echo "\n=== COUNT ===\n";
    echo $pdo->query("SELECT COUNT(*) FROM `{$db}`.`{$table}`")->fetchColumn(), "\n";
    echo "\n=== SAMPLE ===\n";
    $rows = $pdo->query("SELECT * FROM `{$db}`.`{$table}` LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
}
