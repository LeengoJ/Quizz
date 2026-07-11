<?php

declare(strict_types=1);

// Created: 2026-07-07
// Quiz Controller - RESTful CRUD for quiz management
// Updated: 2026-07-07 - Added structured logging

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\models\Quiz;
use app\models\Question;
use app\models\Submission;
use app\components\ApiResponse;
use app\filters\AuthFilter;
use app\controllers\Traits\LoggableControllerTrait;
use app\services\ScoringService;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;

/**
 * Quiz Controller
 * 
 * RESTful API for managing quizzes.
 * Provides full CRUD + publish/archive actions.
 * 
 * Endpoints:
 *   GET    /quizzes          - List quizzes (paginated)
 *   POST   /quizzes          - Create new quiz
 *   GET    /quizzes/{id}     - Get quiz detail with questions
 *   PUT    /quizzes/{id}     - Update quiz
 *   DELETE /quizzes/{id}     - Soft delete quiz
 *   POST   /quizzes/{id}/publish   - Publish quiz
 *   POST   /quizzes/{id}/archive   - Archive quiz
 *   POST   /quizzes/{id}/unarchive - Restore from archive
 */
class QuizController extends Controller
{
    use LoggableControllerTrait;

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'auth' => [
                'class' => AuthFilter::class,
                'except' => ['index', 'view'], // Public: list and view quizzes
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'index'     => ['GET'],
                    'create'    => ['POST'],
                    'view'      => ['GET'],
                    'update'    => ['PUT', 'PATCH'],
                    'delete'    => ['DELETE'],
                    'publish'   => ['POST'],
                    'archive'   => ['POST'],
                    'unarchive' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * List quizzes with pagination and filters
     * 
     * @return \yii\web\Response
     */
    public function actionIndex(): \yii\web\Response
    {
        $params = Yii::$app->request->get();
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($params['per-page'] ?? 20)));

        $query = Quiz::findActive();

        // Filter by status
        if (!empty($params['status']) && in_array($params['status'], [Quiz::STATUS_DRAFT, Quiz::STATUS_PUBLISHED, Quiz::STATUS_ARCHIVED])) {
            $query->andWhere(['status' => $params['status']]);
        }

        // Search by title
        if (!empty($params['search'])) {
            $query->andWhere(['like', 'title', $params['search']]);
        }

        // Filter by creator
        if (!empty($params['created_by']) && ctype_digit((string) $params['created_by'])) {
            $query->andWhere(['created_by' => (int) $params['created_by']]);
        }

        // Sorting
        $sortField = $params['sort'] ?? 'created_at';
        $allowedSorts = ['title', 'created_at', 'updated_at', 'duration_seconds'];
        if (!in_array($sortField, $allowedSorts)) {
            $sortField = 'created_at';
        }
        $sortOrder = ($params['order'] ?? 'desc') === 'asc' ? SORT_ASC : SORT_DESC;
        $query->orderBy([$sortField => $sortOrder]);

        // Pagination
        $totalCount = (int) $query->count();
        $query->offset(($page - 1) * $perPage)->limit($perPage);

        $quizzes = $query->all();

        $data = array_map(function (Quiz $quiz) {
            return $this->formatQuiz($quiz);
        }, $quizzes);

        $this->logQuiz('list', 'Quizzes listed', [
            'filters' => array_intersect_key($params, array_flip(['status', 'search', 'created_by', 'sort', 'order'])),
            'page' => $page,
            'total' => $totalCount,
        ]);

