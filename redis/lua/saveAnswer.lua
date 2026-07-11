-- ===========================================
-- saveAnswer.lua
-- Purpose: Atomic save answer with session validation
-- 
-- Atomic: Check session active + Save answer + Update counter
-- Prevents: Saving answers for ended/cancelled sessions
-- 
-- Usage: EVALSHA <sha1> 6 <sessionKey> <answerKey> <counterKey> <userId> <questionId> <selectedOptions>
--
-- Arguments:
--   KEYS[1]: session:status:{sessionId}  - Session status key (e.g., "active", "waiting")
--   KEYS[2]: answer:{sessionId}:{userId}:{questionId} - Answer storage key
--   KEYS[3]: counter:{sessionId}:{userId} - Answer counter (hash: {answered, total})
--   KEYS[4]: userId     - User ID (for logging)
--   KEYS[5]: questionId - Question ID
--   KEYS[6]: selectedOptions - JSON array of selected option IDs
-- 
-- Return values:
--   { "status": "ok", "answer_count": N }                - Success
--   { "status": "session_ended" }                        - Session not active
--   { "status": "already_submitted" }                    - User already submitted
--   { "status": "error", "message": "..." }              - Error
--
-- Redis Key Naming Convention:
--   session:status:{sessionId}           -> "active" | "waiting" | "ended" | "cancelled"
--   session:ended:{sessionId}            -> timestamp when session ended
--   answer:{sessionId}:{userId}:{qId}    -> JSON: {questionId, selectedOptions, savedAt}
--   counter:{sessionId}:{userId}:answers -> Hash: {count: N, questions_answered: N, total_questions: N}
--   submission:{sessionId}:{userId}:lock -> "submitted" (SETNX, prevents double submit)
-- ===========================================

-- 1. Validate session status
local sessionStatusKey = KEYS[1]
local sessionStatus = redis.call('GET', sessionStatusKey)

if not sessionStatus then
    -- Session not found in Redis, could be not started
    return cjson.encode({ status = "session_not_found" })
end

if sessionStatus ~= "active" and sessionStatus ~= "waiting" then
    return cjson.encode({ status = "session_ended", current_status = sessionStatus })
end

-- 2. Check if user already submitted (double submission prevention)
local submitLockKey = KEYS[3] -- We'll use counter key as base for lock
local userSubmitLock = string.gsub(submitLockKey, "counter:(.-):(.-)$", "submission:%1:%2:lock")
if redis.call('EXISTS', userSubmitLock) == 1 then
    return cjson.encode({ status = "already_submitted" })
end

-- 3. Save the answer
local answerKey = KEYS[2]
local userId = KEYS[4]
local questionId = KEYS[5]
local selectedOptions = KEYS[6]

-- Parse selectedOptions (passed as JSON string from PHP)
-- Store as JSON for consistency
local answerData = {
    userId = tonumber(userId),
    questionId = tonumber(questionId),
    selectedOptions = cjson.decode(selectedOptions),
    savedAt = redis.call('TIME')[1]
}

redis.call('SET', answerKey, cjson.encode(answerData))

-- Set TTL: Keep answers until 1 hour after session should end
-- Default TTL: 4 hours (14400 seconds) for active sessions
redis.call('EXPIRE', answerKey, 14400)

-- 4. Update answer counter
local answerCount = redis.call('HINCRBY', submitLockKey, 'count', 1)

-- 5. Return success with current count
return cjson.encode({
    status = "ok",
    answer_count = answerCount,
    question_id = tonumber(questionId)
})
-- ===========================================