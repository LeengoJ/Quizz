<?php

declare(strict_types=1);

// Created: 2026-07-07
// QuizSession model for Quiz Platform

namespace app\models;

/**
 * QuizSession model - Active Record for `quiz_sessions` table
 *
 * @property int $id
 * @property int $quiz_id
 * @property string $token Unique token for students to join
 * @property string $status (waiting, active, ended, cancelled)
 * @property string|null $started_at When quiz timer started
 * @property string|null $ended_at When quiz timer ended
 * @property string|null $scheduled_start Scheduled start time
 * @property int $created_by Teacher who created session
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Quiz $quiz Quiz this session belongs to
 * @property User $creator Teacher who created session
 * @property Submission[] $submissions Student submissions
 */
class QuizSession extends \yii\db\ActiveRecord
{
    // Status constants
    const STATUS_WAITING = 'waiting';
    const STATUS_ACTIVE = 'active';
    const STATUS_ENDED = 'ended';
    const STATUS_CANCELLED = 'cancelled';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'quiz_sessions';
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'timestamp' => [
                'class' => \yii\behaviors\TimestampBehavior::class,
                'value' => new \yii\db\Expression('NOW()'),
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['quiz_id', 'created_by'], 'required'],
            [['quiz_id'], 'exist', 'targetClass' => Quiz::class, 'targetAttribute' => 'id'],
            [['created_by'], 'exist', 'targetClass' => User::class, 'targetAttribute' => 'id'],
            [['token'], 'string', 'max' => 32],
            [['token'], 'unique'],
            [['status'], 'in', 'range' => [self::STATUS_WAITING, self::STATUS_ACTIVE, self::STATUS_ENDED, self::STATUS_CANCELLED]],
            [['started_at', 'ended_at', 'scheduled_start'], 'datetime', 'format' => 'php:Y-m-d H:i:s'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'quiz_id' => 'Quiz ID',
            'token' => 'Token',
            'status' => 'Status',
            'started_at' => 'Started At',
            'ended_at' => 'Ended At',
            'scheduled_start' => 'Scheduled Start',
            'created_by' => 'Created By',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the quiz this session belongs to
     */
    public function getQuiz(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Quiz::class, ['id' => 'quiz_id']);
    }

    /**
     * Gets the teacher who created this session
     */
    public function getCreator(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    /**
     * Gets student submissions for this session
     */
    public function getSubmissions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(Submission::class, ['session_id' => 'id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Generate unique token for session
     * Uses 8-character uppercase alphanumeric string (36^8 ≈ 2.8T combinations)
     * 
     * @throws \RuntimeException if cannot generate unique token after 10 attempts
     */
    public function generateToken(): void
    {
        $maxAttempts = 10;
        for ($i = 0; $i < $maxAttempts; $i++) {
            $this->token = strtoupper(substr(md5(uniqid(mt_rand(), true) . microtime()), 0, 8));
            if (!static::find()->where(['token' => $this->token])->exists()) {
                return;
            }
        }
        
        throw new \RuntimeException('Failed to generate unique token after ' . $maxAttempts . ' attempts');
    }

    /**
     * Create new session with token
     */
    public static function create(int $quizId, int $teacherId): ?self
    {
        $session = new self();
        $session->quiz_id = $quizId;
        $session->created_by = $teacherId;
        $session->generateToken();
        $session->status = self::STATUS_WAITING;
        
        if ($session->save()) {
            return $session;
        }
        
        return null;
    }

    /**
     * Check if session is waiting
     */
    public function isWaiting(): bool
    {
        return $this->status === self::STATUS_WAITING;
    }

    /**
     * Check if session is active
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Check if session is ended
     */
    public function isEnded(): bool
    {
        return $this->status === self::STATUS_ENDED;
    }

    /**
     * Check if session is cancelled
     */
    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Start the quiz session
     */
    public function start(): bool
    {
        if (!$this->isWaiting()) {
            return false;
        }
        
        $this->status = self::STATUS_ACTIVE;
        $this->started_at = date('Y-m-d H:i:s');
        
        return $this->save(false);
    }

    /**
     * End the quiz session
     */
    public function end(): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        
        $this->status = self::STATUS_ENDED;
        $this->ended_at = date('Y-m-d H:i:s');
        
        return $this->save(false);
    }

    /**
     * Cancel the quiz session
     */
    public function cancel(): bool
    {
        if ($this->isEnded() || $this->isCancelled()) {
            return false;
        }
        
        $this->status = self::STATUS_CANCELLED;
        
        return $this->save(false);
    }

    /**
     * Get remaining time in seconds (null if not active)
     */
    public function getRemainingTime(): ?int
    {
        if (!$this->isActive() || !$this->started_at) {
            return null;
        }
        
        $quiz = $this->quiz;
        $endTime = strtotime($this->started_at) + $quiz->duration_seconds;
        $remaining = $endTime - time();
        
        return max(0, $remaining);
    }

    /**
     * Check if time has expired
     */
    public function hasTimeExpired(): bool
    {
        $remaining = $this->getRemainingTime();
        return $remaining !== null && $remaining === 0;
    }

    /**
     * Get submission count
     */
    public function getSubmissionCount(): int
    {
        return (int) $this->getSubmissions()->count();
    }

    /**
     * Get graded submissions count
     */
    public function getGradedCount(): int
    {
        return (int) $this->getSubmissions()
            ->where(['status' => Submission::STATUS_GRADED])
            ->count();
    }

    /**
     * Get pending submissions count
     */
    public function getPendingCount(): int
    {
        return (int) $this->getSubmissions()
            ->where(['status' => [Submission::STATUS_IN_PROGRESS, Submission::STATUS_SUBMITTED]])
            ->count();
    }

    /**
     * Check if user has joined (has submission)
     */
    public function hasUserJoined(int $userId): bool
    {
        return $this->getSubmissions()
            ->where(['user_id' => $userId])
            ->exists();
    }

    /**
     * Get user's submission in this session
     */
    public function getUserSubmission(int $userId): ?Submission
    {
        return $this->getSubmissions()
            ->where(['user_id' => $userId])
            ->one();
    }

    /**
     * Find session by token
     */
    public static function findByToken(string $token): ?self
    {
        return static::findOne(['token' => strtoupper($token)]);
    }

    /**
     * Scope: Active sessions
     */
    public static function findActive(): \yii\db\ActiveQuery
    {
        return static::find()->where(['status' => [self::STATUS_WAITING, self::STATUS_ACTIVE]]);
    }

    /**
     * Scope: Sessions for teacher
     */
    public static function findByTeacher(int $teacherId): \yii\db\ActiveQuery
    {
        return static::find()->where(['created_by' => $teacherId]);
    }

    /**
     * Scope: Sessions for quiz
     */
    public static function findByQuiz(int $quizId): \yii\db\ActiveQuery
    {
        return static::find()->where(['quiz_id' => $quizId]);
    }
}