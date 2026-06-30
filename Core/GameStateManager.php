<?php

namespace GameHub\Core;

use GameHub\Enums\GamePhase;
use GameHub\Utils\Logger;

class GameStateManager
{
    private array $rooms;
    private \Swoole\WebSocket\Server $server;

    public function __construct(array &$rooms, \Swoole\WebSocket\Server $server)
    {
        $this->rooms = &$rooms;
        $this->server = $server;
    }

    /**
     * 更新房间状态
     */
    public function updateRoomState(string $roomId, GamePhase $phase, array $data = []): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $this->rooms[$roomId]['phase'] = $phase;
        $this->rooms[$roomId]['phase_updated_at'] = time();

        if (!empty($data)) {
            $this->rooms[$roomId] = array_merge($this->rooms[$roomId], $data);
        }

        Logger::debug("房间状态更新", [
            'room_id' => $roomId,
            'phase' => $phase->value
        ]);
    }

    /**
     * 获取房间状态
     */
    public function getRoomState(string $roomId): ?GamePhase
    {
        return $this->rooms[$roomId]['phase'] ?? null;
    }

    /**
     * 检查房间是否处于指定阶段
     */
    public function isPhase(string $roomId, GamePhase $phase): bool
    {
        return ($this->rooms[$roomId]['phase'] ?? null) === $phase;
    }

    /**
     * 重置房间状态
     */
    public function resetRoom(string $roomId): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $this->rooms[$roomId]['phase'] = GamePhase::WAITING;
        $this->rooms[$roomId]['phase_updated_at'] = time();
        $this->rooms[$roomId]['current_painter_fd'] = null;
        $this->rooms[$roomId]['current_word'] = null;
        $this->rooms[$roomId]['correct_guessers'] = [];
    }
}
