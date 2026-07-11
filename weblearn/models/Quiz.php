<?php

declare(strict_types=1);

// Created: 2026-07-07
// Quiz model for Quiz Platform

namespace app\models;

/**
 * Quiz model - Active Record for `quizzes` table
 *
 * @property int $id
 * @property string $title
 * @property string|null $description
 * @property int $duration_seconds Time limit in seconds
 * @property float $pass_score Minimum score to pass (percentage)
 * @property int $max_attempts Maximum attempts per student
 * @property int $shuffle_questions Whether to shuffle questions
 * @property int $shuffle_options Whether to shuffle options
 * @property int $show_result_immediately Show score after submission
 * @property int $show_correct_answers Show correct answers after ends
 * @property string $status (draft, published, archived)
 * @property int $created_by User ID of creator
 * @property string $created_at
 * @property string $updated_at
 * @property string|null $deleted_at Soft delete timestamp
 *
 * @property User $creator User who created this quiz
 * @property Question[] $questions Questions in this quiz
 * @property QuizSession[] $sessions Sessions for this quiz
 */
class Quiz extends \yii\db\ActiveRecord
{
    // Status constants
    const STATUS_DRAFT = 'draft';
    const STATUS_PUBLISHED = 'published';
    const STATUS_ARCHIVED = 'archived';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'quizzes';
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
            [['title', 'duration_seconds', 'created_by'], 'required'],
            [['title'], 'string', 'max' => 200],
            [['description'], 'string'],
            [['duration_seconds'], 'integer', 'min' => 60, 'max' => 7200], // 1 min to 2 hours
            [['pass_score'], 'number', 'min' => 0, 'max' => 100],
            [['max_attempts'], 'integer', 'min' => 1, 'max' => 10],
            [['shuffle_questions', 'shuffle_options', 'show_result_immediately', 'show_correct_answers'], 'boolean'],
            [['status'], 'in', 'range' => [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED]],
            [['created_by'], 'exist', 'targetClass' => User::class, 'targetAttribute' => 'id'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'title' => 'Title',
            'description' => 'Description',
            'duration_seconds' => 'Duration (seconds)',
            'pass_score' => 'Pass Score (%)',
            'max_attempts' => 'Max Attempts',
            'shuffle_questions' => 'Shuffle Questions',
            'shuffle_options' => 'Shuffle Options',
            'show_result_immediately' => 'Show Result Immediately',
            'show_correct_answers' => 'Show Correct Answers',
            'status' => 'Status',
            'created_by' => 'Created By',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the user who created this quiz
     */
    public function getCreator(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    /**
     * Gets questions in this quiz
     */
    public function getQuestions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(Question::class, ['quiz_id' => 'id'])
            ->orderBy(['order_index' => SORT_ASC]);
    }

    /**
     * Gets sessions for this quiz
     */
    public function getSessions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(QuizSession::class, ['quiz_id' => 'id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Check if quiz can be published
     * Requires at least 1 question
     */
    public function canPublish(): bool
    {
        return $this->status === self::STATUS_DRAFT 
            && $this->getQuestions()->count() > 0;
    }

    /**
     * Publish the quiz
     */
    public function publish(): bool
    {
        if (!$this->canPublish()) {
            return false;
        }
        $this->status = self::STATUS_PUBLISHED;
        return $this->save(false);
    }

    /**
     * Archive the quiz
     */
    public function archive(): bool
    {
        $this->status = self::STATUS_ARCHIVED;
        return $this->save(false);
    }

    /**
     * Check if quiz is published
     */
    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Get total points for this quiz
     */
    public function getTotalPoints(): float
    {
        return (float) $this->getQuestions()->sum('points') ?: 0;
    }

    /**
     * Get question count
     */
    public function getQuestionCount(): int
    {
        return (int) $this->getQuestions()->count();
    }

    /**
     * Get duration in minutes (human readable)
     */
    public function getDurationMinutes(): int
    {
        return (int) ceil($this->duration_seconds / 60);
    }

    /**
     * Get active sessions count
     */
    public function getActiveSessionsCount(): int
    {
        return (int) $this->getSessions()
            ->where(['status' => [QuizSession::STATUS_WAITING, QuizSession::STATUS_ACTIVE]])
            ->count();
    }

    /**
     * Scope: Only published quizzes
     */
    public static function findPublished(): \yii\db\ActiveQuery
    {
        return static::find()
            ->where(['status' => self::STATUS_PUBLISHED])
            ->andWhere(['deleted_at' => null]);
    }

    /**
     * Scope: Only draft quizzes
     */
    public static function findDrafts(): \yii\db\ActiveQuery
    {
        return static::find()
            ->where(['status' => self::STATUS_DRAFT])
            ->andWhere(['deleted_at' => null]);
    }

    /**
     * Scope: Not deleted
     */
    public static function findActive(): \yii\db\ActiveQuery
    {
        return static::find()->where(['deleted_at' => null]);
    }

    /**
     * Soft delete: mark as deleted instead of removing from DB
     */
    public function softDelete(): bool
    {
        $this->deleted_at = date('Y-m-d H:i:s');
        return $this->save(false);
    }

    /**
     * Restore soft-deleted quiz
     */
    public function restore(): bool
    {
        $this->deleted_at = null;
        return $this->save(false);
    }

    /**
     * Check if quiz is soft-deleted
     */
    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }
}