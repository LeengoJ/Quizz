-- ===========================================
-- submitQuiz.lua
-- Purpose: Atomic submit quiz with double-submission prevention
-- 
-- Atomic: Check lock + Set lock + Push to queue
-- Prevents: Double submission in concurrent environments
-- 
-- Usage: EVALSHA <sha1> 4 <sessionKey> <lockKey> <queueKey> <userData>
--
-- Arguments:
--   KEYS[1]: session:status:{sessionId}  - Session status key
--   KEYS[2]: submission:{sessionId}:{userId}:lock - Lock key (SETNX)
--   KEYS[3]: queue:submissions           - Redis list for submission queue
--   KEYS[4]: userData                    - JSON: {userId, sessionId, submissionId, timestamp}
--
-- Return values:
--   { "status": "queued", "position": N }            - Successfully queued
--   { "status": "already_submitted" }                - Already submitted (lock exists)
--   { "status": "session_ended" }                    - Session not active
--   { "status": "error", "message": "..." }          - Error
--
-- Lock TTL: 30 seconds (auto-release if worker crashes)
-- Queue is processed by SubmissionWorker (BRPOP)
-- ===========================================

-- 1. Validate session status
local sessionStatusKey = KEYS[1]
local sessionStatus = redis.call('GET', sessionStatusKey)

if not sessionStatus then
    return cjson.encode({ status = "session_not_found" })
end

-- Allow submit even for ended sessions (grace period for force-submit)
-- Only reject if session was cancelled explicitly
if sessionStatus == "cancelled" then
    return cjson.encode({ status = "session_cancelled" })
end

-- 2. Try to acquire lock (SETNX)
-- This is the critical part that prevents double submission
-- If 2 users submit at the exact same millisecond, only one gets the lock
local lockKey = KEYS[2]
local lockAcquired = redis.call('SETNX', lockKey, "1")

if lockAcquired == 0 then
    -- Lock already exists = already submitted or submission in progress
    return cjson.encode({ status = "already_submitted" })
end

-- Set TTL on lock so it auto-releases if worker crashes
-- 30 seconds is enough for worker to process
redis.call('EXPIRE', lockKey, 30)

-- 3. Parse user data and prepare queue entry
local userDataJson = KEYS[4]
local userData = cjson.decode(userDataJson)

-- Add submission timestamp
userData.submittedAt = redis.call('TIME')[1]
userData.status = "queued"

-- 4. Push to queue
local queueKey = KEYS[3]
local queueLength = redis.call('RPUSH', queueKey, cjson.encode(userData))

-- 5. Update session participant counter
local participantKey = "session:participants:" .. tostring(userData.sessionId)
redis.call('SADD', participantKey, tostring(userData.userId))

-- 6. Set submission info for quick lookup
local submissionInfoKey = "submission:info:" .. tostring(userData.submissionId)
redis.call('SET', submissionInfoKey, cjson.encode({
    userId = userData.userId,
    sessionId = userData.sessionId,
    status = "queued",
    submittedAt = userData.submittedAt,
    position = queueLength
}))
redis.call('EXPIRE', submissionInfoKey, 3600) -- Keep for 1 hour

-- 7. Return success
return cjson.encode({
    status = "queued",
    position = queueLength,
    submission_id = userData.submissionId,
    submitted_at = userData.submittedAt
})
-- ===========================================