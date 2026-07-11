// Created: 2026-07-07
// Updated: 2026-07-07 - Phase 4: WebSocket Server with modular architecture
// WebSocket Server for Quiz Platform
// Handles realtime countdown, quiz events, and answer synchronization

const express = require('express');
const { createServer } = require('http');
const { Server } = require('socket.io');
const Redis = require('ioredis');
const cors = require('cors');
const crypto = require('crypto');
const config = require('./config');

// Import modules
const TimerManager = require('./lib/TimerManager');
const QuizHandler = require('./handlers/quizHandler');
const createInternalRouter = require('./routes/internal');

// Load environment variables
require('dotenv').config({ path: '../.env' });

// ============================================
// Initialize Express app
// ============================================
const app = express();
const httpServer = createServer(app);

// Middleware
app.use(cors(config.cors));
app.use(express.json());

// ============================================
// Initialize Socket.io server
// ============================================
const io = new Server(httpServer, {
  cors: config.cors,
  pingTimeout: 60000,
  pingInterval: 25000,
  connectTimeout: 45000,
  allowEIO3: true // Support older clients
});

// ============================================
// Initialize Redis clients
// ============================================
const redis = new Redis({
  host: config.redis.host,
  port: config.redis.port,
  password: config.redis.password,
  db: config.redis.db
});

redis.on('connect', () => {
  console.log('[REDIS] Connected to Redis server');
});

redis.on('error', (err) => {
  console.error('[REDIS] Connection error:', err.message);
});

// ============================================
// Initialize Modules
// ============================================
const timerManager = new TimerManager(io, redis, config);
const quizHandler = new QuizHandler(io, redis, timerManager, config);

// ============================================
// JWT Helper Functions
// ============================================
function verifyJWT(token, secret) {
  try {
    if (!token || !secret) {
      return null;
    }
    
    // Simple JWT verification (without external library)
    const parts = token.split('.');
    if (parts.length !== 3) {
      return null;
    }
    
    const [headerB64, payloadB64, signatureB64] = parts;
    
    // Verify signature
    const expectedSignature = crypto
      .createHmac('sha256', secret)
      .update(`${headerB64}.${payloadB64}`)
      .digest('base64url');
    
    if (signatureB64 !== expectedSignature) {
      return null;
    }
    
    // Decode payload
    const payload = JSON.parse(Buffer.from(payloadB64, 'base64url').toString());
    
    // Check expiration
    if (payload.exp && payload.exp < Math.floor(Date.now() / 1000)) {
      return null;
    }
    
    return payload;
  } catch (error) {
    console.error('[AUTH] JWT verification error:', error.message);
    return null;
  }
}

// ============================================
// Socket.io Authentication Middleware
// ============================================
io.use(async (socket, next) => {
  try {
    const token = socket.handshake.auth.token || socket.handshake.headers.authorization;
    
    if (!token) {
      console.log(`[AUTH] No token provided for socket ${socket.id}`);
      // Allow anonymous connection for health check
      socket.isAuthenticated = false;
      return next();
    }
    
    // Remove 'Bearer ' prefix if present
    const tokenValue = token.replace('Bearer ', '');
    
    // Bug #5 fix: Require JWT_SECRET - no hardcoded fallback for security
    const jwtSecret = process.env.JWT_SECRET || config.jwtSecret;
    if (!jwtSecret) {
      console.error('[AUTH] JWT_SECRET is required but not configured');
      return next(new Error('Authentication error: Server configuration missing'));
    }
    
    // Verify token
    const payload = verifyJWT(tokenValue, jwtSecret);
    
    if (!payload) {
      console.log(`[AUTH] Invalid token for socket ${socket.id}`);
      return next(new Error('Authentication error: Invalid token'));
    }
    
    // Attach user info to socket
    socket.isAuthenticated = true;
    socket.userId = payload.sub || payload.user_id || payload.id;
    socket.userRole = payload.role || 'student';
    socket.userName = payload.name || payload.username || 'Unknown';
    
    console.log(`[AUTH] Socket ${socket.id} authenticated as user ${socket.userId} (${socket.userRole})`);
    
    next();
  } catch (error) {
    console.error('[AUTH] Middleware error:', error.message);
    next(new Error('Authentication error'));
  }
});

