# 🎯 Nền tảng Thi trắc nghiệm & Chấm điểm tự động Realtime

## Tổng quan dự án

**Mục tiêu:** Xây dựng nền tảng EdTech cho phép tổ chức thi trắc nghiệm trực tuyến với xử lý đồng thời cao, realtime countdown, và chấm điểm tự động.

**Stack công nghệ:**
- Backend: PHP Yii2 Framework
- Database: MySQL 8.0
- Cache/Queue: Redis 7
- Realtime: Node.js + Socket.io
- Frontend: HTML/CSS/JavaScript (Vanilla)
- Container: Docker Compose

---

## 📊 Progress Overview

| Phase | Status | Progress |
|-------|--------|----------|
| Phase 1 | ✅ Complete | 4/4 |
| Phase 2 | ✅ Complete | 5/5 |
| Phase 3 | ✅ Complete | 7/7 |
| Phase 4 | ✅ Complete | 6/6 |
| Phase 5 | ✅ Complete | 5/5 |
| Phase 6 | ✅ Complete | 4/4 |
| Phase 7 | ✅ Complete | 4/4 |
| Phase 8 | ⏳ Pending | 0/5 |
| Phase 9 | ⏳ Pending | 0/4 |

---

## 🔧 PHASE 1: INFRASTRUCTURE SETUP

**Mục tiêu:** Thiết lập môi trường development với Docker, khởi tạo Yii2 project và Node.js WebSocket server.

### Task 1.1: Docker Compose Configuration ⭐
- [ ] Tạo file `docker-compose.yml`
- [ ] Cấu hình service MySQL 8.0 với volume và environment
- [ ] Cấu hình service Redis 7 với persistence
- [ ] Tạo file `.env.example` cho môi trường
- [ ] Tạo file `.env` với config local
- [ ] **Test:** `docker-compose up -d` → MySQL + Redis chạy OK

### Task 1.2: Yii2 Project Initialization ⭐
- [ ] Tạo file `composer.json` với dependencies (yii2, yii2-redis, monolog)
- [ ] Tạo cấu trúc thư mục weblearn theo Yii2 convention
- [ ] Tạo file `weblearn/config/main.php` với components config
- [ ] Tạo file `weblearn/config/db.php` cho database connection
- [ ] Tạo file `weblearn/config/params.php` cho application params
- [ ] Tạo file `weblearn/web/index.php` entry point
- [ ] **Test:** `composer install` → dependencies cài đặt OK

### Task 1.3: Redis Configuration ⭐
- [ ] Tạo file `weblearn/config/redis.php` với connection settings
- [ ] Cấu hình Yii2 redis component trong `main.php`
- [ ] Tạo file `weblearn/components/RedisClient.php` wrapper class
- [ ] **Test:** Redis connection từ Yii2 → PING return PONG

### Task 1.4: Node.js WebSocket Server Setup ⭐
- [ ] Tạo file `websocket/package.json` với dependencies (socket.io, ioredis, express)
- [ ] Tạo file `websocket/server.js` cơ bản với Express + Socket.io
- [ ] Cấu hình CORS cho phép frontend kết nối
- [ ] Tạo file `websocket/config.js` cho config settings
- [ ] **Test:** `npm start` → WebSocket server chạy trên port 3001

**Estimated Time:** 30-45 minutes

---

## 🗄️ PHASE 2: DATABASE SCHEMA & YII2 MODELS

**Mục tiêu:** Thiết kế database schema và tạo Yii2 ActiveRecord models.

### Task 2.1: Database Schema Design ⭐⭐
- [ ] Tạo file `sql/schema.sql` với các bảng:
  - `users` - Thông tin người dùng
  - `quizzes` - Bài thi
  - `questions` - Câu hỏi
  - `question_options` - Đáp án
  - `quiz_sessions` - Phiên thi
  - `submissions` - Bài nộp
  - `submission_answers` - Câu trả lời chi tiết
  - `error_logs` - Log lỗi hệ thống
- [ ] Thêm indexes cho performance
- [ ] Thêm foreign keys và constraints
- [ ] **Test:** Import SQL → Không có lỗi syntax

