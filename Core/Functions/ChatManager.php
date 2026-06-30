<?php

namespace GameHub\Core\Functions;

use GameHub\Enums\MessageType;
use GameHub\Utils\Logger;

class ChatManager
{
    private array $rooms;
    private array $playerRoomMap;
    private \Swoole\WebSocket\Server $server;

    public function __construct(array &$rooms, array &$playerRoomMap, \Swoole\WebSocket\Server $server)
    {
        $this->rooms = &$rooms;
        $this->playerRoomMap = &$playerRoomMap;
        $this->server = $server;
    }

    public function handleChat(int $fd, string $message, string $token = '', callable|null $getUserInfo = null): array
    {
        if (!isset($this->playerRoomMap[$fd])) {
            return ['success' => false, 'error' => '请先加入房间才能聊天'];
        }

        if (empty(trim($message))) {
            return ['success' => false, 'error' => '消息不能为空'];
        }

        $roomId = $this->playerRoomMap[$fd];
        $displayName = $this->getPlayerDisplayName($fd, $roomId, $token, $getUserInfo);

        $this->broadcastToRoom($roomId, [
            'type' => MessageType::CHAT->value,
            'player' => $fd,
            'player_name' => $displayName,
            'message' => htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'timestamp' => time()
        ], $fd);

        return ['success' => true, 'player_name' => $displayName];
    }

    private function getPlayerDisplayName(int $fd, string $roomId, string $token, ?callable $getUserInfo): string
    {
        if ($getUserInfo && !empty($token)) {
            $user = $getUserInfo($token, $fd);
            if ($user && !empty($user['nickname'])) {
                return $user['nickname'];
            }
        }

        $playerInfo = $this->rooms[$roomId]['players'][$fd] ?? null;
        if ($playerInfo && !empty($playerInfo['user_info']['nickname'])) {
            return $playerInfo['user_info']['nickname'];
        }

        return "游客{$fd}";
    }

    private function broadcastToRoom(string $roomId, array $message, int $excludeFd = 0): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $jsonMessage = json_encode($message);

        foreach ($this->rooms[$roomId]['players'] as $player) {
            if ($this->server->exists($player['fd'])) {
                Logger::debug("广播消息到玩家 {$player['fd']}：{$jsonMessage}");
                $this->server->push($player['fd'], $jsonMessage);
            }
        }
    }
}
