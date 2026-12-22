<?php

declare(strict_types=1);

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
require_once 'custom/include/RadioCRM/RadioUiIcons.php';
require_once 'custom/include/RadioCRM/RadioScheduleService.php';

use RadioCRM\RadioStationConfigService;
use RadioCRM\RadioUiIcons;
use RadioCRM\RadioScheduleService;

global $current_user, $db;

if (empty($current_user) || empty($current_user->id)) {
    header('Location: index.php?module=Users&action=Login');
    exit;
}

$embedModule = trim((string) ($_REQUEST['module'] ?? ''));
$embedAction = trim((string) ($_REQUEST['action'] ?? ''));
$isEmbedded = in_array($embedModule, ['Administration', 'RT_RadioCampaigns'], true);
$isAdmin = !empty($current_user->is_admin);
$year = isset($_REQUEST['year']) ? max(2020, min(2099, (int) $_REQUEST['year'])) : (int) date('Y');
$month = isset($_REQUEST['month']) ? max(1, min(12, (int) $_REQUEST['month'])) : (int) date('n');
$scope = (($_REQUEST['scope'] ?? 'month') === 'all') ? 'all' : 'month';
$subAction = trim((string) ($_REQUEST['subaction'] ?? ''));

$metrics = RadioScheduleService::getStationDashboardMetrics($year, $month, $db, $scope);
$icasa = $metrics['icasa'] ?? [];

if ($subAction === 'export_icasa_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header(sprintf('Content-Disposition: attachment; filename="ICASA_Compliance_%04d_%02d.csv"', $year, $month));
    echo (string) ($icasa['csv'] ?? '');
    exit;
}

$palette = RadioStationConfigService::getThemePalette($db);
$primary = htmlspecialchars($palette['primary'], ENT_QUOTES);
$primaryDark = htmlspecialchars($palette['primary_dark'], ENT_QUOTES);
$primarySoft = htmlspecialchars($palette['primary_soft'], ENT_QUOTES);
$accent = htmlspecialchars($palette['accent'], ENT_QUOTES);

