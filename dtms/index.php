<?php
/**
 * DTMS became People & Competence on 2026-10-01: training documents, assignments and signatures live in
 * _pcm/ (migration 0050 moved the data and dropped the dtms_* tables). A bookmark or an old link lands on
 * the training list - the page DTMS's readers opened it for.
 */
header('Location: /_pcm/my_training.php', true, 301);
exit;
