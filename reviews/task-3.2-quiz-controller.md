# Review: Task 3.2 — Quiz Controller (CRUD)

**File reviewed:** `weblearn/controllers/QuizController.php`, `weblearn/models/Quiz.php`
**Date:** 2026-07-07
**Status:** PASS với một số vấn đề cần fix trước production

---

## Tóm tắt

Task yêu cầu: `actionIndex`, `actionCreate`, `actionView`, `actionUpdate`, `actionDelete`, `actionPublish`. Implementation đã đủ yêu cầu và còn bổ sung `actionArchive`, `actionUnarchive`. Logic nhìn chung đúng, nhưng có một số vấn đề về security và correctness cần xử lý.

---

## Kết quả kiểm tra yêu cầu

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `actionIndex()` với pagination | ✅ | Có filter, sort, search |
| `actionCreate()` | ✅ | Validate + save |
| `actionView($id)` với questions | ✅ | Include questions + options |
| `actionUpdate($id)` | ✅ | Partial update, block nếu không phải draft |
| `actionDelete($id)` soft delete | ✅ | Dùng behavior |
| `actionPublish($id)` | ✅ | Check canPublish() |

---

## Điểm tốt

### 1. Partial update đúng chuẩn
`actionUpdate` chỉ cập nhật field nào có trong body:
```php
foreach ($fields as $field) {
    if (array_key_exists($field, $body)) {
        $quiz->$field = $body[$field];
    }
}
```
Hành vi đúng cho `PATCH` — client không cần gửi toàn bộ object.

### 2. Guard logic publish tốt
`canPublish()` kiểm tra cả status lẫn số câu hỏi — đúng yêu cầu nghiệp vụ "quiz phải có questions mới publish được".

### 3. Scope `findActive()` nhất quán
Cả controller và model đều dùng `Quiz::findActive()` thay vì viết điều kiện `deleted_at IS NULL` rải rác.

### 4. `formatQuiz()` tập trung serialize
Một nơi duy nhất để định nghĩa response shape, tránh inconsistency giữa các actions.

### 5. `allowedSorts` whitelist
```php
$allowedSorts = ['title', 'created_at', 'updated_at', 'duration_seconds'];
if (!in_array($sortField, $allowedSorts)) {
    $sortField = 'created_at';
}
```
Tốt — ngăn SQL injection qua sort parameter.

---

## Vấn đề cần xử lý

### [SECURITY] Hardcoded fallback `created_by = 1`
```php
$quiz->created_by = Yii::$app->user->id ?? 1; // Fallback for testing
```
Đây là security issue: nếu auth chưa implement, mọi quiz sẽ được tạo dưới user ID 1 mà không báo lỗi. Khi Task 3.6 (AuthController) xong, cần xóa `?? 1` và trả về 401 nếu chưa đăng nhập. Để nguyên code này đến production là rủi ro.

### [BUG] `actionPublish` logic kiểm tra ngược
```php
if (!$quiz->canPublish()) {
    if ($quiz->status !== Quiz::STATUS_DRAFT) {
        return ApiResponse::error('Quiz is not in draft status', null, 400);
    }
    return ApiResponse::error('Quiz must have at least 1 question to publish', null, 400);
}
```
`canPublish()` trả về `false` khi: (1) không phải draft, HOẶC (2) không có câu hỏi. Vào block `if (!canPublish())`, check `status !== DRAFT` được đặt bên trong — nhưng `canPublish()` đã check status rồi, nên khi vào block này mà status là DRAFT, nghĩa là không có câu hỏi. Logic không sai về kết quả nhưng rối và khó đọc. Nên tách thành:
```php
if ($quiz->status !== Quiz::STATUS_DRAFT) {
    return ApiResponse::error('Quiz is not in draft status', null, 400);
}
if ($quiz->getQuestions()->count() === 0) {
    return ApiResponse::error('Quiz must have at least 1 question to publish', null, 400);
}
$quiz->publish();
```