$prod = $metrics['pipeline_counts'] ?? [];
$revBySlot = $metrics['revenue_by_slot'] ?? [];
$expiring = $metrics['expiring_campaigns'] ?? [];
$curr = htmlspecialchars((string) ($metrics['currency_symbol'] ?? 'R'), ENT_QUOTES);
$stationName = htmlspecialchars((string) ($metrics['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$totalRev = (float) ($metrics['total_booked_revenue'] ?? 0.0);
$totalSpots = (int) ($metrics['total_booked_spots'] ?? 0);
$pendingApproval = (int) ($metrics['pending_approval_count'] ?? 0);
$isCompliant = !empty($icasa['is_icasa_compliant']);
$periodLabel = sprintf('%04d-%02d', $year, $month);
$revPeriodLabel = ($scope === 'all') ? 'All Time' : date('F Y', mktime(0, 0, 0, $month, 1, $year));

$baseActionUrl = $isEmbedded
    ? 'index.php?module=' . rawurlencode($embedModule) . '&action=' . rawurlencode($embedAction !== '' ? $embedAction : 'radio_station_dashboard')
    : 'index.php?entryPoint=radio_station_dashboard';

$maxSlotRev = 1.0;
foreach ($revBySlot as $sr) {
    $rVal = (float) ($sr['booked_revenue'] ?? 0.0);
    if ($rVal > $maxSlotRev) {
        $maxSlotRev = $rVal;
    }
}
?>
<?php if (!$isEmbedded): ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $stationName ?> — Executive Revenue &amp; ICASA Dashboard</title>
</head>
<body style="margin:0; padding:18px; background:#f4f6f8; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
<?php endif; ?>

<div class="radio-dash-root" style="--radio-primary: <?= $primary ?>; --radio-primary-dark: <?= $primaryDark ?>; --radio-primary-soft: <?= $primarySoft ?>; --radio-accent: <?= $accent ?>; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif; color:#1e293b;">
    <style>
    .radio-dash-root * { box-sizing: border-box; }
    .radio-dash-banner {
        background: linear-gradient(135deg, var(--radio-primary) 0%, var(--radio-primary-dark) 100%);
        color: #fff;
        padding: 22px 26px;
        border-radius: 10px 10px 0 0;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }
    .radio-dash-banner h1 { margin: 0; font-size: 21px; color: #fff; }
    .radio-dash-banner p { margin: 4px 0 0 0; font-size: 13px; color: rgba(255,255,255,0.88); }
    .radio-dash-btn {
        background: rgba(255,255,255,0.16);
        color: #fff;
        padding: 8px 13px;
        border-radius: 6px;
        text-decoration: none;
        font-weight: 600;
        font-size: 12.5px;
        border: 1px solid rgba(255,255,255,0.32);
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .radio-dash-btn:hover { background: rgba(255,255,255,0.28); color: #fff; }
    .radio-dash-body {
        background: #fff;
        border: 1px solid #cbd5e1;
        border-top: none;
        border-radius: 0 0 10px 10px;
        padding: 20px 24px 26px;
    }
    .filter-bar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 12px 16px;
        margin-bottom: 20px;
    }
    .scope-pills { display: inline-flex; border: 1px solid #cbd5e1; border-radius: 6px; overflow: hidden; }
    .scope-pill { padding: 6px 14px; font-size: 12.5px; font-weight: 700; text-decoration: none; color: #475569; background: #fff; }
    .scope-pill.active { background: var(--radio-primary); color: #fff; }
    .kpi-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 22px;
    }
    .kpi-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-left: 4px solid var(--radio-primary);
        border-radius: 8px;
        padding: 14px 16px;
    }
    .kpi-card .lbl { font-size: 11px; text-transform: uppercase; font-weight: 700; color: #64748b; letter-spacing: 0.3px; }
    .kpi-card .val { font-size: 22px; font-weight: 800; color: #1e293b; margin-top: 4px; }
    .kpi-card .sub { font-size: 12px; color: #475569; margin-top: 3px; }
    .dash-grid-2 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        gap: 20px;
    }
    .dash-panel {
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 18px 20px;
        background: #fff;
        overflow-x: auto;
    }
    .dash-panel h3 {
        margin: 0 0 12px 0;
        font-size: 15.5px;
        color: var(--radio-primary);
        border-bottom: 1px solid #f1f5f9;
        padding-bottom: 8px;
    }
    .dash-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .dash-table th { background: #f1f5f9; text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; color: #475569; }
    .dash-table td { padding: 8px 10px; border-bottom: 1px solid #f1f5f9; }
    .stage-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
        padding: 10px 14px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        text-decoration: none;
        color: #334155;
        transition: border-color 0.12s ease;
    }
    .stage-card:hover { border-color: var(--radio-primary); background: var(--radio-primary-soft); }
    .dash-actions-group { display: flex; gap: 8px; flex-wrap: wrap; }
    .pipeline-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 20px; }
    .dash-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    @media (max-width: 768px) {
        .radio-dash-banner { padding: 16px; border-radius: 8px 8px 0 0; }
        .radio-dash-banner h1 { font-size: 17.5px; line-height: 1.3; }
        .dash-actions-group { width: 100%; display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; }
        .radio-dash-btn { justify-content: center; text-align: center; padding: 9px 10px; font-size: 12px; }
        .radio-dash-body { padding: 14px 12px 18px; }
        .filter-bar { padding: 12px; flex-direction: column; align-items: stretch; gap: 10px; }
        .filter-bar form { width: 100%; display: grid !important; grid-template-columns: 1fr 1fr; gap: 8px !important; }
        .filter-bar form label { grid-column: 1 / -1; }
        .filter-bar form button { grid-column: 1 / -1; min-height: 40px; }
        .scope-pills { width: 100%; display: grid; grid-template-columns: 1fr 1fr; }
        .scope-pill { text-align: center; padding: 8px 10px; }
        .kpi-grid { grid-template-columns: repeat(2, 1fr); gap: 10px; }
        .kpi-card { padding: 12px; }
        .kpi-card .val { font-size: 18px; }
        .dash-grid-2 { grid-template-columns: 1fr; gap: 14px; }
        .dash-panel { padding: 14px 12px; }
        .dash-table { min-width: 440px; }
    }
    @media (max-width: 440px) {
        .kpi-grid { grid-template-columns: 1fr; }
        .pipeline-grid { grid-template-columns: 1fr; }
        .dash-actions-group { grid-template-columns: 1fr; }
    }
    </style>

    <div class="radio-dash-banner">
        <div>
            <h1><?= RadioUiIcons::svg('chart', 20) ?> <?= $stationName ?> — Executive Revenue, Renewal &amp; ICASA Dashboard</h1>
            <p>Show revenue attribution, expiring campaign renewals, studio production pipeline, and ICASA regulatory compliance.</p>
        </div>
        <div class="dash-actions-group">
            <a href="index.php?module=AOS_Quotes&action=EditView" class="radio-dash-btn"><?= RadioUiIcons::svg('plus', 14) ?> New Quote</a>
            <a href="index.php?module=RT_RadioCampaigns&action=index" class="radio-dash-btn"><?= RadioUiIcons::svg('radio', 14) ?> Campaigns</a>
            <a href="index.php?entryPoint=generate_presenter_liveread_sheet&date=<?= urlencode(date('Y-m-d')) ?>" target="_blank" class="radio-dash-btn"><?= RadioUiIcons::svg('mic', 14) ?> Live-Read Sheet</a>
            <a href="<?= $baseActionUrl ?>&subaction=export_icasa_csv&year=<?= $year ?>&month=<?= $month ?>&scope=<?= $scope ?>" class="radio-dash-btn"><?= RadioUiIcons::svg('download', 14) ?> Export ICASA CSV (<?= htmlspecialchars($periodLabel, ENT_QUOTES) ?>)</a>
            <?php if ($isAdmin): ?>
            <a href="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_wizard' : 'index.php?entryPoint=radio_station_wizard' ?>" class="radio-dash-btn"><?= RadioUiIcons::svg('settings', 14) ?> Station Setup</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="radio-dash-body">
        <!-- Period & Scope Filter Bar -->
        <div class="filter-bar">
            <form method="GET" action="index.php" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin:0;">
                <?php if ($isEmbedded): ?>
                    <input type="hidden" name="module" value="<?= htmlspecialchars($embedModule, ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="<?= htmlspecialchars($embedAction !== '' ? $embedAction : 'radio_station_dashboard', ENT_QUOTES) ?>">
                <?php else: ?>
                    <input type="hidden" name="entryPoint" value="radio_station_dashboard">
                <?php endif; ?>
                <input type="hidden" name="scope" value="<?= htmlspecialchars($scope, ENT_QUOTES) ?>">
                <label style="font-size:12.5px; font-weight:700; color:#475569;">Period:</label>
                <select name="month" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:13px; background:#fff;">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option>
                    <?php endfor; ?>
                </select>
                <select name="year" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:13px; background:#fff;">
                    <?php $curY = (int) date('Y'); for ($y = $curY - 2; $y <= $curY + 2; $y++): ?>
                        <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
                <button type="submit" style="padding:6px 14px; background:var(--radio-primary); color:#fff; border:none; border-radius:6px; font-weight:600; font-size:12.5px; cursor:pointer;">Apply</button>
            </form>

            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span style="font-size:12px; color:#64748b; font-weight:600;">Revenue Scope:</span>
                <div class="scope-pills">
                    <a class="scope-pill <?= $scope === 'month' ? 'active' : '' ?>" href="<?= $baseActionUrl ?>&year=<?= $year ?>&month=<?= $month ?>&scope=month">Selected Month</a>
                    <a class="scope-pill <?= $scope === 'all' ? 'active' : '' ?>" href="<?= $baseActionUrl ?>&year=<?= $year ?>&month=<?= $month ?>&scope=all">All Time</a>
                </div>
            </div>
        </div>

        <!-- Top KPI Row -->
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="lbl">Invoiced Revenue (<?= htmlspecialchars($revPeriodLabel, ENT_QUOTES) ?>)</div>
                <div class="val" style="color:var(--radio-primary);"><?= $curr ?><?= number_format($totalRev, 2) ?></div>
                <div class="sub"><?= $totalSpots ?> invoiced spots across <?= (int) ($metrics['active_campaigns_count'] ?? 0) ?> campaigns</div>
            </div>
            <div class="kpi-card" style="border-left-color:#059669;">
                <div class="lbl">ICASA Regulatory Status (<?= htmlspecialchars($periodLabel, ENT_QUOTES) ?>)</div>
                <div class="val" style="color:<?= $isCompliant ? '#059669' : '#dc2626' ?>;"><?= $isCompliant ? 'COMPLIANT' : 'REVIEW REQUIRED' ?></div>
                <div class="sub"><?= (float) ($icasa['total_minutes'] ?? 0.0) ?> commercial mins (Avg <?= (float) ($icasa['avg_minutes_per_hour'] ?? 0.0) ?>m/hr)</div>
            </div>
            <div class="kpi-card" style="border-left-color:#d97706;">
                <div class="lbl">Renewals &amp; Pending Sign-Off</div>
                <div class="val" style="color:#d97706;"><?= count($expiring) ?> Expiring</div>
                <div class="sub"><?= $pendingApproval ?> campaign(s) awaiting client approval</div>
            </div>
            <div class="kpi-card" style="border-left-color:var(--radio-accent);">
                <div class="lbl">Invoiced Playout Plays (<?= htmlspecialchars($periodLabel, ENT_QUOTES) ?>)</div>
                <div class="val" style="color:var(--radio-accent);"><?= (int) ($icasa['total_plays'] ?? 0) ?> Plays</div>
                <div class="sub">Sourced strictly from Invoices</div>
            </div>
        </div>

        <div class="dash-grid-2">
            <!-- Revenue by Show Slot -->
            <div class="dash-panel">
                <h3><?= RadioUiIcons::svg('mic', 15) ?> Invoiced Revenue &amp; Spot Volume by Show Slot (<?= htmlspecialchars($revPeriodLabel, ENT_QUOTES) ?>)</h3>
                <div class="dash-table-wrap"><table class="dash-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Show Title</th>
                            <th>Spots</th>
                            <th>Invoiced Revenue</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($revBySlot as $sInfo): ?>
                            <?php
                                $sRev = (float) ($sInfo['booked_revenue'] ?? 0.0);
                                $sSpots = (int) ($sInfo['booked_spots'] ?? 0);
                                $pct = $maxSlotRev > 0 ? min(100, round(($sRev / $maxSlotRev) * 100)) : 0;
                            ?>
                            <tr>
                                <td style="font-family:monospace; font-weight:700;"><?= htmlspecialchars((string) ($sInfo['part_number'] ?? ''), ENT_QUOTES) ?></td>
                                <td>
                                    <div style="font-weight:600;"><?= htmlspecialchars((string) ($sInfo['title'] ?? ''), ENT_QUOTES) ?></div>
                                    <div style="background:#f1f5f9; height:6px; border-radius:3px; margin-top:4px; overflow:hidden;">
                                        <div style="background:var(--radio-primary); width:<?= $pct ?>%; height:100%;"></div>
                                    </div>
                                </td>
                                <td style="font-weight:600;"><?= $sSpots ?></td>
                                <td style="font-weight:700; color:#065f46;"><?= $curr ?><?= number_format($sRev, 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>

            <!-- Studio Production Pipeline & Expiring Campaigns -->
            <div class="dash-panel">
                <h3><?= RadioUiIcons::svg('headphones', 15) ?> Studio Copy &amp; Production Pipeline</h3>
                <div class="pipeline-grid">
                    <?php foreach ($prod as $stage => $cnt): ?>
                        <a class="stage-card" href="index.php?module=RT_RadioCampaigns&action=index" title="View Radio Campaigns">
                            <span style="font-size:12.5px; font-weight:600;"><?= htmlspecialchars((string) $stage, ENT_QUOTES) ?></span>
                            <span style="background:var(--radio-primary); color:#fff; font-weight:700; font-size:12px; padding:2px 9px; border-radius:12px;"><?= (int) $cnt ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <h3><?= RadioUiIcons::svg('clock', 15) ?> Active &amp; Expiring Campaigns (Renewal Pipeline)</h3>
                <?php if (empty($expiring)): ?>
                    <p style="font-size:13px; color:#64748b;">No active campaigns are expiring within the next 14 days.</p>
                <?php else: ?>
                    <div class="dash-table-wrap"><table class="dash-table">
                        <thead>
                            <tr>
                                <th>Campaign</th>
                                <th>End Date</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($expiring as $ex): ?>
                                <tr>
                                    <td style="font-weight:600;"><?= htmlspecialchars((string) ($ex['name'] ?? ''), ENT_QUOTES) ?></td>
                                    <td><?= htmlspecialchars((string) ($ex['end_date'] ?? ''), ENT_QUOTES) ?></td>
                                    <td><span style="background:#fef3c7; color:#92400e; padding:2px 8px; border-radius:4px; font-weight:700; font-size:11.5px;"><?= htmlspecialchars((string) ($ex['status'] ?? 'Active'), ENT_QUOTES) ?></span></td>
                                    <td>
                                        <a href="index.php?module=RT_RadioCampaigns&action=DetailView&record=<?= urlencode((string) ($ex['id'] ?? '')) ?>" style="color:var(--radio-primary); font-weight:700; text-decoration:none;">Open →</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if (!$isEmbedded): ?>
</body>
</html>
<?php endif; ?>
