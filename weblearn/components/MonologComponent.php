<?php

declare(strict_types=1);

// Created: 2026-07-07
// Monolog Component - Structured logging with multiple channels
// Supports quiz, submission, websocket, and error channels with StreamHandler,
// RedisHandler for critical errors, and FirePHPHandler for development debugging.

namespace app\components;

use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RedisHandler;
use Monolog\Handler\FirePHPHandler;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use app\log\QuizProcessor;
use Monolog\Processor\IntrospectionProcessor;
use Monolog\Processor\WebProcessor;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Processor\MemoryPeakUsageProcessor;
use Monolog\Processor\ProcessIdProcessor;
use Monolog\Processor\UidProcessor;

/**
 * Monolog Component
 * 
 * Provides structured logging with multiple channels for the quiz platform.
 * Integrates with Yii2 as an application component for easy access.
 * 
 * Usage:
 *   Yii::$app->monolog->quiz()->info('Quiz created', ['quiz_id' => 123]);
 *   Yii::$app->monolog->submission()->error('Submit failed', ['user_id' => 45]);
 *   Yii::$app->monolog->error()->critical('System error', ['exception' => $e]);
 * 
 * Static convenience methods:
 *   MonologComponent::quiz()->info('Message');
 *   MonologComponent::error()->warning('Something wrong');
 * 
 * Channels:
 *   - 'quiz'       : Quiz CRUD, publish, archive operations
 *   - 'submission' : Submission flow, scoring, queue operations
 *   - 'websocket'  : WebSocket connections, timer events, reconnections
 *   - 'error'      : System errors, exceptions, critical failures
 * 
 * Log Files (StreamHandler):
 *   runtime/logs/quiz-{date}.log
 *   runtime/logs/submission-{date}.log
 *   runtime/logs/websocket-{date}.log
 *   runtime/logs/error-{date}.log
 * 
 * Processors:
 *   - UidProcessor         : Unique log entry ID
 *   - ProcessIdProcessor   : PHP process ID
 *   - MemoryPeakUsageProcessor : Peak memory usage (debug only)
 *   - WebProcessor         : HTTP request data (URL, IP, method)
 *   - QuizProcessor        : Quiz platform context (quiz_id, session_id, etc.)
 *   - IntrospectionProcessor : File/line/class info
 *   - PsrLogMessageProcessor  : Interpolate PSR-3 placeholders
 *   - Custom Yii2 context  : app_id, env, user_id
 * 
 * RedisHandler: Critical errors stored in Redis list 'log:critical'
 * FirePHPHandler: Development logging (only in debug mode)
 */
class MonologComponent extends Component
{
    /**
     * Available channel names
     */
    const CHANNEL_QUIZ = 'quiz';
    const CHANNEL_SUBMISSION = 'submission';
    const CHANNEL_WEBSOCKET = 'websocket';
    const CHANNEL_ERROR = 'error';

    /**
     * All defined channel names
     */
    const CHANNELS = [
        self::CHANNEL_QUIZ,
        self::CHANNEL_SUBMISSION,
        self::CHANNEL_WEBSOCKET,
        self::CHANNEL_ERROR,
    ];

    /**
     * Log level mapping for Yii2 integration
     */
    const LEVEL_TRACE = 100;
    const LEVEL_DEBUG = 200;
    const LEVEL_INFO = 300;
    const LEVEL_WARNING = 400;
    const LEVEL_ERROR = 500;
    const LEVEL_CRITICAL = 600;

    /**
     * @var string Path to logs directory (relative to @app/runtime)
     */
    public string $logPath = '@runtime/logs';

    /**
     * @var int Log level for file handlers (default: DEBUG = 200)
     */
    public int $fileLogLevel = Logger::DEBUG;

    /**
     * @var int Log level for Redis critical handler (default: CRITICAL = 600)
     */
    public int $redisLogLevel = Logger::CRITICAL;

    /**
     * @var int Log level for FirePHP (default: DEBUG = 200, only used in debug mode)
     */
    public int $firephpLogLevel = Logger::DEBUG;

    /**
     * @var string Redis list key for critical errors
     */
    public string $redisListKey = 'log:critical';

    /**
     * @var int Max log files to keep (0 = unlimited)
     */
    public int $maxLogFiles = 30;

    /**
     * @var bool Whether to use JSON format for log files
     */
    public bool $useJsonFormat = true;

    /**
     * @var Logger[] Array of Monolog Logger instances per channel
     */
    private array $_loggers = [];

    /**
     * Initialize the component
     */
    public function init(): void
    {
        parent::init();
        $this->logPath = Yii::getAlias($this->logPath);
        $this->ensureLogDirectory();
    }

