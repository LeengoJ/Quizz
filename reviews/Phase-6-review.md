# Phase 6: Scoring & Submission API - Review

**Ngày hoàn thành:** 2026-07-07  
**Status:** ✅ COMPLETED

---

## 📋 Task 6.1: Scoring Service ⭐⭐

### File tạo mới
- `weblearn/services/ScoringService.php`

### Methods implemented
| Method | Purpose | Input | Output |
|--------|---------|-------|--------|
| `gradeSubmission()` | Chấm điểm từ DB records | Submission | score, correct_count, total |
| `gradeFromRedis()` | Chấm điểm từ Redis Lua script | sessionId, userId, submissionId | score details |
| `calculateStatistics()` | Thống kê quiz (avg, min, max, distribution) | quizId | full stats + per-question |
| `getQuestionsStats()` | Thống kê per-question | quizId | correct_rate per question |
| `getSubmissionResult()` | Chi tiết kết quả submission | Submission | answers + grading details |

### Key features
- Single choice: correct = full points, else 0
- Multiple choice: all correct = full points, else 0 (strict)
- Score = (totalPoints / maxPoints) * 100, rounded to 2 decimals
- Distribution: 5 buckets (0-20, 21-40, 41-60, 61-80, 81-100)
- Median calculation for statistics
- Pass/fail based on quiz.pass_score

---

## 📋 Task 6.2: Submission Flow Integration ⭐⭐⭐

### Files tạo mới
- `weblearn/services/ConcurrencyService.php` - Redis-based atomic operations
- `weblearn/workers/SubmissionWorker.php` - Background queue consumer
- `weblearn/commands/WorkerController.php` - CLI command

### ConcurrencyService Methods
| Method | Purpose |
|--------|---------|
| `saveAnswer()` | Atomic answer save via Lua script |
| `submitQuiz()` | Atomic submit with SETNX lock |
| `getSessionStatus()` | Get Redis session status |
| `setSessionStatus()` | Set Redis session status with TTL |
| `getRemainingTime()` | Get timer remaining seconds |
| `hasSubmitted()` | Check double-submit lock |
| `popSubmission()` | BRPOP from queue (worker) |
| `getQueueLength()` | Get queue size |
| `notifyWebSocket()` | Send results to WS server |

### Submission Flow (updated)
```
1. Student submits → actionSubmit()
2. Try Redis atomic lock (submitQuiz Lua)
   ├─ already_submitted → Return 409
   ├─ session_ended → Return 400
   └─ queued → Continue
3. Mark submitted in DB (fallback if Redis fails)
4. Grade using ScoringService
5. Notify WebSocket (student + teacher)
6. Return result (score if show_result_immediately)
```

### Graceful Fallback
- Redis unavailable → Falls back to DB-only flow
- WebSocket fail → Non-critical, logged as warning
- Lua script error → Logs and continues with DB

---

## 📋 Task 6.3: Result API ⭐

### New Endpoints
| Method | URL | Auth | Purpose |
|--------|-----|------|---------|
| GET | `/quizzes/{id}/results` | Teacher only | Danh sách kết quả (paginated) |
| GET | `/quizzes/{id}/statistics` | Teacher only | Thống kê quiz |
| GET | `/submissions/{id}/result` | Student | Chi tiết bài nộp |

### QuizController additions
- `actionResults()` - Paginated graded submissions list
- `actionStatistics()` - Full statistics via ScoringService

### URL Routes added
```
GET quizzes/<id>/results     => quiz/results
GET quizzes/<id>/statistics   => quiz/statistics
```

---

## 📋 Task 6.4: Real-time Result Broadcasting ⭐⭐

### Implementation (integrated in ConcurrencyService)
- `notifyWebSocket()` sends HTTP POST to WS server
- Student gets `submission:result` event with full score details
- Teacher gets `submission:new` event with summary
- Uses internal API key for authentication
- 5s timeout, 2s connect timeout (non-blocking)

### Worker Command
```bash
php yii worker/submission          # Start worker (unlimited)
php yii worker/submission -m 100   # Process max 100 jobs
php yii worker/status              # Check queue length
```

---

## 📁 Files Modified/Created

### New Files
| File | Lines | Purpose |
|------|-------|---------|
| `weblearn/services/ScoringService.php` | ~280 | Grading + statistics |
| `weblearn/services/ConcurrencyService.php` | ~300 | Redis atomic operations + WS notify |
| `weblearn/workers/SubmissionWorker.php` | ~120 | Background queue consumer |
| `weblearn/commands/WorkerController.php` | ~100 | CLI worker command |

### Modified Files
| File | Change |
|------|--------|
| `weblearn/controllers/QuizController.php` | Added actionResults, actionStatistics |
| `weblearn/controllers/SubmissionController.php` | Integrated ConcurrencyService + ScoringService in actionSubmit |
| `weblearn/config/web.php` | Added 2 new routes for results/statistics |

---

## 🔐 Security Considerations
- Results API: Only quiz creator can view all results
- Statistics: Only quiz creator can view
- Submission result: Only owner can view their own
- Double-submit prevention via Redis SETNX + DB status check
- WS notification uses internal API key

---

## ⚡ Performance Notes
- ScoringService::gradeSubmission() - O(N) where N = questions
- calculateStatistics() - O(M) where M = graded submissions
- ConcurrencyService wraps Lua scripts for atomic operations
- Worker processes submissions asynchronously via BRPOP
- Graceful degradation: Redis fail → DB-only flow