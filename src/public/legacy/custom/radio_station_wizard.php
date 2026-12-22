<?php

declare(strict_types=1);

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
require_once 'custom/include/RadioCRM/RadioScheduleService.php';
require_once 'custom/include/RadioCRM/RadioUiIcons.php';

use RadioCRM\RadioStationConfigService;
use RadioCRM\RadioScheduleService;
use RadioCRM\RadioUiIcons;

global $current_user, $db;

if (empty($current_user) || empty($current_user->id)) {
    header('Location: index.php?module=Users&action=Login');
    exit;
}

if (!$current_user->is_admin) {
    die('<div style="padding:40px; font-family:sans-serif; text-align:center;"><h2>Access Denied</h2><p>The Radio Station Setup Wizard requires Administrator privileges.</p><a href="index.php">Return to SuiteCRM</a></div>');
}

$isEmbedded = (!empty($_REQUEST['module']) && $_REQUEST['module'] === 'Administration');
$notice = '';
$noticeType = 'success';

$subAction = $_POST['subaction'] ?? ($_POST['wizard_action'] ?? ($_GET['subaction'] ?? ($_GET['wizard_action'] ?? '')));
if ($subAction === '') {
    if (isset($_GET['action']) && $_GET['action'] === 'export_json') {
        $subAction = 'export_json';
    }
    if (isset($_POST['action']) && in_array($_POST['action'], ['save_wizard', 'import_json'], true)) {
        $subAction = $_POST['action'];
    }
}

// -------------------------------------------------------------
// 1. Handle JSON Profile Export
// -------------------------------------------------------------
if ($subAction === 'export_json') {
    $json = RadioStationConfigService::exportProfileJson($db);
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="station_profile.json"');
    echo $json;
    exit;
}

// -------------------------------------------------------------
// 2. Handle JSON Profile Import
// -------------------------------------------------------------
if ($subAction === 'import_json') {
    if (!empty($_FILES['profile_json']['tmp_name']) && is_uploaded_file($_FILES['profile_json']['tmp_name'])) {
        $raw = (string) file_get_contents($_FILES['profile_json']['tmp_name']);
        if (RadioStationConfigService::importProfileJson($raw, $db)) {
            $notice = 'Station profile imported successfully. Branding, products, packages, and rate cards updated.';
            $noticeType = 'success';
        } else {
            $notice = 'ERROR: Invalid JSON profile file.';
            $noticeType = 'error';
        }
    }
}

// -------------------------------------------------------------
// 2b. Handle Reset Slots & Packages to Defaults
// -------------------------------------------------------------
if ($subAction === 'reset_defaults') {
    $currentCfg = RadioStationConfigService::getSettings($db);
    $currentCfg['slots'] = RadioStationConfigService::DEFAULT_SLOTS;
    $currentCfg['package_presets'] = RadioStationConfigService::DEFAULT_SETTINGS['package_presets'];
    $currentCfg['duration_multipliers'] = RadioStationConfigService::DEFAULT_SETTINGS['duration_multipliers'];
    if (RadioStationConfigService::saveSettings($currentCfg, $db)) {
        $notice = 'Show slots, rate card prices, and package presets have been reset to default rate card values.';
        $noticeType = 'success';
    }
}

