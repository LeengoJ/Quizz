# WebSocket Events Documentation

**Created:** 2026-07-07  
**Version:** 1.0.0  
**Server:** websocket/server.js

---

## Overview

This document describes all WebSocket events for the Quiz Platform. Events are categorized by direction (client → server, server → client) and purpose.

### Connection URL
```
ws://localhost:3001
```

### Authentication
Most events require authentication. Pass JWT token in connection handshake:
```javascript
const socket = io('ws://localhost:3001', {
  auth: {
    token: 'your_jwt_token_here'
  }
});
```

---

## Client → Server Events

### Authentication Events

#### `auth:reconnect`
Re-authenticate after connection loss.

**Payload:**
```json
{
  "token": "jwt_token_string"
}
```

**Response:** `auth:reconnected` or `error`

---

### Quiz Session Events

#### `quiz:join`
Join a quiz session room.

**Payload:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456",
  "role": "student" // or "teacher"
}
```

**Response:** `quiz:joined`

---

#### `quiz:leave`
Leave a quiz session room.

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:left`

---

#### `quiz:get-participants`
Get list of participants in a session.

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:participants`

---

#### `quiz:start`
Start a quiz session (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123",
  "duration": 600 // seconds
}
```

**Response:** `quiz:started` (broadcasted to all)

**Authorization:** Teacher/Admin only

---

#### `quiz:pause`
Pause the quiz timer (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:paused` (broadcasted to all)

**Authorization:** Teacher/Admin only

---

#### `quiz:resume`
Resume a paused quiz timer (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:resumed` (broadcasted to all)

**Authorization:** Teacher/Admin only

---

#### `quiz:end`
End a quiz session (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123",
  "reason": "manual" // optional
}
```

**Response:** `quiz:end` and `quiz:force-submit` (broadcasted)

**Authorization:** Teacher/Admin only

---

#### `quiz:answer`
Save an answer for a question.

**Payload:**
```json
{
  "sessionId": "session_123",
  "questionId": "question_789",
  "optionIds": ["option_1", "option_2"], // array of selected option IDs
  "answerData": null // optional additional data
}
```

**Response:** `quiz:answer-saved`

---

#### `quiz:get-answers`
Get all saved answers (for reconnect).

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:answers`

---

#### `quiz:submit`
Submit the quiz for grading.

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:submit-queued`

---

#### `quiz:reconnect`
Reconnect to an ongoing quiz session.

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:reconnected`

---

#### `quiz:submissions-status`
Get submission status for all participants (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123"
}
```

**Response:** `quiz:submissions-status-response`

**Authorization:** Teacher/Admin only

---

#### `quiz:extend-time`
Extend the timer duration (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123",
  "extraSeconds": 60
}
```

**Response:** `quiz:time-extended-ack` and `quiz:time-extended` (broadcasted)

**Authorization:** Teacher/Admin only

---

## Server → Client Events

### Error Event

#### `error`
Generic error event.

**Payload:**
```json
{
  "code": "ERROR_CODE",
  "message": "Error description"
}
```

**Common Error Codes:**
- `AUTH_REQUIRED` - Authentication required
- `AUTH_INVALID` - Invalid/expired token
- `SESSION_REQUIRED` - Session ID required
- `USER_REQUIRED` - User ID required
- `UNAUTHORIZED` - Permission denied
- `NOT_IN_SESSION` - Not in this session
- `SESSION_ENDED` - Session has ended
- `ALREADY_SUBMITTED` - Quiz already submitted
- `INVALID_REQUEST` - Invalid request data
- `JOIN_ERROR` - Error joining session
- `ANSWER_ERROR` - Error saving answer
- `SUBMIT_ERROR` - Error submitting quiz
- `RECONNECT_ERROR` - Error reconnecting

---

### Authentication Response

#### `auth:reconnected`
Successful re-authentication.

**Payload:**
```json
{
  "userId": "user_456",
  "role": "student",
  "message": "Successfully re-authenticated"
}
```

---

### Quiz Session Response Events

#### `quiz:joined`
Successful join acknowledgment.

**Payload:**
```json
{
  "success": true,
  "sessionId": "session_123",
  "role": "student",
  "participantsCount": 5,
  "participants": [
    { "userId": "user_1", "role": "teacher" },
    { "userId": "user_2", "role": "student" }
  ],
  "sessionInfo": {
    "status": "active",
    "startedAt": 1700000000000,
    "duration": 600
  },
  "timerState": {
    "endTime": 1700000600000,
    "duration": 600,
    "isPaused": false
  },
  "remainingTime": 300,
  "message": "Successfully joined session"
}
```

---

#### `quiz:left`
Successful leave acknowledgment.

**Payload:**
```json
{
  "success": true,
  "sessionId": "session_123",
  "message": "Successfully left session"
}
```

---

#### `quiz:participants`
Participants list response.

**Payload:**
```json
{
  "sessionId": "session_123",
  "participants": [
    {
      "userId": "user_1",
      "role": "teacher",
      "joinedAt": 1700000000000
    }
  ],
  "count": 5,
  "timestamp": 1700000000000
}
```

---

#### `quiz:started`
Quiz started broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "duration": 600,
  "startedAt": 1700000000000,
  "endTime": 1700000600000,
  "startedBy": "teacher_user",
  "participantsCount": 5
}
```

---

#### `quiz:tick`
Timer tick broadcast (every second).

**Payload:**
```json
{
  "sessionId": "session_123",
  "remaining": 299,
  "isFinished": false,
  "isPaused": false,
  "timestamp": 1700000000000
}
```

---

#### `quiz:paused`
Quiz paused broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "remaining": 250,
  "pausedBy": "teacher_user",
  "pausedAt": 1700000000000
}
```

