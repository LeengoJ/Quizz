// Created: 2026-07-07
// Phase 4.3: Quiz Events Handler
// Handles all quiz-related WebSocket events

/**
 * QuizHandler - Handles quiz-related socket events
 * Events handled:
 * - quiz:join - Student joins a quiz session
 * - quiz:start - Teacher starts the quiz (triggers timer)
 * - quiz:tick - Countdown broadcast (handled by TimerManager)
 * - quiz:answer - Save answer to Redis
 * - quiz:submit - Trigger submission
 * - quiz:end - End quiz, force submit all
 * - quiz:reconnect - Send current state to reconnecting user
 */

class QuizHandler {
  /**
   * Create QuizHandler instance
   * @param {Object} io - Socket.io server
   * @param {Object} redis - Redis client
   * @param {Object} timerManager - TimerManager instance
   * @param {Object} config - Configuration
   */
  constructor(io, redis, timerManager, config) {
    this.io = io;
    this.redis = redis;
    this.timerManager = timerManager;
    this.config = config;
    
    // Session rooms tracking
    this.sessionRooms = new Map(); // sessionId -> Map(userId -> userData)
    this.userSessions = new Map(); // userId -> Set(sessionIds)
    
    // Redis key prefixes
    this.answersKeyPrefix = config.timer?.answersKeyPrefix || 'session:answers:';
    this.userStateKeyPrefix = config.timer?.userStateKeyPrefix || 'user:state:';
    this.sessionInfoPrefix = 'session:';
    
    console.log('[QUIZ_HANDLER] Initialized');
  }

  /**
   * Register all quiz event handlers on a socket
   * @param {Object} socket - Socket.io socket instance
   */
  registerHandlers(socket) {
    console.log(`[QUIZ_HANDLER] Registering handlers for socket ${socket.id}`);
    
    // Join quiz session
    socket.on('quiz:join', (data) => this.handleJoin(socket, data));
    
    // Leave quiz session
    socket.on('quiz:leave', (data) => this.handleLeave(socket, data));
    
    // Get participants list
    socket.on('quiz:get-participants', (data) => this.handleGetParticipants(socket, data));
    
    // Start quiz (teacher only)
    socket.on('quiz:start', (data) => this.handleStart(socket, data));
    
    // Pause quiz (teacher only)
    socket.on('quiz:pause', (data) => this.handlePause(socket, data));
    
    // Resume quiz (teacher only)
    socket.on('quiz:resume', (data) => this.handleResume(socket, data));
    
    // End quiz (teacher only)
    socket.on('quiz:end', (data) => this.handleEnd(socket, data));
    
    // Save answer
    socket.on('quiz:answer', (data) => this.handleAnswer(socket, data));
    
    // Get all answers (for reconnect)
    socket.on('quiz:get-answers', (data) => this.handleGetAnswers(socket, data));
    
    // Submit quiz
    socket.on('quiz:submit', (data) => this.handleSubmit(socket, data));
    
    // Reconnect to quiz
    socket.on('quiz:reconnect', (data) => this.handleReconnect(socket, data));
    
    // Teacher request for submissions status
    socket.on('quiz:submissions-status', (data) => this.handleSubmissionsStatus(socket, data));
    
    // Extend timer (teacher only)
    socket.on('quiz:extend-time', (data) => this.handleExtendTime(socket, data));
  }

