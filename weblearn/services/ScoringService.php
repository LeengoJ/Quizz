<?php

declare(strict_types=1);

// Created: 2026-07-07
// Scoring Service - Automatic grading and statistics for quiz submissions
// Supports single_choice, multiple_choice, true_false question types
// Integrates with Redis Lua scripts for atomic scoring

namespace app\services;

use Yii;
use app\models\Quiz;
use app\models\Question;
use app\models\Submission;
use app\models\SubmissionAnswer;
use app\models\ErrorLog;
use app\components\MonologComponent;

/**
 * Scoring Service
 * 
 * Handles automatic grading of quiz submissions and statistics calculation.
 * 
 * Key Methods:
 *   gradeSubmission(Submission $submission) - Grade a single submission
 *   gradeFromRedis(int $sessionId, int $userId, int $submissionId) - Grade using Redis data
 *   calculateStatistics(int $quizId) - Calculate quiz statistics
 *   getQuestionCorrectRate(int $questionId) - Get per-question correct rate
 */
class ScoringService
{
    /**
     * Grade a submission from database records
     * 
     * Loads all answers from DB, compares with correct answers,
     * calculates score and marks submission as graded.
     * 
     * @param Submission $submission The submission to grade
     * @return array{score: float, total_points: float, max_points: float, correct_count: int, total_questions: int}
     */
    public function gradeSubmission(Submission $submission): array
    {
        $quiz = $submission->session->quiz;
        $questions = $quiz->getQuestions()->with('options')->all();
        $totalQuestions = count($questions);
        $maxPoints = $quiz->getTotalPoints();

        if ($totalQuestions === 0 || $maxPoints === 0.0) {
            $submission->markGraded(0.00, 0.00, 0.00, 0, 0);
            return [
                'score' => 0,
                'total_points' => 0,
                'max_points' => 0,
                'correct_count' => 0,
                'total_questions' => 0,
            ];
        }

        // Load all submission answers
        $answers = SubmissionAnswer::find()
            ->where(['submission_id' => $submission->id])
            ->indexBy('question_id')
            ->all();

        $totalPoints = 0.0;
        $correctCount = 0;

        foreach ($questions as $question) {
            /** @var Question $question */
            $answer = $answers[$question->id] ?? null;

            if ($answer === null) {
                // Question not answered = 0 points
                continue;
            }

            // Grade the answer
            $points = $answer->grade();
            $answer->save(false);

            if ($points > 0) {
                $correctCount++;
            }
            $totalPoints += $points;
        }

        $score = $maxPoints > 0 ? round(($totalPoints / $maxPoints) * 100, 2) : 0;

        $submission->markGraded($score, $totalPoints, $maxPoints, $correctCount, $totalQuestions);

        // Log grading result
        MonologComponent::log('submission', 'info', 'Submission graded', [
            'submission_id' => $submission->id,
            'session_id' => $submission->session_id,
            'user_id' => $submission->user_id,
            'score' => $score,
            'correct' => $correctCount,
            'total' => $totalQuestions,
            'method' => 'db',
        ]);

        return [
            'score' => $score,
            'total_points' => $totalPoints,
            'max_points' => $maxPoints,
            'correct_count' => $correctCount,
            'total_questions' => $totalQuestions,
        ];
    }

