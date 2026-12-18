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

$stationName = htmlspecialchars((string) ($stationSettings['station_name'] ?? 'Community Radio FM'), ENT_QUOTES);
$stationTagline = htmlspecialchars((string) ($stationSettings['station_tagline'] ?? 'The Voice of the Community'), ENT_QUOTES);
$studioAddress = htmlspecialchars((string) ($stationSettings['studio_address'] ?? ''), ENT_QUOTES);
$stationPhone = htmlspecialchars((string) ($stationSettings['station_phone'] ?? ''), ENT_QUOTES);
$stationEmail = htmlspecialchars((string) ($stationSettings['station_email'] ?? ''), ENT_QUOTES);
$vatNumber = htmlspecialchars((string) ($stationSettings['vat_number'] ?? ''), ENT_QUOTES);
$vatRate = htmlspecialchars((string) ($stationSettings['vat_rate'] ?? '15'), ENT_QUOTES);

$customLogoUrl = (string) ($stationSettings['station_logo_url'] ?? '');
$siteUrl = rtrim((string) ($sugar_config['site_url'] ?? ''), '/');
if (!empty($customLogoUrl) && file_exists($legacyDir . '/' . ltrim($customLogoUrl, '/'))) {
    $logo = $siteUrl . '/legacy/' . ltrim($customLogoUrl, '/');
} else {
    $logo = $siteUrl . '/legacy/custom/include/RadioCRM/radio_station_logo.png';
}

$purple = '#6B2C91';
$teal = '#1A8CA3';
$grey = '#5F6B78';
$light = '#F3EEF7';

$contactParts = array_filter([
    $stationPhone,
    $stationEmail,
    $vatNumber !== '' ? "VAT No: {$vatNumber}" : '',
]);
$contactLine = implode(' | ', $contactParts);

$headerHtml = <<<HTML
<table width="100%" cellpadding="2" cellspacing="0">
<tr>
<td width="16%"><img src="{$logo}" width="62" height="62" /></td>
<td width="50%"><font size="15" color="{$purple}"><b>{$stationName}</b></font><br /><font size="8" color="{$grey}">{$stationTagline}</font><br /><font size="7" color="{$grey}">{$studioAddress}</font></td>
<td width="34%" align="right"><font size="19" color="{$teal}"><b>TAX INVOICE</b></font><br /><font size="8" color="{$grey}">{$contactLine}</font></td>
</tr>
</table>
<hr />
HTML;

$bodyHtml = <<<HTML
<table width="100%" cellpadding="6" cellspacing="0">
<tr>
<td width="48%" bgcolor="{$light}"><font size="10" color="{$purple}"><b>BILL TO</b></font><br /><font size="9"><b>\$aos_invoices_billing_account</b><br />Attn: \$aos_invoices_billing_contact<br />\$aos_invoices_billing_address_street<br />\$aos_invoices_billing_address_city \$aos_invoices_billing_address_postalcode</font></td>
<td width="4%"> </td>
<td width="48%" bgcolor="{$light}"><font size="10" color="{$purple}"><b>INVOICE DETAILS</b></font><br /><font size="9"><b>Invoice No:</b> #\$aos_invoices_number<br /><b>Reference:</b> \$aos_invoices_name<br /><b>Invoice Date:</b> \$aos_invoices_invoice_date<br /><b>Due Date:</b> \$aos_invoices_due_date<br /><b>Status:</b> \$aos_invoices_status<br /><b>Sales Rep:</b> \$aos_invoices_assigned_user_name</font></td>
</tr>
</table>
<br />
<table width="100%" cellpadding="5" cellspacing="0" border="0">
<tr bgcolor="{$purple}">
<td width="8%" align="center"><font size="9" color="#FFFFFF"><b>Qty</b></font></td>
<td width="26%"><font size="9" color="#FFFFFF"><b>Product / Slot</b></font></td>
<td width="30%"><font size="9" color="#FFFFFF"><b>Description</b></font></td>
<td width="12%" align="right"><font size="9" color="#FFFFFF"><b>Unit Price</b></font></td>
<td width="12%" align="right"><font size="9" color="#FFFFFF"><b>VAT</b></font></td>
<td width="12%" align="right"><font size="9" color="#FFFFFF"><b>Total</b></font></td>
</tr>
<tr>
<td width="8%" align="center" style="border-bottom: 1px solid #DDDDDD;"><font size="9">\$aos_products_quotes_product_qty</font></td>
<td width="26%" style="border-bottom: 1px solid #DDDDDD;"><font size="9"><b>\$aos_products_quotes_name</b></font><br /><font size="7" color="{$grey}">\$aos_products_quotes_part_number</font></td>
<td width="30%" style="border-bottom: 1px solid #DDDDDD;"><font size="8">\$aos_products_quotes_item_description</font></td>
<td width="12%" align="right" style="border-bottom: 1px solid #DDDDDD;"><font size="9">\$aos_products_quotes_product_unit_price</font></td>
<td width="12%" align="right" style="border-bottom: 1px solid #DDDDDD;"><font size="9">\$aos_products_quotes_vat_amt</font></td>
<td width="12%" align="right" style="border-bottom: 1px solid #DDDDDD;"><font size="9"><b>\$aos_products_quotes_product_total_price</b></font></td>
</tr>
</table>
<br />
<table width="100%" cellpadding="5" cellspacing="0">
<tr>
<td width="56%"> </td>
<td width="24%"><font size="10" color="{$grey}">Subtotal (Excl. VAT)</font></td>
<td width="20%" align="right"><font size="10">\$aos_invoices_subtotal_amount</font></td>
</tr>
<tr>
<td width="56%"> </td>
<td width="24%"><font size="10" color="{$grey}">VAT ({$vatRate}%)</font></td>
<td width="20%" align="right"><font size="10">\$aos_invoices_tax_amount</font></td>
</tr>
<tr>
<td width="56%"> </td>
<td width="24%" bgcolor="{$teal}"><font size="10" color="#FFFFFF"><b>TOTAL DUE (Incl. VAT)</b></font></td>
<td width="20%" bgcolor="{$teal}" align="right"><font size="10" color="#FFFFFF"><b>\$aos_invoices_total_amount</b></font></td>
</tr>
</table>
<br /><br />
<table width="100%" cellpadding="6" cellspacing="0">
<tr>
<td width="100%" bgcolor="{$light}"><font size="9" color="{$purple}"><b>PAYMENT INSTRUCTIONS</b></font><br /><font size="8" color="{$grey}">All amounts are in South African Rand (ZAR). Please quote Invoice <b>#\$aos_invoices_number</b> as your payment reference. Payment is due by <b>\$aos_invoices_due_date</b>.</font></td>
</tr>
</table>
HTML;

$footerHtml = <<<HTML
<hr />
<table width="100%" cellpadding="2" cellspacing="0">
<tr>
<td width="75%"><font size="8" color="{$grey}">{$stationName} | {$contactLine}</font></td>
<td width="25%" align="right"><font size="8" color="{$grey}">Page {PAGENO}</font></td>
</tr>
</table>
HTML;

foreach (['headerHtml', 'bodyHtml', 'footerHtml'] as $var) {
    $$var = trim((string) preg_replace('/>\s+</', '><', preg_replace('/\s*\R\s*/', ' ', $$var)));
}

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
