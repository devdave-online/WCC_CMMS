<?php
/**
 * DTMS's API is gone: DTMS became People & Competence on 2026-10-01 (migration 0050 moved its data into
 * the pcm_* tables). Any caller is told so - 410 Gone, with where the training pages are now - instead of
 * reaching code that would re-create the old tables.
 */
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['error' => 'DTMS was replaced by People & Competence.', 'location' => '/_pcm/my_training.php']);
exit;
