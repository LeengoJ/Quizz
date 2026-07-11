<?php

declare(strict_types=1);

// Created: 2026-07-07
// Concurrency Service - Redis-based atomic operations for quiz submissions
// Wraps Lua scripts (saveAnswer.lua, submitQuiz.lua) for PHP usage

namespace app\services;

use Yii;
use app\models\ErrorLog;
use app\components\MonologComponent;

/**
 * Concurrency Service
 * 
 * Provides atomic operations for the quiz platform using Redis Lua scripts.
 * Prevents race conditions during answer saving and submission.
 * 
 * Key Methods:
 *   saveAnswer(sessionId, userId, questionId, selectedOptions) - Atomic answer save
 *   submitQuiz(sessionId, userId, submissionId) - Atomic submit with lock
 *   getSessionStatus(sessionId) - Get session status from Redis
 *   setSessionStatus(sessionId, status, ttl) - Set session status in Redis
 *   getRemainingTime(sessionId) - Get timer remaining time
 */
class ConcurrencyService
{
    /** @var string|null SHA1 of saveAnswer.lua */
    private ?string $_saveAnswerSha = null;

    /** @var string|null SHA1 of submitQuiz.lua */
    private ?string $_submitQuizSha = null;

    /**
     * Get Redis connection
     */
    private function getRedis()
    {
        if (!Yii::$app->has('redis')) {
            throw new \RuntimeException('Redis component not available');
        }
        return Yii::$app->redis;
    }

    /**
     * Load and cache Lua script SHA
     */
    private function getScriptSha(string $scriptName): string
    {
        $redis = $this->getRedis();
        $scriptPath = Yii::getAlias('@app/../redis/lua/' . $scriptName);

        if (!file_exists($scriptPath)) {
            throw new \RuntimeException("Lua script not found: {$scriptPath}");
        }

        $script = file_get_contents($scriptPath);
        return $redis->executeCommand('SCRIPT', ['LOAD', $script]);
    }

    /**
     * Get cached SHA for saveAnswer.lua
     */
    private function getSaveAnswerSha(): string
    {
        if ($this->_saveAnswerSha === null) {
            $this->_saveAnswerSha = $this->getScriptSha('saveAnswer.lua');
        }
        return $this->_saveAnswerSha;
    }

    /**
     * Get cached SHA for submitQuiz.lua
     */
    private function getSubmitQuizSha(): string
    {
        if ($this->_submitQuizSha === null) {
            $this->_submitQuizSha = $this->getScriptSha('submitQuiz.lua');
        }
        return $this->_submitQuizSha;
    }

