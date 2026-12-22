<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Index;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use UnexpectedValueException;

/** @internal 一次预检读取到的物理索引身份和别名。 */
final readonly class PhysicalIndex
{
    /** @param list<string> $aliases */
    private function __construct(public string $uuid, public array $aliases)
    {
    }

    public static function resolve(IndexClientInterface $client, string $index, bool $requireAliases = true): self
    {
        // getAlias 可能以数据流名为键。getIndex 会展开为实际的底层索引，单个底层也必须核对名称。
        $metadata = $client->getIndex([
            'index' => $index,
            'filter_path' => '*.settings.index.uuid,*.aliases',
        ]);
        if ($metadata === []) {
            throw new UnexpectedValueException('Missing physical index metadata.');
        }
        if (count($metadata) !== 1 || !array_key_exists($index, $metadata)) {
            throw new InvalidArgumentException("Expected one physical index named {$index}.");
        }
        $info = $metadata[$index];
        if (!is_array($info) || !is_array($info['settings'] ?? null) || !is_array($info['settings']['index'] ?? null)) {
            throw new UnexpectedValueException('Missing physical index settings.');
        }
        $uuid = $info['settings']['index']['uuid'] ?? null;
        if (!is_string($uuid) || trim($uuid) === '' || $uuid === '_na_') {
            throw new UnexpectedValueException('Missing or invalid physical index UUID.');
        }
        if (!$requireAliases) {
            $info += ['aliases' => []];
        }
        if (!is_array($info['aliases'] ?? null)) {
            throw new UnexpectedValueException('Missing or invalid physical index aliases.');
        }
        $aliases = [];
        foreach ($info['aliases'] as $alias => $options) {
            if ((string) $alias === '' || !is_array($options)) {
                throw new UnexpectedValueException('Invalid physical index alias metadata.');
            }
            $aliases[] = (string) $alias;
        }
        return new self($uuid, $aliases);
    }
}
