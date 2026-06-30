<?php

namespace GameHub\Enums;

enum MessageType: string
{
    case SYSTEM = 'system';
    case ERROR = 'error';
    case GAME_START = 'game_start';
    case GAME_WIN = 'game_win';
    case GUESS_RESULT = 'guess_result';
    case PLAYER_GUESS = 'player_guess';
    case LOGIN_SUCCESS = 'login_success';
    case LOGOUT_SUCCESS = 'logout_success';
    case REGISTER_SUCCESS = 'register_success';
    case PROFILE = 'profile';
    case PLAYER_STATS = 'player_stats';
    case LEADERBOARD = 'leaderboard';
    case STATUS = 'status';
    case CHAT = 'chat';
    case CREATE_ROOM = 'create_room';
    case ROOM_LIST = 'room_list';
    case DEBUG_INFO = 'debug_info';
    case PLAYER_JOINED = 'player_joined';
    case PLAYER_LEFT = 'player_left';
    case BOOTSTRAP = 'bootstrap';
    case GAME_OVER = 'game_over';
    case ADMIN_RESULT = 'admin_result';
    case DRAW_HISTORY = 'draw_history';
}
