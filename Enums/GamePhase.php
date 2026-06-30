<?php

namespace GameHub\Enums;

enum GamePhase: string
{
    case WAITING = 'waiting';           // 等待开始
    case PICKING_PAINTER = 'picking';   // 选择画师
    case PAINTING = 'painting';         // 绘画阶段
    case GUESSING = 'guessing';          // 猜测阶段
    case JUDGING = 'judging';            // 画师判决阶段
    case ROUND_END = 'round_end';        // 回合结束
    case POST_GAME = 'post_game';        // 结算阶段
}
