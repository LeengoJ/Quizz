<?php

declare(strict_types=1);

// Created: 2026-07-07
// Worker Console Controller - Run background workers via CLI
// Usage: php yii worker/submission

namespace app\commands;

use yii\console\Controller;
use yii\console\ExitCode;
use app\workers\SubmissionWorker;

/**
 * Worker Console Controller
 * 
 * Manages background worker processes.
 * 
 * Commands:
 *   php yii worker/submission        - Start submission grading worker
 *   php yii worker/submission 10     - Process max 10 jobs then exit
 */
class WorkerController extends Controller
{
    /**
     * @var int Maximum number of jobs to process (0 = unlimited)
     */
    public int $maxJobs = 0;

    /**
     * @var int Redis BRPOP timeout in seconds
     */
    public int $timeout = 30;

    /**
     * {@inheritdoc}
     */
    public function options(string $actionID): array
    {
        return array_merge(parent::options($actionID), [
            'maxJobs',
            'timeout',
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), [
            'm' => 'maxJobs',
            't' => 'timeout',
        ]);
    }

    /**
     * Start the submission grading worker
     * 
     * Consumes submissions from Redis queue, grades them,
     * and notifies students/teachers via WebSocket.
     * 
     * Usage:
     *   php yii worker/submission
     *   php yii worker/submission --maxJobs=100
     *   php yii worker/submission -m 50 -t 60
     * 
     * @return int Exit code
     */
    public function actionSubmission(): int
    {
        $this->stdout("Starting Submission Worker...\n");
        $this->stdout("  Max jobs: " . ($this->maxJobs ?: 'unlimited') . "\n");
        $this->stdout("  Timeout: {$this->timeout}s\n");
        $this->stdout("  Press Ctrl+C to stop\n\n");

        try {
            $worker = new SubmissionWorker();
            $worker->run($this->maxJobs);
        } catch (\Throwable $e) {
            $this->stderr("Worker crashed: {$e->getMessage()}\n");
            $this->stderr("  File: {$e->getFile()}:{$e->getLine()}\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Check worker status (queue length)
     * 
     * Usage: php yii worker/status
     * 
     * @return int Exit code
     */
    public function actionStatus(): int
    {
        try {
            $concurrency = new \app\services\ConcurrencyService();
            $queueLength = $concurrency->getQueueLength();
            $this->stdout("Queue length: {$queueLength}\n");
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr("Error: {$e->getMessage()}\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}