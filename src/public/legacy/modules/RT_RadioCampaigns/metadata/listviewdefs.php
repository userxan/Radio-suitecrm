<?php

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

$module_name = 'RT_RadioCampaigns';
$listViewDefs[$module_name] = [
    'NAME' => [
        'width' => '22%',
        'label' => 'LBL_NAME',
        'default' => true,
        'link' => true,
    ],
    'START_DATE' => [
        'width' => '10%',
        'label' => 'LBL_START_DATE',
        'default' => true,
    ],
    'END_DATE' => [
        'width' => '10%',
        'label' => 'LBL_END_DATE',
        'default' => true,
    ],
    'NUMBER_OF_SPOTS' => [
        'width' => '8%',
        'label' => 'LBL_NUMBER_OF_SPOTS',
        'default' => true,
    ],
    'STATUS' => [
        'width' => '10%',
        'label' => 'LBL_STATUS',
        'default' => true,
    ],
    'PRODUCTION_STATUS' => [
        'width' => '12%',
        'label' => 'LBL_PRODUCTION_STATUS',
        'default' => true,
    ],
    'MYRIAD_CART_NUMBER' => [
        'width' => '10%',
        'label' => 'LBL_MYRIAD_CART_NUMBER',
        'default' => true,
    ],
    'ASSIGNED_USER_NAME' => [
        'width' => '12%',
        'label' => 'LBL_ASSIGNED_TO_NAME',
        'module' => 'Employees',
        'id' => 'ASSIGNED_USER_ID',
        'default' => true,
    ],
    'SPOT_LENGTH' => [
        'width' => '8%',
        'label' => 'LBL_SPOT_LENGTH',
        'default' => false,
    ],
    'QUOTE_REFERENCE' => [
        'width' => '10%',
        'label' => 'LBL_QUOTE_REFERENCE',
        'default' => false,
    ],
];