### [BUG] `actionDelete` check sai điều kiện
```php
if ($quiz->delete() !== false) {
    return ApiResponse::noContent();
}
return ApiResponse::internalError('Failed to delete quiz');
```
`ActiveRecord::delete()` trả về số rows bị ảnh hưởng (int) hoặc `false` khi lỗi. Khi soft delete thành công, nó trả về `1` — `1 !== false` là `true`, nên logic đúng. Tuy nhiên, nếu `SoftDeleteBehavior` override `delete()` trả về `true/false` thay vì số rows, check này vẫn đúng. Cần kiểm tra behavior đang dùng để đảm bảo không nhầm. Cách an toàn hơn: dùng `!== false`.

### [BUG] `actionView` expose `is_correct` cho student
```php
'is_correct' => (bool) $option->is_correct,
```
Endpoint `GET /quizzes/{id}` trả về đáp án đúng cho mọi caller. Nếu student có thể gọi endpoint này, họ biết hết đáp án trước khi thi. Cần kiểm tra role: teacher thấy `is_correct`, student không thấy (hoặc chỉ thấy sau khi nộp bài).

### [MINOR] `actionUpdate` không check authorization
Bất kỳ user nào (khi auth được implement) đều có thể update quiz của người khác. Cần check `$quiz->created_by === Yii::$app->user->id` hoặc role admin.

### [MINOR] `actionIndex` không check `created_by` hợp lệ
```php
if (!empty($params['created_by'])) {
    $query->andWhere(['created_by' => (int) $params['created_by']]);
}
```
Không có validation `created_by` phải là số nguyên dương. `(int) 'abc'` = `0` sẽ query `created_by = 0` — không trả về kết quả nhưng vẫn execute query thừa.

---

## Vấn đề trong Quiz model

### [BUG] `SoftDeleteBehavior` không có trong Yii2 core
```php
'softDelete' => [
    'class' => \yii\behaviors\SoftDeleteBehavior::class,
    ...
],
```
`yii\behaviors\SoftDeleteBehavior` không tồn tại trong Yii2 core. Package chuẩn là `yii2tech/ar-softdelete`. Nếu chưa cài, soft delete sẽ throw error khi gọi `delete()`. Cần verify package này có trong `composer.json`.

### [MINOR] `TimestampBehavior` dùng `date()` thay vì để Yii2 tự handle
```php
'timestamp' => [
    'class' => \yii\behaviors\TimestampBehavior::class,
    'value' => date('Y-m-d H:i:s'),
],
```
`value` được set một lần khi class load, không phải lúc save. Nên xóa `'value'` để Yii2 tự dùng `time()` (unix timestamp) hoặc dùng `\yii\db\Expression('NOW()')` cho datetime column:
```php
'value' => new \yii\db\Expression('NOW()'),
```

---

## N+1 Query tiềm ẩn

`formatQuiz()` gọi `$quiz->getQuestionCount()` và `$quiz->getActiveSessionsCount()` — cả hai đều là DB query riêng. Trong `actionIndex` với 20 items/page, sẽ có **40 extra queries** mỗi request. Về sau khi cần optimize, nên dùng `with(['questions', 'sessions'])` ở query chính và count từ relation đã eager-load.

---

## Gợi ý trước khi sang Task 3.3

1. **Quyết định ngay** về `created_by ?? 1` — hoặc xóa hoặc có kế hoạch xóa trước khi deploy.
2. **Verify** `SoftDeleteBehavior` package tồn tại — test `actionDelete` trước khi tiếp tục.
3. **Fix** `TimestampBehavior` value để timestamps chính xác.
4. `actionView` expose `is_correct` — có thể để nguyên tạm thời nếu phase này chưa có auth, nhưng cần nhớ fix ở Task 3.7 (API Middleware & Security).

---

## Kết luận

Structure tốt, đúng yêu cầu task. Vấn đề nghiêm trọng nhất là `SoftDeleteBehavior` có thể chưa tồn tại và `is_correct` bị lộ cho student. Hai vấn đề này cần kiểm tra trước khi dùng controller ở các task tiếp theo.