### Task 2.2: Yii2 User Model ⭐
- [ ] Tạo file `weblearn/models/User.php` extend ActiveRecord
- [ ] Implement behaviors (TimestampBehavior)
- [ ] Define validation rules
- [ ] Implement password hashing methods
- [ ] **Test:** CRUD user qua model → OK

### Task 2.3: Quiz & Question Models ⭐
- [ ] Tạo file `weblearn/models/Quiz.php`
- [ ] Tạo file `weblearn/models/Question.php`
- [ ] Tạo file `weblearn/models/QuestionOption.php`
- [ ] Define relations giữa các models
- [ ] Implement validation (quiz phải có questions mới publish được)
- [ ] **Test:** Tạo quiz với questions → Relations hoạt động

### Task 2.4: Session & Submission Models ⭐⭐
- [ ] Tạo file `weblearn/models/QuizSession.php` với status enum
- [ ] Tạo file `weblearn/models/Submission.php` với optimistic lock (version column)
- [ ] Tạo file `weblearn/models/SubmissionAnswer.php`
- [ ] Define relations và validation
- [ ] **Test:** Optimistic lock → Conflict detection OK

### Task 2.5: Error Log Model ⭐
- [ ] Tạo file `weblearn/models/ErrorLog.php`
- [ ] Implement static method `log()` để dễ sử dụng
- [ ] **Test:** Insert log record → OK

**Estimated Time:** 45-60 minutes

---

## 🌐 PHASE 3: CORE REST API

**Mục tiêu:** Xây dựng RESTful API cho quiz management và session handling.

### Task 3.1: API Response Helper ⭐
- [ ] Tạo file `weblearn/components/ApiResponse.php`
- [ ] Implement methods: `success()`, `error()`, `paginated()`
- [ ] Define standard response format:
  ```json
  {
    "success": true,
    "data": {},
    "message": "OK",
    "errors": null
  }
  ```
- [ ] **Test:** Call helper → Format JSON đúng

### Task 3.2: Quiz Controller (CRUD) ⭐⭐
- [ ] Tạo file `weblearn/controllers/QuizController.php`
- [ ] Implement `actionIndex()` - List quizzes với pagination
- [ ] Implement `actionCreate()` - Create new quiz
- [ ] Implement `actionView($id)` - Get quiz detail
- [ ] Implement `actionUpdate($id)` - Update quiz
- [ ] Implement `actionDelete($id)` - Soft delete quiz
- [ ] Implement `actionPublish($id)` - Publish quiz (change status)
- [ ] **Test:** Full CRUD với Postman/curl

### Task 3.3: Question Controller ⭐⭐
- [ ] Tạo file `weblearn/controllers/QuestionController.php`
- [ ] Implement `actionCreate($quizId)` - Add question với options
- [ ] Implement `actionUpdate($id)` - Update question
- [ ] Implement `actionDelete($id)` - Delete question
- [ ] Implement `actionReorder()` - Reorder questions
- [ ] **Test:** CRUD questions → OK

### Task 3.4: Quiz Session Controller ⭐⭐
- [ ] Tạo file `weblearn/controllers/SessionController.php`
- [ ] Implement `actionCreate($quizId)` - Create session với unique token
- [ ] Implement `actionView($token)` - Get session info
- [ ] Implement `actionJoin($token)` - Student join session
- [ ] Implement `actionStart($token)` - Start quiz → Notify WS
- [ ] Implement `actionEnd($token)` - End quiz → Force submit all
- [ ] **Test:** Create → Join → Start → End flow

### Task 3.5: Submission Controller (Basic) ⭐⭐
- [ ] Tạo file `weblearn/controllers/SubmissionController.php`
- [ ] Implement `actionStart($sessionId)` - Bắt đầu làm bài
- [ ] Implement `actionSaveAnswer($submissionId)` - Lưu 1 câu trả lời
- [ ] Implement `actionSubmit($submissionId)` - Nộp bài
- [ ] Implement `actionResult($submissionId)` - Xem kết quả
- [ ] **Test:** Start → Save → Submit → Result

