# 🔗 Task Dependencies & Impact Analysis

## Mục đích

File này mô tả mối quan hệ giữa các tasks. Khi một task cần sửa logic, các task dependent cũng cần được test lại.

**Legend:**
- ➡️ **Depends on**: Task A ➡️ Task B = Task B phụ thuộc vào Task A
- ⬅️ **Impacts**: Task A ⬅️ Task B = Nếu sửa Task A, phải test lại Task B
- 🔄 **Must Re-test**: Danh sách tasks cần test lại khi sửa task này

---

## 📊 Dependency Matrix

### Phase 1: Infrastructure Setup

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **1.1 Docker Compose** | None | 1.2, 1.3, 2.1, All | 🔴 Critical |
| **1.2 Yii2 Init** | 1.1 | 1.3, 2.2-2.5, 3.1-3.7 | 🔴 Critical |
| **1.3 Redis Config** | 1.1, 1.2 | 4.2, 5.1-5.5, 6.2, 7.1 | 🟡 High |
| **1.4 Node.js WS** | 1.1 | 4.1-4.6, 8.4 | 🟡 High |

#### 🔄 Must Re-test khi sửa Task 1.1:
```
Task 1.1 modified → Re-test ALL tasks (infrastructure change)
```

#### 🔄 Must Re-test khi sửa Task 1.2:
```
Task 1.2 modified → Re-test:
├── Task 1.3: Redis Config (depends on Yii2 structure)
├── Task 2.2-2.5: All Models (depends on Yii2 ActiveRecord)
├── Task 3.1-3.7: All Controllers (depends on Yii2 framework)
├── Task 5.2: ConcurrencyService (depends on Yii2 components)
├── Task 6.2: Submission Flow (depends on Yii2)
└── Task 7.1: Monolog Component (depends on Yii2)
```

---

### Phase 2: Database & Models

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **2.1 Schema Design** | 1.1 | 2.2-2.5, 3.2-3.5, 5.4, 6.3 | 🔴 Critical |
| **2.2 User Model** | 1.2, 2.1 | 3.6, 3.7, 8.2 | 🟡 High |
| **2.3 Quiz & Question** | 1.2, 2.1 | 3.2, 3.3, 4.3, 6.1 | 🟡 High |
| **2.4 Session & Submission** | 1.2, 2.1, 2.3 | 3.4, 3.5, 5.3, 5.4, 6.2 | 🟡 High |
| **2.5 Error Log Model** | 1.2, 2.1 | 7.1, 7.3 | 🟢 Medium |

#### 🔄 Must Re-test khi sửa Task 2.1 (Schema):
```
Task 2.1 modified → Re-test:
├── Task 2.2: User Model (table structure changed)
├── Task 2.3: Quiz & Question Models (relations changed)
├── Task 2.4: Session & Submission Models (columns changed)
├── Task 2.5: Error Log Model
├── Task 3.2: Quiz Controller (model usage)
├── Task 3.3: Question Controller
├── Task 3.4: Session Controller
├── Task 3.5: Submission Controller
├── Task 5.4: DB Transaction Strategy (lock on tables)
├── Task 6.1: Scoring Service (read from DB)
└── Task 6.3: Result API (query joins)
```

#### 🔄 Must Re-test khi sửa Task 2.3 (Quiz & Question Models):
```
Task 2.3 modified → Re-test:
├── Task 3.2: Quiz Controller
├── Task 3.3: Question Controller
├── Task 3.4: Session Controller (uses Quiz model)
├── Task 4.3: Quiz Events (question data flow)
├── Task 5.1: Redis Lua - calculateScore.lua (reads correct answers)
├── Task 6.1: Scoring Service (loads questions + options)
└── Task 8.2-8.3: Frontend (displays questions)
```

#### 🔄 Must Re-test khi sửa Task 2.4 (Session & Submission Models):
```
Task 2.4 modified → Re-test:
├── Task 3.4: Session Controller
├── Task 3.5: Submission Controller
├── Task 4.3: Quiz Events (save answer to session)
├── Task 5.1: Redis Lua - submitQuiz.lua (submission lock)
├── Task 5.3: Submission Worker (processes submissions)
├── Task 5.4: DB Transaction (optimistic lock on submission)
├── Task 6.2: Submission Flow Integration
├── Task 6.3: Result API
└── Task 6.4: Real-time Result Broadcasting
```

