<?php

declare(strict_types=1);

// Created: 2026-07-07
// Submission Worker - Background processor for quiz submissions
// Consumes from Redis queue, grades submissions, notifies via WebSocket

namespace app\workers;

use Yii;
use app\models\Submission;
use app\services\ScoringService;
use app\services\ConcurrencyService;
use app\components\MonologComponent;

/**
 * Submission Worker
 * 
 * Runs as a background process consuming submissions from Redis queue.
 * 
 * Flow:
 *   1. BRPOP from queue:submissions
 *   2. Load submission from DB
 *   3. Grade using ScoringService
 *   4. Notify student + teacher via WebSocket
 *   5. Repeat
 * 
 * Usage: php yii worker/submission
 */
class SubmissionWorker
{
    private ScoringService $scoringService;
    private ConcurrencyService $concurrencyService;
    private bool $running = true;

    public function __construct()
    {
        $this->scoringService = new ScoringService();
        $this->concurrencyService = new ConcurrencyService();
    }

    /**
     * Run the worker loop
     * 
     * @param int $maxJobs Max jobs to process (0 = unlimited)
     */
    public function run(int $maxJobs = 0): void
    {
        MonologComponent::log('submission', 'info', 'SubmissionWorker started', [
            'max_jobs' => $maxJobs ?: 'unlimited',
        ]);

        echo "SubmissionWorker started. Waiting for jobs...\n";
        $jobsProcessed = 0;

        while ($this->running) {
            if ($maxJobs > 0 && $jobsProcessed >= $maxJobs) {
                echo "Max jobs ({$maxJobs}) reached. Stopping.\n";
                break;
            }

            try {
                $job = $this->concurrencyService->popSubmission(30);

                if ($job === null) {
                    continue; // Timeout, no job available
                }

                $this->processJob($job);
                $jobsProcessed++;

            } catch (\Throwable $e) {
                MonologComponent::log('submission', 'error', 'Worker error', [
                    'error' => $e->getMessage(),
                ]);
                echo "Error: {$e->getMessage()}\n";
                sleep(1);
            }
        }

        MonologComponent::log('submission', 'info', 'SubmissionWorker stopped', [
            'jobs_processed' => $jobsProcessed,
        ]);
        echo "Worker stopped. Processed {$jobsProcessed} jobs.\n";
    }

    /**
     * Process a single submission job
     */
    private function processJob(array $job): void
    {
        $submissionId = (int) ($job['submissionId'] ?? 0);
        $sessionId = (int) ($job['sessionId'] ?? 0);
        $userId = (int) ($job['userId'] ?? 0);

        if ($submissionId === 0) {
            echo "  Invalid job: missing submissionId\n";
            return;
        }

        echo "  Processing submission #{$submissionId}...\n";

        $submission = Submission::findOne($submissionId);
        if ($submission === null) {
            echo "  Submission #{$submissionId} not found\n";
            return;
        }

        // Grade the submission
        $result = $this->scoringService->gradeSubmission($submission);

        echo "  Graded: score={$result['score']}%, correct={$result['correct_count']}/{$result['total_questions']}\n";

        // Notify via WebSocket
        $this->concurrencyService->notifyWebSocket($sessionId, $userId, [
            'submission_id' => $submissionId,
            'score' => $result['score'],
            'total_points' => $result['total_points'],
            'max_points' => $result['max_points'],
            'correct_count' => $result['correct_count'],
            'total_questions' => $result['total_questions'],
            'passed' => $submission->isPassed(),
        ]);

        // Release Redis lock (extend TTL so it expires naturally)
        // The lock has 30s TTL, which should be enough for processing
    }

    /**
     * Stop the worker gracefully
     */
    public function stop(): void
    {
        $this->running = false;
    }
}