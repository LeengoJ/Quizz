-- ===========================================
-- calculateScore.lua
-- Purpose: Atomic score calculation for a completed submission
--
-- Atomic: Read answers + Compare with correct + Calculate score
-- Eliminates: Race condition when reading/calculating scores
--
-- Usage: EVALSHA <sha1> 3 <answersPrefix> <correctPrefix> <resultKey>
--
-- Arguments:
--   KEYS[1]: answersPrefix  - Pattern to find user answers (e.g., "answer:123:456:*")
--   KEYS[2]: correctAnswers  - Hash key with correct answers per question
--   KEYS[3]: resultKey      - Key to store score result
--   ARGV[1]: totalQuestions  - Total number of questions in quiz
--   ARGV[2]: maxPoints      - Maximum possible points
--   ARGV[3]: passScore      - Minimum score to pass (percentage)
--
-- Return values:
--   { "status": "ok", "score": N, "correct": N, "total": N, "details": [...] }
--   { "status": "no_answers" }
--   { "status": "error", "message": "..." }
-- ===========================================

-- Helper: Round number to decimal places
local function round(num, decimals)
    local mult = 10 ^ (decimals or 0)
    return math.floor(num * mult + 0.5) / mult
end

-- 1. Parse arguments
local answersPrefix = KEYS[1]
local correctHash = KEYS[2]
local resultKey = KEYS[3]

local totalQuestions = tonumber(ARGV[1])
local maxPoints = tonumber(ARGV[2])
local passScore = tonumber(ARGV[3])

if totalQuestions == nil or totalQuestions == 0 then
    return cjson.encode({ status = "error", message = "Invalid totalQuestions" })
end

-- 2. Scan for answer keys using pattern
local answerKeys = redis.call('KEYS', answersPrefix)

if #answerKeys == 0 then
    return cjson.encode({ status = "no_answers" })
end

-- 3. Get correct answers from Redis
local correctMap = {}
local correctExists = redis.call('EXISTS', correctHash)

if correctExists == 1 then
    -- Redis 7 returns TYPE as status object, older versions return string
    local keyTypeResult = redis.call('TYPE', correctHash)
    local keyType = keyTypeResult
    if type(keyTypeResult) == "table" then
        keyType = keyTypeResult.ok or keyTypeResult[1] or "unknown"
    end
    if keyType == "hash" then
        local rawCorrect = redis.call('HGETALL', correctHash)
        for i = 1, #rawCorrect, 2 do
            local qId = tonumber(rawCorrect[i])
            if qId then
                correctMap[qId] = cjson.decode(rawCorrect[i + 1])
            end
        end
    end
end

-- 4. Grade each answer
local totalPoints = 0
local correctCount = 0
local details = {}
local defaultPoints = maxPoints / totalQuestions

for _, key in ipairs(answerKeys) do
    local answerJson = redis.call('GET', key)
    if answerJson then
        local answer = cjson.decode(answerJson)
        local qId = answer.questionId
        local selected = answer.selectedOptions

        local correctOptions = correctMap[qId]
        if correctOptions == nil then
            table.insert(details, {
                question_id = qId,
                selected = selected,
                correct = nil,
                is_correct = false,
                points_earned = 0
            })
        else
            -- Compare selected with correct (set comparison, order-independent)
            local match = true
            if #selected == #correctOptions then
                local correctSet = {}
                for _, v in ipairs(correctOptions) do
                    correctSet[tostring(v)] = true
                end
                for _, v in ipairs(selected) do
                    if not correctSet[tostring(v)] then
                        match = false
                        break
                    end
                end
            else
                match = false
            end

            local isCorrect = match
            local qPoints = 0
            if match then
                qPoints = (answer.points and answer.points > 0) and answer.points or defaultPoints
                totalPoints = totalPoints + qPoints
                correctCount = correctCount + 1
            end

            table.insert(details, {
                question_id = qId,
                selected = selected,
                correct = correctOptions,
                is_correct = isCorrect,
                points_earned = qPoints
            })
        end
    end
end

-- 5. Calculate final score percentage
local finalScore = 0
if maxPoints > 0 then
    finalScore = round((totalPoints / maxPoints) * 100, 2)
end

local passed = finalScore >= passScore

-- 6. Store result in Redis
local result = {
    status = "ok",
    score = finalScore,
    total_points = totalPoints,
    max_points = maxPoints,
    correct_count = correctCount,
    total_questions = totalQuestions,
    passed = passed,
    pass_score = passScore,
    details = details,
    calculated_at = redis.call('TIME')[1]
}

redis.call('SET', resultKey, cjson.encode(result))
redis.call('EXPIRE', resultKey, 86400)

return cjson.encode(result)