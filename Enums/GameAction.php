<?php

namespace GameHub\Enums;

enum GameAction: string
{
    case PING = 'ping';
    case REGISTER = 'register';
    case LOGIN = 'login';
    case LOGOUT = 'logout';
    case PROFILE = 'profile';
    case ROOM_LIST = 'room_list';
    case CREATE_ROOM = 'create_room';
    case START_GAME = 'start_game';
    case PAINTER_JUDGE = 'painter_judge';
    case DRAW_BATCH = 'draw_batch';
    case GUESS = 'guess';
    case CLEAR_CANVAS = 'clear_canvas';
    case IMPORT_IMAGE = 'import_image';
    case JOIN = 'join';
    case STATUS = 'status';
    case STATS = 'stats';
    case LEADERBOARD = 'leaderboard';
    case CHAT = 'chat';
    case LEAVE = 'leave';
    case ADMIN = 'admin';
}
