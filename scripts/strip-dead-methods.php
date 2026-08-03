<?php

$path = dirname(__DIR__) . '/src/EsQueryBuilderIntegrated.php';
$lines = file($path);
if ($lines === false) {
    fwrite(STDERR, "cannot read file\n");
    exit(1);
}

function findLine(array $lines, string $needle, int $from = 0): int
{
    for ($i = $from; $i < count($lines); $i++) {
        if (str_contains($lines[$i], $needle)) {
            return $i;
        }
    }
    return -1;
}

/** Remove inclusive range [start, end] where end is last line index of method body. */
function removeMethod(array &$lines, string $signature, string $stopAfterDocForNext = ''): void
{
    $sig = findLine($lines, $signature);
    if ($sig < 0) {
        fwrite(STDERR, "signature not found: {$signature}\n");
        exit(1);
    }
    // walk up to include docblock
    $start = $sig;
    while ($start > 0 && (str_contains($lines[$start - 1], '*') || str_contains($lines[$start - 1], '/'))) {
        $start--;
        if (str_contains($lines[$start], '/**')) {
            break;
        }
    }
    // also eat one blank line before docblock
    if ($start > 0 && trim($lines[$start - 1]) === '') {
        $start--;
    }

    $depth = 0;
    $started = false;
    $end = $sig;
    for ($i = $sig; $i < count($lines); $i++) {
        $open = substr_count($lines[$i], '{');
        $close = substr_count($lines[$i], '}');
        if ($open > 0) {
            $started = true;
        }
        $depth += $open - $close;
        if ($started && $depth === 0) {
            $end = $i;
            break;
        }
    }

    array_splice($lines, $start, $end - $start + 1);
    echo "removed {$signature} lines " . ($start + 1) . '-' . ($end + 1) . "\n";
}

removeMethod($lines, 'public function get1(');
removeMethod($lines, 'public function whereNested1(');
removeMethod($lines, 'private function buildNestedCondition(');

file_put_contents($path, implode('', $lines));

$check = file_get_contents($path);
foreach (['function get1(', 'function whereNested1(', 'function buildNestedCondition('] as $s) {
    if (str_contains($check, $s)) {
        fwrite(STDERR, "still present: {$s}\n");
        exit(1);
    }
}
echo "OK\n";
