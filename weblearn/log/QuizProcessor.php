<?php

declare(strict_types=1);

// Created: 2026-07-07
// Quiz Processor - Enhanced logging context for quiz platform
// Adds quiz_id, user_id, session_id, submission_id and other quiz-related
// context data to every log record automatically.

namespace app\log;

use Yii;
use Monolog\LogRecord;

/**
 * Quiz Processor
 * 
 * Monolog processor that adds quiz platform-specific context to log records.
 * Automatically enriches logs with:
 *   - quiz_id, user_id, session_id from current request/controller context
 *   - Action name and controller info
 *   - Request timing information
 *   - Memory usage information
 * 
 * Usage:
 *   $processor = new QuizProcessor();
 *   $logger->pushProcessor($processor);
 * 
 * This processor is designed to work with controllers that follow the
 * patterns: QuizController, SessionController, SubmissionController, etc.
 * It will extract relevant IDs from the request params or controller context.
 */
class QuizProcessor
{
    /**
     * @var bool Whether to include memory usage in logs
     */
    public bool $includeMemory = true;

    /**
     * @var bool Whether to include request timing
     */
    public bool $includeTiming = true;

    /**
     * @var float|null Request start time (microtime)
     */
    private static ?float $requestStartTime = null;

    /**
     * Initialize request start time for timing calculations
     */
    public static function startRequest(): void
    {
        self::$requestStartTime = microtime(true);
    }

    /**
     * Invoke the processor
     * 
     * @param array|LogRecord $record Log record (array for Monolog 2, LogRecord for Monolog 3)
     * @return array|LogRecord Processed log record
     */
    public function __invoke(array|LogRecord $record): array|LogRecord
    {
        try {
            $isObject = $record instanceof LogRecord;
            
            if ($isObject) {
                $extra = $record->extra;
            } else {
                $extra = $record['extra'] ?? [];
            }

            $extra = $this->addQuizContext($extra);
            $extra = $this->addRequestContext($extra);
            
            if ($this->includeTiming) {
                $extra = $this->addTiming($extra);
            }
            
            if ($this->includeMemory) {
                $extra = $this->addMemory($extra);
            }

            if ($isObject) {
                return $record->with(extra: $extra);
            } else {
                $record['extra'] = $extra;
            }
        } catch (\Throwable $e) {
            if ($record instanceof LogRecord) {
                $extra = $record->extra;
                $extra['processor_error'] = $e->getMessage();
                return $record->with(extra: $extra);
            }
            $record['extra']['processor_error'] = $e->getMessage();
        }

        return $record;
    }

    /**
     * Add quiz platform context to extra data
     * 
     * @param array $extra Extra data from log record
     * @return array
     */
    private function addQuizContext(array $extra): array
    {
        try {
            if (!Yii::$app) {
                return $extra;
            }

            $controller = Yii::$app->controller;
            $request = Yii::$app->request;

            if ($request) {
                $quizId = $request->get('quiz_id') ?? $request->post('quiz_id');
                if ($quizId) {
                    $extra['quiz_id'] = (int) $quizId;
                }
            }

            if ($controller) {
                $routeParams = $controller->actionParams ?? [];
                
                if (isset($routeParams['quizId'])) {
                    $extra['quiz_id'] = (int) $routeParams['quizId'];
                }
                if (isset($routeParams['id'])) {
                    $controllerId = $controller->id;
                    switch ($controllerId) {
                        case 'quiz':
                            $extra['quiz_id'] = (int) $routeParams['id'];
                            break;
                        case 'question':
                            $extra['question_id'] = (int) $routeParams['id'];
                            break;
                        case 'session':
                            $extra['session_id'] = $routeParams['id'] ?? $routeParams['token'] ?? null;
                            break;
                        case 'submission':
                            $extra['submission_id'] = (int) $routeParams['id'];
                            break;
                    }
                }
                if (isset($routeParams['sessionId'])) {
                    $extra['session_id'] = (int) $routeParams['sessionId'];
                }
                if (isset($routeParams['submissionId'])) {
                    $extra['submission_id'] = (int) $routeParams['submissionId'];
                }
                if (isset($routeParams['token'])) {
                    $extra['session_token'] = $routeParams['token'];
                }

                $extra['controller'] = $controller->id;
                $extra['action'] = $controller->action ? $controller->action->id : 'unknown';
                $extra['route'] = $controller->route;
            }

            if (Yii::$app->has('user') && !Yii::$app->user->isGuest) {
                $user = Yii::$app->user->identity;
                $extra['user_id'] = Yii::$app->user->id;
                if (is_object($user)) {
                    if (method_exists($user, 'getRole')) {
                        $extra['user_role'] = $user->getRole();
                    } elseif (isset($user->role)) {
                        $extra['user_role'] = $user->role;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Silently ignore
        }

        return $extra;
    }

    /**
     * Add HTTP request context to extra data
     * 
     * @param array $extra Extra data from log record
     * @return array
     */
    private function addRequestContext(array $extra): array
    {
        try {
            if (!Yii::$app || !Yii::$app->request) {
                return $extra;
            }

            $request = Yii::$app->request;

            try {
                $extra['ip'] = $request->userIP ?? 'unknown';
                $extra['url'] = $request->absoluteUrl ?? $request->url ?? 'unknown';
                $extra['referrer'] = $request->referrer ?? 'unknown';
                $extra['user_agent'] = $request->userAgent ?? 'unknown';
                $extra['ajax'] = $request->isAjax ? true : false;
                $extra['http_method'] = $request->getMethod();
            } catch (\Throwable $e) {
                $extra['request_error'] = $e->getMessage();
            }

            if (Yii::$app->has('session', true)) {
                try {
                    $sid = session_id();
                    if ($sid) {
                        $extra['session_id_hash'] = substr(md5($sid), 0, 8);
                    }
                } catch (\Throwable $e) {
                    // Session not available
                }
            }
        } catch (\Throwable $e) {
            // Silently ignore
        }

        return $extra;
    }

    /**
     * Add request timing information to extra data
     * 
     * @param array $extra Extra data from log record
     * @return array
     */
    private function addTiming(array $extra): array
    {
        if (self::$requestStartTime !== null) {
            $elapsed = (microtime(true) - self::$requestStartTime) * 1000;
            $extra['request_time_ms'] = round($elapsed, 2);
        }
        return $extra;
    }

    /**
     * Add memory usage information to extra data
     * 
     * @param array $extra Extra data from log record
     * @return array
     */
    private function addMemory(array $extra): array
    {
        $extra['memory_peak_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);
        $extra['memory_current_mb'] = round(memory_get_usage(true) / 1048576, 2);
        return $extra;
    }

    /**
     * Create a simple log context array for manual logging
     * Useful for workers, commands, and non-request contexts
     * 
     * @param array $extra Additional context to include
     * @return array
     */
    public static function createContext(array $extra = []): array
    {
        $context = [];

        if (Yii::$app) {
            try {
                if (!Yii::$app->user->isGuest) {
                    $context['user_id'] = Yii::$app->user->id;
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        $context['memory_peak_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);
        $context['memory_current_mb'] = round(memory_get_usage(true) / 1048576, 2);

        return array_merge($context, $extra);
    }
}