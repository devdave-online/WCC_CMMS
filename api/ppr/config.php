<?php
require_once __DIR__ . '/db.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_login();
        // Anyone logged in can read the settings report links need; the full set needs ppr.settings
        $meta = ppr_get_meta($pdo);
        $u = ppr_current_user();
        if (!ppr_user_has_perm($u, 'ppr.settings') && !ppr_user_has_perm($u, 'ppr.config.edit')) {
            // Operators get only the fields report links and the log form use
            ppr_ok([
                'basePublicUrl' => $meta['basePublicUrl'],
                'retentionDays' => $meta['retentionDays'],
                'targetBandPct' => $meta['targetBandPct'],
                'maxLogHours' => $meta['maxLogHours'],
            ]);
        }
        ppr_ok($meta);
    }

    if ($method === 'PUT' || $method === 'POST' || $method === 'PATCH') {
        $actor = ppr_require_perm('ppr.settings');
        $in = ppr_json_input();
        $meta = ppr_get_meta($pdo);
        /* keys not read below - such as a 'webhookUrl' an older client may still send - are ignored,
           so that client does not get an error */
        $base = array_key_exists('basePublicUrl', $in) ? rtrim(trim((string)$in['basePublicUrl']), '/') : $meta['basePublicUrl'];
        /* Report links are built from this and handed out as hrefs: only an http(s) origin, no
           javascript: or data: scheme, no credentials, no query or fragment. Empty = derive. */
        if ($base !== '' && !ppr_valid_public_base((string)$base)) {
            ppr_err('Public URL must be an http:// or https:// address, e.g. https://cmms.example.com', 422);
        }
        $ret = array_key_exists('retentionDays', $in) ? max(1, (int)$in['retentionDays']) : $meta['retentionDays'];
        $band = array_key_exists('targetBandPct', $in)
            ? max(0, min(50, (float)$in['targetBandPct']))
            : (float)$meta['targetBandPct'];
        $maxLog = array_key_exists('maxLogHours', $in)
            ? max(1, min(16, (int)$in['maxLogHours']))
            : (int)$meta['maxLogHours'];
        require_once dirname(__DIR__, 2) . '/inc/module_settings.php';
        wcc_module_settings_set($pdo, 'ppr', [
            'base_public_url' => (string)$base,
            'retention_days'  => (string)(int)$ret,
            'target_band_pct' => (string)(float)$band,
            'max_log_hours'   => (string)(int)$maxLog,
        ]);
        ppr_audit_log($pdo, [
            'action' => 'settings.update',
            'entityType' => 'settings',
            'entityId' => 'meta',
            'entityLabel' => 'PPR settings',
            'summary' => "{$actor['username']} updated PPR settings (maxLogHours={$maxLog})",
            'userId' => $actor['id'],
            'username' => $actor['username'],
            'displayName' => $actor['displayName'],
        ]);
        ppr_ok(ppr_get_meta($pdo));
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
