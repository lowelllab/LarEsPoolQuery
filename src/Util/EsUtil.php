<?php

namespace Lowell\EsQueryBuilder\Util;

use Illuminate\Support\Facades\Log;

class EsUtil
{
    const IS_EMPTY ='empty';//空字符
    const IS_NUMBER='number';//纯数字
    const IS_CHINESE='isChinese';//纯中文
    const IS_ENGLISH='isEnglish';//纯英文
    const  ENG_WITH_NUMBER='engWithNumber';//英文开头且包含数字
    const  ENG_WITH_CHINESE='engWithCH';//英文开头且包含中文
    const  CHINESE_WITH_EN='chWithEng';//中文开头且包含英文
    const  MIXED = 'mixed';//其他

    /**
     * 检查字符串类型及属性
     *
     * @param string $str 要检查的字符串
     * @return array 返回包含类型和属性的数组
     */
    public static function checkKeyString(string $str): array
    {
        //去除首尾空格
        $str = trim($str);

        //检查是否包含空格
        $isSpace = str_contains($str, ' ');

        //获取字符串长度
        $length = mb_strlen($str, 'UTF-8');

        //如果字符串为空
        if ($length === 0) {
            return [
                'type' => self::IS_EMPTY,
                'length' => 0,
                'isSpace' => $isSpace
            ];
        }

        //正则模式
        $numberPattern = '/^[0-9]+$/';
        $englishPattern = '/^[a-zA-Z]+$/';
        $chinesePattern = '/^[\x{4e00}-\x{9fa5}]+$/u';
        $englishWithChinesePattern = '/^[a-zA-Z]/u';
        $chineseWithEnglishPattern = '/^[\x{4e00}-\x{9fa5}]/u';
        $containsNumber = preg_match('/[0-9]/', $str);
        $containsChinese = preg_match('/[\x{4e00}-\x{9fa5}]/u', $str);
        $containsEnglish = preg_match('/[a-zA-Z]/', $str);

        //判断类型
        $type = '';

        //纯数字
        if (preg_match($numberPattern, $str)) {
            $type = self::IS_NUMBER;
        }
        //纯中文
        elseif (preg_match($chinesePattern, $str)) {
            $type = self::IS_CHINESE;
        }
        //纯英文
        elseif (preg_match($englishPattern, $str)) {
            $type = self::IS_ENGLISH;
        }
        //混合类型判断
        else {
            //第一个字符是英文
            if (preg_match($englishWithChinesePattern, $str)) {
                if ($containsChinese) {
                    $type = self::ENG_WITH_CHINESE;//engWithCH
                } elseif ($containsNumber) {
                    //英文开头且包含数字
                    $type = self::ENG_WITH_NUMBER;//engWithNumber
                } else {
                    //其他混合类型（如英文开头包含特殊字符）
                    $type = self::MIXED;
                }
            }
            //第一个字符是中文
            elseif (preg_match($chineseWithEnglishPattern, $str)) {
                if ($containsEnglish) {
                    $type = self::CHINESE_WITH_EN;//chWithEng
                } else {
                    $type = self::MIXED;
                }
            }
            //其他情况
            else {
                $type = self::MIXED;
            }
        }
        return [
            'type' => $type,
            'length' => $length,
            'isSpace' => $isSpace,
            'containsNumber' => $containsNumber,//包含数字
            'containsChinese' => $containsChinese,//包含中文
            'containsEnglish' => $containsEnglish//包含英文
        ];
    }

    public static function getKeyField(array $checkName): array
    {
        $field='name_cn';//设定默认值防止为空
        $analyzer='ik_smart_pinyin';//默认中文分词器
        try {
            $type=$checkName['type'] ?? '';
            $containsChinese=$checkName['containsChinese'] ?? 0;
            $containsEnglish=$checkName['containsEnglish'] ?? 0;
            $isEnglish = $type ==self::IS_ENGLISH;
            $field = $isEnglish ? 'name_en' : 'name_cn';
            //英文+特殊字符 或者英文+空格+英文
            if($type ==self::MIXED && $containsEnglish == 1){
                $field='name_en';
            }
            //中文+特殊字符 或者中文+空格+中文
            if($type == self::MIXED && $containsChinese == 1){
                $field='name_cn';
            }
            //中文中包含英文
            if($type ==self::CHINESE_WITH_EN && $containsEnglish == 1 && $containsChinese == 1){
                $field='name_cn';
            }
            //英文中包含中文
            if($type ==self::ENG_WITH_CHINESE && $containsEnglish == 1 && $containsChinese == 1){
                $field='name_en';
            }
            //英文+数字
            if($type == self::ENG_WITH_NUMBER && $containsEnglish == 1){
                $field='name_en';
            }
            if($field == 'name_en'){
                $analyzer='standard';
            }
        } catch (\Exception) {
            try {
                Log::error('ES field selection failed');
            } catch (\Throwable) {
                // 无日志服务时仍可使用默认字段。
            }
        }
        return [$field,$analyzer];
    }

    public static function isEnglish(string $str): bool
    {
       $type = self::checkKeyString($str)['type'] ?? '';
       return $type === self::IS_ENGLISH;
    }

    public static function isNumber(string $str): bool
    {
        $type = self::checkKeyString($str)['type'] ?? '';
        return $type === self::IS_NUMBER;
    }

    public static function isChinese(string $str): bool
    {
        $arr=self::checkKeyString($str);
        $type=$arr['type']??'';
        return $type === self::IS_CHINESE;
    }

}
