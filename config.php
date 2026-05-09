<?php
/**
 * Configuration File - Nepal Education Portal
 * IMPORTANT: Do NOT expose this file publicly. 
 * Add this file to .htaccess deny or store outside web root for production.
 */

// Prevent direct access
if (!defined('PORTAL_ACCESS')) {
    http_response_code(403);
    die(json_encode(['error' => 'Direct access forbidden']));
}

// ============================================================
// SEE Result API Configuration
// Replace with your actual API credentials from NEB / result provider
// ============================================================
define('SEE_API_KEY', 'YOUR_SEE_API_KEY_HERE');
define('SEE_API_BASE_URL', 'https://api.somalepublic.com/see/result'); // Replace with actual endpoint
define('SEE_API_TIMEOUT', 30); // seconds

// ============================================================
// Database Configuration (for future integration)
// ============================================================
define('DB_HOST', 'localhost');
define('DB_NAME', 'nepal_edu_portal');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ============================================================
// Application Settings
// ============================================================
define('APP_ENV', 'development'); // 'development' | 'production'
define('APP_VERSION', '1.0.0');
define('RATE_LIMIT_PER_MINUTE', 10); // max API requests per IP per minute
define('ALLOWED_ORIGINS', ['http://localhost', 'https://yourdomain.gov.np']); // CORS whitelist

// ============================================================
// Logging
// ============================================================
define('LOG_ERRORS', true);
define('LOG_FILE', __DIR__ . '/logs/api_errors.log');
