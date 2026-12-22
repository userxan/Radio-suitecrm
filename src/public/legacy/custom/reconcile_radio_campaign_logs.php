<?php

declare(strict_types=1);

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'custom/include/RadioCRM/RadioScheduleService.php';
require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
require_once 'custom/include/RadioCRM/RadioUiIcons.php';

use RadioCRM\RadioScheduleService;
use RadioCRM\RadioStationConfigService;
use RadioCRM\RadioUiIcons;

global $db, $current_user;

if (empty($current_user) || empty($current_user->id)) {
    header('Location: index.php?module=Users&action=Login');
    exit;
}

$recordId = trim((string) ($_REQUEST['record'] ?? ''));
$isMakeGood = !empty($_REQUEST['makegood']);

if ($isMakeGood && $recordId !== '') {
    $mgResult = RadioScheduleService::rescheduleMakeGoodSpots($recordId, $db);
    if ((isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_REQUEST['format'] ?? '') === 'json')) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($mgResult);
        return;
    }
    $msg = urlencode((string) ($mgResult['message'] ?? 'Make-good rescheduling completed.'));
    header("Location: index.php?module=RT_RadioCampaigns&action=DetailView&record={$recordId}&recon_msg={$msg}");
    exit;
}

$reconDir = '/srv/myriad_reconciliation';
if (!is_dir($reconDir)) {
    @mkdir($reconDir, 02775, true);
}

$files = glob($reconDir . '/*.{log,asplayed,txt}', GLOB_BRACE) ?: [];
$results = [];

// If files exist in /srv/myriad_reconciliation, ingest them
foreach ($files as $f) {
    $res = RadioScheduleService::reconcileMyriadLogFile($f, $db);
    $results[] = [
        'file' => basename($f),
        'result' => $res,
    ];
}

// If record ID was provided and no files existed in reconciliation folder,
// reconcile from existing myriad_exports daily logs if available
if (empty($results) && $recordId !== '') {
    $cIdEsc = $db->quote($recordId);
    $cRes = $db->query("SELECT id, name, myriad_cart_number, start_date, end_date FROM rt_radiocampaigns WHERE id = '{$cIdEsc}'", false);
    $cRow = $cRes ? $db->fetchByAssoc($cRes) : null;
    if ($cRow && !empty($cRow['myriad_cart_number'])) {
        $cart = $cRow['myriad_cart_number'];
        $dailyFiles = glob('/srv/myriad_exports/myriad_daily_logs/*.log') ?: [];
        foreach ($dailyFiles as $df) {
            $content = file_get_contents($df);
            if ($content !== false && strpos($content, "|{$cart}|") !== false) {
                $res = RadioScheduleService::reconcileMyriadLogFile($df, $db);
                $results[] = [
                    'file' => basename($df),
                    'result' => $res,
                ];
            }
        }
    }
}

// If JSON requested via AJAX
if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => true,
        'results' => $results,
    ]);
    return;
}

// HTML redirect back to campaign record when scoped to one campaign
if ($recordId !== '') {
    $msg = urlencode('Reconciliation completed. Processed ' . count($results) . ' log file(s).');
    header("Location: index.php?module=RT_RadioCampaigns&action=DetailView&record={$recordId}&recon_msg={$msg}");
    exit;
}

