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

global $db;

$token = trim((string) ($_REQUEST['token'] ?? ''));
if ($token === '' || strlen($token) < 16) {
    http_response_code(400);
    die('<div style="max-width:520px;margin:60px auto;font-family:sans-serif;padding:24px;border:1px solid #d0d7de;border-radius:8px;text-align:center;"><h2>Invalid Review Link</h2><p>This approval link is missing or malformed. Please request a fresh link from your radio station representative.</p></div>');
}

$tokEsc = $db->quote($token);
$res = $db->query(
    "SELECT id, name, start_date, end_date, number_of_spots, spot_length, status,
            myriad_cart_number, script_text, voice_talent, production_status,
            client_approved_at, client_feedback, filename
     FROM rt_radiocampaigns
     WHERE client_approval_token = '{$tokEsc}' AND deleted = 0
     LIMIT 1",
    false
);
$camp = $res ? $db->fetchByAssoc($res) : null;
if (!$camp) {
    http_response_code(404);
    die('<div style="max-width:520px;margin:60px auto;font-family:sans-serif;padding:24px;border:1px solid #d0d7de;border-radius:8px;text-align:center;"><h2>Campaign Not Found</h2><p>No active campaign matches this authorization link.</p></div>');
}

$campId = (string) $camp['id'];
$cIdEsc = $db->quote($campId);
$nowUtc = gmdate('Y-m-d H:i:s');
$actionTaken = '';
$formError = '';

// Handle client form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = trim((string) ($_POST['client_action'] ?? ''));
    if ($postAction === 'approve') {
        $approverName = trim((string) ($_POST['approver_name'] ?? ''));
        $existing = trim((string) ($camp['client_feedback'] ?? ''));
        $approvalLog = '[Client Approved ' . gmdate('Y-m-d H:i') . ' UTC' . ($approverName !== '' ? ' by ' . $approverName : '') . ']';
        $updatedFb = $approverName !== ''
            ? (($existing !== '' ? $existing . "\n---\n" : '') . $approvalLog)
            : $existing;
        $updatedFbEsc = $db->quote($updatedFb);
        $db->query(
            "UPDATE rt_radiocampaigns
             SET production_status = 'Approved',
                 client_approved_at = '{$nowUtc}',
                 client_feedback = '{$updatedFbEsc}',
                 date_modified = '{$nowUtc}'
             WHERE id = '{$cIdEsc}'",
            false
        );
        $camp['production_status'] = 'Approved';
        $camp['client_approved_at'] = $nowUtc;
        $camp['client_feedback'] = $updatedFb;
        $actionTaken = 'approved';
    } elseif ($postAction === 'feedback') {
        $fbText = trim((string) ($_POST['feedback_text'] ?? ''));
        if ($fbText === '') {
            $formError = 'Please enter your revision notes before submitting feedback.';
        } else {
            $existing = trim((string) ($camp['client_feedback'] ?? ''));
            $newFb = ($existing !== '' ? $existing . "\n---\n" : '') . '[Client Feedback ' . gmdate('Y-m-d H:i') . ' UTC]: ' . $fbText;
            $newFbEsc = $db->quote($newFb);
            $db->query(
                "UPDATE rt_radiocampaigns
                 SET client_feedback = '{$newFbEsc}',
                     production_status = 'Scripting',
                     date_modified = '{$nowUtc}'
                 WHERE id = '{$cIdEsc}'",
                false
            );
            $camp['client_feedback'] = $newFb;
            $camp['production_status'] = 'Scripting';
            $actionTaken = 'feedback_submitted';
        }
    }
}

// Find audio file if available
$audioInfo = RadioScheduleService::findCampaignAudioFile($db, $campId, (string) ($camp['filename'] ?? ''));
$hasAudio = is_array($audioInfo) && !empty($audioInfo['source_path']) && is_file($audioInfo['source_path']);
$audioMime = $hasAudio ? (string) ($audioInfo['mime_type'] ?? 'audio/mpeg') : 'audio/mpeg';
$audioOrigName = $hasAudio ? (string) ($audioInfo['original_name'] ?? ($camp['filename'] ?? 'advert.mp3')) : (string) ($camp['filename'] ?? '');

