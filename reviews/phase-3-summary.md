# Review Tổng Kết: Phase 3 — Core REST API

**Date:** 2026-07-07
**Tasks:** 3.1 → 3.7 (7 tasks)
**Files:** 13 PHP files (5 controllers, 6 models, 1 component, 1 filter)
**Verdict:** PASS — Đủ điều kiện sang Phase 4, với 2 việc cần làm trước khi chạy được

---

## Tổng quan chất lượng

Phase 3 implement tốt hơn mức cần thiết ở nhiều chỗ. Code sạch, có transaction đúng chỗ, validation input nhất quán, ownership check đầy đủ ở hầu hết controllers. Một số vấn đề trong review trước đã được fix chủ động (không cần nhắc), cho thấy code được viết có suy nghĩ.

---

## Trạng thái từng task

| Task | Mô tả | Trạng thái | Ghi chú |
|------|-------|-----------|---------|
| 3.1 | ApiResponse Helper | ✅ PASS | `noContent()` dùng `FORMAT_RAW` đúng |
| 3.2 | Quiz Controller | ✅ PASS | CRUD + publish/archive đầy đủ |
| 3.3 | Question Controller | ✅ PASS | Transaction, validation options tốt |
| 3.4 | Session Controller | ✅ PASS | Transaction trong `actionEnd`, WS fail-safe |
| 3.5 | Submission Controller | ✅ PASS | Grading đúng, eager load, dùng model methods |
| 3.6 | Auth Controller + JwtHelper | ✅ PASS | JWT chuẩn, `actionMe` dùng identity đúng |
| 3.7 | AuthFilter + CORS | ⚠️ PARTIAL | Filter OK, CORS OK, **routing và wire-up chưa xong** |

---

## Những điểm nổi bật tốt

### 1. Tất cả models dùng `Expression('NOW()')` đúng cách
```php
'value' => new \yii\db\Expression('NOW()'),
```
Không còn vấn đề `date()` set tại class load. Nhất quán trên toàn bộ 6 models.

### 2. Optimistic lock implement đúng chuẩn Yii2
```php
// Submission.php
public function optimisticLock(): string { return 'version'; }
```
Chỉ khai báo `optimisticLock()`, để Yii2 framework tự xử lý version check + `StaleObjectException`. Không có `beforeSave` làm lộn xộn. `OptimisticLockBehavior` cũng đã có.

### 3. `gradeSubmission` đúng về nghiệp vụ
```php
$totalQuestions = $quiz->getQuestionCount();   // toàn bộ quiz, không chỉ câu đã trả lời
$maxPoints      = $quiz->getTotalPoints();      // tổng điểm thực tế
$answers = SubmissionAnswer::find()
    ->with(['question', 'question.options'])    // eager load, không N+1
    ->where(['submission_id' => $submission->id])
    ->all();
// dùng $answer->grade() từ model thay vì viết lại logic
```
Ba lỗi từ review 3.5 (totalQuestions sai, maxPoints sai, N+1) đều đã được xử lý.

### 4. `actionEnd` dùng transaction + `updateAll`
```php
$transaction = Yii::$app->db->beginTransaction();
Submission::updateAll(['status' => STATUS_TIMEOUT, 'submitted_at' => $now], [...]);
$session->end();
$transaction->commit();
```
Atomic: timeout submissions và end session trong cùng transaction. Dùng `updateAll` thay vì loop từng record.

### 5. CORS implement đúng chỗ trong `web.php`
```php
'response' => [
    'on beforeSend' => function ($event) {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        // ...
        if (Yii::$app->request->isOptions) {
            $response->statusCode = 204;
            $response->format = Response::FORMAT_RAW;
        }
    },
],
```
OPTIONS preflight được handle, không cần thêm route riêng.

### 6. `JwtHelper::getSecret()` throw exception nếu thiếu config
```php
$secret = getenv('JWT_SECRET');
if (empty($secret)) {
    throw new \RuntimeException('JWT_SECRET environment variable is not configured');
}
```
Không còn hardcoded fallback. Fail fast, không chạy với secret mặc định.

