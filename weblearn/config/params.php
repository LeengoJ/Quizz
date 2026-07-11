<?php

// Created: 2026-07-07
// Application parameters

return [
    'adminEmail' => 'admin@kyna.edu',
    'senderEmail' => 'noreply@kyna.edu',
    'senderName' => 'Kyna Quiz Platform',
    
    // WebSocket server configuration
    'wsBaseUrl' => getenv('WS_BASE_URL') ?: 'http://localhost:3001',
    'wsInternalApiKey' => getenv('WS_INTERNAL_API_KEY') ?: '',
];
