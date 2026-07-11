# Review: Task 3.3 — Question Controller

**Files reviewed:** `weblearn/controllers/QuestionController.php`, `weblearn/models/Question.php`, `weblearn/models/QuestionOption.php`
**Date:** 2026-07-07
**Status:** PASS với một số vấn đề cần chú ý

---

## Tóm tắt

Task yêu cầu: `actionCreate($quizId)`, `actionUpdate($id)`, `actionDelete($id)`, `actionReorder()`. Implementation đủ yêu cầu. Điểm nổi bật là dùng transaction đúng chỗ và validate business rules (số đáp án đúng theo question type). Tuy nhiên có một số bug logic đáng chú ý.

---

## Kết quả kiểm tra yêu cầu

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `actionCreate($quizId)` với options | ✅ | Transaction, validate correct count |
| `actionUpdate($id)` | ✅ | Partial update, replace options |
| `actionDelete($id)` | ✅ | Guard quiz status |
| `actionReorder()` | ✅ | Validate IDs belong to quiz |

---

## Điểm tốt

### 1. Transaction đúng nơi, đúng cách
`actionCreate` và `actionUpdate` đều dùng transaction bọc question + options, với `rollBack()` ở mọi nhánh lỗi và catch `\Throwable`. Đây là pattern đúng cho atomic operations.

### 2. Validate business rule sau khi insert, trước khi commit
```php
$correctCount = count(array_filter($createdOptions, fn($o) => $o['is_correct']));
if ($question->isSingleChoice() && $correctCount !== 1) {
    $transaction->rollBack();
    return ApiResponse::validationError(...);
}
```
Kiểm tra số đáp án đúng *sau khi* đã insert options nhưng *trước khi* commit — đúng logic. Tránh tình trạng lưu được câu hỏi nhưng options không hợp lệ.

### 3. `actionReorder` validate ownership
```php
foreach ($order as $qId) {
    if (!in_array((int) $qId, $existingIds)) {
        return ApiResponse::validationError(...);
    }
}
```
Ngăn user reorder câu hỏi của quiz khác bằng cách inject ID.

### 4. `Question::checkAnswer()` trong model rất hữu ích
Logic so sánh đáp án (kể cả sort trước khi compare cho multiple choice) được đặt đúng chỗ trong model — sẽ dùng lại ở ScoringService Phase 6.

---

## Vấn đề cần xử lý

### [BUG] Validate correct count xảy ra SAU KHI đã insert vào DB
```php
// 1. Insert options vào DB (trong transaction)
foreach ($body['options'] as $index => $optData) {
    $option->save(); // ← đã chạy INSERT
}

// 2. Validate số đáp án đúng
$correctCount = count(array_filter($createdOptions, fn($o) => $o['is_correct']));
if ($question->isSingleChoice() && $correctCount !== 1) {
    $transaction->rollBack(); // ← rollback đúng
```
Về mặt kỹ thuật `rollBack()` sẽ hủy các INSERT đó, nên kết quả cuối cùng đúng. Nhưng đây là thứ tự ngược: validate trước → insert sau mới là đúng flow. Nếu có 100 options và option cuối cùng sai, ta đã thực hiện 99 INSERT thừa. Nên validate `options` array trước khi mở transaction.

### [BUG] `actionUpdate` không re-validate correct count sau khi replace options
```php
// Delete old options
QuestionOption::deleteAll(['question_id' => $question->id]);

// Insert new options
foreach ($body['options'] as $index => $optData) {
    $option->save();
}
// ← Không có check correctCount ở đây
$transaction->commit();
```
`actionCreate` có validate số đáp án đúng sau khi insert, nhưng `actionUpdate` không kiểm tra. Có thể update để single_choice có 0 hoặc 2 đáp án đúng mà không bị báo lỗi. Cần thêm cùng logic validate như trong `actionCreate`.

### [BUG] `actionReorder` không check quiz phải là draft
`actionCreate`, `actionUpdate`, `actionDelete` đều guard `quiz.status !== DRAFT`, nhưng `actionReorder` thì không. Có thể reorder câu hỏi của quiz đang published.

### [MINOR] `actionReorder` không check số lượng IDs khớp với số câu hỏi thực tế
```php
$order = [1, 2]; // quiz có 5 câu hỏi
```
Nếu client chỉ gửi 2 trong 5 ID, 3 câu hỏi còn lại sẽ bị giữ nguyên `order_index` cũ — dễ gây trùng thứ tự. Nên check `count($order) === count($existingIds)`.

### [MINOR] `actionCreate` validate thủ công thay vì dùng model rules
```php
if (empty($body['question_text'])) {
    return ApiResponse::validationError([...]);
}
if (empty($body['question_type'])) {
    return ApiResponse::validationError([...]);
}
```
Những check này đã có trong `Question::rules()`. Gán field rồi gọi `$question->validate()` sẽ bắt hết. Code hiện tại validate 2 lần (thủ công + model) — inconsistent nếu rules thay đổi sau này.

### [MINOR] `formatQuestion` trong `actionUpdate` có thể trả stale data
```php
$transaction->commit();
return ApiResponse::success($this->formatQuestion($question), ...);
```
Sau `deleteAll` + insert options mới, relation `$question->options` vẫn cached từ lần load cũ. `formatQuestion` sẽ iterate trên options cũ thay vì options vừa tạo. Cần refresh relation: `$question->refresh()` hoặc `$question->populateRelation('options', [...])` trước khi format.

---

## Vấn đề trong Models

### [MINOR] `TimestampBehavior` với `date()` — lặp lại từ Task 3.2
Cả `Question` lẫn `QuestionOption` đều có cùng vấn đề `'value' => date('Y-m-d H:i:s')` đã được note trong review 3.2. Cần fix đồng loạt ở cả 3 models.

### [INFO] `Question::validateOptions()` bị bỏ qua
Model có sẵn method `validateOptions()` để check correct count, nhưng controller không dùng — tự viết lại logic tương tự. Nên dùng `$question->validateOptions()` thay vì duplicate logic trong controller.

### [INFO] `Question::deleteWithOptions()` bị bỏ qua
Controller gọi `$question->delete()` trực tiếp, trong khi model đã có `deleteWithOptions()` với comment giải thích cascade. Không sai (nếu DB có FK CASCADE) nhưng bỏ qua abstraction đã có sẵn.

---

## N+1 Query trong `actionReorder`

```php
$questions = array_map(function (Question $q) {
    return $this->formatQuestion($q);
}, $quiz->questions);
```
`formatQuestion` gọi `$question->options` — nếu `$quiz->questions` chưa eager-load options, sẽ có N query cho N câu hỏi. Nên dùng `$quiz->getQuestions()->with('options')->all()`.

---

## Gợi ý trước khi sang Task 3.4

1. **Fix ngay**: `actionUpdate` thiếu validate correct count — dễ corrupt data.
2. **Fix ngay**: `formatQuestion` sau update trả stale options — sẽ gây confusion khi test.
3. **Fix ngay**: `actionReorder` thiếu guard draft status.
4. Dùng lại `$question->validateOptions()` thay vì duplicate logic — giảm maintenance surface.

---

## Kết luận

Transaction pattern tốt, reorder validation đúng. Hai bug nghiêm trọng nhất: `actionUpdate` không validate correct count và `formatQuestion` trả stale data sau update options. Cả hai đều dễ reproduce khi test và cần fix trước khi sang task tiếp theo.
