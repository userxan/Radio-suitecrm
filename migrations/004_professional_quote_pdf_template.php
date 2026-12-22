<?php

declare(strict_types=1);

/**
 * Migration 004: Replace the default "Standard Radio Quote PDF" template with a professional,
 * branded layout (logo header, styled line-item table, totals panel, footer).
 *
 * Note: SuiteCRM stores template HTML entity-encoded and the PDF generator strips raw tags,
 * so all HTML is passed through htmlspecialchars() before saving.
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

use RadioCRM\RadioStationConfigService;

global $db;
if (!isset($db) || !is_object($db)) {
    require_once 'include/database/DBManagerFactory.php';
    $db = DBManagerFactory::getInstance();
    $GLOBALS['db'] = $db;
}

$stationSettings = class_exists('RadioCRM\RadioStationConfigService')
    ? RadioStationConfigService::getSettings($db)
    : [];

$parts = RadioStationConfigService::buildQuotePdfParts($stationSettings, $legacyDir);
$headerHtml = $parts['header'];
$bodyHtml = $parts['body'];
$footerHtml = $parts['footer'];

$res = $db->query("SELECT id FROM aos_pdf_templates WHERE (name = 'Standard Radio Quote PDF' OR name LIKE '%Standard Quote PDF') AND deleted = 0 LIMIT 1", false);
$row = $res ? $db->fetchByAssoc($res) : null;
if (!$row) {
    echo "[Migration 004] Template 'Standard Radio Quote PDF' not found; run migration 003 first.\n";
    exit(1);
}

$db->query(sprintf(
    "UPDATE aos_pdf_templates SET name = 'Standard Radio Quote PDF', description = '%s', pdfheader = '%s', pdffooter = '%s',
        margin_left = 15, margin_right = 15, margin_top = 38, margin_bottom = 20,
        margin_header = 8, margin_footer = 8, date_modified = '%s'
     WHERE id = '%s'",
    $db->quote(htmlspecialchars($bodyHtml)),
    $db->quote(htmlspecialchars($headerHtml)),
    $db->quote(htmlspecialchars($footerHtml)),
    gmdate('Y-m-d H:i:s'),
    $db->quote($row['id'])
), false);

echo "[Migration 004] Professional Quote PDF template applied (id {$row['id']}).\n";