---

### Phase 3: Core REST API

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **3.1 API Response** | 1.2 | 3.2-3.7, All API consumers | 🟡 High |
| **3.2 Quiz Controller** | 1.2, 2.3, 3.1 | 3.4, 4.3, 8.2 | 🟡 High |
| **3.3 Question Controller** | 1.2, 2.3, 3.1 | 3.2, 4.3, 5.1, 6.1 | 🟡 High |
| **3.4 Session Controller** | 1.2, 2.3, 2.4, 3.1 | 3.5, 4.1, 4.3, 4.5, 8.2, 8.3 | 🔴 Critical |
| **3.5 Submission Controller** | 1.2, 2.4, 3.1 | 5.2, 5.3, 6.2, 8.3 | 🔴 Critical |
| **3.6 Auth Controller** | 1.2, 2.2, 3.1 | 3.7, 4.1, 8.2, 8.3 | 🟡 High |
| **3.7 Middleware & Security** | 1.2, 2.2, 3.1, 3.6 | All protected endpoints | 🟡 High |

#### 🔄 Must Re-test khi sửa Task 3.4 (Session Controller):
```
Task 3.4 modified → Re-test:
├── Task 3.5: Submission Controller (depends on session)
├── Task 4.1: Socket.io Server (auth uses session)
├── Task 4.3: Quiz Events (join/start/end session)
├── Task 4.5: Internal API (sync with session)
├── Task 5.2: ConcurrencyService (session check in Lua)
├── Task 6.2: Submission Flow (session validation)
├── Task 8.2: Teacher Dashboard (create/start session)
└── Task 8.3: Student Quiz Page (join session)
```

#### 🔄 Must Re-test khi sửa Task 3.5 (Submission Controller):
```
Task 3.5 modified → Re-test:
├── Task 5.2: ConcurrencyService (submit endpoint)
├── Task 5.3: Submission Worker (processes submissions)
├── Task 6.2: Submission Flow Integration
├── Task 6.3: Result API (reads submission data)
├── Task 6.4: Real-time Result (submission complete)
└── Task 8.3: Student Quiz Page (submit button)
```

#### 🔄 Must Re-test khi sửa Task 3.6 (Auth Controller):
```
Task 3.6 modified → Re-test:
├── Task 3.7: Middleware (token validation)
├── Task 4.1: Socket.io Server (uses auth)
├── Task 8.2: Teacher Dashboard (login flow)
└── Task 8.3: Student Quiz Page (login flow)
```

---

### Phase 4: WebSocket Server

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **4.1 Socket.io Core** | 1.4, 3.6 | 4.2-4.6, 8.3, 8.4 | 🔴 Critical |
| **4.2 Timer Manager** | 1.3, 4.1 | 4.3, 4.4, 8.3, 8.4 | 🔴 Critical |
| **4.3 Quiz Events** | 1.3, 2.3, 2.4, 4.1, 4.2 | 5.2, 6.2, 6.4, 8.3, 8.4 | 🔴 Critical |
| **4.4 Reconnection** | 1.3, 4.1, 4.2, 4.3 | 8.4 | 🟡 High |
| **4.5 Internal API** | 4.1, 4.2, 4.3 | 5.3, 6.2, 6.4 | 🟡 High |
| **4.6 Documentation** | 4.1-4.5 | 8.4 | 🟢 Low |

#### 🔄 Must Re-test khi sửa Task 4.1 (Socket.io Core):
```
Task 4.1 modified → Re-test:
├── Task 4.2: Timer Manager (runs on socket server)
├── Task 4.3: Quiz Events (event handlers)
├── Task 4.4: Reconnection (connection handling)
├── Task 4.5: Internal API (same server)
├── Task 6.4: Real-time Result (websocket emit)
├── Task 8.3: Student Quiz Page (websocket client)
└── Task 8.4: Realtime Integration (all WS features)
```

#### 🔄 Must Re-test khi sửa Task 4.2 (Timer Manager):
```
Task 4.2 modified → Re-test:
├── Task 4.3: Quiz Events (start/end triggers timer)
├── Task 4.4: Reconnection (get remaining time)
├── Task 4.5: Internal API (sync timer)
├── Task 5.2: ConcurrencyService (timer expiry check)
├── Task 6.2: Submission Flow (timeout force submit)
├── Task 8.3: Student Quiz Page (countdown display)
└── Task 8.4: Realtime Integration (timer sync)
```

