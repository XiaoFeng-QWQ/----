<?php

namespace GameHub\Core;

use Exception;
use finfo;
use GameHub\Core\Functions\ConfigManager;
use GameHub\Core\Functions\DatabaseManager;
use GameHub\Enums\GameAction;
use GameHub\Enums\MessageType;
use GameHub\Utils\Logger;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server;

class GameServer
{
    private Server $server;
    private GameCore $gameCore;
    private DatabaseManager $db;
    protected static bool $handledFatal = false;

    public function __construct(string $host = '127.0.0.1', int $port = 9502)
    {
        set_exception_handler(function ($e) {
            self::handleException($e, true, false);
        });

        set_error_handler(function ($errno, $errstr, $errfile, $errline) {
            if (!(error_reporting() & $errno)) {
                return false;
            }
            $exception = new \ErrorException($errstr, 0, $errno, $errfile, $errline);
            self::handleException($exception, true, false);
            return true;
        });

        register_shutdown_function(function () {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                if (!self::$handledFatal) {
                    self::$handledFatal = true;
                    $exception = new \ErrorException(
                        $error['message'],
                        0,
                        $error['type'],
                        $error['file'],
                        $error['line']
                    );
                    self::handleException($exception, true, true);
                }
            }
        });

        $this->server = new Server($host, $port);

        $this->db = new DatabaseManager();
        $this->gameCore = new GameCore($this->server, $this->db);
        $this->setupServer();

        swoole_timer_tick(3600000, function () {
            $this->db->cleanupExpiredSessions();
            Logger::debug("执行定时清理过期会话任务");
        });

        $loggerConfig = ConfigManager::get('server');
        Logger::info("=========================================");
        Logger::info("   游戏服务器启动 - GameServer v0.0.1   ");
        Logger::info("=========================================");
        Logger::info("主机: {$host}:{$port}");
        Logger::info("日志级别: {$loggerConfig['log_level']}");
        Logger::info("=========================================");

