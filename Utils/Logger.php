<?php

namespace GameHub\Utils;

use GameHub\Core\Functions\ConfigManager;

/**
 * 日志记录和输出
 * 
 * 提供多级别日志记录（DEBUG, INFO, WARNING, ERROR），支持日志文件输出和控制台彩色输出。
 */
class Logger
{
    const LEVEL_DEBUG = 'DEBUG';
    const LEVEL_INFO = 'INFO';
    const LEVEL_WARNING = 'WARNING';
    const LEVEL_ERROR = 'ERROR';

    private static $logLevels = [
        self::LEVEL_DEBUG,
        self::LEVEL_INFO,
        self::LEVEL_WARNING,
        self::LEVEL_ERROR
    ];

    private static $minLevel = self::LEVEL_DEBUG;
    private static $enableColors = true;
    private static $logFile = null;

    /**
     * 为日志添加颜色
     */
    private static function colorize(string $message, string $level): string
    {
        $colors = [
            self::LEVEL_DEBUG => '0;36',    // 青色
            self::LEVEL_INFO => '0;32',     // 绿色
            self::LEVEL_WARNING => '1;33',  // 黄色
            self::LEVEL_ERROR => '1;31'     // 红色
        ];

        $colorCode = $colors[$level] ?? '0';
        return "\033[{$colorCode}m{$message}\033[0m";
    }

    /**
     * 设置日志级别
     */
    public static function setLevel(string $level): void
    {
        if (in_array($level, self::$logLevels)) {
            self::$minLevel = $level;
        }
    }

    /**
     * 启用/禁用颜色输出
     */
    public static function setColors(bool $enable): void
    {
        self::$enableColors = $enable;
    }

    /**
     * 设置日志文件
     */
    public static function setLogFile(string $filePath): void
    {
        self::$logFile = $filePath;
    }

    /**
     * 调试日志
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log(self::LEVEL_DEBUG, $message, $context);
    }

    /**
     * 信息日志
     */
    public static function info(string $message, array $context = []): void
    {
        self::log(self::LEVEL_INFO, $message, $context);
    }

    /**
     * 警告日志
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log(self::LEVEL_WARNING, $message, $context);
    }

    /**
     * 错误日志
     */
    public static function error(string $message, array $context = []): void
    {
        self::log(self::LEVEL_ERROR, $message, $context);
        if (ConfigManager::get('server.log_error_is_exit', true)) {
            exit(1);
        }
    }

    /**
     * 核心日志方法
     */
    private static function log(string $level, string $message, array $context = []): void
    {
        // 检查日志级别
        if (array_search($level, self::$logLevels) < array_search(self::$minLevel, self::$logLevels)) {
            return;
        }

        // 替换上下文变量
        if (!empty($context)) {
            $message = self::interpolate($message, $context);
        }

        // 格式化日志
        $timestamp = date('Y-m-d H:i:s');
        $formattedMessage = self::formatMessage($level, $timestamp, $message);

        // 如果是调试级别或配置日志等级为DEBUG，追加调用堆栈
        if ($level === self::LEVEL_DEBUG || ConfigManager::get('server.log_level') === self::LEVEL_DEBUG) {
            $stack = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $formattedMessage .= PHP_EOL . self::formatStackTrace($stack, 1145);
        }

        // 输出到控制台
        if (!ConfigManager::get('server.log_error_not_echo', false) || $level !== self::LEVEL_ERROR) {
            echo $formattedMessage . PHP_EOL;
        }

        // 写入日志文件
        if (self::$logFile) {
            // 确保日志目录存在
            $logDir = dirname(self::$logFile);
            if (!is_dir($logDir)) {
                mkdir($logDir, 0777, true);
            }
            // 移除颜色代码后写入文件
            $formattedMessage = preg_replace('/\033\[[0-9;]*m/', '', $formattedMessage);
            file_put_contents(self::$logFile, $formattedMessage . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * 格式化日志消息
     */
    private static function formatMessage(string $level, string $timestamp, string $message): string
    {
        $formatted = "[{$timestamp}] [{$level}] {$message}";

        if (self::$enableColors && PHP_SAPI === 'cli') {
            return self::colorize($formatted, $level);
        }

        return $formatted;
    }

    /**
     * 格式化并返回调用堆栈字符串
     */
    private static function formatStackTrace(array $trace, int $limit = 10): string
    {
        $lines = [];
        $count = 0;
        foreach ($trace as $i => $frame) {
            // 跳过 Logger 内部的前两帧（通常是 Logger::debug 和 Logger::log）
            if ($i < 2) {
                continue;
            }
            if ($count >= $limit) {
                break;
            }
            $count++;

            $file = $frame['file'] ?? '[internal]';
            $line = isset($frame['line']) ? ':' . $frame['line'] : '';
            $class = $frame['class'] ?? '';
            $type = $frame['type'] ?? '';
            $function = $frame['function'] ?? '';
            $caller = ($class !== '' ? $class . $type : '') . $function;

            $lines[] = sprintf("#%d %s%s %s", $count, $file, $line, $caller);
        }

        if (empty($lines)) {
            return "调用堆栈: (无可用堆栈信息)";
        }

        return implode("\n", $lines) . "\n# End of stack trace";
    }

    /**
     * 替换消息中的占位符
     */
    private static function interpolate(string $message, array $context): string
    {
        $replace = [];
        foreach ($context as $key => $val) {
            $replace['{' . $key . '}'] = is_string($val) ? $val : json_encode($val);
        }

        return strtr($message, $replace);
    }

    /**
     * 记录服务器启动信息
     */
    public static function serverStart(string $host, int $port): void
    {
        self::info("游戏服务器启动成功 - ws://{host}:{port}", [
            'host' => $host,
            'port' => $port
        ]);
    }

    /**
     * 记录连接信息
     */
    public static function connection(int $fd, ?string $username = null): void
    {
        $userInfo = $username ? "用户 {$username}" : "游客";
        self::info("{userInfo} (FD: {fd}) 已连接", [
            'userInfo' => $userInfo,
            'fd' => $fd
        ]);
    }

    /**
     * 记录断开连接信息
     */
    public static function disconnection(int $fd, ?string $username = null): void
    {
        $userInfo = $username ? "用户 {$username}" : "游客";
        self::info("{userInfo} (FD: {fd}) 已断开连接", [
            'userInfo' => $userInfo,
            'fd' => $fd
        ]);
    }

    /**
     * 记录游戏事件
     */
    public static function gameEvent(string $event, array $data = []): void
    {
        self::info("游戏事件: {event} - {data}", [
            'event' => $event,
            'data' => json_encode($data)
        ]);
    }

    /**
     * 记录数据库操作
     */
    public static function database(string $operation, array $data = []): void
    {
        self::debug("数据库操作: {operation} - {data}", [
            'operation' => $operation,
            'data' => json_encode($data)
        ]);
    }

    /**
     * 记录调试信息
     */
    public static function debugInfo(string $info, array $data = []): void
    {
        self::debug("调试信息: {info} - {data}", [
            'info' => $info,
            'data' => json_encode($data)
        ]);
    }

    /**
     * 记录房间操作
     */
    public static function roomOperation(string $operation, array $data = []): void
    {
        self::info("房间操作: {operation} - {data}", [
            'operation' => $operation,
            'data' => json_encode($data)
        ]);
    }

    /**
     * 记录聊天消息
     */
    public static function chatMessage(int $fd, string $message, string $roomId): void
    {
        self::debug("聊天消息 - FD: {fd}, 房间: {roomId}, 内容: {message}", [
            'fd' => $fd,
            'roomId' => $roomId,
            'message' => $message
        ]);
    }
}