#### 🔄 Must Re-test khi sửa Task 4.3 (Quiz Events):
```
Task 4.3 modified → Re-test:
├── Task 4.4: Reconnection (state recovery)
├── Task 4.5: Internal API (broadcast events)
├── Task 5.2: ConcurrencyService (answer save via WS)
├── Task 6.2: Submission Flow (submit via WS)
├── Task 6.4: Real-time Result (result event)
├── Task 8.3: Student Quiz Page (all quiz interactions)
└── Task 8.4: Realtime Integration (all events)
```

---

### Phase 5: Concurrency Layer (KEY FEATURE)

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **5.1 Redis Lua Scripts** | 1.3, 2.1, 2.3, 2.4 | 5.2, 5.3, 6.1, 6.2, 9.3 | 🔴 Critical |
| **5.2 Concurrency Service** | 1.3, 5.1 | 3.5, 4.3, 6.2, 8.3 | 🔴 Critical |
| **5.3 Submission Worker** | 1.3, 2.4, 4.5, 5.1 | 6.2, 6.4, 7.3 | 🔴 Critical |
| **5.4 DB Transaction** | 2.1, 2.4, 5.3 | 5.3, 6.2 | 🔴 Critical |
| **5.5 Rate Limiting** | 1.3, 3.7 | 3.5, 5.2, 8.3 | 🟡 High |

#### 🔄 Must Re-test khi sửa Task 5.1 (Redis Lua Scripts):
```
Task 5.1 modified → Re-test:
├── Task 5.2: ConcurrencyService (calls Lua scripts)
├── Task 5.3: Submission Worker (uses queue from Lua)
├── Task 6.1: Scoring Service (uses calculateScore.lua)
├── Task 6.2: Submission Flow (uses submitQuiz.lua)
├── Task 8.3: Student Quiz Page (answer save uses Lua)
└── Task 9.3: Stress Test (tests concurrency)
```

**⚠️ CRITICAL:** Sửa Lua scripts phải test lại stress test (Task 9.3)!

#### 🔄 Must Re-test khi sửa Task 5.2 (Concurrency Service):
```
Task 5.2 modified → Re-test:
├── Task 3.5: Submission Controller (uses ConcurrencyService)
├── Task 4.3: Quiz Events (save answer uses service)
├── Task 6.2: Submission Flow (submit uses service)
├── Task 8.3: Student Quiz Page (indirect via API)
└── Task 9.3: Stress Test (core concurrency logic)
```

#### 🔄 Must Re-test khi sửa Task 5.3 (Submission Worker):
```
Task 5.3 modified → Re-test:
├── Task 6.2: Submission Flow (worker processes submissions)
├── Task 6.4: Real-time Result (worker triggers notification)
├── Task 7.3: Logging (worker logs processing)
└── Task 9.3: Stress Test (queue + worker under load)
```

#### 🔄 Must Re-test khi sửa Task 5.4 (DB Transaction):
```
Task 5.4 modified → Re-test:
├── Task 5.3: Submission Worker (uses transaction)
├── Task 6.2: Submission Flow (transaction wrapper)
└── Task 9.3: Stress Test (deadlock detection)
```

---

### Phase 6: Scoring & Submission

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **6.1 Scoring Service** | 2.3, 2.4, 5.1 | 5.3, 6.2, 6.3, 6.4 | 🔴 Critical |
| **6.2 Submission Flow** | 3.5, 4.2, 4.3, 4.5, 5.2, 5.3, 5.4, 6.1 | 6.3, 6.4, 8.3 | 🔴 Critical |
| **6.3 Result API** | 2.4, 6.1, 6.2 | 8.2, 8.3 | 🟡 High |
| **6.4 Real-time Result** | 4.1, 4.5, 5.3, 6.1, 6.2 | 8.2, 8.3 | 🟡 High |

#### 🔄 Must Re-test khi sửa Task 6.1 (Scoring Service):
```
Task 6.1 modified → Re-test:
├── Task 5.3: Submission Worker (calls scoring)
├── Task 6.2: Submission Flow (uses scoring result)
├── Task 6.3: Result API (returns score)
├── Task 6.4: Real-time Result (emits score)
├── Task 8.2: Teacher Dashboard (statistics)
└── Task 8.3: Student Quiz Page (view result)
```