$stConfig = RadioStationConfigService::getSettings($db);
$stationName = htmlspecialchars((string) ($stConfig['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$palette = method_exists(RadioStationConfigService::class, 'getThemePalette')
    ? RadioStationConfigService::getThemePalette($db)
    : ['primary' => '#5E2B83', 'primary_dark' => '#3b1854', 'accent' => '#1B8FA3'];
$primary = htmlspecialchars((string) $palette['primary'], ENT_QUOTES);
$primaryDark = htmlspecialchars((string) $palette['primary_dark'], ENT_QUOTES);

$totalPlays = 0;
$totalMatched = 0;
foreach ($results as $entry) {
    $r = is_array($entry['result'] ?? null) ? $entry['result'] : [];
    $totalPlays += (int) ($r['plays_ingested'] ?? ($r['matched_plays'] ?? 0));
    $totalMatched += (int) ($r['campaigns_updated'] ?? 0);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $stationName ?> — Playout Log Reconciliation</title>
<style>
body { margin: 0; padding: 32px 16px; background: #f4f6f8; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1e293b; }
.card { max-width: 780px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; overflow: hidden; box-shadow: 0 8px 24px rgba(15,23,42,0.06); }
.hdr { background: linear-gradient(135deg, <?= $primary ?> 0%, <?= $primaryDark ?> 100%); color: #fff; padding: 20px 26px; }
.hdr h2 { margin: 0; font-size: 20px; }
.hdr p { margin: 4px 0 0 0; font-size: 13px; opacity: 0.9; }
.body { padding: 24px 26px; }
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 20px; }
.kpi { background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid <?= $primary ?>; border-radius: 6px; padding: 12px 14px; }
.kpi .lbl { font-size: 11px; text-transform: uppercase; font-weight: 700; color: #64748b; }
.kpi .val { font-size: 22px; font-weight: 800; color: #0f172a; margin-top: 2px; }
table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 20px; }
th { text-align: left; background: #f1f5f9; padding: 9px 10px; border-bottom: 2px solid #cbd5e1; color: #334155; }
td { padding: 9px 10px; border-bottom: 1px solid #e2e8f0; }
.empty { background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 18px; color: #475569; font-size: 13.5px; margin-bottom: 20px; }
.actions { display: flex; flex-wrap: wrap; gap: 10px; }
.btn { display: inline-block; padding: 9px 16px; border-radius: 6px; font-weight: 600; font-size: 13px; text-decoration: none; }
.btn-primary { background: <?= $primary ?>; color: #fff; }
.btn-sec { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }
.table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
@media (max-width: 600px) {
    body { padding: 12px 8px; }
    .hdr, .body { padding: 16px; }
    .hdr h2 { font-size: 17.5px; }
    .kpis { grid-template-columns: 1fr; }
    .actions { flex-direction: column; }
    .btn { width: 100%; text-align: center; box-sizing: border-box; padding: 11px 16px; }
}
</style>
</head>
<body>
<div class="card">
    <div class="hdr">
        <h2><?= RadioUiIcons::svg('clipboard', 19) ?> <?= $stationName ?> — Playout Log Reconciliation</h2>
        <p>Ingested as-run playout logs from <code>/srv/myriad_reconciliation</code></p>
    </div>
    <div class="body">
        <div class="kpis">
            <div class="kpi"><div class="lbl">Log Files Processed</div><div class="val"><?= count($results) ?></div></div>
            <div class="kpi"><div class="lbl">Plays Recorded</div><div class="val"><?= $totalPlays ?></div></div>
            <div class="kpi"><div class="lbl">Campaigns Updated</div><div class="val"><?= $totalMatched ?></div></div>
        </div>
        <?php if (empty($results)): ?>
            <div class="empty">
                No pending playout log files (<code>.log</code>, <code>.asplayed</code>, <code>.txt</code>) were found in <code>/srv/myriad_reconciliation</code>. Drop Myriad as-run export files there or reconcile directly from a specific Radio Campaign record.
            </div>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead>
                    <tr>
                        <th>Log File</th>
                        <th>Status</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($results as $entry): ?>
                        <?php
                            $r = is_array($entry['result'] ?? null) ? $entry['result'] : [];
                            $ok = !empty($r['success']);
                            $summary = (string) ($r['message'] ?? ('Plays: ' . (int) ($r['plays_ingested'] ?? 0) . ', Campaigns updated: ' . (int) ($r['campaigns_updated'] ?? 0)));
                        ?>
                        <tr>
                            <td><code><?= htmlspecialchars((string) $entry['file'], ENT_QUOTES) ?></code></td>
                            <td style="font-weight:700; color:<?= $ok ? '#166534' : '#991b1b' ?>;"><?= $ok ? (RadioUiIcons::svg('check', 13) . ' Processed') : (RadioUiIcons::svg('alert', 13) . ' Warning') ?></td>
                            <td><?= htmlspecialchars($summary, ENT_QUOTES) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <div class="actions">
            <a class="btn btn-primary" href="index.php?module=RT_RadioCampaigns&action=index">← Back to Radio Campaigns</a>
            <a class="btn btn-sec" href="index.php?entryPoint=radio_station_dashboard"><?= RadioUiIcons::svg('chart', 14) ?> Open Executive Dashboard</a>
        </div>
    </div>
</div>
</body>
</html>
