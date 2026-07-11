# Review: Task 3.4 — Quiz Session Controller

**Files reviewed:** `weblearn/controllers/SessionController.php`, `weblearn/models/QuizSession.php`, `weblearn/models/Submission.php`
**Date:** 2026-07-07
**Status:** PASS với một số vấn đề security và correctness cần xử lý

---

## Tóm tắt

Task yêu cầu: `actionCreate`, `actionView`, `actionJoin`, `actionStart`, `actionEnd`. Cả 5 đều có mặt và logic lifecycle đúng. Điểm nổi bật là `notifyWebSocket` fail-safe (không trả lỗi cho client nếu WS unreachable) và optimistic lock trong Submission model. Có một số vấn đề về authorization, race condition khi join, và một bug nghiêm trọng trong `beforeSave`.

---

## Kết quả kiểm tra yêu cầu

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `actionCreate($quizId)` với unique token | ✅ | Guard published, auth check |
| `actionView($token)` | ✅ | Include quiz info, stats cho teacher |
| `actionJoin($token)` | ✅ | Check already joined, max attempts |
| `actionStart($token)` → Notify WS | ✅ | Notify qua cURL, log |
| `actionEnd($token)` → Force submit | ✅ | Mark timeout, notify WS, log |

---

## Điểm tốt

### 1. `notifyWebSocket` fail-safe đúng cách
```php
} catch (\Throwable $e) {
    ErrorLog::warning(...); // Log nhưng không throw
}
```
Nếu WebSocket server down, quiz vẫn start/end thành công ở DB. Đây là design quyết định đúng — WS chỉ là realtime layer, không nên block core operation.

### 2. `actionEnd` mark timeout trước khi end session
```php
foreach ($inProgress as $submission) {
    $submission->markTimeout();
}
if (!$session->end()) { ... }
```
Đúng thứ tự: xử lý submissions trước, sau đó mới đổi trạng thái session. Tránh race condition nếu có request join/submit chen vào giữa.

### 3. `actionJoin` check max_attempts đúng chỗ
Check `previousAttempts >= $quiz->max_attempts` trước khi tạo submission — ngăn vượt quá giới hạn từ đầu thay vì check sau.

### 4. `actionView` phân quyền thông tin thống kê
Teacher thấy stats, student không thấy — logic đúng về data scoping dù chưa có auth đầy đủ.

### 5. Token normalized về uppercase cả 2 phía
`findSessionByToken` gọi `strtoupper(token)`, `findByToken` cũng gọi `strtoupper` — client gõ chữ thường vẫn join được.

---

## Vấn đề cần xử lý

### [SECURITY/BUG] `actionStart` và `actionEnd` không check authorization
Bất kỳ authenticated user nào đều có thể start/end session của người khác. Cần check:
```php
if ($session->created_by !== Yii::$app->user->id) {
    return ApiResponse::forbidden('Only the session creator can start/end it');
}
```

### [SECURITY] Hardcoded fallback API key
```php
$apiKey = getenv('WS_INTERNAL_API_KEY') ?: 'internal_api_key_change_in_production';
```
Nếu env không set, fallback về một string cố định đã biết. Ai biết string này đều gọi được internal WS API. Nên throw exception hoặc return error nếu key không được cấu hình, không dùng fallback.

### [SECURITY] WebSocket URL hardcoded
```php
private string $wsBaseUrl = 'http://localhost:3001';
```
Nên đọc từ config/params thay vì hardcode — production sẽ có URL khác.

### [BUG NGHIÊM TRỌNG] Optimistic lock trong `Submission::beforeSave` đọc từ HTTP request body
```php
$oldVersion = Yii::$app->request->getBodyParam('version');
if ($oldVersion !== null && $this->version != $oldVersion) {
    $this->addError('version', self::OPTIMISTIC_LOCK_ERROR);
    return false;
}
```
Optimistic lock nên so sánh version hiện tại trong model với version trong DB, không phải với giá trị từ HTTP request. Cách implement này có vấn đề:
- Nếu client không gửi `version` trong body, `$oldVersion === null` → check bị bỏ qua hoàn toàn, lock vô hiệu.
- Nếu client gửi version tùy ý, họ có thể bypass lock bằng cách gửi version cao hơn.
- Yii2 đã có `optimisticLock()` method — trả về tên attribute là đủ, Yii2 tự xử lý check khi `save()`. Không cần override `beforeSave` thủ công.