        return ApiResponse::paginated($data, $totalCount, $page, $perPage);
    }

    /**
     * Create a new quiz
     * 
     * @return \yii\web\Response
     */
    public function actionCreate(): \yii\web\Response
    {
        $userId = (int) Yii::$app->user->id;
        if (!$userId) {
            return ApiResponse::unauthorized('Authentication required to create quiz');
        }

        $body = Yii::$app->request->bodyParams;

        $quiz = new Quiz();
        $quiz->title = $body['title'] ?? '';
        $quiz->description = $body['description'] ?? null;
        $quiz->duration_seconds = (int) ($body['duration_seconds'] ?? 1800);
        $quiz->pass_score = (float) ($body['pass_score'] ?? 50.00);
        $quiz->max_attempts = (int) ($body['max_attempts'] ?? 1);
        $quiz->shuffle_questions = (int) ($body['shuffle_questions'] ?? 0);
        $quiz->shuffle_options = (int) ($body['shuffle_options'] ?? 0);
        $quiz->show_result_immediately = (int) ($body['show_result_immediately'] ?? 1);
        $quiz->show_correct_answers = (int) ($body['show_correct_answers'] ?? 0);
        $quiz->status = Quiz::STATUS_DRAFT;
        $quiz->created_by = $userId;

        if (!$quiz->validate()) {
            $this->logQuiz('create', 'Quiz validation failed', [
                'errors' => $quiz->getErrors(),
            ], 'warning');
            return ApiResponse::modelValidationError($quiz, 'Failed to create quiz');
        }

        if ($quiz->save()) {
            $this->logQuiz('create', 'Quiz created', ['quiz_id' => $quiz->id, 'title' => $quiz->title]);
            return ApiResponse::created($this->formatQuiz($quiz), 'Quiz created successfully');
        }

        $this->logQuiz('create', 'Failed to save quiz', [
            'errors' => $quiz->getErrors(),
        ], 'error');
        return ApiResponse::internalError('Failed to save quiz');
    }

    /**
     * Get quiz detail with questions
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionView(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);
        $data = $this->formatQuiz($quiz);

        // Only expose answer correctness for quiz creator (teacher/owner)
        $includeAnswers = !Yii::$app->user->isGuest 
            && (int) Yii::$app->user->id === $quiz->created_by;

        // Include questions with options
        $data['questions'] = array_map(function (Question $question) use ($includeAnswers) {
            $options = array_map(function ($option) use ($includeAnswers) {
                $item = [
                    'id' => $option->id,
                    'option_text' => $option->option_text,
                    'order_index' => (int) $option->order_index,
                ];
                if ($includeAnswers) {
                    $item['is_correct'] = (bool) $option->is_correct;
                }
                return $item;
            }, $question->options);

            return [
                'id' => $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'points' => (float) $question->points,
                'order_index' => (int) $question->order_index,
                'explanation' => $question->explanation,
                'options' => $options,
            ];
        }, $quiz->questions);

        $this->logQuiz('view', 'Quiz viewed', ['quiz_id' => $id]);
        return ApiResponse::success($data);
    }

    /**
     * Update quiz
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionUpdate(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        // Authorization: only creator can update
        if (!Yii::$app->user->isGuest && (int) Yii::$app->user->id !== $quiz->created_by) {
            $this->logQuiz('update', 'Unauthorized update attempt', ['quiz_id' => $id], 'warning');
            return ApiResponse::forbidden('You can only update your own quizzes');
        }

        // Cannot update published or archived quiz
        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            $this->logQuiz('update', 'Update rejected - not draft', ['quiz_id' => $id, 'status' => $quiz->status], 'warning');
            return ApiResponse::error('Cannot update quiz that is not in draft status', null, 400);
        }

        $body = Yii::$app->request->bodyParams;
        $changedFields = [];

        $fields = ['title', 'description', 'duration_seconds', 'pass_score', 'max_attempts',
                    'shuffle_questions', 'shuffle_options', 'show_result_immediately', 'show_correct_answers'];

        foreach ($fields as $field) {
            if (array_key_exists($field, $body)) {
                $oldValue = $quiz->$field;
                $quiz->$field = $body[$field];
                if ($oldValue !== $quiz->$field) {
                    $changedFields[$field] = ['old' => $oldValue, 'new' => $quiz->$field];
                }
            }
        }

        if (!$quiz->validate()) {
            $this->logQuiz('update', 'Validation failed on update', [
                'quiz_id' => $id,
                'errors' => $quiz->getErrors(),
            ], 'warning');
            return ApiResponse::modelValidationError($quiz, 'Failed to update quiz');
        }

        if ($quiz->save()) {
            $this->logQuiz('update', 'Quiz updated', [
                'quiz_id' => $id,
                'changed_fields' => array_keys($changedFields),
            ]);
            return ApiResponse::success($this->formatQuiz($quiz), 'Quiz updated successfully');
        }

        $this->logQuiz('update', 'Failed to save quiz update', ['quiz_id' => $id], 'error');
        return ApiResponse::internalError('Failed to save quiz');
    }

    /**
     * Soft delete quiz
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionDelete(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        if ($quiz->softDelete()) {
            $this->logQuiz('delete', 'Quiz deleted', ['quiz_id' => $id, 'title' => $quiz->title]);
            return ApiResponse::noContent();
        }

        $this->logQuiz('delete', 'Failed to delete quiz', ['quiz_id' => $id], 'error');
        return ApiResponse::internalError('Failed to delete quiz');
    }

    /**
     * Publish quiz (requires at least 1 question)
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionPublish(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        if ($quiz->status !== Quiz::STATUS_DRAFT) {
            $this->logQuiz('publish', 'Publish rejected - not draft', ['quiz_id' => $id, 'status' => $quiz->status], 'warning');
            return ApiResponse::error('Quiz is not in draft status', null, 400);
        }

        if ($quiz->getQuestionCount() === 0) {
            $this->logQuiz('publish', 'Publish rejected - no questions', ['quiz_id' => $id], 'warning');
            return ApiResponse::error('Quiz must have at least 1 question to publish', null, 400);
        }

        if ($quiz->publish()) {
            $this->logQuiz('publish', 'Quiz published', [
                'quiz_id' => $id,
                'question_count' => $quiz->getQuestionCount(),
                'total_points' => $quiz->getTotalPoints(),
            ]);
            return ApiResponse::success($this->formatQuiz($quiz), 'Quiz published successfully');
        }

        $this->logQuiz('publish', 'Failed to publish quiz', ['quiz_id' => $id], 'error');
        return ApiResponse::internalError('Failed to publish quiz');
    }

    /**
     * Archive quiz
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionArchive(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        if ($quiz->status === Quiz::STATUS_ARCHIVED) {
            return ApiResponse::error('Quiz is already archived', null, 400);
        }

        if ($quiz->archive()) {
            $this->logQuiz('archive', 'Quiz archived', ['quiz_id' => $id]);
            return ApiResponse::success($this->formatQuiz($quiz), 'Quiz archived successfully');
        }

        return ApiResponse::internalError('Failed to archive quiz');
    }

    /**
     * Get quiz results (teacher only)
     * GET /quizzes/{id}/results
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionResults(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        // Authorization: only creator can view all results
        if (!Yii::$app->user->isGuest && (int) Yii::$app->user->id !== $quiz->created_by) {
            return ApiResponse::forbidden('Only quiz creator can view all results');
        }

        $page = max(1, (int) (Yii::$app->request->get('page', 1)));
        $perPage = min(100, max(1, (int) (Yii::$app->request->get('per-page', 20))));

        $query = Submission::find()
            ->joinWith('session')
            ->where(['quiz_sessions.quiz_id' => $id, 'submissions.status' => Submission::STATUS_GRADED])
            ->orderBy(['submissions.graded_at' => SORT_DESC]);

        $totalCount = (int) $query->count();
        $query->offset(($page - 1) * $perPage)->limit($perPage);

        $submissions = $query->all();

        $scoring = new ScoringService();
        $data = [];
        foreach ($submissions as $sub) {
            $data[] = [
                'submission_id' => (int) $sub->id,
                'user_id' => (int) $sub->user_id,
                'session_id' => (int) $sub->session_id,
                'score' => (float) $sub->score,
                'total_points' => (float) $sub->total_points,
                'max_points' => (float) $sub->max_points,
                'correct_count' => (int) $sub->correct_count,
                'total_questions' => (int) $sub->total_questions,
                'passed' => $sub->isPassed(),
                'time_taken' => $sub->getTimeTakenFormatted(),
                'submitted_at' => $sub->submitted_at,
                'graded_at' => $sub->graded_at,
            ];
        }

        $this->logQuiz('results', 'Quiz results viewed', ['quiz_id' => $id, 'total' => $totalCount]);
        return ApiResponse::paginated($data, $totalCount, $page, $perPage);
    }

    /**
     * Get quiz statistics
     * GET /quizzes/{id}/statistics
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionStatistics(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        // Authorization: only creator can view statistics
        if (!Yii::$app->user->isGuest && (int) Yii::$app->user->id !== $quiz->created_by) {
            return ApiResponse::forbidden('Only quiz creator can view statistics');
        }

        $scoring = new ScoringService();
        $stats = $scoring->calculateStatistics($id);

        if (empty($stats)) {
            return ApiResponse::notFound('No statistics available for this quiz');
        }

        $this->logQuiz('statistics', 'Quiz statistics viewed', ['quiz_id' => $id]);
        return ApiResponse::success($stats);
    }

    /**
     * Restore archived quiz to draft status
     * 
     * @param int $id Quiz ID
     * @return \yii\web\Response
     */
    public function actionUnarchive(int $id): \yii\web\Response
    {
        $quiz = $this->findQuiz($id);

        if ($quiz->status !== Quiz::STATUS_ARCHIVED) {
            return ApiResponse::error('Quiz is not archived', null, 400);
        }

        $quiz->status = Quiz::STATUS_DRAFT;
        if ($quiz->save(false)) {
            $this->logQuiz('unarchive', 'Quiz restored to draft', ['quiz_id' => $id]);
            return ApiResponse::success($this->formatQuiz($quiz), 'Quiz restored to draft');
        }

        return ApiResponse::internalError('Failed to restore quiz');
    }

    // ==========================================
    // Private Helpers
    // ==========================================

    /**
     * Find quiz by ID, throws 404 if not found
     */
    private function findQuiz(int $id): Quiz
    {
        $quiz = Quiz::findActive()->andWhere(['id' => $id])->one();

        if ($quiz === null) {
            $this->logQuiz('find', 'Quiz not found', ['quiz_id' => $id], 'warning');
            throw new NotFoundHttpException('Quiz not found');
        }

        return $quiz;
    }

    /**
     * Format quiz for API response
     */
    private function formatQuiz(Quiz $quiz): array
    {
        return [
            'id' => (int) $quiz->id,
            'title' => $quiz->title,
            'description' => $quiz->description,
            'duration_seconds' => (int) $quiz->duration_seconds,
            'duration_minutes' => $quiz->getDurationMinutes(),
            'pass_score' => (float) $quiz->pass_score,
            'max_attempts' => (int) $quiz->max_attempts,
            'shuffle_questions' => (bool) $quiz->shuffle_questions,
            'shuffle_options' => (bool) $quiz->shuffle_options,
            'show_result_immediately' => (bool) $quiz->show_result_immediately,
            'show_correct_answers' => (bool) $quiz->show_correct_answers,
            'status' => $quiz->status,
            'question_count' => $quiz->getQuestionCount(),
            'total_points' => $quiz->getTotalPoints(),
            'active_sessions' => $quiz->getActiveSessionsCount(),
            'created_by' => (int) $quiz->created_by,
            'created_at' => $quiz->created_at,
            'updated_at' => $quiz->updated_at,
        ];
    }
}