<?php
/**
 * WCC - the PPR and PPCL modules' own settings, kept in app_settings with everything else.
 *
 * Until 2026-09-16 each module carried a one-row table of its own (ppr_meta, ppcl_s_meta):
 * two tables, two shapes, two sets of accessors, for eleven values between them - while the
 * application already had a key/value store that the Admin Panel, KPI targets, Quick Resolve
 * and the backup schedule all use. Finding E10; consolidated on David's decision.
 *
 * Keys are PREFIXED with the module ("ppr.retention_days"), because app_settings is unique on
 * setting_key alone - `category` is a label for grouping in the UI, not part of the identity.
 * Getting that wrong would have let one module's "theme" silently overwrite the other's.
 *
 * Values are text, as everything in app_settings is. Callers cast, and keep their own clamps:
 * the clamping is domain knowledge (a target band is 0..50%), not storage behaviour.
 */

/**
 * Every setting for a module, with the prefix stripped: ['retention_days' => '730', ...].
 * Missing keys are simply absent - the caller supplies its own defaults, so a fresh install
 * and a deleted row behave identically.
 *
 * @return array<string,string>
 */
function wcc_module_settings(PDO $pdo, string $module): array
{
    $prefix = strtolower(trim($module)) . '.';
    $st = $pdo->prepare('SELECT setting_key, setting_value FROM app_settings WHERE setting_key LIKE ?');
    $st->execute([$prefix . '%']);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[substr((string)$row['setting_key'], strlen($prefix))] = (string)$row['setting_value'];
    }
    return $out;
}

/** One setting, or $default when it has never been written. */
function wcc_module_setting(PDO $pdo, string $module, string $key, ?string $default = null): ?string
{
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([strtolower(trim($module)) . '.' . $key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

/**
 * Write one setting. $category is what the Admin Panel groups the row under ('PPR'/'PPCL').
 */
function wcc_module_setting_set(PDO $pdo, string $module, string $key, string $value, ?string $category = null): void
{
    $module = strtolower(trim($module));
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value)
                   VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), category = VALUES(category)')
        ->execute([$category ?? strtoupper($module), $module . '.' . $key, $value]);
}

/** Write several at once. */
function wcc_module_settings_set(PDO $pdo, string $module, array $values, ?string $category = null): void
{
    foreach ($values as $k => $v) {
        wcc_module_setting_set($pdo, $module, (string)$k, (string)$v, $category);
    }
}

/**
 * Raise a counter to at least $value and return what it now holds.
 *
 * This is PPCL's record sequence, which used `UPDATE ... SET record_seq = GREATEST(record_seq, ?)`
 * against its own table. The GREATEST matters and is kept: two devices registering records at
 * once must not walk the sequence backwards. Done in one statement for the same reason - a
 * read-then-write here would be a race on the number that names a 15-year quality record.
 */
function wcc_module_counter_raise(PDO $pdo, string $module, string $key, int $value, ?string $category = null): int
{
    $module = strtolower(trim($module));
    $full = $module . '.' . $key;
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value)
                   VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = GREATEST(CAST(setting_value AS SIGNED), CAST(VALUES(setting_value) AS SIGNED))')
        ->execute([$category ?? strtoupper($module), $full, (string)$value]);
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([$full]);
    return (int)$st->fetchColumn();
}