  /**
   * Handle quiz join event
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, userId, role }
   */
  async handleJoin(socket, data) {
    try {
      const { sessionId, userId, role } = data;
      
      // Validate required fields
      if (!sessionId) {
        return socket.emit('error', {
          code: 'SESSION_REQUIRED',
          message: 'Session ID is required'
        });
      }
      
      // Use authenticated userId if available
      const effectiveUserId = socket.userId || userId;
      if (!effectiveUserId) {
        return socket.emit('error', {
          code: 'USER_REQUIRED',
          message: 'User ID is required'
        });
      }
      
      // Determine role
      const effectiveRole = socket.userRole || role || 'student';
      
      // Check if session is valid (exists in Redis)
      const sessionInfo = await this.redis.get(`${this.sessionInfoPrefix}${sessionId}:info`);
      
      // Join the socket room
      const roomName = `session:${sessionId}`;
      socket.join(roomName);
      socket.join(`${roomName}:${effectiveRole}`);
      
      // Store socket metadata
      socket.sessionId = sessionId;
      socket.userId = effectiveUserId;
      socket.userRole = effectiveRole;
      
      // Track in session rooms
      if (!this.sessionRooms.has(sessionId)) {
        this.sessionRooms.set(sessionId, new Map());
      }
      this.sessionRooms.get(sessionId).set(effectiveUserId, {
        socketId: socket.id,
        role: effectiveRole,
        joinedAt: Date.now(),
        lastActivity: Date.now()
      });
      
      // Track in user sessions
      if (!this.userSessions.has(effectiveUserId)) {
        this.userSessions.set(effectiveUserId, new Set());
      }
      this.userSessions.get(effectiveUserId).add(sessionId);
      
      // Store user state in Redis
      const userStateKey = `${this.userStateKeyPrefix}${sessionId}:${effectiveUserId}`;
      await this.redis.set(userStateKey, JSON.stringify({
        userId: effectiveUserId,
        role: effectiveRole,
        socketId: socket.id,
        connectedAt: Date.now(),
        sessionId
      }));
      await this.redis.expire(userStateKey, 3600);
      
      // Get participants
      const participants = this.getParticipants(sessionId);
      
      // Get timer state if active
      const remainingTime = await this.timerManager.getRemainingTime(sessionId);
      const timerState = await this.timerManager.getTimerState(sessionId);
      
      console.log(`[QUIZ_HANDLER] User ${effectiveUserId} (${effectiveRole}) joined session ${sessionId}`);
      
      // Notify others in room
      socket.to(roomName).emit('quiz:user-joined', {
        userId: effectiveUserId,
        role: effectiveRole,
        participantsCount: participants.length,
        timestamp: Date.now()
      });
      
      // Send acknowledgment to joiner
      socket.emit('quiz:joined', {
        success: true,
        sessionId,
        role: effectiveRole,
        participantsCount: participants.length,
        participants: participants.map(p => ({
          userId: p.userId,
          role: p.role
        })),
        sessionInfo: sessionInfo ? JSON.parse(sessionInfo) : null,
        timerState,
        remainingTime,
        message: 'Successfully joined session'
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleJoin:', error.message);
      socket.emit('error', {
        code: 'JOIN_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle quiz leave event
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  handleLeave(socket, data) {
    try {
      const { sessionId } = data;
      const userId = socket.userId;
      
      if (!sessionId || !userId) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and User ID required'
        });
      }
      
      // Leave rooms
      const roomName = `session:${sessionId}`;
      socket.leave(roomName);
      socket.leave(`${roomName}:student`);
      socket.leave(`${roomName}:teacher`);
      
      // Update tracking
      if (this.sessionRooms.has(sessionId)) {
        this.sessionRooms.get(sessionId).delete(userId);
        if (this.sessionRooms.get(sessionId).size === 0) {
          this.sessionRooms.delete(sessionId);
        }
      }
      
      if (this.userSessions.has(userId)) {
        this.userSessions.get(userId).delete(sessionId);
        if (this.userSessions.get(userId).size === 0) {
          this.userSessions.delete(userId);
        }
      }
      
      // Clear socket metadata
      socket.sessionId = null;
      
      console.log(`[QUIZ_HANDLER] User ${userId} left session ${sessionId}`);
      
      // Notify others
      socket.to(roomName).emit('quiz:user-left', {
        userId,
        timestamp: Date.now()
      });
      
      socket.emit('quiz:left', {
        success: true,
        sessionId,
        message: 'Successfully left session'
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleLeave:', error.message);
      socket.emit('error', {
        code: 'LEAVE_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle get participants request
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  handleGetParticipants(socket, data) {
    const { sessionId } = data;
    
    if (!sessionId) {
      return socket.emit('error', {
        code: 'SESSION_REQUIRED',
        message: 'Session ID is required'
      });
    }
    
    const participants = this.getParticipants(sessionId);
    
    socket.emit('quiz:participants', {
      sessionId,
      participants: participants.map(p => ({
        userId: p.userId,
        role: p.role,
        joinedAt: p.joinedAt
      })),
      count: participants.length,
      timestamp: Date.now()
    });
  }

  /**
   * Handle quiz start event (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, duration }
   */
  async handleStart(socket, data) {
    try {
      const { sessionId, duration } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can start quizzes'
        });
      }
      
      if (!sessionId || !duration) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and duration required'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Quiz start requested for session ${sessionId} by ${socket.userId}`);
      
      // Store session info in Redis
      const sessionInfo = {
        sessionId,
        status: 'active',
        startedAt: Date.now(),
        duration,
        startedBy: socket.userId
      };
      await this.redis.set(`${this.sessionInfoPrefix}${sessionId}:info`, JSON.stringify(sessionInfo));
      await this.redis.expire(`${this.sessionInfoPrefix}${sessionId}:info`, 3600);
      
      // Start timer
      const timerInfo = await this.timerManager.startTimer(sessionId, duration);
      
      // Broadcast quiz started to all participants
      this.io.to(`session:${sessionId}`).emit('quiz:started', {
        sessionId,
        duration,
        startedAt: timerInfo.startedAt,
        endTime: timerInfo.endTime,
        startedBy: socket.userId,
        participantsCount: this.getParticipants(sessionId).length
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleStart:', error.message);
      socket.emit('error', {
        code: 'START_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle quiz pause event (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  async handlePause(socket, data) {
    try {
      const { sessionId } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can pause quizzes'
        });
      }
      
      const remaining = await this.timerManager.pauseTimer(sessionId);
      
      if (remaining === null) {
        return socket.emit('error', {
          code: 'NO_TIMER',
          message: 'No active timer for this session'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Quiz paused for session ${sessionId}, remaining: ${remaining}s`);
      
      // Broadcast pause event
      this.io.to(`session:${sessionId}`).emit('quiz:paused', {
        sessionId,
        remaining,
        pausedBy: socket.userId,
        pausedAt: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handlePause:', error.message);
      socket.emit('error', {
        code: 'PAUSE_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle quiz resume event (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  async handleResume(socket, data) {
    try {
      const { sessionId } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can resume quizzes'
        });
      }
      
      const resumed = await this.timerManager.resumeTimer(sessionId);
      
      if (!resumed) {
        return socket.emit('error', {
          code: 'NO_PAUSED_TIMER',
          message: 'No paused timer for this session'
        });
      }
      
      const remaining = await this.timerManager.getRemainingTime(sessionId);
      
      console.log(`[QUIZ_HANDLER] Quiz resumed for session ${sessionId}, remaining: ${remaining}s`);
      
      // Broadcast resume event
      this.io.to(`session:${sessionId}`).emit('quiz:resumed', {
        sessionId,
        remaining,
        resumedBy: socket.userId,
        resumedAt: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleResume:', error.message);
      socket.emit('error', {
        code: 'RESUME_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle quiz end event (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, reason }
   */
  async handleEnd(socket, data) {
    try {
      const { sessionId, reason } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can end quizzes'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Quiz end requested for session ${sessionId} by ${socket.userId}`);
      
      // Stop timer
      this.timerManager.stopTimer(sessionId, reason || 'manual');
      
      // Update session status in Redis
      const sessionInfoStr = await this.redis.get(`${this.sessionInfoPrefix}${sessionId}:info`);
      if (sessionInfoStr) {
        const sessionInfo = JSON.parse(sessionInfoStr);
        sessionInfo.status = 'ended';
        sessionInfo.endedAt = Date.now();
        sessionInfo.endReason = reason || 'manual';
        sessionInfo.endedBy = socket.userId;
        await this.redis.set(`${this.sessionInfoPrefix}${sessionId}:info`, JSON.stringify(sessionInfo));
      }
      
      // Broadcast end event
      this.io.to(`session:${sessionId}`).emit('quiz:end', {
        sessionId,
        reason: reason || 'manual',
        endedBy: socket.userId,
        endedAt: Date.now()
      });
      
      // Force submit all participants
      this.io.to(`session:${sessionId}`).emit('quiz:force-submit', {
        all: true,
        reason: reason || 'manual',
        forcedBy: socket.userId,
        forcedAt: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleEnd:', error.message);
      socket.emit('error', {
        code: 'END_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle answer save event
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, questionId, optionIds, answerData }
   */
  async handleAnswer(socket, data) {
    try {
      const { sessionId, questionId, optionIds, answerData } = data;
      const userId = socket.userId;
      
      // Validate
      if (!sessionId || !questionId) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and Question ID required'
        });
      }
      
      if (!userId) {
        return socket.emit('error', {
          code: 'NOT_AUTHENTICATED',
          message: 'User not authenticated'
        });
      }
      
      // Check session status
      const sessionInfoStr = await this.redis.get(`${this.sessionInfoPrefix}${sessionId}:info`);
      if (sessionInfoStr) {
        const sessionInfo = JSON.parse(sessionInfoStr);
        if (sessionInfo.status === 'ended') {
          return socket.emit('error', {
            code: 'SESSION_ENDED',
            message: 'Session has ended'
          });
        }
      }
      
      // Store answer in Redis
      const answersKey = `${this.answersKeyPrefix}${sessionId}:${userId}`;
      const answerEntry = {
        questionId,
        optionIds: optionIds || [],
        answerData: answerData || null,
        savedAt: Date.now()
      };
      
      await this.redis.hset(answersKey, questionId, JSON.stringify(answerEntry));
      await this.redis.expire(answersKey, 3600);
      
      // Update last activity
      if (this.sessionRooms.has(sessionId)) {
        const userData = this.sessionRooms.get(sessionId).get(userId);
        if (userData) {
          userData.lastActivity = Date.now();
        }
      }
      
      console.log(`[QUIZ_HANDLER] Answer saved: session=${sessionId}, user=${userId}, question=${questionId}`);
      
      // Acknowledge to client
      socket.emit('quiz:answer-saved', {
        success: true,
        questionId,
        savedAt: Date.now()
      });
      
      // Notify teacher room about answer activity (without revealing the answer)
      this.io.to(`session:${sessionId}:teacher`).emit('quiz:answer-activity', {
        userId,
        questionId,
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleAnswer:', error.message);
      socket.emit('error', {
        code: 'ANSWER_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle get answers request (for reconnect)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  async handleGetAnswers(socket, data) {
    try {
      const { sessionId } = data;
      const userId = socket.userId;
      
      if (!sessionId || !userId) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and User ID required'
        });
      }
      
      const answersKey = `${this.answersKeyPrefix}${sessionId}:${userId}`;
      const rawAnswers = await this.redis.hgetall(answersKey);
      
      const answers = {};
      if (rawAnswers) {
        for (const [key, value] of Object.entries(rawAnswers)) {
          answers[key] = JSON.parse(value);
        }
      }
      
      socket.emit('quiz:answers', {
        sessionId,
        answers,
        count: Object.keys(answers).length,
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleGetAnswers:', error.message);
      socket.emit('error', {
        code: 'GET_ANSWERS_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle quiz submit event
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  async handleSubmit(socket, data) {
    try {
      const { sessionId } = data;
      const userId = socket.userId;
      
      if (!sessionId || !userId) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and User ID required'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Submit requested: session=${sessionId}, user=${userId}`);
      
      // Bug #2 fix: Use atomic SET NX to prevent race condition
      // This prevents double submission when two concurrent requests arrive
      const submissionLockKey = `submission:lock:${sessionId}:${userId}`;
      const locked = await this.redis.set(submissionLockKey, '1', 'NX', 'EX', 3600);
      
      if (!locked) {
        // Lock was already set by another request
        return socket.emit('error', {
          code: 'ALREADY_SUBMITTED',
          message: 'Quiz already submitted'
        });
      }
      
      // Get all answers
      const answersKey = `${this.answersKeyPrefix}${sessionId}:${userId}`;
      const rawAnswers = await this.redis.hgetall(answersKey);
      
      const answers = {};
      if (rawAnswers) {
        for (const [key, value] of Object.entries(rawAnswers)) {
          answers[key] = JSON.parse(value);
        }
      }
      
      // Add to submission queue
      const queueKey = this.config.session?.queueKey || 'submission:queue';
      await this.redis.rpush(queueKey, JSON.stringify({
        sessionId,
        userId,
        answers,
        submittedAt: Date.now(),
        socketId: socket.id
      }));
      
      // Mark user as submitted in session tracking
      if (this.sessionRooms.has(sessionId)) {
        const userData = this.sessionRooms.get(sessionId).get(userId);
        if (userData) {
          userData.submitted = true;
          userData.submittedAt = Date.now();
        }
      }
      
      // Acknowledge submission queued
      socket.emit('quiz:submit-queued', {
        success: true,
        sessionId,
        message: 'Submission is being processed',
        submittedAt: Date.now()
      });
      
      // Notify teacher room about submission
      this.io.to(`session:${sessionId}:teacher`).emit('quiz:user-submitted', {
        userId,
        timestamp: Date.now()
      });
      
      // Broadcast submission count to all
      const submittedCount = this.getSubmittedCount(sessionId);
      this.io.to(`session:${sessionId}`).emit('quiz:submission-count', {
        sessionId,
        submittedCount,
        totalParticipants: this.getParticipants(sessionId).length,
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleSubmit:', error.message);
      socket.emit('error', {
        code: 'SUBMIT_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle reconnect event
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, userId }
   */
  async handleReconnect(socket, data) {
    try {
      const { sessionId } = data;
      const userId = socket.userId;
      
      if (!sessionId || !userId) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and User ID required'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Reconnect requested: session=${sessionId}, user=${userId}`);
      
      // Get remaining time
      const remainingTime = await this.timerManager.getRemainingTime(sessionId);
      const timerState = await this.timerManager.getTimerState(sessionId);
      
      // Get stored answers
      const answersKey = `${this.answersKeyPrefix}${sessionId}:${userId}`;
      const rawAnswers = await this.redis.hgetall(answersKey);
      
      const answers = {};
      if (rawAnswers) {
        for (const [key, value] of Object.entries(rawAnswers)) {
          answers[key] = JSON.parse(value);
        }
      }
      
      // Get session info
      const sessionInfoStr = await this.redis.get(`${this.sessionInfoPrefix}${sessionId}:info`);
      const sessionInfo = sessionInfoStr ? JSON.parse(sessionInfoStr) : null;
      
      // Get user state
      const userStateKey = `${this.userStateKeyPrefix}${sessionId}:${userId}`;
      const userStateStr = await this.redis.get(userStateKey);
      const userState = userStateStr ? JSON.parse(userStateStr) : null;
      
      // Check if already submitted
      const submissionLockKey = `submission:lock:${sessionId}:${userId}`;
      const alreadySubmitted = await this.redis.get(submissionLockKey);
      
      // Join room again
      const roomName = `session:${sessionId}`;
      socket.join(roomName);
      socket.join(`${roomName}:${socket.userRole || 'student'}`);
      socket.sessionId = sessionId;
      
      // Update tracking
      if (!this.sessionRooms.has(sessionId)) {
        this.sessionRooms.set(sessionId, new Map());
      }
      this.sessionRooms.get(sessionId).set(userId, {
        socketId: socket.id,
        role: socket.userRole || 'student',
        joinedAt: Date.now(),
        reconnectedAt: Date.now(),
        submitted: !!alreadySubmitted
      });
      
      // Send current state
      socket.emit('quiz:reconnected', {
        success: true,
        sessionId,
        remainingTime,
        timerState,
        answers,
        answersCount: Object.keys(answers).length,
        sessionInfo,
        userState,
        alreadySubmitted: !!alreadySubmitted,
        participantsCount: this.getParticipants(sessionId).length,
        timestamp: Date.now()
      });
      
      // Notify others
      socket.to(roomName).emit('quiz:user-reconnected', {
        userId,
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleReconnect:', error.message);
      socket.emit('error', {
        code: 'RECONNECT_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle submissions status request (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId }
   */
  handleSubmissionsStatus(socket, data) {
    try {
      const { sessionId } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can view submissions status'
        });
      }
      
      if (!sessionId) {
        return socket.emit('error', {
          code: 'SESSION_REQUIRED',
          message: 'Session ID is required'
        });
      }
      
      const participants = this.getParticipants(sessionId);
      const submittedCount = this.getSubmittedCount(sessionId);
      
      socket.emit('quiz:submissions-status-response', {
        sessionId,
        totalParticipants: participants.length,
        submittedCount,
        pendingCount: participants.length - submittedCount,
        participants: participants.map(p => ({
          userId: p.userId,
          role: p.role,
          submitted: p.submitted || false,
          submittedAt: p.submittedAt || null,
          lastActivity: p.lastActivity
        })),
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleSubmissionsStatus:', error.message);
      socket.emit('error', {
        code: 'SUBMISSIONS_STATUS_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle extend time event (teacher only)
   * @param {Object} socket - Socket instance
   * @param {Object} data - Event data { sessionId, extraSeconds }
   */
  async handleExtendTime(socket, data) {
    try {
      const { sessionId, extraSeconds } = data;
      
      // Check authorization
      if (socket.userRole !== 'teacher' && socket.userRole !== 'admin') {
        return socket.emit('error', {
          code: 'UNAUTHORIZED',
          message: 'Only teachers can extend time'
        });
      }
      
      if (!sessionId || !extraSeconds) {
        return socket.emit('error', {
          code: 'INVALID_REQUEST',
          message: 'Session ID and extra seconds required'
        });
      }
      
      const newRemaining = await this.timerManager.extendTimer(sessionId, extraSeconds);
      
      if (newRemaining === null) {
        return socket.emit('error', {
          code: 'NO_TIMER',
          message: 'No active timer for this session'
        });
      }
      
      console.log(`[QUIZ_HANDLER] Time extended for session ${sessionId} by ${extraSeconds}s`);
      
      // Acknowledge to teacher
      socket.emit('quiz:time-extended-ack', {
        success: true,
        sessionId,
        extraSeconds,
        newRemaining,
        extendedBy: socket.userId,
        timestamp: Date.now()
      });
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleExtendTime:', error.message);
      socket.emit('error', {
        code: 'EXTEND_TIME_ERROR',
        message: error.message
      });
    }
  }

  /**
   * Handle user disconnect
   * @param {Object} socket - Socket instance
   */
  async handleDisconnect(socket) {
    try {
      const userId = socket.userId;
      const sessionId = socket.sessionId;
      
      if (!userId || !sessionId) {
        return;
      }
      
      console.log(`[QUIZ_HANDLER] User ${userId} disconnected from session ${sessionId}`);
      
      // Store disconnect state in Redis
      const userStateKey = `${this.userStateKeyPrefix}${sessionId}:${userId}`;
      await this.redis.set(userStateKey, JSON.stringify({
        userId,
        sessionId,
        role: socket.userRole,
        disconnectedAt: Date.now(),
        socketId: socket.id
      }));
      await this.redis.expire(userStateKey, 3600);
      
      // Notify others
      this.io.to(`session:${sessionId}`).emit('quiz:user-disconnected', {
        userId,
        timestamp: Date.now()
      });
      
      // Update tracking (keep user in room for potential reconnect)
      if (this.sessionRooms.has(sessionId)) {
        const userData = this.sessionRooms.get(sessionId).get(userId);
        if (userData) {
          userData.disconnected = true;
          userData.disconnectedAt = Date.now();
        }
      }
      
    } catch (error) {
      console.error('[QUIZ_HANDLER] Error in handleDisconnect:', error.message);
    }
  }

  /**
   * Get participants for a session
   * @param {string} sessionId - Session ID
   * @returns {Array} Participants array
   */
  getParticipants(sessionId) {
    const participants = [];
    if (this.sessionRooms.has(sessionId)) {
      for (const [userId, data] of this.sessionRooms.get(sessionId)) {
        participants.push({
          userId,
          socketId: data.socketId,
          role: data.role,
          joinedAt: data.joinedAt,
          submitted: data.submitted || false,
          submittedAt: data.submittedAt || null,
          lastActivity: data.lastActivity,
          disconnected: data.disconnected || false
        });
      }
    }
    return participants;
  }

  /**
   * Get submitted count for a session
   * @param {string} sessionId - Session ID
   * @returns {number} Number of submitted participants
   */
  getSubmittedCount(sessionId) {
    let count = 0;
    if (this.sessionRooms.has(sessionId)) {
      for (const [, data] of this.sessionRooms.get(sessionId)) {
        if (data.submitted) {
          count++;
        }
      }
    }
    return count;
  }

  /**
   * Cleanup session
   * @param {string} sessionId - Session ID
   */
  async cleanupSession(sessionId) {
    // Get all users in session
    if (this.sessionRooms.has(sessionId)) {
      for (const [userId] of this.sessionRooms.get(sessionId)) {
        // Clean up user state
        await this.redis.del(`${this.userStateKeyPrefix}${sessionId}:${userId}`);
        await this.redis.del(`${this.answersKeyPrefix}${sessionId}:${userId}`);
        await this.redis.del(`submission:lock:${sessionId}:${userId}`);
        
        // Update user sessions
        if (this.userSessions.has(userId)) {
          this.userSessions.get(userId).delete(sessionId);
        }
      }
      this.sessionRooms.delete(sessionId);
    }
    
    // Clean up session info
    await this.redis.del(`${this.sessionInfoPrefix}${sessionId}:info`);
    
    console.log(`[QUIZ_HANDLER] Session ${sessionId} cleaned up`);
  }

  /**
   * Get all active sessions
   * @returns {Object} Active sessions info
   */
  getActiveSessions() {
    const sessions = {};
    for (const [sessionId] of this.sessionRooms) {
      sessions[sessionId] = {
        participantsCount: this.getParticipants(sessionId).length,
        submittedCount: this.getSubmittedCount(sessionId)
      };
    }
    return sessions;
  }
}

module.exports = QuizHandler;