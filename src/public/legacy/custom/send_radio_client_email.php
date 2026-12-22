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

$campaignId = trim((string) ($_REQUEST['record'] ?? ''));
$emailType = trim((string) ($_REQUEST['type'] ?? 'approval'));
$recipient = trim((string) ($_REQUEST['email'] ?? ''));
$format = trim((string) ($_REQUEST['format'] ?? 'html'));

if ($campaignId === '') {
    if ($format === 'json') {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Missing campaign record ID']);
        exit;
    }
    die('Missing campaign record ID.');
}

$result = RadioScheduleService::sendClientNotificationEmail($campaignId, $emailType, $recipient, $db);

if ($format === 'json') {
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}

$stConfig = RadioStationConfigService::getSettings($db);
$palette = RadioStationConfigService::getThemePalette($db, $stConfig);
$primary = htmlspecialchars($palette['primary'], ENT_QUOTES);
$primaryDark = htmlspecialchars($palette['primary_dark'], ENT_QUOTES);

$stationName = htmlspecialchars((string) ($stConfig['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$msgEsc = htmlspecialchars((string) ($result['message'] ?? ''), ENT_QUOTES);
$recipEsc = htmlspecialchars((string) ($result['recipient'] ?? ''), ENT_QUOTES);
$subjEsc = htmlspecialchars((string) ($result['subject'] ?? ''), ENT_QUOTES);
$outboxEsc = htmlspecialchars((string) ($result['outbox_file'] ?? ''), ENT_QUOTES);
$tokenEsc = htmlspecialchars((string) ($result['token'] ?? ''), ENT_QUOTES);
$reviewUrl = (string) ($result['review_url'] ?? ($tokenEsc !== '' ? 'index.php?entryPoint=radio_campaign_client_review&token=' . $tokenEsc : ''));
$reviewUrlEsc = htmlspecialchars($reviewUrl, ENT_QUOTES);
$isOk = !empty($result['success']);
$smtpSent = !empty($result['smtp_sent']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $stationName ?> — Client Email Dispatch</title>
<style>
body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f4f6f8; padding: 32px 16px; color: #1e293b; margin: 0; }
.card { max-width: 700px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; overflow: hidden; box-shadow: 0 8px 24px rgba(15,23,42,0.06); }
.hdr { background: linear-gradient(135deg, <?= $primary ?> 0%, <?= $primaryDark ?> 100%); color: #fff; padding: 20px 26px; }
.hdr h2 { margin: 0; font-size: 20px; }
.body { padding: 26px; }
.badge { display: inline-block; padding: 6px 12px; border-radius: 6px; font-weight: 700; font-size: 13px; margin-bottom: 16px; }
.badge-ok { background: #dcfce7; color: #166534; }
.badge-outbox { background: #e0f2fe; color: #075985; }
.badge-err { background: #fee2e2; color: #991b1b; }
.meta { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; font-size: 13.5px; line-height: 1.75; margin-bottom: 22px; }
.btn { display: inline-block; background: <?= $primary ?>; color: #fff; text-decoration: none; padding: 9px 18px; border-radius: 6px; font-weight: 600; font-size: 13px; border: none; cursor: pointer; }
.btn-sec { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }
.actions { display: flex; flex-wrap: wrap; gap: 8px; }
@media (max-width: 600px) {
    body { padding: 12px 8px; }
    .hdr, .body { padding: 16px; }
    .hdr h2 { font-size: 17.5px; }
    .actions { flex-direction: column; }
    .actions .btn { width: 100%; text-align: center; box-sizing: border-box; padding: 11px 16px; }
}
</style>
</head>
<body>
<div class="card">
    <div class="hdr">
        <h2><?= RadioUiIcons::svg('mail', 19) ?> <?= $stationName ?> — Client Notification Dispatch</h2>
    </div>
    <div class="body">
        <?php if (!$isOk): ?>
            <div class="badge badge-err"><?= RadioUiIcons::svg('alert', 14) ?> Dispatch Error</div>
        <?php elseif ($smtpSent): ?>
            <div class="badge badge-ok"><?= RadioUiIcons::svg('check', 14) ?> Sent via SMTP &amp; Archived to Audit Outbox</div>
        <?php else: ?>
            <div class="badge badge-outbox"><?= RadioUiIcons::svg('check', 14) ?> Saved to Audit Outbox (SMTP Not Configured)</div>
        <?php endif; ?>

        <p style="margin-top:0; font-size:14px; color:#334155;"><?= $msgEsc ?></p>

        <?php if ($isOk): ?>
        <div class="meta">
            <div><strong>Recipient:</strong> <?= $recipEsc ?></div>
            <div><strong>Subject:</strong> <?= $subjEsc ?></div>
            <div><strong>Audit Outbox File:</strong> <code><?= $outboxEsc ?></code></div>
            <?php if ($reviewUrlEsc !== ''): ?>
            <div style="margin-top:6px;">
                <strong>Shareable Client Review Link:</strong><br>
                <div style="display:flex; gap:8px; align-items:center; margin-top:4px; flex-wrap:wrap;">
                    <input type="text" id="radio_share_url_input" value="<?= $reviewUrlEsc ?>" readonly style="flex:1; min-width:240px; padding:6px 8px; font-size:12px; font-family:monospace; border:1px solid #cbd5e1; border-radius:4px; background:#fff;">
                    <button type="button" class="btn btn-sec" onclick="(function(btn){var inp=document.getElementById('radio_share_url_input');if(!inp)return;var done=function(){var orig=btn.innerHTML;btn.textContent='Copied';setTimeout(function(){btn.innerHTML=orig;},2200);};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(inp.value).then(done).catch(function(){inp.select();document.execCommand('copy');done();});}else{inp.select();inp.setSelectionRange(0,99999);try{document.execCommand('copy');done();}catch(e){window.prompt('Copy Link:',inp.value);}}})(this)"><?= RadioUiIcons::svg('copy', 14) ?> Copy Link</button>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="actions">
            <a class="btn" href="index.php?module=RT_RadioCampaigns&action=DetailView&record=<?= urlencode($campaignId) ?>">← Return to Campaign</a>
            <?php if ($tokenEsc !== ''): ?>
            <a class="btn btn-sec" href="index.php?entryPoint=radio_campaign_client_review&token=<?= urlencode($tokenEsc) ?>" target="_blank"><?= RadioUiIcons::svg('link', 14) ?> Open Client Approval Portal</a>
            <?php endif; ?>
            <a class="btn btn-sec" href="index.php?entryPoint=generate_broadcast_affidavit&record=<?= urlencode($campaignId) ?>" target="_blank"><?= RadioUiIcons::svg('certificate', 14) ?> View Broadcast Affidavit</a>
        </div>
    </div>
</div>
</body>
</html>
<?php
exit;
