<?php

declare(strict_types=1);

// Created: 2026-07-07
// ErrorLog model for Quiz Platform
// System error logging for debugging and monitoring

namespace app\models;

use Yii;

/**
 * ErrorLog model - Active Record for `error_logs` table
 *
 * @property int $id
 * @property string $level (debug, info, warning, error, critical)
 * @property string $category Log category (quiz, submission, websocket, etc.)
 * @property string $message Log message
 * @property string|null $context Additional context data (JSON)
 * @property string|null $stack_trace Stack trace for errors
 * @property int|null $user_id User involved in error
 * @property int|null $session_id Session involved in error
 * @property int|null $submission_id Submission involved in error
 * @property string|null $ip_address
 * @property string|null $request_url
 * @property string $created_at
 *
 * Usage:
 *   ErrorLog::log('error', 'submission', 'Failed to submit quiz', [
 *       'user_id' => 123,
 *       'session_id' => 456,
 *       'exception' => $e->getMessage()
 *   ]);
 */
class ErrorLog extends \yii\db\ActiveRecord
{
    // Level constants
    const LEVEL_DEBUG = 'debug';
    const LEVEL_INFO = 'info';
    const LEVEL_WARNING = 'warning';
    const LEVEL_ERROR = 'error';
    const LEVEL_CRITICAL = 'critical';

