<?php

declare(strict_types=1);

/**
 * Migration 008: Seed the branded "Standard Radio Tax Invoice PDF" template (AOS_Invoices)
 * and the "Monthly Sales by Rep (Invoices)" report + bar chart (AOR_Reports).
 *
 * Idempotent and 100% white-label: reads station branding dynamically from RadioStationConfigService.
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

$appRoot = '/var/www/html';
$legacyDir = $appRoot . '/public/legacy';
require_once $appRoot . '/vendor/autoload.php';

chdir($legacyDir);
if (!defined('sugarEntry')) {
    define('sugarEntry', true);
}
require_once 'include/entryPoint.php';
require_once 'custom/include/RadioCRM/RadioStationConfigService.php';

use RadioCRM\RadioStationConfigService;

global $db, $current_user, $sugar_config;
if (!isset($db) || !is_object($db)) {
    require_once 'include/database/DBManagerFactory.php';
    $db = DBManagerFactory::getInstance();
    $GLOBALS['db'] = $db;
}
$current_user = BeanFactory::getBean('Users', '1');

echo "[Migration 008] Ensuring Standard Radio Tax Invoice PDF template and Monthly Sales by Rep report exist...\n";

// -----------------------------------------------------------------------------
// 1. Standard Radio Tax Invoice PDF Template (AOS_Invoices)
// -----------------------------------------------------------------------------
$stationSettings = class_exists('RadioCRM\RadioStationConfigService')
    ? RadioStationConfigService::getSettings($db)
    : [];

$invParts = RadioStationConfigService::buildInvoicePdfParts($stationSettings, $legacyDir);
$headerHtml = $invParts['header'];
$bodyHtml = $invParts['body'];
$footerHtml = $invParts['footer'];

$now = gmdate('Y-m-d H:i:s');
$defaultInvoiceTplId = 'e5a8c210-7b3d-4f19-9a4e-82c1d6b0f911';
$existingTplId = $db->getOne(
    "SELECT id FROM aos_pdf_templates
     WHERE (id = '{$defaultInvoiceTplId}' OR name = 'Standard Radio Tax Invoice PDF')
       AND deleted = 0
     LIMIT 1"
);

if ($existingTplId) {
    $db->query(sprintf(
        "UPDATE aos_pdf_templates
         SET name = 'Standard Radio Tax Invoice PDF',
             type = 'AOS_Invoices',
             active = 1,
             description = '%s',
             pdfheader = '%s',
             pdffooter = '%s',
             margin_left = 15, margin_right = 15, margin_top = 38, margin_bottom = 20,
             margin_header = 8, margin_footer = 8,
             page_size = 'A4', orientation = 'Portrait',
             date_modified = '%s'
         WHERE id = '%s'",
        $db->quote(htmlspecialchars($bodyHtml)),
        $db->quote(htmlspecialchars($headerHtml)),
        $db->quote(htmlspecialchars($footerHtml)),
        $now,
        $db->quote($existingTplId)
    ), false);
    echo "  = Updated Standard Radio Tax Invoice PDF template (id {$existingTplId}).\n";
} else {
    $db->query(sprintf(
        "INSERT INTO aos_pdf_templates (
            id, name, date_entered, date_modified, modified_user_id, created_by,
            description, deleted, assigned_user_id, active, type,
            pdfheader, pdffooter, margin_left, margin_right, margin_top, margin_bottom,
            margin_header, margin_footer, page_size, orientation
        ) VALUES (
            '%s', 'Standard Radio Tax Invoice PDF', '%s', '%s', '1', '1',
            '%s', 0, '1', 1, 'AOS_Invoices',
            '%s', '%s', 15, 15, 38, 20,
            8, 8, 'A4', 'Portrait'
        )",
        $defaultInvoiceTplId,
        $now,
        $now,
        $db->quote(htmlspecialchars($bodyHtml)),
        $db->quote(htmlspecialchars($headerHtml)),
        $db->quote(htmlspecialchars($footerHtml))
    ), false);
    echo "  + Created Standard Radio Tax Invoice PDF template (id {$defaultInvoiceTplId}).\n";
}

// -----------------------------------------------------------------------------
// 2. Monthly Sales by Rep (Invoices) Report + Bar Chart (AOR_Reports)
// -----------------------------------------------------------------------------
$reportName = 'Monthly Sales by Rep (Invoices)';
$existingReportId = $db->getOne(
    "SELECT id FROM aor_reports WHERE name = '" . $db->quote($reportName) . "' AND deleted = 0 LIMIT 1"
);

if ($existingReportId) {
    echo "  = Report '{$reportName}' already exists (id {$existingReportId}); preserving existing configuration.\n";
} else {
    $report = BeanFactory::newBean('AOR_Reports');
    $report->name = $reportName;
    $report->report_module = 'AOS_Invoices';
    $report->description = 'Tracks total invoiced sales (incl. and excl. VAT) and invoice count per sales rep for the selected period (defaults to This Month).';
    $report->assigned_user_id = '1';
    $report->graphs_per_row = 1;

    $_POST = [
        'aor_fields_group_display' => [],
        'aor_fields_field_order' => [0, 1, 2, 3],
        'aor_fields_field' => ['assigned_user_name', 'total_amount', 'subtotal_amount', 'number'],
        'aor_fields_deleted' => [0, 0, 0, 0],
        'aor_fields_module_path' => ['AOS_Invoices', 'AOS_Invoices', 'AOS_Invoices', 'AOS_Invoices'],
        'aor_fields_display' => [1, 1, 1, 1],
        'aor_fields_link' => [0, 0, 0, 0],
        'aor_fields_label' => ['Sales Rep', 'Total Sales (Incl. VAT)', 'Subtotal (Excl. VAT)', 'Invoice Count'],
        'aor_fields_field_function' => ['', 'SUM', 'SUM', 'COUNT'],
        'aor_fields_sort_by' => ['', 'DESC', '', ''],
        'aor_fields_sort_order' => ['', '0', '', ''],
        'aor_fields_format' => ['', '', '', ''],
        'aor_fields_total' => ['', 'SUM', 'SUM', 'SUM'],
        'aor_fields_group_by' => [1, 0, 0, 0],
        'aor_fields_group_order' => ['0', '', '', ''],

        'aor_conditions_field' => ['invoice_date'],
        'aor_conditions_deleted' => [0],
        'aor_conditions_module_path' => ['AOS_Invoices'],
        'aor_conditions_logic_op' => [''],
        'aor_conditions_operator' => ['Equal_To'],
        'aor_conditions_value_type' => ['Period'],
        'aor_conditions_value' => ['this_month'],
        'aor_conditions_parameter' => [1],
    ];
    $_REQUEST['report_module'] = 'AOS_Invoices';

    $reportId = (string) $report->save();

    $chart = BeanFactory::newBean('AOR_Charts');
    $chart->aor_report_id = $reportId;
    $chart->name = 'Monthly Sales by Rep';
    $chart->type = 'bar';
    $chart->x_field = 0;
    $chart->y_field = 1;
    $chart->save();

    echo "  + Created '{$reportName}' report with bar chart (id {$reportId}).\n";
}

echo "[Migration 008] Complete.\n";
