// Created: 2026-07-07
// Configuration for WebSocket Server

module.exports = {
  // Server configuration
  port: process.env.WS_PORT || 3001,
  
  // Redis configuration
  redis: {
    host: process.env.REDIS_HOST || 'localhost',
    port: parseInt(process.env.REDIS_PORT) || 6379,
    password: process.env.REDIS_PASSWORD || 'redis_password',
    db: 0
  },
  
  // CORS configuration for frontend
  cors: {
    origin: ['http://localhost:8080', 'http://localhost:3000', 'http://localhost:5500'],
    methods: ['GET', 'POST'],
    credentials: true
  },
  
  // Internal API key for Yii2 backend communication
  internalApiKey: process.env.WS_INTERNAL_API_KEY || 'internal_api_key_change_in_production',
  
  // Timer configuration
  timer: {
    // Tick interval in milliseconds (1 second)
    tickInterval: 1000,
    // Redis key prefix for timer
    keyPrefix: 'timer:',
    // Redis key prefix for session answers
    answersKeyPrefix: 'session:answers:',
    // Redis key prefix for user state
    userStateKeyPrefix: 'user:state:'
  },
  
  // Session configuration
  session: {
    // Lock key prefix for submission
    lockKeyPrefix: 'submission:lock:',
    // Queue key for submissions
    queueKey: 'submission:queue'
  }
};