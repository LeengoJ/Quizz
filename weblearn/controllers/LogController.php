<?php

declare(strict_types=1);

// Created: 2026-07-07
// Log Controller - Admin log viewer and monitoring API
// Provides endpoints to view, filter, and analyze log files.

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\components\ApiResponse;
use app\filters\AuthFilter;
use app\components\MonologComponent;
use yii\filters\VerbFilter;
use yii\web\ForbiddenHttpException;

/**
 * Log Controller
 * 
 * Admin API for viewing and analyzing structured logs.
 * Only accessible by admin users.
 * 
 * Endpoints:
 *   GET    /admin/logs          - List log files
 *   GET    /admin/logs/view     - View log entries with filters
 *   GET    /admin/logs/stats    - Error statistics
 *   POST   /admin/logs/cleanup  - Clean up old log files
 * 
 * Filters:
 *   channel    - Filter by channel: quiz, submission, websocket, error
 *   level      - Filter by level: debug, info, warning, error, critical
 *   from       - Start date (Y-m-d)
 *   to         - End date (Y-m-d)
 *   search     - Search text in message
 *   limit      - Max entries (default: 100, max: 1000)
 *   page       - Page number (default: 1)
 */
class LogController extends Controller
{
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
                    'index'   => ['GET'],
                    'view'    => ['GET'],
                    'stats'   => ['GET'],
                    'cleanup' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Before action - ensure user is admin
     * 
     * @param \yii\base\Action $action
     * @return bool
     * @throws ForbiddenHttpException
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Check if user is admin
        if (Yii::$app->user->isGuest) {
            throw new ForbiddenHttpException('Authentication required');
        }

        $user = Yii::$app->user->identity;
        $isAdmin = false;
        if (method_exists($user, 'isAdmin')) {
            $isAdmin = $user->isAdmin();
        } elseif (isset($user->role)) {
            $isAdmin = $user->role === 'admin' || $user->role === User::ROLE_ADMIN;
        }

        if (!$isAdmin) {
            throw new ForbiddenHttpException('Admin access required');
        }

