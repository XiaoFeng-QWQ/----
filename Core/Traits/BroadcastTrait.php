<?php

namespace GameHub\Core\Traits;

use Swoole\WebSocket\Server;
use GameHub\Enums\MessageType;

trait BroadcastTrait
{
    protected Server $server;
    protected array $rooms = [];

    public function broadcastToRoom(string $roomId, array $message, int $excludeFd = 0): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $jsonMessage = json_encode($message);

        foreach ($this->rooms[$roomId]['players'] as $player) {
            if ($player['fd'] !== $excludeFd && $this->server->exists($player['fd'])) {
                $this->server->push($player['fd'], $jsonMessage);
            }
        }
    }

    public function sendMessage(int $fd, array $message): bool
    {
        if ($this->server->exists($fd)) {
            return $this->server->push($fd, json_encode($message));
        }
        return false;
    }

    public function sendError(int $fd, string $message, $action = null): void
    {
        $this->sendMessage($fd, [
            'type' => MessageType::ERROR->value,
            'message' => $message,
            'action' => $action
        ]);
    }

    public function sendSystemMessage(int $fd, string $message, array $data = []): void
    {
        $this->sendMessage($fd, array_merge([
            'type' => MessageType::SYSTEM->value,
            'message' => $message
        ], $data));
    }
}
