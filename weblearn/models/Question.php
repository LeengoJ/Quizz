<?php

declare(strict_types=1);

// Created: 2026-07-07
// Question model for Quiz Platform

namespace app\models;

/**
 * Question model - Active Record for `questions` table
 *
 * @property int $id
 * @property int $quiz_id
 * @property string $question_text
 * @property string $question_type (single_choice, multiple_choice, true_false)
 * @property float $points Points for this question
 * @property int $order_index Order position in quiz
 * @property string|null $explanation Explanation shown after quiz ends
 * @property string|null $image_url Optional image for question
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Quiz $quiz Quiz this question belongs to
 * @property QuestionOption[] $options Answer options for this question
 * @property SubmissionAnswer[] $submissionAnswers Answers in submissions
 */
class Question extends \yii\db\ActiveRecord
{
    // Question type constants
    const TYPE_SINGLE_CHOICE = 'single_choice';
    const TYPE_MULTIPLE_CHOICE = 'multiple_choice';
    const TYPE_TRUE_FALSE = 'true_false';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'questions';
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
            [['quiz_id', 'question_text', 'question_type'], 'required'],
            [['quiz_id'], 'exist', 'targetClass' => Quiz::class, 'targetAttribute' => 'id'],
            [['question_text'], 'string'],
            [['question_type'], 'in', 'range' => [self::TYPE_SINGLE_CHOICE, self::TYPE_MULTIPLE_CHOICE, self::TYPE_TRUE_FALSE]],
            [['points'], 'number', 'min' => 0.1, 'max' => 100],
            [['order_index'], 'integer', 'min' => 0],
            [['explanation'], 'string'],
            [['image_url'], 'string', 'max' => 255],
            [['image_url'], 'url', 'defaultScheme' => 'https'],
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
            'question_text' => 'Question Text',
            'question_type' => 'Question Type',
            'points' => 'Points',
            'order_index' => 'Order',
            'explanation' => 'Explanation',
            'image_url' => 'Image URL',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the quiz this question belongs to
     */
    public function getQuiz(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Quiz::class, ['id' => 'quiz_id']);
    }

    /**
     * Gets answer options for this question
     */
    public function getOptions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(QuestionOption::class, ['question_id' => 'id'])
            ->orderBy(['order_index' => SORT_ASC]);
    }

    /**
     * Gets submission answers for this question
     */
    public function getSubmissionAnswers(): \yii\db\ActiveQuery
    {
        return $this->hasMany(SubmissionAnswer::class, ['question_id' => 'id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Check if question is single choice
     */
    public function isSingleChoice(): bool
    {
        return $this->question_type === self::TYPE_SINGLE_CHOICE;
    }

    /**
     * Check if question is multiple choice
     */
    public function isMultipleChoice(): bool
    {
        return $this->question_type === self::TYPE_MULTIPLE_CHOICE;
    }

    /**
     * Check if question is true/false
     */
    public function isTrueFalse(): bool
    {
        return $this->question_type === self::TYPE_TRUE_FALSE;
    }

    /**
     * Get correct options for this question
     */
    public function getCorrectOptions(): array
    {
        return $this->getOptions()
            ->where(['is_correct' => 1])
            ->all();
    }

    /**
     * Get correct option IDs
     */
    public function getCorrectOptionIds(): array
    {
        return $this->getOptions()
            ->where(['is_correct' => 1])
            ->select('id')
            ->column();
    }

    /**
     * Check if question has at least one correct option
     */
    public function hasCorrectOption(): bool
    {
        return $this->getOptions()->where(['is_correct' => 1])->exists();
    }

    /**
     * Get option count
     */
    public function getOptionCount(): int
    {
        return (int) $this->getOptions()->count();
    }

    /**
     * Validate options for this question type
     * - Single choice: Only 1 correct option
     * - Multiple choice: At least 1 correct option
     * - True/False: Exactly 1 correct option (True)
     */
    public function validateOptions(): bool
    {
        $correctCount = $this->getOptions()->where(['is_correct' => 1])->count();
        
        if ($this->isSingleChoice() || $this->isTrueFalse()) {
            return $correctCount === 1;
        }
        
        if ($this->isMultipleChoice()) {
            return $correctCount >= 1;
        }
        
        return false;
    }

    /**
     * Check if selected options are correct
     * @param array $selectedOptionIds
     * @return bool
     */
    public function checkAnswer(array $selectedOptionIds): bool
    {
        $correctOptionIds = $this->getCorrectOptionIds();
        
        if ($this->isSingleChoice() || $this->isTrueFalse()) {
            // For single choice: exact match with single correct option
            return count($selectedOptionIds) === 1 
                && in_array($selectedOptionIds[0], $correctOptionIds);
        }
        
        if ($this->isMultipleChoice()) {
            // For multiple choice: all correct must be selected, no incorrect
            sort($selectedOptionIds);
            sort($correctOptionIds);
            return $selectedOptionIds === $correctOptionIds;
        }
        
        return false;
    }

    /**
     * Calculate points for answer
     * @param array $selectedOptionIds
     * @return float
     */
    public function calculatePoints(array $selectedOptionIds): float
    {
        if ($this->checkAnswer($selectedOptionIds)) {
            return $this->points;
        }
        
        // For multiple choice: partial points possible (optional)
        // Currently: all or nothing
        return 0.0;
    }

    /**
     * Reorder question position
     */
    public function reorder(int $newPosition): bool
    {
        $this->order_index = $newPosition;
        return $this->save(false);
    }

    /**
     * Delete question and its options
     */
    public function deleteWithOptions(): bool
    {
        // Options will be deleted automatically due to CASCADE in DB
        return $this->delete() !== false;
    }

    /**
     * Scope: Ordered by position
     */
    public static function findOrdered(int $quizId): \yii\db\ActiveQuery
    {
        return static::find()
            ->where(['quiz_id' => $quizId])
            ->orderBy(['order_index' => SORT_ASC]);
    }
}