    /**
     * Save answer atomically using Redis Lua script
     * 
     * @param int $sessionId Session ID
     * @param int $userId User ID
     * @param int $questionId Question ID
     * @param array $selectedOptions Selected option IDs
     * @return array{status: string, answer_count?: int, question_id?: int}
     */
    public function saveAnswer(int $sessionId, int $userId, int $questionId, array $selectedOptions): array
    {
        try {
            $redis = $this->getRedis();
            $sha = $this->getSaveAnswerSha();

            $result = $redis->executeCommand('EVALSHA', [
                $sha,
                6,
                "session:status:{$sessionId}",
                "answer:{$sessionId}:{$userId}:{$questionId}",
                "counter:{$sessionId}:{$userId}",
                (string) $userId,
                (string) $questionId,
                json_encode($selectedOptions),
            ]);

            $data = json_decode($result, true);
            if ($data === null) {
                return ['status' => 'error', 'message' => 'Invalid response from Lua script'];
            }

            MonologComponent::log('submission', 'debug', 'Answer saved via ConcurrencyService', [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'question_id' => $questionId,
                'result' => $data['status'],
            ]);

            return $data;

        } catch (\Throwable $e) {
            MonologComponent::log('submission', 'error', 'ConcurrencyService::saveAnswer failed', [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'question_id' => $questionId,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Submit quiz atomically using Redis Lua script
     * 
     * Uses SETNX to prevent double submission in concurrent environments.
     * Pushes submission data to Redis queue for async worker processing.
     * 
     * @param int $sessionId Session ID
     * @param int $userId User ID
     * @param int $submissionId Submission ID
     * @return array{status: string, position?: int, submission_id?: int}
     */
    public function submitQuiz(int $sessionId, int $userId, int $submissionId): array
    {
        try {
            $redis = $this->getRedis();
            $sha = $this->getSubmitQuizSha();

            $userData = json_encode([
                'userId' => $userId,
                'sessionId' => $sessionId,
                'submissionId' => $submissionId,
            ]);

            $result = $redis->executeCommand('EVALSHA', [
                $sha,
                4,
                "session:status:{$sessionId}",
                "submission:{$sessionId}:{$userId}:lock",
                "queue:submissions",
                $userData,
            ]);

            $data = json_decode($result, true);
            if ($data === null) {
                return ['status' => 'error', 'message' => 'Invalid response from Lua script'];
            }

            MonologComponent::log('submission', 'info', 'Quiz submitted via ConcurrencyService', [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'submission_id' => $submissionId,
                'result' => $data['status'],
                'position' => $data['position'] ?? null,
            ]);

            return $data;

        } catch (\Throwable $e) {
            MonologComponent::log('submission', 'error', 'ConcurrencyService::submitQuiz failed', [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'submission_id' => $submissionId,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Get session status from Redis
     * 
     * @param int $sessionId Session ID
     * @return string|null Status string or null if not found
     */
    public function getSessionStatus(int $sessionId): ?string
    {
        try {
            $redis = $this->getRedis();
            return $redis->get("session:status:{$sessionId}");
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Set session status in Redis with TTL
     * 
     * @param int $sessionId Session ID
     * @param string $status Status (active, waiting, ended, cancelled)
     * @param int $ttl TTL in seconds (default: 4 hours)
     */
    public function setSessionStatus(int $sessionId, string $status, int $ttl = 14400): void
    {
        try {
            $redis = $this->getRedis();
            $redis->setex("session:status:{$sessionId}", $ttl, $status);
        } catch (\Throwable $e) {
            MonologComponent::log('submission', 'error', 'Failed to set session status in Redis', [
                'session_id' => $sessionId,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get remaining time from Redis timer
     * 
     * @param int $sessionId Session ID
     * @return int|null Remaining seconds or null
     */
    public function getRemainingTime(int $sessionId): ?int
    {
        try {
            $redis = $this->getRedis();
            $remaining = $redis->get("timer:remaining:{$sessionId}");
            return $remaining !== null ? (int) $remaining : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Check if user has already submitted
     * 
     * @param int $sessionId Session ID
     * @param int $userId User ID
     * @return bool
     */
    public function hasSubmitted(int $sessionId, int $userId): bool
    {
        try {
            $redis = $this->getRedis();
            return (bool) $redis->exists("submission:{$sessionId}:{$userId}:lock");
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get submission info from Redis
     * 
     * @param int $submissionId Submission ID
     * @return array|null
     */
    public function getSubmissionInfo(int $submissionId): ?array
    {
        try {
            $redis = $this->getRedis();
            $data = $redis->get("submission:info:{$submissionId}");
            return $data ? json_decode($data, true) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Pop a submission from the queue (for worker)
     * 
     * @param int $timeout Timeout in seconds for BRPOP
     * @return array|null Submission data or null
     */
    public function popSubmission(int $timeout = 30): ?array
    {
        try {
            $redis = $this->getRedis();
            $result = $redis->brpop("queue:submissions", $timeout);
            if ($result && isset($result[1])) {
                return json_decode($result[1], true);
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Get queue length
     * 
     * @return int
     */
    public function getQueueLength(): int
    {
        try {
            $redis = $this->getRedis();
            return (int) $redis->llen("queue:submissions");
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Notify WebSocket server about submission result
     * 
     * @param int $sessionId Session ID
     * @param int $userId User ID
     * @param array $resultData Scoring result data
     * @return bool
     */
    public function notifyWebSocket(int $sessionId, int $userId, array $resultData): bool
    {
        try {
            $wsUrl = Yii::$app->params['wsBaseUrl'] ?? 'http://localhost:3001';
            $wsApiKey = Yii::$app->params['wsInternalApiKey'] ?? getenv('WS_INTERNAL_API_KEY');

            if (empty($wsApiKey)) {
                return false;
            }

            // Notify student
            $this->sendWsRequest($wsUrl . '/internal/broadcast-user', $wsApiKey, [
                'sessionId' => $sessionId,
                'userId' => $userId,
                'event' => 'submission:result',
                'data' => $resultData,
            ]);

            // Notify teacher
            $this->sendWsRequest($wsUrl . '/internal/broadcast', $wsApiKey, [
                'sessionId' => $sessionId,
                'event' => 'submission:new',
                'data' => [
                    'submission_id' => $resultData['submission_id'] ?? null,
                    'user_id' => $userId,
                    'score' => $resultData['score'] ?? null,
                    'passed' => $resultData['passed'] ?? null,
                ],
            ]);

            return true;
        } catch (\Throwable $e) {
            MonologComponent::log('submission', 'error', 'WebSocket notification failed', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Send HTTP request to WebSocket server
     */
    private function sendWsRequest(string $url, string $apiKey, array $data): void
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-API-Key: ' . $apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}