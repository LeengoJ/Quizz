// Created: 2026-07-07
// Phase 4.2: Timer Manager Module
// Manages countdown timers for quiz sessions with Redis persistence

/**
 * TimerManager - Handles countdown timers for quiz sessions
 * Features:
 * - Start/Stop/Pause/Resume timers
 * - Tick mechanism with configurable interval
 * - Redis persistence for remaining time (reconnect support)
 * - Event emission via Socket.io
 */
class TimerManager {
  /**
   * Create a new TimerManager instance
   * @param {Object} io - Socket.io server instance
   * @param {Object} redis - Redis client instance
   * @param {Object} config - Configuration object
   */
  constructor(io, redis, config) {
    this.io = io;
    this.redis = redis;
    this.config = config;
    
    // In-memory timer storage
    this.activeTimers = new Map();
    
    // Timer configuration
    this.tickInterval = config.timer?.tickInterval || 1000; // 1 second default
    this.keyPrefix = config.timer?.keyPrefix || 'timer:';
    
    console.log('[TIMER_MANAGER] Initialized');
  }

  /**
   * Get Redis key for timer
   * @param {string} sessionId - Session ID
   * @returns {string} Redis key
   */
  getTimerKey(sessionId) {
    return `${this.keyPrefix}${sessionId}`;
  }

  /**
   * Get Redis key for timer state
   * @param {string} sessionId - Session ID
   * @returns {string} Redis state key
   */
  getStateKey(sessionId) {
    return `${this.keyPrefix}${sessionId}:state`;
  }

  /**
   * Get Redis key for paused timer
   * @param {string} sessionId - Session ID
   * @returns {string} Redis paused key
   */
  getPausedKey(sessionId) {
    return `${this.keyPrefix}${sessionId}:paused`;
  }

  /**
   * Start a countdown timer for a session
   * @param {string} sessionId - Session ID
   * @param {number} durationSeconds - Duration in seconds
   * @returns {Promise<Object>} Timer info
   */
  async startTimer(sessionId, durationSeconds) {
    // Stop existing timer if any
    if (this.activeTimers.has(sessionId)) {
      this.stopTimer(sessionId);
    }

    const endTime = Date.now() + durationSeconds * 1000;
    const startedAt = Date.now();

    // Store in Redis with TTL (1 hour)
    await this.redis.set(this.getTimerKey(sessionId), endTime);
    await this.redis.expire(this.getTimerKey(sessionId), 3600); // Bug #9 fix: Add TTL
    
    // Store timer state in Redis
    const timerState = {
      sessionId,
      endTime,
      duration: durationSeconds,
      startedAt,
      isPaused: false,
      isFinished: false
    };
    await this.redis.set(this.getStateKey(sessionId), JSON.stringify(timerState));
    await this.redis.expire(this.getStateKey(sessionId), 3600); // 1 hour expiry

    // Start tick interval
    const intervalId = setInterval(() => {
      this._tick(sessionId, endTime);
    }, this.tickInterval);

    // Store in memory
    this.activeTimers.set(sessionId, {
      intervalId,
      endTime,
      duration: durationSeconds,
      startedAt,
      isPaused: false
    });

    console.log(`[TIMER_MANAGER] Started timer for session ${sessionId}, duration: ${durationSeconds}s`);

    // Bug #3 fix: Removed emit 'quiz:started' here - only emit from QuizHandler.handleStart()
    // which has full context (startedBy, participantsCount)

    return {
      sessionId,
      duration: durationSeconds,
      startedAt,
      endTime
    };
  }

  /**
   * Internal tick function - broadcasts remaining time
   * @param {string} sessionId - Session ID
   * @param {number} endTime - End timestamp
   * @private
   */
  _tick(sessionId, endTime) {
    const timerData = this.activeTimers.get(sessionId);
    
    if (!timerData || timerData.isPaused) {
      return;
    }

    const remaining = Math.max(0, Math.floor((endTime - Date.now()) / 1000));
    const isFinished = remaining === 0;

    // Broadcast tick event
    this.io.to(`session:${sessionId}`).emit('quiz:tick', {
      sessionId,
      remaining,
      isFinished,
      isPaused: false,
      timestamp: Date.now()
    });

    // If timer finished
    if (isFinished) {
      this._handleTimerFinish(sessionId);
    }
  }

