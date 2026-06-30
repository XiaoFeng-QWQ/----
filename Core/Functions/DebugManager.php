<?php

namespace GameHub\Core\Functions;

use GameHub\Enums\DebugCommand;
use GameHub\Enums\MessageType;
use GameHub\Core\GameCore;
use Swoole\WebSocket\Server;

class DebugManager
{
    private DatabaseManager $db;
    private array $rooms;
    private array $playerStats;
    private array $playerRoomMap;
    private Server $server;
    private GameCore $gameCore;

    public function __construct(
        DatabaseManager $db,
        array &$rooms,
        array &$playerStats,
        array &$playerRoomMap,
        Server $server,
        GameCore $gameCore
    ) {
        $this->db = $db;
        $this->rooms = &$rooms;
        $this->playerStats = &$playerStats;
        $this->playerRoomMap = &$playerRoomMap;
        $this->server = $server;
        $this->gameCore = $gameCore;
    }

    public function handleDebugCommand(string $command, array $parts, int $fd): array
    {
        $debugCommand = DebugCommand::tryFrom($parts[1] ?? 'HELP') ?? DebugCommand::HELP;

        $debugInfo = [
            'type' => MessageType::DEBUG_INFO->value,
            'timestamp' => time(),
            'command' => $debugCommand->value
        ];

        switch ($debugCommand) {
            case DebugCommand::TOKEN:
                $debugToken = $parts[2] ?? '';
                $debugInfo['token_info'] = $this->getTokenInfo($debugToken);
                break;

            case DebugCommand::STATUS:
                $debugInfo['server_status'] = $this->getServerStatus();
                break;

            case DebugCommand::ROOMS:
                $debugInfo['rooms_info'] = $this->getRoomsInfo();
                break;

            case DebugCommand::PLAYERS:
                $debugInfo['players_info'] = $this->getPlayersInfo();
                break;

            case DebugCommand::MEMORY:
                $debugInfo['memory_info'] = $this->getMemoryInfo();
                break;

            case DebugCommand::ONLINE:
                $debugInfo['online_users'] = $this->db->getAllOnlineUsers();
                break;

            case DebugCommand::SQL:
                $sql = implode(' ', array_slice($parts, 2));
                $debugInfo['sql_result'] = $this->db->executeDebugQuery($sql);
                break;

            case DebugCommand::USER:
                $userId = $parts[2] ?? '';
                if ($userId) {
                    $debugInfo['user_details'] = $this->db->getUserDetails((int)$userId);
                } else {
                    $debugInfo['error'] = '请提供用户ID';
                }
                break;

            case DebugCommand::UPDATE_USER:
                $debugInfo['update_user_result'] = $this->handleUpdateUser($parts);
                break;

            case DebugCommand::UPDATE_STATS:
                $debugInfo['update_stats_result'] = $this->handleUpdateStats($parts);
                break;

            case DebugCommand::FORCE_WIN:
                $roomId = $parts[2] ?? '';
                $winnerFd = isset($parts[3]) ? (int)$parts[3] : null;
                if ($roomId && isset($this->rooms[$roomId])) {
                    $debugInfo['force_win_result'] = $this->gameCore->forceEndGame($roomId, $fd, $winnerFd);
                } else {
                    $debugInfo['error'] = '房间不存在或未指定房间ID';
                }
                break;

            case DebugCommand::SET_TARGET:
                $roomId = $parts[2] ?? '';
                $word = $parts[3] ?? '';
                if ($roomId && $word) {
                    $debugInfo['set_word_result'] = $this->gameCore->forceSetWord($roomId, $word);
                } else {
                    $debugInfo['error'] = '请提供房间ID和词语';
                }
                break;

            case DebugCommand::CLEAR_ROOM:
                $roomId = $parts[2] ?? '';
                if ($roomId) {
                    $debugInfo['clear_room_result'] = $this->gameCore->forceClearRoom($roomId);
                } else {
                    $debugInfo['error'] = '请提供房间ID';
                }
                break;

            case DebugCommand::RELOAD_LEADERBOARD:
                $debugInfo['leaderboard'] = $this->db->getLeaderboard(10);
                break;

            case DebugCommand::FULL:
                $debugToken = $parts[2] ?? '';
                $debugInfo['token_info'] = $this->getTokenInfo($debugToken);
                $debugInfo['server_status'] = $this->getServerStatus();
                $debugInfo['rooms_info'] = $this->getRoomsInfo();
                $debugInfo['players_info'] = $this->getPlayersInfo();
                $debugInfo['memory_info'] = $this->getMemoryInfo();
                $debugInfo['online_users'] = $this->db->getAllOnlineUsers();
                break;

            case DebugCommand::HELP:
            default:
                $debugInfo['message'] = '可用调试命令:';
                $debugInfo['commands'] = $this->getDebugCommands();
        }

        return $debugInfo;
    }

