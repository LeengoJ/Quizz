<?php

declare(strict_types=1);

// Created: 2026-07-07
// JWT Helper - Token generation and validation for authentication

namespace app\components;

use Yii;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;

/**
 * JWT Helper
 * 
 * Handles JSON Web Token creation and validation for API authentication.
 * Uses firebase/php-jwt library.
 * 
 * Usage:
 *   JwtHelper::generateToken($userId, $role);     // Create token
 *   JwtHelper::validateToken($tokenString);         // Validate + decode
 *   JwtHelper::getUserFromToken();                  // Get user from current request
 */
class JwtHelper
{
    /**
     * Secret key for signing tokens
     * Must be configured via JWT_SECRET environment variable.
     * @throws \RuntimeException if JWT_SECRET is not set
     */
    private static function getSecret(): string
    {
        $secret = getenv('JWT_SECRET');
        if (empty($secret)) {
            throw new \RuntimeException('JWT_SECRET environment variable is not configured');
        }
        return $secret;
    }

    /**
     * Token expiry duration in seconds (default: 24 hours)
     */
    private static function getExpiry(): int
    {
        return (int) (getenv('JWT_EXPIRY') ?: 86400);
    }

    /**
     * Generate JWT token for a user
     * 
     * @param int $userId User ID
     * @param string $role User role (admin, teacher, student)
     * @param array $extra Additional claims to include
     * @return string JWT token string
     */
    public static function generateToken(int $userId, string $role, array $extra = []): string
    {
        $now = time();
        $payload = array_merge([
            'iss' => 'kyna-quiz-platform',
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + self::getExpiry(),
            'role' => $role,
            'jti' => bin2hex(random_bytes(16)), // Unique token ID
        ], $extra);

        return JWT::encode($payload, self::getSecret(), 'HS256');
    }

    /**
     * Validate and decode a JWT token
     * 
     * @param string $token JWT token string
     * @return object|null Decoded payload, or null if invalid/expired
     */
    public static function validateToken(string $token): ?object
    {
        try {
            return JWT::decode($token, new Key(self::getSecret(), 'HS256'));
        } catch (ExpiredException $e) {
            Yii::warning('JWT token expired', __METHOD__);
            return null;
        } catch (SignatureInvalidException $e) {
            Yii::warning('JWT signature invalid', __METHOD__);
            return null;
        } catch (\Throwable $e) {
            Yii::warning('JWT validation failed: ' . $e->getMessage(), __METHOD__);
            return null;
        }
    }

    /**
     * Get user ID from a token string
     * 
     * @param string $token JWT token string
     * @return int|null User ID, or null if invalid
     */
    public static function getUserId(string $token): ?int
    {
        $payload = self::validateToken($token);
        if ($payload === null || !isset($payload->sub)) {
            return null;
        }
        return (int) $payload->sub;
    }

    /**
     * Extract bearer token from Authorization header
     * 
     * @return string|null Token string, or null if not present
     */
    public static function extractBearerToken(): ?string
    {
        $authHeader = Yii::$app->request->headers->get('Authorization');
        if ($authHeader === null) {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Check if current request has a valid token and return user ID
     * 
     * @return int|null User ID if authenticated, null if not
     */
    public static function getAuthenticatedUserId(): ?int
    {
        $token = self::extractBearerToken();
        if ($token === null) {
            return null;
        }

        $payload = self::validateToken($token);
        if ($payload === null || !isset($payload->sub)) {
            return null;
        }

        return (int) $payload->sub;
    }

    /**
     * Get the decoded payload from current request
     * 
     * @return object|null Payload object, or null if not authenticated
     */
    public static function getPayload(): ?object
    {
        $token = self::extractBearerToken();
        if ($token === null) {
            return null;
        }

        return self::validateToken($token);
    }
}