Cách đúng: chỉ cần `optimisticLock()` trả về `'version'`, Yii2 lo phần còn lại. Xóa toàn bộ `beforeSave` override.

### [BUG] Race condition khi join đồng thời
```php
if ($session->hasUserJoined($userId)) { // ← check
    return ... 'Already joined';
}
// ... khoảng cách giữa check và insert
$submission = Submission::start($session->id, $userId); // ← insert
```
Nếu 2 request của cùng 1 user join đồng thời, cả hai đều pass check `hasUserJoined` vì chưa có record. Kết quả: 2 submission cho cùng user trong cùng session. Cần `UNIQUE INDEX (session_id, user_id)` ở DB và handle duplicate key error khi `save()` fail.

### [BUG] `actionEnd` không dùng transaction
```php
foreach ($inProgress as $submission) {
    $submission->markTimeout(); // ← có thể fail giữa chừng
}
if (!$session->end()) { ... }
```
Nếu loop timeout ở submission thứ 5/20 (do exception), session vẫn bị end nhưng 15 submission còn lại không được mark timeout — data inconsistent. Nên bọc trong transaction.

### [MINOR] `generateToken` có thể loop vô hạn lý thuyết
```php
while (static::find()->where(['token' => $this->token])->exists()) {
    $this->token = ...
}
```
Với 8 ký tự alphanumeric = 36^8 ≈ 2.8 tỷ combinations, trên thực tế không bao giờ loop quá 1-2 lần. Nhưng không có giới hạn vòng lặp — có thể thêm counter và throw nếu quá N lần để an toàn.

---

## Vấn đề trong Models

### [BUG] `hasTimeExpired()` trả `false` khi session không active
```php
public function hasTimeExpired(): bool
{
    $remaining = $this->getRemainingTime();
    return $remaining === 0; // ← getRemainingTime() trả null nếu không active
}
```
`getRemainingTime()` trả `null` nếu session không active. `null === 0` là `false`, nên một session đã ended sẽ báo "chưa hết giờ". Cần:
```php
return $remaining !== null && $remaining === 0;
```

### [MINOR] `QuizSession::findActive()` bao gồm cả WAITING
```php
public static function findActive(): \yii\db\ActiveQuery
{
    return static::find()->where(['status' => [self::STATUS_WAITING, self::STATUS_ACTIVE]]);
}
```
Tên `findActive` nhưng lại trả cả `waiting` — có thể gây nhầm lẫn khi dùng. Đây có thể là design intentional (active = chưa kết thúc), nhưng nên comment rõ để tránh misread.

### [MINOR] `TimestampBehavior` với `date()` — lặp lại lần 3
Cùng vấn đề trong `QuizSession` và `Submission`. Nên fix đồng loạt tất cả models trong một lần.

---

## N+1 Query trong `actionEnd`

```php
$inProgress = Submission::find()
    ->where(['session_id' => $session->id, 'status' => Submission::STATUS_IN_PROGRESS])
    ->all();

foreach ($inProgress as $submission) {
    $submission->markTimeout(); // ← mỗi cái 1 UPDATE query
}
```
Với 1000 students, đây là 1000 UPDATE riêng lẻ. Khi `actionEnd` là thời điểm tải cao nhất (mọi người submit cùng lúc), đây sẽ là bottleneck. Có thể dùng `Submission::updateAll(['status' => STATUS_TIMEOUT, ...], [...])` cho bulk update — tuy nhiên `markTimeout()` cũng set `time_taken_seconds` cho từng record, nên cần cân nhắc có cần field đó không khi timeout.

---

## Gợi ý trước khi sang Task 3.5

1. **Fix ngay**: `Submission::beforeSave` optimistic lock — xóa toàn bộ, chỉ giữ `optimisticLock()` method, để Yii2 tự xử lý.
2. **Fix ngay**: `actionEnd` cần transaction.
3. **Fix ngay**: `hasTimeExpired()` null comparison bug.
4. **Thêm DB constraint**: `UNIQUE INDEX (session_id, user_id)` trong `submissions` table để làm safety net cho race condition khi join.
5. **Trước production**: Xóa hardcoded WS API key fallback.

---

## Kết luận

Logic lifecycle session đúng và đầy đủ. `notifyWebSocket` fail-safe là thiết kế tốt. Vấn đề nghiêm trọng nhất là `beforeSave` optimistic lock implement sai — không chỉ không hoạt động mà còn có thể bị exploit. `actionEnd` thiếu transaction cũng cần fix trước khi Phase 5 (concurrency) bắt đầu.