    private function handleUpdateUser(array $parts): array
    {
        $userId = $parts[2] ?? '';
        if (!$userId) {
            return ['success' => false, 'error' => '请提供用户ID'];
        }

        $data = $this->parseKeyValuePairs(array_slice($parts, 3));
        if (empty($data)) {
            return ['success' => false, 'error' => '请提供需要更新的字段'];
        }

        $ok = $this->db->updateUserData((int)$userId, $data);
        return ['success' => $ok, 'user_id' => (int)$userId, 'data' => $data];
    }

    private function handleUpdateStats(array $parts): array
    {
        $userId = $parts[2] ?? '';
        if (!$userId) {
            return ['success' => false, 'error' => '请提供用户ID'];
        }

        $data = $this->parseKeyValuePairs(array_slice($parts, 3));
        if (empty($data)) {
            return ['success' => false, 'error' => '请提供需要更新的字段'];
        }

        $ok = $this->db->updateUserStatsData((int)$userId, $data);
        return ['success' => $ok, 'user_id' => (int)$userId, 'data' => $data];
    }

    private function parseKeyValuePairs(array $parts): array
    {
        $data = [];
        foreach ($parts as $part) {
            if (!str_contains($part, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $part, 2);
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            $data[$key] = trim($value);
        }
        return $data;
    }

    private function getDebugCommands(): array
    {
        return [
            'TOKEN [token] - 检查token状态',
            'STATUS - 服务器状态',
            'ROOMS - 所有房间信息',
            'PLAYERS - 所有玩家信息',
            'MEMORY - 内存信息',
            'ONLINE - 在线用户',
            'SQL [sql] - 执行SQL查询',
            'USER [user_id] - 用户详细信息',
            'UPDATE_USER [user_id] field=value - 更新用户',
            'UPDATE_STATS [user_id] field=value - 更新统计',
            'FORCE_WIN [room_id] [winner_fd] - 强制结束游戏',
            'SET_TARGET [room_id] [word] - 强制设置题目',
            'CLEAR_ROOM [room_id] - 清空房间',
            'RELOAD_LEADERBOARD - 重新获取排行榜',
            'FULL - 完整系统信息'
        ];
    }

    private function getTokenInfo(string $token): array
    {
        if (empty($token)) {
            return ['error' => '未提供token'];
        }

        $user = $this->db->validateToken($token);
        if ($user) {
            return [
                'valid' => true,
                'user_id' => $user['id'],
                'username' => $user['username'],
                'nickname' => $user['nickname'],
                'fd' => $user['fd'] ?? null,
                'role' => $user['role'] ?? 'user'
            ];
        }

        $redis = $this->db->getRedis();
        $sessionData = $redis->get("session:{$token}");
        if ($sessionData) {
            $userData = json_decode($sessionData, true);
            return [
                'valid' => true,
                'source' => 'redis',
                'user_id' => $userData['id'] ?? null,
                'username' => $userData['username'] ?? null,
                'nickname' => $userData['nickname'] ?? null,
                'role' => $userData['role'] ?? 'user'
            ];
        }

        return ['valid' => false, 'error' => 'Token无效或已过期'];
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

    private function getRoomsInfo(): array
    {
        $roomsInfo = [];
        foreach ($this->rooms as $roomId => $room) {
            $roomsInfo[$roomId] = [
                'player_count' => count($room['players'] ?? []),
                'phase' => $room['phase']->value ?? 'unknown',
                'current_painter_fd' => $room['current_painter_fd'] ?? null,
                'round' => $room['round_number'] ?? 0,
                'max_rounds' => $room['max_rounds'] ?? 0,
                'created_at' => date('Y-m-d H:i:s', $room['created_at'] ?? time())
            ];
        }
        return $roomsInfo;
    }

    private function getPlayersInfo(): array
    {
        $playersInfo = [];
        foreach ($this->playerStats as $fd => $stats) {
            $roomId = $this->playerRoomMap[$fd] ?? '无';
            $player = $this->rooms[$roomId]['players'][$fd] ?? null;
            $playersInfo[$fd] = [
                'user_id' => $stats['user_id'],
                'room' => $roomId,
                'score' => $player['score'] ?? 0,
                'is_painter' => $player['is_painter'] ?? false,
                'games_played' => $stats['games_played'],
                'games_won' => $stats['games_won'],
                'total_score' => $stats['total_guesses'],
                'best_score' => $stats['best_score']
            ];
        }
        return $playersInfo;
    }

    private function getMemoryInfo(): array
    {
        $redis = $this->db->getRedis();
        $redisInfo = $redis->info('memory');

        return [
            'php_memory_usage' => round(memory_get_usage() / 1024 / 1024, 2) . ' MB',
            'php_peak_memory' => round(memory_get_peak_usage() / 1024 / 1024, 2) . ' MB',
            'redis_used_memory' => round(($redisInfo['used_memory'] ?? 0) / 1024 / 1024, 2) . ' MB',
            'redis_peak_memory' => round(($redisInfo['used_memory_peak'] ?? 0) / 1024 / 1024, 2) . ' MB'
        ];
    }
}