### Task 3.6: Authentication Controller ⭐⭐
- [ ] Tạo file `weblearn/controllers/AuthController.php`
- [ ] Implement `actionLogin()` - Đăng nhập, return token
- [ ] Implement `actionRegister()` - Đăng ký user mới
- [ ] Implement `actionLogout()` - Đăng xuất
- [ ] Tạo `weblearn/components/JwtHelper.php` cho JWT handling
- [ ] **Test:** Register → Login → Access protected routes

### Task 3.7: API Middleware & Security ⭐⭐
- [ ] Tạo `weblearn/filters/AuthFilter.php` cho authentication
- [ ] Implement rate limiting middleware
- [ ] Implement CORS headers
- [ ] Implement input validation và sanitization
- [ ] **Test:** Access protected API without token → 401

**Estimated Time:** 60-90 minutes

---

## 🔌 PHASE 4: WEBSOCKET SERVER

**Mục tiêu:** Xây dựng realtime server cho countdown và event synchronization.

### Task 4.1: Socket.io Server Core ⭐⭐
- [ ] Cập nhật `websocket/server.js` với full setup
- [ ] Implement authentication middleware cho Socket.io
- [ ] Implement room management (mỗi session = 1 room)
- [ ] Implement connection/disconnection handlers
- [ ] **Test:** Connect → Auth → Join room → OK

### Task 4.2: Timer Manager Module ⭐⭐⭐
- [ ] Tạo file `websocket/lib/TimerManager.js`
- [ ] Implement `startTimer(sessionId, duration)` - Start countdown
- [ ] Implement tick mechanism (emit mỗi giây)
- [ ] Store remaining time in Redis: `timer:{sessionId}`
- [ ] Implement `pauseTimer()` và `resumeTimer()`
- [ ] Implement `stopTimer()` - Khi hết giờ
- [ ] Implement `getRemainingTime()` - Cho reconnect
- [ ] **Test:** Start timer → Ticks every second → Redis sync

### Task 4.3: Quiz Events Handler ⭐⭐⭐
- [ ] Tạo file `websocket/handlers/quizHandler.js`
- [ ] Implement `quiz:join` - Student join room
- [ ] Implement `quiz:start` - Teacher start → Trigger timer
- [ ] Implement `quiz:tick` - Broadcast countdown
- [ ] Implement `quiz:answer` - Save answer to Redis temporarily
- [ ] Implement `quiz:submit` - Trigger submission
- [ ] Implement `quiz:end` - End quiz, force submit all
- [ ] Implement `quiz:reconnect` - Send current state to reconnecting user
- [ ] **Test:** Full flow với multiple clients

### Task 4.4: Reconnection Handler ⭐⭐
- [ ] Store user state in Redis khi join
- [ ] On disconnect: log, don't remove state immediately
- [ ] On reconnect: validate token, send state (answers, remaining time)
- [ ] Implement cleanup cho sessions ended
- [ ] **Test:** Disconnect → Reconnect → State preserved

### Task 4.5: Internal API Endpoints ⭐⭐
- [ ] Tạo file `websocket/routes/internal.js`
- [ ] Implement `POST /internal/sync-timer` - Yii2 sync timer state
- [ ] Implement `POST /internal/broadcast` - Yii2 broadcast event
- [ ] Implement `GET /internal/session-info` - Get session data
- [ ] Implement `POST /internal/force-submit` - Force submit users
- [ ] Add authentication cho internal API (API key)
- [ ] **Test:** Call internal API from Yii2 → OK

### Task 4.6: WebSocket Documentation ⭐
- [ ] Document tất cả events (client → server, server → client)
- [ ] Document payload formats
- [ ] Create example client connection code
- [ ] **Test:** Documentation accurate với actual implementation

**Estimated Time:** 60-90 minutes

---

## ⚡ PHASE 5: CONCURRENCY LAYER (KEY FEATURE)

**Mục tiêu:** Xử lý 1000+ concurrent submissions với data integrity.