    /**
     * Ensure log directory exists
     */
    private function ensureLogDirectory(): void
    {
        $dir = Yii::getAlias('@runtime/logs');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    /**
     * Get logger for a specific channel
     * 
     * @param string $channel Channel name (quiz, submission, websocket, error)
     * @return Logger
     * @throws InvalidConfigException
     */
    public function getLogger(string $channel): Logger
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new InvalidConfigException("Unknown log channel: {$channel}");
        }

        if (!isset($this->_loggers[$channel])) {
            $this->_loggers[$channel] = $this->createLogger($channel);
        }

        return $this->_loggers[$channel];
    }

    /**
     * Create a Monolog Logger instance for the given channel
     * 
     * @param string $channel Channel name
     * @return Logger
     */
    private function createLogger(string $channel): Logger
    {
        $logger = new Logger($channel);

        // ==================== PROCESSORS ====================
        // Processors are executed in LIFO order (last pushed, first executed)

        // 1. UidProcessor: Add unique log entry ID for tracing
        $logger->pushProcessor(new UidProcessor(32));

        // 2. ProcessIdProcessor: Add PHP process ID
        $logger->pushProcessor(new ProcessIdProcessor());

        // 3. MemoryPeakUsageProcessor: Add peak memory usage (debug only)
        if (YII_DEBUG) {
            $logger->pushProcessor(new MemoryPeakUsageProcessor(true, true));
        }

        // 4. WebProcessor: Add HTTP request data (URL, IP, method, referrer, user agent)
        try {
            if (Yii::$app && Yii::$app->request) {
                $logger->pushProcessor(new WebProcessor());
            }
        } catch (\Throwable $e) {
            // Not running in web context (e.g., console command)
        }

        // 5. QuizProcessor: Add quiz platform-specific context
        $logger->pushProcessor(new QuizProcessor());

        // 6. IntrospectionProcessor: Add file/line/class info
        $logger->pushProcessor(new IntrospectionProcessor($this->fileLogLevel, [], 2));

        // 7. PsrLogMessageProcessor: Interpolate PSR-3 style placeholders
        $logger->pushProcessor(new PsrLogMessageProcessor());

        // 8. Custom Yii2 context processor (adds app_id, env, user_id)
        $logger->pushProcessor(function ($record) {
            $record['extra']['app_id'] = Yii::$app->id ?? 'unknown';
            $record['extra']['env'] = YII_ENV ?? 'prod';
            if (Yii::$app->has('user') && !Yii::$app->user->isGuest) {
                $record['extra']['user_id'] = Yii::$app->user->id;
            }
            return $record;
        });

        // ==================== HANDLERS ====================

        // 1. StreamHandler: Log to daily files
        $logger->pushHandler($this->createStreamHandler($channel));

        // 2. RedisHandler: Critical errors stored in Redis
        if ($channel === self::CHANNEL_ERROR) {
            $redisHandler = $this->createRedisHandler();
            if ($redisHandler !== null) {
                $logger->pushHandler($redisHandler);
            }
        }

        // 3. FirePHPHandler: Development debugging
        if (YII_DEBUG) {
            $firephpHandler = $this->createFirePHPHandler();
            if ($firephpHandler !== null) {
                $logger->pushHandler($firephpHandler);
            }
        }

        return $logger;
    }

    /**
     * Create StreamHandler for file logging
     * 
     * @param string $channel Channel name
     * @return StreamHandler
     */
    private function createStreamHandler(string $channel): StreamHandler
    {
        $date = date('Y-m-d');
        $logFile = "{$this->logPath}/{$channel}-{$date}.log";
        
        $handler = new StreamHandler($logFile, $this->fileLogLevel);

        if ($this->useJsonFormat) {
            $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true);
            $handler->setFormatter($formatter);
        } else {
            $formatter = new LineFormatter(
                "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
                'Y-m-d H:i:s.u',
                true,
                true
            );
            $handler->setFormatter($formatter);
        }

        return $handler;
    }

    /**
     * Create RedisHandler for critical errors
     * 
     * @return RedisHandler|null
     */
    private function createRedisHandler(): ?RedisHandler
    {
        try {
            if (Yii::$app->has('redis') && Yii::$app->redis instanceof \yii\redis\Connection) {
                $redisClient = Yii::$app->redis;
                $monologRedis = new RedisHandler(
                    $redisClient,
                    $this->redisListKey,
                    $this->redisLogLevel
                );
                $monologRedis->setFormatter(new JsonFormatter());
                return $monologRedis;
            }
        } catch (\Throwable $e) {
            // Redis not available, skip RedisHandler
        }
        return null;
    }

    /**
     * Create FirePHPHandler for development
     * 
     * @return FirePHPHandler|null
     */
    private function createFirePHPHandler(): ?FirePHPHandler
    {
        try {
            $handler = new FirePHPHandler($this->firephpLogLevel);
            return $handler;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Magic call to get logger via method name
     * Example: $component->quiz()->info('...')
     * 
     * @param string $name Channel name
     * @param array $arguments Not used
     * @return Logger
     */
    public function __call($name, $arguments)
    {
        if (in_array($name, self::CHANNELS, true)) {
            return $this->getLogger($name);
        }
        return parent::__call($name, $arguments);
    }

    /**
     * Get quiz channel logger
     * 
     * @return Logger
     */
    public function getQuizLogger(): Logger
    {
        return $this->getLogger(self::CHANNEL_QUIZ);
    }

    /**
     * Get submission channel logger
     * 
     * @return Logger
     */
    public function getSubmissionLogger(): Logger
    {
        return $this->getLogger(self::CHANNEL_SUBMISSION);
    }

    /**
     * Get websocket channel logger
     * 
     * @return Logger
     */
    public function getWebsocketLogger(): Logger
    {
        return $this->getLogger(self::CHANNEL_WEBSOCKET);
    }

    /**
     * Get error channel logger
     * 
     * @return Logger
     */
    public function getErrorLogger(): Logger
    {
        return $this->getLogger(self::CHANNEL_ERROR);
    }

    /**
     * Static convenience methods for quick access
     * 
     * Usage: MonologComponent::quiz()->info('...')
     * 
     * @param string $method Channel name
     * @param array $args
     * @return Logger|null
     */
    public static function __callStatic($method, $args)
    {
        if (in_array($method, self::CHANNELS, true)) {
            try {
                if (Yii::$app && Yii::$app->has('monolog')) {
                    /** @var MonologComponent $monolog */
                    $monolog = Yii::$app->get('monolog');
                    return $monolog->getLogger($method);
                }
            } catch (\Throwable $e) {
                // Fallback silently
            }
        }
        return null;
    }

    /**
     * Quick log method for ErrorLog model integration
     * Logs to both Monolog and ErrorLog model
     * 
     * @param string $channel Channel name
     * @param string $level Log level (info, warning, error, critical)
     * @param string $message Log message
     * @param array $context Additional context data
     */
    public static function log(string $channel, string $level, string $message, array $context = []): void
    {
        try {
            // Log to Monolog
            if (Yii::$app && Yii::$app->has('monolog')) {
                /** @var MonologComponent $monolog */
                $monolog = Yii::$app->get('monolog');
                $logger = $monolog->getLogger($channel);
                
                switch (strtolower($level)) {
                    case 'debug':
                        $logger->debug($message, $context);
                        break;
                    case 'info':
                        $logger->info($message, $context);
                        break;
                    case 'notice':
                        $logger->notice($message, $context);
                        break;
                    case 'warning':
                        $logger->warning($message, $context);
                        break;
                    case 'error':
                        $logger->error($message, $context);
                        break;
                    case 'critical':
                        $logger->critical($message, $context);
                        break;
                    case 'alert':
                        $logger->alert($message, $context);
                        break;
                    case 'emergency':
                        $logger->emergency($message, $context);
                        break;
                    default:
                        $logger->info($message, $context);
                }
            }

            // Also log to ErrorLog model for persistence
            if (class_exists('\app\models\ErrorLog')) {
                \app\models\ErrorLog::log(
                    $channel,
                    $level,
                    $message,
                    $context
                );
            }
        } catch (\Throwable $e) {
            // Silently fail - logging should never break the application
            error_log("MonologComponent::log failed: " . $e->getMessage());
        }
    }

    /**
     * Clean up old log files
     * Removes files older than $maxLogFiles days
     * 
     * @return int Number of files removed
     */
    public function cleanupOldLogs(): int
    {
        $removed = 0;
        if ($this->maxLogFiles <= 0) {
            return 0;
        }

        $cutoff = time() - ($this->maxLogFiles * 86400);
        
        try {
            $files = glob("{$this->logPath}/*.log");
            foreach ($files as $file) {
                if (filemtime($file) < $cutoff) {
                    @unlink($file);
                    $removed++;
                }
            }
        } catch (\Throwable $e) {
            $this->getErrorLogger()->warning('Failed to cleanup old logs', [
                'error' => $e->getMessage(),
            ]);
        }

        return $removed;
    }

    /**
     * Get log file paths for all channels
     * 
     * @return array Channel => file path mapping
     */
    public function getLogFiles(): array
    {
        $files = [];
        $date = date('Y-m-d');
        foreach (self::CHANNELS as $channel) {
            $path = "{$this->logPath}/{$channel}-{$date}.log";
            $files[$channel] = [
                'path' => $path,
                'exists' => file_exists($path),
                'size' => file_exists($path) ? filesize($path) : 0,
                'modified' => file_exists($path) ? filemtime($path) : null,
            ];
        }
        return $files;
    }

    /**
     * Get all active loggers
     * 
     * @return array<string, Logger>
     */
    public function getLoggers(): array
    {
        return $this->_loggers;
    }
}