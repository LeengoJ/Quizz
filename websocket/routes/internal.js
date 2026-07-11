// Created: 2026-07-07
// Phase 4.5: Internal API Endpoints
// REST API endpoints for Yii2 backend to communicate with WebSocket server

/**
 * Internal API Routes
 * These endpoints allow the Yii2 backend to:
 * - Sync timer state with WebSocket server
 * - Broadcast events to specific sessions
 * - Get session information
 * - Force submit users
 * 
 * All endpoints require X-API-Key header authentication
 */

const express = require('express');

/**
 * Create internal API router
 * @param {Object} io - Socket.io server instance
 * @param {Object} redis - Redis client instance
 * @param {Object} timerManager - TimerManager instance
 * @param {Object} quizHandler - QuizHandler instance
 * @param {Object} config - Configuration object
 * @returns {Object} Express router
 */
function createInternalRouter(io, redis, timerManager, quizHandler, config) {
  const router = express.Router();

  // Authentication middleware for internal API
  const authMiddleware = (req, res, next) => {
    const apiKey = req.headers['x-api-key'];
    
    const expectedApiKey = config.internalApiKey || process.env.WS_INTERNAL_API_KEY || 'internal_api_key_change_in_production';
    
    if (!apiKey || apiKey !== expectedApiKey) {
      console.log(`[INTERNAL_API] Unauthorized request from ${req.ip}`);
      return res.status(401).json({
        success: false,
        error: 'Unauthorized - Invalid API key',
        code: 'AUTH_INVALID'
      });
    }
    
    next();
  };

  // Apply auth middleware to all routes
  router.use(authMiddleware);

  // ============================================
  // Timer Endpoints
  // ============================================

  /**
   * POST /internal/sync-timer
   * Bug #6 fix: Use timerManager.startTimer() to create tick interval
   * This ensures clients receive quiz:tick events every second
   * Body: { sessionId, endTime, duration }
   * Note: This endpoint now actually starts the timer (ticks broadcast)
   */
  router.post('/sync-timer', async (req, res) => {
    try {
      const { sessionId, endTime, duration } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Calculate duration from endTime if not provided
      let calculatedDuration = duration;
      if (!calculatedDuration && endTime) {
        calculatedDuration = Math.max(1, Math.floor((endTime - Date.now()) / 1000));
      }
      
      if (!calculatedDuration || calculatedDuration <= 0) {
        return res.status(400).json({
          success: false,
          error: 'Invalid duration - timer would end immediately',
          code: 'INVALID_DURATION'
        });
      }
      
      // Bug #6 fix: Actually start timer with tick interval
      const timerInfo = await timerManager.startTimer(sessionId, calculatedDuration);
      
      console.log(`[INTERNAL_API] Timer synced and started for session ${sessionId}, duration: ${calculatedDuration}s`);
      
      res.json({
        success: true,
        message: 'Timer synced and started successfully (ticks active)',
        sessionId,
        duration: calculatedDuration,
        remaining: calculatedDuration,
        endTime: timerInfo.endTime,
        startedAt: timerInfo.startedAt
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in sync-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'SYNC_TIMER_ERROR'
      });
    }
  });

  /**
   * POST /internal/start-timer
   * Start timer from Yii2 backend
   * Body: { sessionId, duration }
   */
  router.post('/start-timer', async (req, res) => {
    try {
      const { sessionId, duration } = req.body;
      
      if (!sessionId || !duration) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId or duration',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Start timer using TimerManager
      const timerInfo = await timerManager.startTimer(sessionId, duration);
      
      console.log(`[INTERNAL_API] Timer started for session ${sessionId}, duration: ${duration}s`);
      
      res.json({
        success: true,
        message: 'Timer started successfully',
        sessionId,
        duration,
        startedAt: timerInfo.startedAt,
        endTime: timerInfo.endTime
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in start-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'START_TIMER_ERROR'
      });
    }
  });

  /**
   * POST /internal/stop-timer
   * Stop timer from Yii2 backend
   * Body: { sessionId, reason }
   */
  router.post('/stop-timer', async (req, res) => {
    try {
      const { sessionId, reason } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Stop timer using TimerManager
      const stopped = timerManager.stopTimer(sessionId, reason || 'backend_request');
      
      if (!stopped) {
        return res.status(404).json({
          success: false,
          error: 'No active timer for this session',
          code: 'NO_TIMER'
        });
      }
      
      console.log(`[INTERNAL_API] Timer stopped for session ${sessionId}`);
      
      res.json({
        success: true,
        message: 'Timer stopped successfully',
        sessionId,
        reason: reason || 'backend_request'
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in stop-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'STOP_TIMER_ERROR'
      });
    }
  });

  /**
   * POST /internal/pause-timer
   * Pause timer from Yii2 backend
   * Body: { sessionId }
   */
  router.post('/pause-timer', async (req, res) => {
    try {
      const { sessionId } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      const remaining = await timerManager.pauseTimer(sessionId);
      
      if (remaining === null) {
        return res.status(404).json({
          success: false,
          error: 'No active timer for this session',
          code: 'NO_TIMER'
        });
      }
      
      console.log(`[INTERNAL_API] Timer paused for session ${sessionId}, remaining: ${remaining}s`);
      
      // Broadcast pause event
      io.to(`session:${sessionId}`).emit('quiz:paused', {
        sessionId,
        remaining,
        pausedAt: Date.now(),
        pausedBy: 'backend'
      });
      
      res.json({
        success: true,
        message: 'Timer paused successfully',
        sessionId,
        remaining
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in pause-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'PAUSE_TIMER_ERROR'
      });
    }
  });

  /**
   * POST /internal/resume-timer
   * Resume timer from Yii2 backend
   * Body: { sessionId }
   */
  router.post('/resume-timer', async (req, res) => {
    try {
      const { sessionId } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      const resumed = await timerManager.resumeTimer(sessionId);
      
      if (!resumed) {
        return res.status(404).json({
          success: false,
          error: 'No paused timer for this session',
          code: 'NO_PAUSED_TIMER'
        });
      }
      
      const remaining = await timerManager.getRemainingTime(sessionId);
      
      console.log(`[INTERNAL_API] Timer resumed for session ${sessionId}, remaining: ${remaining}s`);
      
      res.json({
        success: true,
        message: 'Timer resumed successfully',
        sessionId,
        remaining
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in resume-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'RESUME_TIMER_ERROR'
      });
    }
  });

  /**
   * POST /internal/extend-timer
   * Extend timer duration from Yii2 backend
   * Body: { sessionId, extraSeconds }
   */
  router.post('/extend-timer', async (req, res) => {
    try {
      const { sessionId, extraSeconds } = req.body;
      
      if (!sessionId || !extraSeconds) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId or extraSeconds',
          code: 'MISSING_PARAMS'
        });
      }
      
      const newRemaining = await timerManager.extendTimer(sessionId, extraSeconds);
      
      if (newRemaining === null) {
        return res.status(404).json({
          success: false,
          error: 'No active timer for this session',
          code: 'NO_TIMER'
        });
      }
      
      console.log(`[INTERNAL_API] Timer extended for session ${sessionId} by ${extraSeconds}s`);
      
      res.json({
        success: true,
        message: 'Timer extended successfully',
        sessionId,
        extraSeconds,
        newRemaining
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in extend-timer:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'EXTEND_TIMER_ERROR'
      });
    }
  });

  /**
   * GET /internal/timer-status/:sessionId
   * Get timer status for a session
   */
  router.get('/timer-status/:sessionId', async (req, res) => {
    try {
      const { sessionId } = req.params;
      
      const timerState = await timerManager.getTimerState(sessionId);
      const remaining = await timerManager.getRemainingTime(sessionId);
      const isActive = timerManager.isTimerActive(sessionId);
      const isPaused = timerManager.isTimerPaused(sessionId);
      
      res.json({
        success: true,
        sessionId,
        timerState,
        remaining,
        isActive,
        isPaused
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in timer-status:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'TIMER_STATUS_ERROR'
      });
    }
  });

  // ============================================
  // Broadcast Endpoints
  // ============================================

  /**
   * POST /internal/broadcast
   * Broadcast an event to a session room
   * Body: { sessionId, event, data, targetRole (optional) }
   */
  router.post('/broadcast', (req, res) => {
    try {
      const { sessionId, event, data, targetRole } = req.body;
      
      if (!sessionId || !event) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId or event',
          code: 'MISSING_PARAMS'
        });
      }
      
      let roomName = `session:${sessionId}`;
      
      // If targetRole specified, broadcast to role-specific room
      if (targetRole) {
        roomName = `${roomName}:${targetRole}`;
      }
      
      // Broadcast the event
      io.to(roomName).emit(event, {
        ...data,
        broadcastAt: Date.now()
      });
      
      console.log(`[INTERNAL_API] Event ${event} broadcasted to ${roomName}`);
      
      res.json({
        success: true,
        message: `Event ${event} broadcasted to ${roomName}`,
        sessionId,
        event,
        roomName,
        targetRole: targetRole || 'all'
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in broadcast:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'BROADCAST_ERROR'
      });
    }
  });

  /**
   * POST /internal/broadcast-user
   * Broadcast an event to a specific user (if connected)
   * Body: { sessionId, userId, event, data }
   */
  router.post('/broadcast-user', async (req, res) => {
    try {
      const { sessionId, userId, event, data } = req.body;
      
      if (!sessionId || !userId || !event) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId, userId or event',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Get user's socket from QuizHandler
      const participants = quizHandler.getParticipants(sessionId);
      const userParticipant = participants.find(p => p.userId === userId);
      
      if (!userParticipant || userParticipant.disconnected) {
        return res.status(404).json({
          success: false,
          error: 'User not found or disconnected in this session',
          code: 'USER_NOT_FOUND'
        });
      }
      
      // Emit to specific socket
      const socket = io.sockets.sockets.get(userParticipant.socketId);
      if (socket) {
        socket.emit(event, {
          ...data,
          broadcastAt: Date.now()
        });
        
        console.log(`[INTERNAL_API] Event ${event} sent to user ${userId} in session ${sessionId}`);
        
        res.json({
          success: true,
          message: `Event ${event} sent to user ${userId}`,
          sessionId,
          userId,
          event
        });
      } else {
        res.status(404).json({
          success: false,
          error: 'Socket not found',
          code: 'SOCKET_NOT_FOUND'
        });
      }
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in broadcast-user:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'BROADCAST_USER_ERROR'
      });
    }
  });

  // ============================================
  // Session Info Endpoints
  // ============================================

  /**
   * GET /internal/session-info/:sessionId
   * Get session information including participants and timer
   */
  router.get('/session-info/:sessionId', async (req, res) => {
    try {
      const { sessionId } = req.params;
      
      // Get participants
      const participants = quizHandler.getParticipants(sessionId);
      
      // Get timer state
      const remaining = await timerManager.getRemainingTime(sessionId);
      const timerData = timerManager.activeTimers?.get(sessionId) || null;
      const timerState = await timerManager.getTimerState(sessionId);
      
      // Get connected sockets count
      const clientsInRoom = io.sockets.adapter.rooms.get(`session:${sessionId}`);
      
      // Get session info from Redis
      const sessionInfoStr = await redis.get(`session:${sessionId}:info`);
      const sessionInfo = sessionInfoStr ? JSON.parse(sessionInfoStr) : null;
      
      res.json({
        success: true,
        sessionId,
        sessionInfo,
        participantsCount: participants.length,
        connectedClients: clientsInRoom ? clientsInRoom.size : 0,
        participants: participants.map(p => ({
          userId: p.userId,
          role: p.role,
          submitted: p.submitted || false,
          submittedAt: p.submittedAt || null,
          disconnected: p.disconnected || false
        })),
        timerActive: !!timerData,
        timerState,
        remainingTime: remaining
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in session-info:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'SESSION_INFO_ERROR'
      });
    }
  });

  /**
   * GET /internal/active-sessions
   * Get all active sessions
   */
  router.get('/active-sessions', (req, res) => {
    try {
      const activeSessions = quizHandler.getActiveSessions();
      const activeTimers = timerManager.getAllActiveTimers();
      
      res.json({
        success: true,
        activeSessions,
        activeTimers,
        sessionsCount: Object.keys(activeSessions).length,
        timersCount: Object.keys(activeTimers).length
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in active-sessions:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'ACTIVE_SESSIONS_ERROR'
      });
    }
  });

  /**
   * POST /internal/create-session
   * Create a new session entry
   * Body: { sessionId, quizId, createdBy, settings }
   */
  router.post('/create-session', async (req, res) => {
    try {
      const { sessionId, quizId, createdBy, settings } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Store session info in Redis
      const sessionInfo = {
        sessionId,
        quizId,
        createdBy,
        settings,
        status: 'waiting',
        createdAt: Date.now()
      };
      
      await redis.set(`session:${sessionId}:info`, JSON.stringify(sessionInfo));
      await redis.expire(`session:${sessionId}:info`, 3600);
      
      console.log(`[INTERNAL_API] Session ${sessionId} created`);
      
      res.json({
        success: true,
        message: 'Session created successfully',
        sessionId,
        sessionInfo
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in create-session:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'CREATE_SESSION_ERROR'
      });
    }
  });

  /**
   * POST /internal/end-session
   * End a session
   * Body: { sessionId, reason }
   */
  router.post('/end-session', async (req, res) => {
    try {
      const { sessionId, reason } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Stop timer if active
      timerManager.stopTimer(sessionId, reason || 'backend_end');
      
      // Update session status
      const sessionInfoStr = await redis.get(`session:${sessionId}:info`);
      if (sessionInfoStr) {
        const sessionInfo = JSON.parse(sessionInfoStr);
        sessionInfo.status = 'ended';
        sessionInfo.endedAt = Date.now();
        sessionInfo.endReason = reason || 'backend_end';
        await redis.set(`session:${sessionId}:info`, JSON.stringify(sessionInfo));
      }
      
      // Broadcast end event
      io.to(`session:${sessionId}`).emit('quiz:end', {
        sessionId,
        reason: reason || 'backend_end',
        endedAt: Date.now()
      });
      
      // Force submit all
      io.to(`session:${sessionId}`).emit('quiz:force-submit', {
        all: true,
        reason: reason || 'backend_end',
        forcedAt: Date.now()
      });
      
      console.log(`[INTERNAL_API] Session ${sessionId} ended`);
      
      res.json({
        success: true,
        message: 'Session ended successfully',
        sessionId,
        reason: reason || 'backend_end'
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in end-session:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'END_SESSION_ERROR'
      });
    }
  });

  // ============================================
  // Force Submit Endpoints
  // ============================================

  /**
   * POST /internal/force-submit
   * Force submit users
   * Body: { sessionId, userId (optional), reason }
   */
  router.post('/force-submit', async (req, res) => {
    try {
      const { sessionId, userId, reason } = req.body;
      
      if (!sessionId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId',
          code: 'MISSING_PARAMS'
        });
      }
      
      const forceReason = reason || 'backend_request';
      
      // If userId provided, force submit specific user
      if (userId) {
        // Set submission lock for user
        const submissionLockKey = `submission:lock:${sessionId}:${userId}`;
        await redis.set(submissionLockKey, '1');
        await redis.expire(submissionLockKey, 3600);
        
        // Bug #7 fix: Send directly to user's socket instead of broadcasting to whole room
        const participants = quizHandler.getParticipants(sessionId);
        const userParticipant = participants.find(p => p.userId === userId);
        
        if (userParticipant && userParticipant.socketId) {
          const socket = io.sockets.sockets.get(userParticipant.socketId);
          if (socket) {
            socket.emit('quiz:force-submit', {
              userId,
              reason: forceReason,
              forcedAt: Date.now()
            });
            console.log(`[INTERNAL_API] Force submit sent directly to user ${userId} socket`);
          } else {
            // Socket disconnected, broadcast as fallback
            io.to(`session:${sessionId}`).emit('quiz:force-submit', {
              userId,
              reason: forceReason,
              forcedAt: Date.now()
            });
            console.log(`[INTERNAL_API] Force submit broadcast (socket not found) to user ${userId}`);
          }
        } else {
          // User not found in participants, broadcast as fallback
          io.to(`session:${sessionId}`).emit('quiz:force-submit', {
            userId,
            reason: forceReason,
            forcedAt: Date.now()
          });
          console.log(`[INTERNAL_API] Force submit broadcast (user not found) to user ${userId}`);
        }
        
        console.log(`[INTERNAL_API] Force submit processed for user ${userId} in session ${sessionId}`);
        
        res.json({
          success: true,
          message: `Force submit signal sent to user ${userId}`,
          sessionId,
          userId,
          reason: forceReason
        });
      } else {
        // Force submit all users in session
        io.to(`session:${sessionId}`).emit('quiz:force-submit', {
          all: true,
          reason: forceReason,
          forcedAt: Date.now()
        });
        
        // Set submission locks for all participants
        const participants = quizHandler.getParticipants(sessionId);
        for (const p of participants) {
          if (!p.submitted) {
            const submissionLockKey = `submission:lock:${sessionId}:${p.userId}`;
            await redis.set(submissionLockKey, '1');
            await redis.expire(submissionLockKey, 3600);
            
            // Add to submission queue with current answers
            const answersKey = `${config.timer?.answersKeyPrefix || 'session:answers:'}${sessionId}:${p.userId}`;
            const rawAnswers = await redis.hgetall(answersKey);
            
            const answers = {};
            if (rawAnswers) {
              for (const [key, value] of Object.entries(rawAnswers)) {
                answers[key] = JSON.parse(value);
              }
            }
            
            await redis.rpush(config.session?.queueKey || 'submission:queue', JSON.stringify({
              sessionId,
              userId: p.userId,
              answers,
              submittedAt: Date.now(),
              forceSubmitted: true
            }));
          }
        }
        
        console.log(`[INTERNAL_API] Force submit sent to all users in session ${sessionId}`);
        
        res.json({
          success: true,
          message: 'Force submit signal sent to all users',
          sessionId,
          usersCount: participants.length,
          reason: forceReason
        });
      }
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in force-submit:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'FORCE_SUBMIT_ERROR'
      });
    }
  });

  // ============================================
  // Submission Result Endpoint
  // ============================================

  /**
   * POST /internal/submission-result
   * Send submission result to user via WebSocket
   * Body: { sessionId, userId, result }
   */
  router.post('/submission-result', async (req, res) => {
    try {
      const { sessionId, userId, result } = req.body;
      
      if (!sessionId || !userId) {
        return res.status(400).json({
          success: false,
          error: 'Missing sessionId or userId',
          code: 'MISSING_PARAMS'
        });
      }
      
      // Get user's socket
      const participants = quizHandler.getParticipants(sessionId);
      const userParticipant = participants.find(p => p.userId === userId);
      
      if (userParticipant && !userParticipant.disconnected) {
        const socket = io.sockets.sockets.get(userParticipant.socketId);
        if (socket) {
          socket.emit('submission:result', {
            sessionId,
            userId,
            result,
            timestamp: Date.now()
          });
          
          console.log(`[INTERNAL_API] Submission result sent to user ${userId}`);
        }
      }
      
      // Also notify teacher room about new submission
      io.to(`session:${sessionId}:teacher`).emit('submission:new', {
        sessionId,
        userId,
        result: {
          score: result?.score,
          passed: result?.passed
        },
        timestamp: Date.now()
      });
      
      res.json({
        success: true,
        message: 'Submission result notification sent',
        sessionId,
        userId
      });
      
    } catch (error) {
      console.error('[INTERNAL_API] Error in submission-result:', error.message);
      res.status(500).json({
        success: false,
        error: error.message,
        code: 'SUBMISSION_RESULT_ERROR'
      });
    }
  });

  // ============================================
  // Health Check
  // ============================================

  /**
   * GET /internal/health
   * Get health status of WebSocket server
   */
  router.get('/health', (req, res) => {
    res.json({
      success: true,
      status: 'ok',
      redis: redis.status,
      connectedClients: io.sockets.sockets.size,
      activeTimers: timerManager.activeTimers?.size || 0,
      activeSessions: Object.keys(quizHandler.getActiveSessions()).length,
      timestamp: new Date().toISOString()
    });
  });

  /**
   * GET /internal/stats
   * Get detailed statistics
   */
  router.get('/stats', (req, res) => {
    const activeTimers = timerManager.getAllActiveTimers();
    const activeSessions = quizHandler.getActiveSessions();
    
    res.json({
      success: true,
      stats: {
        connections: {
          total: io.sockets.sockets.size,
          byRoom: Array.from(io.sockets.adapter.rooms.keys()).map(room => ({
            room,
            count: io.sockets.adapter.rooms.get(room)?.size || 0
          }))
        },
        timers: {
          count: Object.keys(activeTimers).length,
          details: activeTimers
        },
        sessions: {
          count: Object.keys(activeSessions).length,
          details: activeSessions
        },
        redis: {
          status: redis.status
        }
      },
      timestamp: new Date().toISOString()
    });
  });

  return router;
}

module.exports = createInternalRouter;