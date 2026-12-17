<?php
/**
 * backend/cors.php - loaded as the FIRST line of every owner-website API.
 * The browser asks first ("preflight", an OPTIONS request) before a POST with form-data or an Authorization header,
 * and only goes on when that answer is 2xx with these headers. This file answers it straight away (204), before any
 * login check or database work, and adds the same headers to the real answer.
 * The headers are sent ONLY from here (not from .htaccess too) - the same header twice also makes the browser refuse.
 */
if (!headers_sent()) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Max-Age: 86400');   // the browser may skip the preflight for a day
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