        return true;
    }

    /**
     * List available log files and their sizes
     * 
     * GET /admin/logs
     * 
     * @return \yii\web\Response
     */
    public function actionIndex(): \yii\web\Response
    {
        $logPath = Yii::getAlias('@runtime/logs');
        
        if (!is_dir($logPath)) {
            return ApiResponse::success([
                'log_path' => $logPath,
                'exists' => false,
                'files' => [],
            ]);
        }

        $files = glob($logPath . '/*.log');
        $logFiles = [];
        $totalSize = 0;

        foreach ($files as $file) {
            $basename = basename($file);
            $size = filesize($file);
            $mtime = filemtime($file);
            $totalSize += $size;

            // Parse channel from filename: quiz-2026-07-07.log
            $parts = explode('-', $basename, 2);
            $channel = $parts[0] ?? 'unknown';

            $logFiles[] = [
                'filename' => $basename,
                'channel' => $channel,
                'size' => $size,
                'size_formatted' => $this->formatBytes($size),
                'modified_at' => date('Y-m-d H:i:s', $mtime),
                'modified_timestamp' => $mtime,
            ];
        }

        // Sort by modified time (newest first)
        usort($logFiles, function ($a, $b) {
            return $b['modified_timestamp'] - $a['modified_timestamp'];
        });

        // Group by channel
        $byChannel = [];
        foreach ($logFiles as $file) {
            $channel = $file['channel'];
            if (!isset($byChannel[$channel])) {
                $byChannel[$channel] = [];
            }
            $byChannel[$channel][] = $file;
        }

        return ApiResponse::success([
            'log_path' => $logPath,
            'exists' => true,
            'total_files' => count($logFiles),
            'total_size' => $totalSize,
            'total_size_formatted' => $this->formatBytes($totalSize),
            'by_channel' => $byChannel,
            'files' => $logFiles,
        ]);
    }

    /**
     * View log entries with filters
     * 
     * GET /admin/logs/view
     * 
     * Query params:
     *   channel    - Filter by channel (default: quiz)
     *   date       - Log date (default: today)
     *   level      - Filter by level
     *   search     - Search text
     *   limit      - Max entries (default: 100, max: 1000)
     *   page       - Page number
     * 
     * @return \yii\web\Response
     */
    public function actionView(): \yii\web\Response
    {
        $params = Yii::$app->request->get();
        $channel = $params['channel'] ?? 'quiz';
        $date = $params['date'] ?? date('Y-m-d');
        $level = $params['level'] ?? null;
        $search = $params['search'] ?? null;
        $limit = min(1000, max(1, (int) ($params['limit'] ?? 100)));
        $page = max(1, (int) ($params['page'] ?? 1));

        // Validate channel
        $validChannels = MonologComponent::CHANNELS;
        if (!in_array($channel, $validChannels, true)) {
            return ApiResponse::validationError([
                'channel' => ['Invalid channel. Valid: ' . implode(', ', $validChannels)]
            ]);
        }

        $logFile = Yii::getAlias("@runtime/logs/{$channel}-{$date}.log");

        if (!file_exists($logFile)) {
            return ApiResponse::success([
                'channel' => $channel,
                'date' => $date,
                'file' => $logFile,
                'exists' => false,
                'entries' => [],
                'total' => 0,
                'page' => $page,
                'limit' => $limit,
            ], 'No log file found for this date');
        }

        // Read and parse log entries
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $entries = [];

        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if ($entry === null) {
                continue; // Skip non-JSON lines
            }

            // Filter by level
            if ($level !== null) {
                $levelName = strtolower($entry['level_name'] ?? '');
                if ($levelName !== strtolower($level)) {
                    continue;
                }
            }

            // Filter by search text
            if ($search !== null) {
                $message = strtolower($entry['message'] ?? '');
                $searchLower = strtolower($search);
                if (strpos($message, $searchLower) === false) {
                    // Also search in context
                    $contextStr = json_encode($entry['context'] ?? []);
                    if (strpos(strtolower($contextStr), $searchLower) === false) {
                        continue;
                    }
                }
            }

            // Format entry for output
            $entries[] = $this->formatLogEntry($entry);
        }

        // Paginate
        $total = count($entries);
        $offset = ($page - 1) * $limit;
        $paginatedEntries = array_slice($entries, $offset, $limit);

        return ApiResponse::success([
            'channel' => $channel,
            'date' => $date,
            'file' => $logFile,
            'exists' => true,
            'entries' => $paginatedEntries,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => (int) ceil($total / $limit),
            'has_more' => ($offset + $limit) < $total,
        ]);
    }

    /**
     * Get error statistics
     * 
     * GET /admin/logs/stats
     * 
     * @return \yii\web\Response
     */
    public function actionStats(): \yii\web\Response
    {
        $logPath = Yii::getAlias('@runtime/logs');
        $stats = [
            'by_channel' => [],
            'by_level' => [],
            'recent_errors' => [],
            'last_24h' => 0,
        ];

        if (!is_dir($logPath)) {
            return ApiResponse::success($stats);
        }

        $cutoff24h = time() - 86400;
        $levelCounts = ['debug' => 0, 'info' => 0, 'warning' => 0, 'error' => 0, 'critical' => 0];

        $files = glob($logPath . '/*.log');
        foreach ($files as $file) {
            $basename = basename($file);
            $parts = explode('-', $basename, 2);
            $channel = $parts[0] ?? 'unknown';

            if (!isset($stats['by_channel'][$channel])) {
                $stats['by_channel'][$channel] = [
                    'file_count' => 0,
                    'total_size' => 0,
                ];
            }
            $stats['by_channel'][$channel]['file_count']++;
            $stats['by_channel'][$channel]['total_size'] += filesize($file);

            // Read recent entries from today's error log
            if ($channel === 'error') {
                $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $entry = json_decode($line, true);
                    if ($entry === null) {
                        continue;
                    }

                    $levelName = strtolower($entry['level_name'] ?? '');
                    if (isset($levelCounts[$levelName])) {
                        $levelCounts[$levelName]++;
                    }

                    // Track last 24h
                    $datetime = $entry['datetime'] ?? '';
                    if ($datetime) {
                        $timestamp = strtotime($datetime);
                        if ($timestamp !== false && $timestamp >= $cutoff24h) {
                            $stats['last_24h']++;
                        }
                    }

                    // Collect recent errors (last 20)
                    if (in_array($levelName, ['error', 'critical'])) {
                        if (count($stats['recent_errors']) < 20) {
                            $stats['recent_errors'][] = $this->formatLogEntry($entry);
                        }
                    }
                }
            }
        }

        $stats['by_level'] = $levelCounts;

        return ApiResponse::success($stats);
    }

    /**
     * Clean up old log files
     * 
     * POST /admin/logs/cleanup
     * 
     * Body params:
     *   days       - Remove files older than N days (default: 30)
     *   channel    - Specific channel to clean (optional, cleans all if not set)
     * 
     * @return \yii\web\Response
     */
    public function actionCleanup(): \yii\web\Response
    {
        $body = Yii::$app->request->bodyParams;
        $days = max(1, (int) ($body['days'] ?? 30));
        $channel = $body['channel'] ?? null;

        $logPath = Yii::getAlias('@runtime/logs');
        if (!is_dir($logPath)) {
            return ApiResponse::success(['removed' => 0, 'message' => 'No log directory found']);
        }

        $cutoff = time() - ($days * 86400);
        $removed = 0;

        $pattern = $channel 
            ? $logPath . "/{$channel}-*.log"
            : $logPath . '/*.log';

        $files = glob($pattern);
        foreach ($files as $file) {
            if (filemtime($file) < $cutoff) {
                @unlink($file);
                $removed++;
            }
        }

        return ApiResponse::success([
            'removed' => $removed,
            'days_threshold' => $days,
            'channel' => $channel ?? 'all',
        ], "Removed {$removed} old log file(s)");
    }

    /**
     * Format a log entry for API output
     * 
     * @param array $entry Raw log entry
     * @return array Formatted entry
     */
    private function formatLogEntry(array $entry): array
    {
        $formatted = [
            'timestamp' => $entry['datetime'] ?? 'unknown',
            'channel' => $entry['channel'] ?? 'unknown',
            'level' => strtolower($entry['level_name'] ?? 'unknown'),
            'message' => $entry['message'] ?? '',
            'context' => $entry['context'] ?? [],
        ];

        // Include extra info if available
        if (isset($entry['extra']) && !empty($entry['extra'])) {
            $extra = $entry['extra'];
            $formatted['extra'] = [
                'app_id' => $extra['app_id'] ?? null,
                'env' => $extra['env'] ?? null,
                'user_id' => $extra['user_id'] ?? null,
                'ip' => $extra['ip'] ?? null,
                'url' => $extra['url'] ?? null,
                'controller' => $extra['controller'] ?? null,
                'action' => $extra['action'] ?? null,
                'route' => $extra['route'] ?? null,
                'memory_peak_mb' => $extra['memory_peak_mb'] ?? null,
                'memory_current_mb' => $extra['memory_current_mb'] ?? null,
                'request_time_ms' => $extra['request_time_ms'] ?? null,
                'process_id' => $extra['process_id'] ?? null,
                'uid' => $extra['uid'] ?? null,
            ];

            // Filter out null values
            $formatted['extra'] = array_filter($formatted['extra'], function ($v) {
                return $v !== null;
            });
        }

        return $formatted;
    }

    /**
     * Format bytes to human readable
     * 
     * @param int $bytes
     * @param int $precision
     * @return string
     */
    private function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}