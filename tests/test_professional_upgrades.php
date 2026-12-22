<?php

declare(strict_types=1);

/**
 * Radio CRM - Automated Verification Suite for Professional UX, Security & White-Label Upgrades
 * Non-destructive: snapshots and restores live station settings and deletes all temporary test records.
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

$legacyDir = '/var/www/html/public/legacy';
chdir($legacyDir);
if (!defined('sugarEntry')) {
    define('sugarEntry', true);
}
require_once 'include/entryPoint.php';
require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
require_once 'custom/include/RadioCRM/RadioScheduleService.php';

use RadioCRM\RadioStationConfigService;
use RadioCRM\RadioScheduleService;

global $current_user, $db;
$current_user = BeanFactory::newBean('Users');
$current_user->getSystemUser();

echo "======================================================================\n";
echo "Radio CRM - Testing Professional UX, Security & White-Label Upgrades\n";
echo "======================================================================\n";

$pass = 0;
$fail = 0;

function pCheck(bool $ok, string $label, string $info = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($info !== '' ? " ({$info})" : '') . "\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($info !== '' ? " ({$info})" : '') . "\n";
    }
}

// P1: Multi-user preservation in AutoSyncEnvCredentials.php & sync_admin_user.php
$autoSyncSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/custom/include/RadioCRM/AutoSyncEnvCredentials.php');
$syncScriptSrc = (string) @file_get_contents('/opt/radio_crm_repo/scripts/sync_admin_user.php');
$noUserWipeInCode = (stripos($autoSyncSrc, "DELETE FROM users WHERE id != '1'") === false)
    && (stripos($syncScriptSrc, "DELETE FROM users WHERE id != '1'") === false);

// Create a temporary non-admin user, run sync_admin_user.php, verify user survives, then clean up
$tmpUserId = '99999999-test-user-0001-000000000001';
$db->query("DELETE FROM users WHERE id = '{$tmpUserId}'", false);
$db->query(
    "INSERT INTO users (id, user_name, first_name, last_name, status, employee_status, is_admin, deleted, date_entered, date_modified)
     VALUES ('{$tmpUserId}', 'temp_sales_rep_verify', 'Temp', 'Rep', 'Active', 'Active', 0, 0, NOW(), NOW())",
    false
);
shell_exec('php /opt/radio_crm_repo/scripts/sync_admin_user.php 2>&1');
$uRes = $db->query("SELECT id FROM users WHERE id = '{$tmpUserId}' AND deleted = 0 LIMIT 1", false);
$tmpUserSurvived = (bool) ($uRes && $db->fetchByAssoc($uRes));
$db->query("DELETE FROM users WHERE id = '{$tmpUserId}'", false);

pCheck(
    $noUserWipeInCode && $tmpUserSurvived,
    'P1: Multi-user safety preserves non-admin staff accounts during credential sync',
    'noWipe=' . ($noUserWipeInCode ? 'yes' : 'no') . ', tempUserSurvived=' . ($tmpUserSurvived ? 'yes' : 'no')
);

// P2: Strict login on Live-Read Sheet entry point
require 'custom/Extension/application/Ext/EntryPointRegistry/radio_crm_enhancements.php';
$liveReadAuth = !empty($entry_point_registry['generate_presenter_liveread_sheet']['auth']);
$liveReadSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/generate_presenter_liveread_sheet.php');
$liveReadGuard = strpos($liveReadSrc, 'empty($current_user->id)') !== false;
pCheck(
    $liveReadAuth && $liveReadGuard,
    'P2: Studio Live-Read Sheet enforces strict authentication',
    'registryAuth=' . ($liveReadAuth ? 'true' : 'false') . ', sessionGuard=' . ($liveReadGuard ? 'yes' : 'no')
);

// P3: Configurable white-label colors, public URL, and EFT banking details sync to Quote & Tax Invoice PDFs
$originalSettings = RadioStationConfigService::getSettings($db);
$testThemeSettings = [
    'primary_color' => '#1E40AF',
    'accent_color' => '#0D9488',
    'public_base_url' => 'https://crm.example-radio.org',
    'bank_name' => 'First Community Bank',
    'bank_account_name' => 'Broadcast Media Holdings',
    'bank_account_number' => '62001122334',
    'bank_branch_code' => '250655',
    'payment_terms_note' => 'EFT proof required before on-air flight.',
];
RadioStationConfigService::saveSettings($testThemeSettings, $db);
$palette = RadioStationConfigService::getThemePalette($db);
$pubUrl = RadioStationConfigService::getPublicLegacyBaseUrl($db);
$invTplRow = $db->fetchByAssoc($db->query(
    "SELECT description, pdfheader FROM aos_pdf_templates WHERE name = 'Standard Radio Tax Invoice PDF' AND deleted = 0 LIMIT 1",
    false
));
$invTplBody = htmlspecialchars_decode((string) ($invTplRow['description'] ?? ''));
$invTplHdr = htmlspecialchars_decode((string) ($invTplRow['pdfheader'] ?? ''));

$themeSyncedOk = ($palette['primary'] === '#1E40AF')
    && ($palette['accent'] === '#0D9488')
    && ($pubUrl === 'https://crm.example-radio.org/legacy')
    && (strpos($invTplHdr, '#1E40AF') !== false)
    && (strpos($invTplBody, 'First Community Bank') !== false)
    && (strpos($invTplBody, '62001122334') !== false);

// Restore exact original production settings & PDF templates immediately!
RadioStationConfigService::saveSettings($originalSettings, $db);

pCheck(
    $themeSyncedOk,
    'P3: Configurable brand colors, public URL & EFT bank details persist and sync to PDF templates',
    "primary={$palette['primary']}, accent={$palette['accent']}, publicBase={$pubUrl}"
);

// P4: Contact email auto-resolution & absolute Client Review URL in sendClientNotificationEmail
$tmpAccId = RadioScheduleService::generateGuid();
$tmpConId = RadioScheduleService::generateGuid();
$tmpEmailId = RadioScheduleService::generateGuid();
$tmpRelId = RadioScheduleService::generateGuid();
$tmpQuoteId = RadioScheduleService::generateGuid();
$tmpCampId = RadioScheduleService::generateGuid();
$nowUtc = gmdate('Y-m-d H:i:s');

$db->query("INSERT INTO accounts (id, name, deleted, date_entered, date_modified) VALUES ('{$tmpAccId}', 'Temp Advertiser Corp', 0, '{$nowUtc}', '{$nowUtc}')", false);
$db->query("INSERT INTO contacts (id, first_name, last_name, deleted, date_entered, date_modified) VALUES ('{$tmpConId}', 'Alex', 'Client', 0, '{$nowUtc}', '{$nowUtc}')", false);
$db->query("INSERT INTO email_addresses (id, email_address, email_address_caps, invalid_email, opt_out, deleted, date_created, date_modified) VALUES ('{$tmpEmailId}', 'alex.client@example.invalid', 'ALEX.CLIENT@EXAMPLE.INVALID', 0, 0, 0, '{$nowUtc}', '{$nowUtc}')", false);
$db->query("INSERT INTO email_addr_bean_rel (id, email_address_id, bean_id, bean_module, primary_address, reply_to_address, deleted, date_created, date_modified) VALUES ('{$tmpRelId}', '{$tmpEmailId}', '{$tmpConId}', 'Contacts', 1, 0, 0, '{$nowUtc}', '{$nowUtc}')", false);
$db->query("INSERT INTO aos_quotes (id, name, billing_account_id, billing_contact_id, deleted, date_entered, date_modified) VALUES ('{$tmpQuoteId}', 'Temp Upgrade Quote', '{$tmpAccId}', '{$tmpConId}', 0, '{$nowUtc}', '{$nowUtc}')", false);
$db->query("INSERT INTO rt_radiocampaigns (id, name, linked_quote_id, start_date, end_date, number_of_spots, spot_length, status, production_status, deleted, date_entered, date_modified) VALUES ('{$tmpCampId}', 'Temp Upgrade Campaign', '{$tmpQuoteId}', '2026-12-01', '2026-12-31', 10, '30 sec', 'Active', 'Scripting', 0, '{$nowUtc}', '{$nowUtc}')", false);

$resolvedEmail = RadioScheduleService::resolveCampaignClientEmail($tmpCampId, $db);
$emailRes = RadioScheduleService::sendClientNotificationEmail($tmpCampId, 'approval', '', $db);
$outboxPath = '/srv/myriad_exports/email_outbox/' . basename((string) ($emailRes['outbox_file'] ?? ''));
$outboxHtml = is_file($outboxPath) ? (string) file_get_contents($outboxPath) : '';
if (is_file($outboxPath)) {
    @unlink($outboxPath);
}

$emailUpgradeOk = ($resolvedEmail === 'alex.client@example.invalid')
    && !empty($emailRes['success'])
    && ($emailRes['recipient'] === 'alex.client@example.invalid')
    && !empty($emailRes['token'])
    && (preg_match('#^https?://.+entryPoint=radio_campaign_client_review&token=#', (string) ($emailRes['review_url'] ?? '')) === 1)
    && (strpos($outboxHtml, (string) ($emailRes['review_url'] ?? '')) !== false);

// Clean up temporary email/campaign records
$db->query("DELETE FROM rt_radiocampaigns WHERE id = '{$tmpCampId}'", false);
$db->query("DELETE FROM aos_quotes WHERE id = '{$tmpQuoteId}'", false);
$db->query("DELETE FROM email_addr_bean_rel WHERE id = '{$tmpRelId}'", false);
$db->query("DELETE FROM email_addresses WHERE id = '{$tmpEmailId}'", false);
$db->query("DELETE FROM contacts WHERE id = '{$tmpConId}'", false);
$db->query("DELETE FROM accounts WHERE id = '{$tmpAccId}'", false);

pCheck(
    $emailUpgradeOk,
    'P4: Client email resolves Billing Contact address, builds absolute review URL, and archives to outbox',
    "resolved={$resolvedEmail}, mode=" . ($emailRes['delivery_mode'] ?? 'unknown')
);

// P5: Executive Dashboard supports both 'month' and 'all' revenue scopes
$dashMonth = RadioScheduleService::getStationDashboardMetrics((int) date('Y'), (int) date('n'), $db, 'month');
$dashAll = RadioScheduleService::getStationDashboardMetrics((int) date('Y'), (int) date('n'), $db, 'all');
pCheck(
    ($dashMonth['scope'] ?? '') === 'month'
        && ($dashAll['scope'] ?? '') === 'all'
        && isset($dashMonth['pending_approval_count'])
        && is_array($dashMonth['revenue_by_slot']),
    'P5: Executive Dashboard computes both Selected Month and All-Time invoice metrics cleanly',
    'monthRev=' . ($dashMonth['total_booked_revenue'] ?? 0) . ', allRev=' . ($dashAll['total_booked_revenue'] ?? 0)
);

// P6: Navigation menu (SuiteCRM 8 safe module+action URLs), RT_RadioCampaigns legacy record routing, ConvertCampaignToInvoiceAction SQL & ListView UX
$menuSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/Menu.php');
$listDefsSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/metadata/listviewdefs.php');
$portalSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/radio_campaign_client_review.php');
$sendEmailSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/send_radio_client_email.php');
$routingSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/extensions/defaultExt/config/modules/RT_RadioCampaigns/recordview/actions/export-to-myriad.php');
$convActSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/extensions/defaultExt/modules/RT_RadioCampaigns/Process/Service/RecordActions/ConvertCampaignToInvoiceAction.php');
$cfgSvcSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/include/RadioCRM/RadioStationConfigService.php');

pCheck(
    strpos($menuSrc, 'module=RT_RadioCampaigns&action=Dashboard') !== false
        && strpos($menuSrc, 'module=RT_RadioCampaigns&action=LiveReadSheet') !== false
        && strpos($menuSrc, 'entryPoint=') === false
        && is_file('/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/Dashboard.php')
        && is_file('/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/LiveReadSheet.php')
        && strpos($routingSrc, "\$moduleRouting['RT_RadioCampaigns']") !== false
        && strpos($convActSrc, 'invoiced_date') === false
        && strpos($convActSrc, 'invoice_date') !== false
        && strpos($cfgSvcSrc, 'station_logo.{$ext}') !== false
        && strpos($listDefsSrc, "'PRODUCTION_STATUS'") !== false
        && strpos($portalSrc, 'HTTP_RANGE') !== false
        && strpos($sendEmailSrc, 'entryPoint=radio_campaign_client_review&token=') !== false,
    'P6: SuiteCRM 8 safe staff menu, RT_RadioCampaigns legacy record routing, invoice_date SQL, logo ext, ListView, Range streaming & review links verified'
);

// P7: Global Legacy viewport scaling fix, dynamic CSS theme endpoint & mobile breakpoints across all custom screens
$headTplSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/themes/suite8/tpls/_head.tpl');
$respCssSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/themes/suite8/css/radio_crm_responsive.css');
$themeEpSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/radio_crm_theme_css.php');
$wizSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/radio_station_wizard.php');
$dashSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/radio_station_dashboard.php');
$quoteTplSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/custom/modules/AOS_Quotes/tpls/weekly_advert_schedule.tpl');
$detailViewSrc = (string) @file_get_contents('/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/views/view.detail.php');

pCheck(
    strpos($headTplSrc, 'width=device-width') !== false
        && strpos($headTplSrc, 'entryPoint=radio_crm_theme_css') !== false
        && strpos($headTplSrc, 'radio_crm_responsive.css') !== false
        && strpos($respCssSrc, '@media (max-width: 768px)') !== false
        && strpos($themeEpSrc, '--radio-primary') !== false
        && strpos($wizSrc, '@media (max-width: 768px)') !== false
        && strpos($wizSrc, 'minmax(360px') === false
        && strpos($dashSrc, '@media (max-width: 768px)') !== false
        && strpos($quoteTplSrc, '@media (max-width: 768px)') !== false
        && strpos($detailViewSrc, '@media (max-width: 640px)') !== false,
    'P7: Legacy viewport scaling (width=device-width), global responsive CSS, theme tokens & mobile breakpoints verified across all screens'
);

// P8: Enterprise monochrome SVG iconography helper & zero-emoji guard across all UI files
require_once 'custom/include/RadioCRM/RadioUiIcons.php';
$svgSample = \RadioCRM\RadioUiIcons::svg('radio', 16);
$uiFiles = [
    '/opt/radio_crm_repo/src/public/legacy/custom/radio_station_wizard.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/radio_station_dashboard.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/radio_campaign_client_review.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/reconcile_radio_campaign_logs.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/send_radio_client_email.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/include/RadioCRM/RadioScheduleService.php',
    '/opt/radio_crm_repo/src/public/legacy/custom/modules/AOS_Quotes/tpls/weekly_advert_schedule.tpl',
    '/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/views/view.detail.php',
    '/opt/radio_crm_repo/src/public/legacy/modules/RT_RadioCampaigns/metadata/detailviewdefs.php',
];
$emojiHits = 0;
foreach ($uiFiles as $uf) {
    $c = (string) @file_get_contents($uf);
    if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u', $c)) {
        $emojiHits++;
    }
}
pCheck(
    strpos($svgSample, '<svg') !== false && strpos($svgSample, 'stroke="currentColor"') !== false && $emojiHits === 0,
    'P8: Monochrome SVG icon helper active and 0 Unicode emojis remain across all Radio CRM UI files',
    "emojiFiles={$emojiHits}"
);

// P9: Actions dropdown unclipped overflow guard, <select> height guard & zero raw-<svg> textContent guard
$rawSvgTextContentHits = 0;
foreach ($uiFiles as $uf) {
    $c = (string) @file_get_contents($uf);
    if (preg_match('/\.textContent\s*=[^;]*(?:<svg|&ndash;|&mdash;|&rarr;)/i', $c)) {
        $rawSvgTextContentHits++;
    }
}
$navTabsClips = (bool) preg_match('/ul\.nav-tabs[^{]*\{[^}]*overflow-x\s*:\s*auto/s', $respCssSrc);
pCheck(
    !$navTabsClips
        && strpos($respCssSrc, '#tab-actions > .dropdown-menu') !== false
        && strpos($respCssSrc, 'min-width: 260px !important') !== false
        && strpos($quoteTplSrc, 'toggleOvernightBtn.innerHTML') !== false
        && $rawSvgTextContentHits === 0,
    'P9: Actions dropdown unclipped (overflow: visible + 260px menu) and 0 raw SVG/entity .textContent assignments',
    "navTabsClips=" . ($navTabsClips ? '1' : '0') . ", rawTextContent={$rawSvgTextContentHits}"
);

echo "======================================================================\n";
echo "Professional Upgrades Test Summary: {$pass} PASSED, {$fail} FAILED\n";
echo "======================================================================\n";

exit($fail > 0 ? 1 : 0);
