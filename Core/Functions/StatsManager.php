<?php

namespace GameHub\Core\Functions;

use GameHub\Enums\MessageType;
use GameHub\Enums\GamePhase;

class StatsManager
{
    private array $playerStats;
    private DatabaseManager $db;

    public function __construct(array &$playerStats, DatabaseManager $db)
    {
        $this->playerStats = &$playerStats;
        $this->db = $db;
    }

    public function getPlayerStats(int $fd): array
    {
        if (!isset($this->playerStats[$fd])) {
            return $this->getEmptyStats();
        }

        $stats = $this->playerStats[$fd];
        $winRate = $stats['games_played'] > 0 ? ($stats['games_won'] / $stats['games_played']) * 100 : 0;

        return [
            'type' => MessageType::PLAYER_STATS->value,
            'games_played' => $stats['games_played'],
            'games_won' => $stats['games_won'],
            'win_rate' => round($winRate, 2),
            'best_score' => $stats['best_score'],
            'average_score' => round($stats['average_guesses'], 2),
            'total_score' => $stats['total_guesses']
        ];
    }

    public function getGameStatus(int $fd, array $playerRoomMap, array $rooms): ?array
    {
        if (!isset($playerRoomMap[$fd])) {
            return null;
        }

        $roomId = $playerRoomMap[$fd];
        $room = $rooms[$roomId] ?? null;

        if (!$room) {
            return null;
        }

        $phase = $room['phase'] ?? GamePhase::WAITING;

        return [
            'type' => MessageType::STATUS->value,
            'room_id' => $roomId,
            'players_count' => count($room['players'] ?? []),
            'phase' => $phase->value,
            'message' => '游戏状态更新'
        ];
    }

    public function updateDatabaseStats(int $fd, bool $won, int $score, int $gameDuration): void
    {
        $stats = $this->playerStats[$fd] ?? null;

        if ($stats && $stats['user_id']) {
            $this->db->updateUserStats($stats['user_id'], $won, $score, $gameDuration);
        }
    }

    private function getEmptyStats(): array
    {
        return [
            'type' => MessageType::PLAYER_STATS->value,
            'games_played' => 0,
            'games_won' => 0,
            'win_rate' => 0,
            'best_score' => null,
            'average_score' => 0,
            'total_score' => 0
        ];
    }
}
