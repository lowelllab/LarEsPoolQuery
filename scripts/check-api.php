<?php

declare(strict_types=1);

use Composer\InstalledVersions;

const PACKAGE = 'lowell/laravel-es-query-builder';
const API_NAMESPACE = 'Lowell\\EsQueryBuilder\\';

function apiValue(mixed $value): string
{
    return match ($value) {
        [] => '[]',
        null => 'null',
        default => var_export($value, true),
    };
}

function parameterSignature(ReflectionParameter $parameter): string
{
    $signature = ($parameter->hasType() ? $parameter->getType() . ' ' : '')
        . ($parameter->isPassedByReference() ? '&' : '')
        . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->name;

    return $signature . ($parameter->isDefaultValueAvailable()
        ? ' = ' . apiValue($parameter->getDefaultValue())
        : '');
}

function memberSignature(ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member): string
{
    $modifiers = implode(' ', Reflection::getModifierNames($member->getModifiers()));
    if ($member instanceof ReflectionMethod) {
        return $modifiers . ' function ' . ($member->returnsReference() ? '&' : '') . $member->name
            . '(' . implode(', ', array_map(parameterSignature(...), $member->getParameters())) . ')'
            . ($member->hasReturnType() ? ': ' . $member->getReturnType() : '');
    }
    if ($member instanceof ReflectionProperty) {
        return $modifiers . ($member->hasType() ? ' ' . $member->getType() : '') . ' $' . $member->name
            . ($member->hasDefaultValue() ? ' = ' . apiValue($member->getDefaultValue()) : '');
    }
    $value = $member->getValue();
    if ($member->isEnumCase()) {
        return 'case ' . $member->name . ($value instanceof BackedEnum ? ' = ' . apiValue($value->value) : '');
    }
    $type = method_exists($member, 'hasType') && $member->hasType() ? $member->getType() . ' ' : '';

    return $modifiers . ' const ' . $type . $member->name . ' = ' . apiValue($value);
}

function snapshot(string $autoload): array
{
    require $autoload;
    $root = realpath(InstalledVersions::getInstallPath(PACKAGE) . '/src');
    $sdk = InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch');
    $major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
    if (!$root || !in_array($major, [7, 8, 9], true)) {
        throw new RuntimeException('Expected an installed package and Elasticsearch PHP 7, 8 or 9.');
    }
    // 仅跳过必须继承其他 SDK 的类型。三组检查合并覆盖所有公开类。
    $excluded = $major === 7
        ? ['Client\\BasicAuthElasticsearchResurrect', 'Client\\SniffingNodePool']
        : ['Client\\Elasticsearch7Serializer'];
    $api = $extensible = $interfaces = $arity = [];
    $classes = $protected = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $name = str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
        if (in_array($name, $excluded, true)) {
            continue;
        }
        $class = new ReflectionClass(API_NAMESPACE . $name);
        if ($class->name !== API_NAMESPACE . $name || realpath($class->getFileName()) !== $file->getRealPath()) {
            throw new RuntimeException("Unexpected autoload source for $name");
        }
        if (str_contains((string) $class->getDocComment(), '@internal')) {
            continue;
        }
        ++$classes;
        $kind = match (true) {
            $class->isInterface() => 'interface',
            $class->isEnum() => 'enum',
            $class->isTrait() => 'trait',
            default => 'class',
        };
        if ($class->isInterface()) {
            $interfaces[] = $name;
        } elseif (!$class->isFinal()) {
            $extensible[] = $name;
        }
        $implements = $class->getInterfaceNames();
        sort($implements);
        $api[$name] = trim(implode(' ', Reflection::getModifierNames($class->getModifiers())) . ' ' . $kind)
            . ($class->getParentClass() ? ' extends ' . $class->getParentClass()->name : '')
            . ($implements ? ' implements ' . implode(', ', $implements) : '');

        // 包含内部 trait 和包内基类暴露的公共方法及受保护钩子，排除依赖自身的 API。
        foreach ([...$class->getMethods(), ...$class->getProperties(), ...$class->getReflectionConstants()] as $member) {
            if ($member->isPrivate() || !str_starts_with($member->getDeclaringClass()->name, API_NAMESPACE)) {
                continue;
            }
            $protected += (int) $member->isProtected();
            $key = $name . '::' . ($member instanceof ReflectionProperty ? '$' : '') . $member->name
                . ($member instanceof ReflectionMethod ? '()' : '');
            $api[$key] = memberSignature($member);
            if ($member instanceof ReflectionMethod && !$class->isFinal() && !$member->isConstructor()
                && !$member->isFinal() && !$member->isVariadic()) {
                $arity[$key] = $member->getNumberOfParameters();
            }
        }
    }
    if (!isset($api['Query\\QueryBuilder'], $api['Contracts\\EsClientInterface'])) {
        throw new RuntimeException('Incomplete package source tree.');
    }

    return [
        'package' => InstalledVersions::getPrettyVersion(PACKAGE),
        'reference' => InstalledVersions::getReference(PACKAGE),
        'sdk' => $sdk,
        'sdk_major' => $major,
        'types' => $classes,
        'interfaces' => count($interfaces),
        'symbols' => count($api),
        'protected' => $protected,
        'sdk_exclusions' => $excluded,
        'api' => $api,
        'extensible' => $extensible,
        'contracts' => $interfaces,
        'arity' => $arity,
    ];
}

