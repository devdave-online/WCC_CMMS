<?php
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode([
    'status' => 'error',
    'message' => 'This endpoint is retired. Use /api/submit_instant_resolve.php with a session and CSRF token.',
]);
