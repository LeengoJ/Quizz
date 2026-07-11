<?php

declare(strict_types=1);

// Created: 2026-07-07
// QuestionOption model for Quiz Platform

namespace app\models;

/**
 * QuestionOption model - Active Record for `question_options` table
 *
 * @property int $id
 * @property int $question_id
 * @property string $option_text
 * @property int $is_correct Whether this option is correct
 * @property int $order_index Order position
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Question $question Question this option belongs to
 */
class QuestionOption extends \yii\db\ActiveRecord
{
    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'question_options';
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
            [['question_id', 'option_text'], 'required'],
            [['question_id'], 'exist', 'targetClass' => Question::class, 'targetAttribute' => 'id'],
            [['option_text'], 'string'],
            [['is_correct'], 'boolean'],
            [['order_index'], 'integer', 'min' => 0],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'question_id' => 'Question ID',
            'option_text' => 'Option Text',
            'is_correct' => 'Is Correct',
            'order_index' => 'Order',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets the question this option belongs to
     */
    public function getQuestion(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Question::class, ['id' => 'question_id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Check if option is correct
     */
    public function isCorrect(): bool
    {
        return (bool) $this->is_correct;
    }

    /**
     * Mark as correct
     */
    public function markCorrect(): bool
    {
        $this->is_correct = 1;
        return $this->save(false);
    }

    /**
     * Mark as incorrect
     */
    public function markIncorrect(): bool
    {
        $this->is_correct = 0;
        return $this->save(false);
    }

    /**
     * Scope: Correct options only
     */
    public static function findCorrect(): \yii\db\ActiveQuery
    {
        return static::find()->where(['is_correct' => 1]);
    }

    /**
     * Scope: Incorrect options only
     */
    public static function findIncorrect(): \yii\db\ActiveQuery
    {
        return static::find()->where(['is_correct' => 0]);
    }

    /**
     * Scope: Ordered by position
     */
    public static function findOrdered(int $questionId): \yii\db\ActiveQuery
    {
        return static::find()
            ->where(['question_id' => $questionId])
            ->orderBy(['order_index' => SORT_ASC]);
    }
}