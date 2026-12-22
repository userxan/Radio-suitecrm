<?php

declare(strict_types=1);

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'custom/include/RadioCRM/RadioStationConfigService.php';

use RadioCRM\RadioStationConfigService;

global $db;

$palette = RadioStationConfigService::getThemePalette($db);
$primary = preg_replace('/[^#0-9A-Fa-f]/', '', (string) ($palette['primary'] ?? '#5E2B83')) ?: '#5E2B83';
$primaryDark = preg_replace('/[^#0-9A-Fa-f]/', '', (string) ($palette['primary_dark'] ?? '#3A1B51')) ?: '#3A1B51';
$primarySoft = preg_replace('/[^#0-9A-Fa-f]/', '', (string) ($palette['primary_soft'] ?? '#F2EEF5')) ?: '#F2EEF5';
$accent = preg_replace('/[^#0-9A-Fa-f]/', '', (string) ($palette['accent'] ?? '#1B8FA3')) ?: '#1B8FA3';
$accentSoft = preg_replace('/[^#0-9A-Fa-f]/', '', (string) ($palette['accent_soft'] ?? '#E8F4F6')) ?: '#E8F4F6';

header('Content-Type: text/css; charset=UTF-8');
header('Cache-Control: public, max-age=300');

echo ":root {\n";
echo "    --radio-primary: {$primary};\n";
echo "    --radio-primary-dark: {$primaryDark};\n";
echo "    --radio-primary-soft: {$primarySoft};\n";
echo "    --radio-accent: {$accent};\n";
echo "    --radio-accent-soft: {$accentSoft};\n";
echo "}\n";
exit;
