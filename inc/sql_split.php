<?php
/**
 * Splitting a .sql file into statements, shared by the migration runner and the first-run wizard.
 *
 * It lived inside migrations/migrate.php, which is CLI-only - so when /install/ tried to import
 * schema.sql through it, the page died with "migrations/migrate.php is CLI only" (found while
 * walking the wizard in a browser, 2026-09-19). The splitter itself is pure string work with no
 * side effects, so it belongs in a file either side can include.
 *
 * Why splitting is needed at all: PDO::exec() of a multi-statement string half-applies and reports
 * only the first error, which is how migration 0037 ended up applied in part and recorded nowhere.
 */

/**
 * Split a migration file into statements on semicolons that are not inside a string or a
 * comment. Deliberately small: these files are DDL plus simple INSERT ... SELECT, with no
 * stored routines, so there are no BEGIN ... END blocks or custom DELIMITERs to honour. If
 * one is ever added, this must learn about DELIMITER before it can be trusted with it.
 */
function wcc_split_sql_statements(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $inS = false; $inD = false; $inBt = false; $inLine = false; $inBlock = false;
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($inLine) {
            $buf .= $c;
            if ($c === "\n") { $inLine = false; }
            continue;
        }
        if ($inBlock) {
            $buf .= $c;
            if ($c === '*' && $next === '/') { $buf .= $next; $i++; $inBlock = false; }
            continue;
        }
        if (!$inS && !$inD && !$inBt) {
            if ($c === '-' && $next === '-') { $inLine = true; $buf .= $c; continue; }
            if ($c === '#') { $inLine = true; $buf .= $c; continue; }
            if ($c === '/' && $next === '*') { $inBlock = true; $buf .= $c; continue; }
        }
        /* A quote only opens or closes a literal when it is not itself escaped, and an odd
           number of preceding backslashes is what "escaped" means. Writing this as a one-line
           ternary got it wrong in a way that quietly made the whole file one statement. */
        $escaped = false;
        if ($c === "'" || $c === '"' || $c === '`') {
            $bs = 0;
            for ($j = $i - 1; $j >= 0 && $sql[$j] === '\\'; $j--) { $bs++; }
            $escaped = ($bs % 2) === 1;
        }
        if (!$escaped) {
            if ($c === "'" && !$inD && !$inBt) { $inS = !$inS; }
            elseif ($c === '"' && !$inS && !$inBt) { $inD = !$inD; }
            elseif ($c === '`' && !$inS && !$inD) { $inBt = !$inBt; }
        }

        if ($c === ';' && !$inS && !$inD && !$inBt) {
            if (trim($buf) !== '') { $out[] = trim($buf); }
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    if (trim($buf) !== '') { $out[] = trim($buf); }
    // drop chunks that are only comments/whitespace
    return array_values(array_filter($out, static function (string $s): bool {
        $stripped = trim(preg_replace('#(--|\#)[^\n]*|/\*.*?\*/#s', '', $s));
        return $stripped !== '';
    }));
}
