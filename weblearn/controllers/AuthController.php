<?php

declare(strict_types=1);

// Created: 2026-07-07
// Authentication Controller - Login, Register, Token management

namespace app\controllers;

use Yii;
use yii\rest\Controller;
use app\models\User;
use app\models\ErrorLog;
use app\components\ApiResponse;
use app\components\JwtHelper;
use app\filters\AuthFilter;
use yii\filters\VerbFilter;

/**
 * Authentication Controller
 * 
 * Handles user registration, login, and token management.
 * Uses JWT (JSON Web Tokens) for stateless authentication.
 * 
 * Endpoints:
 *   POST /auth/register      - Register new user account
 *   POST /auth/login         - Login and receive JWT token
 *   POST /auth/logout        - Logout (client-side token removal)
 *   GET  /auth/me            - Get current user info (requires auth)
 * 
 * Note: Logout is stateless - client should discard the token.
 * For server-side token revocation, see Phase 5 (Redis blacklist).
 */
class AuthController extends Controller
{
    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'register' => ['POST'],
                    'login'    => ['POST'],
                    'logout'   => ['POST'],
                    'me'       => ['GET'],
                ],
            ],
            'auth' => [
                'class' => AuthFilter::class,
                'only' => ['me'],
            ],
        ];
    }

    /**
     * Register a new user account
     * 
     * POST /auth/register
     * 
     * POST body:
     *   username   - Required. Unique username
     *   email      - Required. Unique email address
     *   password   - Required. Min 6 characters
     *   full_name  - Optional. Display name
     * 
     * @return \yii\web\Response
     */
    public function actionRegister(): \yii\web\Response
    {
        $body = Yii::$app->request->bodyParams;

        $username = trim($body['username'] ?? '');
        $email = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';

        // Manual validation for early exit (before DB operations)
        if (empty($username) || strlen($username) < 3 || strlen($username) > 50) {
            return ApiResponse::validationError(['username' => ['Username must be 3-50 characters']]);
        }
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::validationError(['email' => ['Valid email is required']]);
        }
        if (empty($password) || strlen($password) < 6) {
            return ApiResponse::validationError(['password' => ['Password must be at least 6 characters']]);
        }

        // Check unique username/email across ALL users (including inactive)
        if (User::find()->where(['username' => $username])->exists()) {
            return ApiResponse::validationError(['username' => ['Username already taken']]);
        }
        if (User::find()->where(['email' => $email])->exists()) {
            return ApiResponse::validationError(['email' => ['Email already registered']]);
        }

        // Create user
        $user = new User();
        $user->username = $username;
        $user->email = $email;
        $user->full_name = trim($body['full_name'] ?? '');
        $user->role = User::ROLE_STUDENT;
        $user->status = User::STATUS_ACTIVE;
        $user->setPassword($password);

        if (!$user->save()) {
            return ApiResponse::modelValidationError($user, 'Registration failed');
        }

        $token = JwtHelper::generateToken((int) $user->id, $user->role);

        ErrorLog::info(ErrorLog::CATEGORY_AUTH, 'User registered', [
            'user_id' => $user->id,
        ]);

        return ApiResponse::created([
            'token' => $token,
            'user' => $this->formatUser($user),
        ], 'Registration successful');
    }

    /**
     * Login with username/email and password
     * 
     * POST /auth/login
     * 
     * Accepts either username or email in the 'username' field.
     * Uses uniform error message to prevent username enumeration.
     * 
     * @return \yii\web\Response
     */
    public function actionLogin(): \yii\web\Response
    {
        $body = Yii::$app->request->bodyParams;
        $username = trim($body['username'] ?? '');
        $password = $body['password'] ?? '';

        if (empty($username)) {
            return ApiResponse::validationError(['username' => ['Username or email is required']]);
        }
        if (empty($password)) {
            return ApiResponse::validationError(['password' => ['Password is required']]);
        }

        // Find active user by username or email
        $user = User::findByUsername($username);
        if ($user === null) {
            $user = User::findByEmail($username);
        }

        if ($user === null) {
            return ApiResponse::unauthorized('Invalid username/email or password');
        }

        if (!$user->validatePassword($password)) {
            return ApiResponse::unauthorized('Invalid username/email or password');
        }

        $user->updateLastLogin();

        $token = JwtHelper::generateToken((int) $user->id, $user->role);

        ErrorLog::info(ErrorLog::CATEGORY_AUTH, 'User logged in', [
            'user_id' => $user->id,
        ]);

        return ApiResponse::success([
            'token' => $token,
            'user' => $this->formatUser($user),
        ], 'Login successful');
    }

    /**
     * Logout
     * 
     * POST /auth/logout
     * 
     * Since this uses stateless JWT authentication, logout is handled
     * client-side by discarding the token. This endpoint exists for
     * API completeness and can be extended with Redis blacklist in Phase 5.
     * 
     * For server-side token revocation, token ID (jti) can be blacklisted
     * in Redis and checked in AuthFilter.
     * 
     * @return \yii\web\Response
     */
    public function actionLogout(): \yii\web\Response
    {
        // Stateless: token remains valid until expiry
        // In Phase 5, this endpoint should add token's jti to Redis blacklist
        return ApiResponse::success(null, 'Logged out successfully. Discard your token.');
    }

    /**
     * Get current user info
     * 
     * GET /auth/me
     * 
     * Requires valid JWT token (protected by AuthFilter).
     * Uses Yii::$app->user->identity set by AuthFilter (no double JWT parse).
     * 
     * @return \yii\web\Response
     */
    public function actionMe(): \yii\web\Response
    {
        $user = Yii::$app->user->identity;

        if ($user === null) {
            return ApiResponse::unauthorized('Not authenticated');
        }

        return ApiResponse::success($this->formatUser($user));
    }

    // ==========================================
    // Private Helpers
    // ==========================================

    /**
     * Format user for API response
     * Never expose password_hash or sensitive fields
     */
    private function formatUser(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'email' => $user->email,
            'full_name' => $user->full_name,
            'role' => $user->role,
            'status' => $user->status,
            'created_at' => $user->created_at,
        ];
    }
}