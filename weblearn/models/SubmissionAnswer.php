<?php

declare(strict_types=1);

// Created: 2026-07-07
// SubmissionAnswer model for Quiz Platform

namespace app\models;

/**
 * SubmissionAnswer model - Active Record for `submission_answers` table
 *
 * @property int $id
 * @property int $submission_id
 * @property int $question_id
 * @property string|null $selected_options Array of selected option IDs (JSON)
 * @property int|null $is_correct Whether answer is correct
 * @property float|null $points_earned Points earned for this answer
 * @property string|null $answered_at When answer was saved
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Submission $submission Submission this answer belongs to
 * @property Question $question Question this answer is for
 */
class SubmissionAnswer extends \yii\db\ActiveRecord
{
    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'submission_answers';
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
            [['submission_id', 'question_id'], 'required'],
            [['submission_id'], 'exist', 'targetClass' => Submission::class, 'targetAttribute' => 'id'],
            [['question_id'], 'exist', 'targetClass' => Question::class, 'targetAttribute' => 'id'],
            [['selected_options'], 'string'],
            [['selected_options'], 'validateSelectedOptions'],
            [['is_correct'], 'boolean'],
            [['points_earned'], 'number', 'min' => 0],
            [['answered_at'], 'datetime', 'format' => 'php:Y-m-d H:i:s'],
        ];
    }
    /**
     * Custom validator for selected_options JSON
     * Ensures the value is either null or a valid JSON array of integers.
     */
    public function validateSelectedOptions($attribute, $params): void
    {
        $value = $this->$attribute;
        if ($value === null || $value === 'null') {
            return;
        }
        $decoded = json_decode($value, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            $this->addError($attribute, 'Selected options must be a valid JSON array');
            return;
        }
        if (!is_array($decoded)) {
            $this->addError($attribute, 'Selected options must be an array');
            return;
        }
        foreach ($decoded as $item) {
            if (!is_int($item)) {
                $this->addError($attribute, 'All selected option IDs must be integers');
                return;
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'submission_id' => 'Submission ID',
            'question_id' => 'Question ID',
            'selected_options' => 'Selected Options',
            'is_correct' => 'Is Correct',
            'points_earned' => 'Points Earned',
            'answered_at' => 'Answered At',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the submission this answer belongs to
     */
    public function getSubmission(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Submission::class, ['id' => 'submission_id']);
    }

    /**
     * Gets the question this answer is for
     */
    public function getQuestion(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Question::class, ['id' => 'question_id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Get selected option IDs as array
     */
    public function getSelectedOptionIds(): array
    {
        if ($this->selected_options === null) {
            return [];
        }
        
        return json_decode($this->selected_options, true) ?? [];
    }

    /**
     * Set selected options from array
     */
    public function setSelectedOptionIds(array $optionIds): void
    {
        $this->selected_options = json_encode($optionIds);
    }

    /**
     * Check if answer is correct
     */
    public function isCorrect(): bool
    {
        return (bool) $this->is_correct;
    }

    /**
     * Grade this answer
     * @return float Points earned
     */
    public function grade(): float
    {
        $question = $this->question;
        $selectedIds = $this->getSelectedOptionIds();
        
        // Check if answer is correct
        $isCorrect = $question->checkAnswer($selectedIds);
        
        $this->is_correct = $isCorrect ? 1 : 0;
        $this->points_earned = $isCorrect ? $question->points : 0.0;
        
        return $this->points_earned;
    }

    /**
     * Save answer with grading
     */
    public function saveWithGrading(): bool
    {
        $this->grade();
        $this->answered_at = date('Y-m-d H:i:s');
        
        return $this->save(false);
    }

    /**
     * Scope: Correct answers
     */
    public static function findCorrect(): \yii\db\ActiveQuery
    {
        return static::find()->where(['is_correct' => 1]);
    }

    /**
     * Scope: Incorrect answers
     */
    public static function findIncorrect(): \yii\db\ActiveQuery
    {
        return static::find()->where(['is_correct' => 0]);
    }

    /**
     * Scope: Answers for submission
     */
    public static function findBySubmission(int $submissionId): \yii\db\ActiveQuery
    {
        return static::find()->where(['submission_id' => $submissionId]);
    }

    /**
     * Scope: Answers for question
     */
    public static function findByQuestion(int $questionId): \yii\db\ActiveQuery
    {
        return static::find()->where(['question_id' => $questionId]);
    }
}