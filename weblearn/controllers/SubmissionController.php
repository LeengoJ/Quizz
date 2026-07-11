<?php

declare(strict_types=1);

// Created: 2026-07-07
// Submission Controller - Basic quiz taking flow
// Updated: 2026-07-07 - Added structured logging via LoggableControllerTrait
// Handles start quiz, save answers, submit, and view results

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\models\QuizSession;
use app\models\Submission;
use app\models\SubmissionAnswer;
use app\models\Question;
use app\models\ErrorLog;
use app\components\ApiResponse;
use app\filters\AuthFilter;
use app\controllers\Traits\LoggableControllerTrait;
use app\services\ScoringService;
use app\services\ConcurrencyService;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;

/**
 * Submission Controller
 * 
 * Manages the student's quiz-taking flow:
 *   1. Start quiz (create submission)
 *   2. Save answers one by one
 *   3. Submit all answers
 *   4. View results
 * 
 * Endpoints:
 *   POST  /sessions/{sessionId}/start-quiz   - Start taking the quiz
 *   POST  /submissions/{id}/save-answer       - Save answer for one question
 *   POST  /submissions/{id}/submit            - Submit all answers
 *   GET   /submissions/{id}/result            - View graded result
 */
class SubmissionController extends Controller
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
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'start-quiz'  => ['POST'],
                    'save-answer' => ['POST'],
                    'submit'      => ['POST'],
                    'result'      => ['GET'],
                ],
            ],
        ];
    }

    /**
     * Start taking a quiz
     * 
     * POST /sessions/{sessionId}/start-quiz
     * 
     * @param int $sessionId Session ID
     * @return \yii\web\Response
     */
    public function actionStartQuiz(int $sessionId): \yii\web\Response
    {
        $userId = (int) Yii::$app->user->id;
        if (!$userId) {
            return ApiResponse::unauthorized('Authentication required to start quiz');
        }

        $session = $this->findSession($sessionId);

        if ($session->isEnded() || $session->isCancelled()) {
            $this->logSubmission('start', 'Start rejected - session ended', [
                'session_id' => $sessionId,
            ], 'warning');
            return ApiResponse::error('Session has ended or was cancelled', null, 400);
        }

        $existing = $session->getUserSubmission($userId);
        if ($existing !== null) {
            $this->logSubmission('start', 'User already started quiz', [
                'session_id' => $sessionId,
                'submission_id' => $existing->id,
            ]);
            return ApiResponse::success($this->formatSubmissionBrief($existing), 'Already in progress');
        }

        // Check max attempts
        $quiz = $session->quiz;
        $previousAttempts = Submission::find()
            ->where(['user_id' => $userId, 'session_id' => $sessionId])
            ->count();
        if ($previousAttempts >= $quiz->max_attempts) {
            $this->logSubmission('start', 'Start rejected - max attempts', [
                'session_id' => $sessionId,
                'attempts' => $previousAttempts,
            ], 'warning');
            return ApiResponse::error('Maximum attempts reached for this quiz', null, 400);
        }

        // Create submission record
        $submission = Submission::start($sessionId, $userId);
        if ($submission === null) {
            $existing = $session->getUserSubmission($userId);
            if ($existing !== null) {
                $this->logSubmission('start', 'Race condition - already started', [
                    'session_id' => $sessionId,
                ], 'debug');
                return ApiResponse::success($this->formatSubmissionBrief($existing), 'Already in progress');
            }
            $this->logSubmission('start', 'Failed to start quiz', [
                'session_id' => $sessionId,
            ], 'error');
            return ApiResponse::internalError('Failed to start quiz');
        }

        $this->logSubmission('start', 'Quiz started', [
            'session_id' => $sessionId,
            'submission_id' => $submission->id,
        ]);

        return ApiResponse::created($this->formatSubmissionBrief($submission), 'Quiz started');
    }

    /**
     * Save answer for a single question
     * 
     * POST /submissions/{id}/save-answer
     * 
     * @param int $id Submission ID
     * @return \yii\web\Response
     */
    public function actionSaveAnswer(int $id): \yii\web\Response
    {
        $submission = $this->findMySubmission($id);

        if (!$submission->isInProgress()) {
            $this->logSubmission('save_answer', 'Save rejected - not in progress', [
                'submission_id' => $id,
                'status' => $submission->status,
            ], 'warning');
            return ApiResponse::error('Cannot save answer: submission is already ' . $submission->status, null, 400);
        }

        if ($submission->session->isEnded()) {
            return ApiResponse::error('Session has ended, cannot save answers', null, 400);
        }
        if ($submission->session->isCancelled()) {
            return ApiResponse::error('Session was cancelled', null, 400);
        }

        $body = Yii::$app->request->bodyParams;
        $questionId = (int) ($body['question_id'] ?? 0);
        $selectedOptionIds = $body['selected_option_ids'] ?? [];

        if ($questionId <= 0) {
            return ApiResponse::validationError(['question_id' => ['Invalid question ID']]);
        }

        if (!is_array($selectedOptionIds) || empty($selectedOptionIds)) {
            return ApiResponse::validationError(['selected_option_ids' => ['At least one option must be selected']]);
        }

        foreach ($selectedOptionIds as $optId) {
            if (!is_int($optId) && !ctype_digit((string) $optId)) {
                return ApiResponse::validationError(['selected_option_ids' => ['All option IDs must be integers']]);
            }
        }

        $selectedOptionIds = array_map('intval', (array) $selectedOptionIds);

        $question = Question::find()->where(['id' => $questionId])->one();
        if ($question === null) {
            return ApiResponse::validationError(['question_id' => ['Question not found']]);
        }

        $quizId = $submission->session->quiz_id;
        if ($question->quiz_id !== $quizId) {
            return ApiResponse::validationError(['question_id' => ['Question does not belong to this quiz']]);
        }

        $validOptionIds = $question->getOptions()->select('id')->column();
        foreach ($selectedOptionIds as $optId) {
            if (!in_array($optId, $validOptionIds)) {
                return ApiResponse::validationError([
                    'selected_option_ids' => ["Option ID $optId is not valid for this question"]
                ]);
            }
        }

        if ($question->isSingleChoice() && count($selectedOptionIds) !== 1) {
            return ApiResponse::validationError([
                'selected_option_ids' => ['Single choice questions require exactly 1 option']
            ]);
        }
        if ($question->isTrueFalse() && count($selectedOptionIds) !== 1) {
            return ApiResponse::validationError([
                'selected_option_ids' => ['True/false questions require exactly 1 option']
            ]);
        }

        if ($submission->saveAnswer($questionId, $selectedOptionIds)) {
            $this->logSubmission('save_answer', 'Answer saved', [
                'submission_id' => $id,
                'question_id' => $questionId,
            ], 'debug');
            return ApiResponse::success([
                'question_id' => $questionId,
                'submission_id' => (int) $submission->id,
                'saved_at' => date('Y-m-d H:i:s'),
            ], 'Answer saved');
        }

        $this->logSubmission('save_answer', 'Failed to save answer', [
            'submission_id' => $id,
            'question_id' => $questionId,
        ], 'error');
        return ApiResponse::internalError('Failed to save answer');
    }

    /**
     * Submit all answers and trigger grading
     * 
     * POST /submissions/{id}/submit
     * 
     * @param int $id Submission ID
     * @return \yii\web\Response
     */
    public function actionSubmit(int $id): \yii\web\Response
    {
        $submission = $this->findMySubmission($id);

        if (!$submission->isInProgress()) {
            $this->logSubmission('submit', 'Submit rejected - not in progress', [
                'submission_id' => $id,
                'status' => $submission->status,
            ], 'warning');
            return ApiResponse::error('Cannot submit: submission is already ' . $submission->status, null, 400);
        }

        $sessionId = (int) $submission->session_id;
        $userId = (int) $submission->user_id;

        // Try Redis-based atomic submission first (prevents double-submit)
        $useRedis = Yii::$app->has('redis');
        if ($useRedis) {
            try {
                $concurrency = new ConcurrencyService();
                $lockResult = $concurrency->submitQuiz($sessionId, $userId, $id);

                if ($lockResult['status'] === 'already_submitted') {
                    $this->logSubmission('submit', 'Double submit prevented via Redis', [
                        'submission_id' => $id,
                    ], 'warning');
                    return ApiResponse::error('You have already submitted this quiz', null, 409);
                }

                if ($lockResult['status'] === 'session_ended') {
                    $this->logSubmission('submit', 'Submit rejected - session ended (Redis)', [
                        'submission_id' => $id,
                    ], 'warning');
                    return ApiResponse::error('Session has ended, cannot submit', null, 400);
                }

                if ($lockResult['status'] === 'error') {
                    $this->logSubmission('submit', 'Redis lock error, falling back to DB', [
                        'submission_id' => $id,
                        'error' => $lockResult['message'] ?? 'unknown',
                    ], 'warning');
                    $useRedis = false; // Fall back to DB check
                }
            } catch (\Throwable $e) {
                $this->logSubmission('submit', 'Redis unavailable, falling back to DB', [
                    'submission_id' => $id,
                    'error' => $e->getMessage(),
                ], 'warning');
                $useRedis = false;
            }
        }

        // DB-based submission mark
        if (!$submission->markSubmitted()) {
            $this->logSubmission('submit', 'Failed to mark submitted', [
                'submission_id' => $id,
            ], 'error');
            return ApiResponse::internalError('Failed to submit answers');
        }

        $this->logSubmission('submit', 'Submission submitted', [
            'submission_id' => $submission->id,
            'session_id' => $sessionId,
            'time_taken' => $submission->time_taken_seconds,
            'redis_locked' => $useRedis,
        ]);

        // Grade using ScoringService
        $scoring = new ScoringService();
        $result = $scoring->gradeSubmission($submission);

        // Notify via WebSocket if Redis is available
        if ($useRedis) {
            try {
                $concurrency = new ConcurrencyService();
                $concurrency->notifyWebSocket($sessionId, $userId, [
                    'submission_id' => (int) $submission->id,
                    'score' => $result['score'],
                    'total_points' => $result['total_points'],
                    'max_points' => $result['max_points'],
                    'correct_count' => $result['correct_count'],
                    'total_questions' => $result['total_questions'],
                    'passed' => $submission->isPassed(),
                ]);
            } catch (\Throwable $e) {
                // WebSocket notification failure is non-critical
                $this->logSubmission('submit', 'WebSocket notification failed', [
                    'submission_id' => $id,
                    'error' => $e->getMessage(),
                ], 'warning');
            }
        }

        $quiz = $submission->session->quiz;
        $showResult = (bool) $quiz->show_result_immediately;

        $responseData = [
            'submission_id' => (int) $submission->id,
            'status' => $submission->status,
            'submitted_at' => $submission->submitted_at,
        ];

        // Include score if show_result_immediately is enabled
        if ($showResult && $submission->isGraded()) {
            $responseData['score'] = (float) $submission->score;
            $responseData['correct_count'] = (int) $submission->correct_count;
            $responseData['total_questions'] = (int) $submission->total_questions;
            $responseData['passed'] = $submission->isPassed();
        }

        return ApiResponse::success($responseData, 'Answers submitted successfully');
    }

    /**
     * View graded result
     * 
     * GET /submissions/{id}/result
     * 
     * @param int $id Submission ID
     * @return \yii\web\Response
     */
    public function actionResult(int $id): \yii\web\Response
    {
        $submission = $this->findMySubmission($id);

        if ($submission->isInProgress()) {
            return ApiResponse::error('Submission is still in progress', null, 400);
        }

        $quiz = $submission->session->quiz;
        $showCorrectAnswers = $quiz->show_correct_answers;

        $answers = SubmissionAnswer::find()
            ->with('question')
            ->where(['submission_id' => $id])
            ->all();

        $answerDetails = [];
        foreach ($answers as $answer) {
            $question = $answer->question;
            $selectedIds = $answer->getSelectedOptionIds();

            $item = [
                'question_id' => (int) $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'selected_option_ids' => $selectedIds,
                'is_correct' => $answer->isCorrect(),
                'points_earned' => (float) ($answer->points_earned ?? 0),
            ];

            if ($showCorrectAnswers) {
                $item['correct_option_ids'] = $question->getCorrectOptionIds();
                $item['explanation'] = $question->explanation;
            }

            $answerDetails[] = $item;
        }

        $result = [
            'submission_id' => (int) $submission->id,
            'status' => $submission->status,
            'score' => $submission->score !== null ? (float) $submission->score : null,
            'total_points' => $submission->total_points !== null ? (float) $submission->total_points : null,
            'max_points' => $submission->max_points !== null ? (float) $submission->max_points : null,
            'correct_count' => (int) ($submission->correct_count ?? 0),
            'total_questions' => (int) ($submission->total_questions ?? 0),
            'time_taken' => $submission->getTimeTakenFormatted(),
            'passed' => $submission->isGraded() ? $submission->isPassed() : null,
            'pass_score' => (float) $quiz->pass_score,
            'answers' => $answerDetails,
        ];

        return ApiResponse::success($result);
    }

    // ==========================================
    // Private Helpers
    // ==========================================

    /**
     * Find session by ID
     */
    private function findSession(int $id): QuizSession
    {
        $session = QuizSession::find()->where(['id' => $id])->one();
        if ($session === null) {
            throw new NotFoundHttpException('Session not found');
        }
        return $session;
    }

    /**
     * Find submission by ID that belongs to current user
     */
    private function findMySubmission(int $id): Submission
    {
        $submission = Submission::find()
            ->with('session')
            ->where(['id' => $id])
            ->one();

        if ($submission === null) {
            throw new NotFoundHttpException('Submission not found');
        }

        $userId = (int) Yii::$app->user->id;
        if ($userId && $submission->user_id !== $userId) {
            throw new NotFoundHttpException('Submission not found');
        }

        return $submission;
    }

    /**
     * Format submission brief
     */
    private function formatSubmissionBrief(Submission $submission): array
    {
        return [
            'id' => (int) $submission->id,
            'session_id' => (int) $submission->session_id,
            'status' => $submission->status,
            'started_at' => $submission->started_at,
        ];
    }

    /**
     * Perform basic grading synchronously
     */
    private function gradeSubmission(Submission $submission): void
    {
        $quiz = $submission->session->quiz;
        $totalQuestions = $quiz->getQuestionCount();
        $maxPoints = $quiz->getTotalPoints();

        if ($totalQuestions === 0 || $maxPoints === 0.0) {
            $submission->markGraded(0.00, 0.00, 0.00, 0, 0);
            return;
        }

        $answers = SubmissionAnswer::find()
            ->with(['question', 'question.options'])
            ->where(['submission_id' => $submission->id])
            ->all();

        $totalPoints = 0.0;
        $correctCount = 0;

        foreach ($answers as $answer) {
            $question = $answer->question;
            if ($question === null) {
                continue;
            }

            $points = $answer->grade();
            $answer->save(false);

            $totalPoints += $points;
            if ($points > 0) {
                $correctCount++;
            }
        }

        $score = round(($totalPoints / $maxPoints) * 100, 2);
        $submission->markGraded($score, $totalPoints, $maxPoints, $correctCount, $totalQuestions);

        $this->logSubmission('grade', 'Submission graded', [
            'submission_id' => $submission->id,
            'score' => $score,
            'correct' => $correctCount,
            'total' => $totalQuestions,
        ]);
    }
}