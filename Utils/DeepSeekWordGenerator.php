<?php

namespace GameHub\Utils;

use GameHub\Utils\Logger;
use GameHub\Utils\Curl;
use GameHub\Core\Functions\ConfigManager;

class DeepSeekWordGenerator
{
    private string $apiKey;
    private string $apiUrl;
    private array $generatedHistory = [];

    public function __construct()
    {
        $this->apiKey = ConfigManager::get('ai.api_key', '');
        $this->apiUrl = ConfigManager::get('ai.base_url', 'https://api.deepseek.com/v1/chat/completions');
    }

    /**
     * 生成题目
     */
    public function generateWord(string $roomId, string $difficulty = 'medium'): array
    {
        $prompt = $this->buildPrompt($difficulty);

        $maxAttempts = 3;

        for ($i = 0; $i < $maxAttempts; $i++) {
            try {
                $response = $this->callDeepSeek($prompt);
                $wordData = $this->parseResponse($response);

                if (!empty($wordData['word']) && !$this->isDuplicate($roomId, $wordData['word'])) {
                    $this->recordGeneratedWord($roomId, $wordData['word']);
                    return $wordData;
                }
            } catch (\Exception $e) {
                Logger::error("题目生成失败: " . $e->getMessage());
                break;
            }
        }

        return $this->getFallbackWord();
    }

    /**
     * 构建提示词
     */
    private function buildPrompt(string $difficulty): string
    {
        $difficultyDesc = [
            'easy' => '简单易懂的日常物品或动物，2-4个字',
            'medium' => '稍复杂的物品或常见概念，2-4个字',
            'hard' => '抽象概念、成语或专业术语，2-4个字'
        ];

        $examples = [
            'easy' => '苹果、小狗、雨伞、书包、台灯',
            'medium' => '望远镜、长颈鹿、自行车、火锅、照相机',
            'hard' => '海市蜃楼、刻舟求剑、相对论、金字塔、蒙娜丽莎'
        ];

        return "请生成一个你画我猜游戏的题目，要求如下：
                1. 难度：{$difficultyDesc[$difficulty]}
                2. 必须与以下示例不同：{$examples[$difficulty]}
                3. 适合绘画表达，不要太抽象
                4. 积极正面，不涉及敏感内容
                5. 要有创意和新意
                
                返回格式必须是严格的JSON：{
                    \"word\": \"题目\",
                    \"category\": \"类别\",
                    \"hint\": \"提示语\",
                    \"difficulty\": \"难度\"
                }";
    }

    /**
     * 调用DeepSeek API
     */
    private function callDeepSeek(string $prompt): array
    {
        if (empty($this->apiKey)) {
            throw new \Exception('API Key未配置');
        }

        $data = [
            'model' => ConfigManager::get('ai.model', 'deepseek-chat'),
            'messages' => [
                ['role' => 'system', 'content' => '你是一个你画我猜游戏的题目生成器。每次必须生成不同的题目，避免重复。返回格式必须是严格的JSON。'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => ConfigManager::get('ai.temperature', 0.8),
            'max_tokens' => ConfigManager::get('ai.max_tokens', 200),
        ];

        $curl = new Curl();
        $curl->setConnectTimeout((int)ConfigManager::get('ai.connect_timeout', 2));
        $curl->setTimeout((int)ConfigManager::get('ai.timeout', 5));
        $curl->setHeaders([
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json'
        ]);

        $response = $curl->post($this->apiUrl, json_encode($data), true);

        if ($response['code'] !== 200) {
            throw new \Exception("API请求失败: HTTP {$response['code']}");
        }

        return json_decode($response['body'], true);
    }

    /**
     * 解析响应
     */
    private function parseResponse(array $response): array
    {
        if (!isset($response['choices'][0]['message']['content'])) {
            return $this->getFallbackWord();
        }

        $content = $response['choices'][0]['message']['content'];

        // 提取JSON
        preg_match('/\{[^{}]*"word"[^{}]*\}/s', $content, $matches);

        if (isset($matches[0])) {
            $data = json_decode($matches[0], true);
            if ($data && isset($data['word'])) {
                return [
                    'word' => $data['word'],
                    'category' => $data['category'] ?? '未知',
                    'hint' => $data['hint'] ?? '猜猜看',
                    'difficulty' => $data['difficulty'] ?? 'medium'
                ];
            }
        }

        // 尝试解析整个响应
        $data = json_decode($content, true);
        if ($data && isset($data['word'])) {
            return $data;
        }

        return $this->getFallbackWord();
    }

    /**
     * 获取备用题目
     */
    private function getFallbackWord(): array
    {
        $fallbacks = [
            ['word' => '太阳', 'category' => '自然', 'hint' => '每天都会升起', 'difficulty' => 'easy'],
            ['word' => '月亮', 'category' => '自然', 'hint' => '夜晚才出现', 'difficulty' => 'easy'],
            ['word' => '星星', 'category' => '自然', 'hint' => '闪闪发光', 'difficulty' => 'easy'],
            ['word' => '花朵', 'category' => '植物', 'hint' => '五颜六色', 'difficulty' => 'easy'],
            ['word' => '大树', 'category' => '植物', 'hint' => '高大挺拔', 'difficulty' => 'easy']
        ];

        return $fallbacks[array_rand($fallbacks)];
    }

    /**
     * 检查重复
     */
    private function isDuplicate(string $roomId, string $word): bool
    {
        if (!isset($this->generatedHistory[$roomId])) {
            return false;
        }

        $recentWords = array_slice($this->generatedHistory[$roomId], -10);
        return in_array($word, $recentWords);
    }

    /**
     * 记录生成的题目
     */
    private function recordGeneratedWord(string $roomId, string $word): void
    {
        if (!isset($this->generatedHistory[$roomId])) {
            $this->generatedHistory[$roomId] = [];
        }

        $this->generatedHistory[$roomId][] = $word;

        if (count($this->generatedHistory[$roomId]) > 30) {
            array_shift($this->generatedHistory[$roomId]);
        }
    }
}