        $this->server->start();
    }

    private static function handleException($e, bool $isFatal = false, bool $isShutdown = false): void
    {
        Logger::error("未捕获的异常: " . $e->getMessage(), [
            'exception' => $e,
            'is_fatal' => $isFatal,
            'is_shutdown' => $isShutdown,
            'trace' => $e->getTraceAsString()
        ]);

        if ($isFatal) {
            echo "发生致命错误，服务器即将关闭...\n";
            exit(1);
        }
    }

    private function setupServer(): void
    {
        $this->server->on('Start', [$this, 'onStart']);
        $this->server->on('Open', [$this, 'onOpen']);
        $this->server->on('Message', [$this, 'onMessage']);
        $this->server->on('Close', [$this, 'onClose']);
        $this->server->on('Request', [$this, 'onRequest']);

        // 获取系统限制
        $maxFiles = (int)1024;
        $maxConn = min(10000, $maxFiles);

        if ($maxConn < 10000) {
            Logger::warning("⚠️ 系统限制最大连接数为 {$maxFiles}，已将 max_conn 调整为 {$maxConn}");
        }

        $this->server->set([
            'worker_num' => 1,
            'heartbeat_check_interval' => 30,
            'heartbeat_idle_time' => 120,
            'open_websocket_close_frame' => true,
            'enable_coroutine' => true,
            'max_coroutine' => 3000,
            'max_conn' => $maxConn,  // 使用计算后的值
            'max_request' => 5000,
            'dispatch_mode' => 2,
            'daemonize' => false,
            'log_file' => ROOT_PATH . '/Logs/swoole.log',
            'log_level' => 1,
            'pid_file' => ROOT_PATH . '/Logs/server.pid'
        ]);
    }

    /**
     * 处理HTTP请求 - 返回index.html及上传文件
     */
    public function onRequest(Request $request, Response $response): void
    {
        $response->header('Server', 'IIS/10.0');
        $path = $request->server['request_uri'] ?? '/';

        if ($path === '/' || $path === '') {
            $indexFile = ROOT_PATH . '/Public/index.html';

            if (file_exists($indexFile)) {
                $response->header('Content-Type', 'text/html; charset=utf-8');
                $response->sendfile($indexFile);
                Logger::debug("HTTP 200 - 返回index.html");
            } else {
                $response->status(500);
                $response->header('Content-Type', 'text/html; charset=utf-8');
                $response->end('index.html文件未找到');
                Logger::error("HTTP 500 - index.html文件未找到");
            }
        } elseif ($path === '/app.js') {
            $jsFile = ROOT_PATH . '/Public/app.js';

            if (file_exists($jsFile)) {
                $response->header('Content-Type', 'application/javascript; charset=utf-8');
                $response->sendfile($jsFile);
                Logger::debug("HTTP 200 - 返回app.js");
            } else {
                $response->status(404);
                $response->header('Content-Type', 'text/plain; charset=utf-8');
                $response->end('app.js文件未找到');
                Logger::error("HTTP 404 - app.js文件未找到");
            }
        } elseif ($path === '/style.css') {
            $cssFile = ROOT_PATH . '/Public/style.css';

            if (file_exists($cssFile)) {
                $response->header('Content-Type', 'text/css; charset=utf-8');
                $response->sendfile($cssFile);
                Logger::debug("HTTP 200 - 返回style.css");
            } else {
                $response->status(404);
                $response->header('Content-Type', 'text/plain; charset=utf-8');
                $response->end('style.css文件未找到');
                Logger::error("HTTP 404 - style.css文件未找到");
            }
        } elseif ($path === '/api/upload') {
            $UserToken = $request->header['token'] ?? '';
            if (!$UserToken || !$this->gameCore->getUserManager()->validateToken($UserToken)) {
                $response->status(401);
                $response->header('Content-Type', 'application/json; charset=utf-8');
                $response->end(json_encode(['error' => 'Unauthorized']));
                return;
            }

            if (isset($request->files['file'])) {
                $file = $request->files['file'];
                $allowedTypes = ConfigManager::get('server.upload.allowed_types', ['image/jpeg', 'image/png', 'image/gif']);
                $allowedExtensions = ConfigManager::get('server.upload.allowed_extensions', ['jpg', 'jpeg', 'png', 'gif']);
                $uploadDir = ConfigManager::get('server.upload.upload_dir', ROOT_PATH . '/Uploads');
                $maxSize = ConfigManager::get('server.upload.max_size', 5 * 1024 * 1024);

                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }

                if ($file['size'] > $maxSize) {
                    $response->status(400);
                    $response->header('Content-Type', 'application/json; charset=utf-8');
                    $response->end(json_encode(['error' => 'File size exceeds limit']));
                    return;
                }

                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $realType = $finfo->file($file['tmp_name']);
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

                if (!in_array($realType, $allowedTypes) || !in_array($ext, $allowedExtensions)) {
                    $response->status(400);
                    $response->header('Content-Type', 'application/json; charset=utf-8');
                    $response->end(json_encode(['error' => 'File type not allowed']));
                    return;
                }

                $md5 = md5_file($file['tmp_name']);
                $mimeParts = explode('/', $realType, 2);
                $mimeExt = isset($mimeParts[1]) ? $mimeParts[1] : $ext;
                $saveName = $md5 . '.' . $mimeExt;
                $filePath = $uploadDir . '/' . $saveName;

                move_uploaded_file($file['tmp_name'], $filePath);

                $response->header('Content-Type', 'application/json; charset=utf-8');
                $response->end(json_encode(['success' => true, 'file_path' => '/Uploads/' . $saveName]));
            } else {
                $response->status(400);
                $response->header('Content-Type', 'application/json; charset=utf-8');
                $response->end(json_encode(['error' => 'No file uploaded']));
            }
        } elseif (preg_match('/^\/Uploads\/.*\.(jpg|jpeg|png|gif|webp|pdf|txt|zip|doc|docx)$/i', $request->server['request_uri'])) {
            $filePath = ROOT_PATH . $request->server['request_uri'];
            if (file_exists($filePath)) {
                $response->header('Content-Type', mime_content_type($filePath));
                $response->sendfile($filePath);
            } else {
                $response->status(404);
                $response->header('Content-Type', 'text/html; charset=utf-8');
                $response->end('File not found');
            }
        } else {
            $response->status(404);
            $response->header('Content-Type', 'text/html; charset=utf-8');
            $response->end('Not Found');
        }
    }

    public function onStart(Server $server): void
    {
        Logger::serverStart($server->host, $server->port);
    }

    public function onOpen(Server $server, Request $request): void
    {
        $fd = $request->fd;
        $token = $request->get['token'] ?? '';
        $user = null;

        if ($token) {
            $user = $this->validateToken($token, $fd);
        }

        Logger::connection($fd, $user['nickname'] ?? null);

        if ($user) {
            $this->gameCore->initPlayerStats($fd, $user['id']);
        }

        $isAdmin = $user ? $this->gameCore->getUserManager()->isAdmin($user['id']) : false;

        $bootstrap = [
            'type' => MessageType::BOOTSTRAP->value,
            'fd' => $fd,
            'server_time' => time() * 1000,
            'user' => $user,
            'is_admin' => $isAdmin,
            'commands' => $this->getAvailableCommands()
        ];
        $server->push($fd, json_encode($bootstrap));

        if ($user) {
            $this->gameCore->restorePlayerSession($fd, (int)$user['id']);
        }

        if ($user) {
            $welcome = [
                'type' => MessageType::SYSTEM->value,
                'message' => "欢迎回来，{$user['nickname']}！",
                'user' => $user
            ];
        } else {
            $welcome = [
                'type' => MessageType::SYSTEM->value,
                'message' => "请先登录后再进入游戏",
                'commands' => ['login', 'register']
            ];
        }

        $roomList = $this->gameCore->getRoomList();
        $server->push($fd, json_encode([
            'type' => MessageType::ROOM_LIST->value,
            'rooms' => $roomList
        ]));

        $server->push($fd, json_encode($welcome));
    }

    public function onMessage(Server $server, Frame $frame): void
    {
        $fd = $frame->fd;
        $data = json_decode($frame->data, true);

        Logger::debug("收到客户端消息", ['fd' => $fd, 'data' => $data]);

        if (!isset($data['action'])) {
            Logger::warning("FD:{fd} 无效的消息格式: {data}", ['fd' => $fd, 'data' => $data]);
            $this->gameCore->sendError($fd, 'Invalid message format');
            return;
        }

        $debugPrefix = ConfigManager::get('server.debug_prefix');
        if (isset($data['message']) && $debugPrefix && strpos($data['message'], $debugPrefix) === 0) {
            if (!$this->gameCore->isAdminFd($fd)) {
                $this->gameCore->sendError($fd, '无权限执行调试命令');
                return;
            }

            $command = substr($data['message'], strlen($debugPrefix));
            $parts = explode(' ', $command);

            Logger::debugInfo("执行调试命令", [
                'fd' => $fd,
                'command' => $command,
                'prefix' => $debugPrefix
            ]);

            $debugInfo = $this->gameCore->handleDebugCommand(
                $data['message'],
                $parts,
                $fd
            );
            $this->gameCore->sendMessage($fd, $debugInfo);
            return;
        }

        try {
            $action = GameAction::tryFrom($data['action']);

            if (!$action) {
                Logger::warning("未知的操作类型", ['fd' => $fd, 'action' => $data['action']]);
                $this->gameCore->sendError($fd, 'Unknown action: ' . $data['action']);
                return;
            }

            $redis = $this->db->getRedis();
            $userId = $redis->hGet("fd_to_user", (string)$fd);
            $unauthAllowed = in_array($action, [GameAction::LOGIN, GameAction::REGISTER, GameAction::PING], true);
            if (!$userId && !$unauthAllowed) {
                $this->gameCore->sendError($fd, '请先登录');
                return;
            }

            $this->handleAction($fd, $action, $data);
        } catch (\Exception $e) {
            Logger::error("处理消息时发生异常", ['fd' => $fd, 'error' => $e->getMessage()]);
            $this->gameCore->sendError($fd, 'Server error: ' . $e->getMessage());
        }
    }

    private function handleAction(int $fd, GameAction $action, array $data): void
    {
        $userManager = $this->gameCore->getUserManager();
        $roomId = $this->gameCore->getPlayerRoom($fd);

        Logger::debug("处理动作", [
            'fd' => $fd,
            'action' => $action->value,
            'room_id' => $roomId,
            'data' => $data
        ]);

        switch ($action) {
            case GameAction::REGISTER:
                Logger::info("FD:{fd} 用户:{username} 注册尝试", ['fd' => $fd, 'username' => $data['username'] ?? '']);
                $result = $userManager->register(
                    $data['username'] ?? '',
                    $data['password'] ?? '',
                    $data['nickname'] ?? ''
                );
                $this->handleRegisterResult($fd, $result);
                break;

            case GameAction::LOGIN:
                Logger::info("FD:{fd} 用户:{username} 登录尝试", ['fd' => $fd, 'username' => $data['username'] ?? '']);
                $result = $userManager->login($data['username'] ?? '', $data['password'] ?? '');
                $this->handleLoginResult($fd, $result);
                break;

            case GameAction::LOGOUT:
                Logger::info("用户登出", ['fd' => $fd]);
                $this->handleLogout($fd);
                break;

            case GameAction::PROFILE:
                Logger::debug("{fd} 查看个人资料", ['fd' => $fd]);
                $this->handleProfile($fd);
                break;

            case GameAction::CREATE_ROOM:
                if ($this->gameCore->getPlayerRoom($fd)) {
                    Logger::warning("FD:{fd} 已在房间中，无法创建新房间", ['fd' => $fd]);
                    $this->gameCore->sendError($fd, '你已经在一个房间里了。请先离开当前房间。');
                    return;
                }
                Logger::gameEvent('创建房间', ['fd' => $fd]);
                $result = $this->gameCore->createRoom($fd);
                if (isset($result['room_id'])) {
                    $this->gameCore->sendMessage($fd, [
                        'type' => MessageType::CREATE_ROOM->value,
                        'room_id' => $result['room_id'],
                        'message' => "房间创建成功，房间ID: {$result['room_id']}",
                        'room_info' => $result['room_info'] ?? null
                    ]);
                    $this->gameCore->sendDrawHistory($fd, $result['room_id']);
                } else {
                    $this->gameCore->sendError($fd, '房间创建失败');
                }
                $this->broadcastRoomList();
                break;

            case GameAction::ROOM_LIST:
                Logger::debug("{fd} 请求房间列表", ['fd' => $fd]);
                $rooms = $this->gameCore->getRoomList();
                $this->gameCore->sendMessage($fd, [
                    'type' => MessageType::ROOM_LIST->value,
                    'rooms' => $rooms
                ]);
                break;

            case GameAction::JOIN:
                $targetRoomId = $data['room_id'] ?? '';
                Logger::gameEvent('玩家加入房间', [
                    'fd' => $fd,
                    'room_id' => $targetRoomId
                ]);

                $result = $this->gameCore->joinRoom($fd, $targetRoomId);

                if ($result['success'] ?? false) {
                    $this->gameCore->sendMessage($fd, [
                        'type' => 'join_success',
                        'room_id' => $targetRoomId,
                        'room_info' => $result['room_info'] ?? null
                    ]);
                    $this->gameCore->sendDrawHistory($fd, $targetRoomId);

                    $this->broadcastRoomList();
                } else {
                    $this->gameCore->sendError($fd, $result['error'] ?? '加入房间失败');
                }
                break;

            case GameAction::START_GAME:
                $targetRoomId = $data['room_id'] ?? $roomId;
                Logger::gameEvent('开始游戏', ['fd' => $fd, 'room_id' => $targetRoomId]);

                $force = $this->gameCore->isAdminFd($fd);
                $result = $this->gameCore->startGame($fd, $targetRoomId, $force);

                if (!$result['success'] ?? true) {
                    $this->gameCore->sendError($fd, $result['error'] ?? '开始游戏失败');
                }
                break;

            case GameAction::PAINTER_JUDGE:
                $targetRoomId = $data['room_id'] ?? $roomId;
                $selectedFd = $data['selected_fd'] ?? 0;

                Logger::gameEvent('画师判决', [
                    'fd' => $fd,
                    'room_id' => $targetRoomId,
                    'selected_fd' => $selectedFd
                ]);

                $result = $this->gameCore->painterJudge($fd, $targetRoomId, $selectedFd);

                if (!$result['success'] ?? true) {
                    $this->gameCore->sendError($fd, $result['error'] ?? '判决失败');
                }
                break;

            case GameAction::DRAW_BATCH:
                if ($roomId) {
                    $this->gameCore->handleDrawBatch($fd, $data['data'] ?? []);
                }
                break;

            case GameAction::GUESS:
                if ($roomId) {
                    $guess = $data['guess'] ?? $data['message'] ?? '';
                    $result = $this->gameCore->handleGuess($fd, $roomId, $guess);

                    if (!$result['success'] ?? true) {
                        $this->gameCore->sendError($fd, $result['error'] ?? '猜测失败');
                    }
                }
                break;

            case GameAction::STATUS:
                Logger::debug("{fd} 查看游戏状态", ['fd' => $fd]);
                if ($roomId) {
                    $roomInfo = $this->gameCore->getRoomInfo($roomId);
                    if ($roomInfo) {
                        $this->gameCore->sendMessage($fd, [
                            'type' => MessageType::STATUS->value,
                            'room_info' => $roomInfo
                        ]);
                    } else {
                        $this->gameCore->sendError($fd, '房间不存在');
                    }
                } else {
                    $this->gameCore->sendError($fd, '你不在任何房间中');
                }
                break;

            case GameAction::STATS:
                Logger::debug("{fd} 查看个人统计", ['fd' => $fd]);
                $stats = $this->gameCore->getPlayerStats($fd);
                $this->gameCore->sendMessage($fd, $stats);
                break;

            case GameAction::LEADERBOARD:
                Logger::debug("{fd} 查看排行榜", ['fd' => $fd]);
                $leaderboard = $userManager->getLeaderboard();
                $this->gameCore->sendMessage($fd, [
                    'type' => MessageType::LEADERBOARD->value,
                    'leaderboard' => $leaderboard
                ]);
                break;

            case GameAction::CHAT:
                Logger::chatMessage($fd, $data['message'] ?? '', $roomId ?? 'unknown');
                $result = $this->gameCore->handleChat(
                    $fd,
                    $data['message'] ?? '',
                    $data['token'] ?? ''
                );
                if (isset($result['error'])) {
                    $this->gameCore->sendError($fd, $result['error']);
                } else {
                    $this->gameCore->handleChatGuess($fd, $data['message'] ?? '');
                }
                break;

            case GameAction::LEAVE:
                Logger::gameEvent('玩家离开房间', ['fd' => $fd]);
                $this->gameCore->leaveRoom($fd);
                $this->broadcastRoomList();
                break;

            case GameAction::CLEAR_CANVAS:
                if ($roomId) {
                    $result = $this->gameCore->clearCanvas($fd, $roomId);
                    if (!($result['success'] ?? false)) {
                        $this->gameCore->sendError($fd, $result['message'] ?? '清空失败');
                    }
                }
                break;

            case GameAction::IMPORT_IMAGE:
                if ($roomId) {
                    $filePath = $data['file_path'] ?? '';
                    $result = $this->gameCore->importImage($fd, $roomId, $filePath);
                    if (!($result['success'] ?? false)) {
                        $this->gameCore->sendError($fd, $result['message'] ?? '导入失败');
                    }
                }
                break;

            case GameAction::ADMIN:
                $result = $this->gameCore->handleAdminCommand($fd, $data);
                $this->gameCore->sendMessage($fd, $result);
                break;

            case GameAction::PING:
                $this->gameCore->sendMessage($fd, [
                    'type' => 'pong',
                    'time' => $data['time'] ?? time() * 1000,
                    'server_time' => time() * 1000
                ]);
                return;
        }
    }

    private function handleRegisterResult(int $fd, array $result): void
    {
        if ($result['success']) {
            Logger::info("FD:{fd} 用户注册成功，用户ID: {user_id}", [
                'fd' => $fd,
                'user_id' => $result['user_id']
            ]);
            $this->gameCore->sendMessage($fd, [
                'type' => MessageType::REGISTER_SUCCESS->value,
                'message' => $result['message']
            ]);
        } else {
            Logger::warning("FD:{fd} 用户注册失败: {error}", ['fd' => $fd, 'error' => $result['message']]);
            $this->gameCore->sendError($fd, $result['message'], 'reg');
        }
    }

    private function handleLoginResult(int $fd, array $result): void
    {
        if ($result['success']) {
            $user = $result['user'];
            $token = $result['token'];

            if ($this->gameCore->getUserManager()->createSession($user['id'], $token, $fd)) {
                $redis = $this->db->getRedis();
                $redis->setex("session:{$token}", 7 * 24 * 3600, json_encode($user));
                $redis->hSet("fd_to_user", (string)$fd, $user['id']);

                $this->gameCore->initPlayerStats($fd, $user['id']);

                $isAdmin = $this->gameCore->getUserManager()->isAdmin($user['id']);

                Logger::info("FD:{fd} 用户:{username} 登录成功", [
                    'fd' => $fd,
                    'user_id' => $user['id'],
                    'username' => $user['username']
                ]);

                $this->gameCore->sendMessage($fd, [
                    'type' => MessageType::LOGIN_SUCCESS->value,
                    'message' => "登录成功！欢迎回来，{$user['nickname']}",
                    'user' => $user,
                    'token' => $token,
                    'is_admin' => $isAdmin
                ]);
            } else {
                Logger::error("创建会话失败", ['fd' => $fd, 'user_id' => $user['id']]);
                $this->gameCore->sendError($fd, '登录失败，请重试', 'login');
            }
        } else {
            Logger::warning("用户登录失败", ['fd' => $fd, 'error' => $result['message']]);
            $this->gameCore->sendError($fd, $result['message'], 'login');
        }
    }

    private function handleLogout(int $fd): void
    {
        $this->gameCore->getUserManager()->logout($fd);

        $redis = $this->db->getRedis();
        $redis->hDel("fd_to_user", (string)$fd);

        $this->gameCore->leaveRoom($fd);
        $this->gameCore->removePlayerStats($fd);

        Logger::info("用户登出成功", ['fd' => $fd]);

        $this->gameCore->sendMessage($fd, [
            'type' => MessageType::LOGOUT_SUCCESS->value,
            'message' => '已退出登录'
        ]);
    }

    private function handleProfile(int $fd): void
    {
        $redis = $this->db->getRedis();
        $userId = $redis->hGet("fd_to_user", (string)$fd);

        if (!$userId) {
            Logger::warning("未登录用户尝试查看资料", ['fd' => $fd]);
            $this->gameCore->sendError($fd, '请先登录');
            return;
        }

        $profile = $this->gameCore->getUserManager()->getProfile((int)$userId);

        if ($profile) {
            $this->gameCore->sendMessage($fd, [
                'type' => MessageType::PROFILE->value,
                'profile' => $profile
            ]);
        } else {
            Logger::error("获取用户资料失败", ['fd' => $fd, 'user_id' => $userId]);
            $this->gameCore->sendError($fd, '用户资料获取失败');
        }
    }

    private function validateToken(string $token, int $fd): ?array
    {
        $user = $this->gameCore->getUserManager()->validateToken($token);

        if ($user) {
            $this->gameCore->getUserManager()->updateSessionFd($token, $fd);

            $redis = $this->db->getRedis();
            $redis->setex("session:{$token}", 7 * 24 * 3600, json_encode($user));
            $redis->hSet("fd_to_user", (string)$fd, $user['id']);

            Logger::debug("Token验证成功", [
                'fd' => $fd,
                'user_id' => $user['id'],
                'username' => $user['username']
            ]);

            return $user;
        }

        Logger::warning("Token验证失败", ['fd' => $fd, 'token' => substr($token, 0, 10) . '...']);
        return null;
    }

    public function onClose(Server $server, int $fd): void
    {
        $redis = $this->db->getRedis();
        $userId = $redis->hGet("fd_to_user", (string)$fd);
        $username = null;
        if ($userId) {
            $profile = $this->gameCore->getUserManager()->getProfile((int)$userId);
            $username = $profile['nickname'] ?? null;
        }
        Logger::disconnection($fd, $username);
        $this->gameCore->handleDisconnect($fd, $userId ? (int)$userId : null);
        $this->db->getRedis()->hDel('fd_to_user', (string)$fd);
    }

    /**
     * 广播房间列表给所有在线玩家
     */
    private function broadcastRoomList(): void
    {
        $rooms = $this->gameCore->getRoomList();
        $message = json_encode([
            'type' => MessageType::ROOM_LIST->value,
            'rooms' => $rooms
        ]);

        foreach ($this->server->connections as $fd) {
            if ($this->server->exists($fd) && $this->server->isEstablished($fd)) {
                $this->server->push($fd, $message);
            }
        }
    }

    private function getAvailableCommands(): array
    {
        return [
            'register [username] [password] [nickname] - 注册账号',
            'login [username] [password] - 登录账号',
            'create_room - 创建房间',
            'join [room_id] - 加入房间',
            'start_game - 开始游戏（房主）',
            'draw_batch - 绘画数据（画师）',
            'chat [message] - 发送聊天消息',
            'status - 查看游戏状态',
            'stats - 查看个人统计',
            'leaderboard - 查看排行榜',
            'profile - 查看个人资料',
            'logout - 退出登录',
            'leave - 离开房间',
            'clear_canvas - 清空画布（画师）'
        ];
    }
}
