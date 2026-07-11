# Review: Task 3.5 — Submission Controller (Basic)

**Files reviewed:** `weblearn/controllers/SubmissionController.php`, `weblearn/models/SubmissionAnswer.php`
**Date:** 2026-07-07
**Status:** PASS — controller tốt nhất trong Phase 3, có một số điểm cần chú ý

---

## Tóm tắt

Task yêu cầu: `actionStartQuiz($sessionId)`, `actionSaveAnswer($id)`, `actionSubmit($id)`, `actionResult($id)`. Cả 4 đều có mặt. Đây là controller được implement cẩn thận nhất: validation input đầy đủ, ownership check đúng, grading logic sạch. Một số vấn đề nhỏ cần lưu ý trước Phase 5-6.

---

## Kết quả kiểm tra yêu cầu

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `actionStartQuiz($sessionId)` | ✅ | Handle concurrent duplicate |
| `actionSaveAnswer($submissionId)` | ✅ | Validate question, option ownership |
| `actionSubmit($submissionId)` | ✅ | Grade đồng bộ tạm thời |
| `actionResult($submissionId)` | ✅ | Respect `show_correct_answers` config |

---

## Điểm tốt

### 1. Race condition duplicate được handle ở `actionStartQuiz`
```php
$submission = Submission::start($sessionId, $userId);
if ($submission === null) {
    // Re-check if another concurrent request already created it
    $existing = $session->getUserSubmission($userId);
    if ($existing !== null) {
        return ApiResponse::success(..., 'Already in progress');
    }
    return ApiResponse::internalError('Failed to start quiz');
}
```
Comment rõ ý định, handle đúng pattern: check lại sau khi fail thay vì báo lỗi blind. Tốt hơn hẳn `actionJoin` ở Task 3.4.

### 2. `findMySubmission` dùng 404 thay vì 403 khi không phải owner
```php
if ($userId && $submission->user_id !== $userId) {
    throw new NotFoundHttpException('Submission not found');
}
```
Đúng pattern bảo mật: không tiết lộ sự tồn tại của resource mà user không có quyền xem.

### 3. Validation `actionSaveAnswer` đầy đủ và đúng thứ tự
Kiểm tra từng layer theo thứ tự đúng: submission hợp lệ → question tồn tại → question thuộc đúng quiz → option IDs hợp lệ → count options đúng với question type.

### 4. `actionResult` respect `show_correct_answers`
```php
if ($showCorrectAnswers) {
    $item['correct_option_ids'] = $question->getCorrectOptionIds();
    $item['explanation'] = $question->explanation;
}
```
Đúng nghiệp vụ — giáo viên config xem có cho xem đáp án sau khi nộp không.

### 5. `gradeSubmission` dùng `$answer->grade()` từ model... không, thực ra không
Controller tự viết grading loop thay vì dùng `SubmissionAnswer::grade()` đã có sẵn trong model. Xem vấn đề bên dưới.

---

## Vấn đề cần xử lý

### [BUG] `gradeSubmission` tính `totalQuestions` sai
```php
$totalQuestions = count($answers);
```
`$answers` chỉ chứa các câu hỏi student đã trả lời. Nếu student bỏ qua 5 câu, `total_questions` sẽ thiếu 5 — không khớp với `quiz.question_count`. Cần:
```php
$totalQuestions = $submission->session->quiz->getQuestionCount();
```
Và cần xét thêm các câu không có answer khi tính `maxPoints`.

### [BUG] `gradeSubmission` tính `maxPoints` từ answered questions
```php
$maxPoints = array_reduce($answers, function ($carry, $answer) {
    return $carry + ($answer->question->points ?? 0);
}, 0.0);
```
`maxPoints` phải là tổng điểm tối đa có thể đạt được trong toàn bộ quiz, không phải chỉ những câu đã trả lời. Nếu student bỏ qua câu 10 điểm, `maxPoints` bị thấp hơn thực tế → `score` tính ra cao hơn thực tế. Cần dùng `$quiz->getTotalPoints()`.

