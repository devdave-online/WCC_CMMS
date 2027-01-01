<?php
/**
 * A short start text for a new agent session, to paste or to read: php _ai_ctxt/print-init-summary.php
 */
require_once __DIR__ . '/../inc/cli_only.php';

$c = json_decode((string)file_get_contents(__DIR__ . '/context.json'), true);
if (!is_array($c)) { fwrite(STDERR, "context.json is missing or damaged: run php _ai_ctxt/generate-context.php\n"); exit(2); }

echo "{$c['full_name']} ({$c['project']}) {$c['version']} \"{$c['codename']}\"\n";
echo "A maintenance system for a plant. PHP and MariaDB, no framework, {$c['network']}.\n";
echo "WCC is a base: this site may have changed it. See what: php scripts/changed_files.php\n\n";
foreach ($c['counts'] as $what => $n) { echo str_pad((string)$n, 7, ' ', STR_PAD_LEFT), '  ', str_replace('_', ' ', $what), "\n"; }
echo "\nRead AGENTS.md now. Then, for your task:\n";
foreach (['OVERVIEW.md' => 'what WCC does and where things are', 'AGENT_INSTRUCTIONS.md' => 'how to work on a site\'s copy', 'CONVENTIONS.md' => 'how the code is written',
          'RULES_INDEX.md' => 'which file holds which rule', 'DATA_MODEL.md' => 'the tables', 'KEY_FLOWS.md' => 'the workflows', 'REST_API.md' => 'the API'] as $f => $what) {
    echo '  _ai_ctxt/', str_pad($f, 24), $what, "\n";
}
echo '  ', str_pad('docs/MERGE_GUIDE.md', 33), "merging a newer package into this site\n";
if (is_file(dirname(__DIR__) . '/SITE_CHANGES.md')) { echo '  ', str_pad('SITE_CHANGES.md', 33), "what this site changed and why\n"; }
