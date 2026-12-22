<?php

declare(strict_types=1);

namespace App\Extension\defaultExt\modules\RT_RadioCampaigns\Process\Service\RecordActions;

use ApiPlatform\Exception\InvalidArgumentException;
use App\Engine\LegacyHandler\LegacyHandler;
use App\Engine\LegacyHandler\LegacyScopeState;
use App\Module\Service\ModuleNameMapperInterface;
use App\Process\Entity\Process;
use App\Process\Service\ProcessHandlerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

class ConvertCampaignToInvoiceAction extends LegacyHandler implements ProcessHandlerInterface
{
    protected const MSG_OPTIONS_NOT_FOUND = 'Process options are not defined';
    public const PROCESS_TYPE = 'record-radio-campaign-convert-to-invoice';

    protected ModuleNameMapperInterface $moduleNameMapper;

    public function __construct(
        string $projectDir,
        string $legacyDir,
        string $legacySessionName,
        string $defaultSessionName,
        LegacyScopeState $legacyScopeState,
        RequestStack $requestStack,
        ModuleNameMapperInterface $moduleNameMapper
    ) {
        parent::__construct(
            $projectDir,
            $legacyDir,
            $legacySessionName,
            $defaultSessionName,
            $legacyScopeState,
            $requestStack
        );
        $this->moduleNameMapper = $moduleNameMapper;
    }

    public function getProcessType(): string
    {
        return self::PROCESS_TYPE;
    }

    public function getHandlerKey(): string
    {
        return self::PROCESS_TYPE;
    }

    public function requiredAuthRole(): string
    {
        return 'ROLE_USER';
    }

    public function getRequiredACLs(Process $process): array
    {
        $options = $process->getOptions();
        $module = $options['module'] ?? 'RT_RadioCampaigns';
        $id = $options['id'] ?? '';

        return [
            $module => [
                [
                    'action' => 'view',
                    'record' => $id,
                ],
            ],
        ];
    }

    public function configure(Process $process): void
    {
        $process->setId(self::PROCESS_TYPE);
        $process->setAsync(false);
    }

    public function validate(Process $process): void
    {
        $options = $process->getOptions();
        if (empty($options) || empty($options['id'])) {
            throw new InvalidArgumentException(self::MSG_OPTIONS_NOT_FOUND);
        }
    }