**⚠️ SCORING BUG = WRONG RESULTS!** Test carefully with edge cases.

#### 🔄 Must Re-test khi sửa Task 6.2 (Submission Flow):
```
Task 6.2 modified → Re-test:
├── Task 6.3: Result API (depends on submission data)
├── Task 6.4: Real-time Result (triggers on submission)
├── Task 8.3: Student Quiz Page (submit button flow)
└── Task 9.2: End-to-End Test (full submission flow)
```

---

### Phase 7: Logging & Monitoring

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **7.1 Monolog Setup** | 1.2 | 7.2, 7.3, All logging | 🟡 High |
| **7.2 Log Processors** | 7.1 | 7.3 | 🟢 Medium |
| **7.3 Log Points** | 7.1, 7.2, 3.2-3.5, 4.3, 5.2, 5.3 | 7.4, 9.2 | 🟡 High |
| **7.4 Log Viewer API** | 7.1, 7.3, 3.1 | None | 🟢 Low |

#### 🔄 Must Re-test khi sửa Task 7.1 (Monolog Setup):
```
Task 7.1 modified → Re-test:
├── Task 7.2: Log Processors (depends on monolog)
├── Task 7.3: Log Points (all logging uses monolog)
└── Task 7.4: Log Viewer API (reads logs)
```

#### 🔄 Must Re-test khi sửa Task 7.3 (Log Points):
```
Task 7.3 modified → Re-test:
├── Task 7.4: Log Viewer API (expects log format)
├── Task 3.2-3.5: Controllers (if log calls changed)
├── Task 4.3: Quiz Events (if log calls changed)
├── Task 5.2: ConcurrencyService (if log calls changed)
├── Task 5.3: Worker (if log calls changed)
└── Task 9.2: End-to-End Test (verify logs in flow)
```

---

### Phase 8: Frontend

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **8.1 Shared JS Modules** | None | 8.2, 8.3, 8.4 | 🟡 High |
| **8.2 Teacher Dashboard** | 8.1, 3.2, 3.4, 3.6, 4.1, 6.3, 6.4 | 9.2 | 🟡 High |
| **8.3 Student Quiz Page** | 8.1, 3.4, 3.5, 4.1-4.4, 5.2, 6.2, 6.4 | 9.2 | 🔴 Critical |
| **8.4 Realtime Integration** | 8.1, 4.1-4.5, 8.3 | 9.2 | 🔴 Critical |
| **8.5 UI Polish** | 8.2, 8.3, 8.4 | 9.2 | 🟢 Low |

#### 🔄 Must Re-test khi sửa Task 8.1 (Shared JS Modules):
```
Task 8.1 modified → Re-test:
├── Task 8.2: Teacher Dashboard (imports modules)
├── Task 8.3: Student Quiz Page (imports modules)
├── Task 8.4: Realtime Integration (uses WS client)
└── Task 9.2: End-to-End Test (frontend flow)
```

#### 🔄 Must Re-test khi sửa Task 8.3 (Student Quiz Page):
```
Task 8.3 modified → Re-test:
├── Task 8.4: Realtime Integration (integrates with quiz page)
└── Task 9.2: End-to-End Test (student flow)
```

#### 🔄 Must Re-test khi sửa Task 8.4 (Realtime Integration):
```
Task 8.4 modified → Re-test:
├── Task 9.2: End-to-End Test (realtime features)
└── Task 9.3: Stress Test (websocket connections)
```

---

### Phase 9: Integration & Test

| Task | Dependencies | Dependent Tasks | Impact Level |
|------|-------------|-----------------|--------------|
| **9.1 Demo Data Seeder** | 2.1-2.5, 3.2-3.6 | 9.2 | 🟢 Low |
| **9.2 End-to-End Test** | All Phase 1-8 | 9.4 | 🔴 Critical |
| **9.3 Stress Test** | All Phase 1-8, especially 5.1-5.4 | 9.4 | 🔴 Critical |
| **9.4 Documentation** | All | None | 🟢 Low |

#### 🔄 Must Re-test khi sửa bất kỳ Task nào trong Phase 1-8:
```
Any Task in Phase 1-8 modified → Re-test:
└── Task 9.2: End-to-End Test (full flow verification)
```

