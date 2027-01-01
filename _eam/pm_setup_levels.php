<?php
/* PM setup: levels that add up (OP-106). Drawn by _eam/setup_vault_pm_actions.php, which handles the forms: step 1's order of the
   levels and the card for levels that fall due together (type=pm_overlap), and the fields step 3's checklist form gained.
   js/pm-setup-levels.js fills and empties those fields. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';

/** Step 1: when levels fall due together. @param array{mode:string, days:int} $s */
function pm_setup_overlap_card(array $s): void
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
            <div class="pm-card pm-card-below">
                <h3><?= __e('pm_overlap.settings_title') ?></h3>
                <form method="POST" action="setup_vault_pm_actions.php?step=1" class="pm-form" id="pmOverlapForm">
                    <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
                    <input type="hidden" name="type" value="pm_overlap">
                    <p class="pm-note"><?= __e('pm_overlap.settings_note') ?></p>
                    <label class="pm-choice"><input type="radio" name="mode" value="auto"<?= $s['mode'] === 'auto' ? ' checked' : '' ?>> <span><?= __e('pm_overlap.mode_auto') ?></span></label>
                    <label class="pm-choice"><input type="radio" name="mode" value="ask"<?= $s['mode'] === 'ask' ? ' checked' : '' ?>> <span><?= __e('pm_overlap.mode_ask') ?></span></label>
                    <label class="pm-short"><?= __e('pm_overlap.days') ?>
                        <input type="number" name="days" min="0" max="<?= WCC_PM_OVERLAP_DAYS_MAX ?>" required value="<?= $s['days'] ?>"></label>
                    <p class="pm-note"><?= __e('pm_overlap.days_note') ?></p>
                    <div><button type="submit" class="pill-btn pill-primary"><?= __e('mgmt.app_settings.save') ?></button></div>
                </form>
            </div>
<?php
}

/**
 * Step 3: the fields under a checklist's tasks.
 * @param array<int, array{id:int, name:string, description:string, days:int, order:int}> $levels
 * @param list<array<string,mixed>> $machines
 * @param list<string> $types
 * @param list<array{category_id:int|string, name:string}> $categories
 * @param list<array<string,mixed>> $parts
 */
function pm_setup_checklist_fields(array $levels, array $machines, array $types, array $categories, array $parts): void
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
            <div class="pm-form pm-cl-more" id="pmClMore">
                <fieldset class="pm-parts" id="pmClIncludes">
                    <legend><?= __e('pm_levels.also') ?></legend>
                    <p class="pm-note" id="pmClIncludesNone"><?= __e('pm_levels.also_none') ?></p>
                    <div class="pm-checks">
                        <?php foreach (array_values($levels) as $i => $l): ?>
                        <label class="pm-choice" data-level-order="<?= $i ?>" data-level-id="<?= $l['id'] ?>" hidden><input type="checkbox" name="include_levels[]" value="<?= $l['id'] ?>"> <span dir="auto"><?= __e('pm_levels.also_level', ['level' => $l['name']]) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <p class="pm-note"><?= __e('pm_levels.also_note') ?></p>
                </fieldset>
                <fieldset class="pm-parts">
                    <legend><?= __e('pm_levels.standard') ?></legend>
                    <p class="pm-note"><?= __e('pm_levels.standard_note') ?></p>
                    <ul class="pm-pick-rows" id="pmClStandards"></ul>
                    <div class="pm-row pm-row-3">
                        <label for="pmStdMachine"><?= __e('pm_levels.scope_machine') ?>
                            <select id="pmStdMachine" data-wcc-combo data-std-scope="machine"><option value=""><?= __e('pm_levels.add_machine') ?></option>
                                <?php foreach ($machines as $m): ?><option value="<?= (int)$m['equip_id'] ?>"><?= $e($m['equip_name']) ?></option><?php endforeach; ?></select></label>
                        <label for="pmStdType"><?= __e('pm_levels.scope_type') ?>
                            <select id="pmStdType" data-wcc-combo data-std-scope="type"><option value=""><?= __e('pm_levels.add_type') ?></option>
                                <?php foreach ($types as $t): ?><option value="<?= $e($t) ?>"><?= $e($t) ?></option><?php endforeach; ?></select></label>
                        <label for="pmStdCategory"><?= __e('pm_levels.scope_category') ?>
                            <select id="pmStdCategory" data-wcc-combo data-std-scope="category"><option value=""><?= __e('pm_levels.add_category') ?></option>
                                <?php foreach ($categories as $c): ?><option value="<?= (int)$c['category_id'] ?>"><?= $e($c['name']) ?></option><?php endforeach; ?></select></label>
                    </div>
                </fieldset>
                <fieldset class="pm-parts">
                    <legend><?= __e('pm_levels.parts') ?></legend>
                    <p class="pm-note"><?= __e('pm_levels.parts_note') ?></p>
                    <ul class="pm-pick-rows" id="pmClParts"></ul>
                    <label for="pmClPartAdd"><?= __e('pm_levels.parts_add') ?>
                        <select id="pmClPartAdd" data-wcc-combo><option value=""><?= __e('pm_setup.parts_filter') ?></option>
                            <?php foreach ($parts as $p): ?><option value="<?= (int)$p['part_id'] ?>"><?= $e($p['part_name'] . ((string)$p['internal_code'] !== '' ? ' (' . $p['internal_code'] . ')' : '')) ?></option><?php endforeach; ?></select></label>
                </fieldset>
                <label for="pmClNote"><?= __e('pm_levels.safety') ?>
                    <textarea name="safety_note" id="pmClNote" rows="3" maxlength="<?= WCC_PM_NOTE_MAX ?>"></textarea></label>
                <p class="pm-note"><?= __e('pm_levels.safety_help') ?></p>
            </div>
<?php
}

/**
 * Step 3: what a checklist card says about its lower levels, standards, parts and note.
 * @param array<int, array{id:int, name:string, description:string, days:int, order:int}> $levels
 * @param list<int> $includes
 * @param list<array{scope:string, target:string, name:string}> $standards
 * @param list<array{part_id:int, name:string, qty:int}> $parts
 */
function pm_setup_checklist_summary(array $levels, array $includes, array $standards, array $parts, string $note): void
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $line = static function (string $label, array $items) use ($e): void {
        if ($items !== []) { echo '<p class="pm-cl-line"><strong>' . $e($label) . '</strong> ' . implode(' ', array_map(static fn(string $t): string => '<span class="pm-tag" dir="auto">' . $e($t) . '</span>', $items)) . '</p>'; }
    };
    $line(__('pm_levels.also'), array_values(array_map(static fn(array $l): string => $l['name'], array_filter($levels, static fn(array $l): bool => in_array($l['id'], $includes, true)))));
    $line(__('pm_levels.standard'), array_map(static fn(array $s): string => __($s['scope'] === 'machine' ? 'pm_levels.for_machine' : ($s['scope'] === 'type' ? 'pm_levels.for_type' : 'pm_levels.for_category'), ['name' => $s['name']]), $standards));
    $line(__('pm_levels.parts'), array_map(static fn(array $p): string => $p['name'] . ' × ' . $p['qty'], $parts));
    if ($note !== '') { echo '<p class="pm-cl-line"><strong>' . __e('pm_levels.safety') . '</strong> <span dir="auto">' . $e(mb_strimwidth($note, 0, 160, '…', 'UTF-8')) . '</span></p>'; }
}
