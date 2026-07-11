<?php

declare(strict_types=1);

// Created: 2026-07-07
// AuthFilter - JWT Authentication filter for Yii2 REST API

namespace app\filters;

use Yii;
use yii\base\ActionFilter;
use app\components\JwtHelper;
use app\components\ApiResponse;
use app\models\User;
use app\models\ErrorLog;

/**
 * AuthFilter
 * 
 * JWT-based authentication filter for REST API controllers.
 * Validates Bearer token from Authorization header before action execution.
 * Supports optional auth (allow guest) and role-based access.
 * 
 * Usage in controller behaviors():
 * ```php
 * public function behaviors(): array
 * {
 *     return [
 *         'auth' => [
 *             'class' => AuthFilter::class,
 *             'except' => ['login', 'register'], // Skip for public endpoints
 *         ],
 *     ];
 * }
 * ```
 * 
 * For role-based access:
 * ```php
 * 'auth' => [
 *     'class' => AuthFilter::class,
 *     'roles' => ['admin', 'teacher'], // Only these roles can access
 * ],
 * ```
 */
class AuthFilter extends ActionFilter
{
    /**
     * Required user roles to access the action.
     * Empty array = any authenticated user.
     * 
     * @var string[]
     */
    public array $roles = [];

    /**
     * Whether authentication is optional.
     * If true, sets user info if token is valid, but allows guest requests.
     * 
     * @var bool
     */
    public bool $optional = false;

    /**
     * {@inheritdoc}
     */
    public function beforeAction($action): bool
    {
        $token = JwtHelper::extractBearerToken();

        // No token provided
        if ($token === null) {
            if ($this->optional) {
                // Allow guest access
                return parent::beforeAction($action);
            }

            // Use ApiResponse for consistent format (in case format changes later)
            ApiResponse::unauthorized('Authentication required');
            return false;
        }

        // Validate token
        $payload = JwtHelper::validateToken($token);
        if ($payload === null) {
            ApiResponse::unauthorized('Invalid or expired token');
            return false;
        }

        // Set user identity for Yii2's Yii::$app->user
        $user = User::findOne((int) $payload->sub);
        if ($user === null || !$user->isActive()) {
            ErrorLog::warning(ErrorLog::CATEGORY_AUTH, 'Token valid but user not found or inactive', [
                'user_id' => $payload->sub ?? null,
            ]);
            ApiResponse::unauthorized('User not found or inactive');
            return false;
        }

        Yii::$app->user->setIdentity($user);

        // Check role-based access
        if (!empty($this->roles) && !in_array($user->role, $this->roles, true)) {
            ApiResponse::forbidden('Insufficient permissions');
            return false;
        }

        return parent::beforeAction($action);
    }
}