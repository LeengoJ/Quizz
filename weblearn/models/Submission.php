<?php

declare(strict_types=1);

// Created: 2026-07-07
// Submission model for Quiz Platform
// Includes Optimistic Lock for concurrency handling

namespace app\models;

use Yii;

/**
 * Submission model - Active Record for `submissions` table
 *
 * @property int $id
 * @property int $session_id
 * @property int $user_id
 * @property string $status (in_progress, submitted, graded, timeout)
 * @property string $started_at When student started quiz
 * @property string|null $submitted_at When student submitted
 * @property string|null $graded_at When grading completed
 * @property int|null $time_taken_seconds Time taken to complete
 * @property float|null $score Final score (percentage)
 * @property float|null $total_points Total points earned
 * @property float|null $max_points Maximum possible points
 * @property int|null $correct_count Number of correct answers
 * @property int|null $total_questions Total questions
 * @property int $version Optimistic lock version
 * @property string $created_at
 * @property string $updated_at
 *
 * @property QuizSession $session Session this submission belongs to
 * @property User $user Student who submitted
 * @property SubmissionAnswer[] $answers Individual answers
 */
class Submission extends \yii\db\ActiveRecord
{
    // Status constants
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_SUBMITTED = 'submitted';
    const STATUS_GRADED = 'graded';
    const STATUS_TIMEOUT = 'timeout';

