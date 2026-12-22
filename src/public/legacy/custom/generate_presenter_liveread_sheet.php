<?php

declare(strict_types=1);

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'custom/include/RadioCRM/RadioScheduleService.php';

use RadioCRM\RadioScheduleService;

global $db, $current_user;

if (empty($current_user) || empty($current_user->id)) {
    header('Location: index.php?module=Users&action=Login');
    exit;
}

$targetDate = isset($_REQUEST['date']) && $_REQUEST['date'] !== '' ? (string) $_REQUEST['date'] : date('Y-m-d');
$campaignId = isset($_REQUEST['record']) && $_REQUEST['record'] !== '' ? (string) $_REQUEST['record'] : null;

$embedModule = trim((string) ($_REQUEST['module'] ?? ''));
$embedAction = trim((string) ($_REQUEST['action'] ?? ''));
$isEmbedded = in_array($embedModule, ['Administration', 'RT_RadioCampaigns'], true);

$res = RadioScheduleService::generatePresenterLiveReadSheetHtml($targetDate, $campaignId, $db);
$html = (string) ($res['html'] ?? '');

if ($isEmbedded) {
    $styleBlock = '';
    if (preg_match('#<style>(.*?)</style>#is', $html, $sm)) {
        $scopedCss = preg_replace('/\bbody\b\s*\{/', '.radio-liveread-embed {', $sm[1]);
        $styleBlock = '<style>' . $scopedCss . '</style>';
    }
    $bodyInner = $html;
    if (preg_match('#<body[^>]*>(.*?)</body>#is', $html, $bm)) {
        $bodyInner = $bm[1];
    }
    $hiddenFields = '<input type="hidden" name="module" value="' . htmlspecialchars($embedModule, ENT_QUOTES) . '">'
        . '<input type="hidden" name="action" value="' . htmlspecialchars($embedAction !== '' ? $embedAction : 'LiveReadSheet', ENT_QUOTES) . '">';
    $bodyInner = str_replace(
        '<input type="hidden" name="entryPoint" value="generate_presenter_liveread_sheet">',
        $hiddenFields,
        $bodyInner
    );
    $bodyInner = str_replace(
        'href="index.php?entryPoint=radio_station_dashboard"',
        'href="index.php?module=RT_RadioCampaigns&action=Dashboard"',
        $bodyInner
    );
    echo '<div class="radio-liveread-embed" style="padding:12px 4px;">' . $styleBlock . $bodyInner . '</div>';
    return;
}

header('Content-Type: text/html; charset=utf-8');
echo $html;
exit;
