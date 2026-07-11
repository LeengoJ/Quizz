<?php

declare(strict_types=1);

// Created: 2026-07-07
// LoggableControllerTrait - Adds structured logging to controllers
// Provides convenient methods for logging quiz, submission, and error events.

namespace app\controllers\Traits;

use Yii;
use Monolog\Logger;

/**
 * LoggableControllerTrait
 * 
 * Trait for adding structured logging to Yii2 REST controllers.
 * Provides helper methods to log quiz, session, and submission events
 * with automatic context enrichment.
 * 
 * Usage:
 *   class QuizController extends Controller {
 *       use LoggableControllerTrait;
 *       
 *       public function actionCreate() {
 *           $this->logQuiz('create', 'Quiz created', ['quiz_id' => 123]);
 *       }
 *   }
 */
trait LoggableControllerTrait
{
    /**
     * Log a quiz-related event
     * 
     * @param string $action Action name (create, update, publish, archive, etc.)
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (info, warning, error)
     */
    protected function logQuiz(string $action, string $message, array $extra = [], string $level = 'info'): void
    {
        $this->log('quiz', $action, $message, $extra, $level);
    }

    /**
     * Log a submission-related event
     * 
     * @param string $action Action name (start, save_answer, submit, grade, etc.)
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (info, warning, error)
     */
    protected function logSubmission(string $action, string $message, array $extra = [], string $level = 'info'): void
    {
        $this->log('submission', $action, $message, $extra, $level);
    }

    /**
     * Log a session-related event
     * 
     * @param string $action Action name (create, join, start, end, etc.)
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (info, warning, error)
     */
    protected function logSession(string $action, string $message, array $extra = [], string $level = 'info'): void
    {
        $this->log('session', $action, $message, $extra, $level);
    }

    /**
     * Log an authentication event
     * 
     * @param string $action Action name (login, register, logout, etc.)
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (info, warning, error)
     */
    protected function logAuth(string $action, string $message, array $extra = [], string $level = 'info'): void
    {
        $this->log('auth', $action, $message, $extra, $level);
    }

    /**
     * Log a generic error or warning
     * 
     * @param string $source Source of the error (controller name)
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (info, warning, error, critical)
     */
    protected function logError(string $source, string $message, array $extra = [], string $level = 'error'): void
    {
        try {
            if (Yii::$app->has('monolog')) {
                $logger = Yii::$app->monolog->getErrorLogger();
                call_user_func([$logger, $level], "[{$source}] {$message}", $extra);
            }
        } catch (\Throwable $e) {
            // Silently fail - logging should never break the application
        }
    }

    /**
     * Internal log method - sends to Monolog component
     * 
     * @param string $channel Channel name (quiz, submission, session, auth)
     * @param string $action Action name
     * @param string $message Log message
     * @param array $extra Extra context data
     * @param string $level Log level (debug, info, warning, error, critical)
     */
    private function log(string $channel, string $action, string $message, array $extra = [], string $level = 'info'): void
    {
        try {
            if (!Yii::$app->has('monolog')) {
                return;
            }

            // Map channel to MonologComponent channel
            $monologChannel = $this->mapChannel($channel);
            $logger = Yii::$app->monolog->getLogger($monologChannel);

            // Add user context if not provided
            if (!isset($extra['user_id']) && !Yii::$app->user->isGuest) {
                $extra['user_id'] = Yii::$app->user->id;
            }

            // Add IP if available
            try {
                if (!isset($extra['ip']) && Yii::$app->request) {
                    $extra['ip'] = Yii::$app->request->userIP;
                }
            } catch (\Throwable $e) {
                // Ignore
            }

            // Add action tag for easier filtering
            $extra['action'] = $action;

            // Log with timing context
            $extra['log_source'] = 'controller';

            call_user_func([$logger, $level], $message, $extra);

        } catch (\Throwable $e) {
            // Silently fail - logging should never break the application
        }
    }

    /**
     * Map friendly channel names to MonologComponent channel constants
     * 
     * @param string $channel Friendly channel name
     * @return string Monolog channel name
     */
    private function mapChannel(string $channel): string
    {
        $map = [
            'quiz'       => \app\components\MonologComponent::CHANNEL_QUIZ,
            'submission' => \app\components\MonologComponent::CHANNEL_SUBMISSION,
            'session'    => \app\components\MonologComponent::CHANNEL_QUIZ, // Sessions are quiz-related
            'auth'       => \app\components\MonologComponent::CHANNEL_QUIZ, // Auth logs in quiz channel
            'error'      => \app\components\MonologComponent::CHANNEL_ERROR,
        ];
        return $map[$channel] ?? \app\components\MonologComponent::CHANNEL_QUIZ;
    }
}