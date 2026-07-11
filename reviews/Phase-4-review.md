# Code Review

---

## Phase 4: WebSocket Server

**Ngày review:** 2026-07-07  
**Files reviewed:**
- `websocket/server.js`
- `websocket/config.js`
- `websocket/lib/TimerManager.js`
- `websocket/handlers/quizHandler.js`
- `websocket/routes/internal.js`
- `websocket/WEBSOCKET_EVENTS.md`

---

### 🔴 Critical (Logic Bug)

#### 1. Destructuring sai trong `getSubmittedCount()` — `quizHandler.js:1003`

```js
// SAI: data = userId (key), không phải object value
for (const [ data] of this.sessionRooms.get(sessionId)) {

// ĐÚNG:
for (const [userId, data] of this.sessionRooms.get(sessionId)) {
```

`sessionRooms` là `Map`, iterate ra `[key, value]`. Destructure `[ data]` chỉ lấy key (là userId string), nên `data.submitted` luôn `undefined` → submitted count luôn bằng 0. Teacher không bao giờ thấy đúng số người đã nộp bài.

---

#### 2. Race condition trong submission lock — `quizHandler.js:648-661`

```js
const locked = await this.redis.get(submissionLockKey);  // check
if (locked) { return error; }
await this.redis.set(submissionLockKey, '1');             // set (không atomic!)
```

Hai request đồng thời cùng đọc trước khi set → cả hai đều pass → double submission. Cần thay bằng:

```js
const locked = await this.redis.set(submissionLockKey, '1', 'NX', 'EX', 3600);
if (!locked) { return socket.emit('error', { code: 'ALREADY_SUBMITTED' }); }
```

Đây là core feature của platform (chống double submission), cần fix ngay.

---

#### 3. Double emit `quiz:started` — `TimerManager.js:110` và `quizHandler.js:336`

`TimerManager.startTimer()` emit `quiz:started` tại dòng 110. Sau đó `QuizHandler.handleStart()` lại emit `quiz:started` lần nữa tại dòng 336. Client nhận event 2 lần mỗi khi quiz bắt đầu → timer UI có thể bị reset hoặc chạy đôi.

**Fix:** Bỏ emit trong `TimerManager.startTimer()`, chỉ giữ lại ở `QuizHandler.handleStart()` vì nơi đó có đủ context (startedBy, participantsCount).

---

### 🟠 Security

#### 4. Unauthenticated socket có thể spoof userId — `server.js:119`, `quizHandler.js:109`

```js
// server.js - cho phép kết nối không cần JWT
socket.isAuthenticated = false;
return next(); // pass!

// quizHandler.js - fallback sang userId từ payload của client
const effectiveUserId = socket.userId || userId;
```

User không có JWT vẫn kết nối được, sau đó tự truyền `userId` bất kỳ qua `quiz:join` payload để giả mạo người dùng khác. Cần reject kết nối không có token, hoặc ít nhất không cho phép join session nếu `!socket.isAuthenticated`.

---

#### 5. JWT secret fallback hardcoded — `server.js:127`

```js
const jwtSecret = process.env.JWT_SECRET || config.jwtSecret || 'your_jwt_secret_key';
```

Nếu không set env var, server dùng secret mặc định `'your_jwt_secret_key'`. Bất kỳ ai biết secret này đều có thể tự ký JWT hợp lệ. Nên throw error khi không có secret:

```js
const jwtSecret = process.env.JWT_SECRET;
if (!jwtSecret) throw new Error('JWT_SECRET env var is required');
```

---

### 🟡 Design Issues

#### 6. `/sync-timer` không tạo tick interval — `internal.js:60-97`

```js
// Chỉ write Redis, không start setInterval
await redis.set(key, endTime);
```

Khi Yii2 gọi `/sync-timer`, server chỉ lưu endTime vào Redis nhưng không chạy tick interval. Clients sẽ không nhận được `quiz:tick` mỗi giây. Nên dùng `timerManager.startTimer()` thay vì write Redis thủ công, hoặc đổi tên route thành `/update-timer` và document rõ đây chỉ là sync state, không start timer.

---

#### 7. Force-submit user cụ thể nhưng broadcast cả room — `internal.js:712`

```js
if (userId) {
  io.to(`session:${sessionId}`).emit('quiz:force-submit', { userId, ... }); // toàn room!
}
```

Tất cả participants đều nhận event, client phải tự check `userId` để biết có phải mình không. Nên gửi riêng cho socket của user đó:

```js
const participant = quizHandler.getParticipants(sessionId).find(p => p.userId === userId);
const socket = io.sockets.sockets.get(participant.socketId);
if (socket) socket.emit('quiz:force-submit', { userId, reason, forcedAt: Date.now() });
```

---

### ⚪ Minor

#### 8. Dead code: `stateKeyPrefix` — `TimerManager.js:31`

```js
this.stateKeyPrefix = config.timer?.stateKeyPrefix || 'timer:state:'; // được lưu
// nhưng getStateKey() không dùng stateKeyPrefix, dùng this.keyPrefix luôn
return `${this.keyPrefix}${sessionId}:state`;
```

Xóa `stateKeyPrefix` khỏi constructor và config.

---

#### 9. Timer key không có TTL — `TimerManager.js:79`

```js
await this.redis.set(this.getTimerKey(sessionId), endTime); // không có expiry
```

State key có TTL 1h nhưng timer key thì không → tích lũy stale keys. Thêm `await this.redis.expire(this.getTimerKey(sessionId), 3600)` sau khi set.

---

#### 10. Fire-and-forget Redis ops trong `stopTimer()` — `TimerManager.js:217-225`

```js
this.redis.get(...).then(state => {
  this.redis.set(...); // không await, không catch errors
});
```

Hàm `stopTimer()` là sync và return `true` trước khi Redis write xong. Lỗi Redis bị bỏ qua hoàn toàn. Nên convert `stopTimer()` sang `async` hoặc ít nhất thêm `.catch()`.

---

### Tổng kết

| Mức độ | Số lượng | Issues |
|--------|----------|--------|
| 🔴 Critical | 3 | #1, #2, #3 |
| 🟠 Security | 2 | #4, #5 |
| 🟡 Design | 2 | #6, #7 |
| ⚪ Minor | 3 | #8, #9, #10 |

**Cần fix trước khi tiếp tục Phase 5:** #1 (submitted count sai), #2 (race condition double submission), #3 (double event).
