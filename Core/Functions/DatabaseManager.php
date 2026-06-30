<?php

namespace GameHub\Core\Functions;

use PDO;
use Redis;
use Exception;
use PDOException;
use GameHub\Utils\Logger;

class DatabaseManager
{
    private ?PDO $pdo = null;
    private ?Redis $redis = null;

    public function __construct()
    {
        $this->connectDatabase();
    }

    private function connectDatabase(): void
    {
        try {
            $dbconfig = [
                'mysql' => ConfigManager::get('db'),
                'redis' => ConfigManager::get('redis'),
            ];

            // MySQL PDO连接
            $dsn = "mysql:host={$dbconfig['mysql']['host']};port={$dbconfig['mysql']['port']};dbname={$dbconfig['mysql']['database']};charset={$dbconfig['mysql']['charset']}";
            $this->pdo = new PDO($dsn, $dbconfig['mysql']['username'], $dbconfig['mysql']['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            Logger::info("数据库连接成功");

            $this->ensureSchema();
            $this->ensureBootstrapAdmin();
        } catch (PDOException $e) {
            Logger::error("数据库连接失败: {error}", ['error' => $e->getMessage()]);
        }

        try {
            $dbconfig = [
                'redis' => ConfigManager::get('redis'),
            ];
            $this->redis = new Redis();
            if (!$this->redis->connect($dbconfig['redis']['host'], $dbconfig['redis']['port'], 2.5)) {
                throw new Exception('Redis连接失败');
            }
            if (!empty($dbconfig['redis']['password'])) {
                $this->redis->auth($dbconfig['redis']['password']);
            }
            if (isset($dbconfig['redis']['database'])) {
                $this->redis->select((int)$dbconfig['redis']['database']);
            }
        } catch (Exception $e) {
            Logger::error("Redis数据库连接失败: {error}", ['error' => $e->getMessage()]);
        }
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getRedis(): Redis
    {
        return $this->redis;
    }

    private function ensureSchema(): void
    {
        if (!$this->pdo) {
            return;
        }

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT PRIMARY KEY AUTO_INCREMENT,
            username VARCHAR(50) UNIQUE NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            nickname VARCHAR(50),
            avatar VARCHAR(255),
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            role VARCHAR(20) NOT NULL DEFAULT 'user',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS user_stats (
            user_id INT PRIMARY KEY,
            games_played INT DEFAULT 0,
            games_won INT DEFAULT 0,
            total_guesses INT DEFAULT 0,
            best_score INT,
            total_play_time INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS user_sessions (
            id INT PRIMARY KEY AUTO_INCREMENT,
            user_id INT NOT NULL,
            session_token VARCHAR(64) UNIQUE NOT NULL,
            fd INT,
            expires_at TIMESTAMP NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_token (session_token),
            INDEX idx_fd (fd)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS draw_game_records (
            id INT PRIMARY KEY AUTO_INCREMENT,
            room_id VARCHAR(50) NOT NULL,
            winner_user_ids VARCHAR(255),
            rounds INT NOT NULL,
            players_count INT NOT NULL,
            game_duration INT NOT NULL,
            scores_json TEXT,
            history_json TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_room (room_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS admin_bans (
            id INT PRIMARY KEY AUTO_INCREMENT,
            user_id INT NULL,
            ip VARCHAR(64) NULL,
            reason VARCHAR(255),
            expires_at TIMESTAMP NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id),
            INDEX idx_ip (ip),
            INDEX idx_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS admin_action_logs (
            id INT PRIMARY KEY AUTO_INCREMENT,
            admin_user_id INT NOT NULL,
            action VARCHAR(50) NOT NULL,
            payload_json TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_admin (admin_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        if (!$this->columnExists('users', 'role')) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'user'");
        }
        if (!$this->columnExists('users', 'status')) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
        }
    }

    private function ensureBootstrapAdmin(): void
    {
        $adminConfig = ConfigManager::get('admin.bootstrap', []);
        if (empty($adminConfig['username']) || empty($adminConfig['password'])) {
            return;
        }

        if ($this->hasAdminUser()) {
            return;
        }

        $nickname = $adminConfig['nickname'] ?? '管理员';
        $this->registerUser($adminConfig['username'], $adminConfig['password'], $nickname, 'admin');
        Logger::warning("已创建初始管理员账号: {username}", ['username' => $adminConfig['username']]);
    }

    private function hasAdminUser(): bool
    {
        try {
            $stmt = $this->pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
            return (bool)$stmt->fetch();
        } catch (Exception $e) {
            Logger::error("检查管理员失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function columnExists(string $table, string $column): bool
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function registerUser(string $username, string $password, string $nickname = '', string $role = 'user'): array
    {
        try {
            Logger::database("用户注册尝试", ['username' => $username, 'nickname' => $nickname, 'role' => $role]);

            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                throw new Exception('用户名已存在');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $nickname = $nickname ?: $username;

            $stmt = $this->pdo->prepare("
                INSERT INTO users (username, password_hash, nickname, role) 
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$username, $passwordHash, $nickname, $role]);
            $userId = (int)$this->pdo->lastInsertId();

            $stmt = $this->pdo->prepare("INSERT INTO user_stats (user_id) VALUES (?)");
            $stmt->execute([$userId]);

            $this->pdo->commit();

            return [
                'success' => true,
                'user_id' => $userId,
                'message' => '注册成功',
                'action' => 'reg'
            ];
        } catch (Exception $e) {
            if ($this->pdo && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'action' => 'reg'
            ];
        }
    }

    public function loginUser(string $username, string $password): array
    {
        try {
            Logger::database("用户登录尝试", ['username' => $username]);

            $stmt = $this->pdo->prepare("
                SELECT id, username, password_hash, nickname, avatar, role, status
                FROM users 
                WHERE username = ?
            ");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                Logger::warning("用户登录失败: 用户名或密码错误", ['username' => $username]);
                return [
                    'success' => false,
                    'message' => '用户名或密码错误',
                    'action' => 'login'
                ];
            }

            if (($user['status'] ?? 'active') !== 'active') {
                return [
                    'success' => false,
                    'message' => '账号状态异常，无法登录',
                    'action' => 'login'
                ];
            }

            $banInfo = $this->isUserBanned((int)$user['id']);
            if ($banInfo) {
                return [
                    'success' => false,
                    'message' => '账号已被封禁: ' . ($banInfo['reason'] ?? '无'),
                    'action' => 'login'
                ];
            }

            Logger::info("用户登录验证成功", ['user_id' => $user['id'], 'username' => $username]);

            return [
                'success' => true,
                'user' => $user
            ];
        } catch (Exception $e) {
            Logger::error("用户登录异常: {error}", ['error' => $e->getMessage(), 'username' => $username]);
            return [
                'success' => false,
                'message' => '登录失败: ' . $e->getMessage(),
                'action' => 'login'
            ];
        }
    }

    public function createSession(int $userId, string $token, int $fd, int $expireDays = 7): bool
    {
        try {
            $this->pdo->prepare("DELETE FROM user_sessions WHERE expires_at < NOW()")->execute();

            $stmt = $this->pdo->prepare("DELETE FROM user_sessions WHERE user_id = ?");
            $stmt->execute([$userId]);

            $expiresAt = date('Y-m-d H:i:s', time() + $expireDays * 24 * 3600);
            $stmt = $this->pdo->prepare("
                INSERT INTO user_sessions (user_id, session_token, fd, expires_at) 
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$userId, $token, $fd, $expiresAt]);

            Logger::debug("创建用户会话", ['user_id' => $userId, 'fd' => $fd]);

            return true;
        } catch (Exception $e) {
            Logger::error("创建用户会话失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return false;
        }
    }

    public function validateToken(string $token): ?array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.id, u.username, u.nickname, u.avatar, u.role, u.status, us.fd
                FROM user_sessions us
                JOIN users u ON us.user_id = u.id
                WHERE us.session_token = ? AND us.expires_at > NOW()
            ");
            $stmt->execute([$token]);
            $session = $stmt->fetch();

            if ($session) {
                if (($session['status'] ?? 'active') !== 'active') {
                    Logger::warning("用户状态异常，拒绝Token验证", ['user_id' => $session['id'], 'status' => $session['status'] ?? null]);
                    return null;
                }
                $banInfo = $this->isUserBanned((int)$session['id']);
                if ($banInfo) {
                    return null;
                }
                Logger::debug("Token验证成功", ['token' => substr($token, 0, 10) . '...', 'user_id' => $session['id']]);
            } else {
                Logger::debug("Token验证失败或已过期", ['token' => substr($token, 0, 10) . '...']);
            }

            return $session ?: null;
        } catch (Exception $e) {
            Logger::error("Token验证异常: {error}", ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function updateSessionFd(string $token, int $fd): bool
    {
        try {
            $stmt = $this->pdo->prepare("SELECT expires_at FROM user_sessions WHERE session_token = ? AND expires_at > NOW()");
            $stmt->execute([$token]);
            $session = $stmt->fetch();

            if (!$session) {
                Logger::warning("更新会话FD失败：会话不存在或已过期", [
                    'token' => substr($token, 0, 10) . '...',
                    'fd' => $fd
                ]);
                return false;
            }

            $currentExpiresAt = $session['expires_at'];
            $stmt = $this->pdo->prepare("UPDATE user_sessions SET fd = ?, expires_at = ? WHERE session_token = ? AND expires_at = ?");
            $result = $stmt->execute([$fd, $currentExpiresAt, $token, $currentExpiresAt]);

            Logger::debug("更新会话FD成功", [
                'token' => substr($token, 0, 10) . '...',
                'fd' => $fd,
                'expires_at' => $currentExpiresAt,
                'success' => $result
            ]);

            return $result;
        } catch (Exception $e) {
            Logger::error("更新会话FD失败: {error}", [
                'error' => $e->getMessage(),
                'token' => substr($token, 0, 10) . '...'
            ]);
            return false;
        }
    }

    public function getUserProfile(int $userId): ?array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.id, u.username, u.nickname, u.avatar, u.created_at, u.role,
                       us.games_played, us.games_won, us.total_guesses, us.best_score, us.total_play_time
                FROM users u 
                LEFT JOIN user_stats us ON u.id = us.user_id 
                WHERE u.id = ?
            ");
            $stmt->execute([$userId]);
            $profile = $stmt->fetch();

            Logger::debug("获取用户资料", ['user_id' => $userId, 'found' => !empty($profile)]);

            return $profile;
        } catch (Exception $e) {
            Logger::error("获取用户资料失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return null;
        }
    }

    public function updateUserStats(int $userId, bool $won, int $score, int $gameDuration): bool
    {
        try {
            $wonInt = $won ? 1 : 0;

            $stmt = $this->pdo->prepare("
                UPDATE user_stats 
                SET games_played = games_played + 1,
                    games_won = games_won + ?,
                    total_guesses = total_guesses + ?,
                    total_play_time = total_play_time + ?,
                    best_score = CASE 
                        WHEN best_score IS NULL OR ? > best_score THEN ? 
                        ELSE best_score 
                    END,
                    updated_at = NOW()
                WHERE user_id = ?
            ");

            $result = $stmt->execute([$wonInt, $score, $gameDuration, $score, $score, $userId]);

            Logger::debug("更新用户统计", [
                'user_id' => $userId,
                'won' => $won,
                'score' => $score,
                'game_duration' => $gameDuration,
                'success' => $result
            ]);

            return $result;
        } catch (Exception $e) {
            Logger::error("更新用户统计失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return false;
        }
    }

    public function recordDrawGame(string $roomId, array $winnerIds, int $rounds, int $playersCount, int $gameDuration, array $scores, array $history): bool
    {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO draw_game_records (room_id, winner_user_ids, rounds, players_count, game_duration, scores_json, history_json) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $result = $stmt->execute([
                $roomId,
                implode(',', $winnerIds),
                $rounds,
                $playersCount,
                $gameDuration,
                json_encode($scores, JSON_UNESCAPED_UNICODE),
                json_encode($history, JSON_UNESCAPED_UNICODE)
            ]);

            Logger::debug("记录绘画游戏结果", [
                'room_id' => $roomId,
                'winner_ids' => $winnerIds,
                'rounds' => $rounds,
                'success' => $result
            ]);

            return $result;
        } catch (Exception $e) {
            Logger::error("记录绘画游戏结果失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function getLeaderboard(int $limit = 10): array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.id, u.username, u.nickname,
                       us.games_played, us.games_won, us.best_score,
                       ROUND((us.games_won / GREATEST(us.games_played, 1)) * 100, 2) as win_rate
                FROM users u
                JOIN user_stats us ON u.id = us.user_id
                WHERE us.games_played > 0
                ORDER BY us.games_won DESC, us.best_score DESC, win_rate DESC
                LIMIT ?
            ");
            $stmt->execute([$limit]);
            $leaderboard = $stmt->fetchAll();

            Logger::debug("获取排行榜", ['limit' => $limit, 'count' => count($leaderboard)]);

            return $leaderboard;
        } catch (Exception $e) {
            Logger::error("获取排行榜失败: {error}", ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function logoutUser(int $fd): bool
    {
        try {
            $stmt = $this->pdo->prepare("DELETE FROM user_sessions WHERE fd = ?");
            $result = $stmt->execute([$fd]);

            Logger::debug("用户登出", ['fd' => $fd, 'success' => $result]);

            return $result;
        } catch (Exception $e) {
            Logger::error("用户登出失败: {error}", ['error' => $e->getMessage(), 'fd' => $fd]);
            return false;
        }
    }

    public function cleanupExpiredSessions(): void
    {
        try {
            $stmt = $this->pdo->prepare("DELETE FROM user_sessions WHERE expires_at < NOW()");
            $deletedCount = $stmt->execute() ? $stmt->rowCount() : 0;

            Logger::debug("清理过期会话", ['deleted_count' => $deletedCount]);
        } catch (Exception $e) {
            Logger::error("清理过期会话失败: {error}", ['error' => $e->getMessage()]);
        }
    }

    public function executeDebugQuery(string $sql): array
    {
        try {
            Logger::debug("执行调试SQL", ['sql' => $sql]);

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();

            if (stripos($sql, 'SELECT') === 0) {
                $result = $stmt->fetchAll();
                return [
                    'success' => true,
                    'type' => 'SELECT',
                    'row_count' => $stmt->rowCount(),
                    'data' => $result
                ];
            }

            return [
                'success' => true,
                'type' => 'UPDATE/INSERT/DELETE',
                'row_count' => $stmt->rowCount(),
                'message' => '操作执行成功'
            ];
        } catch (Exception $e) {
            Logger::error("执行调试SQL失败: {error}", ['error' => $e->getMessage(), 'sql' => $sql]);
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    public function getUserDetails(int $userId): ?array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.*, us.* 
                FROM users u 
                LEFT JOIN user_stats us ON u.id = us.user_id 
                WHERE u.id = ?
            ");
            $stmt->execute([$userId]);
            $userDetails = $stmt->fetch();

            Logger::debug("获取用户详细信息", ['user_id' => $userId, 'found' => !empty($userDetails)]);

            return $userDetails;
        } catch (Exception $e) {
            Logger::error("获取用户详细信息失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return null;
        }
    }

    public function updateUserData(int $userId, array $data): bool
    {
        try {
            $fields = [];
            $values = [];

            foreach ($data as $field => $value) {
                $fields[] = "{$field} = ?";
                $values[] = $value;
            }

            if (empty($fields)) {
                return false;
            }

            $values[] = $userId;
            $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
            $stmt = $this->pdo->prepare($sql);
            $result = $stmt->execute($values);

            Logger::debug("更新用户数据", ['user_id' => $userId, 'data' => $data, 'success' => $result]);

            return $result;
        } catch (Exception $e) {
            Logger::error("更新用户数据失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return false;
        }
    }

    public function updateUserStatsData(int $userId, array $data): bool
    {
        try {
            $fields = [];
            $values = [];

            foreach ($data as $field => $value) {
                $fields[] = "{$field} = ?";
                $values[] = $value;
            }

            if (empty($fields)) {
                return false;
            }

            $values[] = $userId;
            $sql = "UPDATE user_stats SET " . implode(', ', $fields) . " WHERE user_id = ?";
            $stmt = $this->pdo->prepare($sql);
            $result = $stmt->execute($values);

            Logger::debug("更新用户统计数据", ['user_id' => $userId, 'data' => $data, 'success' => $result]);

            return $result;
        } catch (Exception $e) {
            Logger::error("更新用户统计数据失败: {error}", ['error' => $e->getMessage(), 'user_id' => $userId]);
            return false;
        }
    }

    public function getAllOnlineUsers(): array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT us.*, u.username, u.nickname, u.role 
                FROM user_sessions us 
                JOIN users u ON us.user_id = u.id 
                WHERE us.expires_at > NOW()
            ");
            $stmt->execute();
            $onlineUsers = $stmt->fetchAll();

            Logger::debug("获取在线用户列表", ['count' => count($onlineUsers)]);

            return $onlineUsers;
        } catch (Exception $e) {
            Logger::error("获取在线用户列表失败: {error}", ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function isAdminUser(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare("SELECT role FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $role = $stmt->fetchColumn();
            return $role === 'admin';
        } catch (Exception $e) {
            Logger::error("检查管理员权限失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function setUserRole(int $userId, string $role): bool
    {
        try {
            $stmt = $this->pdo->prepare("UPDATE users SET role = ? WHERE id = ?");
            return $stmt->execute([$role, $userId]);
        } catch (Exception $e) {
            Logger::error("更新用户角色失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function addBan(?int $userId, ?string $ip, ?string $reason, ?string $expiresAt, int $createdBy): bool
    {
        try {
            $stmt = $this->pdo->prepare("INSERT INTO admin_bans (user_id, ip, reason, expires_at, created_by) VALUES (?, ?, ?, ?, ?)");
            return $stmt->execute([$userId, $ip, $reason, $expiresAt, $createdBy]);
        } catch (Exception $e) {
            Logger::error("添加封禁失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function removeBanByUser(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare("DELETE FROM admin_bans WHERE user_id = ?");
            return $stmt->execute([$userId]);
        } catch (Exception $e) {
            Logger::error("解除封禁失败: {error}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function isUserBanned(?int $userId, ?string $ip = null): ?array
    {
        try {
            if ($userId) {
                $stmt = $this->pdo->prepare("SELECT * FROM admin_bans WHERE user_id = ? AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY id DESC LIMIT 1");
                $stmt->execute([$userId]);
                $ban = $stmt->fetch();
                if ($ban) {
                    return $ban;
                }
            }

            if ($ip) {
                $stmt = $this->pdo->prepare("SELECT * FROM admin_bans WHERE ip = ? AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY id DESC LIMIT 1");
                $stmt->execute([$ip]);
                $ban = $stmt->fetch();
                if ($ban) {
                    return $ban;
                }
            }

            return null;
        } catch (Exception $e) {
            Logger::error("查询封禁失败: {error}", ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function logAdminAction(int $adminUserId, string $action, array $payload = []): void
    {
        try {
            $stmt = $this->pdo->prepare("INSERT INTO admin_action_logs (admin_user_id, action, payload_json) VALUES (?, ?, ?)");
            $stmt->execute([$adminUserId, $action, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        } catch (Exception $e) {
            Logger::error("记录管理员操作失败: {error}", ['error' => $e->getMessage()]);
        }
    }
}
