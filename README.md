# 你画我猜（Swoole 实时多人版）

这是一个基于 Swoole WebSocket 的实时多人“你画我猜”游戏服务端，内置完整房间系统、状态机闭环、画板同步、猜词判定、结算、统计与管理员控制台。前端已随项目提供并通过服务端直接托管。

## 功能特性

### 核心玩法
- 多房间并行游戏
- 画家作画、玩家猜词
- 实时同步画板（批量绘制指令）
- 断线重连自动恢复房间状态
- 新加入玩家秒同步画板历史
- 自动回合推进与结算
- 完整状态机闭环：`WAITING -> PAINTING -> GUESSING -> JUDGING -> ROUND_END -> POST_GAME`

### 用户系统
- 注册 / 登录
- Token 认证
- 个人资料与战绩统计

### 管理员功能
- 实时查看服务器状态、房间、在线玩家
- 踢出 / 禁言 / 解禁 / 封禁 / 广播
- 强制开始 / 强制结束 / 设置词条 / 清空画布 / 调整房间配置
- 管理操作日志记录

### 数据记录
- 房间对局记录
- 玩家胜负与积分统计
- 管理员操作记录
- 房间关闭审计日志（Logs/room_*.json）

### AI 词库（可选）
- 支持配置 AI 生成词条（若未配置会使用内置词库）

## 快速开始

### 环境要求
- PHP 8.1+
- Swoole 5.0+
- Redis 6.0+
- MySQL 5.7+
- 必要扩展: `swoole`, `pdo_mysql`, `redis`

### 安装步骤

1. **克隆项目**
```bash
git clone <repository-url>
cd 你画我猜
```

2. **修改 `config.php`**
- 数据库、Redis、端口等配置
- 管理员账号初始化配置
- AI API Key（可选）

3. **启动服务器**
```bash
php server.php
```

4. **访问前端**
浏览器打开：
```
http://<server-ip>:<port>/
```

### 数据库说明
项目会在首次启动时自动创建所需数据表。部署时也可以直接导入 `schema.mysql57.sql`。

主要表包含：
- `users` 用户表
- `user_stats` 用户统计
- `user_sessions` 在线会话
- `draw_game_records` 对局记录
- `admin_bans` 封禁记录
- `admin_action_logs` 管理员操作记录

## 默认管理员账号
- 用户名：`admin`
- 密码：`admin123`

建议首次启动后尽快修改密码或在数据库中调整管理员信息。

## WebSocket 接口

### 连接方式
```
ws://server-ip:配置端口?token={token}
```
- `token` 登录后自动获得，前端会缓存并自动携带

### 通用消息格式
所有请求均为 JSON，需包含 `action` 字段。

```json
{
  "action": "action_name",
  "...": "其它参数"
}
```

### 主要动作

| 动作 | 说明 | 关键参数 |
| --- | --- | --- |
| `register` | 注册 | `username`, `password`, `nickname` |
| `login` | 登录 | `username`, `password` |
| `create_room` | 创建房间 | - |
| `join` | 加入房间 | `room_id` |
| `leave` | 离开房间 | - |
| `start_game` | 开始游戏 | `room_id` |
| `chat` | 房间聊天（猜词） | `message` |
| `draw_batch` | 画板同步 | `data` |
| `clear_canvas` | 清空画布 | - |
| `import_image` | 导入图片辅助 | 通过 `/api/upload` 上传后返回路径 |
| `painter_judge` | 画家裁定猜对 | `selected_fd`, `room_id` |
| `admin` | 管理员命令 | `command` |
| `ping` | 心跳 | - |

### 典型管理员命令
- `status`
- `rooms`
- `room room_id=xxxx`
- `players`
- `kick fd=12`
- `mute fd=12`
- `unmute fd=12`
- `ban user_id=3 minutes=30`
- `unban user_id=3`
- `broadcast message=hello`
- `force_start room_id=xxxx`
- `force_end room_id=xxxx`
- `set_word room_id=xxxx word=西瓜`
- `clear_canvas room_id=xxxx`
- `set_config room_id=xxxx max_rounds=5 time_limit=90`

## 前端说明
前端位于 `Public/index.html` 与 `Public/app.js`，由服务端直接托管。

- 登录后可选择房间或创建房间
- 画家获得题目后在画布作画
- 其他玩家在聊天框输入猜测
- 管理员登录后会自动显示管理面板并可执行指令
- 玩家断线重连会自动恢复房间状态与画板

## 项目结构

```
.
├── Core/
│   ├── GameCore.php          # 游戏核心（状态机/房间/对局）
│   ├── GameServer.php        # WebSocket 入口与静态资源托管
│   ├── DrawingManager.php    # 画板同步
│   └── Functions/
│       ├── DatabaseManager.php
│       ├── UserManager.php
│       ├── DebugManager.php
│       └── StatsManager.php
├── Enums/                    # 状态与消息枚举
├── Public/                   # 前端页面与脚本
├── Uploads/                  # 上传图像缓存
├── config.php
└── server.php
```

## 常见问题

### 1. 提示 `connected is not valid JSON`
请确保前端已经更新到 `Public/app.js` 中的安全解析逻辑，旧版本会对非 JSON 消息直接 `JSON.parse` 导致报错。

### 2. 如何接入 AI 词库？
在系统环境变量中设置 `AI_API_KEY` 或在 `config.php` 中配置对应 key 即可自动启用。

### 3. 如何查看房间审计日志？
当房间关闭时，会在 `Logs/` 目录生成 `room_*.json`，包含房间全程事件、画板历史片段以及 PHP 环境快照。

---

如需二次开发或对接更多玩法逻辑，欢迎在此基础上扩展。
