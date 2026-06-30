<?php

namespace GameHub\Enums;

enum DebugCommand: string
{
    case TOKEN = 'TOKEN';
    case STATUS = 'STATUS';
    case ROOMS = 'ROOMS';
    case PLAYERS = 'PLAYERS';
    case MEMORY = 'MEMORY';
    case ONLINE = 'ONLINE';
    case SQL = 'SQL';
    case USER = 'USER';
    case UPDATE_USER = 'UPDATE_USER';
    case UPDATE_STATS = 'UPDATE_STATS';
    case FORCE_WIN = 'FORCE_WIN';
    case SET_TARGET = 'SET_TARGET';
    case CLEAR_ROOM = 'CLEAR_ROOM';
    case RELOAD_LEADERBOARD = 'RELOAD_LEADERBOARD';
    case FULL = 'FULL';
    case HELP = 'help';
}
