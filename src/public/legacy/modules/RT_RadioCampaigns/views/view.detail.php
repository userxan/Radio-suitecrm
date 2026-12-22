<?php

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'include/MVC/View/views/view.detail.php';
require_once 'custom/include/RadioCRM/RadioUiIcons.php';

class RT_RadioCampaignsViewDetail extends ViewDetail
{
    public function display()
    {
        global $db;

        $recordId = trim((string) ($this->bean->id ?? ($_REQUEST['record'] ?? '')));
        if ($recordId !== '' && isset($this->bean) && is_object($this->bean)) {
            if (is_file('custom/include/RadioCRM/RadioScheduleService.php')) {
                require_once 'custom/include/RadioCRM/RadioScheduleService.php';
                $audioInfo = \RadioCRM\RadioScheduleService::findCampaignAudioFile(
                    $db,
                    $recordId,
                    (string) ($this->bean->filename ?? '')
                );
                if (is_array($audioInfo) && !empty($audioInfo['original_name'])) {
                    $this->bean->filename = (string) $audioInfo['original_name'];
                    $this->bean->file = (string) $audioInfo['original_name'];
                    $this->bean->file_mime_type = (string) ($audioInfo['mime_type'] ?? 'audio/mpeg');
                }
            }
        }

        // Load station theme palette & public legacy base URL
        $palette = ['primary' => '#5E2B83', 'primary_dark' => '#3b1854', 'primary_soft' => '#F3EEF7', 'accent' => '#1B8FA3', 'accent_soft' => '#E8F6F8'];
        $publicLegacyBase = '';
        if (is_file('custom/include/RadioCRM/RadioStationConfigService.php')) {
            require_once 'custom/include/RadioCRM/RadioStationConfigService.php';
            $palette = \RadioCRM\RadioStationConfigService::getThemePalette($db);
            $publicLegacyBase = \RadioCRM\RadioStationConfigService::getPublicLegacyBaseUrl($db);
        }
        $primaryColor = htmlspecialchars($palette['primary'], ENT_QUOTES, 'UTF-8');
        $primarySoft = htmlspecialchars($palette['primary_soft'], ENT_QUOTES, 'UTF-8');
        $accentColor = htmlspecialchars($palette['accent'], ENT_QUOTES, 'UTF-8');

        // Check if an Invoice already exists for this campaign
        $existingInv = null;
        if ($recordId !== '' && is_object($db) && !empty($this->bean->name)) {
            $campNameEsc = $db->quote((string) $this->bean->name);
            $invRes = $db->query(
                "SELECT id, number, name, total_amount, status
                 FROM aos_invoices
                 WHERE name LIKE 'Invoice - {$campNameEsc}%' AND deleted = 0
                 ORDER BY date_entered DESC LIMIT 1",
                false
            );
            $existingInv = $invRes ? $db->fetchByAssoc($invRes) : null;
        }

        // Auto-resolve Billing Contact / Account email for Send Client Email modal
        $defaultClientEmail = '';
        if ($recordId !== '' && is_object($db) && class_exists('\RadioCRM\RadioScheduleService') && method_exists(\RadioCRM\RadioScheduleService::class, 'resolveCampaignClientEmail')) {
            $defaultClientEmail = \RadioCRM\RadioScheduleService::resolveCampaignClientEmail($recordId, $db);
        }

        $audioFilename = trim((string) ($this->bean->file ?: ($this->bean->filename ?? '')));
        $audioMime = trim((string) ($this->bean->file_mime_type ?: 'audio/mpeg'));
        $token = trim((string) ($this->bean->client_approval_token ?? ''));
        if ($token === '' && $recordId !== '' && is_object($db) && method_exists($db, 'query')) {
            $token = bin2hex(random_bytes(16));
            $this->bean->client_approval_token = $token;
            $db->query(
                "UPDATE rt_radiocampaigns SET client_approval_token = '" . $db->quote($token) . "' WHERE id = '" . $db->quote($recordId) . "'",
                false
            );
        }
        $audioStatus = trim((string) ($_GET['audio_status'] ?? ''));
        $audioError = trim((string) ($_GET['audio_error'] ?? ''));
        $reconMsg = trim((string) ($_GET['recon_msg'] ?? ''));

        $idEsc = htmlspecialchars($recordId, ENT_QUOTES, 'UTF-8');
        $fnEsc = htmlspecialchars($audioFilename, ENT_QUOTES, 'UTF-8');
        $mimeEsc = htmlspecialchars($audioMime, ENT_QUOTES, 'UTF-8');
        $tokEsc = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        $defaultEmailEsc = htmlspecialchars($defaultClientEmail, ENT_QUOTES, 'UTF-8');

        $reviewRelUrl = 'index.php?entryPoint=radio_campaign_client_review&token=' . rawurlencode($token);
        $reviewAbsUrl = ($publicLegacyBase !== '' ? $publicLegacyBase . '/' : '') . $reviewRelUrl;
        $reviewAbsEsc = htmlspecialchars($reviewAbsUrl, ENT_QUOTES, 'UTF-8');

        // Compute 6-step Campaign Lifecycle Stepper states
        $hasQuote = !empty($this->bean->linked_quote_id) || !empty($this->bean->quote_reference);
        $hasCreative = ($audioFilename !== '') || (trim((string) ($this->bean->script_text ?? '')) !== '');
        $prodStatus = trim((string) ($this->bean->production_status ?? ''));
        $isApproved = (strcasecmp($prodStatus, 'Approved') === 0) || !empty($this->bean->client_approved_at);
        $campStatus = trim((string) ($this->bean->status ?? ''));
        $isExported = !empty($this->bean->myriad_cart_number)
            || (strcasecmp($campStatus, 'exported_to_myriad') === 0)
            || (strcasecmp($campStatus, 'Exported') === 0);
        $reconStatus = trim((string) ($this->bean->reconciliation_status ?? ''));
        $isReconciled = ((int) ($this->bean->reconciled_spots ?? 0) > 0)
            || (stripos($reconStatus, 'Reconciled') !== false);
        $isInvoiced = !empty($existingInv['id']);

        $steps = [
            ['label' => '1. Quote Linked', 'done' => $hasQuote],
            ['label' => '2. Script / Audio', 'done' => $hasCreative],
            ['label' => '3. Client Approved', 'done' => $isApproved],
            ['label' => '4. Myriad Ready', 'done' => $isExported],
            ['label' => '5. Reconciled', 'done' => $isReconciled],
            ['label' => '6. Invoiced', 'done' => $isInvoiced],
        ];
        $completedSteps = 0;
        foreach ($steps as $s) {
            if ($s['done']) {
                $completedSteps++;
            }
        }

        echo <<<HTML
<script type="text/javascript">
window.uploadCampaignAudioInline = function(recordId) {
    var input = document.getElementById('inline_campaign_audio_input');
    var statusEl = document.getElementById('inline_campaign_audio_status');
    var btnEl = document.getElementById('inline_campaign_audio_btn');
    if (!input || !input.files || input.files.length === 0) {
        alert('Please choose an MP3 (.mp3) or WAV (.wav) audio file first.');
        return;
    }
    var file = input.files[0];
    var ext = (file.name.split('.').pop() || '').toLowerCase();
    if (ext !== 'mp3' && ext !== 'wav' && ext !== 'wave') {
        alert('Only MP3 (.mp3) and WAV (.wav) audio files are supported.');
        return;
    }
    if (statusEl) {
        statusEl.style.color = '#0969da';
        statusEl.textContent = 'Uploading ' + file.name + '...';
    }
    if (btnEl) {
        btnEl.disabled = true;
    }
    var fd = new FormData();
    fd.append('campaign_audio_file', file);
    fd.append('record', recordId);
    fd.append('ajax', '1');
    fetch('index.php?entryPoint=upload_campaign_audio&record=' + encodeURIComponent(recordId) + '&ajax=1', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin'
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res && res.success) {
            if (statusEl) {
                statusEl.style.color = '#1a7f37';
                statusEl.textContent = 'Uploaded ' + (res.filename || file.name) + '. Reloading...';
            }
            window.location.href = 'index.php?module=RT_RadioCampaigns&action=DetailView&record=' + encodeURIComponent(recordId) + '&audio_status=uploaded';
        } else {
            if (btnEl) btnEl.disabled = false;
            var msg = (res && res.message) ? res.message : 'Upload failed.';
            if (statusEl) {
                statusEl.style.color = '#cf222e';
                statusEl.textContent = 'Error: ' + msg;
            } else {
                alert(msg);
            }
        }
    })
    .catch(function(err) {
        if (btnEl) btnEl.disabled = false;
        if (statusEl) {
            statusEl.style.color = '#cf222e';
            statusEl.textContent = 'Upload error: ' + err;
        }
    });
};