// -------------------------------------------------------------
// 3. Handle Form Save
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($subAction === 'save_wizard')) {
    $settingsData = [
        'station_name' => trim((string) ($_POST['station_name'] ?? 'Community Radio FM')),
        'station_callsign' => trim((string) ($_POST['station_callsign'] ?? 'RADIO')),
        'station_frequency' => trim((string) ($_POST['station_frequency'] ?? '101.5 FM')),
        'station_tagline' => trim((string) ($_POST['station_tagline'] ?? '')),
        'primary_color' => RadioStationConfigService::normalizeHexColor((string) ($_POST['primary_color'] ?? '#5E2B83'), '#5E2B83'),
        'accent_color' => RadioStationConfigService::normalizeHexColor((string) ($_POST['accent_color'] ?? '#1B8FA3'), '#1B8FA3'),
        'public_base_url' => rtrim(trim((string) ($_POST['public_base_url'] ?? '')), '/'),
        'station_manager_name' => trim((string) ($_POST['station_manager_name'] ?? '')),
        'station_email' => trim((string) ($_POST['station_email'] ?? '')),
        'station_phone' => trim((string) ($_POST['station_phone'] ?? '')),
        'studio_address' => trim((string) ($_POST['studio_address'] ?? '')),
        'vat_number' => trim((string) ($_POST['vat_number'] ?? '')),
        'vat_rate' => (float) ($_POST['vat_rate'] ?? 15.0),
        'currency_symbol' => trim((string) ($_POST['currency_symbol'] ?? 'R')),
        'currency_iso' => strtoupper(trim((string) ($_POST['currency_iso'] ?? 'ZAR'))),
        'bank_name' => trim((string) ($_POST['bank_name'] ?? '')),
        'bank_account_name' => trim((string) ($_POST['bank_account_name'] ?? '')),
        'bank_account_number' => trim((string) ($_POST['bank_account_number'] ?? '')),
        'bank_branch_code' => trim((string) ($_POST['bank_branch_code'] ?? '')),
        'payment_terms_note' => trim((string) ($_POST['payment_terms_note'] ?? '')),
        'hourly_capacity' => max(1, (int) ($_POST['hourly_capacity'] ?? 20)),
        'max_ad_minutes_per_hour' => max(1.0, (float) ($_POST['max_ad_minutes_per_hour'] ?? 10.0)),
        'cart_range_start' => (int) ($_POST['cart_range_start'] ?? 2000),
        'cart_range_end' => (int) ($_POST['cart_range_end'] ?? 2999),
        'playout_log_dir' => trim((string) ($_POST['playout_log_dir'] ?? '/srv/myriad_reconciliation')),
        'export_dir' => trim((string) ($_POST['export_dir'] ?? '/srv/myriad_exports')),
        'station_configured' => true,
    ];

    // Handle logo upload if provided
    if (!empty($_FILES['station_logo']['tmp_name']) && is_uploaded_file($_FILES['station_logo']['tmp_name'])) {
        $err = null;
        $savedPath = RadioStationConfigService::handleLogoUpload($_FILES['station_logo'], $err);
        if ($savedPath !== null) {
            $settingsData['station_logo_url'] = $savedPath;
        } elseif ($err) {
            $notice = "Logo upload warning: {$err}. Other settings were saved.";
            $noticeType = 'warning';
        }
    } else {
        $existingLogo = trim((string) ($_POST['existing_logo_url'] ?? ''));
        if ($existingLogo !== '') {
            $settingsData['station_logo_url'] = $existingLogo;
        }
    }

    // Process show slot titles, product codes, hours, and rates
    if (isset($_POST['slots']) && is_array($_POST['slots'])) {
        $newSlots = [];
        foreach ($_POST['slots'] as $idx => $slotInput) {
            $title = trim((string) ($slotInput['title'] ?? ''));
            $partNumber = trim((string) ($slotInput['part_number'] ?? ''));
            $origPartNumber = trim((string) ($slotInput['orig_part_number'] ?? $partNumber));
            $hours = trim((string) ($slotInput['hours'] ?? ''));
            $rate = (float) ($slotInput['rate'] ?? 0.0);
            $weekendRate = isset($slotInput['weekend_rate']) && $slotInput['weekend_rate'] !== ''
                ? (float) $slotInput['weekend_rate']
                : $rate;
            $desc = trim((string) ($slotInput['description'] ?? ''));

            if ($title === '' && $partNumber === '') {
                continue;
            }

            // Standardize slot key from part number or index
            $slotKey = strtoupper(preg_replace('/[^a-zA-Z0-9_-]/', '-', $partNumber ?: (string) $idx));
            $newSlots[$slotKey] = [
                'part_number' => $partNumber ?: $slotKey,
                'orig_part_number' => $origPartNumber,
                'title' => $title ?: $slotKey,
                'hours' => $hours,
                'rate' => $rate,
                'weekend_rate' => $weekendRate,
                'description' => $desc,
            ];
        }
        if (!empty($newSlots)) {
            $settingsData['slots'] = $newSlots;
        }
    }

    // Process package presets
    if (isset($_POST['packages']) && is_array($_POST['packages'])) {
        $newPackages = [];
        foreach ($_POST['packages'] as $key => $pkgInput) {
            $name = trim((string) ($pkgInput['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $type = trim((string) ($pkgInput['type'] ?? 'weekly'));
            $spots = (int) ($pkgInput['total_spots'] ?? 0);
            $pkgRate = (float) ($pkgInput['rate'] ?? 0.0);
            $pkgDist = trim((string) ($pkgInput['distribution'] ?? 'prime_drive'));
            $pkgDesc = trim((string) ($pkgInput['description'] ?? ''));
            $pkgKey = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $key));

            $newPackages[$pkgKey] = [
                'key' => $pkgKey,
                'name' => $name,
                'type' => $type,
                'total_spots' => $spots,
                'rate' => $pkgRate,
                'distribution' => $pkgDist,
                'description' => $pkgDesc,
            ];
        }
        if (!empty($newPackages)) {
            $settingsData['package_presets'] = $newPackages;
        }
    }

    // Process duration multipliers
    if (isset($_POST['duration_multipliers']) && is_array($_POST['duration_multipliers']) && !empty($_POST['duration_multipliers'])) {
        $newMultipliers = [];
        foreach ($_POST['duration_multipliers'] as $durKey => $mVal) {
            $newMultipliers[$durKey] = (float) $mVal;
        }
        if (!empty($newMultipliers)) {
            $settingsData['duration_multipliers'] = $newMultipliers;
        }
    }

    // Process category discounts
    if (isset($_POST['categories']) && is_array($_POST['categories']) && !empty($_POST['categories'])) {
        $newCats = [];
        foreach ($_POST['categories'] as $catKey => $cInput) {
            $catName = trim((string) ($cInput['name'] ?? ''));
            if ($catName === '') {
                continue;
            }
            $newCats[$catKey] = [
                'name' => $catName,
                'discount' => (float) ($cInput['discount'] ?? 0.0),
            ];
        }
        if (!empty($newCats)) {
            $settingsData['category_discounts'] = $newCats;
        }
    }

    if (RadioStationConfigService::saveSettings($settingsData, $db)) {
        $notice = 'Station setup saved successfully. All branding, product codes, rate cards, packages, and PDF templates updated across the program.';
        $noticeType = 'success';
    } else {
        $notice = 'ERROR: Failed to save station settings to database.';
        $noticeType = 'error';
    }
}

// Fetch current active settings
$cfg = RadioStationConfigService::getSettings($db);
$slots = !empty($cfg['slots']) ? $cfg['slots'] : RadioStationConfigService::DEFAULT_SLOTS;
$packages = !empty($cfg['package_presets']) ? $cfg['package_presets'] : (RadioStationConfigService::DEFAULT_SETTINGS['package_presets'] ?? []);
$durationMultipliers = !empty($cfg['duration_multipliers']) ? $cfg['duration_multipliers'] : (RadioStationConfigService::DEFAULT_SETTINGS['duration_multipliers'] ?? []);
$categories = !empty($cfg['category_discounts']) ? $cfg['category_discounts'] : (RadioStationConfigService::DEFAULT_SETTINGS['category_discounts'] ?? []);

$stationName = htmlspecialchars((string) ($cfg['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$stationCallsign = htmlspecialchars((string) ($cfg['station_callsign'] ?? 'RADIO'), ENT_QUOTES);
$stationFreq = htmlspecialchars((string) ($cfg['station_frequency'] ?? '101.5 FM'), ENT_QUOTES);
$stationTagline = htmlspecialchars((string) ($cfg['station_tagline'] ?? ''), ENT_QUOTES);
$logoUrl = htmlspecialchars((string) ($cfg['station_logo_url'] ?? 'custom/include/RadioCRM/radio_station_logo.png'), ENT_QUOTES);
$palette = RadioStationConfigService::getThemePalette($db, $cfg);
$primaryColor = htmlspecialchars($palette['primary'], ENT_QUOTES);
$primaryDark = htmlspecialchars($palette['primary_dark'], ENT_QUOTES);
$accentColor = htmlspecialchars($palette['accent'], ENT_QUOTES);
$publicBaseUrl = htmlspecialchars((string) ($cfg['public_base_url'] ?? ''), ENT_QUOTES);
$managerName = htmlspecialchars((string) ($cfg['station_manager_name'] ?? ''), ENT_QUOTES);
$email = htmlspecialchars((string) ($cfg['station_email'] ?? ''), ENT_QUOTES);
$phone = htmlspecialchars((string) ($cfg['station_phone'] ?? ''), ENT_QUOTES);
$address = htmlspecialchars((string) ($cfg['studio_address'] ?? ''), ENT_QUOTES);
$vatNum = htmlspecialchars((string) ($cfg['vat_number'] ?? ''), ENT_QUOTES);
$vatRate = (float) ($cfg['vat_rate'] ?? 15.0);
$currencySymbol = htmlspecialchars((string) ($cfg['currency_symbol'] ?? 'R'), ENT_QUOTES);
$currencyIso = htmlspecialchars((string) ($cfg['currency_iso'] ?? 'ZAR'), ENT_QUOTES);
$bankName = htmlspecialchars((string) ($cfg['bank_name'] ?? ''), ENT_QUOTES);
$bankAccountName = htmlspecialchars((string) ($cfg['bank_account_name'] ?? ''), ENT_QUOTES);
$bankAccountNumber = htmlspecialchars((string) ($cfg['bank_account_number'] ?? ''), ENT_QUOTES);
$bankBranchCode = htmlspecialchars((string) ($cfg['bank_branch_code'] ?? ''), ENT_QUOTES);
$paymentTermsNote = htmlspecialchars((string) ($cfg['payment_terms_note'] ?? ''), ENT_QUOTES);
$hourlyCap = (int) ($cfg['hourly_capacity'] ?? 20);
$maxAdMin = (float) ($cfg['max_ad_minutes_per_hour'] ?? 10.0);
$cartStart = (int) ($cfg['cart_range_start'] ?? 2000);
$cartEnd = (int) ($cfg['cart_range_end'] ?? 2999);
$playoutDir = htmlspecialchars((string) ($cfg['playout_log_dir'] ?? '/srv/myriad_reconciliation'), ENT_QUOTES);
$exportDir = htmlspecialchars((string) ($cfg['export_dir'] ?? '/srv/myriad_exports'), ENT_QUOTES);

?>
<?php if (!$isEmbedded): ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Radio Station Setup & Rate Card Manager - SuiteCRM</title>
</head>
<body style="margin:0; padding:20px; background:#f4f6f8; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<?php endif; ?>

<div class="radio-wizard-root <?= $isEmbedded ? 'radio-wizard-embedded' : 'radio-wizard-standalone' ?>">
    <style>
    .radio-wizard-root {
        --radio-primary: <?= $primaryColor ?>;
        --radio-primary-dark: <?= $primaryDark ?>;
        --radio-accent: <?= $accentColor ?>;
        width: 100%;
        max-width: 100%;
        box-sizing: border-box;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
        color: #1e293b;
        line-height: 1.5;
        margin-bottom: 30px;
    }
    .radio-wizard-root * {
        box-sizing: border-box;
    }
    .radio-wizard-root .wizard-card {
        background: #ffffff;
        border: 1px solid #d0d7de;
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        overflow: hidden;
        margin-top: 10px;
    }
    .radio-wizard-root .wizard-banner {
        background: linear-gradient(135deg, var(--radio-primary) 0%, var(--radio-primary-dark) 100%);
        color: #ffffff;
        padding: 22px 28px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }
    .radio-wizard-root .wizard-banner h1 {
        margin: 0;
        font-size: 22px;
        font-weight: 700;
        color: #ffffff;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .radio-wizard-root .wizard-banner .subtitle {
        margin: 4px 0 0 0;
        font-size: 13px;
        opacity: 0.9;
        color: #f1f5f9;
    }
    .radio-wizard-root .btn-back {
        background: rgba(255,255,255,0.18);
        color: #ffffff;
        padding: 8px 16px;
        border-radius: 6px;
        text-decoration: none;
        font-weight: 600;
        font-size: 13px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        transition: background 0.15s ease;
    }
    .radio-wizard-root .btn-back:hover {
        background: rgba(255,255,255,0.3);
        color: #ffffff;
    }
    /* Tabs Navigation */
    .radio-wizard-root .wizard-tabs {
        display: flex;
        flex-wrap: wrap;
        background: #f8fafc;
        border-bottom: 2px solid #e2e8f0;
    }
    .radio-wizard-root .tab-btn {
        flex: 1 1 180px;
        padding: 13px 18px;
        text-align: center;
        background: none;
        border: none;
        border-bottom: 3px solid transparent;
        cursor: pointer;
        font-size: 13.5px;
        font-weight: 600;
        color: #64748b;
        transition: all 0.15s ease;
        white-space: nowrap;
    }
    .radio-wizard-root .tab-btn:hover:not(.active) {
        background: #f1f5f9;
        color: #1e293b;
    }
    .radio-wizard-root .tab-btn.active {
        color: var(--radio-primary);
        border-bottom-color: var(--radio-primary);
        background: #ffffff;
    }
    /* Wizard Body */
    .radio-wizard-root .wizard-content {
        padding: 28px 32px;
    }
    .radio-wizard-root .tab-panel {
        display: none;
    }
    .radio-wizard-root .tab-panel.active {
        display: block;
    }
    /* Alerts */
    .radio-wizard-root .notice-box {
        padding: 12px 18px;
        margin-bottom: 20px;
        border-radius: 6px;
        font-size: 14px;
        font-weight: 500;
    }
    .radio-wizard-root .notice-success {
        background: #ecfdf5;
        border-left: 4px solid #10b981;
        color: #065f46;
    }
    .radio-wizard-root .notice-error {
        background: #fef2f2;
        border-left: 4px solid #ef4444;
        color: #991b1b;
    }
    .radio-wizard-root .notice-warning {
        background: #fffbeb;
        border-left: 4px solid #f59e0b;
        color: #92400e;
    }
    /* Form Layouts */
    .radio-wizard-root .section-header {
        margin: 0 0 8px 0;
        font-size: 18px;
        font-weight: 700;
        color: var(--radio-primary);
    }
    .radio-wizard-root .section-desc {
        font-size: 13px;
        color: #64748b;
        margin: 0 0 20px 0;
    }
    .radio-wizard-root .grid-3 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
        gap: 16px;
        margin-bottom: 18px;
    }
    .radio-wizard-root .grid-2 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
        gap: 16px;
        margin-bottom: 18px;
    }
    .radio-wizard-root .form-group {
        display: flex;
        flex-direction: column;
    }
    .radio-wizard-root .form-group label {
        font-weight: 600;
        font-size: 12.5px;
        margin-bottom: 5px;
        color: #334155;
    }
    .radio-wizard-root .form-group input,
    .radio-wizard-root .form-group textarea,
    .radio-wizard-root .form-group select {
        padding: 8px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 13.5px;
        font-family: inherit;
        color: #1e293b;
        background: #ffffff;
    }
    .radio-wizard-root .form-group input:focus,
    .radio-wizard-root .form-group textarea:focus,
    .radio-wizard-root .form-group select:focus {
        outline: none;
        border-color: var(--radio-primary);
        box-shadow: 0 0 0 2px rgba(94, 43, 131, 0.15);
    }
    .radio-wizard-root .color-picker-row {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .radio-wizard-root .color-picker-row input[type="color"] {
        width: 44px;
        height: 38px;
        padding: 2px;
        border-radius: 6px;
        cursor: pointer;
    }
    .radio-wizard-root .color-picker-row input[type="text"] {
        flex: 1;
        font-family: monospace;
        font-weight: 600;
    }
    .radio-wizard-root .form-group .hint {
        font-size: 11.5px;
        color: #64748b;
        margin-top: 4px;
    }
    /* Logo Preview */
    .radio-wizard-root .logo-box {
        display: flex;
        align-items: center;
        gap: 20px;
        padding: 16px;
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        border-radius: 6px;
    }
    .radio-wizard-root .logo-preview {
        width: 80px;
        height: 80px;
        object-fit: contain;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
        padding: 4px;
    }
    /* Tables */
    .radio-wizard-root .table-container {
        overflow-x: auto;
        margin-top: 10px;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
    }
    .radio-wizard-root .data-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
        text-align: left;
    }
    .radio-wizard-root .data-table th {
        background: #f1f5f9;
        padding: 10px 12px;
        font-size: 11.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #475569;
        border-bottom: 2px solid #cbd5e1;
    }
    .radio-wizard-root .data-table td {
        padding: 8px 12px;
        border-bottom: 1px solid #e2e8f0;
        vertical-align: middle;
    }
    .radio-wizard-root .data-table tr:hover {
        background: #f8fafc;
    }
    .radio-wizard-root .data-table input,
    .radio-wizard-root .data-table select {
        padding: 6px 10px;
        border: 1px solid #cbd5e1;
        border-radius: 4px;
        font-size: 13px;
        font-family: inherit;
        background: #ffffff;
    }
    .radio-wizard-root .data-table input:focus,
    .radio-wizard-root .data-table select:focus {
        outline: none;
        border-color: var(--radio-primary);
    }
    /* Table Action Bar */
    .radio-wizard-root .table-actions-bar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 10px;
    }
    .radio-wizard-root .btn-add-row {
        background: #0969da;
        color: #ffffff;
        border: none;
        padding: 7px 14px;
        font-size: 13px;
        font-weight: 600;
        border-radius: 5px;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .radio-wizard-root .btn-add-row:hover {
        background: #0856b3;
    }
    .radio-wizard-root .btn-delete-row {
        background: #fff0f0;
        color: #cf222e;
        border: 1px solid #ffd0d0;
        padding: 4px 8px;
        border-radius: 4px;
        cursor: pointer;
        font-size: 12px;
        font-weight: 600;
    }
    .radio-wizard-root .btn-delete-row:hover {
        background: #cf222e;
        color: #ffffff;
    }
    /* Wizard Footer */
    .radio-wizard-root .wizard-footer {
        padding: 18px 32px;
        background: #f8fafc;
        border-top: 1px solid #e2e8f0;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px;
    }
    .radio-wizard-root .btn-save-main {
        background: var(--radio-primary);
        color: #ffffff;
        border: none;
        padding: 11px 26px;
        font-size: 14.5px;
        font-weight: 700;
        border-radius: 6px;
        cursor: pointer;
        box-shadow: 0 2px 4px rgba(15, 23, 42, 0.18);
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: opacity 0.15s ease;
    }
    .radio-wizard-root .btn-save-main:hover {
        opacity: 0.92;
    }
    .radio-wizard-root .btn-tool {
        background: #ffffff;
        color: #475569;
        border: 1px solid #cbd5e1;
        padding: 7px 14px;
        font-size: 13px;
        font-weight: 600;
        border-radius: 5px;
        cursor: pointer;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .radio-wizard-root .btn-tool:hover {
        background: #f1f5f9;
        color: #1e293b;
    }
    .radio-wizard-root .table-container {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        border-radius: 6px;
    }
    .radio-wizard-root .mobile-swipe-hint {
        display: none;
        font-size: 11.5px;
        color: #64748b;
        margin: 0 0 6px 0;
        font-weight: 600;
    }
    @media (max-width: 768px) {
        .radio-wizard-root .wizard-banner {
            padding: 16px;
            flex-direction: column;
            align-items: flex-start;
            gap: 10px;
        }
        .radio-wizard-root .wizard-banner h1 {
            font-size: 18px;
        }
        .radio-wizard-root .btn-back {
            width: 100%;
            justify-content: center;
        }
        .radio-wizard-root .wizard-tabs {
            flex-wrap: nowrap;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            scroll-snap-type: x proximity;
            gap: 6px;
            padding: 10px 12px;
            border-bottom: 1px solid #e2e8f0;
        }
        .radio-wizard-root .tab-btn {
            flex: 0 0 auto;
            padding: 9px 14px;
            font-size: 12.5px;
            border-radius: 999px;
            border: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            background: #ffffff;
            scroll-snap-align: center;
        }
        .radio-wizard-root .tab-btn.active {
            background: var(--radio-primary);
            color: #ffffff;
            border-color: var(--radio-primary);
            border-bottom-color: var(--radio-primary);
        }
        .radio-wizard-root .wizard-content {
            padding: 16px 14px;
        }
        .radio-wizard-root .grid-2,
        .radio-wizard-root .grid-3 {
            grid-template-columns: 1fr;
            gap: 12px;
        }
        .radio-wizard-root .table-actions-bar {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
        }
        .radio-wizard-root .mobile-swipe-hint {
            display: block;
        }
        .radio-wizard-root .data-table {
            min-width: 640px;
        }
        .radio-wizard-root .wizard-footer {
            padding: 14px;
            flex-direction: column;
            align-items: stretch;
        }
        .radio-wizard-root .wizard-footer > div {
            display: grid !important;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
            width: 100%;
        }
        .radio-wizard-root .wizard-footer .btn-tool {
            justify-content: center;
            text-align: center;
            padding: 9px 10px;
            font-size: 12px;
        }
        .radio-wizard-root .btn-save-main {
            width: 100%;
            justify-content: center;
            min-height: 44px;
            font-size: 14.5px;
        }
    }
    </style>

    <?php if ($isEmbedded): ?>
        <div style="margin-bottom: 12px; font-size: 12px; color: #64748b;">
            <a href="index.php?module=Administration&action=index" style="color: var(--radio-primary); font-weight: 600; text-decoration: none;">Administration</a>
            &nbsp;&gt;&nbsp;
            <span style="font-weight: 600; color: #1e293b;">Radio Station Setup & Rate Card Manager</span>
        </div>
    <?php endif; ?>

    <div class="wizard-card">
        <div class="wizard-banner">
            <div>
                <h1><?= RadioUiIcons::svg('radio', 20) ?> Radio Station Setup &amp; Rate Card Manager</h1>
                <p class="subtitle">Customize station branding, legal identity, show lineup, editable product codes, rate cards, and package presets.</p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <button type="button" class="btn-back" style="border:1px solid rgba(255,255,255,0.4); cursor:pointer;" onclick="openRadioPreviewModal()">
                    <?= RadioUiIcons::svg('eye', 15) ?> Preview Quote &amp; Rate Card
                </button>
                <a href="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_dashboard' : 'index.php?entryPoint=radio_station_dashboard' ?>" class="btn-back">
                    <?= RadioUiIcons::svg('chart', 15) ?> Revenue &amp; ICASA Dashboard
                </a>
                <a href="index.php?module=Administration&action=index" class="btn-back">← Back to Admin</a>
            </div>
        </div>

        <!-- Navigation Tabs -->
        <div class="wizard-tabs">
            <button type="button" class="tab-btn active" onclick="switchRadioTab('tab-branding')"><?= RadioUiIcons::svg('building', 14) ?> 1. Station Branding &amp; Legal</button>
            <button type="button" class="tab-btn" onclick="switchRadioTab('tab-slots')"><?= RadioUiIcons::svg('mic', 14) ?> 2. Show Schedule &amp; Rate Card Slots</button>
            <button type="button" class="tab-btn" onclick="switchRadioTab('tab-packages')"><?= RadioUiIcons::svg('package', 14) ?> 3. Package Deals &amp; Presets</button>
            <button type="button" class="tab-btn" onclick="switchRadioTab('tab-durations')"><?= RadioUiIcons::svg('clock', 14) ?> 4. Durations &amp; Categories</button>
            <button type="button" class="tab-btn" onclick="switchRadioTab('tab-playout')"><?= RadioUiIcons::svg('broadcast', 14) ?> 5. Traffic &amp; Playout Rules</button>
            <button type="button" class="tab-btn" onclick="switchRadioTab('tab-profile')"><?= RadioUiIcons::svg('sliders', 14) ?> 6. Backup &amp; JSON Profile</button>
        </div>

        <form method="POST" action="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_wizard' : 'index.php?entryPoint=radio_station_wizard' ?>" enctype="multipart/form-data" id="radioWizardForm">
            <?php if ($isEmbedded): ?>
                <input type="hidden" name="module" value="Administration">
                <input type="hidden" name="action" value="radio_station_wizard">
            <?php endif; ?>
            <input type="hidden" name="subaction" id="radioSubactionInput" value="save_wizard">
            <input type="hidden" name="existing_logo_url" value="<?= $logoUrl ?>">

            <div class="wizard-content">
                <?php if ($notice): ?>
                    <div class="notice-box notice-<?= $noticeType ?>">
                        <?= htmlspecialchars($notice, ENT_QUOTES) ?>
                    </div>
                <?php endif; ?>

                <!-- TAB 1: STATION BRANDING & LEGAL -->
                <div id="tab-branding" class="tab-panel active">
                    <h3 class="section-header">Station Identity & Legal Details</h3>
                    <p class="section-desc">These values automatically populate Quote headers, Broadcast Affidavits, Tax Invoices, and CRM branding.</p>

                    <div class="grid-3">
                        <div class="form-group">
                            <label for="station_name">Station Name *</label>
                            <input type="text" id="station_name" name="station_name" value="<?= $stationName ?>" required>
                            <span class="hint">e.g. Community Radio FM or Metro 93.6</span>
                        </div>
                        <div class="form-group">
                            <label for="station_callsign">Callsign Code</label>
                            <input type="text" id="station_callsign" name="station_callsign" value="<?= $stationCallsign ?>">
                            <span class="hint">Identifier prefix used for playout logs (e.g. RADIO)</span>
                        </div>
                        <div class="form-group">
                            <label for="station_frequency">On-Air Frequency</label>
                            <input type="text" id="station_frequency" name="station_frequency" value="<?= $stationFreq ?>">
                            <span class="hint">e.g. 101.5 FM</span>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom: 18px;">
                        <label for="station_tagline">Station Tagline / Slogan</label>
                        <input type="text" id="station_tagline" name="station_tagline" value="<?= $stationTagline ?>">
                        <span class="hint">Prints directly on Quotation & Invoice headers</span>
                    </div>

                    <div class="form-group" style="margin-bottom: 22px;">
                        <label>Station Logo</label>
                        <div class="logo-box">
                            <img id="radioLogoPreview" src="<?= $logoUrl ?>" alt="Station Logo" class="logo-preview" onerror="this.src='custom/include/RadioCRM/radio_station_logo.png'">
                            <div style="flex:1;">
                                <input type="file" id="station_logo" name="station_logo" accept="image/png,image/jpeg,image/svg+xml,image/webp" onchange="previewRadioLogo(this)">
                                <div class="hint" style="margin-top:6px;">Upload PNG or JPEG (Transparent PNG recommended). Automatically scales onto PDFs, Broadcast Affidavits, and Web Headers.</div>
                            </div>
                        </div>
                    </div>

                    <h4 style="margin: 20px 0 10px 0; color: #334155; border-bottom: 1px solid #e2e8f0; padding-bottom: 6px;">Contact & Authorised Signatory</h4>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="station_manager_name">Station Manager / Signatory</label>
                            <input type="text" id="station_manager_name" name="station_manager_name" value="<?= $managerName ?>">
                            <span class="hint">Appears on the Broadcast Affidavit certification sign-off block</span>
                        </div>
                        <div class="form-group">
                            <label for="station_email">Billing / Traffic Email</label>
                            <input type="email" id="station_email" name="station_email" value="<?= $email ?>">
                            <span class="hint">Main contact address for advertiser queries</span>
                        </div>
                    </div>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="station_phone">Studio / Office Phone</label>
                            <input type="text" id="station_phone" name="station_phone" value="<?= $phone ?>">
                        </div>
                        <div class="form-group">
                            <label for="studio_address">Studio Physical Address</label>
                            <textarea id="studio_address" name="studio_address" rows="2"><?= $address ?></textarea>
                        </div>
                    </div>

                    <div class="grid-3">
                        <div class="form-group">
                            <label for="primary_color">Primary Brand Color</label>
                            <div class="color-picker-row">
                                <input type="color" id="primary_color_picker" value="<?= $primaryColor ?>" oninput="document.getElementById('primary_color').value=this.value.toUpperCase()">
                                <input type="text" id="primary_color" name="primary_color" value="<?= $primaryColor ?>" pattern="^#[0-9A-Fa-f]{6}$" oninput="if(/^#[0-9A-Fa-f]{6}$/.test(this.value)){document.getElementById('primary_color_picker').value=this.value;}">
                            </div>
                            <span class="hint">Used for headers, buttons, Quote/Invoice PDFs, and Client Portal</span>
                        </div>
                        <div class="form-group">
                            <label for="accent_color">Accent Brand Color</label>
                            <div class="color-picker-row">
                                <input type="color" id="accent_color_picker" value="<?= $accentColor ?>" oninput="document.getElementById('accent_color').value=this.value.toUpperCase()">
                                <input type="text" id="accent_color" name="accent_color" value="<?= $accentColor ?>" pattern="^#[0-9A-Fa-f]{6}$" oninput="if(/^#[0-9A-Fa-f]{6}$/.test(this.value)){document.getElementById('accent_color_picker').value=this.value;}">
                            </div>
                            <span class="hint">Used for totals, highlights, badges, and secondary accents</span>
                        </div>
                        <div class="form-group">
                            <label for="public_base_url">Public CRM URL (Client Links)</label>
                            <input type="url" id="public_base_url" name="public_base_url" value="<?= $publicBaseUrl ?>" placeholder="https://crm.yourstation.com">
                            <span class="hint">Optional external URL used in Client Approval emails (defaults to site_url)</span>
                        </div>
                    </div>

                    <div class="grid-3">
                        <div class="form-group">
                            <label for="vat_number">Tax / VAT Registration Number</label>
                            <input type="text" id="vat_number" name="vat_number" value="<?= $vatNum ?>">
                        </div>
                        <div class="form-group">
                            <label for="currency_symbol">Currency Symbol &amp; ISO Code</label>
                            <div style="display:flex; gap:8px;">
                                <input type="text" id="currency_symbol" name="currency_symbol" value="<?= $currencySymbol ?>" style="width:70px;" title="Symbol (e.g. R, $)">
                                <input type="text" id="currency_iso" name="currency_iso" value="<?= $currencyIso ?>" style="flex:1; text-transform:uppercase;" placeholder="ZAR" title="ISO code (e.g. ZAR, USD, GBP)">
                            </div>
                            <span class="hint">e.g. R / ZAR, $ / USD, £ / GBP</span>
                        </div>
                        <div class="form-group">
                            <label for="vat_rate">Default VAT Rate (%)</label>
                            <input type="number" step="0.1" id="vat_rate" name="vat_rate" value="<?= $vatRate ?>">
                            <span class="hint">Applied automatically on Quotes &amp; Tax Invoices</span>
                        </div>
                    </div>

                    <h4 style="margin: 22px 0 10px 0; color: #334155; border-bottom: 1px solid #e2e8f0; padding-bottom: 6px;">Banking / EFT Payment Details (Optional — Prints on Tax Invoices)</h4>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="bank_name">Bank Name</label>
                            <input type="text" id="bank_name" name="bank_name" value="<?= $bankName ?>" placeholder="e.g. First National Bank">
                        </div>
                        <div class="form-group">
                            <label for="bank_account_name">Account Holder Name</label>
                            <input type="text" id="bank_account_name" name="bank_account_name" value="<?= $bankAccountName ?>" placeholder="e.g. Station Broadcasting (Pty) Ltd">
                        </div>
                    </div>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="bank_account_number">Account Number</label>
                            <input type="text" id="bank_account_number" name="bank_account_number" value="<?= $bankAccountNumber ?>" placeholder="e.g. 62000000000">
                        </div>
                        <div class="form-group">
                            <label for="bank_branch_code">Branch / Routing Code</label>
                            <input type="text" id="bank_branch_code" name="bank_branch_code" value="<?= $bankBranchCode ?>" placeholder="e.g. 250655">
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom: 12px;">
                        <label for="payment_terms_note">Custom Payment Terms Note</label>
                        <input type="text" id="payment_terms_note" name="payment_terms_note" value="<?= $paymentTermsNote ?>" placeholder="e.g. Proof of payment must be emailed to billing before campaign air date.">
                    </div>
                </div>

                <!-- TAB 2: SHOW SCHEDULE & RATE CARD SLOTS -->
                <div id="tab-slots" class="tab-panel">
                    <div class="table-actions-bar">
                        <div>
                            <h3 class="section-header" style="margin-bottom:2px;">Show Schedule & Rate Card Slots</h3>
                            <p class="section-desc" style="margin-bottom:0;">
                                Customize product codes, show titles, broadcast hours, and weekday vs weekend 30-second spot rates.
                                You can add additional slots or edit existing ones. Changes immediately synchronize into the <strong>Product Catalogue</strong> and <strong>Quotes</strong>.
                            </p>
                        </div>
                        <div style="display:flex; gap:8px;">
                            <button type="button" class="btn-tool" onclick="triggerResetDefaults()">
                                <?= RadioUiIcons::svg('refresh', 14) ?> Reset Slots &amp; Packages
                            </button>
                            <button type="button" class="btn-add-row" onclick="addSlotRow()">
                                + Add Show Slot
                            </button>
                        </div>
                    </div>

                    <div class="mobile-swipe-hint">← Swipe table horizontally to edit all slot columns →</div>
                    <div class="table-container">
                        <table class="data-table" id="slotsTable">
                            <thead>
                                <tr>
                                    <th width="14%">Product Code *</th>
                                    <th width="22%">Show Title *</th>
                                    <th width="14%">Hours</th>
                                    <th width="14%">Mon–Fri Rate (30s)</th>
                                    <th width="14%">Sat–Sun Rate (30s)</th>
                                    <th width="16%">Description</th>
                                    <th width="6%">Action</th>
                                </tr>
                            </thead>
                            <tbody id="slotsTableBody">
                                <?php $sIdx = 0; ?>
                                <?php foreach ($slots as $code => $slot): ?>
                                    <?php
                                        $sIdx++;
                                        $pn = htmlspecialchars((string) ($slot['part_number'] ?? $code), ENT_QUOTES);
                                        $title = htmlspecialchars((string) ($slot['title'] ?? ''), ENT_QUOTES);
                                        $hours = htmlspecialchars((string) ($slot['hours'] ?? ''), ENT_QUOTES);
                                        $rate = (float) ($slot['rate'] ?? 0.0);
                                        $wkndRate = (float) ($slot['weekend_rate'] ?? $rate);
                                        $desc = htmlspecialchars((string) ($slot['description'] ?? ''), ENT_QUOTES);
                                        $rowId = "slot_row_{$sIdx}";
                                    ?>
                                    <tr id="<?= $rowId ?>">
                                        <td>
                                            <input type="text" name="slots[<?= $code ?>][part_number]" value="<?= $pn ?>" style="width:100%; font-family:monospace; font-weight:600;" required>
                                            <input type="hidden" name="slots[<?= $code ?>][orig_part_number]" value="<?= $pn ?>">
                                        </td>
                                        <td>
                                            <input type="text" name="slots[<?= $code ?>][title]" value="<?= $title ?>" style="width:100%;" required>
                                        </td>
                                        <td>
                                            <input type="text" name="slots[<?= $code ?>][hours]" value="<?= $hours ?>" placeholder="06:00 - 09:00" style="width:100%;">
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:4px;">
                                                <span><?= $currencySymbol ?></span>
                                                <input type="number" step="0.01" name="slots[<?= $code ?>][rate]" value="<?= number_format($rate, 2, '.', '') ?>" style="width:100px; font-weight:600;" required>
                                            </div>
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:4px;">
                                                <span><?= $currencySymbol ?></span>
                                                <input type="number" step="0.01" name="slots[<?= $code ?>][weekend_rate]" value="<?= number_format($wkndRate, 2, '.', '') ?>" style="width:100px; font-weight:600;" required>
                                            </div>
                                        </td>
                                        <td>
                                            <input type="text" name="slots[<?= $code ?>][description]" value="<?= $desc ?>" style="width:100%;" placeholder="Slot description">
                                        </td>
                                        <td style="text-align:center;">
                                            <button type="button" class="btn-delete-row" title="Delete slot" onclick="deleteTableRow('<?= $rowId ?>')">&times;</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div style="margin-top:10px; font-size:12px; color:#64748b;">
                        <?= RadioUiIcons::svg('info', 14) ?> <em>Tip: 15-second spots calculate at 50%, 45-second spots at 150%, and 60-second spots at 200% of these base rates.</em>
                    </div>
                </div>

                <!-- TAB 3: PACKAGE PRESETS & DEALS -->
                <div id="tab-packages" class="tab-panel">
                    <div class="table-actions-bar">
                        <div>
                            <h3 class="section-header" style="margin-bottom:2px;">Commercial Package Presets & Custom Slot Distribution</h3>
                            <p class="section-desc" style="margin-bottom:0;">
                                Configure bulk package options (e.g. Options 1–4) and choose which daypart pattern each package auto-populates on the Weekly Schedule Grid.
                            </p>
                        </div>
                        <button type="button" class="btn-add-row" onclick="addPackageRow()">
                            + Add Package Preset
                        </button>
                    </div>

                    <div class="mobile-swipe-hint">← Swipe table horizontally to edit all package columns →</div>
                    <div class="table-container">
                        <table class="data-table" id="packagesTable">
                            <thead>
                                <tr>
                                    <th width="12%">Package Key</th>
                                    <th width="25%">Package Display Name *</th>
                                    <th width="11%">Cycle Type</th>
                                    <th width="10%">Total Spots</th>
                                    <th width="20%">Slot Distribution Pattern</th>
                                    <th width="14%">Package Rate (Excl. VAT) *</th>
                                    <th width="8%">Action</th>
                                </tr>
                            </thead>
                            <tbody id="packagesTableBody">
                                <?php $pIdx = 0; ?>
                                <?php foreach ($packages as $k => $pkg): ?>
                                    <?php
                                        $pIdx++;
                                        $keyEsc = htmlspecialchars((string) ($pkg['key'] ?? $k), ENT_QUOTES);
                                        $nameEsc = htmlspecialchars((string) ($pkg['name'] ?? ''), ENT_QUOTES);
                                        $type = (string) ($pkg['type'] ?? 'weekly');
                                        $spots = (int) ($pkg['total_spots'] ?? 0);
                                        $dist = (string) ($pkg['distribution'] ?? 'prime_drive');
                                        $pRate = (float) ($pkg['rate'] ?? 0.0);
                                        $pRowId = "pkg_row_{$pIdx}";
                                    ?>
                                    <tr id="<?= $pRowId ?>">
                                        <td>
                                            <code><?= $keyEsc ?></code>
                                            <input type="hidden" name="packages[<?= $keyEsc ?>][key]" value="<?= $keyEsc ?>">
                                        </td>
                                        <td>
                                            <input type="text" name="packages[<?= $keyEsc ?>][name]" value="<?= $nameEsc ?>" style="width:100%;" required>
                                        </td>
                                        <td>
                                            <select name="packages[<?= $keyEsc ?>][type]" style="width:100%;">
                                                <option value="weekly" <?= $type === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                                                <option value="monthly" <?= $type === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                                            </select>
                                        </td>
                                        <td>
                                            <input type="number" name="packages[<?= $keyEsc ?>][total_spots]" value="<?= $spots ?>" min="1" style="width:85px;">
                                        </td>
                                        <td>
                                            <select name="packages[<?= $keyEsc ?>][distribution]" style="width:100%;">
                                                <option value="prime_drive" <?= $dist === 'prime_drive' ? 'selected' : '' ?>>Prime Drive (Breakfast + Lunch + Drive)</option>
                                                <option value="breakfast_focus" <?= $dist === 'breakfast_focus' ? 'selected' : '' ?>>Morning Focus (Breakfast + Midmorning)</option>
                                                <option value="all_day" <?= $dist === 'all_day' ? 'selected' : '' ?>>All Day Mon–Fri (06:00–18:00)</option>
                                                <option value="weekend_included" <?= $dist === 'weekend_included' ? 'selected' : '' ?>>Full Week + Weekend Prime (Mon–Sun)</option>
                                            </select>
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:4px;">
                                                <span><?= $currencySymbol ?></span>
                                                <input type="number" step="0.01" name="packages[<?= $keyEsc ?>][rate]" value="<?= number_format($pRate, 2, '.', '') ?>" style="width:110px; font-weight:600;" required>
                                            </div>
                                        </td>
                                        <td style="text-align:center;">
                                            <button type="button" class="btn-delete-row" title="Delete package" onclick="deleteTableRow('<?= $pRowId ?>')">&times;</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- TAB 4: DURATIONS & CATEGORIES -->
                <div id="tab-durations" class="tab-panel">
                    <h3 class="section-header">Spot Durations & Advertiser Industry Categories</h3>
                    <p class="section-desc">Adjust duration price multipliers and configure industry categories with optional default discounts.</p>

                    <h4 style="color:#334155; margin-bottom:8px;">Spot Duration Multipliers (Base: 30 sec = 1.00)</h4>
                    <div class="grid-3" style="margin-bottom:24px;">
                        <?php foreach (['15 sec', '30 sec', '45 sec', '60 sec'] as $dur): ?>
                            <?php $val = (float) ($durationMultipliers[$dur] ?? RadioScheduleService::DURATION_MULTIPLIERS[$dur]); ?>
                            <div class="form-group">
                                <label><?= $dur ?> Multiplier</label>
                                <input type="number" step="0.05" name="duration_multipliers[<?= $dur ?>]" value="<?= number_format($val, 2, '.', '') ?>">
                                <span class="hint"><?= round($val * 100) ?>% of standard 30s base rate</span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <h4 style="color:#334155; margin-bottom:8px;">Advertiser Categories & Discounts</h4>
                    <div class="table-container">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th width="25%">Category Key</th>
                                    <th width="45%">Display Name</th>
                                    <th width="30%">Default Discount (%)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($categories as $catKey => $catInfo): ?>
                                    <tr>
                                        <td><code><?= htmlspecialchars((string) $catKey, ENT_QUOTES) ?></code></td>
                                        <td>
                                            <input type="text" name="categories[<?= $catKey ?>][name]" value="<?= htmlspecialchars((string) ($catInfo['name'] ?? ''), ENT_QUOTES) ?>" style="width:100%;">
                                        </td>
                                        <td>
                                            <input type="number" step="0.5" min="0" max="100" name="categories[<?= $catKey ?>][discount]" value="<?= (float) ($catInfo['discount'] ?? 0.0) ?>" style="width:100px;"> %
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- TAB 5: TRAFFIC & PLAYOUT -->
                <div id="tab-playout" class="tab-panel">
                    <h3 class="section-header">Traffic Capacity & Automation Playout Rules</h3>
                    <p class="section-desc">Enforce broadcast limits (ICASA standards) and manage Myriad automation cart allocation blocks.</p>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="hourly_capacity">Max Commercial Spots per Hour</label>
                            <input type="number" id="hourly_capacity" name="hourly_capacity" value="<?= $hourlyCap ?>" min="1" max="60">
                            <span class="hint">Standard 20 spots. Triggers visual overbooking alerts in schedule booking grids.</span>
                        </div>
                        <div class="form-group">
                            <label for="max_ad_minutes_per_hour">Max Commercial Minutes per Broadcast Hour</label>
                            <input type="number" step="0.5" id="max_ad_minutes_per_hour" name="max_ad_minutes_per_hour" value="<?= $maxAdMin ?>">
                            <span class="hint">ICASA compliance: 10.0 minutes/hour for community radio stations.</span>
                        </div>
                    </div>

                    <div class="grid-2">
                        <div class="form-group">
                            <label for="cart_range_start">Myriad Cart Allocation Range Start</label>
                            <input type="number" id="cart_range_start" name="cart_range_start" value="<?= $cartStart ?>">
                            <span class="hint">Default: 2000 (standard commercial audio cart block)</span>
                        </div>
                        <div class="form-group">
                            <label for="cart_range_end">Myriad Cart Allocation Range End</label>
                            <input type="number" id="cart_range_end" name="cart_range_end" value="<?= $cartEnd ?>">
                            <span class="hint">Default: 2999</span>
                        </div>
                    </div>

                    <div class="grid-2" style="margin-top:10px;">
                        <div class="form-group">
                            <label for="playout_log_dir">Myriad As-Run Playout Log Folder</label>
                            <input type="text" id="playout_log_dir" name="playout_log_dir" value="<?= $playoutDir ?>">
                            <span class="hint">Path where playout logs are monitored for broadcast reconciliation</span>
                        </div>
                        <div class="form-group">
                            <label for="export_dir">Traffic Log Export Destination Folder</label>
                            <input type="text" id="export_dir" name="export_dir" value="<?= $exportDir ?>">
                            <span class="hint">Path where exported daily .log files and CSV schedule matrices are saved</span>
                        </div>
                    </div>
                </div>

                <!-- TAB 6: BACKUP & JSON PROFILE -->
                <div id="tab-profile" class="tab-panel">
                    <h3 class="section-header">Station Profile Backup & Migration</h3>
                    <p class="section-desc">Export your station's complete configuration, branding, catalogue, and rules to JSON, or restore from a previously exported profile.</p>

                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:20px; max-width:650px;">
                        <h4 style="margin-top:0; color:#334155;">Export Configuration</h4>
                        <p style="font-size:13px; color:#64748b;">Download an authoritative JSON snapshot containing all show dayparts, rate card prices, packages, and station information.</p>
                        <a href="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_wizard&subaction=export_json' : 'index.php?entryPoint=radio_station_wizard&subaction=export_json' ?>" class="btn-tool" style="font-size:13.5px; padding:9px 18px;">
                            <?= RadioUiIcons::svg('download', 14) ?> Export Station Profile (JSON)
                        </a>

                        <hr style="margin:20px 0; border:0; border-top:1px solid #e2e8f0;">

                        <h4 style="color:#334155; margin-bottom:8px;">Import Configuration</h4>
                        <p style="font-size:13px; color:#64748b;">Upload a station profile JSON file to provision or restore all settings in a single action.</p>
                        <button type="button" class="btn-tool" onclick="document.getElementById('radioImportFileInput').click()" style="font-size:13.5px; padding:9px 18px;">
                            <?= RadioUiIcons::svg('upload', 14) ?> Import Station Profile (JSON)
                        </button>

                        <hr style="margin:20px 0; border:0; border-top:1px solid #e2e8f0;">

                        <h4 style="color:#334155; margin-bottom:8px;">Restore Rate Card Slots & Packages to Default</h4>
                        <p style="font-size:13px; color:#64748b;">Reset show slots, weekday/weekend rates, and package options to standard rate card defaults while preserving your station's branding.</p>
                        <button type="button" class="btn-tool" onclick="triggerResetDefaults()" style="font-size:13.5px; padding:9px 18px; border-color:#f59e0b; color:#92400e; background:#fffbeb;">
                            <?= RadioUiIcons::svg('refresh', 14) ?> Reset Slots &amp; Packages to Defaults
                        </button>
                    </div>
                </div>
            </div>

            <!-- Wizard Footer Action Bar -->
            <div class="wizard-footer">
                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <a href="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_wizard&subaction=export_json' : 'index.php?entryPoint=radio_station_wizard&subaction=export_json' ?>" class="btn-tool" title="Export profile JSON">
                        <?= RadioUiIcons::svg('download', 14) ?> Export JSON
                    </a>
                    <button type="button" class="btn-tool" onclick="document.getElementById('radioImportFileInput').click()">
                        <?= RadioUiIcons::svg('upload', 14) ?> Import JSON
                    </button>
                    <button type="button" class="btn-tool" onclick="openRadioPreviewModal()">
                        <?= RadioUiIcons::svg('eye', 14) ?> Live Quote &amp; Rate Card Preview
                    </button>
                    <button type="button" class="btn-tool" onclick="triggerResetDefaults()">
                        <?= RadioUiIcons::svg('refresh', 14) ?> Reset Slots &amp; Packages
                    </button>
                </div>
                <button type="submit" class="btn-save-main">
                    <?= RadioUiIcons::svg('save', 15) ?> Save &amp; Apply Station Configuration
                </button>
            </div>
        </form>

        <!-- Hidden form for JSON profile upload -->
        <form method="POST" action="<?= $isEmbedded ? 'index.php?module=Administration&action=radio_station_wizard' : 'index.php?entryPoint=radio_station_wizard' ?>" enctype="multipart/form-data" id="radioImportForm" style="display:none;">
            <?php if ($isEmbedded): ?>
                <input type="hidden" name="module" value="Administration">
                <input type="hidden" name="action" value="radio_station_wizard">
            <?php endif; ?>
            <input type="hidden" name="subaction" value="import_json">
            <input type="file" id="radioImportFileInput" name="profile_json" accept=".json,application/json" onchange="document.getElementById('radioImportForm').submit()">
        </form>

        <!-- Live Quote Header & Rate Card Preview Modal -->
        <div id="radioPreviewModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:99999; align-items:center; justify-content:center; padding:24px;">
            <div style="background:#fff; width:100%; max-width:860px; max-height:90vh; overflow-y:auto; border-radius:10px; box-shadow:0 20px 45px rgba(0,0,0,0.3); border:1px solid #cbd5e1;">
                <div style="background:#5E2B83; color:#fff; padding:14px 22px; display:flex; justify-content:space-between; align-items:center;">
                    <strong style="font-size:16px;"><?= RadioUiIcons::svg('eye', 16) ?> Live Quote Header &amp; Rate Card Preview</strong>
                    <button type="button" onclick="document.getElementById('radioPreviewModal').style.display='none'" style="background:rgba(255,255,255,0.2); border:none; color:#fff; padding:4px 12px; border-radius:4px; cursor:pointer; font-weight:700;">&times; Close</button>
                </div>
                <div style="padding:24px;" id="radioPreviewModalContent">
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function switchRadioTab(tabId) {
    document.querySelectorAll('.radio-wizard-root .tab-panel').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.radio-wizard-root .tab-btn').forEach(el => el.classList.remove('active'));
    
    const targetPanel = document.getElementById(tabId);
    if (targetPanel) {
        targetPanel.classList.add('active');
    }
    
    const clickedBtn = Array.from(document.querySelectorAll('.radio-wizard-root .tab-btn')).find(b => {
        const oc = b.getAttribute('onclick') || '';
        return oc.indexOf(tabId) !== -1;
    });
    if (clickedBtn) {
        clickedBtn.classList.add('active');
        if (typeof clickedBtn.scrollIntoView === 'function') {
            clickedBtn.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
        }
    }
}

function previewRadioLogo(input) {
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            const preview = document.getElementById('radioLogoPreview');
            if (preview) {
                preview.src = e.target.result;
            }
        };
        reader.readAsDataURL(input.files[0]);
    }
}

function deleteTableRow(rowId) {
    if (confirm('Are you sure you want to remove this item?')) {
        const row = document.getElementById(rowId);
        if (row) {
            row.remove();
        }
    }
}

function triggerResetDefaults() {
    if (confirm('Reset all Show Slots, Weekday/Weekend Rates, and Commercial Packages to standard Rate Card defaults? Your station branding and contact details will be preserved.')) {
        const subInput = document.getElementById('radioSubactionInput');
        if (subInput) {
            subInput.value = 'reset_defaults';
            document.getElementById('radioWizardForm').submit();
        }
    }
}

function openRadioPreviewModal() {
    const modal = document.getElementById('radioPreviewModal');
    const body = document.getElementById('radioPreviewModalContent');
    if (!modal || !body) return;

    const stName = (document.getElementById('station_name') || {}).value || 'Radio Station';
    const stFreq = (document.getElementById('station_frequency') || {}).value || '';
    const stTag = (document.getElementById('station_tagline') || {}).value || '';
    const stPhone = (document.getElementById('station_phone') || {}).value || '';
    const stEmail = (document.getElementById('station_email') || {}).value || '';
    const stVat = (document.getElementById('vat_number') || {}).value || '';
    const curr = (document.getElementById('currency_symbol') || {}).value || 'R';
    const logoSrc = (document.getElementById('radioLogoPreview') || {}).src || '';

    let slotsRowsHtml = '';
    document.querySelectorAll('#slotsTableBody tr').forEach(tr => {
        const inputs = tr.querySelectorAll('input');
        if (inputs.length >= 6) {
            const code = inputs[0].value;
            const title = inputs[2].value;
            const hrs = inputs[3].value;
            const wkRate = parseFloat(inputs[4].value || 0).toFixed(2);
            const wkndRate = parseFloat(inputs[5].value || 0).toFixed(2);
            slotsRowsHtml += `<tr>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-family:monospace; font-weight:700;">${code}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-weight:600;">${title}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; color:#64748b;">${hrs}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-weight:700; color:#1e293b;">${curr}${wkRate}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-weight:700; color:#5E2B83;">${curr}${wkndRate}</td>
            </tr>`;
        }
    });

    let pkgRowsHtml = '';
    document.querySelectorAll('#packagesTableBody tr').forEach(tr => {
        const textInp = tr.querySelector('input[type="text"]');
        const numInps = tr.querySelectorAll('input[type="number"]');
        const selects = tr.querySelectorAll('select');
        if (textInp && numInps.length >= 2) {
            const name = textInp.value;
            const spots = numInps[0].value;
            const rate = parseFloat(numInps[1].value || 0).toFixed(2);
            const cycle = selects[0] ? selects[0].value : 'weekly';
            const distLabel = selects[1] && selects[1].selectedOptions[0] ? selects[1].selectedOptions[0].text : '';
            pkgRowsHtml += `<tr>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-weight:600;">${name}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; text-transform:capitalize;">${cycle} (${spots} spots)</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-size:12px; color:#475569;">${distLabel}</td>
                <td style="padding:6px 10px; border-bottom:1px solid #e2e8f0; font-weight:700; color:#065f46;">${curr}${rate}</td>
            </tr>`;
        }
    });

    body.innerHTML = `
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:3px solid #5E2B83; padding-bottom:16px; margin-bottom:18px;">
            <div style="display:flex; align-items:center; gap:16px;">
                <img src="${logoSrc}" style="height:64px; width:64px; object-fit:contain; border:1px solid #e2e8f0; border-radius:6px; padding:4px;">
                <div>
                    <h2 style="margin:0; color:#5E2B83; font-size:20px;">${stName} ${stFreq ? '(' + stFreq + ')' : ''}</h2>
                    <div style="font-size:13px; color:#475569; font-style:italic;">${stTag}</div>
                </div>
            </div>
            <div style="text-align:right; font-size:12px; color:#475569;">
                <div><strong>Email:</strong> ${stEmail}</div>
                <div><strong>Phone:</strong> ${stPhone}</div>
                <div><strong>VAT Reg:</strong> ${stVat}</div>
            </div>
        </div>
        <h4 style="margin:0 0 8px 0; color:#1e293b;">Active Rate Card Show Slots (30-Second Spot Rates Excl. VAT)</h4>
        <table style="width:100%; border-collapse:collapse; font-size:12.5px; margin-bottom:18px;">
            <thead>
                <tr style="background:#f1f5f9; text-align:left;">
                    <th style="padding:8px 10px;">Code</th>
                    <th style="padding:8px 10px;">Show Title</th>
                    <th style="padding:8px 10px;">Hours</th>
                    <th style="padding:8px 10px;">Mon–Fri (30s)</th>
                    <th style="padding:8px 10px;">Sat–Sun (30s)</th>
                </tr>
            </thead>
            <tbody>${slotsRowsHtml}</tbody>
        </table>
        <h4 style="margin:0 0 8px 0; color:#1e293b;">Active Commercial Package Presets</h4>
        <table style="width:100%; border-collapse:collapse; font-size:12.5px;">
            <thead>
                <tr style="background:#f1f5f9; text-align:left;">
                    <th style="padding:8px 10px;">Package Name</th>
                    <th style="padding:8px 10px;">Cycle & Spots</th>
                    <th style="padding:8px 10px;">Auto-Fill Slot Pattern</th>
                    <th style="padding:8px 10px;">Rate (Excl. VAT)</th>
                </tr>
            </thead>
            <tbody>${pkgRowsHtml}</tbody>
        </table>
    `;
    modal.style.display = 'flex';
}

var nextSlotIndex = <?= count($slots) + 10 ?>;
function addSlotRow() {
    nextSlotIndex++;
    const rowId = 'slot_row_new_' + nextSlotIndex;
    const key = 'SLOT_' + nextSlotIndex;
    const tbody = document.getElementById('slotsTableBody');
    if (!tbody) return;

    const tr = document.createElement('tr');
    tr.id = rowId;
    tr.innerHTML = `
        <td>
            <input type="text" name="slots[${key}][part_number]" value="SLOT-${nextSlotIndex}" style="width:100%; font-family:monospace; font-weight:600;" required>
            <input type="hidden" name="slots[${key}][orig_part_number]" value="">
        </td>
        <td>
            <input type="text" name="slots[${key}][title]" value="New Show Slot ${nextSlotIndex}" style="width:100%;" required>
        </td>
        <td>
            <input type="text" name="slots[${key}][hours]" value="" placeholder="10:00 - 14:00" style="width:100%;">
        </td>
        <td>
            <div style="display:flex; align-items:center; gap:4px;">
                <span><?= $currencySymbol ?></span>
                <input type="number" step="0.01" name="slots[${key}][rate]" value="350.00" style="width:100px; font-weight:600;" required>
            </div>
        </td>
        <td>
            <div style="display:flex; align-items:center; gap:4px;">
                <span><?= $currencySymbol ?></span>
                <input type="number" step="0.01" name="slots[${key}][weekend_rate]" value="300.00" style="width:100px; font-weight:600;" required>
            </div>
        </td>
        <td>
            <input type="text" name="slots[${key}][description]" value="" style="width:100%;" placeholder="Slot description">
        </td>
        <td style="text-align:center;">
            <button type="button" class="btn-delete-row" title="Delete slot" onclick="deleteTableRow('${rowId}')">&times;</button>
        </td>
    `;
    tbody.appendChild(tr);
}

var nextPkgIndex = <?= count($packages) + 10 ?>;
function addPackageRow() {
    nextPkgIndex++;
    const rowId = 'pkg_row_new_' + nextPkgIndex;
    const key = 'option_' + nextPkgIndex;
    const tbody = document.getElementById('packagesTableBody');
    if (!tbody) return;

    const tr = document.createElement('tr');
    tr.id = rowId;
    tr.innerHTML = `
        <td>
            <code>${key}</code>
            <input type="hidden" name="packages[${key}][key]" value="${key}">
        </td>
        <td>
            <input type="text" name="packages[${key}][name]" value="Option ${nextPkgIndex}: Custom Package Deal" style="width:100%;" required>
        </td>
        <td>
            <select name="packages[${key}][type]" style="width:100%;">
                <option value="weekly">Weekly</option>
                <option value="monthly">Monthly</option>
            </select>
        </td>
        <td>
            <input type="number" name="packages[${key}][total_spots]" value="50" min="1" style="width:85px;">
        </td>
        <td>
            <select name="packages[${key}][distribution]" style="width:100%;">
                <option value="prime_drive">Prime Drive (Breakfast + Lunch + Drive)</option>
                <option value="breakfast_focus">Morning Focus (Breakfast + Midmorning)</option>
                <option value="all_day">All Day Mon–Fri (06:00–18:00)</option>
                <option value="weekend_included">Full Week + Weekend Prime (Mon–Sun)</option>
            </select>
        </td>
        <td>
            <div style="display:flex; align-items:center; gap:4px;">
                <span><?= $currencySymbol ?></span>
                <input type="number" step="0.01" name="packages[${key}][rate]" value="5999.00" style="width:110px; font-weight:600;" required>
            </div>
        </td>
        <td style="text-align:center;">
            <button type="button" class="btn-delete-row" title="Delete package" onclick="deleteTableRow('${rowId}')">&times;</button>
        </td>
    `;
    tbody.appendChild(tr);
}
</script>

<?php if (!$isEmbedded): ?>
</body>
</html>
<?php endif; ?>