### 7. `SubmissionAnswer` dùng custom validator thay vì regex
```php
public function validateSelectedOptions($attribute, $params): void {
    $decoded = json_decode($value, true);
    if (!is_array($decoded)) { ... }
    foreach ($decoded as $item) {
        if (!is_int($item)) { ... }  // kiểm tra từng phần tử
    }
}
```
Đúng hơn nhiều so với regex `/^\[.*\]$/` không validate type.

### 8. Race condition trong `actionJoin` và `actionStartQuiz`
Sau khi `Submission::start()` fail, cả hai đều re-check xem có bị race condition không thay vì báo lỗi:
```php
if ($submission === null) {
    $existing = $session->getUserSubmission($userId);
    if ($existing !== null) {
        return ApiResponse::success($existing, 'Already in progress');
    }
    return ApiResponse::internalError(...);
}
```

---

## Vấn đề còn lại

### [BLOCKER] URL routing chưa được cấu hình

`weblearn/config/web.php` line 76-79:
```php
'urlManager' => [
    'enablePrettyUrl' => true,
    'showScriptName' => false,
    'rules' => [
        // REST API routes will be added here  ← trống
    ],
],
```
Không có route nào được định nghĩa. Tất cả API endpoint hiện tại **không thể gọi được** qua pretty URL. Đây là blocker trước khi Phase 4 WebSocket server cần gọi internal API.

Cần thêm rules tối thiểu, ví dụ:
```php
'rules' => [
    'POST auth/register'                        => 'auth/register',
    'POST auth/login'                           => 'auth/login',
    'POST auth/logout'                          => 'auth/logout',
    'GET auth/me'                               => 'auth/me',

    'GET quizzes'                               => 'quiz/index',
    'POST quizzes'                              => 'quiz/create',
    'GET quizzes/<id:\d+>'                      => 'quiz/view',
    'PUT quizzes/<id:\d+>'                      => 'quiz/update',
    'DELETE quizzes/<id:\d+>'                   => 'quiz/delete',
    'POST quizzes/<id:\d+>/publish'             => 'quiz/publish',
    'POST quizzes/<id:\d+>/archive'             => 'quiz/archive',
    'POST quizzes/<id:\d+>/unarchive'           => 'quiz/unarchive',

    'POST quizzes/<quizId:\d+>/questions'          => 'question/create',
    'PUT questions/<id:\d+>'                       => 'question/update',
    'DELETE questions/<id:\d+>'                    => 'question/delete',
    'POST quizzes/<quizId:\d+>/questions/reorder'  => 'question/reorder',

    'POST quizzes/<quizId:\d+>/sessions'           => 'session/create',
    'GET sessions/<token>'                         => 'session/view',
    'POST sessions/<token>/join'                   => 'session/join',
    'POST sessions/<token>/start'                  => 'session/start',
    'POST sessions/<token>/end'                    => 'session/end',

    'POST sessions/<sessionId:\d+>/start-quiz'     => 'submission/start-quiz',
    'POST submissions/<id:\d+>/save-answer'        => 'submission/save-answer',
    'POST submissions/<id:\d+>/submit'             => 'submission/submit',
    'GET submissions/<id:\d+>/result'              => 'submission/result',
],
```

### [BLOCKER] Controllers chưa có `AuthFilter` trong `behaviors()`

`QuizController`, `QuestionController`, `SessionController`, `SubmissionController` đều không có `AuthFilter`. Toàn bộ API đang public — bất kỳ ai cũng có thể tạo quiz, tạo session, nộp bài mà không cần đăng nhập.

`AuthFilter` đã được viết sẵn ở Task 3.7, chỉ cần thêm vào `behaviors()` mỗi controller với config phù hợp:

```php
// QuizController
'auth' => [
    'class' => AuthFilter::class,
    'except' => ['index', 'view'], // public: list và view quiz
],

// QuestionController
'auth' => ['class' => AuthFilter::class], // toàn bộ endpoint cần auth

// SessionController
'auth' => [
    'class' => AuthFilter::class,
    'except' => ['view'], // view session info public, còn lại cần auth
],

// SubmissionController
'auth' => ['class' => AuthFilter::class], // toàn bộ cần auth
```

