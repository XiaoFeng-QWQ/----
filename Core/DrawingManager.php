<?php

namespace GameHub\Core;

use GameHub\Utils\Logger;

class DrawingManager
{
    private array $rooms;
    private \Swoole\WebSocket\Server $server;
    private array $drawQueues = [];      // 绘画队列，用于批量发送
    private array $drawHistory = [];     // 房间绘画历史
    private array $roomImports = [];     // 房间导入图片记录
    private const SEND_INTERVAL = 50;     // 50ms发送一次
    private const MAX_BATCH_SIZE = 20;    // 最大批量点数
    private const MAX_HISTORY_SIZE = 5000;

    private static bool $timerInitialized = false;  // 静态标志位，确保定时器只初始化一次

    public function __construct(array &$rooms, \Swoole\WebSocket\Server $server)
    {
        $this->rooms = &$rooms;
        $this->server = $server;
    }

    /**
     * 初始化定时器，批量发送绘画数据
     */
    private function initTimer(): void
    {
        // 如果定时器已经初始化，直接返回
        if (self::$timerInitialized) {
            return;
        }

        Logger::debug('批量发送绘画数据定时器初始化');
        \Swoole\Timer::tick(self::SEND_INTERVAL, function () {
            foreach ($this->drawQueues as $roomId => $queue) {
                if (empty($queue)) {
                    continue;
                }

                // 批量发送给房间内所有玩家
                $batch = array_slice($queue, 0, self::MAX_BATCH_SIZE);
                $this->broadcastDrawing($roomId, $batch);

                // 移除已发送的数据
                $this->drawQueues[$roomId] = array_slice($queue, self::MAX_BATCH_SIZE);
            }
        });

        // 标记定时器已初始化
        self::$timerInitialized = true;
    }

    /**
     * 处理绘画数据
     */
    public function handleDrawBatch(string $roomId, int $painterFd, array $data): void
    {
        $this->initTimer();  // 这里只会初始化一次
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $this->appendHistory($roomId, $data);

        // 将数据加入队列
        if (!isset($this->drawQueues[$roomId])) {
            $this->drawQueues[$roomId] = [];
        }

        // 添加发送者信息
        foreach ($data as &$point) {
            array_unshift($point, $painterFd);
        }

        $this->drawQueues[$roomId] = array_merge($this->drawQueues[$roomId], $data);

        Logger::debug("绘画数据入队 {room_id} | {painter_fd} | {points_count} | {queue_size}", [
            'room_id' => $roomId,
            'painter_fd' => $painterFd,
            'points_count' => count($data),
            'queue_size' => count($this->drawQueues[$roomId])
        ]);
    }

    /**
     * 广播绘画数据到房间
     */
    private function broadcastDrawing(string $roomId, array $batch): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $message = json_encode([
            'type' => 'draw_batch',
            'data' => $batch
        ]);

        foreach ($this->rooms[$roomId]['players'] as $player) {
            if ($this->server->exists($player['fd'])) {
                $this->server->push($player['fd'], $message);
            }
        }

        Logger::debug("绘画数据广播", [
            'room_id' => $roomId,
            'batch_size' => count($batch)
        ]);
    }

    /**
     * 清空房间绘画队列
     */
    public function clearRoomQueue(string $roomId): void
    {
        unset($this->drawQueues[$roomId]);
    }

    public function clearRoomHistory(string $roomId): void
    {
        unset($this->drawHistory[$roomId], $this->roomImports[$roomId]);
    }

    public function recordImport(string $roomId, string $filePath): void
    {
        $this->roomImports[$roomId] = $filePath;
    }

    public function getRoomHistory(string $roomId): array
    {
        return $this->drawHistory[$roomId] ?? [];
    }

    public function getRoomImport(string $roomId): ?string
    {
        return $this->roomImports[$roomId] ?? null;
    }

    public function sendHistory(string $roomId, int $fd): void
    {
        if (!isset($this->rooms[$roomId])) {
            return;
        }

        $import = $this->getRoomImport($roomId);
        if ($import && $this->server->exists($fd)) {
            $this->server->push($fd, json_encode([
                'type' => 'import_image',
                'file_path' => $import,
                'history_replay' => true
            ]));
        }

        $history = $this->getRoomHistory($roomId);
        if (!empty($history) && $this->server->exists($fd)) {
            $this->server->push($fd, json_encode([
                'type' => 'draw_history',
                'data' => $history
            ]));
        }
    }

    private function appendHistory(string $roomId, array $data): void
    {
        if (!isset($this->drawHistory[$roomId])) {
            $this->drawHistory[$roomId] = [];
        }

        foreach ($data as $op) {
            $this->drawHistory[$roomId][] = $op;
        }

        $count = count($this->drawHistory[$roomId]);
        if ($count > self::MAX_HISTORY_SIZE) {
            $this->drawHistory[$roomId] = array_slice($this->drawHistory[$roomId], $count - self::MAX_HISTORY_SIZE);
        }
    }
}