    // Category constants
    const CATEGORY_QUIZ = 'quiz';
    const CATEGORY_SUBMISSION = 'submission';
    const CATEGORY_WEBSOCKET = 'websocket';
    const CATEGORY_AUTH = 'auth';
    const CATEGORY_SYSTEM = 'system';
    const CATEGORY_API = 'api';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'error_logs';
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'timestamp' => [
                'class' => \yii\behaviors\TimestampBehavior::class,
                'value' => date('Y-m-d H:i:s'),
                'attributes' => [
                    \yii\db\ActiveRecord::EVENT_BEFORE_INSERT => ['created_at'],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['level', 'category', 'message'], 'required'],
            [['level'], 'in', 'range' => [self::LEVEL_DEBUG, self::LEVEL_INFO, self::LEVEL_WARNING, self::LEVEL_ERROR, self::LEVEL_CRITICAL]],
            [['category'], 'string', 'max' => 50],
            [['message'], 'string'],
            [['context', 'stack_trace'], 'string'],
            [['user_id', 'session_id', 'submission_id'], 'integer'],
            [['ip_address'], 'string', 'max' => 45],
            [['request_url'], 'string', 'max' => 255],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'level' => 'Level',
            'category' => 'Category',
            'message' => 'Message',
            'context' => 'Context',
            'stack_trace' => 'Stack Trace',
            'user_id' => 'User ID',
            'session_id' => 'Session ID',
            'submission_id' => 'Submission ID',
            'ip_address' => 'IP Address',
            'request_url' => 'Request URL',
            'created_at' => 'Created At',
        ];
    }

    // ==========================================
    // Static Log Methods (Convenience)
    // ==========================================

    /**
     * Log an event
     * 
     * @param string $level Log level
     * @param string $category Log category
     * @param string $message Log message
     * @param array $context Additional context
     * @param string|null $stackTrace Stack trace (optional)
     * @return bool Whether log was saved
     */
    public static function log(string $level, string $category, string $message, array $context = [], ?string $stackTrace = null): bool
    {
        $log = new self();
        $log->level = $level;
        $log->category = $category;
        $log->message = $message;
        $log->context = !empty($context) ? json_encode($context) : null;
        $log->stack_trace = $stackTrace;
        
        // Auto-fill request info
        $request = Yii::$app->request;
        if ($request) {
            $log->ip_address = $request->userIP;
            $log->request_url = $request->url;
        }
        
        // Auto-fill user if available
        $user = Yii::$app->user;
        if ($user && !$user->isGuest) {
            $log->user_id = $user->id;
        }
        
        // Extract session/submission from context if present
        if (isset($context['session_id'])) {
            $log->session_id = $context['session_id'];
        }
        if (isset($context['submission_id'])) {
            $log->submission_id = $context['submission_id'];
        }
        
        return $log->save(false);
    }

    /**
     * Log debug message
     */
    public static function debug(string $category, string $message, array $context = []): bool
    {
        return self::log(self::LEVEL_DEBUG, $category, $message, $context);
    }

    /**
     * Log info message
     */
    public static function info(string $category, string $message, array $context = []): bool
    {
        return self::log(self::LEVEL_INFO, $category, $message, $context);
    }

    /**
     * Log warning message
     */
    public static function warning(string $category, string $message, array $context = []): bool
    {
        return self::log(self::LEVEL_WARNING, $category, $message, $context);
    }

    /**
     * Log error message
     */
    public static function error(string $category, string $message, array $context = [], ?string $stackTrace = null): bool
    {
        return self::log(self::LEVEL_ERROR, $category, $message, $context, $stackTrace);
    }

    /**
     * Log critical error
     */
    public static function critical(string $category, string $message, array $context = [], ?string $stackTrace = null): bool
    {
        return self::log(self::LEVEL_CRITICAL, $category, $message, $context, $stackTrace);
    }

    /**
     * Log exception
     */
    public static function exception(string $category, \Throwable $exception, array $context = []): bool
    {
        return self::log(
            self::LEVEL_ERROR,
            $category,
            $exception->getMessage(),
            $context,
            $exception->getTraceAsString()
        );
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Get context as array
     */
    public function getContextArray(): array
    {
        if ($this->context === null) {
            return [];
        }
        
        return json_decode($this->context, true) ?? [];
    }

    /**
     * Check if log is critical
     */
    public function isCritical(): bool
    {
        return $this->level === self::LEVEL_CRITICAL;
    }

    /**
     * Check if log is error
     */
    public function isError(): bool
    {
        return $this->level === self::LEVEL_ERROR || $this->isCritical();
    }

    /**
     * Check if log is warning
     */
    public function isWarning(): bool
    {
        return $this->level === self::LEVEL_WARNING;
    }

    /**
     * Scope: Errors only
     */
    public static function findErrors(): \yii\db\ActiveQuery
    {
        return static::find()->where(['level' => [self::LEVEL_ERROR, self::LEVEL_CRITICAL]]);
    }

    /**
     * Scope: By category
     */
    public static function findByCategory(string $category): \yii\db\ActiveQuery
    {
        return static::find()->where(['category' => $category]);
    }

    /**
     * Scope: By user
     */
    public static function findByUser(int $userId): \yii\db\ActiveQuery
    {
        return static::find()->where(['user_id' => $userId]);
    }

    /**
     * Scope: By session
     */
    public static function findBySession(int $sessionId): \yii\db\ActiveQuery
    {
        return static::find()->where(['session_id' => $sessionId]);
    }

    /**
     * Scope: Recent logs
     */
    public static function findRecent(int $hours = 24): \yii\db\ActiveQuery
    {
        $since = date('Y-m-d H:i:s', strtotime("-{$hours} hours"));
        return static::find()->where(['>=', 'created_at', $since]);
    }

    /**
     * Get error statistics
     */
    public static function getStatistics(int $hours = 24): array
    {
        $since = date('Y-m-d H:i:s', strtotime("-{$hours} hours"));
        
        $stats = static::find()
            ->select(['level', 'COUNT(*) as count'])
            ->where(['>=', 'created_at', $since])
            ->groupBy('level')
            ->asArray()
            ->all();
        
        $result = [
            self::LEVEL_DEBUG => 0,
            self::LEVEL_INFO => 0,
            self::LEVEL_WARNING => 0,
            self::LEVEL_ERROR => 0,
            self::LEVEL_CRITICAL => 0,
        ];
        
        foreach ($stats as $row) {
            $result[$row['level']] = (int) $row['count'];
        }
        
        return $result;
    }
}