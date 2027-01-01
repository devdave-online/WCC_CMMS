<?php
/* OP-105: the yearly plan on paper - A3 or A4 landscape, each group on its own pages, light colours, and every state with its own sign so
   that it reads in black and white. Included by _maint/pm_plan.php with $data, $levels, $months, $year, $e. */
require_once __DIR__ . '/i18n.php';
/**
 * @var array<string,mixed> $data
 * @var array<int, array<string,mixed>> $levels
 * @var array<int,string> $months
 * @var int $year
 * @var callable(mixed): string $e
 */
$paper = ($_GET['print'] ?? '') === 'a3' ? 'A3' : 'A4';
$byGroup = [];
foreach ($data['rows'] as $r) { $byGroup[$r['group']][] = $r; }
?><!DOCTYPE html>
<html lang="<?= $e(wcc_locale()) ?>" dir="<?= $e(wcc_locale_dir()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e(__('pm_plan.title') . ' ' . $year) ?></title>
<link rel="stylesheet" href="<?= $e(wcc_asset('/css/pm-plan-print.css')) ?>">
<style nonce="<?= WCC_CN ?>">@page { size: <?= $paper ?> landscape; margin: 8mm; }</style>
<script nonce="<?= WCC_CN ?>">addEventListener('DOMContentLoaded', function () { document.getElementById('go').addEventListener('click', function () { print(); }); });</script>
</head>
<body class="is-<?= strtolower($paper) ?>">
<p class="noprint"><button type="button" id="go"><?= __e('pm_plan.print', ['paper' => $paper]) ?></button></p>
<?php if ($byGroup === []): ?><p><?= __e('pm_plan.empty_filter') ?></p><?php endif; ?>
<?php foreach ($byGroup as $g => $rows):
    $sum = array_fill(1, 12, ['n' => 0, 'minutes' => 0]); ?>
<section>
<table>
    <thead>
        <tr><th colspan="13" class="cap"><span dir="auto"><?= $e(__('pm_plan.title') . ' ' . $year . ' – ' . $data['groups'][$g]) ?></span>
            <small><?php foreach (WCC_PM_PLAN_STATES as $s => $sign): ?><span class="k"><?= $sign ?> <?= $e(wcc_pm_plan_state_name($s)) ?></span> <?php endforeach; ?></small></th></tr>
        <tr><th class="m"><?= __e('pm_plan.machine') ?></th><?php foreach ($months as $name): ?><th><?= $e($name) ?></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
    <?php $where = null;
    foreach ($rows as $r):
        if ([$r['shop'], $r['line']] !== $where): $where = [$r['shop'], $r['line']]; ?><tr class="p"><th colspan="13" dir="auto"><?= $e(implode(' › ', array_filter($where, static fn(string $s): bool => $s !== ''))) ?></th></tr><?php endif; ?>
        <tr><th class="m" dir="auto"><?= $e($r['name']) ?></th><?php foreach ($months as $m => $name): ?><td><?php foreach ($r['months'][$m] ?? [] as $i):
            if ($i['state'] !== 'covered' && $i['state'] !== 'skipped') { $sum[$m]['n']++; $sum[$m]['minutes'] += $i['minutes']; } ?><span class="j is-<?= $i['state'] ?>"><?= WCC_PM_PLAN_STATES[$i['state']] ?> <bdi><?= $e(wcc_pm_plan_tag((string)($levels[$i['level']]['name'] ?? ''))) ?></bdi> <?= (int)substr((string)$i['date'], 8, 2) ?></span> <?php endforeach; ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
        <tr class="s"><th class="m"><?= __e('pm_plan.sum') ?></th><?php foreach ($sum as $x): ?><td><?= $e(__n('pm_plan.n_jobs', $x['n'])) ?><br><?= __e('pm_plan.n_hours', ['n' => wcc_pm_plan_hours($x['minutes'])]) ?></td><?php endforeach; ?></tr>
    </tbody>
</table>
</section>
<?php endforeach; ?>
</body>
</html>
