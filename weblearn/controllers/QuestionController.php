<?php

declare(strict_types=1);

// Created: 2026-07-07
// Question Controller - CRUD for quiz questions and options

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\models\Quiz;
use app\models\Question;
use app\models\QuestionOption;
use app\components\ApiResponse;
use app\filters\AuthFilter;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;

/**
 * Question Controller
 * 
 * RESTful API for managing questions and their options within a quiz.
 * 
 * Endpoints:
 *   POST   /quizzes/{quizId}/questions         - Create question with options
 *   PUT    /questions/{id}                      - Update question
 *   DELETE /questions/{id}                      - Delete question (cascade options)
 *   POST   /quizzes/{quizId}/questions/reorder  - Reorder questions
 */
class QuestionController extends Controller
{
    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'auth' => [
                'class' => AuthFilter::class,
                'roles' => ['admin', 'teacher'], // Only admin/teacher can manage questions
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'create'  => ['POST'],
                    'update'  => ['PUT', 'PATCH'],
                    'delete'  => ['DELETE'],
                    'reorder' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Create a new question with options in a quiz
     * 
     * POST body:
     *   question_text  - Required. The question content
     *   question_type  - Required. single_choice, multiple_choice, or true_false
     *   points         - Optional. Points for this question (default: 1)
     *   order_index    - Optional. Position (default: last)
     *   explanation    - Optional. Explanation shown after quiz ends
     *   options        - Required. Array of options, each with:
     *       option_text - Required. Option content
     *       is_correct  - Required. 1 or 0
     * 
     * @param int $quizId Quiz ID
     * @return \yii\web\Response
     */
    public function actionCreate(int $quizId): \yii\web\Response
    {
        $quiz = $this->findQuiz($quizId);

        // Only draft quizzes can be edited
        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            return ApiResponse::error('Cannot add questions to a quiz that is not in draft status', null, 400);
        }

        $body = Yii::$app->request->bodyParams;

        // Validate options array structure BEFORE any DB operations
        $optionsData = $body['options'] ?? [];
        if (empty($optionsData) || !is_array($optionsData)) {
            return ApiResponse::validationError(['options' => ['At least 1 option is required']]);
        }
        foreach ($optionsData as $i => $opt) {
            if (empty($opt['option_text'])) {
                return ApiResponse::validationError(['options' => ["Option $i: option_text is required"]]);
            }
        }

        // Validate correct count BEFORE transaction (early exit without DB operations)
        $error = $this->validateCorrectCount($body['question_type'] ?? '', $optionsData);
        if ($error !== null) {
            return ApiResponse::validationError(['options' => [$error]]);
        }

        // Auto-set order_index to last position
        $orderIndex = isset($body['order_index']) ? (int) $body['order_index'] : $quiz->getQuestionCount();

        // Create question (let model rules handle validation)
        $question = new Question();
        $question->quiz_id = $quizId;
        $question->question_text = $body['question_text'] ?? '';
        $question->question_type = $body['question_type'] ?? '';
        $question->points = (float) ($body['points'] ?? 1.00);
        $question->order_index = $orderIndex;
        $question->explanation = $body['explanation'] ?? null;
        $question->image_url = $body['image_url'] ?? null;

        if (!$question->validate()) {
            return ApiResponse::modelValidationError($question, 'Failed to create question');
        }

        // Transaction: create question + options atomically
        $transaction = Yii::$app->db->beginTransaction();
        try {
            if (!$question->save(false)) {
                $transaction->rollBack();
                return ApiResponse::internalError('Failed to save question');
            }

            // Create options
            $createdOptions = [];
            foreach ($optionsData as $index => $optData) {
                $option = new QuestionOption();
                $option->question_id = $question->id;
                $option->option_text = $optData['option_text'];
                $option->is_correct = (int) ($optData['is_correct'] ?? 0);
                $option->order_index = (int) ($optData['order_index'] ?? $index);

                if (!$option->save()) {
                    $transaction->rollBack();
                    return ApiResponse::modelValidationError($option, 'Failed to save option');
                }

                $createdOptions[] = [
                    'id' => $option->id,
                    'option_text' => $option->option_text,
                    'is_correct' => (bool) $option->is_correct,
                    'order_index' => (int) $option->order_index,
                ];
            }

            $transaction->commit();

            return ApiResponse::created([
                'id' => $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'points' => (float) $question->points,
                'order_index' => (int) $question->order_index,
                'explanation' => $question->explanation,
                'image_url' => $question->image_url,
                'options' => $createdOptions,
            ], 'Question created successfully');

        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('Failed to create question: ' . $e->getMessage(), __METHOD__);
            return ApiResponse::internalError('Failed to create question');
        }
    }