    public function run(Process $process): void
    {
        $options = $process->getOptions();
        $recordId = trim((string) ($options['id'] ?? ''));

        if ($recordId === '') {
            $process->setStatus('failure');
            $process->setMessages(['Campaign record ID is missing.']);
            $process->setData([]);
            return;
        }

        $this->init();
        try {
            $this->runLegacyEntryPoint();
            $this->startLegacyApp('RT_RadioCampaigns');

            require_once 'custom/include/RadioCRM/RadioScheduleService.php';
            require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
            require_once 'custom/modules/AOS_Quotes/RadioQuoteScheduleProducts.php';

            global $db, $current_user;

            $cIdEsc = $db->quote($recordId);
            $campRes = $db->query(
                "SELECT c.*, q.billing_account_id, q.billing_contact_id, q.name AS quote_name, q.id AS quote_id,
                        q.subtotal_amount AS q_subtotal, q.tax_amount AS q_tax, q.total_amount AS q_total, q.assigned_user_id AS q_assigned_user_id
                 FROM rt_radiocampaigns c
                 LEFT JOIN aos_quotes q ON q.id = c.linked_quote_id AND q.deleted = 0
                 WHERE c.id = '{$cIdEsc}' AND c.deleted = 0
                 LIMIT 1",
                false
            );
            $camp = $campRes ? $db->fetchByAssoc($campRes) : null;
            if (!$camp) {
                $process->setStatus('failure');
                $process->setMessages(['Radio Campaign record not found.']);
                $process->setData([]);
                return;
            }

            $quoteId = (string) ($camp['quote_id'] ?? ($camp['linked_quote_id'] ?? ''));
            if ($quoteId === '') {
                $jRes = $db->query(
                    "SELECT rt_radiocampaigns_aos_quotesaos_quotes_idb AS quote_id
                     FROM rt_radiocampaigns_aos_quotes_c
                     WHERE rt_radiocampaigns_aos_quotesrt_radiocampaigns_ida = '{$cIdEsc}'
                       AND deleted = 0
                     ORDER BY date_modified DESC
                     LIMIT 1",
                    false
                );
                $jRow = $jRes ? $db->fetchByAssoc($jRes) : null;
                if ($jRow && !empty($jRow['quote_id'])) {
                    $quoteId = (string) $jRow['quote_id'];
                    $qRes = $db->query(
                        "SELECT id, billing_account_id, billing_contact_id, name, subtotal_amount, tax_amount, total_amount, assigned_user_id
                         FROM aos_quotes WHERE id = '" . $db->quote($quoteId) . "' AND deleted = 0 LIMIT 1",
                        false
                    );
                    $qData = $qRes ? $db->fetchByAssoc($qRes) : null;
                    if ($qData) {
                        $camp['billing_account_id'] = $qData['billing_account_id'];
                        $camp['billing_contact_id'] = $qData['billing_contact_id'];
                        $camp['q_subtotal'] = $qData['subtotal_amount'];
                        $camp['q_tax'] = $qData['tax_amount'];
                        $camp['q_total'] = $qData['total_amount'];
                        $camp['q_assigned_user_id'] = $qData['assigned_user_id'];
                    }
                }
            }

            $stConfig = \RadioCRM\RadioStationConfigService::getSettings($db);
            $stName = (string) ($stConfig['station_name'] ?? 'Community Radio FM');
            $vatPercent = isset($stConfig['vat_rate']) && is_numeric($stConfig['vat_rate'])
                ? (float) $stConfig['vat_rate']
                : (\RadioCRM\RadioScheduleService::DEFAULT_VAT_RATE * 100.0);
            $vatDecimal = $vatPercent / 100.0;
            $vatString = number_format($vatPercent, 1, '.', '');

            $fallbackPartNumber = 'MORNING-BUZZ';
            $fallbackBaseRate = 350.00;
            if (!empty($stConfig['slots']) && is_array($stConfig['slots'])) {
                if (!empty($stConfig['slots']['MORNING-BUZZ'])) {
                    $fallbackPartNumber = (string) ($stConfig['slots']['MORNING-BUZZ']['part_number'] ?? 'MORNING-BUZZ');
                    $fallbackBaseRate = (float) ($stConfig['slots']['MORNING-BUZZ']['rate'] ?? 350.00);
                } else {
                    $firstSlot = reset($stConfig['slots']);
                    if (is_array($firstSlot)) {
                        $fallbackPartNumber = (string) ($firstSlot['part_number'] ?? 'MORNING-BUZZ');
                        $fallbackBaseRate = (float) ($firstSlot['rate'] ?? 350.00);
                    }
                }
            }

            $campName = (string) $camp['name'];
            $actorId = (string) (($current_user->id ?? '') ?: '1');
            $actorIdEsc = $db->quote($actorId);
            $ownerId = (string) ($camp['assigned_user_id'] ?: ($camp['q_assigned_user_id'] ?? $actorId));
            $ownerIdEsc = $db->quote($ownerId);

            $invCheckRes = $db->query(
                "SELECT id FROM aos_invoices
                 WHERE name LIKE 'Invoice - " . $db->quote($campName) . "%' AND deleted = 0
                 ORDER BY date_entered ASC LIMIT 1",
                false
            );
            $invRow = $invCheckRes ? $db->fetchByAssoc($invCheckRes) : null;
            $invId = $invRow ? (string) $invRow['id'] : \RadioQuoteScheduleProducts::generateUuid();

            $accountId = (string) ($camp['billing_account_id'] ?? '');
            $contactId = (string) ($camp['billing_contact_id'] ?? '');
            $cart = (string) ($camp['myriad_cart_number'] ?: '');
            $nowUtc = gmdate('Y-m-d H:i:s');
            $todayDate = date('Y-m-d');
            $dueDate = date('Y-m-d', strtotime('+30 days'));

            $quoteLines = [];
            if ($quoteId !== '') {
                $qLinesRes = $db->query(
                    "SELECT * FROM aos_products_quotes
                     WHERE parent_type = 'AOS_Quotes' AND parent_id = '" . $db->quote($quoteId) . "' AND deleted = 0
                     ORDER BY number ASC",
                    false
                );
                if ($qLinesRes) {
                    while ($ql = $db->fetchByAssoc($qLinesRes)) {
                        $quoteLines[] = $ql;
                    }
                }
            }

            $reconciledSpots = (int) ($camp['reconciled_spots'] ?? 0);
            $totalSpots = (int) ($reconciledSpots > 0 ? $reconciledSpots : ($camp['number_of_spots'] ?: 1));
            $spotDur = (string) ($camp['spot_length'] ?: '30 sec');
            $durationMult = \RadioCRM\RadioScheduleService::getDurationMultiplier($spotDur, $db);
            $unitPrice = round($fallbackBaseRate * $durationMult, 2);
            if (!empty($quoteLines) && !empty($quoteLines[0]['product_unit_price'])) {
                $unitPrice = round((float) $quoteLines[0]['product_unit_price'], 2);
            }

            if ($reconciledSpots <= 0 && !empty($quoteLines) && (float) ($camp['q_subtotal'] ?? 0) > 0) {
                $subtotal = round((float) $camp['q_subtotal'], 2);
                $vatAmt = round((float) ($camp['q_tax'] ?? ($subtotal * $vatDecimal)), 2);
                $grandTotal = round((float) ($camp['q_total'] ?? ($subtotal + $vatAmt)), 2);
            } else {
                $subtotal = round($totalSpots * $unitPrice, 2);
                $vatAmt = round($subtotal * $vatDecimal, 2);
                $grandTotal = round($subtotal + $vatAmt, 2);
            }

            $invName = 'Invoice - ' . $campName;
            $invNameEsc = $db->quote($invName);
            $desc = "Broadcast commercial advertising campaign on {$stName}. Cart: {$cart}. Spots: {$totalSpots} ({$spotDur}). Verified via Myriad playout automation.";
            $descEsc = $db->quote($desc);

            if ($invRow) {
                $db->query(
                    "UPDATE aos_invoices SET
                        total_amt = {$subtotal},
                        subtotal_amount = {$subtotal},
                        tax_amount = {$vatAmt},
                        total_amount = {$grandTotal},
                        modified_user_id = '{$actorIdEsc}',
                        date_modified = '{$nowUtc}',
                        description = '{$descEsc}'
                     WHERE id = '" . $db->quote($invId) . "'",
                    false
                );
            } else {
                $numRes = $db->query("SELECT MAX(CAST(number AS UNSIGNED)) AS max_num FROM aos_invoices", false);
                $numRow = $numRes ? $db->fetchByAssoc($numRes) : null;
                $nextNum = ((int) ($numRow['max_num'] ?? 0)) + 1;

                $db->query(
                    "INSERT INTO aos_invoices (
                        id, name, date_entered, date_modified, modified_user_id, created_by,
                        description, deleted, assigned_user_id, billing_account_id, billing_contact_id,
                        number, total_amt, subtotal_amount, discount_amount, tax_amount,
                        shipping_amount, shipping_tax, shipping_tax_amt, total_amount,
                        currency_id, status, due_date, invoice_date
                    ) VALUES (
                        '{$invId}', '{$invNameEsc}', '{$nowUtc}', '{$nowUtc}', '{$actorIdEsc}', '{$actorIdEsc}',
                        '{$descEsc}', 0, '{$ownerIdEsc}', '" . $db->quote($accountId) . "', '" . $db->quote($contactId) . "',
                        {$nextNum}, {$subtotal}, {$subtotal}, 0.00, {$vatAmt},
                        0.00, 0, 0.00, {$grandTotal},
                        '-99', 'Unpaid', '{$dueDate}', '{$todayDate}'
                    )",
                    false
                );

                $groupId = \RadioQuoteScheduleProducts::generateUuid();
                $db->query(
                    "INSERT INTO aos_line_item_groups (
                        id, name, date_entered, date_modified, modified_user_id, created_by,
                        deleted, assigned_user_id, total_amt, discount_amount, subtotal_amount,
                        tax_amount, subtotal_tax_amount, total_amount, parent_type, parent_id, number, currency_id
                    ) VALUES (
                        '{$groupId}', 'Broadcast Schedule', '{$nowUtc}', '{$nowUtc}', '{$actorIdEsc}', '{$actorIdEsc}',
                        0, '{$ownerIdEsc}', {$subtotal}, 0.00, {$subtotal},
                        {$vatAmt}, {$grandTotal}, {$grandTotal}, 'AOS_Invoices', '{$invId}', 1, '-99'
                    )",
                    false
                );

                if ($reconciledSpots <= 0 && !empty($quoteLines)) {
                    $lineNum = 1;
                    foreach ($quoteLines as $ql) {
                        $lineId = \RadioQuoteScheduleProducts::generateUuid();
                        $lName = $db->quote((string) ($ql['name'] ?? ($stName . ' Commercial Broadcast')));
                        $lPart = $db->quote((string) ($ql['part_number'] ?: $fallbackPartNumber));
                        $lProdId = $db->quote((string) ($ql['product_id'] ?? ''));
                        $lDesc = $db->quote((string) ($ql['description'] ?? $desc));
                        $lQty = (float) ($ql['product_qty'] ?? 1);
                        $lUnit = (float) ($ql['product_unit_price'] ?? $unitPrice);
                        $lTot = (float) ($ql['product_total_price'] ?? round($lQty * $lUnit, 2));
                        $lVat = $db->quote((string) ($ql['vat'] ?? $vatString));
                        $lVatAmt = (float) ($ql['vat_amt'] ?? round($lTot * $vatDecimal, 2));
                        $db->query(
                            "INSERT INTO aos_products_quotes (
                                id, name, part_number, product_id, group_id, number, date_entered, date_modified,
                                modified_user_id, created_by, description, deleted, assigned_user_id,
                                parent_type, parent_id, product_qty, product_list_price, product_unit_price,
                                product_total_price, vat, vat_amt, currency_id
                            ) VALUES (
                                '{$lineId}', '{$lName}', '{$lPart}', '{$lProdId}', '{$groupId}', {$lineNum}, '{$nowUtc}', '{$nowUtc}',
                                '{$actorIdEsc}', '{$actorIdEsc}', '{$lDesc}', 0, '{$ownerIdEsc}',
                                'AOS_Invoices', '{$invId}', {$lQty}, {$lUnit}, {$lUnit},
                                {$lTot}, '{$lVat}', {$lVatAmt}, '-99'
                            )",
                            false
                        );
                        $lineNum++;
                    }
                } else {
                    $lineId = \RadioQuoteScheduleProducts::generateUuid();
                    $prodName = $stName . ' Commercial Broadcast - ' . $spotDur;
                    $db->query(
                        "INSERT INTO aos_products_quotes (
                            id, name, part_number, group_id, number, date_entered, date_modified, modified_user_id, created_by,
                            description, deleted, assigned_user_id, parent_type, parent_id,
                            product_qty, product_list_price, product_unit_price, product_total_price, vat, vat_amt, currency_id
                        ) VALUES (
                            '{$lineId}', '" . $db->quote($prodName) . "', '" . $db->quote($fallbackPartNumber) . "', '{$groupId}', 1, '{$nowUtc}', '{$nowUtc}', '{$actorIdEsc}', '{$actorIdEsc}',
                            '{$descEsc}', 0, '{$ownerIdEsc}', 'AOS_Invoices', '{$invId}',
                            {$totalSpots}, {$unitPrice}, {$unitPrice}, {$subtotal}, '" . $db->quote($vatString) . "', {$vatAmt}, '-99'
                        )",
                        false
                    );
                }

                if ($quoteId !== '') {
                    $db->query(
                        "UPDATE aos_quotes SET invoice_status = 'Invoiced', date_modified = '{$nowUtc}' WHERE id = '" . $db->quote($quoteId) . "'",
                        false
                    );
                }
            }

            $process->setStatus('success');
            $process->setMessages(['Invoice generated: ' . $invName]);
            $process->setData([
                'handler' => 'redirect',
                'params' => [
                    'route' => 'invoices/record/' . $invId,
                    'queryParams' => [],
                ],
            ]);
        } finally {
            $this->close();
        }
    }
}
