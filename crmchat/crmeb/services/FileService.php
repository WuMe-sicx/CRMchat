<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016~2020 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

namespace crmeb\services;

/**
 * 最小文件工具(补齐历史死引用,见 issue #28)
 * Class FileService
 * @package crmeb\services
 */
class FileService
{
    /**
     * 递归删除目录(不跟随符号链接,防越界删除;scandir 覆盖隐藏文件)
     * @param string $dirName
     */
    public static function delDir(string $dirName)
    {
        if (is_link($dirName)) {
            @unlink($dirName);
            return;
        }
        if (!is_dir($dirName)) {
            return;
        }
        foreach (scandir($dirName) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = rtrim($dirName, '/') . '/' . $item;
            is_dir($path) && !is_link($path) ? self::delDir($path) : @unlink($path);
        }
        @rmdir($dirName);
    }
}