### Task 5.1: Redis Lua Scripts ⭐⭐⭐⭐
- [ ] Tạo file `redis/lua/saveAnswer.lua`
  ```lua
  -- Atomic: Check session active + Save answer + Update counter
  -- Return: success/error
  ```
- [ ] Tạo file `redis/lua/submitQuiz.lua`
  ```lua
  -- Atomic: Check lock + Set lock + Push to queue
  -- Prevent double submission
  -- Return: queued/already_submitted/error
  ```
- [ ] Tạo file `redis/lua/calculateScore.lua`
  ```lua
  -- Atomic: Read answers + Compare with correct + Calculate score
  -- Return: score + details
  ```
- [ ] Test scripts với redis-cli
- [ ] **Test:** Run scripts manually → Expected output

### Task 5.2: Concurrency Service ⭐⭐⭐
- [ ] Tạo file `weblearn/services/ConcurrencyService.php`
- [ ] Implement `saveAnswer()` - Call Lua saveAnswer
- [ ] Implement `submitQuiz()` - Call Lua submitQuiz
- [ ] Implement `calculateScore()` - Call Lua calculateScore
- [ ] Implement `acquireLock()` - Redis SETNX với expiry
- [ ] Implement `releaseLock()` - Del key
- [ ] Implement `rateLimit()` - Check rate limit
- [ ] **Test:** Unit test cho mỗi method

### Task 5.3: Submission Queue Worker ⭐⭐⭐
- [ ] Tạo file `weblearn/workers/SubmissionWorker.php`
- [ ] Implement worker loop với BRPOP (blocking)
- [ ] Implement process flow:
  1. Pop from queue
  2. DB Transaction START
  3. Check version (optimistic lock)
  4. INSERT submission + answers
  5. UPDATE scores
  6. COMMIT
  7. Notify WebSocket
- [ ] Implement retry logic (max 3 times)
- [ ] Implement error logging
- [ ] **Test:** Push to queue → Worker processes → DB updated

### Task 5.4: Database Transaction Strategy ⭐⭐⭐
- [ ] Design transaction isolation level (READ COMMITTED)
- [ ] Implement optimistic lock với version column
- [ ] Handle deadlock detection và retry
- [ ] Create `weblearn/behaviors/OptimisticLockBehavior.php`
- [ ] **Test:** Concurrent updates → One succeeds, one retries

### Task 5.5: Rate Limiting Implementation ⭐⭐
- [ ] Implement rate limiting cho submit endpoint
  - Key: `ratelimit:submit:{userId}:{quizId}`
  - Max: 5 requests per 10 seconds
- [ ] Implement rate limiting cho answer save
  - Key: `ratelimit:answer:{userId}:{sessionId}`
  - Max: 100 requests per minute
- [ ] Return proper 429 responses
- [ ] **Test:** Exceed rate limit → 429 returned

**Estimated Time:** 90-120 minutes

---

## 📝 PHASE 6: SCORING & SUBMISSION API

**Mục tiêu:** Tính điểm tự động và trả kết quả realtime.

### Task 6.1: Scoring Service ⭐⭐
- [ ] Tạo file `weblearn/services/ScoringService.php`
- [ ] Implement `gradeSubmission()`:
  - Load answers từ Redis
  - Load correct answers từ DB
  - Compare và calculate
  - Single choice: correct = full points
  - Multi choice: all correct = full points, else 0
- [ ] Implement `calculateStatistics($quizId)`:
  - Average score, min, max
  - Per-question correct rate
  - Distribution chart data
- [ ] **Test:** Submit answers → Correct score calculated

### Task 6.2: Submission Flow Integration ⭐⭐⭐
- [ ] Integrate ConcurrencyService vào SubmissionController
- [ ] Update `actionSubmit()`:
  1. Call ConcurrencyService::submitQuiz()
  2. Return queued response
  3. Worker processes in background
  4. WebSocket notifies result
- [ ] Handle edge cases (session ended, already submitted)
- [ ] **Test:** Submit → Queue → Process → Notify

