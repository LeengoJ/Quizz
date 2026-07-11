<?php

declare(strict_types=1);

// Created: 2026-07-07
// OptimisticLockBehavior for concurrency handling in Yii2
// Used in Submission model to prevent concurrent update conflicts

namespace app\behaviors;

use Yii;
use yii\base\Behavior;
use yii\db\ActiveRecord;
use yii\web\HttpException;

/**
 * Optimistic Lock Behavior
 * 
 * This behavior implements optimistic locking for ActiveRecord models.
 * It helps prevent data conflicts when multiple processes try to update
 * the same record simultaneously.
 * 
 * Usage:
 * ```php
 * public function behaviors(): array
 * {
 *     return [
 *         'optimisticLock' => [
 *             'class' => OptimisticLockBehavior::class,
 *             'attribute' => 'version',
 *         ],
 *     ];
 * }
 * ```
 * 
 * How it works:
 * 1. When reading a record, the current version is stored
 * 2. When updating, the behavior checks if version matches
 * 3. If version changed (another process updated), the update fails
 * 4. If version matches, version is incremented and update proceeds
 * 
 * This is crucial for quiz submission handling where:
 * - Student submits answer via WebSocket
 * - Worker processes submission queue
 * - Both might try to update the same Submission record
 */
class OptimisticLockBehavior extends Behavior
{
    /**
     * The attribute name that stores the version number
     */
    public string $attribute = 'version';

    /**
     * The error message when optimistic lock fails
     */
    public string $errorMessage = 'This record has been modified by another process. Please try again.';

    /**
     * HTTP status code for conflict response
     */
    public int $httpStatusCode = 409;

    /**
     * The version value when the record was loaded
     */
    private int $_loadedVersion = 0;

    /**
     * {@inheritdoc}
     */
    public function events(): array
    {
        return [
            ActiveRecord::EVENT_AFTER_FIND => 'afterFind',
            ActiveRecord::EVENT_BEFORE_UPDATE => 'beforeUpdate',
            ActiveRecord::EVENT_BEFORE_DELETE => 'beforeDelete',
        ];
    }

    /**
     * Store the current version after finding the record
     */
    public function afterFind(): void
    {
        /** @var ActiveRecord $owner */
        $owner = $this->owner;
        $this->_loadedVersion = (int) $owner->{$this->attribute};
    }

    /**
     * Check version before updating
     * 
     * @throws HttpException if version mismatch (conflict)
     */
    public function beforeUpdate(): bool
    {
        /** @var ActiveRecord $owner */
        $owner = $this->owner;

        // Get the current version in database
        $currentVersion = $this->getCurrentVersion();

        // Check if record was modified by another process
        if ($currentVersion !== $this->_loadedVersion) {
            Yii::warning(
                "Optimistic lock conflict: loaded version {$this->_loadedVersion}, current version {$currentVersion}",
                __METHOD__
            );
            
            Yii::$app->response->statusCode = $this->httpStatusCode;
            
            throw new HttpException(
                $this->httpStatusCode,
                $this->errorMessage
            );
        }

        // Increment version for this update
        $owner->{$this->attribute} = $this->_loadedVersion + 1;

        return true;
    }

    /**
     * Check version before deleting
     * 
     * @throws HttpException if version mismatch (conflict)
     */
    public function beforeDelete(): bool
    {
        /** @var ActiveRecord $owner */
        $owner = $this->owner;

        // Get the current version in database
        $currentVersion = $this->getCurrentVersion();

        // Check if record was modified by another process
        if ($currentVersion !== $this->_loadedVersion) {
            Yii::warning(
                "Optimistic lock conflict on delete: loaded version {$this->_loadedVersion}, current version {$currentVersion}",
                __METHOD__
            );
            
            Yii::$app->response->statusCode = $this->httpStatusCode;
            
            throw new HttpException(
                $this->httpStatusCode,
                $this->errorMessage
            );
        }

        return true;
    }

    /**
     * Get the current version from database
     */
    private function getCurrentVersion(): int
    {
        /** @var ActiveRecord $owner */
        $owner = $this->owner;

        // Query the current version directly from database
        $tableName = $owner->tableName();
        $primaryKey = $owner->getPrimaryKey();

        if (is_array($primaryKey)) {
            // Composite primary key
            $conditions = [];
            foreach ($primaryKey as $key => $value) {
                $conditions[$key] = $value;
            }
        } else {
            // Single primary key
            $conditions = ['id' => $primaryKey];
        }

        $result = Yii::$app->db->createCommand(
            "SELECT {$this->attribute} FROM {$tableName} WHERE " . 
            $this->buildWhereClause($conditions) . 
            " LIMIT 1"
        )->bindValues($conditions)->queryScalar();

        return (int) $result;
    }

    /**
     * Build WHERE clause for query
     */
    private function buildWhereClause(array $conditions): string
    {
        $clauses = [];
        foreach ($conditions as $key => $value) {
            $clauses[] = "{$key} = :{$key}";
        }
        return implode(' AND ', $clauses);
    }

    /**
     * Get the loaded version (for testing/debugging)
     */
    public function getLoadedVersion(): int
    {
        return $this->_loadedVersion;
    }

    /**
     * Reset the loaded version (for retry scenarios)
     */
    public function resetLoadedVersion(): void
    {
        /** @var ActiveRecord $owner */
        $owner = $this->owner;
        $this->_loadedVersion = (int) $owner->{$this->attribute};
    }
}