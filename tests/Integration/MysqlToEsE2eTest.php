<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Lowell\EsQueryBuilder\Util\EsUtil;
use PDO;
use Throwable;

/**
 * Seeds MySQL (estest) then syncs to ES and exercises the query builder end-to-end.
 */
class MysqlToEsE2eTest extends TestCase
{
    private string $index = 'lowell_esqb_e2e_product';

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('ES integration disabled');
        }
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql extension required');
        }
        if (!$this->dbReady()) {
            $this->markTestSkipped('MySQL not reachable (DB_* in .env.testing)');
        }
        $this->index = getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_e2e_product';
    }

    public function test_mysql_seed_sync_and_query_builder(): void
    {
        $docs = $this->seedMysql();
        $this->assertCount(12, $docs);

        $client = $this->esClient();
        $this->recreateEsIndex($client);
        $this->bulkToEs($client, $docs);

        EsQueryBuilderIntegrated::clearMappingCache($this->index);

        $active = $this->qb($client)->where('status', 1)->whereNull('deleted_at')->take(50)->get();
        $this->assertCount(10, $active);

        $or = $this->qb($client)
            ->orWhere('uniqid.keyword', 'P-LAMP-001')
            ->orWhere('uniqid.keyword', 'P-SHELF-001')
            ->take(10)
            ->get();
        $this->assertCount(2, $or);

        $red = $this->qb($client)->whereNested('product_param', function ($q) {
            $q->where('type', 1)->where('name_cn', 'match', '色')->where('value_cn', 'match', '红');
        })->whereNull('deleted_at')->take(20)->get();
        $this->assertGreaterThanOrEqual(2, $red->count());

        $price = $this->qb($client)->whereNested('prices', function ($q) {
            $q->where('profit', '>', 0)->where('salesPrice', '>=', 1000)->where('salesPrice', '<=', 2000);
        })->whereNull('deleted_at')->take(20)->get();
        $this->assertGreaterThanOrEqual(1, $price->count());

        $page1 = $this->qb($client)->whereNull('deleted_at')->orderBy('id', 'asc')->paginate(5, 1);
        $this->assertCount(5, $page1->items());
        $this->assertNotEmpty($page1->last_sort ?? null);

        $page2 = $this->qb($client)->whereNull('deleted_at')->orderBy('id', 'asc')
            ->searchAfter($page1->last_sort)->take(5)->get();
        $this->assertGreaterThanOrEqual(1, $page2->count());
        $this->assertEmpty(array_intersect(
            collect($page1->items())->pluck('id')->all(),
            $page2->pluck('id')->all()
        ));

        $groups = $this->qb($client)->whereNull('deleted_at')->distinct('group')->count();
        $this->assertSame(4, $groups);

        $yt = $this->qb($client)->where('uniqid.keyword', 'YT-10086')->take(1)->get();
        $this->assertCount(1, $yt);
        $this->assertSame('YT', $yt->first()['supply_info']);

        $sofa = $this->qb($client)->where('name_cn', 'match', '沙发')->whereNull('deleted_at')->take(20)->get();
        $this->assertGreaterThanOrEqual(3, $sofa->count());

        $this->assertTrue(EsUtil::isChinese('红色沙发'));
        $this->assertSame('name_cn', EsUtil::getKeyField(EsUtil::checkKeyString('红色沙发'))[0]);
        $this->assertSame('name_en', EsUtil::getKeyField(EsUtil::checkKeyString('Office'))[0]);
    }

    private function dbReady(): bool
    {
        try {
            $this->pdo();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function pdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                getenv('DB_HOST') ?: '127.0.0.1',
                getenv('DB_PORT') ?: '13306',
                getenv('DB_DATABASE') ?: 'estest'
            ),
            getenv('DB_USERNAME') ?: 'root',
            getenv('DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function esClient()
    {
        return EsClientFactory::fromConfig([
            'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'ssl_verification' => false,
            'retries' => null,
            'node_pool' => ['resurrect' => true, 'sniff_interval' => 0],
        ]);
    }

    private function qb($client): EsQueryBuilderIntegrated
    {
        return new EsQueryBuilderIntegrated($client, $this->index, [
            'cache_enabled' => false,
            'log_queries' => false,
            'throw_exceptions' => true,
            'force_minimum_should_match' => true,
        ]);
    }

    private function seedMysql(): array
    {
        $pdo = $this->pdo();
        $pdo->exec('DROP TABLE IF EXISTS esqb_product_param');
        $pdo->exec('DROP TABLE IF EXISTS esqb_product_attr');
        $pdo->exec('DROP TABLE IF EXISTS esqb_product_price');
        $pdo->exec('DROP TABLE IF EXISTS esqb_product');

        $pdo->exec(<<<'SQL'
CREATE TABLE esqb_product (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uniqid VARCHAR(64) NOT NULL,
  parent_uniqid VARCHAR(64) NULL,
  name_cn VARCHAR(255) NOT NULL,
  name_en VARCHAR(255) NULL,
  status TINYINT NOT NULL DEFAULT 1,
  basic_dept_id INT NOT NULL DEFAULT 1,
  category_id INT NOT NULL DEFAULT 100,
  supply_info VARCHAR(64) NULL,
  supply_uniqid VARCHAR(64) NULL,
  group_key VARCHAR(64) NOT NULL,
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_uniqid (uniqid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE esqb_product_param (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  type TINYINT NOT NULL,
  name_cn VARCHAR(64) NOT NULL,
  value_cn VARCHAR(255) NULL,
  value_en VARCHAR(255) NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE esqb_product_attr (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  name_cn VARCHAR(64) NOT NULL,
  options_cn JSON NOT NULL,
  options_en JSON NOT NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE esqb_product_price (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  profit DECIMAL(10,2) NOT NULL,
  sales_price DECIMAL(10,2) NOT NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);

        $fixtures = $this->fixtures();
        $insP = $pdo->prepare('INSERT INTO esqb_product
            (id, uniqid, parent_uniqid, name_cn, name_en, status, basic_dept_id, category_id, supply_info, supply_uniqid, group_key, deleted_at, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insParam = $pdo->prepare('INSERT INTO esqb_product_param (product_id, type, name_cn, value_cn, value_en) VALUES (?,?,?,?,?)');
        $insAttr = $pdo->prepare('INSERT INTO esqb_product_attr (product_id, name_cn, options_cn, options_en) VALUES (?,?,?,?)');
        $insPrice = $pdo->prepare('INSERT INTO esqb_product_price (product_id, profit, sales_price) VALUES (?,?,?)');

        foreach ($fixtures as $f) {
            $insP->execute([
                $f['id'], $f['uniqid'], $f['parent_uniqid'], $f['name_cn'], $f['name_en'],
                $f['status'], $f['basic_dept_id'], $f['category_id'], $f['supply_info'], $f['supply_uniqid'],
                $f['group'], $f['deleted_at'], $f['created_at'],
            ]);
            foreach ($f['product_param'] as $p) {
                $insParam->execute([$f['id'], $p['type'], $p['name_cn'], $p['value_cn'] ?? null, $p['value_en'] ?? null]);
            }
            foreach ($f['product_attr'] as $a) {
                $insAttr->execute([
                    $f['id'], $a['name_cn'],
                    json_encode($a['options_cn'], JSON_UNESCAPED_UNICODE),
                    json_encode($a['options_en'], JSON_UNESCAPED_UNICODE),
                ]);
            }
            foreach ($f['prices'] as $price) {
                $insPrice->execute([$f['id'], $price['profit'], $price['salesPrice']]);
            }
        }

        return $fixtures;
    }

    private function fixtures(): array
    {
        // Reuse the same dataset as scripts/e2e-seed-and-test.php via include of shared factory would be ideal;
        // keep inline for a self-contained PHPUnit case.
        require_once dirname(__DIR__, 2) . '/scripts/e2e-fixtures.php';
        return e2e_product_fixtures();
    }

    private function recreateEsIndex($client): void
    {
        EsQueryBuilderIntegrated::clearMappingCache($this->index);
        $raw = $client->raw();
        try {
            $raw->indices()->delete(['index' => $this->index]);
        } catch (Throwable $e) {
        }
        $raw->indices()->create([
            'index' => $this->index,
            'body' => e2e_product_index_body(),
        ]);
    }

    private function bulkToEs($client, array $docs): void
    {
        $body = [];
        foreach ($docs as $doc) {
            $body[] = ['index' => ['_index' => $this->index, '_id' => (string) $doc['id']]];
            $body[] = $doc;
        }
        $resp = $client->raw()->bulk(['body' => $body, 'refresh' => true]);
        // 7.17 返回数组，8.x / 9.x 返回 Elasticsearch 响应对象
        $resp = is_object($resp) ? $resp->asArray() : $resp;
        $this->assertFalse(!empty($resp['errors']), 'bulk indexing should succeed');
    }
}