  /**
   * Handle timer finish - stop timer and emit end event
   * @param {string} sessionId - Session ID
   * @private
   */
  async _handleTimerFinish(sessionId) {
    console.log(`[TIMER_MANAGER] Timer finished for session ${sessionId}`);
    
    // Stop the timer
    this.stopTimer(sessionId);

    // Update state in Redis
    const stateKey = this.getStateKey(sessionId);
    const existingState = await this.redis.get(stateKey);
    if (existingState) {
      const state = JSON.parse(existingState);
      state.isFinished = true;
      state.finishedAt = Date.now();
      await this.redis.set(stateKey, JSON.stringify(state));
    }

    // Emit end event
    this.io.to(`session:${sessionId}`).emit('quiz:end', {
      sessionId,
      reason: 'timeout',
      finishedAt: Date.now()
    });

    // Trigger force submit for all users
    this.io.to(`session:${sessionId}`).emit('quiz:force-submit', {
      all: true,
      reason: 'timeout',
      forcedAt: Date.now()
    });
  }

  /**
   * Stop a timer for a session
   * @param {string} sessionId - Session ID
   * @param {string} reason - Reason for stopping
   * @returns {Promise<boolean>} Success status
   * Bug #10 fix: Converted to async to properly handle Redis ops
   */
  async stopTimer(sessionId, reason = 'manual') {
    const timerData = this.activeTimers.get(sessionId);
    
    if (!timerData) {
      console.log(`[TIMER_MANAGER] No active timer for session ${sessionId}`);
      return false;
    }

    // Clear interval
    clearInterval(timerData.intervalId);
    
    // Remove from memory
    this.activeTimers.delete(sessionId);

    // Clean up Redis (with await)
    await this.redis.del(this.getTimerKey(sessionId));
    await this.redis.del(this.getPausedKey(sessionId));
    
    // Update state in Redis (with await)
    const existingState = await this.redis.get(this.getStateKey(sessionId));
    if (existingState) {
      const state = JSON.parse(existingState);
      state.isFinished = true;
      state.stoppedAt = Date.now();
      state.stopReason = reason;
      await this.redis.set(this.getStateKey(sessionId), JSON.stringify(state));
    }

    console.log(`[TIMER_MANAGER] Stopped timer for session ${sessionId}, reason: ${reason}`);

    return true;
  }

  /**
   * Pause a timer for a session
   * @param {string} sessionId - Session ID
   * @returns {Promise<number|null>} Remaining time when paused, or null if no timer
   */
  async pauseTimer(sessionId) {
    const timerData = this.activeTimers.get(sessionId);
    
    if (!timerData) {
      console.log(`[TIMER_MANAGER] No active timer for session ${sessionId}`);
      return null;
    }

    if (timerData.isPaused) {
      console.log(`[TIMER_MANAGER] Timer for session ${sessionId} is already paused`);
      return await this.getRemainingTime(sessionId);
    }

    // Clear the interval temporarily
    clearInterval(timerData.intervalId);
    
    // Calculate remaining time
    const remaining = Math.max(0, Math.floor((timerData.endTime - Date.now()) / 1000));
    
    // Update timer data
    timerData.isPaused = true;
    timerData.pausedAt = Date.now();
    timerData.remaining = remaining;

    // Store in Redis
    await this.redis.set(this.getPausedKey(sessionId), remaining);
    
    // Update state in Redis
    const stateKey = this.getStateKey(sessionId);
    const existingState = await this.redis.get(stateKey);
    if (existingState) {
      const state = JSON.parse(existingState);
      state.isPaused = true;
      state.pausedAt = Date.now();
      state.remaining = remaining;
      await this.redis.set(stateKey, JSON.stringify(state));
    }

    console.log(`[TIMER_MANAGER] Paused timer for session ${sessionId}, remaining: ${remaining}s`);

    // Emit pause event
    this.io.to(`session:${sessionId}`).emit('quiz:paused', {
      sessionId,
      remaining,
      pausedAt: Date.now()
    });

    return remaining;
  }