// Serve audio stream with HTTP 206 Partial Content Range support (fixes iOS Safari / mobile audio scrubbing)
if (isset($_GET['stream']) && $_GET['stream'] === '1' && $hasAudio) {
    $filePath = (string) $audioInfo['source_path'];
    $fileSize = (int) filesize($filePath);

    while (ob_get_level() && @ob_end_clean()) {
        // flush buffers
    }

    header('Cache-Control: no-cache, must-revalidate');
    header('Content-Type: ' . $audioMime);
    header('Accept-Ranges: bytes');
    header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', $audioOrigName) . '"');

    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $m)) {
        $start = (int) $m[1];
        $end = ($m[2] !== '') ? (int) $m[2] : ($fileSize - 1);
        if ($start >= 0 && $start < $fileSize && $end >= $start && $end < $fileSize) {
            $length = $end - $start + 1;
            http_response_code(206);
            header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
            header('Content-Length: ' . $length);
            $fh = fopen($filePath, 'rb');
            if ($fh) {
                fseek($fh, $start);
                $remaining = $length;
                while ($remaining > 0 && !feof($fh)) {
                    $chunk = fread($fh, min(65536, $remaining));
                    if ($chunk === false) {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($fh);
            }
            exit;
        }
    }

    header('Content-Length: ' . $fileSize);
    readfile($filePath);
    exit;
}

$stConfig = RadioStationConfigService::getSettings($db);
$palette = RadioStationConfigService::getThemePalette($db, $stConfig);
$primary = htmlspecialchars($palette['primary'], ENT_QUOTES);
$primaryDark = htmlspecialchars($palette['primary_dark'], ENT_QUOTES);
$primarySoft = htmlspecialchars($palette['primary_soft'], ENT_QUOTES);
$accent = htmlspecialchars($palette['accent'], ENT_QUOTES);

$stName = htmlspecialchars((string) ($stConfig['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$stSlogan = htmlspecialchars((string) ($stConfig['station_tagline'] ?? ($stConfig['station_slogan'] ?? 'On-Air Broadcast')), ENT_QUOTES);
$stEmail = htmlspecialchars((string) ($stConfig['station_email'] ?? ''), ENT_QUOTES);
$stPhone = htmlspecialchars((string) ($stConfig['station_phone'] ?? ''), ENT_QUOTES);
$logoRel = htmlspecialchars(ltrim((string) ($stConfig['station_logo_url'] ?? 'custom/include/RadioCRM/radio_station_logo.png'), '/'), ENT_QUOTES);

$campName = htmlspecialchars((string) $camp['name'], ENT_QUOTES);
$scriptText = htmlspecialchars((string) ($camp['script_text'] ?: 'Commercial script pending authoring by station production team.'), ENT_QUOTES);
$talent = htmlspecialchars((string) ($camp['voice_talent'] ?: ($stName . ' Voice Team')), ENT_QUOTES);
$status = htmlspecialchars((string) ($camp['production_status'] ?: 'In Production'), ENT_QUOTES);
$dates = htmlspecialchars("{$camp['start_date']} to {$camp['end_date']}", ENT_QUOTES);
$spots = (int) $camp['number_of_spots'];
$dur = htmlspecialchars((string) ($camp['spot_length'] ?: '30 sec'), ENT_QUOTES);
$feedbackHistory = trim((string) ($camp['client_feedback'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $stName ?> — Commercial Creative Approval</title>
<style>
* { box-sizing: border-box; }
body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background: #f1f5f9; margin: 0; padding: 18px 12px 40px; color: #1e293b; }
.card { max-width: 760px; margin: 12px auto; background: #ffffff; border-radius: 12px; border: 1px solid #cbd5e1; box-shadow: 0 10px 28px rgba(15,23,42,0.08); overflow: hidden; }
.header { background: linear-gradient(135deg, <?= $primary ?> 0%, <?= $primaryDark ?> 100%); color: #ffffff; padding: 22px 26px; display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
.header img { width: 64px; height: 64px; object-fit: contain; background: #ffffff; border-radius: 8px; padding: 4px; }
.header h2 { margin: 0; font-size: 20px; color: #ffffff; }
.header p { margin: 4px 0 0 0; font-size: 13px; opacity: 0.92; }
.content { padding: 24px 26px; }
.meta-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px; margin-bottom: 24px; font-size: 13.5px; }
.meta-item { background: #f8fafc; border: 1px solid #e2e8f0; padding: 10px 14px; border-radius: 8px; }
.meta-item strong { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #64748b; margin-bottom: 2px; }
.badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
.badge-approved { background: #dcfce7; color: #166534; }
.badge-review { background: <?= $primarySoft ?>; color: <?= $primary ?>; }
h3 { color: <?= $primary ?>; font-size: 15.5px; margin: 20px 0 8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 6px; }
.script-box { background: #fffdf5; border: 1px solid #e5d8b8; border-left: 4px solid <?= $primary ?>; border-radius: 6px; padding: 16px 18px; font-family: Georgia, serif; font-size: 15px; line-height: 1.65; white-space: pre-wrap; margin-bottom: 20px; }
.audio-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; padding: 18px; margin-bottom: 20px; text-align: center; }
.history-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; font-size: 13px; white-space: pre-wrap; color: #334155; margin-bottom: 20px; }
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 11px 22px; border-radius: 7px; font-weight: 700; font-size: 14px; cursor: pointer; border: none; text-decoration: none; }
.btn-approve { background: #16a34a; color: #ffffff; }
.btn-approve:hover { background: #15803d; }
.btn-feedback { background: #475569; color: #ffffff; }
.btn-feedback:hover { background: #334155; }
.alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; font-size: 13.5px; }
.alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; font-size: 13.5px; }
.footer { background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 26px; font-size: 12px; color: #64748b; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
@media (max-width: 600px) { .content { padding: 18px 16px; } .header { padding: 16px; } .header h2 { font-size: 17px; line-height: 1.3; } .header img { width: 52px; height: 52px; } .btn { width: 100%; } }
@media print { body { background: #fff; padding: 0; } .no-print { display: none !important; } }
</style>
</head>
<body>
<div class="card">
    <div class="header">
        <img src="<?= $logoRel ?>" alt="<?= $stName ?>" onerror="this.src='custom/include/RadioCRM/radio_station_logo.png'" />
        <div style="flex:1;">
            <h2><?= $stName ?> — Commercial Creative Approval</h2>
            <p><?= $stSlogan ?></p>
        </div>
        <button type="button" class="no-print" onclick="window.print()" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);padding:7px 12px;border-radius:6px;font-weight:600;font-size:12px;cursor:pointer;"><?= RadioUiIcons::svg('printer', 14) ?> Print</button>
    </div>

    <div class="content">
        <?php if ($actionTaken === 'approved'): ?>
            <div class="alert-success"><?= RadioUiIcons::svg('check', 15) ?> Commercial approved for broadcast! Our station traffic &amp; production team has been notified.</div>
        <?php elseif ($actionTaken === 'feedback_submitted'): ?>
            <div class="alert-success"><?= RadioUiIcons::svg('check', 15) ?> Thank you! Your revision notes have been logged for our production team.</div>
        <?php endif; ?>

        <?php if ($formError !== ''): ?>
            <div class="alert-error"><?= RadioUiIcons::svg('alert', 15) ?> <?= htmlspecialchars($formError, ENT_QUOTES) ?></div>
        <?php endif; ?>

        <div class="meta-grid">
            <div class="meta-item"><strong>Campaign</strong><?= $campName ?></div>
            <div class="meta-item"><strong>Flight Dates</strong><?= $dates ?></div>
            <div class="meta-item"><strong>Contracted Spots</strong><?= $spots ?> (<?= $dur ?>)</div>
            <div class="meta-item"><strong>Voice Talent</strong><?= $talent ?></div>
            <div class="meta-item">
                <strong>Approval Status</strong>
                <span class="badge <?= strcasecmp($status, 'Approved') === 0 ? 'badge-approved' : 'badge-review' ?>"><?= $status ?></span>
            </div>
            <div class="meta-item"><strong>Playout Cart</strong><?= htmlspecialchars((string) ($camp['myriad_cart_number'] ?: 'Auto-Allocated'), ENT_QUOTES) ?></div>
        </div>

        <h3>1. Commercial Script / Voice Copy</h3>
        <div class="script-box"><?= $scriptText ?></div>

        <?php if ($hasAudio): ?>
            <h3>2. Advert Audio Preview</h3>
            <div class="audio-box">
                <audio controls preload="metadata" style="width: 100%; max-width: 520px;">
                    <source src="index.php?entryPoint=radio_campaign_client_review&token=<?= htmlspecialchars($token, ENT_QUOTES) ?>&stream=1" type="<?= htmlspecialchars($audioMime, ENT_QUOTES) ?>">
                    Your browser does not support audio playback.
                </audio>
                <div style="font-size:12px; color:#64748b; margin-top:8px;">Attached Master Audio: <strong><?= htmlspecialchars($audioOrigName, ENT_QUOTES) ?></strong></div>
            </div>
        <?php endif; ?>

        <?php if ($feedbackHistory !== ''): ?>
            <h3>Revision &amp; Sign-Off History</h3>
            <div class="history-box"><?= htmlspecialchars($feedbackHistory, ENT_QUOTES) ?></div>
        <?php endif; ?>

        <h3><?= $hasAudio ? '3.' : '2.' ?> Sign-Off &amp; Client Decision</h3>
        <?php if (strcasecmp($status, 'Approved') === 0): ?>
            <div class="alert-success">
                <?= RadioUiIcons::svg('check', 15) ?> This commercial was officially approved for broadcast on <?= htmlspecialchars((string) $camp['client_approved_at'], ENT_QUOTES) ?> UTC.
            </div>
        <?php else: ?>
            <form method="POST" class="no-print" style="margin-top:14px;">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES) ?>">
                <p style="font-size:13.5px; color:#475569; margin-bottom:14px;">
                    Please review the commercial script<?= $hasAudio ? ' and audio preview' : '' ?> above. Click <strong>Approve for Broadcast</strong> to authorize playout on <?= $stName ?>, or submit revision notes below.
                </p>
                <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:16px; margin-bottom:18px;">
                    <label for="approver_name" style="display:block; font-weight:600; font-size:12.5px; color:#334155; margin-bottom:6px;">Your Name (Optional, recorded on sign-off):</label>
                    <input type="text" id="approver_name" name="approver_name" placeholder="e.g. Jane Smith" style="width:100%; max-width:340px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:13.5px; margin-bottom:12px; display:block;">
                    <button type="submit" name="client_action" value="approve" class="btn btn-approve" onclick="return confirm('Approve this commercial creative for broadcast on <?= $stName ?>?');"><?= RadioUiIcons::svg('check', 15) ?> Approve for Broadcast</button>
                </div>
                <div style="border-top:1px solid #e2e8f0; padding-top:16px;">
                    <label for="feedback_text" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Need changes? Submit revision requests:</label>
                    <textarea id="feedback_text" name="feedback_text" rows="3" style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:6px; font-family:inherit; font-size:13.5px;" placeholder="Type requested pronunciation changes, script edits, or music/voice notes here..."></textarea>
                    <div style="margin-top:10px;">
                        <button type="submit" name="client_action" value="feedback" class="btn btn-feedback">Submit Revision Feedback</button>
                    </div>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <div class="footer">
        <span><strong><?= $stName ?></strong> Traffic &amp; Production</span>
        <span>
            <?php if ($stEmail !== ''): ?><a href="mailto:<?= $stEmail ?>" style="color:<?= $primary ?>; text-decoration:none;"><?= $stEmail ?></a><?php endif; ?>
            <?php if ($stEmail !== '' && $stPhone !== ''): ?> &bull; <?php endif; ?>
            <?php if ($stPhone !== ''): ?><?= $stPhone ?><?php endif; ?>
        </span>
    </div>
</div>
</body>
</html>
