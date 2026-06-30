<?php
define('ROOT_PATH', dirname(__FILE__));

use GameHub\Core\Functions\ConfigManager;
use GameHub\Core\GameServer;
use GameHub\Utils\Logger;

require_once ROOT_PATH . '/vendor/autoload.php';
date_default_timezone_set("Asia/Shanghai");

if (php_sapi_name() == 'cli') {
    // 检查必要的扩展
    $requiredExtensions = ['swoole', 'pdo_mysql', 'redis'];
    $missingExtensions = [];

    foreach ($requiredExtensions as $ext) {
        if (!extension_loaded($ext)) {
            $missingExtensions[] = $ext;
        }
    }

    if (!empty($missingExtensions)) {
        echo "错误: 缺少必要的PHP扩展: " . implode(', ', $missingExtensions) . "\n";
        echo "请安装这些扩展后重试。\n";
        exit(1);
    }

    $config = new ConfigManager();
    $config->init();
    Logger::setLevel($config->get('server.log_level'));
    Logger::setLogFile($config->get('server.log_file'));
    Logger::info("启动游戏服务器...");
    $server = new GameServer($config->get('server.host'), $config->get('server.port'));
}