### Task 6.3: Result API ⭐
- [ ] Implement `GET /submissions/{id}` - Chi tiết bài nộp
- [ ] Implement `GET /quizzes/{id}/results` - Danh sách kết quả (teacher)
- [ ] Implement `GET /quizzes/{id}/statistics` - Thống kê
- [ ] **Test:** API returns correct data

### Task 6.4: Real-time Result Broadcasting ⭐⭐
- [ ] Worker gửi event đến WebSocket server khi hoàn thành
- [ ] WebSocket emit `submission:result` cho student
- [ ] WebSocket emit `submission:new` cho teacher dashboard
- [ ] Include score và submission details trong payload
- [ ] **Test:** Submit → Student receives result via WS

**Estimated Time:** 45-60 minutes

---

## 📊 PHASE 7: LOGGING & MONITORING

**Mục tiêu:** Structured logging để debug và monitor hiệu quả.

### Task 7.1: Monolog Component Setup ⭐
- [ ] Tạo file `weblearn/components/MonologComponent.php`
- [ ] Configure channels: 'quiz', 'submission', 'websocket', 'error'
- [ ] Configure handlers:
  - StreamHandler: `runtime/logs/{channel}-{date}.log`
  - RedisHandler: Critical errors → Redis list
  - FirePHPHandler: Development debugging
- [ ] **Test:** Log message → File created

### Task 7.2: Log Processors ⭐⭐
- [ ] Tạo `weblearn/log/QuizProcessor.php`:
  - Add quiz_id, user_id, session_id to context
- [ ] Add IntrospectionProcessor: Add file, line
- [ ] Add WebProcessor: Add URL, IP, method
- [ ] **Test:** Log → Context includes all fields

### Task 7.3: Log Points Implementation ⭐⭐
- [ ] Add logging vào controllers:
  - Quiz: create, update, publish
  - Session: create, start, end
  - Submission: start, submit, complete
- [ ] Add logging vào ConcurrencyService:
  - Lock acquired/released
  - Rate limit exceeded
  - Queue operations
- [ ] Add logging vào Worker:
  - Job started, completed, failed, retrying
- [ ] Add logging vào WebSocket:
  - Client connect/disconnect/reconnect
  - Timer events
- [ ] **Test:** Perform actions → Check log files

### Task 7.4: Log Viewer API (Admin) ⭐
- [ ] Implement `GET /admin/logs` - List logs with filters
- [ ] Implement `GET /admin/logs/stats` - Error statistics
- [ ] Implement log rotation strategy
- [ ] **Test:** API returns filtered logs

**Estimated Time:** 30-45 minutes

---

## 🖥️ PHASE 8: FRONTEND

**Mục tiêu:** Giao diện cho Teacher và Student.

### Task 8.1: Shared JavaScript Modules ⭐
- [ ] Tạo `frontend/js/api.js` - API client wrapper (fetch)
- [ ] Tạo `frontend/js/websocket-client.js` - Socket.io client với reconnect
- [ ] Tạo `frontend/js/utils.js` - Utility functions
- [ ] Tạo `frontend/css/style.css` - Shared styles
- [ ] **Test:** Import modules → No errors

### Task 8.2: Teacher Dashboard ⭐⭐
- [ ] Tạo `frontend/teacher/login.html` - Login page
- [ ] Tạo `frontend/teacher/index.html` - Dashboard
- [ ] Tạo `frontend/teacher/create-quiz.html` - Quiz creation form
- [ ] Tạo `frontend/teacher/quiz-detail.html` - Edit quiz, add questions
- [ ] Tạo `frontend/teacher/session.html` - Session management
  - Generate session code
  - Start quiz button
  - Live countdown display
  - Real-time submissions counter
  - Results table
- [ ] Tạo `frontend/teacher/results.html` - View all results, statistics
- [ ] **Test:** Full teacher flow

### Task 8.3: Student Quiz Page ⭐⭐
- [ ] Tạo `frontend/student/join.html` - Enter session code
- [ ] Tạo `frontend/student/quiz.html` - Quiz taking page
  - Question display
  - Answer selection (single/multi)
  - Countdown timer (synced with server)
  - Submit button with confirmation
  - Connection status indicator
