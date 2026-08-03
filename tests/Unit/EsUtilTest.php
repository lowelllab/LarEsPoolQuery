<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Tests\TestCase;
use Lowell\EsQueryBuilder\Util\EsQueryString;
use Lowell\EsQueryBuilder\Util\EsUtil;

class EsUtilTest extends TestCase
{
    public function test_is_english_number_chinese(): void
    {
        $this->assertTrue(EsUtil::isEnglish('ABC'));
        $this->assertTrue(EsUtil::isNumber('123'));
        $this->assertTrue(EsUtil::isChinese('沙发'));
        $this->assertFalse(EsUtil::isEnglish('沙发'));
    }

    public function test_get_key_field_mixed_chinese_uses_name_cn(): void
    {
        $check = EsUtil::checkKeyString('沙发-特价');
        [$field, $analyzer] = EsUtil::getKeyField($check);
        $this->assertSame('name_cn', $field);
        $this->assertSame('ik_smart_pinyin', $analyzer);
    }

    public function test_query_string_escape(): void
    {
        $this->assertStringContainsString('\\:', EsQueryString::escapeQueryString('a:b'));
    }
}