  /**
   * Resume a paused timer
   * @param {string} sessionId - Session ID
   * @returns {Promise<boolean>} Success status
   */
  async resumeTimer(sessionId) {
    const timerData = this.activeTimers.get(sessionId);
    
    // Check if timer exists and is paused
    if (!timerData) {
      // Check if there's a paused timer in Redis
      const pausedTime = await this.redis.get(this.getPausedKey(sessionId));
      if (pausedTime) {
        // Recreate timer from Redis
        return await this._resumeFromRedis(sessionId, parseInt(pausedTime));
      }
      console.log(`[TIMER_MANAGER] No paused timer for session ${sessionId}`);
      return false;
    }

    if (!timerData.isPaused) {
      console.log(`[TIMER_MANAGER] Timer for session ${sessionId} is not paused`);
      return false;
    }

    // Get remaining time from Redis (in case it was updated)
    const pausedTime = await this.redis.get(this.getPausedKey(sessionId));
    const duration = pausedTime ? parseInt(pausedTime) : timerData.remaining;
    
    const endTime = Date.now() + duration * 1000;
    timerData.endTime = endTime;
    timerData.isPaused = false;
    timerData.resumedAt = Date.now();

    // Clear paused key in Redis
    await this.redis.del(this.getPausedKey(sessionId));
    
    // Update end time in Redis
    await this.redis.set(this.getTimerKey(sessionId), endTime);
    
    // Update state in Redis
    const stateKey = this.getStateKey(sessionId);
    const existingState = await this.redis.get(stateKey);
    if (existingState) {
      const state = JSON.parse(existingState);
      state.isPaused = false;
      state.resumedAt = Date.now();
      state.endTime = endTime;
      await this.redis.set(stateKey, JSON.stringify(state));
    }

    // Restart tick interval
    const intervalId = setInterval(() => {
      this._tick(sessionId, endTime);
    }, this.tickInterval);
    
    timerData.intervalId = intervalId;

    console.log(`[TIMER_MANAGER] Resumed timer for session ${sessionId}, remaining: ${duration}s`);

    // Emit resume event
    this.io.to(`session:${sessionId}`).emit('quiz:resumed', {
      sessionId,
      remaining: duration,
      resumedAt: Date.now()
    });

    return true;
  }

  /**
   * Resume timer from Redis storage (for reconnect scenarios)
   * @param {string} sessionId - Session ID
   * @param {number} remainingTime - Remaining time in seconds
   * @returns {Promise<boolean>} Success status
   * @private
   */
  async _resumeFromRedis(sessionId, remainingTime) {
    const endTime = Date.now() + remainingTime * 1000;
    const startedAt = Date.now();

    // Store in Redis
    await this.redis.set(this.getTimerKey(sessionId), endTime);
    await this.redis.del(this.getPausedKey(sessionId));

    // Update state
    const stateKey = this.getStateKey(sessionId);
    const existingState = await this.redis.get(stateKey);
    let duration = remainingTime;
    
    if (existingState) {
      const state = JSON.parse(existingState);
      state.isPaused = false;
      state.resumedAt = Date.now();
      state.endTime = endTime;
      duration = state.duration;
      await this.redis.set(stateKey, JSON.stringify(state));
    }

    // Start tick interval
    const intervalId = setInterval(() => {
      this._tick(sessionId, endTime);
    }, this.tickInterval);

    // Store in memory
    this.activeTimers.set(sessionId, {
      intervalId,
      endTime,
      duration,
      startedAt,
      isPaused: false,
      resumedAt: Date.now()
    });

    console.log(`[TIMER_MANAGER] Resumed timer from Redis for session ${sessionId}, remaining: ${remainingTime}s`);

    // Emit resume event
    this.io.to(`session:${sessionId}`).emit('quiz:resumed', {
      sessionId,
      remaining: remainingTime,
      resumedAt: Date.now()
    });

    return true;
  }

  /**
   * Get remaining time for a session
   * @param {string} sessionId - Session ID
   * @returns {Promise<number|null>} Remaining time in seconds, or null if no timer
   */
  async getRemainingTime(sessionId) {
    // Check paused state first
    const pausedTime = await this.redis.get(this.getPausedKey(sessionId));
    if (pausedTime) {
      return parseInt(pausedTime);
    }

    // Check active timer
    const endTime = await this.redis.get(this.getTimerKey(sessionId));
    if (!endTime) {
      // Check memory
      const timerData = this.activeTimers.get(sessionId);
      if (timerData) {
        return Math.max(0, Math.floor((timerData.endTime - Date.now()) / 1000));
      }
      return null;
    }

    return Math.max(0, Math.floor((parseInt(endTime) - Date.now()) / 1000));
  }

