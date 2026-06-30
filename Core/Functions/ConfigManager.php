<?php

namespace GameHub\Core\Functions;

use RuntimeException;
use GameHub\Utils\Logger;

class ConfigManager
{
    private static string $configFilePath = ROOT_PATH . '/config.php';
    private static ?array $config = null;
    private static ?int $fileMtime = null;

    /**
     * 初始化时记录文件修改时间
     */
    public static function init(): void
    {
        if (!file_exists(self::$configFilePath)) {
            throw new RuntimeException("配置文件未找到: " . self::$configFilePath);
        }

        // 记录文件修改时间
        self::$fileMtime = filemtime(self::$configFilePath);

        // 加载配置
        self::loadConfig();
    }

    /**
     * 加载配置文件
     */
    private static function loadConfig(): void
    {
        self::$config = require self::$configFilePath;

        if (!is_array(self::$config)) {
            throw new RuntimeException("配置文件格式错误，应该返回一个数组");
        }
    }

    /**
     * 检查文件是否被修改
     */
    private static function isFileModified(): bool
    {
        // 如果还没初始化，先初始化
        if (self::$fileMtime === null) {
            self::init();
            return true;
        }

        $currentMtime = filemtime(self::$configFilePath);

        // 如果文件修改时间变了，说明文件被修改过
        return $currentMtime > self::$fileMtime;
    }

    /**
     * 获取配置项
     * @param string $key 配置键名，支持点分隔
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        // 检查文件是否被修改
        if (self::isFileModified()) {
            $oldMtime = self::$fileMtime;
            self::$fileMtime = filemtime(self::$configFilePath);
            self::loadConfig();
            Logger::warning("配置文件已热重载 {old} -> {new}", [
                'old' => date('Y-m-d H:i:s', $oldMtime),
                'new' => date('Y-m-d H:i:s', self::$fileMtime)
            ]);
        }

        // 确保配置已加载
        if (self::$config === null) {
            self::init();
        }

        // 解析点分隔的键名
        $keys = explode('.', $key);
        $value = self::$config;

        foreach ($keys as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * 获取所有配置
     */
    public static function all(): array
    {
        // 检查文件是否被修改
        if (self::isFileModified()) {
            self::$fileMtime = filemtime(self::$configFilePath);
            self::loadConfig();
        }

        if (self::$config === null) {
            self::init();
        }

        return self::$config;
    }

    /**
     * 手动触发重载
     */
    public static function reload(): bool
    {
        if (!file_exists(self::$configFilePath)) {
            return false;
        }

        self::$fileMtime = filemtime(self::$configFilePath);
        self::loadConfig();
        Logger::info("配置文件手动重载", ['mtime' => date('Y-m-d H:i:s', self::$fileMtime)]);
        return true;
    }

    /**
     * 获取文件修改时间
     */
    public static function getFileMtime(): ?int
    {
        return self::$fileMtime;
    }
}
