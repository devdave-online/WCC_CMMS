<?php
/** Refuse HTTP. Ops scripts must be run from CLI. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI only\n";
    exit;
}
