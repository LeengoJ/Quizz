<?php

declare(strict_types=1);

// Created: 2026-07-07
// Quiz Session Controller - Session lifecycle management
// Updated: 2026-07-07 - Added structured logging via LoggableControllerTrait
// Handles create, join, start, end of quiz sessions
// Communicates with WebSocket server for realtime events

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\models\Quiz;
use app\models\QuizSession;
use app\models\Submission;
use app\models\ErrorLog;
use app\components\ApiResponse;
use app\filters\AuthFilter;
use app\controllers\Traits\LoggableControllerTrait;
use yii\web\NotFoundHttpException;
use yii\db\Exception as DbException;
use yii\filters\VerbFilter;

/**
 * Session Controller
 * 
 * Manages quiz session lifecycle from creation to completion.
 * 
 * Endpoints:
 *   POST  /quizzes/{quizId}/sessions           - Create new session
 *   GET   /sessions/{token}                     - Get session info
 *   POST  /sessions/{token}/join                - Student join session
 *   POST  /sessions/{token}/start               - Teacher start quiz
 *   POST  /sessions/{token}/end                 - Teacher end quiz
 */
class SessionController extends Controller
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
                'except' => ['view'], // View session info is public
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'create' => ['POST'],
                    'view'   => ['GET'],
                    'join'   => ['POST'],
                    'start'  => ['POST'],
                    'end'    => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Create a new quiz session
     * 
     * POST /quizzes/{quizId}/sessions
     * 
     * @param int $quizId Quiz ID
     * @return \yii\web\Response
     */
    public function actionCreate(int $quizId): \yii\web\Response
    {
        $quiz = Quiz::findActive()
            ->andWhere(['id' => $quizId])
            ->one();

        if ($quiz === null) {
            $this->logQuiz('session_create', 'Quiz not found for session', ['quiz_id' => $quizId], 'warning');
            return ApiResponse::notFound('Quiz not found');
        }

        if (!$quiz->isPublished()) {
            $this->logQuiz('session_create', 'Session create rejected - quiz not published', [
                'quiz_id' => $quizId,
                'status' => $quiz->status,
            ], 'warning');
            return ApiResponse::error('Quiz must be published to create a session', null, 400);
        }

        $userId = (int) Yii::$app->user->id;
        if (!$userId) {
            return ApiResponse::unauthorized('Authentication required');
        }

        $session = QuizSession::create($quizId, $userId);

        if ($session === null) {
            $this->logQuiz('session_create', 'Failed to create session', ['quiz_id' => $quizId], 'error');
            return ApiResponse::internalError('Failed to create session');
        }

        $this->logSession('create', 'Session created', [
            'session_id' => $session->id,
            'quiz_id' => $quizId,
            'token' => $session->token,
        ]);

        return ApiResponse::created($this->formatSession($session), 'Session created successfully');
    }

    /**
     * Get session info by token
     * 
     * GET /sessions/{token}
     * 
     * @param string $token Session token (e.g., "ABC12345")
     * @return \yii\web\Response
     */
    public function actionView(string $token): \yii\web\Response
    {
        $session = $this->findSessionByToken($token);
        $data = $this->formatSession($session);

        // Include quiz info
        $quiz = $session->quiz;
        $data['quiz'] = [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'duration_seconds' => (int) $quiz->duration_seconds,
            'question_count' => $quiz->getQuestionCount(),
        ];

        // Include submission stats if teacher is viewing
        if (!Yii::$app->user->isGuest && (int) Yii::$app->user->id === $session->created_by) {
            $data['stats'] = [
                'total_submissions' => $session->getSubmissionCount(),
                'graded_count' => $session->getGradedCount(),
                'pending_count' => $session->getPendingCount(),
            ];
        }

        // Include remaining time if active
        if ($session->isActive()) {
            $data['remaining_time'] = $session->getRemainingTime();
        }

        return ApiResponse::success($data);
    }

    /**
     * Student join a session
     * 
     * POST /sessions/{token}/join
     * 
     * Creates a submission record for the student if not already joined.
     * Uses DB UNIQUE INDEX (session_id, user_id) as safety net for race conditions.
     * 
     * @param string $token Session token
     * @return \yii\web\Response
     */
    public function actionJoin(string $token): \yii\web\Response
    {
        $session = $this->findSessionByToken($token);

        // Only active or waiting sessions can be joined
        if ($session->isEnded() || $session->isCancelled()) {
            $this->logSession('join', 'Join rejected - session ended', [
                'session_id' => $session->id,
                'token' => $token,
            ], 'warning');
            return ApiResponse::error('Session has ended or was cancelled', null, 400);
        }

        $userId = (int) Yii::$app->user->id;
        if (!$userId) {
            return ApiResponse::unauthorized('Authentication required to join session');
        }

        // Check if already joined
        if ($session->hasUserJoined($userId)) {
            $this->logSession('join', 'User re-joined session', [
                'session_id' => $session->id,
                'user_id' => $userId,
            ]);
            return ApiResponse::success(
                $this->formatJoinResult($session, $userId),
                'Already joined this session'
            );
        }

        // Check max attempts
        $quiz = $session->quiz;
        $previousAttempts = Submission::find()
            ->where(['user_id' => $userId, 'session_id' => $session->id])
            ->count();

        if ($previousAttempts >= $quiz->max_attempts) {
            $this->logSession('join', 'Join rejected - max attempts reached', [
                'session_id' => $session->id,
                'user_id' => $userId,
                'attempts' => $previousAttempts,
            ], 'warning');
            return ApiResponse::error('Maximum attempts reached for this quiz', null, 400);
        }

        // Create submission record
        $submission = Submission::start($session->id, $userId);

        if ($submission === null) {
            // Check if duplicate due to UNIQUE constraint violation (race condition)
            if ($session->hasUserJoined($userId)) {
                $this->logSession('join', 'Race condition - user already joined', [
                    'session_id' => $session->id,
                    'user_id' => $userId,
                ], 'debug');
                return ApiResponse::success(
                    $this->formatJoinResult($session, $userId),
                    'Already joined this session'
                );
            }
            $this->logSession('join', 'Failed to create submission on join', [
                'session_id' => $session->id,
                'user_id' => $userId,
            ], 'error');
            return ApiResponse::internalError('Failed to join session');
        }

        $this->logSession('join', 'User joined session', [
            'session_id' => $session->id,
            'user_id' => $userId,
            'submission_id' => $submission->id,
        ]);

        return ApiResponse::success(
            $this->formatJoinResult($session, $userId, $submission),
            'Joined session successfully'
        );
    }

    /**
     * Teacher start a quiz session
     * 
     * POST /sessions/{token}/start
     * 
     * @param string $token Session token
     * @return \yii\web\Response
     */
    public function actionStart(string $token): \yii\web\Response
    {
        $session = $this->findSessionByToken($token);

        // Authorization: only session creator can start
        if ((int) Yii::$app->user->id !== $session->created_by) {
            $this->logSession('start', 'Unauthorized start attempt', [
                'session_id' => $session->id,
                'token' => $token,
            ], 'warning');
            return ApiResponse::forbidden('Only the session creator can start it');
        }

        // Only waiting sessions can be started
        if (!$session->isWaiting()) {
            $this->logSession('start', 'Start rejected - not waiting', [
                'session_id' => $session->id,
                'status' => $session->status,
            ], 'warning');
            return ApiResponse::error('Session is not in waiting status (current: ' . $session->status . ')', null, 400);
        }

        // Start session
        if (!$session->start()) {
            $this->logSession('start', 'Failed to start session', [
                'session_id' => $session->id,
            ], 'error');
            return ApiResponse::internalError('Failed to start session');
        }

        // Notify WebSocket server to start timer
        $this->notifyWebSocket('quiz:start', [
            'sessionId' => $session->id,
            'token' => $session->token,
            'duration' => $session->quiz->duration_seconds,
        ]);

        $this->logSession('start', 'Session started', [
            'session_id' => $session->id,
            'quiz_id' => $session->quiz_id,
            'token' => $session->token,
            'duration' => $session->quiz->duration_seconds,
        ]);

        return ApiResponse::success($this->formatSession($session), 'Quiz started successfully');
    }

    /**
     * Teacher end a quiz session
     * 
     * POST /sessions/{token}/end
     * 
     * @param string $token Session token
     * @return \yii\web\Response
     */
    public function actionEnd(string $token): \yii\web\Response
    {
        $session = $this->findSessionByToken($token);

        // Authorization: only session creator can end
        if ((int) Yii::$app->user->id !== $session->created_by) {
            $this->logSession('end', 'Unauthorized end attempt', [
                'session_id' => $session->id,
                'token' => $token,
            ], 'warning');
            return ApiResponse::forbidden('Only the session creator can end it');
        }

        // Only active sessions can be ended
        if (!$session->isActive()) {
            return ApiResponse::error('Session is not active (current: ' . $session->status . ')', null, 400);
        }

        $now = date('Y-m-d H:i:s');

        // Use transaction: mark all submissions timeout + end session atomically
        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Bulk update all in-progress submissions to timeout
            Submission::updateAll(
                [
                    'status' => Submission::STATUS_TIMEOUT,
                    'submitted_at' => $now,
                ],
                [
                    'session_id' => $session->id,
                    'status' => Submission::STATUS_IN_PROGRESS,
                ]
            );

            // End session
            if (!$session->end()) {
                $transaction->rollBack();
                $this->logSession('end', 'Failed to end session', ['session_id' => $session->id], 'error');
                return ApiResponse::internalError('Failed to end session');
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            $this->logError('SessionController', 'Failed to end session', [
                'session_id' => $session->id,
                'error' => $e->getMessage(),
            ]);
            return ApiResponse::internalError('Failed to end session');
        }

        // Notify WebSocket server to force-submit all remaining users
        $this->notifyWebSocket('quiz:end', [
            'sessionId' => $session->id,
            'token' => $session->token,
            'reason' => 'teacher_ended',
        ]);

        $this->logSession('end', 'Session ended by teacher', [
            'session_id' => $session->id,
            'quiz_id' => $session->quiz_id,
        ]);

        return ApiResponse::success($this->formatSession($session), 'Quiz ended successfully');
    }

    // ==========================================
    // Private Helpers
    // ==========================================

    /**
     * Find session by token
     */
    private function findSessionByToken(string $token): QuizSession
    {
        $session = QuizSession::findByToken(strtoupper($token));

        if ($session === null) {
            $this->logSession('find', 'Session not found', ['token' => $token], 'warning');
            throw new NotFoundHttpException('Session not found');
        }

        return $session;
    }

    /**
     * Format session for API response
     */
    private function formatSession(QuizSession $session): array
    {
        return [
            'id' => (int) $session->id,
            'quiz_id' => (int) $session->quiz_id,
            'token' => $session->token,
            'status' => $session->status,
            'started_at' => $session->started_at,
            'ended_at' => $session->ended_at,
            'scheduled_start' => $session->scheduled_start,
            'created_by' => (int) $session->created_by,
            'created_at' => $session->created_at,
            'updated_at' => $session->updated_at,
        ];
    }

    /**
     * Format join result for response
     */
    private function formatJoinResult(QuizSession $session, int $userId, ?Submission $submission = null): array
    {
        $result = [
            'session_id' => (int) $session->id,
            'token' => $session->token,
            'status' => $session->status,
        ];

        if ($submission !== null) {
            $result['submission'] = [
                'id' => (int) $submission->id,
                'status' => $submission->status,
                'started_at' => $submission->started_at,
            ];
        } else {
            $existing = $session->getUserSubmission($userId);
            if ($existing !== null) {
                $result['submission'] = [
                    'id' => (int) $existing->id,
                    'status' => $existing->status,
                    'started_at' => $existing->started_at,
                ];
            }
        }

        if ($session->isActive()) {
            $result['duration_seconds'] = (int) $session->quiz->duration_seconds;
            $result['remaining_time'] = $session->getRemainingTime();
        }

        return $result;
    }

    /**
     * Get WebSocket base URL from config
     */
    private function getWsBaseUrl(): string
    {
        return Yii::$app->params['wsBaseUrl'] ?? 'http://localhost:3001';
    }

    /**
     * Get WebSocket internal API key from config or env
     */
    private function getWsApiKey(): string
    {
        $key = Yii::$app->params['wsInternalApiKey'] ?? getenv('WS_INTERNAL_API_KEY');
        if (empty($key)) {
            $this->logError('SessionController', 'WS_INTERNAL_API_KEY not configured', []);
            return '';
        }
        return $key;
    }

    /**
     * Notify WebSocket server about session events
     */
    private function notifyWebSocket(string $event, array $data): void
    {
        $apiKey = $this->getWsApiKey();
        if (empty($apiKey)) {
            return;
        }

        $baseUrl = $this->getWsBaseUrl();
        $url = $baseUrl . '/internal/broadcast';

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'sessionId' => $data['sessionId'] ?? null,
                    'event' => $event,
                    'data' => $data,
                ]),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'X-API-Key: ' . $apiKey,
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 2,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode !== 200) {
                $this->logError('SessionController', 'WebSocket notification failed', [
                    'event' => $event,
                    'session_id' => $data['sessionId'] ?? null,
                    'http_code' => $httpCode,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logError('SessionController', 'WebSocket notification error', [
                'event' => $event,
                'session_id' => $data['sessionId'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }
}