    /**
     * Update question (and optionally its options)
     * 
     * PUT body can include:
     *   question_text  - Updated question text
     *   question_type  - Updated type
     *   points         - Updated points
     *   order_index    - Updated position
     *   explanation    - Updated explanation
     *   options        - Full replacement of options (delete old, insert new)
     * 
     * @param int $id Question ID
     * @return \yii\web\Response
     */
    public function actionUpdate(int $id): \yii\web\Response
    {
        $question = $this->findQuestion($id);
        $quiz = $question->quiz;

        // Only draft quizzes can be edited
        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            return ApiResponse::error('Cannot update question in a quiz that is not in draft status', null, 400);
        }

        $body = Yii::$app->request->bodyParams;

        // Update question fields if provided
        $fields = ['question_text', 'question_type', 'points', 'order_index', 'explanation', 'image_url'];
        foreach ($fields as $field) {
            if (array_key_exists($field, $body)) {
                $question->$field = $body[$field];
            }
        }

        if (!$question->validate()) {
            return ApiResponse::modelValidationError($question, 'Failed to update question');
        }

        // If options are provided, validate them BEFORE transaction
        $optionsData = $body['options'] ?? null;
        if ($optionsData !== null) {
            if (!is_array($optionsData) || empty($optionsData)) {
                return ApiResponse::validationError(['options' => ['At least 1 option is required']]);
            }
            foreach ($optionsData as $i => $opt) {
                if (empty($opt['option_text'])) {
                    return ApiResponse::validationError(['options' => ["Option $i: option_text is required"]]);
                }
            }

            // Validate correct count using the new type (if changed) or existing type
            $questionType = $body['question_type'] ?? $question->question_type;
            $error = $this->validateCorrectCount($questionType, $optionsData);
            if ($error !== null) {
                return ApiResponse::validationError(['options' => [$error]]);
            }
        }