---

#### `quiz:resumed`
Quiz resumed broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "remaining": 250,
  "resumedBy": "teacher_user",
  "resumedAt": 1700000000000
}
```

---

#### `quiz:end`
Quiz ended broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "reason": "manual", // or "timeout"
  "endedBy": "teacher_user",
  "endedAt": 1700000000000
}
```

---

#### `quiz:answer-saved`
Answer saved acknowledgment.

**Payload:**
```json
{
  "success": true,
  "questionId": "question_789",
  "savedAt": 1700000000000
}
```

---

#### `quiz:answers`
All saved answers response.

**Payload:**
```json
{
  "sessionId": "session_123",
  "answers": {
    "question_1": {
      "questionId": "question_1",
      "optionIds": ["option_a"],
      "savedAt": 1700000000000
    },
    "question_2": {
      "questionId": "question_2",
      "optionIds": ["option_b", "option_c"],
      "savedAt": 1700000000001
    }
  },
  "count": 2,
  "timestamp": 1700000000000
}
```

---

#### `quiz:submit-queued`
Submission queued acknowledgment.

**Payload:**
```json
{
  "success": true,
  "sessionId": "session_123",
  "message": "Submission is being processed",
  "submittedAt": 1700000000000
}
```

---

#### `quiz:reconnected`
Reconnection state response.

**Payload:**
```json
{
  "success": true,
  "sessionId": "session_123",
  "remainingTime": 250,
  "timerState": {
    "endTime": 1700000600000,
    "duration": 600,
    "isPaused": false
  },
  "answers": {
    "question_1": {
      "questionId": "question_1",
      "optionIds": ["option_a"],
      "savedAt": 1700000000000
    }
  },
  "answersCount": 5,
  "sessionInfo": {
    "status": "active",
    "startedAt": 1700000000000
  },
  "alreadySubmitted": false,
  "participantsCount": 5,
  "timestamp": 1700000000000
}
```

---

#### `quiz:force-submit`
Force submit notification.

**Payload:**
```json
{
  "all": true, // or specific userId
  "userId": "user_456", // optional if all=true
  "reason": "timeout", // or "manual"
  "forcedBy": "teacher_user", // optional
  "forcedAt": 1700000000000
}
```

---