### [BUG] `actionSaveAnswer` không check session còn active
Một student có thể tiếp tục save answer sau khi session đã ended. Flow hiện tại chỉ check `submission.isInProgress()` nhưng không check `session.isActive()`. Nên thêm:
```php
if ($submission->session->isEnded()) {
    return ApiResponse::error('Session has ended', null, 400);
}
```
Tuy nhiên — comment trong `actionSubmit` có note "grace period" cho phép submit ngay cả khi session vừa end. Cần quyết định: có áp dụng grace period cho save-answer không, hay chỉ cho submit.

### [BUG] `actionSubmit` response trả status cũ
```php
$submission->markSubmitted(); // ← đổi status sang 'submitted'
$this->gradeSubmission($submission); // ← đổi status sang 'graded'

return ApiResponse::success([
    'status' => $submission->status, // ← 'graded' nếu sync grading thành công
    ...
], 'Answers submitted successfully');
```
Response message nói "submitted" nhưng thực ra lúc này đã là "graded" vì `gradeSubmission` chạy đồng bộ ngay sau. Khi Phase 6 chuyển sang async, status sẽ là "submitted". Không phải bug nghiêm trọng nhưng inconsistent với message — nên để ý khi migrate sang async.

### [MINOR] `gradeSubmission` không dùng `SubmissionAnswer::grade()` đã có sẵn
```php
// Trong controller:
$points = $question->calculatePoints($selectedIds);
$answer->points_earned = $points;
$answer->is_correct = $points > 0 ? 1 : 0;
$answer->save(false);

// Trong SubmissionAnswer model:
public function grade(): float
{
    $isCorrect = $question->checkAnswer($selectedIds);
    $this->is_correct = $isCorrect ? 1 : 0;
    $this->points_earned = $isCorrect ? $question->points : 0.0;
    return $this->points_earned;
}
```
Controller tự viết lại logic grading thay vì gọi `$answer->grade()`. Hệ quả: có 2 nơi định nghĩa cách tính điểm. Nên dùng `$answer->saveWithGrading()` từ model để tập trung logic.

### [MINOR] `actionStartQuiz` check auth sau khi query DB
```php
$session = $this->findSession($sessionId); // ← query DB
// ...
$userId = (int) Yii::$app->user->id;
if (!$userId) {
    return ApiResponse::unauthorized(...); // ← check auth sau
}
```
Nên check auth trước để tránh query DB cho unauthenticated request.

### [MINOR] `selected_options` regex trong model dễ gây false negative
```php
[['selected_options'], 'match', 'pattern' => '/^\[.*\]$|^null$/'],
```
Regex này chấp nhận `[abc]` (string không phải JSON), `[1, "hack"]` (mixed types). Validation yếu hơn cần thiết — nên dùng custom validator kiểm tra `json_decode` thành công và result là array.

---

## N+1 Query trong `gradeSubmission`

```php
$answers = SubmissionAnswer::find()
    ->with('question') // ← eager load question
    ->where(['submission_id' => $submission->id])
    ->all();

foreach ($answers as $answer) {
    $question = $answer->question; // ← OK, đã eager load
    // Nhưng:
    $question->calculatePoints($selectedIds); // ← gọi getCorrectOptionIds() bên trong
    // getCorrectOptionIds() chạy 1 query mỗi câu hỏi
}
```
`Question::checkAnswer()` gọi `getCorrectOptionIds()` → query DB per question. Với `with('question')` đã eager load question, nhưng options của question chưa được load. Cần `with(['question', 'question.options'])` để tránh N query khi grade.

---

## Gợi ý trước khi sang Phase 5

1. **Fix ngay**: `totalQuestions` và `maxPoints` tính sai — ảnh hưởng trực tiếp đến score hiển thị.
2. **Fix ngay**: Eager load `question.options` trong `gradeSubmission` — sẽ nghiêm trọng hơn khi Phase 5 xử lý concurrent submissions.
3. **Dùng `$answer->saveWithGrading()`** thay vì duplicate logic grading trong controller.
4. Khi Phase 6 chuyển sang async grading, `actionSubmit` response cần trả về `status: 'submitted'` chứ không phải `status: 'graded'` — giữ note này để không quên khi migrate.

---

## Kết luận

Controller implement cẩn thận và sạch nhất trong Phase 3. Validation input tốt, ownership check đúng, race condition được handle chủ động. Hai bug cần fix trước khi dùng: `totalQuestions` và `maxPoints` tính sai khi student bỏ qua câu hỏi — cả hai đều ảnh hưởng đến score hiển thị cho student.
