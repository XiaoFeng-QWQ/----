<?php

namespace GameHub\Core\Traits;

use GameHub\Enums\GamePhase;

trait RoomTrait
{
    protected array $rooms = [];
    protected array $playerRoomMap = [];

    protected function createNewRoom(): array
    {
        return [
            'players' => [],
            'owner_fd' => null,
            'owner_user_id' => null,
            'owner_info' => null,
            'phase' => GamePhase::WAITING,
            'phase_updated_at' => time(),
            'current_painter_fd' => null,
            'current_word' => null,
            'current_word_data' => null,
            'round_start_time' => null,
            'game_start_time' => null,
            'round_number' => 0,
            'max_rounds' => 3,
            'painting_time' => 60,
            'guessing_time' => 30,
            'judging_time' => 15,
            'post_game_time' => 8,
            'correct_guessers' => [],
            'game_history' => [],
            'last_import_image' => null,
            'created_at' => time()
        ];
    }

    public function getRoomInfo(string $roomId): ?array
    {
        return $this->rooms[$roomId] ?? null;
    }

    public function getAllRooms(): array
    {
        return $this->rooms;
    }

    public function getPlayerRoom(int $fd): ?string
    {
        return $this->playerRoomMap[$fd] ?? null;
    }

    public function getPlayerRoomMap(): array
    {
        return $this->playerRoomMap;
    }
}
