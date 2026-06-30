<?php

namespace GameHub\Core;

use Swoole\WebSocket\Server;
use GameHub\Core\Traits\BroadcastTrait;
use GameHub\Core\Traits\RoomTrait;
use GameHub\Core\Traits\PlayerTrait;
use GameHub\Core\Functions\UserManager;
use GameHub\Core\Functions\DebugManager;
use GameHub\Core\Functions\ChatManager;
use GameHub\Core\Functions\DatabaseManager;
use GameHub\Enums\GamePhase;
use GameHub\Enums\MessageType;
use GameHub\Utils\Logger;
use GameHub\Utils\DeepSeekWordGenerator;

class GameCore
{
    use BroadcastTrait, RoomTrait, PlayerTrait;

    private DatabaseManager $db;
    private UserManager $userManager;
    private DebugManager $debugManager;
    private ChatManager $chatManager;
    private DrawingManager $drawingManager;
    private DeepSeekWordGenerator $wordGenerator;

    protected Server $server;
    protected array $rooms = [];
    protected array $playerStats = [];
    protected array $playerRoomMap = [];

    private array $mutedUsers = [];
    private array $mutedFds = [];
    private array $offlinePlayers = [];

    private const RECONNECT_GRACE_SECONDS = 60;

    public function __construct(Server $server, DatabaseManager $db)
    {
        $this->server = $server;
        $this->db = $db;

        $this->userManager = new UserManager($db);
        $this->debugManager = new DebugManager($db, $this->rooms, $this->playerStats, $this->playerRoomMap, $server, $this);
        $this->chatManager = new ChatManager($this->rooms, $this->playerRoomMap, $server);
        $this->drawingManager = new DrawingManager($this->rooms, $server);
        $this->wordGenerator = new DeepSeekWordGenerator();

        Logger::info("GameCore 初始化完成");
    }

    // ==================== 用户管理相关 ====================
    public function getUserManager(): UserManager
    {
        return $this->userManager;
    }

    public function isAdminFd(int $fd): bool
    {
        $userId = $this->getUserIdByFd($fd);
        return $userId ? $this->userManager->isAdmin($userId) : false;
    }

    public function getUserIdByFd(int $fd): ?int
    {
        $redis = $this->db->getRedis();
        $userId = $redis->hGet("fd_to_user", (string)$fd);
        return $userId ? (int)$userId : null;
    }

    public function removePlayerStats(int $fd): void
    {
        if (isset($this->playerStats[$fd])) {
            unset($this->playerStats[$fd]);
            Logger::debug("移除玩家统计信息", ['fd' => $fd]);
        }
    }

