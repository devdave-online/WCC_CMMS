<?php
require_once __DIR__ . '/csp.php';   /* WCC_CN - the nonce of the report's one script */
require_once __DIR__ . '/i18n.php';  /* __() for the person-in-charge mark (OP-69) - loaded here, not assumed */
/**
 * Generates beautiful static HTML reports for DTMS.
 */
require_once __DIR__ . '/kpi.php';
require_once __DIR__ . '/techident.php';   /* people by name, not badge (F006) */

/**
 * Render a maintenance report and RETURN it. Touches no filesystem.
 *
 * OB1.5.0: split out of wcc_build_dtms_report() so a report can be produced at the
 * moment it is asked for. Reports were previously written to disk on ticket create AND
 * close, whether or not anyone ever opened one - 825 files, 14.8 MB, 692 of them
 * carrying personal data, none of it ever expiring. That standing archive was the
 * reason finding A32 had anything to leak.
 */
function wcc_render_report(string $ticketId, array $t, array $actions = []): string {

    // Resolve asset_uuid for the equipment (prefer a value already joined on $t)
    $assetUuid = trim((string)($t['asset_uuid'] ?? ''));
    if ($assetUuid === '') {
        try {
            $pdo = get_wcc_db_connection();
            $stU = $pdo->prepare("SELECT asset_uuid FROM equipment WHERE equip_id = ?");
            $stU->execute([$t['equip_id'] ?? 0]);
            $assetUuid = $stU->fetchColumn() ?: '';
        } catch (Throwable $eIgn) {}
    }

    $closedByName = trim((string)($t['closed_by_name'] ?? $t['verifier_name'] ?? ''));
    if ($closedByName === '' && !empty($t['closed_by'])) {
        try {
            if (!isset($pdo)) {
                $pdo = get_wcc_db_connection();
            }
            $stN = $pdo->prepare("SELECT full_name FROM users WHERE badge_number = ? OR username = ? LIMIT 1");
            $stN->execute([(string)$t['closed_by'], (string)$t['closed_by']]);
            $closedByName = trim((string)($stN->fetchColumn() ?: ''));
        } catch (Throwable $eIgn) {}
    }
    if ($closedByName === '') {
        $closedByName = trim((string)($t['closed_by'] ?? ''));
    }
    
    // Priority Orb mapping
    $priority = strtolower($t['priority'] ?? 'normal');
    $orb = '🔵';
    $orbColor = '#60a5fa'; // Blue
    $glowColor = 'rgba(96, 165, 250, 0.5)';
    if ($priority === 'critical') { 
        $orb = '🔴'; 
        $orbColor = '#ef4444'; // Red
        $glowColor = 'rgba(239, 68, 68, 0.5)';
    }
    if ($priority === 'high') { 
        $orb = '🟠'; 
        $orbColor = '#f97316'; // Orange
        $glowColor = 'rgba(249, 115, 22, 0.5)';
    }
    if ($priority === 'low') { 
        $orb = '🟢'; 
        $orbColor = '#22c55e'; // Green
        $glowColor = 'rgba(34, 197, 94, 0.5)';
    }
    
    $status = strtoupper($t['status'] ?? 'OPEN');
    $statusColor = $status === 'CLOSED' ? '#22c55e' : '#f97316';
    $statusGlow = $status === 'CLOSED' ? 'rgba(34, 197, 94, 0.4)' : 'rgba(249, 115, 22, 0.4)';
    $statusText = $status === 'CLOSED' ? 'Archived / Closed' : 'Active / Pending';
    
    // Timeline calculations
    $createdTime = strtotime($t['created_at'] ?? 'now');
    $reportDt = trim(($t['report_date'] ?? '') . ' ' . ($t['report_time'] ?? ''));
    $reportedTime = $reportDt ? strtotime($reportDt) : $createdTime;
    $closedTime = !empty($t['closed_at']) ? strtotime((string)$t['closed_at']) : null;
    
    $firstActionStart = null;
    $lastActionEnd = null;
    $totalRepairMins = 0;
    
    if (!empty($actions)) {
        /* OP-64: the response is the first REAL action; a hold marker before any work is waiting */
        foreach ($actions as $act) { if (!wcc_kpi_is_hold_marker($act)) { $firstActionStart = strtotime((string)$act['action_start']); break; } }
        $lastEnd = $actions[count($actions)-1]['action_end'] ?? '';
        $lastActionEnd = !empty($lastEnd) && strncmp($lastEnd, '0000', 4) !== 0 ? strtotime($lastEnd) : null;
        foreach($actions as $act) {
            $st = !empty($act['action_start']) ? strtotime((string)$act['action_start']) : 0;
            $ed = !empty($act['action_end']) ? strtotime((string)$act['action_end']) : 0;
            if ($st && $ed && $ed > $st) {
                $totalRepairMins += round(($ed - $st) / 60);
            }
        }
    }
    
    $waitToOvertakeMins = ($firstActionStart) ? max(0, round(($firstActionStart - $reportedTime) / 60)) : 0;
    /* OP-71: work that started before the report has no response time; the clamp above would show 0 as the best */
    $isBackfill = !empty($t['backfill']) || ($firstActionStart && intdiv((int)$firstActionStart, 60) < intdiv((int)$reportedTime, 60));
    $confirmToCloseMins = ($closedTime && $lastActionEnd) ? max(0, round(($closedTime - $lastActionEnd) / 60)) : 0;
    $totalLifecycleMins = $closedTime ? max(0, round(($closedTime - $reportedTime) / 60)) : 0;
    
    // Repair effectiveness (ticket-level first, then last intervention)
    $repairEffectiveness = trim((string)($t['repair_effectiveness'] ?? ''));
    if ($repairEffectiveness === '' && !empty($actions)) {
        $lastAct = end($actions);
        $repairEffectiveness = trim((string)($lastAct['repair_effectiveness'] ?? ''));
    }
    if ($repairEffectiveness === '') {
        $repairEffectiveness = 'Not specified';
    }
    
    $isRetro = false;
    if (($createdTime - $reportedTime) > 600) { $isRetro = true; }
    if ($firstActionStart && $firstActionStart < ($createdTime - 600)) { $isRetro = true; }
    
    // Helper: color code minutes (green < 15, yellow < 45, orange < 90, red > 90)
    $colorForMins = function(int $m): string {
        if ($m <= 15) return '#22c55e';
        if ($m <= 45) return '#eab308';
        if ($m <= 90) return '#f97316';
        return '#ef4444';
    };
    $barWidthPct = function(int $m, int $max): int {
        if ($max <= 0) return 5;
        return max(5, min(100, (int)round(($m / $max) * 100)));
    };
    
    $event_key = $t['event_class'] ?? 'failure';
    $event_label = WCC_EVENT_CLASSES[$event_key] ?? strtoupper($event_key);
    
    $html = '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Maintenance Report: ' . htmlspecialchars($ticketId) . '</title>
    <link href="/fonts/inter/inter.css" rel="stylesheet">
    <style>
        :root {
            --bg-color: #0f172a;
            --text-color: #f8fafc;
            --text-muted: #cbd5e1;
            --card-bg: rgba(30, 41, 59, 0.7);
            --card-border: rgba(148, 163, 184, 0.15);
            --primary: #60a5fa;
            --primary-glow: rgba(96, 165, 250, 0.4);
        }
        body { 
            font-family: "Inter", sans-serif; 
            background: linear-gradient(135deg, #0f172a, #1e1b4b);
            background-attachment: fixed;
            color: var(--text-color); 
            margin: 0; 
            padding: 40px 20px; 
            line-height: 1.6; 
        }
        .container { 
            max-width: 1000px; 
            margin: 0 auto; 
            animation: fadeInDown 0.8s ease-out;
        }
        
        @keyframes fadeInDown {
            from { opacity: 0; transform: translateY(-20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .header { text-align: center; margin-bottom: 40px; }
        .header h1 { 
            font-size: 2.8rem; font-weight: 800; margin: 0 0 10px 0;
            background: linear-gradient(to right, #60a5fa, #a78bfa);
            -webkit-background-clip: text; -webkit-text-fill-color: transparent; 
        }
        .report-id { font-size: 1.2rem; color: var(--text-muted); margin-bottom: 20px; letter-spacing: 1px; }
        
        .status-badge { 
            display: inline-block; padding: 10px 24px; border-radius: 30px; 
            font-weight: 800; letter-spacing: 1.5px; font-size: 1rem;
            background: rgba(15, 23, 42, 0.6);
            border: 1px solid ' . $statusColor . ';
            color: ' . $statusColor . ';
            box-shadow: 0 0 15px ' . $statusGlow . ';
            text-transform: uppercase;
        }
        
        .glass-panel {
            background: var(--card-bg); backdrop-filter: blur(12px);
            border: 1px solid var(--card-border); border-radius: 20px;
            padding: 30px; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.4);
            margin-bottom: 30px; animation: fadeInUp 0.8s ease-out backwards;
            animation-delay: 0.1s;
        }
        
        .grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; }
        @media (max-width: 900px) { .grid-3 { grid-template-columns: 1fr; } }
        
        .info-box {
            background: rgba(15, 23, 42, 0.4);
            border: 1px solid var(--card-border);
            border-radius: 12px; padding: 20px;
            transition: transform 0.3s ease, border-color 0.3s ease;
        }
        .info-box:hover {
            transform: translateY(-5px);
            border-color: rgba(96, 165, 250, 0.4);
            box-shadow: 0 10px 30px rgba(0,0,0,0.3);
        }
        .info-box h3 { 
            margin-top: 0; color: #60a5fa; font-size: 1.15rem; font-weight: 600;
            border-bottom: 1px solid rgba(148, 163, 184, 0.2); 
            padding-bottom: 12px; margin-bottom: 15px; 
            display: flex; align-items: center; gap: 10px;
        }
        
        .data-row { display: flex; justify-content: space-between; margin-bottom: 10px; border-bottom: 1px dashed rgba(255,255,255,0.05); padding-bottom: 5px; }
        .data-row:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
        .data-label { color: var(--text-muted); font-size: 0.85rem; }
        .data-value { font-weight: 600; color: #f8fafc; text-align: right; font-size: 0.9rem; }
        
        .fault-desc {
            background: linear-gradient(135deg, rgba(249, 115, 22, 0.1), rgba(15, 23, 42, 0.4));
            border-left: 5px solid #f97316;
            box-shadow: 0 10px 30px rgba(249, 115, 22, 0.05);
        }
        .fault-desc h3 { color: #fdba74; border-bottom-color: rgba(249, 115, 22, 0.2); }
        .fault-desc p { font-size: 1.1rem; color: #f8fafc; margin: 0; }
        
        /* Timeline Styles */
        .timeline-section { animation: fadeInUp 0.8s ease-out backwards; animation-delay: 0.3s; }
        .timeline-section h2 { 
            color: #60a5fa; text-align: center; margin-bottom: 40px; 
            font-size: 1.8rem; font-weight: 800;
        }
        
        .timeline {
            position: relative; max-width: 800px; margin: 0 auto;
        }
        .timeline::after {
            content: ""; position: absolute; width: 4px;
            background: linear-gradient(to bottom, #3b82f6, #8b5cf6);
            top: 0; bottom: 0; left: 50%; margin-left: -2px;
            border-radius: 4px;
        }
        
        .timeline-item {
            padding: 10px 40px; position: relative; width: 50%; box-sizing: border-box;
            margin-bottom: 30px;
        }
        .timeline-item:nth-child(odd) { left: 0; }
        .timeline-item:nth-child(even) { left: 50%; }
        
        .timeline-dot {
            position: absolute; width: 20px; height: 20px;
            right: -10px; background-color: #0f172a;
            border: 4px solid #60a5fa; top: 15px; border-radius: 50%; z-index: 1;
            box-shadow: 0 0 10px #60a5fa, 0 0 20px #60a5fa;
            transition: all 0.3s ease;
        }
        .timeline-item:nth-child(even) .timeline-dot { left: -10px; }
        
        .timeline-item:hover .timeline-dot {
            background-color: #60a5fa;
            box-shadow: 0 0 15px #a78bfa, 0 0 30px #a78bfa;
            transform: scale(1.2);
        }
        
        .timeline-content {
            padding: 20px 30px; background: rgba(30, 41, 59, 0.8);
            border: 1px solid rgba(148, 163, 184, 0.2);
            position: relative; border-radius: 12px;
            backdrop-filter: blur(10px);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .timeline-content:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px var(--primary-glow);
            border-color: rgba(96, 165, 250, 0.5);
        }
        
        .timeline-content h3 { margin: 0 0 10px 0; color: #60a5fa; font-size: 1.2rem; }
        .timeline-time { display: inline-block; background: rgba(15, 23, 42, 0.6); padding: 5px 12px; border-radius: 15px; font-size: 0.85rem; color: #94a3b8; margin-bottom: 15px; border: 1px solid rgba(148, 163, 184, 0.2); }
        .timeline-content p { margin: 0 0 10px 0; color: var(--text-muted); font-size: 0.95rem; }
        
        .parts-badge { 
            display: inline-block; background: rgba(34, 197, 94, 0.1); color: #4ade80; 
            padding: 6px 12px; border-radius: 6px; border: 1px solid rgba(34, 197, 94, 0.3); 
            font-size: 0.85rem; margin-top: 10px; font-weight: 500;
        }
        
        .intervention-box {
            background: rgba(0,0,0,0.2); border-left: 3px solid #8b5cf6;
            padding: 12px; margin-top: 15px; border-radius: 6px;
        }
        
        .duration-bar {
            height: 8px; border-radius: 4px; margin-top: 6px; margin-bottom: 2px;
            background: rgba(255,255,255,0.05); overflow: hidden;
        }
        .duration-bar-fill {
            height: 100%; border-radius: 4px; transition: width 1s ease-out;
        }
        .stage-elapsed {
            display: inline-block; padding: 4px 10px; border-radius: 12px;
            font-size: 0.8rem; font-weight: 700; margin-top: 8px;
        }
        .detail-badge {
            display: inline-block; padding: 4px 10px; border-radius: 6px;
            font-size: 0.8rem; font-weight: 600; margin: 3px 3px 0 0;
            background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1);
        }
        
        @media screen and (max-width: 600px) {
            .timeline::after { left: 31px; }
            .timeline-item { width: 100%; padding-left: 70px; padding-right: 25px; }
            .timeline-item:nth-child(even) { left: 0; }
            .timeline-dot { left: 21px !important; }
        }
        
        /* Big Buttons */
        .btn-container { text-align: center; margin-top: 60px; animation: fadeInUp 0.8s ease-out backwards; animation-delay: 0.5s; }
        .big-btn { 
            display: inline-block; padding: 20px 50px; 
            background: linear-gradient(135deg, #3b82f6, #6366f1);
            color: white; text-decoration: none; font-size: 1.3rem; font-weight: 800; 
            border-radius: 50px; text-transform: uppercase; letter-spacing: 2px;
            box-shadow: 0 10px 30px rgba(59, 130, 246, 0.4);
            transition: all 0.3s ease; border: 2px solid transparent; cursor: pointer; font-family: inherit;
        }
        .big-btn:hover { 
            transform: translateY(-5px) scale(1.02); 
            box-shadow: 0 15px 40px rgba(99, 102, 241, 0.6); 
            background: linear-gradient(135deg, #2563eb, #4f46e5);
            border-color: rgba(255,255,255,0.2);
        }
        
        .footer { text-align: center; padding: 40px 20px 20px; color: #64748b; font-size: 0.85rem; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>Maintenance Report</h1>
            <div class="report-id">TK-ID: ' . htmlspecialchars($ticketId) . '</div>
            <div class="status-badge">' . $statusText . '</div>
        </div>
        
        <div class="glass-panel">
            <div class="grid-3">
                <div class="info-box">
                    <h3>📡 Event Info</h3>
                    <div class="data-row"><span class="data-label">Date & Time</span> <span class="data-value">' . htmlspecialchars(date('M d, H:i', $reportedTime)) . '</span></div>
                    <div class="data-row"><span class="data-label">Priority</span> <span class="data-value" style="color: ' . $orbColor . '; text-shadow: 0 0 10px ' . $glowColor . ';">' . $orb . ' ' . strtoupper($priority) . '</span></div>
                    <div class="data-row"><span class="data-label">Event Type</span> <span class="data-value">' . htmlspecialchars($event_label) . '</span></div>
                    <div class="data-row"><span class="data-label">Announced By</span> <span class="data-value">' . htmlspecialchars(wcc_resolve_badge_to_name((string)($t['announced_by'] ?? 'Unknown'))) . '</span></div>
                    <div class="data-row"><span class="data-label">Initial PIC</span> <span class="data-value">' . htmlspecialchars($t['pic'] ?? 'Unknown') . (!empty($t['pic_unlisted']) ? ' (' . htmlspecialchars(__('ticket.pic_unlisted')) . ')' : '') . '</span></div>
                </div>
                
                <div class="info-box">
                    <h3>⚙️ Equipment</h3>
                    <div class="data-row"><span class="data-label">UUID</span> <span class="data-value">' . htmlspecialchars($assetUuid ?: 'N/A') . '</span></div>
                    <div class="data-row"><span class="data-label">Equipment Name</span> <span class="data-value">' . htmlspecialchars($t['equip_name'] ?? 'N/A') . '</span></div>
                    <div class="data-row"><span class="data-label">Workshop</span> <span class="data-value">' . htmlspecialchars($t['workshop_name'] ?? 'N/A') . '</span></div>
                    <div class="data-row"><span class="data-label">Production Line</span> <span class="data-value">' . htmlspecialchars($t['line_name'] ?? 'N/A') . '</span></div>
                </div>
                
                <div class="info-box" style="background: linear-gradient(135deg, rgba(16, 185, 129, 0.05), rgba(59, 130, 246, 0.05)); border-color: rgba(59, 130, 246, 0.2);">
                    <h3>⏱️ Performance Metrics</h3>
                    <div class="data-row"><span class="data-label">Response Time (Overtake)</span> <span class="data-value" style="color: ' . ($isBackfill ? '#93c5fd' : $colorForMins($waitToOvertakeMins)) . ';">' . ($isBackfill ? 'Backfill (work started before the report)' : $waitToOvertakeMins . ' mins') . '</span></div>
                    <div class="data-row"><span class="data-label">Total Repair Wrench Time</span> <span class="data-value" style="color: ' . $colorForMins($totalRepairMins) . ';">' . $totalRepairMins . ' mins</span></div>
                    <div class="data-row"><span class="data-label">Confirmation Time</span> <span class="data-value" style="color: ' . $colorForMins($confirmToCloseMins) . ';">' . $confirmToCloseMins . ' mins</span></div>
                    <div class="data-row"><span class="data-label">Total Lifecycle</span> <span class="data-value" style="color: ' . $colorForMins($totalLifecycleMins) . ';">' . $totalLifecycleMins . ' mins</span></div>
                    <div class="data-row"><span class="data-label">Repair Effectiveness</span> <span class="data-value" style="color: ' . ($repairEffectiveness !== 'Not specified' ? '#4ade80' : '#94a3b8') . ';">' . htmlspecialchars($repairEffectiveness) . '</span></div>
                    <div class="data-row"><span class="data-label">Retroactive Entry</span> <span class="data-value" style="color: ' . ($isRetro ? '#ef4444' : '#94a3b8') . ';">' . ($isRetro ? 'Yes ⚠️' : 'No') . '</span></div>
                    <div class="data-row" data-backfill="ticket"><span class="data-label">Backfill</span> <span class="data-value" style="color: ' . ($isBackfill ? '#93c5fd' : '#94a3b8') . ';">' . ($isBackfill ? 'Yes' : 'No') . '</span></div>
                </div>
            </div>
        </div>
        
        <div class="glass-panel fault-desc">
            <h3>⚠️ Fault Description</h3>
            <p>' . nl2br(htmlspecialchars($t['fault_desc'] ?? 'No description provided.')) . '</p>
        </div>
        
        <div class="timeline-section">
            <h2>🕒 Interrogation Lifecycle Timeline</h2>
            <div class="timeline">
            
                <!-- STAGE 1: CREATION -->
                <div class="timeline-item">
                    <div class="timeline-dot"></div>
                    <div class="timeline-content">
                        <h3>1. TICKET CREATED</h3>
                        <div class="timeline-time">⏱️ Reported: ' . htmlspecialchars(date('M d, Y H:i', $reportedTime)) . '</div>
                        <p><strong style="color: #f8fafc;">Created In System:</strong> ' . htmlspecialchars(date('M d, Y H:i', $createdTime)) . '</p>
                        <div style="margin: 6px 0;">
                            <span class="detail-badge" style="color: #fdba74;">👤 ' . htmlspecialchars(wcc_resolve_badge_to_name((string)($t['announced_by'] ?? 'Unknown'))) . '</span>
                            <span class="detail-badge" style="color: ' . $orbColor . ';">' . $orb . ' ' . strtoupper($priority) . '</span>
                            <span class="detail-badge" style="color: #93c5fd;">📋 ' . htmlspecialchars($event_label) . '</span>
                            <span class="detail-badge" style="color: #c4b5fd;">🎯 PIC: ' . htmlspecialchars($t['pic'] ?? 'N/A') . '</span>
                            ' . ($assetUuid ? '<span class="detail-badge" style="color: #67e8f9;">🏷️ ' . htmlspecialchars($assetUuid) . '</span>' : '') . '
                        </div>
                        <div style="margin-top: 10px; padding: 10px 12px; background: rgba(249, 115, 22, 0.08); border-left: 3px solid #f97316; border-radius: 4px; font-size: 0.9rem; color: #fdba74;">
                            <strong>Initial Problem:</strong><br>' . nl2br(htmlspecialchars($t['fault_desc'] ?? 'No description')) . '
                        </div>
                        ' . ($isRetro ? '<div style="color: #ef4444; font-weight: bold; margin-top: 10px; font-size: 0.85rem;">⚠️ Retroactive Entry Detected</div>' : '') . '
                        ' . ($waitToOvertakeMins > 0 ? '<div class="stage-elapsed" style="background: rgba(0,0,0,0.3); color: ' . $colorForMins($waitToOvertakeMins) . '; border: 1px solid ' . $colorForMins($waitToOvertakeMins) . ';">⏳ ' . $waitToOvertakeMins . ' min wait until overtake</div><div class="duration-bar"><div class="duration-bar-fill" style="width: ' . $barWidthPct($waitToOvertakeMins, max($totalLifecycleMins, 1)) . '%; background: ' . $colorForMins($waitToOvertakeMins) . ';"></div></div>' : '') . '
                    </div>
                </div>
                
                <!-- STAGE 2: OVERTAKE & INTERVENTIONS -->
                <div class="timeline-item">
                    <div class="timeline-dot"></div>
                    <div class="timeline-content">
                        <h3>2. DIAGNOSTICS & REPAIR</h3>
                        <div class="timeline-time">⏱️ Overtaken: ' . ($firstActionStart ? htmlspecialchars(date('M d, Y H:i', $firstActionStart)) : 'Pending') . '</div>
                        <div style="margin: 6px 0;">
                            <span class="detail-badge" style="color: ' . ($isBackfill ? '#93c5fd' : $colorForMins($waitToOvertakeMins)) . ';">⏱ Response: ' . ($isBackfill ? 'backfill' : $waitToOvertakeMins . 'm') . '</span>
                            <span class="detail-badge" style="color: ' . $colorForMins($totalRepairMins) . ';">🔧 Wrench: ' . $totalRepairMins . 'm</span>
                            <span class="detail-badge" style="color: #c4b5fd;">' . count($actions) . ' intervention(s)</span>
                        </div>
                        <div class="duration-bar"><div class="duration-bar-fill" style="width: ' . $barWidthPct($totalRepairMins, max($totalLifecycleMins, 1)) . '%; background: ' . $colorForMins($totalRepairMins) . ';"></div></div>
                        ';
                        
    if (!empty($actions)) {
        foreach ($actions as $idx => $act) {
            $actStart = !empty($act['action_start']) ? strtotime((string)$act['action_start']) : 0;
            $actEnd = !empty($act['action_end']) ? strtotime((string)$act['action_end']) : 0;
            $actMins = ($actStart && $actEnd && $actEnd > $actStart) ? round(($actEnd - $actStart) / 60) : 0;
            $actEsc = (!empty($act['escalated_to']) && $act['escalated_to'] !== 'None');
            $boxBorderColor = $actEsc ? '#f59e0b' : '#8b5cf6';
            
            $html .= '<div class="intervention-box" style="border-left-color: ' . $boxBorderColor . ';">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                            <span style="color: #a78bfa; font-weight: bold; font-size: 0.9rem;">👨‍🔧 ' . htmlspecialchars(wcc_resolve_badge_to_name((string)$act['tech_name'])) . '</span>
                            <span class="stage-elapsed" style="background: rgba(0,0,0,0.3); color: ' . $colorForMins($actMins) . '; border: 1px solid ' . $colorForMins($actMins) . '; font-size: 0.75rem; padding: 2px 8px;">' . $actMins . 'm</span>
                        </div>
                        <div style="font-size: 0.8rem; color: #94a3b8; margin-bottom: 8px;">' . ($actStart ? htmlspecialchars(date('H:i', $actStart)) : '?') . ' → ' . ($actEnd ? htmlspecialchars(date('H:i', $actEnd)) : '…') . '</div>
                        <div class="duration-bar" style="margin-bottom: 8px;"><div class="duration-bar-fill" style="width: ' . $barWidthPct($actMins, max($totalRepairMins, 1)) . '%; background: ' . $colorForMins($actMins) . ';"></div></div>
                        <div style="font-size: 0.9rem; color: #e2e8f0; margin-bottom: 5px;">' . nl2br(htmlspecialchars((string)$act['action_taken'])) . '</div>';
            
            // Detail badges for this intervention
            $html .= '<div style="margin-top: 6px;">';
            if (!empty($act['fault_type'])) {
                $html .= '<span class="detail-badge" style="color: #93c5fd;">🔍 ' . htmlspecialchars((string)$act['fault_type']) . '</span>';
            }
            if (!empty($act['root_cause'])) {
                $html .= '<span class="detail-badge" style="color: #fbbf24;">💡 ' . htmlspecialchars((string)$act['root_cause']) . '</span>';
            }
            if (!empty($act['parts_used']) && $act['parts_used'] !== 'None') {
                $html .= '<span class="detail-badge" style="color: #4ade80;">📦 ' . htmlspecialchars((string)$act['parts_used']) . '</span>';
            }
            if (!empty($act['backfill'])) {
                $html .= '<span class="detail-badge" data-backfill="action" style="color: #93c5fd; border-color: rgba(59,130,246,0.35);">Backfill: ' . htmlspecialchars((string)($act['backfill_reason'] ?? '')) . '</span>';
            }
            if ($actEsc) {
                $html .= '<span class="detail-badge" style="color: #f59e0b; border-color: rgba(245,158,11,0.3);">⚠️ Escalated → ' . htmlspecialchars(wcc_resolve_badge_to_name((string)$act['escalated_to'])) . '</span>';
            }
            $html .= '</div>';
            
            $html .= '</div>';
        }
    } else {
        $html .= '<p style="color: #f59e0b; font-style: italic; margin-top: 15px;">No technician interventions logged yet.</p>';
    }

    $html .= '      </div>
                </div>
                
                <!-- STAGE 3: CLOSEOUT -->
                <div class="timeline-item">
                    <div class="timeline-dot"></div>
                    <div class="timeline-content">
                        <h3>3. TICKET CLOSED</h3>
                        <div class="timeline-time">⏱️ Closed: ' . ($closedTime ? htmlspecialchars(date('M d, Y H:i', $closedTime)) : 'Pending') . '</div>
                        <div style="margin: 6px 0;">
                            <span class="detail-badge" style="color: ' . $colorForMins($totalLifecycleMins) . ';">🕐 Lifecycle: ' . $totalLifecycleMins . 'm</span>
                            <span class="detail-badge" style="color: ' . $colorForMins($confirmToCloseMins) . ';">✅ Confirm: ' . $confirmToCloseMins . 'm</span>
                            ' . ($closedByName !== '' ? '<span class="detail-badge" style="color: #67e8f9;">👤 ' . htmlspecialchars($closedByName) . '</span>' : '') . '
                            <span class="detail-badge" style="color: ' . ($repairEffectiveness !== 'Not specified' ? '#4ade80' : '#94a3b8') . ';">' . ($repairEffectiveness !== 'Not specified' ? '✓ ' : '') . htmlspecialchars($repairEffectiveness) . '</span>
                        </div>
                        ' . ($confirmToCloseMins > 0 ? '<div class="duration-bar"><div class="duration-bar-fill" style="width: ' . $barWidthPct($confirmToCloseMins, max($totalLifecycleMins, 1)) . '%; background: ' . $colorForMins($confirmToCloseMins) . ';"></div></div>' : '') . '
                    </div>
                </div>
                
            </div>
        </div>

        <div class="btn-container">
            <button type="button" id="wccCloseReport" class="big-btn">CLOSE REPORT</button>
            <script nonce="' . WCC_CN . '">document.getElementById(\'wccCloseReport\').addEventListener(\'click\', function () { window.close(); });</script>
        </div>
        
        <div class="footer">
            Generated by DTMS Automated Reporting System &copy; ' . date('Y') . '
        </div>
    </div>
</body>
</html>';

    return $html;
}

/**
 * Back-compat wrapper: render, then write to reports/Tickets/<id>.html.
 *
 * Nothing in the application calls this any more - delivery goes through
 * api/report.php, which renders on demand. Kept so an external script or a future
 * export job can still materialise a file deliberately, and so this change is
 * reversible without restoring code.
 */
function wcc_build_dtms_report(string $ticketId, array $t, array $actions = []) {
    $reportDir = __DIR__ . '/../reports/Tickets/';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    $reportPath = $reportDir . $ticketId . '.html';
    file_put_contents($reportPath, wcc_render_report($ticketId, $t, $actions));
    return $reportPath;
}
