<?php
// Created: 2026-07-07
// Redis configuration for Quiz Platform

return [
    'class' => \yii\redis\Connection::class,
    'hostname' => getenv('REDIS_HOST') ?: 'localhost',
    'port' => getenv('REDIS_PORT') ?: 6379,
    'password' => getenv('REDIS_PASSWORD') ?: 'redis_password',
    'database' => 0,
    // Connection timeout in seconds
    'timeout' => 5,
    // Socket timeout in seconds
    'socketTimeout' => 5,
    // Retry interval in milliseconds
    'retryInterval' => 100,
];