    /**
     * Grade a submission using Redis Lua script (calculateScore.lua)
     * 
     * For high-concurrency scenarios where answers are stored in Redis
     * before being persisted to DB.
     * 
     * @param int $sessionId Session ID
     * @param int $userId User ID
     * @param int $submissionId Submission ID
     * @return array|null
     */
    public function gradeFromRedis(int $sessionId, int $userId, int $submissionId): ?array
    {
        try {
            if (!Yii::$app->has('redis')) {
                return null;
            }

            $redis = Yii::$app->redis;

            // Load quiz data for correct answers
            $submission = Submission::findOne($submissionId);
            if ($submission === null) {
                return null;
            }

            $quiz = $submission->session->quiz;

            // Store correct answers in Redis hash for Lua script
            $correctHash = "quiz:correct:{$quiz->id}";
            $questions = $quiz->getQuestions()->with('options')->all();

            foreach ($questions as $question) {
                $correctOptionIds = [];
                foreach ($question->options as $option) {
                    if ($option->is_correct) {
                        $correctOptionIds[] = (int) $option->id;
                    }
                }
                $redis->hset($correctHash, $question->id, json_encode($correctOptionIds));
            }

            // Set TTL for correct answers (1 hour)
            $redis->expire($correctHash, 3600);

            // Load and execute calculateScore.lua
            $script = file_get_contents(Yii::getAlias('@app/../redis/lua/calculateScore.lua'));
            $sha = $redis->executeCommand('SCRIPT', ['LOAD', $script]);

            $resultKey = "score:result:{$sessionId}:{$userId}";
            $totalQuestions = count($questions);
            $maxPoints = $quiz->getTotalPoints();
            $passScore = (float) $quiz->pass_score;

            $result = $redis->executeCommand('EVALSHA', [
                $sha,
                3,
                "answer:{$sessionId}:{$userId}:*",
                $correctHash,
                $resultKey,
                (string) $totalQuestions,
                (string) $maxPoints,
                (string) $passScore,
            ]);

            $data = json_decode($result, true);
            if ($data === null || ($data['status'] ?? '') !== 'ok') {
                MonologComponent::log('submission', 'error', 'Redis calculateScore failed', [
                    'submission_id' => $submissionId,
                    'result' => $result,
                ]);
                return null;
            }

            // Persist score to DB
            $submission->markGraded(
                (float) $data['score'],
                (float) $data['total_points'],
                (float) $data['max_points'],
                (int) $data['correct_count'],
                (int) $data['total_questions']
            );

            MonologComponent::log('submission', 'info', 'Submission graded via Redis Lua', [
                'submission_id' => $submissionId,
                'score' => $data['score'],
                'correct' => $data['correct_count'],
                'method' => 'redis_lua',
            ]);

            // Clean up Redis keys
            $redis->del($correctHash);

            return $data;

        } catch (\Throwable $e) {
            MonologComponent::log('submission', 'error', 'Redis grading failed', [
                'submission_id' => $submissionId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Calculate statistics for a quiz
     * 
     * Returns average score, min/max, distribution, per-question stats.
     * 
     * @param int $quizId Quiz ID
     * @return array Statistics data
     */
    public function calculateStatistics(int $quizId): array
    {
        $quiz = Quiz::findOne($quizId);
        if ($quiz === null) {
            return [];
        }

        // Get all graded submissions for this quiz
        $submissions = Submission::find()
            ->joinWith('session')
            ->where([
                'quiz_sessions.quiz_id' => $quizId,
                'submissions.status' => Submission::STATUS_GRADED,
            ])
            ->all();

        $totalSubmissions = count($submissions);
        if ($totalSubmissions === 0) {
            return [
                'total_submissions' => 0,
                'average_score' => 0,
                'min_score' => 0,
                'max_score' => 0,
                'median_score' => 0,
                'pass_count' => 0,
                'fail_count' => 0,
                'pass_rate' => 0,
                'distribution' => [],
                'per_question' => [],
            ];
        }

        $scores = [];
        $passed = 0;

        foreach ($submissions as $sub) {
            $score = (float) ($sub->score ?? 0);
            $scores[] = $score;
            if ($score >= $quiz->pass_score) {
                $passed++;
            }
        }

        sort($scores);
        $avgScore = round(array_sum($scores) / $totalSubmissions, 2);
        $minScore = round(min($scores), 2);
        $maxScore = round(max($scores), 2);

        // Median
        $mid = (int) floor($totalSubmissions / 2);
        $medianScore = $totalSubmissions % 2 === 0
            ? round(($scores[$mid - 1] + $scores[$mid]) / 2, 2)
            : round($scores[$mid], 2);

        // Distribution (buckets: 0-20, 21-40, 41-60, 61-80, 81-100)
        $distribution = [
            ['range' => '0-20', 'count' => 0, 'percentage' => 0],
            ['range' => '21-40', 'count' => 0, 'percentage' => 0],
            ['range' => '41-60', 'count' => 0, 'percentage' => 0],
            ['range' => '61-80', 'count' => 0, 'percentage' => 0],
            ['range' => '81-100', 'count' => 0, 'percentage' => 0],
        ];

        foreach ($scores as $score) {
            if ($score <= 20) $distribution[0]['count']++;
            elseif ($score <= 40) $distribution[1]['count']++;
            elseif ($score <= 60) $distribution[2]['count']++;
            elseif ($score <= 80) $distribution[3]['count']++;
            else $distribution[4]['count']++;
        }

        foreach ($distribution as $i => $bucket) {
            $distribution[$i]['percentage'] = $totalSubmissions > 0
                ? round(($bucket['count'] / $totalSubmissions) * 100, 1) : 0;
        }

        // Per-question statistics
        $perQuestion = $this->getQuestionsStats($quizId);

        return [
            'quiz_id' => $quizId,
            'quiz_title' => $quiz->title,
            'total_submissions' => $totalSubmissions,
            'average_score' => $avgScore,
            'min_score' => $minScore,
            'max_score' => $maxScore,
            'median_score' => $medianScore,
            'pass_count' => $passed,
            'fail_count' => $totalSubmissions - $passed,
            'pass_rate' => $totalSubmissions > 0
                ? round(($passed / $totalSubmissions) * 100, 1) : 0,
            'distribution' => $distribution,
            'per_question' => $perQuestion,
        ];
    }

    /**
     * Get per-question statistics for a quiz
     * 
     * @param int $quizId Quiz ID
     * @return array
     */
    public function getQuestionsStats(int $quizId): array
    {
        $questions = Question::find()
            ->where(['quiz_id' => $quizId])
            ->orderBy(['order_index' => SORT_ASC])
            ->all();

        if (empty($questions)) {
            return [];
        }

        $stats = [];
        foreach ($questions as $question) {
            $totalAnswers = SubmissionAnswer::find()
                ->joinWith('submission')
                ->where([
                    'submission_answers.question_id' => $question->id,
                    'submissions.status' => Submission::STATUS_GRADED,
                ])
                ->count();

            $correctAnswers = SubmissionAnswer::find()
                ->joinWith('submission')
                ->where([
                    'submission_answers.question_id' => $question->id,
                    'submission_answers.is_correct' => 1,
                    'submissions.status' => Submission::STATUS_GRADED,
                ])
                ->count();

            $stats[] = [
                'question_id' => (int) $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'points' => (float) $question->points,
                'total_answers' => (int) $totalAnswers,
                'correct_answers' => (int) $correctAnswers,
                'correct_rate' => $totalAnswers > 0
                    ? round(($correctAnswers / $totalAnswers) * 100, 1) : 0,
            ];
        }

        return $stats;
    }

    /**
     * Get detailed result for a submission
     * 
     * @param Submission $submission
     * @return array
     */
    public function getSubmissionResult(Submission $submission): array
    {
        $quiz = $submission->session->quiz;
        $showCorrect = (bool) $quiz->show_correct_answers;

        $answers = SubmissionAnswer::find()
            ->with(['question', 'question.options'])
            ->where(['submission_id' => $submission->id])
            ->all();

        $answerDetails = [];
        foreach ($answers as $answer) {
            $question = $answer->question;
            if ($question === null) continue;

            $item = [
                'question_id' => (int) $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'selected_option_ids' => $answer->getSelectedOptionIds(),
                'is_correct' => (bool) ($answer->is_correct ?? false),
                'points_earned' => (float) ($answer->points_earned ?? 0),
            ];

            if ($showCorrect) {
                $item['correct_option_ids'] = $question->getCorrectOptionIds();
                $item['explanation'] = $question->explanation;
            }

            $answerDetails[] = $item;
        }

        return [
            'submission_id' => (int) $submission->id,
            'session_id' => (int) $submission->session_id,
            'user_id' => (int) $submission->user_id,
            'status' => $submission->status,
            'score' => $submission->score !== null ? (float) $submission->score : null,
            'total_points' => $submission->total_points !== null ? (float) $submission->total_points : null,
            'max_points' => $submission->max_points !== null ? (float) $submission->max_points : null,
            'correct_count' => (int) ($submission->correct_count ?? 0),
            'total_questions' => (int) ($submission->total_questions ?? 0),
            'time_taken' => $submission->getTimeTakenFormatted(),
            'passed' => $submission->isGraded() ? $submission->isPassed() : null,
            'pass_score' => (float) $quiz->pass_score,
            'started_at' => $submission->started_at,
            'submitted_at' => $submission->submitted_at,
            'graded_at' => $submission->graded_at,
            'answers' => $answerDetails,
        ];
    }
}