-- ===========================================
-- Quiz Platform - Database Schema
-- Created: 2026-07-07
-- Database: kyna_db
-- Character Set: utf8mb4 (supports emojis, special characters)
-- ===========================================

-- Drop existing tables (for clean install)
DROP TABLE IF EXISTS `submission_answers`;
DROP TABLE IF EXISTS `submissions`;
DROP TABLE IF EXISTS `quiz_sessions`;
DROP TABLE IF EXISTS `question_options`;
DROP TABLE IF EXISTS `questions`;
DROP TABLE IF EXISTS `quizzes`;
DROP TABLE IF EXISTS `error_logs`;
DROP TABLE IF EXISTS `users`;

-- ===========================================
-- Table: users
-- Purpose: Store user information (teachers, students, admins)
-- ===========================================
CREATE TABLE `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(50) NOT NULL,
    `email` VARCHAR(100) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `full_name` VARCHAR(100) NULL,
    `role` ENUM('admin', 'teacher', 'student') NOT NULL DEFAULT 'student',
    `status` ENUM('active', 'inactive', 'banned') NOT NULL DEFAULT 'active',
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_username` (`username`),
    UNIQUE KEY `uk_email` (`email`),
    INDEX `idx_role` (`role`),
    INDEX `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='User accounts for quiz platform';

-- ===========================================
-- Table: quizzes
-- Purpose: Store quiz/test information
-- ===========================================
CREATE TABLE `quizzes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT NULL,
    `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 1800 COMMENT 'Time limit in seconds (default 30 min)',
    `pass_score` DECIMAL(5,2) NOT NULL DEFAULT 50.00 COMMENT 'Minimum score to pass (percentage)',
    `max_attempts` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Maximum attempts allowed per student',
    `shuffle_questions` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Whether to shuffle questions',
    `shuffle_options` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Whether to shuffle answer options',
    `show_result_immediately` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Show score after submission',
    `show_correct_answers` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Show correct answers after quiz ends',
    `status` ENUM('draft', 'published', 'archived') NOT NULL DEFAULT 'draft',
    `created_by` INT UNSIGNED NOT NULL COMMENT 'User ID of creator (teacher)',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at` DATETIME NULL COMMENT 'Soft delete timestamp',
    PRIMARY KEY (`id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_created_by` (`created_by`),
    INDEX `idx_created_at` (`created_at`),
    CONSTRAINT `fk_quizzes_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Quiz/test definitions';

-- ===========================================
-- Table: questions
-- Purpose: Store quiz questions
-- ===========================================
CREATE TABLE `questions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `quiz_id` INT UNSIGNED NOT NULL,
    `question_text` TEXT NOT NULL,
    `question_type` ENUM('single_choice', 'multiple_choice', 'true_false') NOT NULL DEFAULT 'single_choice',
    `points` DECIMAL(5,2) NOT NULL DEFAULT 1.00 COMMENT 'Points for this question',
    `order_index` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Order position in quiz',
    `explanation` TEXT NULL COMMENT 'Explanation shown after quiz ends',
    `image_url` VARCHAR(255) NULL COMMENT 'Optional image for question',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_quiz_id` (`quiz_id`),
    INDEX `idx_order` (`quiz_id`, `order_index`),
    INDEX `idx_type` (`question_type`),
    CONSTRAINT `fk_questions_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Quiz questions';

-- ===========================================
-- Table: question_options
-- Purpose: Store answer options for each question
-- ===========================================
CREATE TABLE `question_options` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `question_id` INT UNSIGNED NOT NULL,
    `option_text` TEXT NOT NULL,
    `is_correct` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Whether this option is correct',
    `order_index` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Order position',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_question_id` (`question_id`),
    INDEX `idx_correct` (`question_id`, `is_correct`),
    CONSTRAINT `fk_options_question` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Answer options for questions';

-- ===========================================
-- Table: quiz_sessions
-- Purpose: Store quiz session instances (when teacher creates a session)
-- ===========================================
CREATE TABLE `quiz_sessions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `quiz_id` INT UNSIGNED NOT NULL,
    `token` VARCHAR(32) NOT NULL COMMENT 'Unique token for students to join',
    `status` ENUM('waiting', 'active', 'ended', 'cancelled') NOT NULL DEFAULT 'waiting',
    `started_at` DATETIME NULL COMMENT 'When quiz timer started',
    `ended_at` DATETIME NULL COMMENT 'When quiz timer ended',
    `scheduled_start` DATETIME NULL COMMENT 'Scheduled start time',
    `created_by` INT UNSIGNED NOT NULL COMMENT 'Teacher who created session',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_token` (`token`),
    INDEX `idx_quiz_id` (`quiz_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_created_by` (`created_by`),
    CONSTRAINT `fk_sessions_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_sessions_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Quiz session instances';

-- ===========================================
-- Table: submissions
-- Purpose: Store student submissions
-- Note: version column for optimistic locking (concurrency handling)
-- ===========================================
CREATE TABLE `submissions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `status` ENUM('in_progress', 'submitted', 'graded', 'timeout') NOT NULL DEFAULT 'in_progress',
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When student started quiz',
    `submitted_at` DATETIME NULL COMMENT 'When student submitted',
    `graded_at` DATETIME NULL COMMENT 'When grading completed',
    `time_taken_seconds` INT UNSIGNED NULL COMMENT 'Time taken to complete',
    `score` DECIMAL(5,2) NULL COMMENT 'Final score (percentage)',
    `total_points` DECIMAL(7,2) NULL COMMENT 'Total points earned',
    `max_points` DECIMAL(7,2) NULL COMMENT 'Maximum possible points',
    `correct_count` INT UNSIGNED NULL COMMENT 'Number of correct answers',
    `total_questions` INT UNSIGNED NULL COMMENT 'Total questions',
    `version` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Optimistic lock version',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_session_user` (`session_id`, `user_id`) COMMENT 'One submission per user per session',
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_score` (`score`),
    CONSTRAINT `fk_submissions_session` FOREIGN KEY (`session_id`) REFERENCES `quiz_sessions` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_submissions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Student submissions';

-- ===========================================
-- Table: submission_answers
-- Purpose: Store individual answers for each submission
-- ===========================================
CREATE TABLE `submission_answers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `submission_id` INT UNSIGNED NOT NULL,
    `question_id` INT UNSIGNED NOT NULL,
    `selected_options` JSON NULL COMMENT 'Array of selected option IDs',
    `is_correct` TINYINT(1) NULL COMMENT 'Whether answer is correct',
    `points_earned` DECIMAL(5,2) NULL COMMENT 'Points earned for this answer',
    `answered_at` DATETIME NULL COMMENT 'When answer was saved',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_submission_question` (`submission_id`, `question_id`),
    INDEX `idx_question_id` (`question_id`),
    INDEX `idx_correct` (`is_correct`),
    CONSTRAINT `fk_answers_submission` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_answers_question` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Individual submission answers';

-- ===========================================
-- Table: error_logs
-- Purpose: System error logging for debugging
-- ===========================================
CREATE TABLE `error_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `level` ENUM('debug', 'info', 'warning', 'error', 'critical') NOT NULL DEFAULT 'error',
    `category` VARCHAR(50) NOT NULL COMMENT 'Log category (quiz, submission, websocket, etc.)',
    `message` TEXT NOT NULL,
    `context` JSON NULL COMMENT 'Additional context data',
    `stack_trace` TEXT NULL COMMENT 'Stack trace for errors',
    `user_id` INT UNSIGNED NULL COMMENT 'User involved in error',
    `session_id` INT UNSIGNED NULL COMMENT 'Session involved in error',
    `submission_id` INT UNSIGNED NULL COMMENT 'Submission involved in error',
    `ip_address` VARCHAR(45) NULL,
    `request_url` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_level` (`level`),
    INDEX `idx_category` (`category`),
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_session_id` (`session_id`),
    INDEX `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='System error logs';

-- ===========================================
-- Seed Data: Default admin user
-- ===========================================
INSERT INTO `users` (`username`, `email`, `password_hash`, `full_name`, `role`, `status`) VALUES
('admin', 'admin@kyna.edu', '$2y$13$AdminPlaceholderHashNeedsToBeReplaced', 'System Admin', 'admin', 'active');

-- ===========================================
-- Create Views for Statistics
-- ===========================================

-- View: Quiz statistics summary
CREATE OR REPLACE VIEW `v_quiz_statistics` AS
SELECT 
    q.id AS quiz_id,
    q.title,
    COUNT(DISTINCT s.id) AS total_submissions,
    COUNT(DISTINCT s.user_id) AS unique_students,
    AVG(s.score) AS avg_score,
    MIN(s.score) AS min_score,
    MAX(s.score) AS max_score,
    AVG(s.time_taken_seconds) AS avg_time_seconds,
    SUM(CASE WHEN s.score >= q.pass_score THEN 1 ELSE 0 END) AS passed_count
FROM quizzes q
LEFT JOIN quiz_sessions qs ON q.id = qs.quiz_id
LEFT JOIN submissions s ON qs.id = s.session_id AND s.status = 'graded'
GROUP BY q.id;

-- View: Question statistics (correct rate)
CREATE OR REPLACE VIEW `v_question_statistics` AS
SELECT 
    q.id AS question_id,
    q.quiz_id,
    q.question_text,
    q.question_type,
    COUNT(sa.id) AS total_answers,
    SUM(sa.is_correct) AS correct_answers,
    ROUND(SUM(sa.is_correct) / COUNT(sa.id) * 100, 2) AS correct_rate
FROM questions q
LEFT JOIN submission_answers sa ON q.id = sa.question_id
GROUP BY q.id;

-- ===========================================
-- End of Schema
-- ===========================================