// ============================================
// Socket.io Connection Handler
// ============================================
io.on('connection', (socket) => {
  console.log(`[SOCKET] Client connected: ${socket.id} (Authenticated: ${socket.isAuthenticated})`);
  
  // Register quiz event handlers
  quizHandler.registerHandlers(socket);
  
  // Handle client disconnect
  socket.on('disconnect', async (reason) => {
    console.log(`[SOCKET] Client disconnected: ${socket.id}, reason: ${reason}`);
    
    // Let quiz handler handle disconnect
    await quizHandler.handleDisconnect(socket);
  });
  
  // Handle connection error
  socket.on('error', (error) => {
    console.error(`[SOCKET] Error on ${socket.id}:`, error.message);
  });
  
  // Handle re-authentication
  socket.on('auth:reconnect', async (data) => {
    const { token } = data;
    
    if (!token) {
      socket.emit('error', { code: 'AUTH_REQUIRED', message: 'Token required for reconnection' });
      return;
    }
    
    const jwtSecret = process.env.JWT_SECRET || config.jwtSecret;
    if (!jwtSecret) {
      socket.emit('error', { code: 'AUTH_ERROR', message: 'Server configuration missing' });
      return;
    }
    const payload = verifyJWT(token, jwtSecret);
    
    if (!payload) {
      socket.emit('error', { code: 'AUTH_INVALID', message: 'Invalid or expired token' });
      return;
    }
    
    socket.isAuthenticated = true;
    socket.userId = payload.sub || payload.user_id || payload.id;
    socket.userRole = payload.role || 'student';
    socket.userName = payload.name || payload.username || 'Unknown';
    
    socket.emit('auth:reconnected', {
      userId: socket.userId,
      role: socket.userRole,
      message: 'Successfully re-authenticated'
    });
    
    console.log(`[AUTH] Socket ${socket.id} re-authenticated as user ${socket.userId}`);
  });
});

// ============================================
// Register Internal API Routes
// ============================================
const internalRouter = createInternalRouter(io, redis, timerManager, quizHandler, config);
app.use('/internal', internalRouter);

// ============================================
// Health Check Endpoint (Public)
// ============================================
app.get('/health', (req, res) => {
  res.json({
    success: true,
    status: 'ok',
    redis: redis.status,
    connectedClients: io.sockets.sockets.size,
    activeTimers: timerManager.activeTimers.size,
    activeSessions: Object.keys(quizHandler.getActiveSessions()).length,
    timestamp: new Date().toISOString()
  });
});

// ============================================
// Graceful Shutdown
// ============================================
process.on('SIGTERM', () => {
  console.log('[SERVER] SIGTERM received, shutting down gracefully...');
  
  // Cleanup timers
  timerManager.cleanup();
  
  // Close Redis connections
  redis.quit();
  
  // Close HTTP server
  httpServer.close(() => {
    console.log('[SERVER] HTTP server closed');
    process.exit(0);
  });
});

process.on('SIGINT', () => {
  console.log('[SERVER] SIGINT received, shutting down gracefully...');
  
  // Cleanup timers
  timerManager.cleanup();
  
  // Close Redis connections
  redis.quit();
  
  // Close HTTP server
  httpServer.close(() => {
    console.log('[SERVER] HTTP server closed');
    process.exit(0);
  });
});

// ============================================
// Start Server
// ============================================
httpServer.listen(config.port, () => {
  console.log(`[SERVER] WebSocket server running on port ${config.port}`);
  console.log(`[SERVER] Health check: http://localhost:${config.port}/health`);
  console.log(`[SERVER] Internal API: http://localhost:${config.port}/internal/*`);
  console.log(`[SERVER] CORS origins: ${JSON.stringify(config.cors.origin)}`);
  console.log(`[SERVER] Modules loaded: TimerManager, QuizHandler, InternalRouter`);
});