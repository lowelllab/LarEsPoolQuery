<?php

$path = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.testing';
if (is_file($path)) {
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        putenv(trim($key) . '=' . trim($value, " \t\"'"));
    }
}

$user = getenv('ES_USERNAME') ?: 'elastic';
$pass = getenv('ES_PASSWORD');
$host = getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200';
$host = explode(',', $host)[0];

if (!$pass) {
    fwrite(STDERR, "ES_PASSWORD missing. Copy .env.testing.example to .env.testing\n");
    exit(1);
}

$ctx = stream_context_create([
    'http' => [
        'header' => 'Authorization: Basic ' . base64_encode($user . ':' . $pass),
        'ignore_errors' => true,
        'timeout' => 5,
    ],
]);

$body = @file_get_contents($host, false, $ctx);
if ($body === false) {
    fwrite(STDERR, "ES unreachable: {$host}\n");
    exit(1);
}

echo $body, PHP_EOL;