#### 🔄 Must Re-test khi sửa các Task liên quan Concurrency:
```
Task 5.1-5.4 or related backend modified → Re-test:
└── Task 9.3: Stress Test (concurrency verification)
```

---

## 🔴 Critical Path

Đây là các tasks quan trọng nhất, nếu thay đổi sẽ ảnh hưởng lớn đến nhiều tasks khác:

```
Task 1.1 (Docker) ──────────────────────────────────────────► ALL
Task 1.2 (Yii2 Init) ───────────────────────────────────────► Most backend
Task 2.1 (Schema Design) ───────────────────────────────────► All models + DB operations
Task 3.4 (Session Controller) ──────────────────────────────► Quiz flow
Task 3.5 (Submission Controller) ───────────────────────────► Submission flow
Task 4.1 (Socket.io Core) ──────────────────────────────────► All realtime
Task 4.2 (Timer Manager) ───────────────────────────────────► Countdown
Task 4.3 (Quiz Events) ──────────────────────────────────────► Quiz interactions
Task 5.1 (Redis Lua Scripts) ────────► Concurrency handling ⭐ KEY FEATURE
Task 5.2 (Concurrency Service) ──────► Concurrency handling ⭐ KEY FEATURE
Task 5.3 (Submission Worker) ─────────► Queue processing     ⭐ KEY FEATURE
Task 6.1 (Scoring Service) ──────────► Score calculation
Task 6.2 (Submission Flow) ───────────► Complete submission flow
Task 8.3 (Student Quiz Page) ────────► User-facing
Task 8.4 (Realtime Integration) ─────► User experience
Task 9.2 (E2E Test) ──────────────────► Verification
Task 9.3 (Stress Test) ───────────────► Concurrency verification ⭐ KEY FEATURE
```

---

## 📋 Quick Re-test Checklist

### Khi sửa Schema/Database (Task 2.1):
- [ ] All Models (2.2-2.5)
- [ ] All Controllers (3.2-3.5)
- [ ] Scoring Service (6.1)
- [ ] Result API (6.3)
- [ ] E2E Test (9.2)

### Khi sửa Redis Lua Scripts (Task 5.1):
- [ ] ConcurrencyService (5.2)
- [ ] Submission Worker (5.3)
- [ ] Scoring Service (6.1)
- [ ] Submission Flow (6.2)
- [ ] **Stress Test (9.3) ⚠️ REQUIRED**

### Khi sửa WebSocket/Timer (Task 4.1-4.2):
- [ ] Quiz Events (4.3)
- [ ] Reconnection (4.4)
- [ ] Realtime Integration (8.4)
- [ ] Student Quiz Page (8.3)
- [ ] E2E Test (9.2)

### Khi sửa Scoring Logic (Task 6.1):
- [ ] Submission Worker (5.3)
- [ ] Submission Flow (6.2)
- [ ] Result API (6.3)
- [ ] Real-time Result (6.4)
- [ ] Teacher Dashboard (8.2)
- [ ] Student Quiz Page (8.3)
- [ ] **E2E Test (9.2) ⚠️ REQUIRED**

### Khi sửa Frontend API Client (Task 8.1):
- [ ] Teacher Dashboard (8.2)
- [ ] Student Quiz Page (8.3)
- [ ] Realtime Integration (8.4)
- [ ] E2E Test (9.2)

---

## 🔄 Circular Dependencies

Không có circular dependencies trong thiết kế này. Tất cả dependencies đều là DAG (Directed Acyclic Graph).

---

## 📊 Test Priority Matrix

| Impact | Tasks to Test |
|--------|---------------|
| **Critical** | Always test E2E (9.2) + Stress Test (9.3) |
| **High** | Test dependent controllers + services |
| **Medium** | Test related features |
| **Low** | Documentation only |

---

## 💡 Best Practices

1. **Trước khi sửa task:** Xem danh sách dependent tasks
2. **Sau khi sửa task:** Test task đó + tất cả dependent tasks
3. **Sửa critical tasks:** Chạy E2E test (9.2) để verify
4. **Sửa concurrency tasks:** **BẮT BUỘC** chạy stress test (9.3)
5. **Update documentation** nếu logic thay đổi

---

*Document created: 2026-07-07*
*Last updated: 2026-07-07*