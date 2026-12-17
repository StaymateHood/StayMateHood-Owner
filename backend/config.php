<?php
/**
 * owner_web/api/config.php
 * Leave api_root empty to let bootstrap.php find the main API project by itself.
 * Set it only if it picks the wrong one, e.g.:
 *   'api_root' => '/home/urneststay/public_html',        // live
 *   'api_root' => '/home/urneststay/dev.urneststay.in',  // dev
 */
return [
    'api_root' => '',
    // where uploaded photos are saved = the main site's folder (urneststay.in). Empty = found by itself (/home/<account>/public_html)
    'main_site_root' => '',
    // the main site's web address (the Bookings page calls its approve / decline). Empty = https://urneststay.in
    'main_site_url' => '',
    // the chat websocket (the SAME one the app uses). Empty = wss://urneststay.in/socket
    'socket_url' => '',
    // how THIS server reaches the chat server when the website sends a message. Empty = tcp://127.0.0.1:8100
    // (same machine, the chat server's port); if that fails it uses socket_url
    'socket_internal' => '',
];