    public function handleDisconnect(int $fd, ?int $userId): void
    {
        if (!$userId || !isset($this->playerRoomMap[$fd])) {
            $this->leaveRoom($fd);
            $this->removePlayerStats($fd);
            return;
        }

        $roomId = $this->playerRoomMap[$fd];
        if (!isset($this->rooms[$roomId]['players'][$fd])) {
            $this->removePlayerStats($fd);
            return;
        }

        $room = &$this->rooms[$roomId];
        $playerSnapshot = $room['players'][$fd];
        $playerSnapshot['online'] = false;
        $playerSnapshot['last_seen'] = time();

        $wasPainter = $playerSnapshot['is_painter'] ?? false;

        if (!empty($room['correct_guessers'])) {
            $room['correct_guessers'] = array_values(array_filter($room['correct_guessers'], fn($f) => $f !== $fd));
        }

        unset($room['players'][$fd]);
        unset($this->playerRoomMap[$fd]);

        $statsSnapshot = $this->playerStats[$fd] ?? null;
        unset($this->playerStats[$fd]);

        $this->offlinePlayers[$userId] = [
            'room_id' => $roomId,
            'player' => $playerSnapshot,
            'stats' => $statsSnapshot,
            'left_at' => time()
        ];

        $this->recordRoomEvent($roomId, 'player_offline', [
            'fd' => $fd,
            'user_id' => $userId,
            'name' => $playerSnapshot['user_info']['nickname'] ?? ("玩家{$fd}")
        ]);

        if (!empty($room['players'])) {
            if (($room['owner_fd'] ?? null) === $fd || ($room['owner_user_id'] ?? null) === $userId) {
                $newOwner = array_key_first($room['players']);
                $room['owner_fd'] = $newOwner;
                $room['owner_user_id'] = $room['players'][$newOwner]['user_id'] ?? null;
                $room['owner_info'] = $room['players'][$newOwner]['user_info'] ?? null;
                $this->broadcastToRoom($roomId, [
                    'type' => MessageType::SYSTEM->value,
                    'message' => "房主已转移给 " . $this->getPlayerDisplayName($newOwner, $roomId)
                ]);
            }
        }

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => ($playerSnapshot['user_info']['nickname'] ?? "玩家{$fd}") . ' 掉线了，等待重连',
            'room_info' => $this->getRoomInfo($roomId)
        ]);

        if ($wasPainter && $room['phase'] !== GamePhase::WAITING) {
            $this->handlePainterLeft($roomId);
        }

        \Swoole\Timer::after(self::RECONNECT_GRACE_SECONDS * 1000, function () use ($userId, $roomId) {
            $offline = $this->offlinePlayers[$userId] ?? null;
            if (!$offline || $offline['room_id'] !== $roomId) {
                return;
            }

            $this->recordRoomEvent($roomId, 'player_offline_timeout', [
                'user_id' => $userId
            ]);

            unset($this->offlinePlayers[$userId]);

            if (isset($this->rooms[$roomId]) && empty($this->rooms[$roomId]['players'])) {
                $this->writeRoomAuditLog($roomId, 'room_empty_timeout');
                $this->drawingManager->clearRoomHistory($roomId);
                unset($this->rooms[$roomId]);
            }
        });
    }

    public function restorePlayerSession(int $newFd, int $userId): bool
    {
        $offline = $this->offlinePlayers[$userId] ?? null;
        if (!$offline) {
            return false;
        }

        $roomId = $offline['room_id'];
        if (!isset($this->rooms[$roomId])) {
            unset($this->offlinePlayers[$userId]);
            return false;
        }

        $room = &$this->rooms[$roomId];
        $player = $offline['player'];
        $player['fd'] = $newFd;
        $player['online'] = true;
        $player['last_seen'] = time();

        $room['players'][$newFd] = $player;
        $this->playerRoomMap[$newFd] = $roomId;

        if ($room['owner_user_id'] && ($player['user_id'] ?? null) === $room['owner_user_id']) {
            $room['owner_fd'] = $newFd;
        }

        if (!empty($offline['stats'])) {
            $this->playerStats[$newFd] = $offline['stats'];
        } else {
            $this->initPlayerStats($newFd, $userId);
        }

        unset($this->offlinePlayers[$userId]);

        $this->recordRoomEvent($roomId, 'player_reconnect', [
            'new_fd' => $newFd,
            'user_id' => $userId
        ]);

        $this->sendMessage($newFd, [
            'type' => 'join_success',
            'room_id' => $roomId,
            'room_info' => $this->getRoomInfo($roomId)
        ]);

        $this->sendDrawHistory($newFd, $roomId);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => $this->getPlayerDisplayName($newFd, $roomId) . ' 已重新连接',
            'room_info' => $this->getRoomInfo($roomId)
        ], $newFd);

        return true;
    }

    public function sendDrawHistory(int $fd, string $roomId): void
    {
        $this->drawingManager->sendHistory($roomId, $fd);
    }

    private function recordRoomEvent(string $roomId, string $event, array $payload = []): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $this->rooms[$roomId]['game_history'][] = [
            'time' => date('Y-m-d H:i:s'),
            'event' => $event,
            'payload' => $payload
        ];
    }

    // ==================== 房间管理相关 ====================
    public function createRoom(int $fd): array
    {
        if (isset($this->playerRoomMap[$fd])) {
            Logger::debug("创建房间前让玩家离开当前房间", [
                'fd' => $fd,
                'old_room' => $this->playerRoomMap[$fd]
            ]);
            $this->leaveRoom($fd);
        }

        $roomId = uniqid(rand(1000, 9999) . '_');

        $userId = $this->playerStats[$fd]['user_id'] ?? null;
        $userInfo = $userId ? $this->userManager->getProfile($userId) : null;

        $room = $this->createNewRoom();
        $room['owner_fd'] = $fd;
        $room['owner_user_id'] = $userId;
        $room['owner_info'] = $userInfo;
        $this->rooms[$roomId] = $room;

        $this->recordRoomEvent($roomId, 'room_created', [
            'owner_fd' => $fd,
            'owner_user_id' => $userId,
            'owner_name' => $userInfo['nickname'] ?? null
        ]);

        Logger::debug("房间创建成功，准备让房主加入", [
            'room_id' => $roomId,
            'owner_fd' => $fd
        ]);

        $joinResult = $this->joinRoom($fd, $roomId, true, true);

        if (!$joinResult['success']) {
            Logger::error("房主加入自己创建的房间失败", [
                'fd' => $fd,
                'room_id' => $roomId,
                'error' => $joinResult['error'] ?? '未知错误'
            ]);
            unset($this->rooms[$roomId]);
            return ['error' => '加入房间失败'];
        }

        Logger::roomOperation("创建房间", [
            'room_id' => $roomId,
            'owner_fd' => $fd,
            'owner_name' => $this->getPlayerDisplayName($fd, $roomId)
        ]);

        return ['room_id' => $roomId, 'room_info' => $this->getRoomInfo($roomId)];
    }

    public function getRoomList(): array
    {
        $roomList = [];
        foreach ($this->rooms as $roomId => $room) {
            $roomList[] = $this->getRoomInfo($roomId);
        }
        return $roomList;
    }

    /**
     * 加入房间
     */
    public function joinRoom(int $fd, string $roomId, bool $isOwner = false, bool $skipLeaveCheck = false): array
    {
        if (isset($this->playerRoomMap[$fd]) && $this->playerRoomMap[$fd] === $roomId) {
            return [
                'success' => true,
                'room_id' => $roomId,
                'already_in_room' => true,
                'room_info' => $this->getRoomInfo($roomId)
            ];
        }

        if (!$skipLeaveCheck && isset($this->playerRoomMap[$fd])) {
            $this->leaveRoom($fd);
        }

        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'error' => '房间不存在'];
        }

        $room = &$this->rooms[$roomId];

        if (isset($room['players'][$fd])) {
            return [
                'success' => true,
                'room_id' => $roomId,
                'already_in_room' => true,
                'room_info' => $this->getRoomInfo($roomId)
            ];
        }

        if (count($room['players']) >= 8) {
            return ['success' => false, 'error' => '房间已满'];
        }

        if ($room['phase'] !== GamePhase::WAITING && !$isOwner) {
            return ['success' => false, 'error' => '游戏已开始，无法加入'];
        }

        $userId = $this->playerStats[$fd]['user_id'] ?? null;
        $userInfo = $userId ? $this->userManager->getProfile($userId) : null;

        $room['players'][$fd] = [
            'fd' => $fd,
            'user_id' => $userId,
            'user_info' => $userInfo,
            'score' => 0,
            'is_painter' => false,
            'has_guessed_correct' => false,
            'guess_count' => 0,
            'joined_at' => time(),
            'online' => true,
            'last_seen' => time()
        ];

        $this->playerRoomMap[$fd] = $roomId;

        $displayName = $this->getPlayerDisplayName($fd, $roomId);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::PLAYER_JOINED->value,
            'message' => "{$displayName} 加入了房间",
            'room_info' => $this->getRoomInfo($roomId)
        ]);

        $this->recordRoomEvent($roomId, 'player_join', [
            'fd' => $fd,
            'user_id' => $userId,
            'name' => $displayName
        ]);

        Logger::roomOperation("玩家成功加入房间", [
            'fd' => $fd,
            'room_id' => $roomId,
            'display_name' => $displayName,
            'player_count' => count($room['players'])
        ]);

        return [
            'success' => true,
            'room_id' => $roomId,
            'room_info' => $this->getRoomInfo($roomId)
        ];
    }

    public function leaveRoom(int $fd): void
    {
        if (!isset($this->playerRoomMap[$fd])) {
            return;
        }

        $roomId = $this->playerRoomMap[$fd];
        $userId = $this->playerStats[$fd]['user_id'] ?? null;
        if ($userId && isset($this->offlinePlayers[$userId])) {
            unset($this->offlinePlayers[$userId]);
        }

        if (isset($this->rooms[$roomId]['players'][$fd])) {
            $displayName = $this->getPlayerDisplayName($fd, $roomId);
            $room = &$this->rooms[$roomId];

            if (!empty($room['correct_guessers'])) {
                $room['correct_guessers'] = array_values(array_filter($room['correct_guessers'], fn($f) => $f !== $fd));
            }

            $wasPainter = ($room['current_painter_fd'] ?? null) === $fd;
            $leftUserId = $room['players'][$fd]['user_id'] ?? ($this->playerStats[$fd]['user_id'] ?? null);
            unset($room['players'][$fd]);

            Logger::roomOperation("玩家离开房间", [
                'fd' => $fd,
                'room_id' => $roomId,
                'display_name' => $displayName
            ]);

            $this->recordRoomEvent($roomId, 'player_leave', [
                'fd' => $fd,
                'user_id' => $leftUserId,
                'name' => $displayName
            ]);

            $this->broadcastToRoom($roomId, [
                'type' => MessageType::PLAYER_LEFT->value,
                'message' => "{$displayName} 离开了房间",
                'room_info' => $this->getRoomInfo($roomId)
            ]);

            if (empty($room['players'])) {
                $this->writeRoomAuditLog($roomId, 'room_empty');
                $this->drawingManager->clearRoomHistory($roomId);
                unset($this->rooms[$roomId]);
                Logger::roomOperation("房间被销毁", ['room_id' => $roomId]);
            } else {
                if ($room['owner_fd'] === $fd) {
                    $newOwner = array_key_first($room['players']);
                    $room['owner_fd'] = $newOwner;
                    $this->broadcastToRoom($roomId, [
                        'type' => MessageType::SYSTEM->value,
                        'message' => "房主已转移给 " . $this->getPlayerDisplayName($newOwner, $roomId)
                    ]);
                }

                if ($wasPainter && $room['phase'] !== GamePhase::WAITING) {
                    $this->handlePainterLeft($roomId);
                }

                if (count($room['players']) < 2 && $room['phase'] !== GamePhase::WAITING) {
                    $this->endGame($roomId, '人数不足，游戏结束');
                }
            }
        }

        unset($this->playerRoomMap[$fd]);
        $this->sendSystemMessage($fd, '你已离开房间');
    }

    public function startGame(int $fd, string $roomId, bool $force = false): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'error' => '房间不存在'];
        }

        $room = &$this->rooms[$roomId];

        if (!$force && $room['owner_fd'] !== $fd) {
            return ['success' => false, 'error' => '只有房主可以开始游戏'];
        }

        if (count($room['players']) < 2) {
            return ['success' => false, 'error' => '至少需要2名玩家'];
        }

        if ($room['phase'] !== GamePhase::WAITING) {
            return ['success' => false, 'error' => '游戏已开始'];
        }

        $room['game_start_time'] = time();
        $room['round_number'] = 1;
        $room['phase'] = GamePhase::PICKING_PAINTER;
        $room['phase_updated_at'] = time();

        $this->recordRoomEvent($roomId, 'game_start', [
            'owner_fd' => $room['owner_fd'],
            'players' => array_values(array_map(fn($p) => $p['fd'], $room['players']))
        ]);

        $playerFds = array_keys($room['players']);
        $painterFd = $playerFds[array_rand($playerFds)];

        $room['current_painter_fd'] = $painterFd;
        foreach ($room['players'] as $pfd => &$player) {
            $player['is_painter'] = ($pfd === $painterFd);
            $player['score'] = 0;
            $player['guess_count'] = 0;
            $player['has_guessed_correct'] = false;
        }

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::GAME_START->value,
            'message' => '游戏开始！',
            'painter_fd' => $painterFd,
            'painter_name' => $this->getPlayerDisplayName($painterFd, $roomId),
            'room_info' => $this->getRoomInfo($roomId)
        ]);

        $this->startNewRound($roomId);

        return ['success' => true];
    }

    public function painterJudge(int $fd, string $roomId, int $selectedFd): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'error' => '房间不存在'];
        }

        $room = &$this->rooms[$roomId];

        if ($room['phase'] !== GamePhase::JUDGING) {
            return ['success' => false, 'error' => '当前不是判决阶段'];
        }

        if ($room['current_painter_fd'] !== $fd) {
            return ['success' => false, 'error' => '只有画师可以判决'];
        }

        if (!in_array($selectedFd, $room['correct_guessers'])) {
            return ['success' => false, 'error' => '只能选择猜对的玩家'];
        }

        foreach ($room['correct_guessers'] as $guesserFd) {
            $room['players'][$guesserFd]['score'] += 10;
        }

        $room['players'][$fd]['score'] += 5;

        $room['game_history'][] = [
            'round' => $room['round_number'],
            'painter_fd' => $fd,
            'painter_name' => $this->getPlayerDisplayName($fd, $roomId),
            'word' => $room['current_word'],
            'correct_guessers' => array_map(fn($f) => $this->getPlayerDisplayName($f, $roomId), $room['correct_guessers']),
            'next_painter_fd' => $selectedFd,
            'next_painter_name' => $this->getPlayerDisplayName($selectedFd, $roomId)
        ];

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => sprintf(
                "画师选择了 %s 作为下一任画师！",
                $this->getPlayerDisplayName($selectedFd, $roomId)
            ),
            'selected_painter' => $selectedFd,
            'selected_painter_name' => $this->getPlayerDisplayName($selectedFd, $roomId),
            'scores' => $this->getRoomScores($roomId)
        ]);

        $room['players'][$fd]['is_painter'] = false;
        $room['players'][$selectedFd]['is_painter'] = true;
        $room['current_painter_fd'] = $selectedFd;

        $this->recordRoomEvent($roomId, 'painter_judge', [
            'painter_fd' => $fd,
            'selected_fd' => $selectedFd
        ]);

        $this->endRound($roomId, true);

        return ['success' => true];
    }

    public function handleDrawBatch(int $fd, array $data): void
    {
        if (!isset($this->playerRoomMap[$fd])) {
            return;
        }

        $roomId = $this->playerRoomMap[$fd];
        $room = $this->rooms[$roomId] ?? null;

        if (!$room || $room['phase'] !== GamePhase::PAINTING) {
            return;
        }

        if ($room['current_painter_fd'] !== $fd) {
            return;
        }

        $this->drawingManager->handleDrawBatch($roomId, $fd, $data);
    }

    public function handleGuess(int $fd, string $roomId, string $guess): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'error' => '房间不存在'];
        }

        $room = &$this->rooms[$roomId];

        if ($room['phase'] !== GamePhase::GUESSING) {
            return ['success' => false, 'error' => '当前不是猜测阶段'];
        }

        if ($room['current_painter_fd'] === $fd) {
            return ['success' => false, 'error' => '画师不能猜测'];
        }

        if ($room['players'][$fd]['has_guessed_correct'] ?? false) {
            return ['success' => false, 'error' => '你已经猜对了'];
        }

        $room['players'][$fd]['guess_count'] = ($room['players'][$fd]['guess_count'] ?? 0) + 1;

        $normalizedGuess = $this->normalizeText($guess);
        $normalizedWord = $this->normalizeText((string)$room['current_word']);

        if ($normalizedGuess === $normalizedWord) {
            $room['players'][$fd]['has_guessed_correct'] = true;
            $room['correct_guessers'][] = $fd;

            $this->recordRoomEvent($roomId, 'guess_correct', [
                'fd' => $fd,
                'name' => $this->getPlayerDisplayName($fd, $roomId),
                'word' => $room['current_word']
            ]);

            $this->broadcastToRoom($roomId, [
                'type' => MessageType::PLAYER_GUESS->value,
                'message' => sprintf(
                    '🎉 %s 猜对了！',
                    $this->getPlayerDisplayName($fd, $roomId)
                ),
                'player_fd' => $fd,
                'player_name' => $this->getPlayerDisplayName($fd, $roomId)
            ]);

            if (count($room['correct_guessers']) === count($room['players']) - 1) {
                $this->endGuessingPhase($roomId);
            }
        }

        return ['success' => true];
    }

    public function handleChat(int $fd, string $message, string $token = ''): array
    {
        if ($this->isMuted($fd)) {
            return ['success' => false, 'error' => '你已被禁言'];
        }

        Logger::chatMessage($fd, $message, $this->getPlayerRoom($fd) ?? 'unknown');
        return $this->chatManager->handleChat($fd, $message, $token, function ($token, $fd) {
            return $this->userManager->validateToken($token);
        });
    }

    public function handleChatGuess(int $fd, string $message): void
    {
        $roomId = $this->getPlayerRoom($fd);
        if (!$roomId) {
            return;
        }
        if (str_starts_with(trim($message), '/')) {
            return;
        }
        $room = $this->rooms[$roomId] ?? null;
        if ($room && $room['phase'] === GamePhase::GUESSING) {
            $this->handleGuess($fd, $roomId, $message);
        }
    }

    public function handleDebugCommand(string $command, array $parts, int $fd): array
    {
        Logger::debugInfo("执行调试命令", ['fd' => $fd, 'command' => $command]);
        return $this->debugManager->handleDebugCommand($command, $parts, $fd);
    }

    public function getPlayerStats(int $fd): array
    {
        if (!isset($this->playerStats[$fd])) {
            return [
                'type' => MessageType::PLAYER_STATS->value,
                'games_played' => 0,
                'games_won' => 0,
                'total_score' => 0,
                'best_score' => null
            ];
        }

        $stats = $this->playerStats[$fd];
        return [
            'type' => MessageType::PLAYER_STATS->value,
            'games_played' => $stats['games_played'] ?? 0,
            'games_won' => $stats['games_won'] ?? 0,
            'total_score' => $stats['total_guesses'] ?? 0,
            'best_score' => $stats['best_score'] ?? null
        ];
    }

    public function getRoomInfo(string $roomId): ?array
    {
        $room = $this->rooms[$roomId] ?? null;

        if (!$room) {
            return null;
        }

        $players = [];
        foreach ($room['players'] as $playerFd => $player) {
            $players[] = [
                'fd' => $playerFd,
                'name' => $this->getPlayerDisplayName($playerFd, $roomId),
                'score' => $player['score'] ?? 0,
                'is_painter' => $player['is_painter'] ?? false,
                'has_guessed_correct' => $player['has_guessed_correct'] ?? false
            ];
        }

        $timeLimit = $this->getPhaseTimeLimit($room);
        $timeRemaining = $room['round_start_time']
            ? max(0, $timeLimit - (time() - $room['round_start_time']))
            : 0;

        return [
            'room_id' => $roomId,
            'phase' => $room['phase']->value,
            'phase_name' => $this->getPhaseName($room['phase']),
            'player_count' => count($room['players']),
            'players' => $players,
            'current_painter' => $room['current_painter_fd'] ? [
                'fd' => $room['current_painter_fd'],
                'name' => $this->getPlayerDisplayName($room['current_painter_fd'], $roomId)
            ] : null,
            'round' => $room['round_number'],
            'max_rounds' => $room['max_rounds'],
            'time_remaining' => $timeRemaining,
            'time_limit' => $timeLimit,
            'correct_count' => count($room['correct_guessers']),
            'owner_fd' => $room['owner_fd'],
            'owner_nickname' => $this->getPlayerDisplayName($room['owner_fd'], $roomId),
            'game_started' => $room['phase'] !== GamePhase::WAITING,
            'word_hint' => $room['current_word_data']['hint'] ?? null
        ];
    }

    // ==================== 管理员相关 ====================
    public function handleAdminCommand(int $fd, array $data): array
    {
        $adminId = $this->getUserIdByFd($fd);
        if (!$adminId || !$this->userManager->isAdmin($adminId)) {
            return [
                'type' => MessageType::ADMIN_RESULT->value,
                'success' => false,
                'message' => '权限不足'
            ];
        }

        [$cmd, $params] = $this->parseAdminCommand($data);
        if (!$cmd) {
            return [
                'type' => MessageType::ADMIN_RESULT->value,
                'success' => false,
                'message' => '缺少命令'
            ];
        }

        $result = ['type' => MessageType::ADMIN_RESULT->value, 'command' => $cmd, 'success' => true];

        switch ($cmd) {
            case 'status':
                $result['data'] = $this->getServerStatus();
                break;
            case 'rooms':
                $result['data'] = $this->getRoomList();
                break;
            case 'room':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                $result['data'] = $roomId ? $this->getRoomInfo($roomId) : null;
                if (!$result['data']) {
                    $result['success'] = false;
                    $result['message'] = '房间不存在';
                }
                break;
            case 'players':
                $result['data'] = $this->getAdminPlayersInfo();
                break;
            case 'kick':
                $targetFd = isset($params['fd']) ? (int)$params['fd'] : (isset($params['args'][0]) ? (int)$params['args'][0] : 0);
                $result['data'] = $this->kickPlayer($targetFd, $fd, $params['reason'] ?? '管理员踢出');
                break;
            case 'mute':
                $targetFd = isset($params['fd']) ? (int)$params['fd'] : (isset($params['args'][0]) ? (int)$params['args'][0] : 0);
                $result['data'] = $this->mutePlayer($targetFd, true);
                break;
            case 'unmute':
                $targetFd = isset($params['fd']) ? (int)$params['fd'] : (isset($params['args'][0]) ? (int)$params['args'][0] : 0);
                $result['data'] = $this->mutePlayer($targetFd, false);
                break;
            case 'ban':
                $userId = isset($params['user_id']) ? (int)$params['user_id'] : (isset($params['args'][0]) ? (int)$params['args'][0] : 0);
                $minutes = isset($params['minutes']) ? (int)$params['minutes'] : 0;
                $reason = $params['reason'] ?? '管理员封禁';
                $expiresAt = $minutes > 0 ? date('Y-m-d H:i:s', time() + $minutes * 60) : null;
                $ok = $this->db->addBan($userId ?: null, null, $reason, $expiresAt, $adminId);
                $result['data'] = ['success' => $ok];
                break;
            case 'unban':
                $userId = isset($params['user_id']) ? (int)$params['user_id'] : (isset($params['args'][0]) ? (int)$params['args'][0] : 0);
                $ok = $userId ? $this->db->removeBanByUser($userId) : false;
                $result['data'] = ['success' => $ok];
                break;
            case 'broadcast':
                $message = $params['message'] ?? ($params['args'][0] ?? '');
                if ($message) {
                    foreach ($this->server->connections as $cfd) {
                        if ($this->server->exists($cfd) && $this->server->isEstablished($cfd)) {
                            $this->server->push($cfd, json_encode([
                                'type' => MessageType::SYSTEM->value,
                                'message' => '[管理员广播] ' . $message
                            ]));
                        }
                    }
                    $result['data'] = ['success' => true];
                } else {
                    $result['success'] = false;
                    $result['message'] = '广播内容为空';
                }
                break;
            case 'force_start':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                if ($roomId) {
                    $result['data'] = $this->startGame($fd, $roomId, true);
                } else {
                    $result['success'] = false;
                    $result['message'] = '未指定房间';
                }
                break;
            case 'force_end':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                $winnerFd = isset($params['winner_fd']) ? (int)$params['winner_fd'] : null;
                $result['data'] = $roomId ? $this->forceEndGame($roomId, $fd, $winnerFd) : ['success' => false];
                break;
            case 'set_word':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                $word = $params['word'] ?? ($params['args'][1] ?? '');
                $result['data'] = ($roomId && $word) ? $this->forceSetWord($roomId, $word) : ['success' => false];
                break;
            case 'clear_canvas':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                $result['data'] = $roomId ? $this->clearCanvas($fd, $roomId, true) : ['success' => false];
                break;
            case 'set_config':
                $roomId = $params['room_id'] ?? ($params['args'][0] ?? '');
                $result['data'] = $roomId ? $this->updateRoomConfig($roomId, $params) : ['success' => false];
                break;
            default:
                $result['success'] = false;
                $result['message'] = '未知命令';
        }

        $this->db->logAdminAction($adminId, $cmd, $params);
        return $result;
    }

    private function parseAdminCommand(array $data): array
    {
        $cmdRaw = $data['command'] ?? $data['cmd'] ?? '';
        $params = $data;
        unset($params['action'], $params['command'], $params['cmd']);

        if (is_string($cmdRaw) && str_contains($cmdRaw, ' ')) {
            $parts = preg_split('/\s+/', trim($cmdRaw));
            $cmd = strtolower(array_shift($parts));
            foreach ($parts as $part) {
                if (str_contains($part, '=')) {
                    [$k, $v] = explode('=', $part, 2);
                    $params[trim($k)] = trim($v);
                } else {
                    $params['args'][] = $part;
                }
            }
            return [$cmd, $params];
        }

        $cmd = is_string($cmdRaw) ? strtolower(trim($cmdRaw)) : '';
        return [$cmd, $params];
    }

    private function getServerStatus(): array
    {
        $stats = $this->server->stats();
        return [
            'server_start_time' => date('Y-m-d H:i:s', $stats['start_time'] ?? time()),
            'connection_count' => $stats['connection_num'] ?? 0,
            'total_requests' => $stats['request_count'] ?? 0,
            'active_rooms' => count($this->rooms),
            'active_players' => count($this->playerStats),
            'server_memory_usage' => round(memory_get_usage(true) / 1024 / 1024, 2) . ' MB',
            'server_peak_memory' => round(memory_get_peak_usage(true) / 1024 / 1024, 2) . ' MB'
        ];
    }

    private function getAdminPlayersInfo(): array
    {
        $playersInfo = [];
        foreach ($this->playerStats as $fd => $stats) {
            $roomId = $this->playerRoomMap[$fd] ?? null;
            $player = $roomId ? ($this->rooms[$roomId]['players'][$fd] ?? null) : null;
            $userId = $stats['user_id'] ?? null;
            $profile = $userId ? $this->userManager->getProfile($userId) : null;
            $displayName = $roomId ? $this->getPlayerDisplayName($fd, $roomId) : ($profile['nickname'] ?? $profile['username'] ?? ('玩家' . $fd));
            $playersInfo[] = [
                'fd' => $fd,
                'user_id' => $userId,
                'username' => $profile['username'] ?? null,
                'nickname' => $profile['nickname'] ?? null,
                'name' => $displayName,
                'room_id' => $roomId,
                'score' => $player['score'] ?? 0,
                'is_painter' => $player['is_painter'] ?? false,
                'muted' => $this->isMuted($fd),
                'role' => $userId && $this->userManager->isAdmin($userId) ? 'admin' : 'user'
            ];
        }
        return $playersInfo;
    }

    private function mutePlayer(int $fd, bool $mute): array
    {
        if ($mute) {
            $this->mutedFds[$fd] = true;
        } else {
            unset($this->mutedFds[$fd]);
        }
        return ['success' => true, 'fd' => $fd, 'muted' => $mute];
    }

    private function isMuted(int $fd): bool
    {
        if (isset($this->mutedFds[$fd])) {
            return true;
        }
        $userId = $this->getUserIdByFd($fd);
        return $userId ? isset($this->mutedUsers[$userId]) : false;
    }

    public function kickPlayer(int $targetFd, int $byFd, string $reason = '管理员踢出'): array
    {
        if (!$targetFd || !$this->server->exists($targetFd)) {
            return ['success' => false, 'message' => '目标FD不存在'];
        }

        $this->sendSystemMessage($targetFd, '你已被管理员踢出房间: ' . $reason);
        $this->leaveRoom($targetFd);
        $this->server->close($targetFd);

        return ['success' => true];
    }

    public function forceEndGame(string $roomId, int $byFd, ?int $winnerFd = null): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }

        if ($winnerFd && isset($this->rooms[$roomId]['players'][$winnerFd])) {
            $this->rooms[$roomId]['players'][$winnerFd]['score'] += 50;
        }

        $this->endGame($roomId, '管理员强制结束');
        return ['success' => true];
    }

    public function forceClearRoom(string $roomId): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }

        foreach (array_keys($this->rooms[$roomId]['players']) as $fd) {
            $this->leaveRoom($fd);
        }
        if (isset($this->rooms[$roomId])) {
            $this->writeRoomAuditLog($roomId, 'force_clear');
            $this->drawingManager->clearRoomHistory($roomId);
            unset($this->rooms[$roomId]);
        }
        return ['success' => true];
    }

    public function forceSetWord(string $roomId, string $word): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }
        $room = &$this->rooms[$roomId];
        $room['current_word'] = $word;
        $room['current_word_data'] = ['word' => $word, 'hint' => '管理员设置', 'category' => 'admin'];

        $this->recordRoomEvent($roomId, 'force_set_word', [
            'word' => $word
        ]);

        $painterFd = $room['current_painter_fd'];
        if ($painterFd && $this->server->exists($painterFd)) {
            $this->server->push($painterFd, json_encode([
                'type' => 'painter_word',
                'word' => $room['current_word'],
                'word_data' => $room['current_word_data'],
                'painting_time' => $room['painting_time']
            ]));
        }

        return ['success' => true];
    }

    public function updateRoomConfig(string $roomId, array $params): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }

        $room = &$this->rooms[$roomId];
        foreach (['max_rounds', 'painting_time', 'guessing_time', 'judging_time'] as $key) {
            if (isset($params[$key])) {
                $room[$key] = (int)$params[$key];
            }
        }

        $this->recordRoomEvent($roomId, 'config_update', [
            'config' => [
                'max_rounds' => $room['max_rounds'],
                'painting_time' => $room['painting_time'],
                'guessing_time' => $room['guessing_time'],
                'judging_time' => $room['judging_time']
            ]
        ]);

        return ['success' => true, 'room_info' => $this->getRoomInfo($roomId)];
    }

    public function clearCanvas(int $fd, string $roomId, bool $force = false): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }

        $room = $this->rooms[$roomId];
        if (!$force && $room['current_painter_fd'] !== $fd) {
            return ['success' => false, 'message' => '只有画师可以清空画布'];
        }

        $this->drawingManager->clearRoomQueue($roomId);
        $this->drawingManager->clearRoomHistory($roomId);
        $this->rooms[$roomId]['last_import_image'] = null;
        $this->recordRoomEvent($roomId, 'clear_canvas', [
            'fd' => $fd,
            'force' => $force
        ]);
        $this->broadcastToRoom($roomId, ['type' => 'clear_canvas']);
        return ['success' => true];
    }

    public function importImage(int $fd, string $roomId, string $filePath): array
    {
        if (!isset($this->rooms[$roomId])) {
            return ['success' => false, 'message' => '房间不存在'];
        }

        $room = $this->rooms[$roomId];
        if ($room['current_painter_fd'] !== $fd && !$this->isAdminFd($fd)) {
            return ['success' => false, 'message' => '只有画师可以导入图片'];
        }

        $this->drawingManager->recordImport($roomId, $filePath);
        $this->rooms[$roomId]['last_import_image'] = $filePath;
        $this->recordRoomEvent($roomId, 'import_image', [
            'fd' => $fd,
            'file' => $filePath
        ]);
        $this->broadcastToRoom($roomId, [
            'type' => 'import_image',
            'file_path' => $filePath
        ]);

        return ['success' => true];
    }

    // ==================== 私有方法 ====================
    private function startNewRound(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];

        if (count($room['players']) < 2) {
            $this->endGame($roomId, '人数不足，游戏结束');
            return;
        }

        $room['correct_guessers'] = [];
        foreach ($room['players'] as &$player) {
            $player['has_guessed_correct'] = false;
            $player['guess_count'] = 0;
        }

        $wordData = $this->wordGenerator->generateWord($roomId);
        $room['current_word'] = $wordData['word'];
        $room['current_word_data'] = $wordData;

        $room['phase'] = GamePhase::PAINTING;
        $room['round_start_time'] = time();
        $room['phase_updated_at'] = time();

        $this->drawingManager->clearRoomHistory($roomId);
        $room['last_import_image'] = null;

        $this->recordRoomEvent($roomId, 'round_start', [
            'round' => $room['round_number'],
            'painter_fd' => $room['current_painter_fd'],
            'word' => $room['current_word'],
            'hint' => $room['current_word_data']['hint'] ?? null
        ]);

        $this->broadcastToRoom($roomId, [
            'type' => 'clear_canvas'
        ]);

        $painterFd = $room['current_painter_fd'];
        if ($painterFd && $this->server->exists($painterFd)) {
            $this->server->push($painterFd, json_encode([
                'type' => 'painter_word',
                'word' => $room['current_word'],
                'word_data' => $room['current_word_data'],
                'painting_time' => $room['painting_time']
            ]));
        }

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => "绘画阶段开始！画师正在作画...",
            'phase' => GamePhase::PAINTING->value,
            'painter_fd' => $painterFd,
            'painter_name' => $this->getPlayerDisplayName($painterFd, $roomId),
            'time_limit' => $room['painting_time']
        ]);

        \Swoole\Timer::after($room['painting_time'] * 1000, function () use ($roomId) {
            $this->endPaintingPhase($roomId);
        });
    }

    private function endPaintingPhase(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];

        if ($room['phase'] !== GamePhase::PAINTING) {
            return;
        }

        $room['phase'] = GamePhase::GUESSING;
        $room['round_start_time'] = time();
        $room['phase_updated_at'] = time();

        $this->recordRoomEvent($roomId, 'phase_change', [
            'phase' => GamePhase::GUESSING->value,
            'round' => $room['round_number']
        ]);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => "绘画结束！现在开始猜测阶段，请在聊天区输入你的答案",
            'phase' => GamePhase::GUESSING->value,
            'time_limit' => $room['guessing_time'],
            'hint' => $room['current_word_data']['hint'] ?? null
        ]);

        \Swoole\Timer::after($room['guessing_time'] * 1000, function () use ($roomId) {
            $this->endGuessingPhase($roomId);
        });
    }

    private function endGuessingPhase(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];

        if ($room['phase'] !== GamePhase::GUESSING) {
            return;
        }

        if (empty($room['correct_guessers'])) {
            $this->recordRoomEvent($roomId, 'guessing_end', [
                'result' => 'no_correct',
                'round' => $room['round_number']
            ]);
            $this->broadcastToRoom($roomId, [
                'type' => MessageType::SYSTEM->value,
                'message' => "本轮无人猜对，进入下一轮"
            ]);
            $this->selectNextPainter($roomId);
            $this->endRound($roomId, true);
            return;
        }

        $room['phase'] = GamePhase::JUDGING;
        $room['round_start_time'] = time();
        $room['phase_updated_at'] = time();

        $this->recordRoomEvent($roomId, 'phase_change', [
            'phase' => GamePhase::JUDGING->value,
            'round' => $room['round_number'],
            'correct_guessers' => $room['correct_guessers']
        ]);

        $painterFd = $room['current_painter_fd'];
        if ($painterFd && $this->server->exists($painterFd)) {
            $guessers = [];
            foreach ($room['correct_guessers'] as $guesserFd) {
                $guessers[] = [
                    'fd' => $guesserFd,
                    'name' => $this->getPlayerDisplayName($guesserFd, $roomId)
                ];
            }

            $this->server->push($painterFd, json_encode([
                'type' => 'painter_judge',
                'guessers' => $guessers,
                'word' => $room['current_word'],
                'judging_time' => $room['judging_time']
            ]));
        }

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => "画师正在选择谁猜对了...",
            'phase' => GamePhase::JUDGING->value,
            'correct_count' => count($room['correct_guessers'])
        ]);

        \Swoole\Timer::after($room['judging_time'] * 1000, function () use ($roomId) {
            $this->endJudgingPhase($roomId);
        });
    }

    private function endJudgingPhase(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];

        if ($room['phase'] !== GamePhase::JUDGING) {
            return;
        }

        if (!empty($room['correct_guessers'])) {
            $selectedFd = $room['correct_guessers'][array_rand($room['correct_guessers'])];
            $this->painterJudge($room['current_painter_fd'], $roomId, $selectedFd);
        } else {
            $this->endRound($roomId, false);
        }
    }

    private function endRound(string $roomId, bool $hasNext): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];

        $room['phase'] = GamePhase::ROUND_END;
        $room['phase_updated_at'] = time();
        $room['round_number']++;

        $this->recordRoomEvent($roomId, 'round_end', [
            'round' => $room['round_number'] - 1,
            'scores' => $this->getRoomScores($roomId)
        ]);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => "本轮结束",
            'scores' => $this->getRoomScores($roomId)
        ]);

        if ($room['round_number'] > $room['max_rounds']) {
            $this->endGame($roomId, '达到最大回合数');
            return;
        }

        \Swoole\Timer::after(3000, function () use ($roomId) {
            if (isset($this->rooms[$roomId])) {
                $this->startNewRound($roomId);
            }
        });
    }

    private function endGame(string $roomId, string $reason = ''): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];
        $room['phase'] = GamePhase::POST_GAME;
        $room['phase_updated_at'] = time();

        $rankings = [];
        foreach ($room['players'] as $playerFd => $player) {
            $rankings[] = [
                'fd' => $playerFd,
                'name' => $this->getPlayerDisplayName($playerFd, $roomId),
                'score' => $player['score'] ?? 0
            ];
        }

        usort($rankings, fn($a, $b) => $b['score'] <=> $a['score']);
        $topScore = $rankings[0]['score'] ?? 0;
        $winnerFds = array_map(fn($r) => $r['fd'], array_filter($rankings, fn($r) => $r['score'] === $topScore));
        $winnerUserIds = [];

        $gameDuration = $room['game_start_time'] ? (time() - $room['game_start_time']) : 0;

        foreach ($room['players'] as $playerFd => $player) {
            $isWinner = in_array($playerFd, $winnerFds, true);
            $score = $player['score'] ?? 0;
            $this->updatePlayerStats($playerFd, $isWinner, $score, $gameDuration);

            if (!empty($player['user_id'])) {
                $this->userManager->updateUserStats((int)$player['user_id'], $isWinner, $score, $gameDuration);
                if ($isWinner) {
                    $winnerUserIds[] = (int)$player['user_id'];
                }
            }
        }

        $roundsPlayed = max(0, $room['round_number'] - 1);

        $this->recordRoomEvent($roomId, 'game_end', [
            'reason' => $reason,
            'winners' => $winnerUserIds,
            'rounds' => $roundsPlayed
        ]);

        $this->db->recordDrawGame(
            $roomId,
            $winnerUserIds,
            $roundsPlayed,
            count($room['players']),
            $gameDuration,
            $this->getRoomScores($roomId),
            $room['game_history']
        );

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::GAME_OVER->value,
            'message' => '游戏结束！' . ($reason ? (' ' . $reason) : ''),
            'rankings' => $rankings,
            'history' => $room['game_history']
        ]);

        $postGameTime = $room['post_game_time'] ?? 8;
        \Swoole\Timer::after($postGameTime * 1000, function () use ($roomId) {
            if (!isset($this->rooms[$roomId])) {
                return;
            }
            $room = &$this->rooms[$roomId];
            $room['phase'] = GamePhase::WAITING;
            $room['phase_updated_at'] = time();
            $room['current_painter_fd'] = null;
            $room['current_word'] = null;
            $room['current_word_data'] = null;
            $room['correct_guessers'] = [];
            $room['round_number'] = 0;
            $room['game_history'] = [];
            $room['game_start_time'] = null;
            $room['round_start_time'] = null;

            foreach ($room['players'] as &$player) {
                $player['score'] = 0;
                $player['is_painter'] = false;
            }

            $this->broadcastToRoom($roomId, [
                'type' => MessageType::SYSTEM->value,
                'message' => '游戏已重置，等待下一局开始',
                'phase' => GamePhase::WAITING->value,
                'room_info' => $this->getRoomInfo($roomId)
            ]);
        });
    }

    private function handlePainterLeft(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = &$this->rooms[$roomId];
        $this->selectNextPainter($roomId);

        $this->recordRoomEvent($roomId, 'painter_left', [
            'room_id' => $roomId,
            'new_painter_fd' => $room['current_painter_fd']
        ]);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::SYSTEM->value,
            'message' => '画师离开，已自动选择新的画师'
        ]);

        if ($room['phase'] !== GamePhase::WAITING) {
            $this->endRound($roomId, true);
        }
    }

    private function selectNextPainter(string $roomId): void
    {
        $room = &$this->rooms[$roomId];
        $playerFds = array_keys($room['players']);
        if (empty($playerFds)) {
            return;
        }

        $current = $room['current_painter_fd'];
        $next = null;

        if ($current && in_array($current, $playerFds, true)) {
            $index = array_search($current, $playerFds, true);
            $nextIndex = ($index + 1) % count($playerFds);
            $next = $playerFds[$nextIndex];
        } else {
            $next = $playerFds[array_rand($playerFds)];
        }

        foreach ($room['players'] as $pfd => &$player) {
            $player['is_painter'] = ($pfd === $next);
        }

        $room['current_painter_fd'] = $next;
    }

    private function writeRoomAuditLog(string $roomId, string $reason = ''): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $room = $this->rooms[$roomId];
        $logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }

        $safeRoomId = preg_replace('/[^a-zA-Z0-9_\\-]/', '_', $roomId);
        $file = $logDir . DIRECTORY_SEPARATOR . 'room_' . $safeRoomId . '_' . date('Ymd_His') . '.json';

        $snapshot = $room;
        if ($snapshot['phase'] instanceof GamePhase) {
            $snapshot['phase'] = $snapshot['phase']->value;
        }

        $payload = [
            'room_id' => $roomId,
            'closed_at' => date('Y-m-d H:i:s'),
            'reason' => $reason,
            'room_snapshot' => $snapshot,
            'draw_history' => $this->drawingManager->getRoomHistory($roomId),
            'php_env' => $this->getPhpEnvironmentInfo()
        ];

        @file_put_contents($file, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function getPhpEnvironmentInfo(): array
    {
        return [
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'os' => php_uname(),
            'default_timezone' => date_default_timezone_get(),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'loaded_extensions' => get_loaded_extensions(),
            'server_time' => date('Y-m-d H:i:s')
        ];
    }

    private function normalizeText(string $text): string
    {
        $text = trim($text);
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($text);
        }
        return strtolower($text);
    }

    private function getPhaseName(GamePhase $phase): string
    {
        return match ($phase) {
            GamePhase::WAITING => '等待开始',
            GamePhase::PICKING_PAINTER => '选择画师',
            GamePhase::PAINTING => '绘画阶段',
            GamePhase::GUESSING => '猜测阶段',
            GamePhase::JUDGING => '判决阶段',
            GamePhase::ROUND_END => '回合结束',
            GamePhase::POST_GAME => '结算阶段'
        };
    }

    private function getPhaseTimeLimit(array $room): int
    {
        return match ($room['phase']) {
            GamePhase::PAINTING => $room['painting_time'],
            GamePhase::GUESSING => $room['guessing_time'],
            GamePhase::JUDGING => $room['judging_time'],
            default => 0
        };
    }

    private function getRoomScores(string $roomId): array
    {
        $scores = [];
        $room = $this->rooms[$roomId];

        foreach ($room['players'] as $playerFd => $player) {
            $scores[] = [
                'fd' => $playerFd,
                'name' => $this->getPlayerDisplayName($playerFd, $roomId),
                'score' => $player['score'] ?? 0
            ];
        }

        usort($scores, fn($a, $b) => $b['score'] <=> $a['score']);

        return $scores;
    }
}
