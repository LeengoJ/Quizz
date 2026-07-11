<?php

declare(strict_types=1);

// Created: 2026-07-07
// API Response Helper - Standard JSON response format for all API endpoints

namespace app\components;

use Yii;
use yii\web\Response;

/**
 * API Response Helper
 * 
 * Provides standard JSON response format for all API endpoints.
 * Ensures consistent response structure across the entire platform.
 * 
 * Usage:
 *   ApiResponse::success($data, 'Quiz created successfully');
 *   ApiResponse::error('Validation failed', ['title' => 'Title is required']);
 *   ApiResponse::paginated($data, $totalCount, $page, $perPage);
 *   ApiResponse::created($data, 'Resource created');
 *   ApiResponse::noContent();
 * 
 * Standard Response Format:
 *   Success: { "success": true, "data": {...}, "message": "OK", "errors": null }
 *   Error:   { "success": false, "data": null, "message": "Error message", "errors": {...} }
 *   Paginated: { "success": true, "data": [...], "message": "OK", "errors": null, "pagination": {...} }
 */
class ApiResponse
{
    /**
     * HTTP status codes
     */
    const HTTP_OK = 200;
    const HTTP_CREATED = 201;
    const HTTP_NO_CONTENT = 204;
    const HTTP_BAD_REQUEST = 400;
    const HTTP_UNAUTHORIZED = 401;
    const HTTP_FORBIDDEN = 403;
    const HTTP_NOT_FOUND = 404;
    const HTTP_METHOD_NOT_ALLOWED = 405;
    const HTTP_CONFLICT = 409;
    const HTTP_UNPROCESSABLE_ENTITY = 422;
    const HTTP_TOO_MANY_REQUESTS = 429;
    const HTTP_INTERNAL_ERROR = 500;
    const HTTP_SERVICE_UNAVAILABLE = 503;

    /**
     * Response format constant keys
     */
    const KEY_SUCCESS = 'success';
    const KEY_DATA = 'data';
    const KEY_MESSAGE = 'message';
    const KEY_ERRORS = 'errors';
    const KEY_PAGINATION = 'pagination';

    /**
     * Send a success response
     * 
     * @param mixed $data Response data
     * @param string $message Success message
     * @param int $statusCode HTTP status code
     * @return Response
     */
    public static function success($data = null, string $message = 'OK', int $statusCode = self::HTTP_OK): Response
    {
        return self::send([
            self::KEY_SUCCESS => true,
            self::KEY_DATA => $data,
            self::KEY_MESSAGE => $message,
            self::KEY_ERRORS => null,
        ], $statusCode);
    }

    /**
     * Send an error response
     * 
     * @param string $message Error message
     * @param mixed $errors Validation errors or error details
     * @param int $statusCode HTTP status code
     * @return Response
     */
    public static function error(string $message = 'Error', $errors = null, int $statusCode = self::HTTP_BAD_REQUEST): Response
    {
        return self::send([
            self::KEY_SUCCESS => false,
            self::KEY_DATA => null,
            self::KEY_MESSAGE => $message,
            self::KEY_ERRORS => $errors,
        ], $statusCode);
    }

    /**
     * Send a paginated response
     * 
     * @param array $data List of items
     * @param int $totalCount Total number of items
     * @param int $page Current page number (1-based)
     * @param int $perPage Items per page
     * @param string $message Success message
     * @return Response
     */
    public static function paginated(
        array $data,
        int $totalCount,
        int $page = 1,
        int $perPage = 20,
        string $message = 'OK'
    ): Response {
        $totalPages = $perPage > 0 ? (int) ceil($totalCount / $perPage) : 0;

        return self::send([
            self::KEY_SUCCESS => true,
            self::KEY_DATA => $data,
            self::KEY_MESSAGE => $message,
            self::KEY_ERRORS => null,
            self::KEY_PAGINATION => [
                'total_count' => $totalCount,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => $totalPages,
                'has_previous' => $page > 1,
                'has_next' => $page < $totalPages,
                'previous_page' => $page > 1 ? $page - 1 : null,
                'next_page' => $page < $totalPages ? $page + 1 : null,
            ],
        ], self::HTTP_OK);
    }

    /**
     * Send a 201 Created response
     * 
     * @param mixed $data Created resource data
     * @param string $message Success message
     * @return Response
     */
    public static function created($data = null, string $message = 'Resource created successfully'): Response
    {
        return self::success($data, $message, self::HTTP_CREATED);
    }

    /**
     * Send a 204 No Content response
     * 
     * @return Response
     */
    public static function noContent(): Response
    {
        Yii::$app->response->statusCode = self::HTTP_NO_CONTENT;
        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->data = null;
        return Yii::$app->response;
    }

    /**
     * Send a 401 Unauthorized response
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function unauthorized(string $message = 'Unauthorized'): Response
    {
        return self::error($message, null, self::HTTP_UNAUTHORIZED);
    }

    /**
     * Send a 403 Forbidden response
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function forbidden(string $message = 'Forbidden'): Response
    {
        return self::error($message, null, self::HTTP_FORBIDDEN);
    }

    /**
     * Send a 404 Not Found response
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function notFound(string $message = 'Resource not found'): Response
    {
        return self::error($message, null, self::HTTP_NOT_FOUND);
    }

    /**
     * Send a 409 Conflict response (for optimistic lock conflicts)
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function conflict(string $message = 'Resource conflict'): Response
    {
        return self::error($message, null, self::HTTP_CONFLICT);
    }

    /**
     * Send a 422 Unprocessable Entity response (validation errors)
     * 
     * @param mixed $errors Validation errors
     * @param string $message Error message
     * @return Response
     */
    public static function validationError($errors, string $message = 'Validation failed'): Response
    {
        return self::error($message, $errors, self::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Send a 429 Too Many Requests response
     * 
     * @param string $message Error message
     * @param int $retryAfter Retry after seconds
     * @return Response
     */
    public static function tooManyRequests(string $message = 'Too many requests', int $retryAfter = 10): Response
    {
        Yii::$app->response->headers->set('Retry-After', (string) $retryAfter);
        return self::error($message, null, self::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * Send a 500 Internal Server Error response
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function internalError(string $message = 'Internal server error'): Response
    {
        return self::error($message, null, self::HTTP_INTERNAL_ERROR);
    }

    /**
     * Send a 503 Service Unavailable response
     * 
     * @param string $message Error message
     * @return Response
     */
    public static function serviceUnavailable(string $message = 'Service temporarily unavailable'): Response
    {
        return self::error($message, null, self::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * Send response with standard format
     * 
     * @param array $data Response data
     * @param int $statusCode HTTP status code
     * @return Response
     */
    private static function send(array $data, int $statusCode): Response
    {
        Yii::$app->response->statusCode = $statusCode;
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->data = $data;
        return Yii::$app->response;
    }

    /**
     * Send validation error from a model
     * 
     * @param \yii\base\Model $model
     * @param string $message
     * @return Response
     */
    public static function modelValidationError(\yii\base\Model $model, string $message = 'Validation failed'): Response
    {
        return self::validationError($model->getErrors(), $message);
    }
}