- [ ] Tạo `frontend/student/result.html` - View result
- [ ] **Test:** Full student flow

### Task 8.4: Realtime Integration ⭐⭐⭐
- [ ] Integrate WebSocket client vào student quiz page
- [ ] Handle countdown sync:
  - On `quiz:tick`: Update display
  - On reconnect: Request current time
- [ ] Handle answer save:
  - On select: Emit `quiz:answer`
  - Show save status (saving/saved/error)
- [ ] Handle submission:
  - On submit: Emit `quiz:submit`
  - On `submission:result`: Show result
- [ ] Handle disconnection:
  - Show warning
  - Auto-reconnect
  - On reconnect: Sync state
- [ ] **Test:** F5 during quiz → State preserved

### Task 8.5: UI Polish ⭐
- [ ] Responsive design (mobile-friendly)
- [ ] Loading states
- [ ] Error messages
- [ ] Success notifications
- [ ] Accessibility (keyboard navigation)
- [ ] **Test:** Mobile view OK

**Estimated Time:** 60-90 minutes

---

## 🧪 PHASE 9: INTEGRATION & STRESS TEST

**Mục tiêu:** Verify system hoạt động correctly under load.

### Task 9.1: Demo Data Seeder ⭐
- [ ] Tạo `weblearn/commands/SeedController.php`
- [ ] Implement `actionDemo()`:
  - Create 1 admin, 2 teachers, 50 students
  - Create 3 quizzes với questions
  - Create 1 active session ready for demo
- [ ] **Test:** `php yii seed/demo` → Data created

### Task 9.2: End-to-End Test ⭐⭐
- [ ] Create manual test script:
  1. Teacher creates quiz
  2. Teacher starts session
  3. Students join
  4. Teacher starts quiz
  5. Students answer questions
  6. Countdown ends or students submit
  7. Results displayed
- [ ] Document expected behavior
- [ ] **Test:** All steps work correctly

### Task 9.3: Stress Test Script ⭐⭐⭐⭐
- [ ] Tạo `tests/stress-test.js` với k6 hoặc Node.js
- [ ] Scenario 1: 1000 users join quiz simultaneously
- [ ] Scenario 2: 1000 users submit at the same second
- [ ] Scenario 3: 10000 answer saves per second
- [ ] Collect metrics: response time, error rate, throughput
- [ ] Verify:
  - No data loss (count DB records)
  - No duplicate submissions
  - Scores calculated correctly
- [ ] **Test:** Run stress test → All passed

### Task 9.4: Documentation ⭐
- [ ] Tạo `README.md` với:
  - Architecture diagram
  - Setup instructions
  - API documentation
  - WebSocket events
  - Demo scenario walkthrough
  - Stress test results (screenshots)
- [ ] Add code comments trong các file quan trọng
- [ ] **Test:** Following README → System runs OK

**Estimated Time:** 60-90 minutes

---

## 🎯 Key Show-off Points

Khi demo hoặc trình bày, nhấn mạnh các điểm sau:

1. **Redis Lua Script** ⭐⭐⭐⭐
   - Show `submitQuiz.lua` code
   - Explain atomic operation prevents race condition
   - Demo: 1000 concurrent submissions → 0 duplicates

2. **Server-side Timer Sync** ⭐⭐⭐
   - Demo: F5 page → Timer không reset
   - Explain: Time stored in Redis, client chỉ display
   - Show code: `TimerManager.js`

3. **Queue + Worker Pattern** ⭐⭐⭐
   - Explain: Why not write directly to DB
   - Show: Queue decouples submission from processing
   - Demo: Worker processes queue sequentially

4. **Structured Logging** ⭐⭐
   - Show: Log file format (JSON)
   - Demo: How to find error in 30 seconds
   - Explain: Helps in "Working with product team to fix bugs"

5. **Stress Test Results** ⭐⭐⭐⭐
   - Show: Screenshots of test results
   - Metrics: 1000 concurrent, 0 errors
   - Explain: Concurrency handling strategy

---

## 📁 Final Project Structure