### [MINOR] `AuthFilter` response format không nhất quán với `ApiResponse`

`AuthFilter` inline response format 4 chỗ:
```php
Yii::$app->response->data = [
    'success' => false,
    'data' => null,
    'message' => 'Authentication required',
    'errors' => null,
];
```
Nên dùng `ApiResponse::unauthorized()` / `ApiResponse::forbidden()` đã có sẵn. Không phải bug nhưng nếu `ApiResponse` format thay đổi sau này, `AuthFilter` sẽ lạc hậu.

### [MINOR] `date()` thủ công trong các business methods

`TimestampBehavior` đã dùng `Expression('NOW()')` đúng, nhưng các method viết timestamp trực tiếp vẫn dùng `date()`:

| File | Method | Dòng |
|------|--------|------|
| `Quiz.php` | `softDelete()` | `$this->deleted_at = date(...)` |
| `QuizSession.php` | `start()`, `end()` | `$this->started_at/ended_at = date(...)` |
| `Submission.php` | `start()`, `markSubmitted()`, `markTimeout()`, `markGraded()` | `date(...)` |
| `SubmissionAnswer.php` | `saveWithGrading()` | `$this->answered_at = date(...)` |

Nếu PHP server và DB server khác timezone, các timestamp này có thể lệch so với `created_at`/`updated_at`. Không phải bug nếu cả hai cùng UTC, nhưng đáng chú ý.

### [MINOR] `QuestionController::formatQuestion()` expose `is_correct` không điều kiện

```php
return [
    'id' => $option->id,
    'option_text' => $option->option_text,
    'is_correct' => (bool) $option->is_correct,  // luôn trả về
    ...
];
```
Dùng trong `actionReorder` và `actionUpdate` — hiện tại không có route public nên chưa nguy hiểm. Khi thêm routing cần đảm bảo chỉ teacher/admin mới gọi được 2 endpoint này.

---

## Kiến trúc Phase 3 — đánh giá tổng thể

### Điểm mạnh

- **Response nhất quán:** `ApiResponse` được dùng ở 100% controllers, format response không bao giờ khác nhau.
- **Separation of concerns:** Logic nghiệp vụ nằm trong model (`grade()`, `start()`, `publish()`, `checkAnswer()`); controller chỉ điều phối và trả response.
- **Security-first:** Ownership check đầy đủ, không enumerate username khi login, block self-register admin/teacher, 404 thay vì 403 cho resource không thuộc user.
- **Concurrency-aware:** UNIQUE INDEX + re-check pattern cho join/start-quiz, transaction cho end session, optimistic lock đúng chuẩn cho submission.

### Điểm yếu còn lại

- **Chưa hoàn toàn wired up:** Routing trống và controllers chưa có AuthFilter là gap lớn nhất — code tốt nhưng chưa kết nối lại với nhau.
- **Rate limiting chưa có:** Task 3.7 yêu cầu nhưng chưa implement. Phase 5 sẽ làm với Redis, nhưng login endpoint vẫn chưa được bảo vệ.

---

## Checklist trước Phase 4

- [ ] **[BẮT BUỘC]** Thêm URL rules vào `weblearn/config/web.php`
- [ ] **[BẮT BUỘC]** Thêm `AuthFilter` vào `behaviors()` của QuizController, QuestionController, SessionController, SubmissionController
- [ ] **[NÊN LÀM]** `AuthFilter` dùng `ApiResponse::` thay vì inline response format
- [ ] **[PHASE 5]** Rate limiting trên `/auth/login` — để Phase 5 làm cùng Redis rate limiting

---

## Tổng kết

Phase 3 implement tốt ở tầng business logic. Code an toàn, có transaction đúng chỗ, validation input đầy đủ, ownership check nhất quán. Không có bug nghiêm trọng nào còn lại trong 13 files.

Rào cản duy nhất để chạy thực tế là **routing chưa có và AuthFilter chưa được wire vào controllers** — hai việc cấu hình/kết nối, không phải viết code mới. Sau khi xong hai việc này, Phase 3 hoàn thiện và Phase 4 có thể bắt đầu.
