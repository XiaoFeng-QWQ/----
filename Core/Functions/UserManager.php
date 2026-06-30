<?php

namespace GameHub\Core\Functions;

class UserManager
{
    private DatabaseManager $db;

    public function __construct(DatabaseManager $db)
    {
        $this->db = $db;
    }

    public function register(string $username, string $password, string $nickname = ''): array
    {
        if (empty($username) || empty($password)) {
            return ['success' => false, 'message' => '用户名和密码不能为空'];
        }

        if (strlen($username) < 3 || strlen($username) > 50) {
            return ['success' => false, 'message' => '用户名长度必须在3-50个字符之间'];
        }

        if (strlen($password) < 6) {
            return ['success' => false, 'message' => '密码长度至少6个字符'];
        }

        return $this->db->registerUser($username, $password, $nickname, 'user');
    }

    public function login(string $username, string $password): array
    {
        if (empty($username) || empty($password)) {
            return ['success' => false, 'message' => '用户名和密码不能为空'];
        }

        $result = $this->db->loginUser($username, $password);

        if ($result['success']) {
            $token = bin2hex(random_bytes(32));
            $result['token'] = $token;
        }

        return $result;
    }

    public function createSession(int $userId, string $token, int $fd): bool
    {
        return $this->db->createSession($userId, $token, $fd);
    }

    public function validateToken(string $token): ?array
    {
        return $this->db->validateToken($token);
    }

    public function updateSessionFd(string $token, int $fd): bool
    {
        return $this->db->updateSessionFd($token, $fd);
    }

    public function logout(int $fd): bool
    {
        return $this->db->logoutUser($fd);
    }

    public function getProfile(int $userId): ?array
    {
        $profile = $this->db->getUserProfile($userId);

        if ($profile) {
            $winRate = $profile['games_played'] > 0 ? ($profile['games_won'] / $profile['games_played']) * 100 : 0;
            $avgScore = $profile['games_played'] > 0 ? $profile['total_guesses'] / $profile['games_played'] : 0;

            return [
                'username' => $profile['username'],
                'nickname' => $profile['nickname'],
                'avatar' => $profile['avatar'],
                'join_date' => $profile['created_at'],
                'games_played' => $profile['games_played'],
                'games_won' => $profile['games_won'],
                'win_rate' => round($winRate, 2),
                'best_score' => $profile['best_score'],
                'average_score' => round($avgScore, 2),
                'total_score' => $profile['total_guesses']
            ];
        }

        return null;
    }

    public function updateUserStats(int $userId, bool $won, int $score, int $gameDuration): bool
    {
        return $this->db->updateUserStats($userId, $won, $score, $gameDuration);
    }

    public function getLeaderboard(int $limit = 10): array
    {
        return $this->db->getLeaderboard($limit);
    }

    public function isAdmin(int $userId): bool
    {
        return $this->db->isAdminUser($userId);
    }
}
