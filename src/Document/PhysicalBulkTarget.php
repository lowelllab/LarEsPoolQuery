<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Index\PhysicalIndex;
use UnexpectedValueException;

/** @internal 仅在一次批量迭代中保存首批的物理索引身份，不在不同调用之间共享。 */
final class PhysicalBulkTarget
{
    private ?string $uuid = null;

    private function __construct(private readonly IndexClientInterface $client, private readonly string $index)
    {
    }

    public static function fromOptions(DocumentClientInterface $client, string $index, array $options): ?self
    {
        $required = $options['require_physical_index'] ?? false;
        if (!in_array($required, [true, false, 'true', 'false'], true)) {
            throw new InvalidArgumentException('require_physical_index must be a boolean.');
        }
        if (!filter_var($required, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }
        if (filter_var($options['require_alias'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new InvalidArgumentException('require_alias and require_physical_index cannot both be true.');
        }
        if (!$client instanceof IndexClientInterface) {
            throw new InvalidArgumentException('require_physical_index requires a client implementing IndexClientInterface.');
        }
        return new self($client, $index);
    }

    /** @return list<string> 此批请求前可见的别名，用于失效缓存。 */
    public function verify(): array
    {
        // 保留只返回索引名和 UUID 的自定义 Bulk 客户端支持。
        $physical = PhysicalIndex::resolve($this->client, $this->index, requireAliases: false);
        if ($this->uuid !== null && $this->uuid !== $physical->uuid) {
            throw new UnexpectedValueException('The physical index UUID changed between bulk requests.');
        }
        $this->uuid = $physical->uuid;
        return $physical->aliases;
    }
}