#### `quiz:time-extended`
Timer extended broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "extraSeconds": 60,
  "newRemaining": 310,
  "extendedAt": 1700000000000
}
```

---

#### `quiz:time-extended-ack`
Timer extended acknowledgment (to teacher only).

**Payload:**
```json
{
  "success": true,
  "sessionId": "session_123",
  "extraSeconds": 60,
  "newRemaining": 310,
  "extendedBy": "teacher_user",
  "timestamp": 1700000000000
}
```

---

#### `quiz:submissions-status-response`
Submissions status (teacher only).

**Payload:**
```json
{
  "sessionId": "session_123",
  "totalParticipants": 10,
  "submittedCount": 5,
  "pendingCount": 5,
  "participants": [
    {
      "userId": "user_1",
      "role": "student",
      "submitted": true,
      "submittedAt": 1700000000000,
      "lastActivity": 1700000000000
    }
  ],
  "timestamp": 1700000000000
}
```

---

### User Activity Events

#### `quiz:user-joined`
User joined session broadcast.

**Payload:**
```json
{
  "userId": "user_456",
  "role": "student",
  "socketId": "socket_abc",
  "participantsCount": 6,
  "timestamp": 1700000000000
}
```

---

#### `quiz:user-left`
User left session broadcast.

**Payload:**
```json
{
  "userId": "user_456",
  "timestamp": 1700000000000
}
```

---

#### `quiz:user-disconnected`
User disconnected broadcast.

**Payload:**
```json
{
  "userId": "user_456",
  "timestamp": 1700000000000
}
```

---

#### `quiz:user-reconnected`
User reconnected broadcast.

**Payload:**
```json
{
  "userId": "user_456",
  "timestamp": 1700000000000
}
```

---

#### `quiz:user-submitted`
User submitted notification (teacher room only).

**Payload:**
```json
{
  "userId": "user_456",
  "timestamp": 1700000000000
}
```

---

#### `quiz:submission-count`
Submission count update broadcast.

**Payload:**
```json
{
  "sessionId": "session_123",
  "submittedCount": 5,
  "totalParticipants": 10,
  "timestamp": 1700000000000
}
```

---

#### `quiz:answer-activity`
Answer activity notification (teacher room only).

**Payload:**
```json
{
  "userId": "user_456",
  "questionId": "question_789",
  "timestamp": 1700000000000
}
```

---

### Submission Result Events

#### `submission:result`
Submission graded result (to student).

**Payload:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456",
  "result": {
    "score": 85,
    "totalPoints": 100,
    "passed": true,
    "correctAnswers": 8,
    "totalQuestions": 10,
    "details": []
  },
  "timestamp": 1700000000000
}
```

---

#### `submission:new`
New submission notification (teacher room only).

**Payload:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456",
  "result": {
    "score": 85,
    "passed": true
  },
  "timestamp": 1700000000000
}
```

---

## Internal API Endpoints (Yii2 Backend)

These REST endpoints allow the Yii2 backend to communicate with the WebSocket server.

### Authentication
All internal endpoints require `X-API-Key` header.

### Base URL
```
http://localhost:3001/internal
```

### Timer Endpoints

#### `POST /internal/sync-timer`
Sync timer state from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "endTime": 1700000600000,
  "duration": 600
}
```

---

#### `POST /internal/start-timer`
Start timer from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "duration": 600
}
```

---

#### `POST /internal/stop-timer`
Stop timer from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "reason": "manual"
}
```

---

#### `POST /internal/pause-timer`
Pause timer from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123"
}
```

---

#### `POST /internal/resume-timer`
Resume timer from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123"
}
```

---

#### `POST /internal/extend-timer`
Extend timer duration from backend.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "extraSeconds": 60
}
```

---

#### `GET /internal/timer-status/:sessionId`
Get timer status.

**Headers:** `X-API-Key: your_api_key`

---

### Broadcast Endpoints

#### `POST /internal/broadcast`
Broadcast event to session room.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "event": "custom:event",
  "data": { "message": "Hello" },
  "targetRole": "student" // optional
}
```

---

#### `POST /internal/broadcast-user`
Broadcast event to specific user.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456",
  "event": "custom:event",
  "data": { "message": "Hello" }
}
```

---

### Session Endpoints

#### `GET /internal/session-info/:sessionId`
Get session information.

**Headers:** `X-API-Key: your_api_key`

---

#### `GET /internal/active-sessions`
Get all active sessions.

**Headers:** `X-API-Key: your_api_key`

---

#### `POST /internal/create-session`
Create a new session entry.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "quizId": "quiz_456",
  "createdBy": "teacher_user",
  "settings": {}
}
```

---

#### `POST /internal/end-session`
End a session.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "reason": "manual"
}
```

---

### Submission Endpoints

#### `POST /internal/force-submit`
Force submit users.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456", // optional, if omitted all users are force submitted
  "reason": "manual"
}
```

---

#### `POST /internal/submission-result`
Send submission result to user.

**Headers:** `X-API-Key: your_api_key`

**Body:**
```json
{
  "sessionId": "session_123",
  "userId": "user_456",
  "result": {
    "score": 85,
    "passed": true
  }
}
```

---

### Health & Stats

#### `GET /internal/health`
Get server health status.

