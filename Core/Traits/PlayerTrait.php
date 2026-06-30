<?php

namespace GameHub\Core\Traits;

trait PlayerTrait
{
    protected array $playerStats = [];

    public function initPlayerStats(int $fd, ?int $userId = null): void
    {
        $this->playerStats[$fd] = [
            'user_id' => $userId,
            'games_played' => 0,
            'games_won' => 0,
            // 兼容旧字段：这里将其作为“总得分”使用
            'total_guesses' => 0,
            'best_score' => null,
            'average_guesses' => 0,
            'current_game_start' => null
        ];
    }

    protected function updatePlayerStats(int $fd, bool $won, int $score, int $gameDuration): void
    {
        if (!isset($this->playerStats[$fd])) {
            $this->initPlayerStats($fd);
        }

        $stats = &$this->playerStats[$fd];
        $stats['games_played']++;

        if ($won) {
            $stats['games_won']++;
        }

        // 兼容旧字段：total_guesses 作为总得分
        $stats['total_guesses'] += $score;

        if ($stats['best_score'] === null || $score > $stats['best_score']) {
            $stats['best_score'] = $score;
        }

        $stats['average_guesses'] = $stats['games_played'] > 0
            ? ($stats['total_guesses'] / $stats['games_played'])
            : 0;
    }

    protected function getPlayerDisplayName(int $fd, string $roomId): string
    {
        $playerInfo = $this->rooms[$roomId]['players'][$fd] ?? null;
        if ($playerInfo && !empty($playerInfo['user_info']['nickname'])) {
            return $playerInfo['user_info']['nickname'];
        }
        if ($playerInfo && !empty($playerInfo['user_info']['username'])) {
            return $playerInfo['user_info']['username'];
        }
        return "玩家{$fd}";
    }

    public function getPlayerStatsData(int $fd): ?array
    {
        return $this->playerStats[$fd] ?? null;
    }

    public function getAllPlayers(): array
    {
        return $this->playerStats;
    }

    public function getPlayerStats(): array
    {
        return $this->playerStats;
    }
}