        // Transaction
        $transaction = Yii::$app->db->beginTransaction();
        try {
            if (!$question->save(false)) {
                $transaction->rollBack();
                return ApiResponse::internalError('Failed to update question');
            }

            // If options are provided, replace all existing options
            if ($optionsData !== null) {
                QuestionOption::deleteAll(['question_id' => $question->id]);

                foreach ($optionsData as $index => $optData) {
                    $option = new QuestionOption();
                    $option->question_id = $question->id;
                    $option->option_text = $optData['option_text'];
                    $option->is_correct = (int) ($optData['is_correct'] ?? 0);
                    $option->order_index = (int) ($optData['order_index'] ?? $index);

                    if (!$option->save()) {
                        $transaction->rollBack();
                        return ApiResponse::modelValidationError($option, 'Failed to save option');
                    }
                }

                // Refresh question relation to avoid stale data
                $question->refresh();
            }

            $transaction->commit();

            return ApiResponse::success($this->formatQuestion($question), 'Question updated successfully');

        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('Failed to update question: ' . $e->getMessage(), __METHOD__);
            return ApiResponse::internalError('Failed to update question');
        }
    }

    /**
     * Delete a question (options will cascade delete)
     * 
     * @param int $id Question ID
     * @return \yii\web\Response
     */
    public function actionDelete(int $id): \yii\web\Response
    {
        $question = $this->findQuestion($id);
        $quiz = $question->quiz;

        // Only draft quizzes can be edited
        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            return ApiResponse::error('Cannot delete question from a quiz that is not in draft status', null, 400);
        }

        if ($question->delete() !== false) {
            return ApiResponse::noContent();
        }

        return ApiResponse::internalError('Failed to delete question');
    }

    /**
     * Reorder questions within a quiz
     * 
     * POST body:
     *   order - Required. Array of question IDs in new order
     * 
     * Example:
     *   POST /quizzes/5/questions/reorder
     *   { "order": [3, 1, 2] }
     * 
     * @param int $quizId Quiz ID
     * @return \yii\web\Response
     */
    public function actionReorder(int $quizId): \yii\web\Response
    {
        $quiz = $this->findQuiz($quizId);

        // Only draft quizzes can be reordered
        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            return ApiResponse::error('Cannot reorder questions in a quiz that is not in draft status', null, 400);
        }

        $body = Yii::$app->request->bodyParams;
        $order = $body['order'] ?? [];

        if (empty($order) || !is_array($order)) {
            return ApiResponse::validationError(['order' => ['Order array is required']]);
        }

        // Get existing question IDs for this quiz
        $existingIds = Question::find()
            ->select('id')
            ->where(['quiz_id' => $quizId])
            ->column();

        // Validate all IDs belong to this quiz
        foreach ($order as $qId) {
            if (!in_array((int) $qId, $existingIds)) {
                return ApiResponse::validationError(
                    ['order' => ["Question ID $qId does not belong to this quiz"]]
                );
            }
        }

        // Validate count matches: all questions must be included
        if (count($order) !== count($existingIds)) {
            return ApiResponse::validationError([
                'order' => ['All questions must be included. Expected ' . count($existingIds) . ' IDs, got ' . count($order)]
            ]);
        }

        // Update order_index for each question
        $transaction = Yii::$app->db->beginTransaction();
        try {
            foreach ($order as $index => $qId) {
                Question::updateAll(
                    ['order_index' => $index],
                    ['id' => (int) $qId]
                );
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('Failed to reorder questions: ' . $e->getMessage(), __METHOD__);
            return ApiResponse::internalError('Failed to reorder questions');
        }

        // Return updated question list with eager-loaded options to avoid N+1
        $questions = Question::find()
            ->with('options')
            ->where(['quiz_id' => $quizId])
            ->orderBy(['order_index' => SORT_ASC])
            ->all();

        $data = array_map(function (Question $q) {
            return $this->formatQuestion($q);
        }, $questions);

        return ApiResponse::success($data, 'Questions reordered successfully');
    }

    // ==========================================
    // Private Helpers
    // ==========================================

    /**
     * Validate correct option count based on question type
     * 
     * @param string $questionType
     * @param array $optionsData Array of option data (must have 'is_correct' key)
     * @return string|null Error message, or null if valid
     */
    private function validateCorrectCount(string $questionType, array $optionsData): ?string
    {
        $correctCount = count(array_filter($optionsData, fn($o) => !empty($o['is_correct'])));

        if (in_array($questionType, [Question::TYPE_SINGLE_CHOICE, Question::TYPE_TRUE_FALSE])) {
            if ($correctCount !== 1) {
                $label = $questionType === Question::TYPE_TRUE_FALSE ? 'True/False' : 'Single choice';
                return "$label questions must have exactly 1 correct option (found $correctCount)";
            }
        }

        if ($questionType === Question::TYPE_MULTIPLE_CHOICE && $correctCount < 1) {
            return 'Multiple choice questions must have at least 1 correct option';
        }

        return null;
    }

    /**
     * Find quiz by ID, throws 404 if not found
     */
    private function findQuiz(int $id): Quiz
    {
        $quiz = Quiz::findActive()->andWhere(['id' => $id])->one();

        if ($quiz === null) {
            throw new NotFoundHttpException('Quiz not found');
        }

        return $quiz;
    }

    /**
     * Find question by ID, throws 404 if not found
     */
    private function findQuestion(int $id): Question
    {
        $question = Question::find()->with('quiz')->where(['id' => $id])->one();

        if ($question === null) {
            throw new NotFoundHttpException('Question not found');
        }

        return $question;
    }

    /**
     * Format question for API response
     */
    private function formatQuestion(Question $question): array
    {
        $options = array_map(function ($option) {
            return [
                'id' => $option->id,
                'option_text' => $option->option_text,
                'is_correct' => (bool) $option->is_correct,
                'order_index' => (int) $option->order_index,
            ];
        }, $question->options);

        return [
            'id' => $question->id,
            'quiz_id' => $question->quiz_id,
            'question_text' => $question->question_text,
            'question_type' => $question->question_type,
            'points' => (float) $question->points,
            'order_index' => (int) $question->order_index,
            'explanation' => $question->explanation,
            'image_url' => $question->image_url,
            'options' => $options,
        ];
    }
}