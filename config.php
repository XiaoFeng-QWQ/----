<?php

use GameHub\Utils\Logger;

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'username' => 'root',
        'password' => '',
        'database' => 'guess_number_game',
        'charset' => 'utf8mb4'
    ],
    'redis' => [
        'host' => 'localhost',
        'port' => 6379,
        'password' => null,
        'database' => 0
    ],
    'server' => [
        'host' => '127.0.0.1',
        'port' => 9501,
        'debug_prefix' => 'DEBUG',
        'log_file' => ROOT_PATH . '/Logs/' .  date('Y-m-d') . '.log',
        'log_level' => Logger::LEVEL_DEBUG,
        'log_error_is_exit' => false,
        'log_error_not_echo' => false,
        'upload' => [
            'max_size' => 5 * 1024 * 1024,
            'allowed_types' => ['image/jpeg', 'image/png', 'image/gif'],
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif'],
            'upload_dir' => ROOT_PATH . '/Uploads'
        ]
    ],
    'admin' => [
        'bootstrap' => [
            'username' => 'admin',
            'password' => 'admin123',
            'nickname' => '管理员'
        ]
    ],
    'ai' => [
        'base_url' => 'https://api.deepseek.com/v1/chat/completions',
        'api_key' => 'sk-0019537083e344f98b8ff0f43d6b8111',
        'model' => 'deepseek-chat',
        'temperature' => 0.7,
        'max_tokens' => 150,
        'connect_timeout' => 2,
        'timeout' => 5
    ]
];
