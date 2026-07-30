<?php

namespace LiuYao;

class GuaData
{
    private static $gua_details = null;

    public static function loadGuaDetails()
    {
        if (self::$gua_details !== null) {
            return self::$gua_details;
        }

        $json_path = __DIR__ . '/../data/gua.json';

        if (!file_exists($json_path)) {
            // In a web context, throwing an exception is better than a fatal error.
            throw new \Exception("未找到 gua.json 文件，路径：{$json_path}");
        }

        $raw_data = json_decode(file_get_contents($json_path), true);
        $processed_data = [];

        foreach ($raw_data as $key => $value) {
            $des_text = isset($value['des']) ? $value['des'] : '';
            // Use preg_match for regex, equivalent to re.match
            if (preg_match('/(^[^（]+)/u', $des_text, $matches)) {
                $full_name = trim($matches[1]);
                $value['full_name'] = $full_name;
            } else {
                $value['full_name'] = trim($des_text);
            }
            $processed_data[$key] = $value;
        }
        
        self::$gua_details = $processed_data;
        return self::$gua_details;
    }
}