    // Optimistic lock error message
    const OPTIMISTIC_LOCK_ERROR = 'This submission has been modified by another process. Please try again.';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'submissions';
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
            'optimisticLock' => [
                'class' => \app\behaviors\OptimisticLockBehavior::class,
                'attribute' => 'version',
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['session_id', 'user_id'], 'required'],
            [['session_id'], 'exist', 'targetClass' => QuizSession::class, 'targetAttribute' => 'id'],
            [['user_id'], 'exist', 'targetClass' => User::class, 'targetAttribute' => 'id'],
            [['status'], 'in', 'range' => [self::STATUS_IN_PROGRESS, self::STATUS_SUBMITTED, self::STATUS_GRADED, self::STATUS_TIMEOUT]],
            [['time_taken_seconds'], 'integer', 'min' => 0],
            [['score'], 'number', 'min' => 0, 'max' => 100],
            [['total_points', 'max_points'], 'number', 'min' => 0],
            [['correct_count', 'total_questions'], 'integer', 'min' => 0],
            [['version'], 'integer', 'min' => 0],
            [['started_at', 'submitted_at', 'graded_at'], 'datetime', 'format' => 'php:Y-m-d H:i:s'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'session_id' => 'Session ID',
            'user_id' => 'User ID',
            'status' => 'Status',
            'started_at' => 'Started At',
            'submitted_at' => 'Submitted At',
            'graded_at' => 'Graded At',
            'time_taken_seconds' => 'Time Taken',
            'score' => 'Score (%)',
            'total_points' => 'Total Points',
            'max_points' => 'Max Points',
            'correct_count' => 'Correct Count',
            'total_questions' => 'Total Questions',
            'version' => 'Version',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Optimistic Lock Support
    // ==========================================

    /**
     * {@inheritdoc}
     * Override to support optimistic locking
     */
    public function optimisticLock(): string
    {
        return 'version';
    }

    // Optimistic lock is handled by Yii2 core via optimisticLock() method above.
    // Yii2 automatically checks version on updates and throws StaleObjectException.
    // No manual beforeSave override needed.

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the session this submission belongs to
     */
    public function getSession(): \yii\db\ActiveQuery
    {
        return $this->hasOne(QuizSession::class, ['id' => 'session_id']);
    }

    /**
     * Gets the student who submitted
     */
    public function getUser(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    /**
     * Gets individual answers for this submission
     */
    public function getAnswers(): \yii\db\ActiveQuery
    {
        return $this->hasMany(SubmissionAnswer::class, ['submission_id' => 'id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Check if submission is in progress
     */
    public function isInProgress(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    /**
     * Check if submission is submitted
     */
    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    /**
     * Check if submission is graded
     */
    public function isGraded(): bool
    {
        return $this->status === self::STATUS_GRADED;
    }

    /**
     * Check if submission timed out
     */
    public function isTimeout(): bool
    {
        return $this->status === self::STATUS_TIMEOUT;
    }

    /**
     * Start new submission
     */
    public static function start(int $sessionId, int $userId): ?self
    {
        $submission = new self();
        $submission->session_id = $sessionId;
        $submission->user_id = $userId;
        $submission->status = self::STATUS_IN_PROGRESS;
        $submission->started_at = date('Y-m-d H:i:s');

        if ($submission->save()) {
            return $submission;
        }

        return null;
    }

    /**
     * Mark submission as submitted
     */
    public function markSubmitted(): bool
    {
        if (!$this->isInProgress()) {
            return false;
        }

        $this->status = self::STATUS_SUBMITTED;
        $this->submitted_at = date('Y-m-d H:i:s');
        $this->time_taken_seconds = strtotime($this->submitted_at) - strtotime($this->started_at);

        return $this->save(false);
    }

    /**
     * Mark submission as timeout (forced end)
     */
    public function markTimeout(): bool
    {
        if (!$this->isInProgress()) {
            return false;
        }

        $this->status = self::STATUS_TIMEOUT;
        $this->submitted_at = date('Y-m-d H:i:s');
        $this->time_taken_seconds = strtotime($this->submitted_at) - strtotime($this->started_at);

        return $this->save(false);
    }

    /**
     * Mark submission as graded with results
     */
    public function markGraded(float $score, float $totalPoints, float $maxPoints, int $correctCount, int $totalQuestions): bool
    {
        $this->status = self::STATUS_GRADED;
        $this->graded_at = date('Y-m-d H:i:s');
        $this->score = $score;
        $this->total_points = $totalPoints;
        $this->max_points = $maxPoints;
        $this->correct_count = $correctCount;
        $this->total_questions = $totalQuestions;

        return $this->save(false);
    }

    /**
     * Check if passed the quiz
     */
    public function isPassed(): bool
    {
        if (!$this->isGraded() || $this->score === null) {
            return false;
        }

        $quiz = $this->session->quiz;
        return $this->score >= $quiz->pass_score;
    }

    /**
     * Get answer for a specific question
     */
    public function getAnswerForQuestion(int $questionId): ?SubmissionAnswer
    {
        return $this->getAnswers()
            ->where(['question_id' => $questionId])
            ->one();
    }

    /**
     * Save answer for a question
     */
    public function saveAnswer(int $questionId, array $selectedOptionIds): bool
    {
        $answer = $this->getAnswerForQuestion($questionId);
        
        if ($answer === null) {
            $answer = new SubmissionAnswer();
            $answer->submission_id = $this->id;
            $answer->question_id = $questionId;
        }
        
        $answer->selected_options = json_encode($selectedOptionIds);
        $answer->answered_at = date('Y-m-d H:i:s');
        
        return $answer->save(false);
    }

    /**
     * Get all answers as array (question_id => selected_option_ids)
     */
    public function getAnswersArray(): array
    {
        $answers = [];
        foreach ($this->answers as $answer) {
            $answers[$answer->question_id] = json_decode($answer->selected_options, true) ?? [];
        }
        return $answers;
    }

    /**
     * Get time taken in human readable format
     */
    public function getTimeTakenFormatted(): string
    {
        if ($this->time_taken_seconds === null) {
            return 'N/A';
        }

        $minutes = floor($this->time_taken_seconds / 60);
        $seconds = $this->time_taken_seconds % 60;
        
        return sprintf('%02d:%02d', $minutes, $seconds);
    }

    /**
     * Scope: In progress submissions
     */
    public static function findInProgress(): \yii\db\ActiveQuery
    {
        return static::find()->where(['status' => self::STATUS_IN_PROGRESS]);
    }

    /**
     * Scope: Graded submissions
     */
    public static function findGraded(): \yii\db\ActiveQuery
    {
        return static::find()->where(['status' => self::STATUS_GRADED]);
    }

    /**
     * Scope: Submissions for session
     */
    public static function findBySession(int $sessionId): \yii\db\ActiveQuery
    {
        return static::find()->where(['session_id' => $sessionId]);
    }

    /**
     * Scope: Submissions by user
     */
    public static function findByUser(int $userId): \yii\db\ActiveQuery
    {
        return static::find()->where(['user_id' => $userId]);
    }

    /**
     * Scope: High scores (sorted by score descending)
     */
    public static function findHighScores(): \yii\db\ActiveQuery
    {
        return static::findGraded()
            ->orderBy(['score' => SORT_DESC]);
    }
}