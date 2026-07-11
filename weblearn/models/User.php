<?php

declare(strict_types=1);

// Created: 2026-07-07
// User model for Quiz Platform

namespace app\models;

use Yii;
use yii\base\NotSupportedException;
use yii\web\IdentityInterface;

/**
 * User model - Active Record for `users` table
 *
 * @property int $id
 * @property string $username
 * @property string $email
 * @property string $password_hash
 * @property string|null $full_name
 * @property string $role (admin, teacher, student)
 * @property string $status (active, inactive, banned)
 * @property string|null $last_login_at
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Quiz[] $quizzes Quizzes created by this user (teacher)
 * @property QuizSession[] $sessions Sessions created by this user (teacher)
 * @property Submission[] $submissions Submissions by this user (student)
 */
class User extends \yii\db\ActiveRecord implements IdentityInterface
{
    // Role constants
    const ROLE_ADMIN = 'admin';
    const ROLE_TEACHER = 'teacher';
    const ROLE_STUDENT = 'student';

    // Status constants
    const STATUS_ACTIVE = 'active';
    const STATUS_INACTIVE = 'inactive';
    const STATUS_BANNED = 'banned';

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return 'users';
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'timestamp' => [
                'class' => \yii\behaviors\TimestampBehavior::class,
                'value' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['username', 'email', 'password_hash', 'role'], 'required'],
            [['username'], 'string', 'max' => 50],
            [['email'], 'string', 'max' => 100],
            [['email'], 'email'],
            [['full_name'], 'string', 'max' => 100],
            [['role'], 'in', 'range' => [self::ROLE_ADMIN, self::ROLE_TEACHER, self::ROLE_STUDENT]],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_INACTIVE, self::STATUS_BANNED]],
            [['username', 'email'], 'unique'],
            [['password_hash'], 'string', 'min' => 60],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'username' => 'Username',
            'email' => 'Email',
            'password_hash' => 'Password Hash',
            'full_name' => 'Full Name',
            'role' => 'Role',
            'status' => 'Status',
            'last_login_at' => 'Last Login',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    // ==========================================
    // IdentityInterface Implementation
    // ==========================================

    /**
     * {@inheritdoc}
     */
    public static function findIdentity($id): ?IdentityInterface
    {
        return static::findOne(['id' => $id, 'status' => self::STATUS_ACTIVE]);
    }

    /**
     * {@inheritdoc}
     */
    public static function findIdentityByAccessToken($token, $type = null): ?IdentityInterface
    {
        // This method is for token-based authentication (JWT)
        // Will be implemented in AuthController with JWT validation
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function getId(): int|string|null
    {
        return $this->id;
    }

    /**
     * {@inheritdoc}
     */
    public function getAuthKey(): ?string
    {
        // Not used for JWT-based authentication
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function validateAuthKey($authKey): bool
    {
        // Not used for JWT-based authentication
        return false;
    }

    // ==========================================
    // Password Methods
    // ==========================================

    /**
     * Generates password hash from password
     */
    public function setPassword(string $password): void
    {
        $this->password_hash = Yii::$app->security->generatePasswordHash($password);
    }

    /**
     * Validates password
     */
    public function validatePassword(string $password): bool
    {
        return Yii::$app->security->validatePassword($password, $this->password_hash);
    }

    // ==========================================
    // Relations
    // ==========================================

    /**
     * Gets quizzes created by this user (teacher)
     */
    public function getQuizzes(): \yii\db\ActiveQuery
    {
        return $this->hasMany(Quiz::class, ['created_by' => 'id']);
    }

    /**
     * Gets sessions created by this user (teacher)
     */
    public function getSessions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(QuizSession::class, ['created_by' => 'id']);
    }

    /**
     * Gets submissions by this user (student)
     */
    public function getSubmissions(): \yii\db\ActiveQuery
    {
        return $this->hasMany(Submission::class, ['user_id' => 'id']);
    }

    // ==========================================
    // Helper Methods
    // ==========================================

    /**
     * Check if user is admin
     */
    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    /**
     * Check if user is teacher
     */
    public function isTeacher(): bool
    {
        return $this->role === self::ROLE_TEACHER;
    }

    /**
     * Check if user is student
     */
    public function isStudent(): bool
    {
        return $this->role === self::ROLE_STUDENT;
    }

    /**
     * Check if user is active
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Find user by username
     */
    public static function findByUsername(string $username): ?self
    {
        return static::findOne(['username' => $username, 'status' => self::STATUS_ACTIVE]);
    }

    /**
     * Find user by email
     */
    public static function findByEmail(string $email): ?self
    {
        return static::findOne(['email' => $email, 'status' => self::STATUS_ACTIVE]);
    }

    /**
     * Update last login time
     */
    public function updateLastLogin(): bool
    {
        $this->last_login_at = date('Y-m-d H:i:s');
        return $this->save(false);
    }
}