window.radioCopyReviewLink = function(url, btnEl) {
    var finalUrl = url;
    if (!/^https?:\/\//i.test(finalUrl)) {
        finalUrl = window.location.origin + window.location.pathname.replace(/index\.php.*$/, '') + finalUrl;
    }
    var markDone = function() {
        if (!btnEl) return;
        var orig = btnEl.getAttribute('data-orig-html') || btnEl.innerHTML;
        btnEl.setAttribute('data-orig-html', orig);
        btnEl.textContent = 'Link Copied';
        setTimeout(function() { btnEl.innerHTML = orig; }, 2200);
    };
    var fallbackCopy = function() {
        try {
            var ta = document.createElement('textarea');
            ta.value = finalUrl;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-9999px';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            var ok = document.execCommand('copy');
            document.body.removeChild(ta);
            if (ok) {
                markDone();
                return;
            }
        } catch (e) {}
        window.prompt('Copy Client Review Portal Link:', finalUrl);
    };
    if (navigator.clipboard && window.isSecureContext && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(finalUrl).then(markDone).catch(fallbackCopy);
    } else {
        fallbackCopy();
    }
};

window.radioToggleEmailModal = function(show) {
    var el = document.getElementById('radio_send_email_modal');
    if (el) el.style.display = show ? 'flex' : 'none';
};
</script>
HTML;

        if ($recordId !== '') {
            echo '<style>
#radio_campaign_command_bar { background:#ffffff; border:1px solid #d0d7de; border-left:4px solid ' . $primaryColor . '; border-radius:10px; padding:16px 18px; margin:10px 0 16px 0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; box-shadow:0 2px 8px rgba(15,23,42,0.05); box-sizing:border-box; max-width:100%; }
#radio_campaign_command_bar * { box-sizing:border-box; }
.rc-stepper-grid { display:grid; grid-template-columns:repeat(6, minmax(0, 1fr)); gap:6px; }
.rc-action-row { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
.rc-action-btn { display:inline-flex !important; align-items:center; justify-content:center; gap:5px; padding:7px 12px; font-weight:600; font-size:12px; border-radius:6px; text-decoration:none !important; cursor:pointer; line-height:1.25; min-height:34px; }
.rc-audio-bar { margin-top:12px; padding:12px 14px; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:8px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
.rc-audio-meta { display:flex; align-items:center; flex-wrap:wrap; gap:10px; flex:1 1 260px; min-width:0; }
.rc-audio-player { height:34px; width:260px; max-width:100%; vertical-align:middle; }
.rc-audio-form { margin:0; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
@media (max-width: 900px) {
    .rc-stepper-grid { grid-template-columns:repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 640px) {
    #radio_campaign_command_bar { padding:12px; border-radius:8px; }
    .rc-stepper-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); gap:6px; }
    .rc-action-label { width:100%; margin-bottom:2px; }
    .rc-action-row { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:8px; width:100%; }
    .rc-action-row .rc-action-label { grid-column:1 / -1; }
    .rc-action-btn { width:100%; min-height:40px; padding:8px 8px; text-align:center; font-size:12px; }
    .rc-audio-bar { padding:12px; flex-direction:column; align-items:stretch; }
    .rc-audio-meta { flex:1 1 auto; }
    .rc-audio-player { width:100% !important; }
    .rc-audio-form { width:100%; flex-direction:column; align-items:stretch; }
    .rc-audio-form input[type="file"], .rc-audio-form button { width:100%; min-height:40px; }
    #radio_send_email_modal .rc-modal-actions { flex-direction:column-reverse; }
    #radio_send_email_modal .rc-modal-actions button { width:100%; min-height:42px; }
}
</style>';
            echo '<div id="radio_campaign_command_bar">';

            // Dismissible Feedback Alerts
            if ($audioStatus === 'uploaded') {
                echo '<div style="background:#dafbe1;color:#1a7f37;border:1px solid #4ac26b;padding:8px 12px;border-radius:6px;margin-bottom:12px;font-weight:600;font-size:13px;display:flex;justify-content:space-between;align-items:center;"><span>' . \RadioCRM\RadioUiIcons::svg('check', 14) . ' Advert audio file (' . $fnEsc . ') uploaded and synced successfully.</span><button type="button" onclick="this.parentElement.remove()" style="background:none;border:none;color:inherit;font-weight:700;cursor:pointer;">&times;</button></div>';
            } elseif ($audioStatus === 'removed') {
                echo '<div style="background:#fff8c5;color:#9a6700;border:1px solid #d4a72c;padding:8px 12px;border-radius:6px;margin-bottom:12px;font-weight:600;font-size:13px;display:flex;justify-content:space-between;align-items:center;"><span>Advert audio file removed.</span><button type="button" onclick="this.parentElement.remove()" style="background:none;border:none;color:inherit;font-weight:700;cursor:pointer;">&times;</button></div>';
            } elseif ($audioError !== '') {
                echo '<div style="background:#ffebe9;color:#cf222e;border:1px solid #ff8182;padding:8px 12px;border-radius:6px;margin-bottom:12px;font-weight:600;font-size:13px;display:flex;justify-content:space-between;align-items:center;"><span>' . \RadioCRM\RadioUiIcons::svg('alert', 14) . ' ' . htmlspecialchars($audioError, ENT_QUOTES, 'UTF-8') . '</span><button type="button" onclick="this.parentElement.remove()" style="background:none;border:none;color:inherit;font-weight:700;cursor:pointer;">&times;</button></div>';
            }
            if ($reconMsg !== '') {
                echo '<div style="background:#ddf4ff;color:#0550ae;border:1px solid #54aeff;padding:8px 12px;border-radius:6px;margin-bottom:12px;font-weight:600;font-size:13px;display:flex;justify-content:space-between;align-items:center;"><span>' . \RadioCRM\RadioUiIcons::svg('clipboard', 14) . ' ' . htmlspecialchars($reconMsg, ENT_QUOTES, 'UTF-8') . '</span><button type="button" onclick="this.parentElement.remove()" style="background:none;border:none;color:inherit;font-weight:700;cursor:pointer;">&times;</button></div>';
            }

            // Campaign Lifecycle Stepper
            $pctDone = (int) round(($completedSteps / count($steps)) * 100);
            echo '<div id="radio_campaign_lifecycle_stepper" style="margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid #e2e8f0;">';
            echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:6px;">';
            echo '<span style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:#475569;">Campaign Workflow Progress</span>';
            echo '<span style="font-size:12px;font-weight:700;color:' . $primaryColor . ';">' . $completedSteps . ' / ' . count($steps) . ' Complete (' . $pctDone . '%)</span>';
            echo '</div>';
            echo '<div class="rc-stepper-grid">';
            $foundCurrent = false;
            foreach ($steps as $st) {
                $isDone = $st['done'];
                $isCurrent = (!$isDone && !$foundCurrent);
                if ($isCurrent) {
                    $foundCurrent = true;
                }
                if ($isDone) {
                    $bg = '#ecfdf5';
                    $bd = '#10b981';
                    $fg = '#065f46';
                    $ico = \RadioCRM\RadioUiIcons::svg('check', 13) . ' ';
                } elseif ($isCurrent) {
                    $bg = $primarySoft;
                    $bd = $primaryColor;
                    $fg = $primaryColor;
                    $ico = \RadioCRM\RadioUiIcons::svg('dot', 11) . ' ';
                } else {
                    $bg = '#f8fafc';
                    $bd = '#e2e8f0';
                    $fg = '#64748b';
                    $ico = \RadioCRM\RadioUiIcons::svg('circle', 11) . ' ';
                }
                echo '<div style="background:' . $bg . ';border:1px solid ' . $bd . ';color:' . $fg . ';border-radius:6px;padding:6px 10px;font-size:11.5px;font-weight:700;text-align:center;white-space:nowrap;">' . $ico . htmlspecialchars($st['label'], ENT_QUOTES, 'UTF-8') . '</div>';
            }
            echo '</div>';
            echo '</div>';

            // Action Bar
            echo '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">';
            echo '<div class="rc-action-row">';
            echo '<span class="rc-action-label" style="font-weight:700;color:' . $primaryColor . ';font-size:13px;margin-right:4px;">' . \RadioCRM\RadioUiIcons::svg('radio', 15) . ' Campaign Actions:</span>';

            // 1. Convert to Invoice button
            $invBtnLabel = \RadioCRM\RadioUiIcons::svg('invoice', 14) . ($existingInv ? ' Update / Open Invoice' : ' Convert to Invoice');
            echo '<a href="index.php?entryPoint=convert_campaign_to_invoice&record=' . $idEsc . '" id="top_convert_to_invoice_btn" class="rc-action-btn" style="background:#1a7f37;color:#ffffff;font-weight:600;font-size:12.5px;border-radius:5px;text-decoration:none;">' . $invBtnLabel . '</a>';

            if ($existingInv && !empty($existingInv['id'])) {
                $invIdEsc = htmlspecialchars((string) $existingInv['id'], ENT_QUOTES, 'UTF-8');
                $invNumEsc = htmlspecialchars((string) ($existingInv['number'] ?? ''), ENT_QUOTES, 'UTF-8');
                echo '<a href="index.php?module=AOS_Invoices&action=DetailView&record=' . $invIdEsc . '" class="rc-action-btn" style="background:#dafbe1;color:#1a7f37;border:1px solid #4ac26b;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('document', 14) . ' View Invoice #' . $invNumEsc . '</a>';
            }

            // 2. Export to Myriad
            echo '<a href="index.php?entryPoint=export_radio_campaign_to_myriad&record=' . $idEsc . '" class="rc-action-btn" style="background:' . $primaryColor . ';color:#ffffff;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('broadcast', 14) . ' Export to Myriad</a>';

            // 3. Reconcile Playout Logs
            echo '<a href="index.php?entryPoint=radio_campaign_reconcile_logs&record=' . $idEsc . '" class="rc-action-btn" style="background:' . $accentColor . ';color:#ffffff;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('clipboard', 14) . ' Reconcile Logs</a>';

            // 4. Make-Good Spots
            echo '<a href="index.php?entryPoint=radio_campaign_reconcile_logs&record=' . $idEsc . '&makegood=1" class="rc-action-btn" style="background:#64748b;color:#ffffff;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('refresh', 14) . ' Make-Good Spots</a>';

            // 5. Studio Live-Read Sheet
            echo '<a href="index.php?entryPoint=generate_presenter_liveread_sheet&record=' . $idEsc . '" target="_blank" class="rc-action-btn" style="background:#ffffff;color:#24292f;border:1px solid #d0d7de;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('mic', 14) . ' Live-Read Sheet</a>';

            // 6. Broadcast Affidavit
            echo '<a href="index.php?entryPoint=generate_broadcast_affidavit&record=' . $idEsc . '" target="_blank" class="rc-action-btn" style="background:#ffffff;color:#24292f;border:1px solid #d0d7de;font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('certificate', 14) . ' Broadcast Affidavit</a>';

            // 7. Send Client Email Modal Button
            echo '<button type="button" onclick="window.radioToggleEmailModal(true)" class="rc-action-btn" style="background:#ffffff;color:' . $primaryColor . ';border:1px solid ' . $primaryColor . ';font-weight:600;font-size:12px;border-radius:5px;cursor:pointer;">' . \RadioCRM\RadioUiIcons::svg('mail', 14) . ' Email Client</button>';

            // 8. Client Review Portal + Copy Shareable Link
            if ($tokEsc !== '') {
                echo '<a href="index.php?entryPoint=radio_campaign_client_review&token=' . $tokEsc . '" target="_blank" class="rc-action-btn" style="background:' . $primarySoft . ';color:' . $primaryColor . ';border:1px solid ' . $primaryColor . ';font-weight:600;font-size:12px;border-radius:5px;text-decoration:none;">' . \RadioCRM\RadioUiIcons::svg('link', 14) . ' Client Review Portal</a>';
                echo '<button type="button" id="radio_copy_review_link_btn" onclick="window.radioCopyReviewLink(\'' . $reviewAbsEsc . '\', this)" class="rc-action-btn" style="background:#ffffff;color:#334155;border:1px solid #cbd5e1;font-weight:600;font-size:12px;border-radius:5px;cursor:pointer;">' . \RadioCRM\RadioUiIcons::svg('copy', 14) . ' Copy Review Link</button>';
            }

            echo '</div>';
            echo '</div>';

            // Direct MP3 / WAV Audio Uploader & Player Bar (outside <form name="DetailView">)
            echo '<div class="rc-audio-bar">';
            echo '<div class="rc-audio-meta">';
            echo '<span style="font-weight:700;color:#24292f;font-size:13px;">' . \RadioCRM\RadioUiIcons::svg('music', 15) . ' Advert Audio (MP3 / WAV):</span>';
            if ($audioFilename !== '') {
                $extBadge = strtoupper((string) pathinfo($audioFilename, PATHINFO_EXTENSION)) ?: 'AUDIO';
                echo '<span style="background:#ddf4ff;color:#0969da;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;">' . htmlspecialchars($extBadge, ENT_QUOTES, 'UTF-8') . '</span>';
                echo '<a href="index.php?entryPoint=upload_campaign_audio&record=' . $idEsc . '&download=1" style="font-weight:600;color:#0969da;font-size:13px;text-decoration:underline;">' . $fnEsc . '</a>';
                echo '<audio controls preload="metadata" class="rc-audio-player"><source src="index.php?entryPoint=upload_campaign_audio&record=' . $idEsc . '&stream=1" type="' . $mimeEsc . '"></audio>';
                echo '<a href="index.php?entryPoint=upload_campaign_audio&record=' . $idEsc . '&download=1" style="font-size:12px;color:#0969da;text-decoration:none;font-weight:600;">' . \RadioCRM\RadioUiIcons::svg('download', 13) . ' Download</a>';
                echo '<a href="index.php?entryPoint=upload_campaign_audio&record=' . $idEsc . '&remove_audio=1" onclick="return confirm(\'Remove attached audio file?\');" style="font-size:12px;color:#cf222e;text-decoration:none;font-weight:600;">' . \RadioCRM\RadioUiIcons::svg('trash', 13) . ' Remove</a>';
            } else {
                echo '<span style="color:#57606a;font-size:12px;">No audio file uploaded yet. Choose an <strong>.mp3</strong> or <strong>.wav</strong> master spot:</span>';
            }
            echo '</div>';

            echo '<form method="POST" action="index.php?entryPoint=upload_campaign_audio" enctype="multipart/form-data" class="rc-audio-form">';
            echo '<input type="hidden" name="record" value="' . $idEsc . '" />';
            echo '<input type="file" name="campaign_audio_file" accept=".mp3,.wav,audio/mpeg,audio/wav,audio/x-wav" required style="font-size:12px;" />';
            $uploadLabel = \RadioCRM\RadioUiIcons::svg('upload', 14) . (($audioFilename !== '') ? ' Replace MP3 / WAV' : ' Upload MP3 / WAV');
            echo '<button type="submit" style="padding:6px 12px;background:' . $primaryColor . ';color:#ffffff;border:none;border-radius:5px;font-weight:600;font-size:12px;cursor:pointer;">' . $uploadLabel . '</button>';
            echo '</form>';
            echo '</div>';

            // Inline Send Client Email Modal
            echo '<div id="radio_send_email_modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:9999;align-items:center;justify-content:center;padding:16px;">';
            echo '<div style="background:#ffffff;border-radius:10px;max-width:460px;width:100%;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.22);">';
            echo '<div style="background:' . $primaryColor . ';color:#ffffff;padding:16px 20px;display:flex;justify-content:space-between;align-items:center;">';
            echo '<strong style="font-size:15px;">' . \RadioCRM\RadioUiIcons::svg('mail', 15) . ' Send Client Notification Email</strong>';
            echo '<button type="button" onclick="window.radioToggleEmailModal(false)" style="background:none;border:none;color:#ffffff;font-size:18px;cursor:pointer;">&times;</button>';
            echo '</div>';
            echo '<form method="POST" action="index.php?entryPoint=send_radio_client_email" style="padding:20px;margin:0;">';
            echo '<input type="hidden" name="record" value="' . $idEsc . '" />';
            echo '<div style="margin-bottom:14px;">';
            echo '<label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;">Email Type</label>';
            echo '<select name="type" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px;">';
            echo '<option value="approval">Creative Script &amp; Audio Approval Request</option>';
            echo '<option value="affidavit">Official Broadcast Affidavit (Proof of Performance)</option>';
            echo '</select>';
            echo '</div>';
            echo '<div style="margin-bottom:16px;">';
            echo '<label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;">Recipient Email Address</label>';
            echo '<input type="email" name="email" value="' . $defaultEmailEsc . '" placeholder="client@advertiser.com" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px;" />';
            echo '<div style="font-size:11px;color:#64748b;margin-top:4px;">Leave blank to auto-use the linked Quote Billing Contact / Account email.</div>';
            echo '</div>';
            echo '<div class="rc-modal-actions" style="display:flex;justify-content:flex-end;gap:8px;">';
            echo '<button type="button" onclick="window.radioToggleEmailModal(false)" style="padding:8px 14px;background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;border-radius:6px;font-weight:600;font-size:13px;cursor:pointer;">Cancel</button>';
            echo '<button type="submit" style="padding:8px 16px;background:' . $primaryColor . ';color:#ffffff;border:none;border-radius:6px;font-weight:600;font-size:13px;cursor:pointer;">Send Notification</button>';
            echo '</div>';
            echo '</form>';
            echo '</div>';
            echo '</div>';

            echo '</div>';
        }

        parent::display();
    }
}