```
d:\eWeb\Yii2\
├── docker-compose.yml
├── .env.example
├── .env
├── composer.json
├── PLAN.md
├── README.md
│
├── sql/
│   └── schema.sql
│
├── redis/
│   └── lua/
│       ├── saveAnswer.lua
│       ├── submitQuiz.lua
│       └── calculateScore.lua
│
├── weblearn/
│   ├── config/
│   │   ├── main.php
│   │   ├── db.php
│   │   ├── redis.php
│   │   └── params.php
│   ├── controllers/
│   │   ├── AuthController.php
│   │   ├── QuizController.php
│   │   ├── QuestionController.php
│   │   ├── SessionController.php
│   │   └── SubmissionController.php
│   ├── models/
│   │   ├── User.php
│   │   ├── Quiz.php
│   │   ├── Question.php
│   │   ├── QuestionOption.php
│   │   ├── QuizSession.php
│   │   ├── Submission.php
│   │   ├── SubmissionAnswer.php
│   │   └── ErrorLog.php
│   ├── services/
│   │   ├── ConcurrencyService.php
│   │   ├── ScoringService.php
│   │   └── TimerService.php
│   ├── workers/
│   │   └── SubmissionWorker.php
│   ├── components/
│   │   ├── ApiResponse.php
│   │   ├── JwtHelper.php
│   │   ├── MonologComponent.php
│   │   └── RedisClient.php
│   ├── filters/
│   │   └── AuthFilter.php
│   ├── behaviors/
│   │   └── OptimisticLockBehavior.php
│   ├── log/
│   │   └── QuizProcessor.php
│   ├── commands/
│   │   └── SeedController.php
│   └── web/
│       └── index.php
│
├── websocket/
│   ├── package.json
│   ├── server.js
│   ├── config.js
│   ├── lib/
│   │   └── TimerManager.js
│   ├── handlers/
│   │   └── quizHandler.js
│   └── routes/
│       └── internal.js
│
├── frontend/
│   ├── index.html
│   ├── css/
│   │   └── style.css
│   ├── js/
│   │   ├── api.js
│   │   ├── websocket-client.js
│   │   ├── utils.js
│   │   ├── countdown.js
│   │   └── quiz-ui.js
│   ├── teacher/
│   │   ├── login.html
│   │   ├── index.html
│   │   ├── create-quiz.html
│   │   ├── quiz-detail.html
│   │   ├── session.html
│   │   └── results.html
│   └── student/
│       ├── join.html
│       ├── quiz.html
│       └── result.html
│
└── tests/
    └── stress-test.js
```

---

## ⏱️ Time Estimation

| Phase | Difficulty | Estimated Time |
|-------|------------|----------------|
| Phase 1 | ⭐ | 30-45 min |
| Phase 2 | ⭐⭐ | 45-60 min |
| Phase 3 | ⭐⭐ | 60-90 min |
| Phase 4 | ⭐⭐⭐ | 60-90 min |
| Phase 5 | ⭐⭐⭐⭐ | 90-120 min |
| Phase 6 | ⭐⭐ | 45-60 min |
| Phase 7 | ⭐⭐ | 30-45 min |
| Phase 8 | ⭐⭐ | 60-90 min |
| Phase 9 | ⭐⭐⭐ | 60-90 min |
| **TOTAL** | | **~7-8 hours** |

---

## 🚀 Quick Start (After Implementation)

```bash
# 1. Start infrastructure
docker-compose up -d

# 2. Install dependencies
composer install
cd websocket && npm install

# 3. Initialize database
mysql -u root -p quiz_platform < sql/schema.sql

# 4. Seed demo data
php yii seed/demo

# 5. Start WebSocket server
cd websocket && npm start

# 6. Start Yii2 backend (in new terminal)
cd weblearn && php yii serve --port=8080

# 7. Open browser
# Teacher: http://localhost:8080/teacher/session.html
# Student: http://localhost:8080/student/join.html

# 8. Run stress test
node tests/stress-test.js
```

---

*Plan created: 2026-07-07*
*Last updated: 2026-07-07*