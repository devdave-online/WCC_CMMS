<?php
/* PM setup, step 5: schedules. pm_setup_step5_render() is called by _eam/setup_vault_pm_actions.php, which loads
   what it draws and handles both forms (type=cycle_unit, type=pm_schedule -> inc/pm_setup.php). A function with its
   inputs named, not a partial reading the page's variables. This was the PM configurator hidden in System Settings. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * @param list<array<string,mixed>> $pm_equipment
 * @param list<array<string,mixed>> $pm_parts
 * @param list<array<string,mixed>> $pm_schedules
 * @param list<array<string,mixed>> $maintenance_levels
 * @param list<array<string,mixed>> $checklists
 */
function pm_setup_step5_render(int $step, array $pm_equipment, array $pm_parts, array $pm_schedules, string $pm_cycle_unit, array $maintenance_levels, array $checklists): void
{
$__e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
        <section class="pm-step-panel" id="pmStep5" aria-label="<?= __e('pm_setup.step.schedules') ?>"<?= $step === 5 ? '' : ' hidden' ?>>
            <div class="pm-card">
                <h3><?= __e('mgmt.app_settings.what_counts_as_a_cycle') ?></h3>
                <form method="POST" action="setup_vault_pm_actions.php?step=5" class="pm-form">
                    <input type="hidden" name="csrf" value="<?= $__e(wcc_csrf_token()) ?>">
                    <input type="hidden" name="type" value="cycle_unit">
                    <?php /* where the counter is corrected: the vault, which only machine editors open (2026-10-28) */ ?>
                    <p class="pm-note"><?= can('manage_equipment') ? __('mgmt.app_settings.a_closed_production_workblock_advances') : __e('pm_setup.cycles_note_pm') ?></p>
                    <label class="pm-choice"><input type="radio" name="pm_cycle_unit" value="good" <?= $pm_cycle_unit === 'good' ? 'checked' : '' ?>> <span><?= __('mgmt.app_settings.good_units_only_good_output') ?></span></label>
                    <label class="pm-choice"><input type="radio" name="pm_cycle_unit" value="total" <?= $pm_cycle_unit === 'total' ? 'checked' : '' ?>> <span><?= __('mgmt.app_settings.good_scrap_every_unit_the') ?></span></label>
                    <div><button type="submit" class="pill-btn pill-primary"><?= __e('mgmt.app_settings.save') ?></button></div>
                </form>
            </div>

            <div class="pm-two">
                <div class="pm-card">
                    <h3><?= __e('mgmt.app_settings.create_pm_schedule') ?></h3>
                    <form method="POST" action="setup_vault_pm_actions.php?step=5" class="pm-form">
                        <input type="hidden" name="csrf" value="<?= $__e(wcc_csrf_token()) ?>">
                        <input type="hidden" name="type" value="pm_schedule">
                        <label><?= __e('mgmt.app_settings.schedule_title') ?>
                            <input type="text" name="pm_title" maxlength="255" required></label>
                        <label><?= __e('mgmt.app_settings.description_instructions') ?>
                            <textarea name="pm_desc" rows="2"></textarea></label>
                        <label><?= __e('mgmt.app_settings.target_equipment') ?>
                            <select name="pm_equipment_id" id="pmSchedMachine" required>
                                <option value=""><?= __e('mgmt.app_settings.select_equipment') ?></option>
                                <?php foreach ($pm_equipment as $eq): ?>
                                <option value="<?= (int)$eq['equip_id'] ?>"><?= $__e($eq['equip_name']) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                        <div class="pm-row">
                            <label><?= __e('mgmt.app_settings.frequency_days') ?>
                                <input type="number" name="pm_frequency" min="1" max="36500" required></label>
                            <label><?= __e('pm_setup.cycles') ?>
                                <input type="number" name="pm_cycles" min="1" placeholder="<?= __e('pm_setup.cycles_placeholder') ?>"></label>
                        </div>
                        <p class="pm-note"><?= __e('pm_setup.cycles_help') ?></p>
                        <div class="pm-row">
                            <label><?= __e('mgmt.app_settings.maintenance_level') ?>
                                <select name="pm_level_id" id="pmSchedLevel">
                                    <option value=""><?= __e('mgmt.app_settings.none_inherit_from_checklist') ?></option>
                                    <?php foreach ($maintenance_levels as $lv): ?>
                                    <option value="<?= (int)$lv['id'] ?>"><?= $__e($lv['level_name']) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <label><?= __e('mgmt.app_settings.checklist') ?>
                                <select name="pm_checklist_id" id="pmSchedChecklist">
                                    <option value=""><?= __e('mgmt.app_settings.none') ?></option>
                                    <?php foreach ($checklists as $cl): ?>
                                    <option value="<?= (int)$cl['checklist_id'] ?>"><?= $__e($cl['title']) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                        </div>
                        <fieldset class="pm-parts">
                            <legend><?= __e('mgmt.app_settings.required_parts_search_select') ?></legend>
                            <input type="search" class="pm-parts-filter" placeholder="<?= __e('pm_setup.parts_filter') ?>" aria-label="<?= __e('pm_setup.parts_filter') ?>" data-cn="<?= WCC_CN ?>" data-on-input="filterPmParts(this)">
                            <div class="pm-parts-list">
                                <?php foreach ($pm_parts as $p): ?>
                                <label><input type="checkbox" name="pm_parts[]" value="<?= (int)$p['part_id'] ?>"> <span><?= $__e($p['part_name'] . ' (' . $p['internal_code'] . ')') ?></span></label>
                                <?php endforeach; ?>
                                <?php if (!$pm_parts): ?><p class="pm-note"><?= __e('pm_setup.no_parts') ?></p><?php endif; ?>
                            </div>
                        </fieldset>
                        <?php /* OP-106: the closest checklist is proposed, and what the order will hold is shown */ ?>
                        <div class="pm-preview" data-pm-preview data-machine="#pmSchedMachine" data-level="#pmSchedLevel" data-checklist="#pmSchedChecklist" data-parts="pm_parts[]" hidden></div>
                        <p class="pm-note"><?= __e('pm_setup.first_wo_help') ?></p>
                        <div><button type="submit" class="pill-btn pill-success"><?= __e('pm_setup.save_schedule') ?></button></div>
                    </form>
                </div>

                <div class="pm-card">
                    <h3><?= __e('pm_setup.schedules_title') ?> <span class="pm-count"><?= count($pm_schedules) ?></span></h3>
                    <div class="pm-table-wrap">
                        <table class="wcc-table pm-schedules">
                            <thead><tr>
                                <th><?= __e('mgmt.app_settings.title') ?></th>
                                <th><?= __e('mgmt.app_settings.equipment') ?></th>
                                <th><?= __e('pm_setup.col.level') ?></th>
                                <th><?= __e('pm_setup.col.every') ?></th>
                                <th><?= __e('pm_setup.col.next') ?></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($pm_schedules as $pm): ?>
                                <tr<?= (int)$pm['active'] === 1 ? '' : ' class="is-retired"' ?>>
                                    <td><?= $__e($pm['title']) ?><?php if ((int)$pm['active'] !== 1): ?> <span class="pm-tag"><?= __e('pm_setup.retired') ?></span><?php endif; ?></td>
                                    <td><?= $__e($pm['equip_name'] ?? '—') ?><?php if (!empty($pm['equip_deleted'])): ?> <span class="pm-tag"><?= __e('pm_setup.machine_retired') ?></span><?php endif; ?></td>
                                    <td><?= $__e($pm['level_name'] ?? '—') ?></td>
                                    <td><?php
                                        $every = [];
                                        if ((int)$pm['frequency_days'] > 0) { $every[] = __('pm_setup.every_days', ['n' => (int)$pm['frequency_days']]); }
                                        if ((int)$pm['frequency_cycles'] > 0) { $every[] = __('pm_setup.every_cycles', ['n' => (int)$pm['frequency_cycles']]); }
                                        echo $__e($every ? implode(' / ', $every) : '—');
                                    ?></td>
                                    <td class="pm-num"><?= $__e($pm['next_run_date'] ?? '—') ?><?php if ($pm['next_run_cycles'] !== null): ?><br><span class="pm-note"><?= __e('pm_setup.at_cycles', ['n' => (int)$pm['next_run_cycles']]) ?></span><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$pm_schedules): ?>
                                <tr><td colspan="5" class="pm-empty"><?= __e('pm_setup.no_schedules') ?></td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="pm-note"><?= __e(can('manage_equipment') ? 'pm_setup.edit_in_vault' : 'pm_setup.edit_on_record') ?></p>
                </div>
            </div>
        </section>
<?php
}