function isolatedSnapshot(string $autoload): array
{
    if (!is_file($autoload)) {
        throw new InvalidArgumentException("Autoloader not found: $autoload");
    }
    $child = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'opcache.save_comments=1',
        __FILE__, '--snapshot', realpath($autoload)], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($child)) {
        throw new RuntimeException('Unable to launch PHP.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($child) !== 0) {
        throw new RuntimeException("API snapshot failed for $autoload");
    }

    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

function compare(array $baseline, array $candidate): array
{
    $major = $baseline['sdk_major'];
    require_once __DIR__ . '/../tests/Laravel/releases.php';
    $version = preg_replace('/^v/', '', $baseline['package']);
    if (!isset(RELEASE_COMMITS[$version])) {
        throw new InvalidArgumentException('Unknown release baseline.');
    }
    if ($candidate['sdk_major'] !== $major) {
        throw new InvalidArgumentException('Both installations must use the same Elasticsearch PHP major version.');
    }
    $reviews = require __DIR__ . '/check-api-reviewed.php';
    $reviewed = $reviews($major, $version);
    $symbols = array_keys($baseline['api'] + $candidate['api']);
    sort($symbols);
    $added = $removed = $changed = $extensions = $incompatible = $contracts = $unreviewed = [];
    foreach ($symbols as $symbol) {
        $before = $baseline['api'][$symbol] ?? null;
        $after = $candidate['api'][$symbol] ?? null;
        if ($before === $after) {
            continue;
        }
        if ($before === null) {
            $added[$symbol] = $after;
        } elseif ($after === null) {
            $removed[$symbol] = $before;
        } else {
            $changed[$symbol] = [$before, $after];
        }
        // 可选尾参仍可能让旧子类无法加载。新增成员也需要审查同名冲突。
        $type = explode('::', $symbol, 2)[0];
        if (in_array($type, $baseline['extensible'], true)) {
            $extensions[] = $symbol;
            if (isset($baseline['arity'][$symbol], $candidate['arity'][$symbol])
                && $candidate['arity'][$symbol] > $baseline['arity'][$symbol]) {
                $incompatible[] = $symbol;
            }
        }
        if (in_array($type, $baseline['contracts'], true)) {
            $contracts[] = $symbol;
        }
        if (($reviewed[$symbol] ?? null) !== [$before, $after]) {
            $unreviewed[] = $symbol;
        }
        unset($reviewed[$symbol]);
    }
    $internal = array_flip(['api', 'extensible', 'contracts', 'arity']);

    return [
        'ok' => !$unreviewed && !$reviewed,
        'baseline' => array_diff_key($baseline, $internal),
        'candidate' => array_diff_key($candidate, $internal),
        'added' => $added,
        'removed' => $removed,
        'changed' => $changed,
        'subclass_review' => $extensions,
        'incompatible_overrides' => $incompatible,
        'implementer_review' => $contracts,
        'unreviewed' => $unreviewed,
        'stale_reviews' => array_keys($reviewed),
    ];
}

try {
    if ($argc !== 3) {
        throw new InvalidArgumentException('Usage: php scripts/check-api.php BASE/vendor/autoload.php CANDIDATE/vendor/autoload.php');
    }
    if ($argv[1] === '--snapshot') {
        echo json_encode(snapshot($argv[2]), JSON_THROW_ON_ERROR);
        exit(0);
    }
    $report = compare(isolatedSnapshot($argv[1]), isolatedSnapshot($argv[2]));
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($report['ok'] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
}
