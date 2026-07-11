# Review: Task 3.6 & 3.7 — Authentication Controller + API Middleware & Security

**Files reviewed:**
- `weblearn/controllers/AuthController.php`
- `weblearn/components/JwtHelper.php`
- `weblearn/filters/AuthFilter.php`
- `weblearn/models/User.php`

**Date:** 2026-07-07
**Status:** PASS với một số vấn đề security cần xử lý trước production

---

## Tóm tắt

Task 3.6 yêu cầu: `actionLogin`, `actionRegister`, `actionLogout`, `JwtHelper`. Task 3.7 yêu cầu: `AuthFilter`, rate limiting, CORS, input validation/sanitization. Phần lớn đã có, nhưng `actionLogout` thiếu hoàn toàn, rate limiting và CORS chưa implement. Phần JWT và AuthFilter implement tốt.

---

## Kết quả kiểm tra yêu cầu

### Task 3.6

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `actionLogin()` | ✅ | Login bằng username hoặc email |
| `actionRegister()` | ✅ | Validation đủ, block self-register admin/teacher |
| `actionLogout()` | ❌ | **Thiếu hoàn toàn** |
| `JwtHelper` | ✅ | Generate, validate, extract token |

### Task 3.7

| Yêu cầu | Trạng thái | Ghi chú |
|---------|-----------|---------|
| `AuthFilter` authentication | ✅ | JWT bearer, optional auth, role check |
| Rate limiting | ❌ | **Chưa implement** |
| CORS headers | ❌ | **Chưa implement** |
| Input validation & sanitization | ⚠️ | Có một phần, còn thiếu |

---

## Điểm tốt

### 1. `actionRegister` block self-register admin/teacher đúng cách
```php
if (in_array($role, [User::ROLE_ADMIN, User::ROLE_TEACHER], true)) {
    return ApiResponse::forbidden('Admin/Teacher accounts cannot be self-registered');
}
```
Nhưng sau đó vẫn set `$user->role = User::ROLE_STUDENT` — đúng. Client không thể escalate role qua register.

### 2. `actionLogin` dùng thông báo lỗi chung
```php
return ApiResponse::unauthorized('Invalid username/email or password');
```
Không phân biệt "username sai" vs "password sai" — đúng chuẩn bảo mật, tránh username enumeration.

### 3. `AuthFilter` hỗ trợ `optional` mode
Cho phép endpoint vừa phục vụ guest vừa nhận thêm thông tin nếu có token — hữu ích cho `actionView` ở SessionController.

### 4. `AuthFilter` dùng 404 thay vì 403 nhất quán với controller
Không lộ sự tồn tại của resource. (Tuy nhiên xem vấn đề bên dưới.)

### 5. `JwtHelper::generateToken` có `jti` (JWT ID)
```php
'jti' => bin2hex(random_bytes(16)),
```
`jti` là nền tảng để implement token revocation sau này (blacklist by jti).

---

## Vấn đề cần xử lý

### [MISSING] `actionLogout` không có
Task yêu cầu `actionLogout` nhưng không được implement. Với JWT stateless, logout phía server cần một trong hai:
- Blacklist `jti` vào Redis với TTL = thời gian còn lại của token.
- Shortlist: chỉ cần client xóa token, không cần server-side (nếu chấp nhận token vẫn valid đến hết TTL).

Cần quyết định approach và implement, ít nhất là endpoint trả 200 và document rõ behavior.

### [MISSING] Rate limiting chưa implement
Task 3.7 yêu cầu rate limiting middleware nhưng chưa có. Đặc biệt quan trọng với login endpoint — không có rate limit = dễ bị brute-force password.

### [MISSING] CORS headers chưa implement
Nếu frontend và backend chạy trên origin khác nhau (e.g., `localhost:5500` vs `localhost:8080`), mọi browser request sẽ bị block. Cần thêm CORS filter hoặc config trong `main.php`.

### [SECURITY] JWT secret hardcoded fallback
```php
return getenv('JWT_SECRET') ?: 'kyna_quiz_jwt_secret_change_in_production';
```
Tương tự WS API key ở Task 3.4 — nếu env không set, dùng secret đã biết. Bất kỳ ai biết string này đều tự tạo được JWT hợp lệ. Nên throw exception nếu `JWT_SECRET` không được cấu hình trong production.

### [SECURITY] `AuthFilter` không kiểm tra token trong blacklist
Sau khi implement logout với Redis blacklist, `AuthFilter` cần check `jti` chưa bị revoke. Hiện tại nếu logout được implement bằng blacklist, filter không biết — token cũ vẫn valid đến hết TTL.