**Headers:** `X-API-Key: your_api_key`

---

#### `GET /internal/stats`
Get detailed server statistics.

**Headers:** `X-API-Key: your_api_key`

---

## Example Client Code

### Basic Connection

```javascript
import { io } from 'socket.io-client';

// Connect with JWT token
const socket = io('http://localhost:3001', {
  auth: {
    token: localStorage.getItem('jwt_token')
  },
  transports: ['websocket']
});

// Handle connection
socket.on('connect', () => {
  console.log('Connected:', socket.id);
});

// Handle errors
socket.on('error', (error) => {
  console.error('Error:', error.code, error.message);
});

// Handle disconnect
socket.on('disconnect', (reason) => {
  console.log('Disconnected:', reason);
});
```

### Join Quiz Session

```javascript
// Join session
socket.emit('quiz:join', {
  sessionId: 'session_123',
  role: 'student'
});

// Listen for join confirmation
socket.on('quiz:joined', (data) => {
  console.log('Joined session:', data.sessionId);
  console.log('Participants:', data.participantsCount);
  console.log('Remaining time:', data.remainingTime);
});
```

### Save Answer

```javascript
// Save answer
socket.emit('quiz:answer', {
  sessionId: 'session_123',
  questionId: 'question_1',
  optionIds: ['option_a', 'option_b']
});

// Listen for save confirmation
socket.on('quiz:answer-saved', (data) => {
  console.log('Answer saved:', data.questionId);
});
```

### Submit Quiz

```javascript
// Submit quiz
socket.emit('quiz:submit', {
  sessionId: 'session_123'
});

// Listen for submission queued
socket.on('quiz:submit-queued', (data) => {
  console.log('Submission queued:', data.message);
});

// Listen for result
socket.on('submission:result', (data) => {
  console.log('Result received:', data.result);
});
```

### Handle Timer

```javascript
// Listen for timer ticks
socket.on('quiz:tick', (data) => {
  updateTimerDisplay(data.remaining);
  
  if (data.isFinished) {
    console.log('Quiz finished!');
  }
});

// Listen for quiz started
socket.on('quiz:started', (data) => {
  console.log('Quiz started, duration:', data.duration);
  startTimerUI(data.endTime);
});
```

### Reconnect Handling

```javascript
// On disconnect, store state
socket.on('disconnect', (reason) => {
  if (reason === 'io server disconnect') {
    // Server disconnected, need to reconnect manually
    socket.connect();
  }
  // else: automatic reconnect attempt
});

// On reconnect, restore state
socket.on('connect', () => {
  if (wasInQuiz) {
    socket.emit('quiz:reconnect', {
      sessionId: storedSessionId
    });
  }
});

// Handle reconnect response
socket.on('quiz:reconnected', (data) => {
  console.log('Reconnected, remaining time:', data.remainingTime);
  console.log('Answers restored:', data.answersCount);
  restoreQuizUI(data);
});
```

### Teacher: Start Quiz

```javascript
// Start quiz (teacher only)
socket.emit('quiz:start', {
  sessionId: 'session_123',
  duration: 600 // 10 minutes
});

// Listen for confirmation
socket.on('quiz:started', (data) => {
  console.log('Quiz started!');
});
```

### Teacher: Monitor Submissions

```javascript
// Get submissions status
socket.emit('quiz:submissions-status', {
  sessionId: 'session_123'
});

// Listen for status
socket.on('quiz:submissions-status-response', (data) => {
  console.log('Submitted:', data.submittedCount);
  console.log('Pending:', data.pendingCount);
  updateSubmissionDashboard(data.participants);
});

// Listen for new submissions
socket.on('quiz:user-submitted', (data) => {
  console.log('User submitted:', data.userId);
});

// Listen for submission count updates
socket.on('quiz:submission-count', (data) => {
  updateSubmissionCounter(data.submittedCount, data.totalParticipants);
});
```

---

## Best Practices

1. **Always handle errors:** Listen for `error` events and handle gracefully
2. **Implement reconnection:** Use `quiz:reconnect` after connection loss
3. **Store answers locally:** Save answers in localStorage as backup
4. **Check authentication:** Ensure token is valid before joining
5. **Clean up on leave:** Emit `quiz:leave` when leaving session
6. **Monitor connection:** Show connection status to users
7. **Handle force-submit:** Submit immediately when receiving this event

---

*Last updated: 2026-07-07*