  /**
   * Get full timer state for a session
   * @param {string} sessionId - Session ID
   * @returns {Promise<Object|null>} Timer state object
   */
  async getTimerState(sessionId) {
    const stateKey = this.getStateKey(sessionId);
    const stateStr = await this.redis.get(stateKey);
    
    if (!stateStr) {
      // Try to construct from memory
      const timerData = this.activeTimers.get(sessionId);
      if (timerData) {
        return {
          sessionId,
          endTime: timerData.endTime,
          duration: timerData.duration,
          startedAt: timerData.startedAt,
          isPaused: timerData.isPaused,
          isFinished: false,
          remaining: Math.max(0, Math.floor((timerData.endTime - Date.now()) / 1000))
        };
      }
      return null;
    }

    const state = JSON.parse(stateStr);
    state.remaining = await this.getRemainingTime(sessionId);
    return state;
  }

  /**
   * Check if timer is active for a session
   * @param {string} sessionId - Session ID
   * @returns {boolean} True if timer is active
   */
  isTimerActive(sessionId) {
    return this.activeTimers.has(sessionId);
  }

  /**
   * Check if timer is paused for a session
   * @param {string} sessionId - Session ID
   * @returns {boolean} True if timer is paused
   */
  isTimerPaused(sessionId) {
    const timerData = this.activeTimers.get(sessionId);
    return timerData ? timerData.isPaused : false;
  }

  /**
   * Extend timer duration (add extra time)
   * @param {string} sessionId - Session ID
   * @param {number} extraSeconds - Extra time in seconds
   * @returns {Promise<number|null>} New remaining time, or null if no timer
   */
  async extendTimer(sessionId, extraSeconds) {
    const timerData = this.activeTimers.get(sessionId);
    
    if (!timerData) {
      console.log(`[TIMER_MANAGER] No active timer for session ${sessionId}`);
      return null;
    }

    // Calculate new end time
    const currentRemaining = timerData.isPaused 
      ? await this.getRemainingTime(sessionId) 
      : Math.max(0, Math.floor((timerData.endTime - Date.now()) / 1000));
    
    const newEndTime = Date.now() + (currentRemaining + extraSeconds) * 1000;
    timerData.endTime = newEndTime;
    timerData.extendedAt = Date.now();
    timerData.extensionAmount = extraSeconds;

    // Update in Redis
    await this.redis.set(this.getTimerKey(sessionId), newEndTime);
    
    // If paused, update paused time
    if (timerData.isPaused) {
      await this.redis.set(this.getPausedKey(sessionId), currentRemaining + extraSeconds);
    }

    // Update state
    const stateKey = this.getStateKey(sessionId);
    const existingState = await this.redis.get(stateKey);
    if (existingState) {
      const state = JSON.parse(existingState);
      state.endTime = newEndTime;
      state.duration += extraSeconds;
      state.extendedAt = Date.now();
      state.extensionAmount = extraSeconds;
      if (state.isPaused) {
        state.remaining += extraSeconds;
      }
      await this.redis.set(stateKey, JSON.stringify(state));
    }

    const newRemaining = currentRemaining + extraSeconds;
    console.log(`[TIMER_MANAGER] Extended timer for session ${sessionId} by ${extraSeconds}s, new remaining: ${newRemaining}s`);

    // Emit extend event
    this.io.to(`session:${sessionId}`).emit('quiz:time-extended', {
      sessionId,
      extraSeconds,
      newRemaining,
      extendedAt: Date.now()
    });

    return newRemaining;
  }

  /**
   * Get all active timers
   * @returns {Map} Map of active timers
   */
  getAllActiveTimers() {
    const timers = {};
    for (const [sessionId, data] of this.activeTimers) {
      timers[sessionId] = {
        duration: data.duration,
        startedAt: data.startedAt,
        isPaused: data.isPaused,
        remaining: Math.max(0, Math.floor((data.endTime - Date.now()) / 1000))
      };
    }
    return timers;
  }

  /**
   * Cleanup all timers
   */
  cleanup() {
    for (const [sessionId, timerData] of this.activeTimers) {
      clearInterval(timerData.intervalId);
      this.redis.del(this.getTimerKey(sessionId));
      this.redis.del(this.getPausedKey(sessionId));
      this.redis.del(this.getStateKey(sessionId));
    }
    this.activeTimers.clear();
    console.log('[TIMER_MANAGER] All timers cleaned up');
  }
}

module.exports = TimerManager;