### [SECURITY] `actionMe` xác thực JWT hai lần
```php
public function actionMe(): \yii\web\Response
{
    $userId = JwtHelper::getAuthenticatedUserId(); // ← parse JWT
    // ...
    $user = User::findOne($userId);
}
```
`AuthFilter` đã validate JWT và set identity qua `Yii::$app->user->setIdentity($user)`. `actionMe` không dùng identity đã set mà validate lại từ đầu — double parse, double DB query. Nên dùng:
```php
$user = Yii::$app->user->identity;
```

### [BUG] `AuthFilter` không kiểm tra `AuthFilter` có được apply không trước khi `actionMe` chạy
`actionMe` tự gọi `JwtHelper::getAuthenticatedUserId()` thay vì dùng `Yii::$app->user->identity` — nếu `AuthFilter` không được add vào `AuthController::behaviors()` thì `actionMe` vẫn hoạt động do tự validate. Ngược lại nếu filter có, nó validate 2 lần. Thiếu `AuthFilter` trong `AuthController::behaviors()` là vấn đề — các controllers khác (QuizController, SessionController, v.v.) cũng chưa có `AuthFilter` trong behaviors.

### [MINOR] `actionRegister` validate thủ công rồi validate lại qua model
Giống pattern ở Task 3.3 — check `empty($username)`, `strlen` thủ công trước, rồi `$user->save()` cũng chạy model rules. Duplicate validation, có thể rút gọn.

### [MINOR] `actionRegister` không sanitize `full_name`
```php
$user->full_name = trim($body['full_name'] ?? '');
```
`trim()` đủ cho whitespace nhưng không strip HTML/script tags. Nếu `full_name` được hiển thị trên frontend, cần `htmlspecialchars` hoặc strip_tags ở tầng output — không phải input (XSS prevention đúng chỗ là ở output, không phải input).

### [MINOR] `findByUsername` và `findByEmail` chỉ tìm user active
```php
return static::findOne(['username' => $username, 'status' => self::STATUS_ACTIVE]);
```
Trong `actionRegister`, check unique email/username:
```php
if (User::findByUsername($username) !== null) {
    return ApiResponse::validationError(['username' => ['Username already taken']]);
}
```
Nếu user bị ban/inactive, username của họ "biến mất" — người khác có thể register lại username đó. Nên tách check unique (tìm theo username không filter status) với check login (tìm active user).

---

## Vấn đề trong User model

### [MINOR] `password_hash` validate `min => 60`
```php
[['password_hash'], 'string', 'min' => 60],
```
`password_hash()` của PHP với `PASSWORD_BCRYPT` tạo ra hash 60 ký tự. Với `PASSWORD_ARGON2ID` (an toàn hơn) hash sẽ dài hơn ~95 ký tự. Rule `min => 60` đúng nhưng nếu đổi algorithm sau này cần nhớ update. Không phải bug nhưng đáng ghi nhận.

### [MINOR] `TimestampBehavior` với `date()` — lần thứ 5
Vẫn cùng vấn đề trên tất cả models.

---

## Các controllers chưa apply AuthFilter

Sau khi Task 3.7 xong, tất cả controllers dưới đây cần được thêm `AuthFilter` vào `behaviors()` với config phù hợp:

| Controller | Cần auth | Role |
|-----------|---------|------|
| `QuizController` | Đa số actions | teacher/admin |
| `QuestionController` | Tất cả | teacher/admin |
| `SessionController` | create/start/end | teacher; view/join: student |
| `SubmissionController` | Tất cả | student |
| `AuthController` | Chỉ `actionMe` | any |

---

## Gợi ý trước khi sang Phase 4

1. **Implement `actionLogout`** — quyết định stateless (client-side only) hay stateful (Redis blacklist). Document rõ.
2. **Implement CORS** — nếu không có, frontend không thể gọi API từ browser.
3. **Implement rate limiting** trên `/auth/login` tối thiểu — brute-force dễ nhất qua login endpoint.
4. **Add `AuthFilter` vào tất cả controllers** — hiện tại toàn bộ API không có auth guard.
5. **Fix `actionMe`** — dùng `Yii::$app->user->identity` thay vì validate JWT lần 2.
6. **Fix `findByUsername`/`findByEmail`** — tách unique check với active check.

---

## Kết luận

JwtHelper và AuthFilter implement tốt, đủ để dùng. Vấn đề lớn nhất không phải code sai mà là **chưa được wire vào controllers** — tất cả API hiện tại vẫn không được bảo vệ. `actionLogout`, CORS, và rate limiting thiếu hoàn toàn. Cần hoàn thiện Task 3.7 trước khi bắt đầu Phase 4.
