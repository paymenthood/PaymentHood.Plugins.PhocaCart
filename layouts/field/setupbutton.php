<?php
/**
 * Setup button field layout — renders the project the shop is connected to,
 * its Sandbox and Live gateway cards, and the connect and disconnect buttons.
 *
 * The buttons are not submit buttons and sit in no form of their own: they are inside
 * Joomla's settings form. setupbutton.js posts a small form of its own for them, with
 * Joomla's form token and nothing else.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

$refreshUrl      = htmlspecialchars((string) ($displayData['refreshUrl'] ?? ''), ENT_QUOTES, 'UTF-8');
$isConnected     = !empty($displayData['isConnected']);
$needsReconnect  = !empty($displayData['needsReconnect']);
$isEnabled       = !empty($displayData['isEnabled']);
$isLocalhost     = !empty($displayData['isLocalhost']);
$connectUrl      = (string) ($displayData['connectUrl'] ?? '');
$disconnectUrl   = (string) ($displayData['disconnectUrl'] ?? '');
$formToken       = (string) ($displayData['formToken'] ?? '');
$project         = is_array($displayData['project'] ?? null) ? $displayData['project'] : [];
$logoLight       = (string) ($displayData['logoLight'] ?? '');
$logoDark        = (string) ($displayData['logoDark'] ?? '');
$apps            = is_array($displayData['apps'] ?? null) ? $displayData['apps'] : [];
$text            = $displayData['text'] ?? [];

$connectText           = (string) ($text['connect'] ?? 'Connect');
$connectAnotherText    = (string) ($text['connectAnother'] ?? 'Connect to another project');
$disconnectText        = (string) ($text['disconnect'] ?? 'Disconnect');
$disconnectConfirmText = (string) ($text['disconnectConfirm'] ?? 'Disconnect this shop?');
$enableFirstText       = (string) ($text['enableFirst'] ?? 'Enable this plugin and save it before you connect.');
$manageText            = (string) ($text['manage'] ?? 'Manage Gateways');
$setupText             = (string) ($text['setup'] ?? 'Complete Setup');
$connectedToText       = (string) ($text['connectedTo'] ?? 'Connected to project %s');
$projectIdText         = (string) ($text['projectId'] ?? 'Project ID');
$liveAppIdText         = (string) ($text['liveAppId'] ?? 'Live app ID');
$sandboxAppIdText      = (string) ($text['sandboxAppId'] ?? 'Sandbox app ID');
$notConnectedText      = (string) ($text['notConnected'] ?? 'Not connected');
$setupCompleteText     = (string) ($text['setupComplete'] ?? 'Setup complete');
$setupIncompleteText   = (string) ($text['setupIncomplete'] ?? 'Setup incomplete');
$noGatewayForText      = (string) ($text['noGatewayFor'] ?? 'No gateway takes %s');
$inactiveText          = (string) ($text['inactive'] ?? 'Inactive: its project is unpaid or closed');
$unreachableText       = (string) ($text['unreachable'] ?? 'Cannot read the app at PaymentHood');
$setupRequiredText     = (string) ($text['setupRequired'] ?? 'Setup required');
$reconnectText         = (string) ($text['reconnect'] ?? 'Reconnect to PaymentHood');
$reconnectNoticeText   = (string) ($text['reconnectNotice'] ?? '');
$sandboxText           = (string) ($text['sandbox'] ?? 'Sandbox');
$liveText              = (string) ($text['live'] ?? 'Live');
$eventsMissingText     = (string) ($text['eventsMissing'] ?? 'Its events are not registered: connect again');
$eventsMissingHelpText = (string) ($text['eventsMissingHelp'] ?? '');

$logoLightEscaped = htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8');
$logoDarkEscaped  = htmlspecialchars($logoDark, ENT_QUOTES, 'UTF-8');

// What a connect button carries: where to post, and the name of Joomla's form token.
$connectAttributes    = ' data-ph-post-url="' . htmlspecialchars($connectUrl, ENT_QUOTES, 'UTF-8') . '"'
    . ' data-ph-token="' . htmlspecialchars($formToken, ENT_QUOTES, 'UTF-8') . '"'
    . ($isEnabled ? '' : ' disabled');
$disconnectAttributes = ' data-ph-post-url="' . htmlspecialchars($disconnectUrl, ENT_QUOTES, 'UTF-8') . '"'
    . ' data-ph-token="' . htmlspecialchars($formToken, ENT_QUOTES, 'UTF-8') . '"'
    . ' data-ph-confirm="' . htmlspecialchars($disconnectConfirmText, ENT_QUOTES, 'UTF-8') . '"'
    . ($isEnabled ? '' : ' disabled');

$projectName         = (string) ($project['name'] ?? '');
$projectId           = (string) ($project['id'] ?? '');
$projectLiveAppId    = (string) ($project['liveAppId'] ?? '');
$projectSandboxAppId = (string) ($project['sandboxAppId'] ?? '');

// "Connected to project {name}", the name in bold; a project without a name is named by its id.
// A translation that lost its %s still gets the name, at its end.
$projectNameHtml = '<strong>' . htmlspecialchars($projectName !== '' ? $projectName : $projectId, ENT_QUOTES, 'UTF-8') . '</strong>';
$connectedToHtml = strpos($connectedToText, '%s') !== false
    ? str_replace('%s', $projectNameHtml, htmlspecialchars($connectedToText, ENT_QUOTES, 'UTF-8'))
    : htmlspecialchars($connectedToText, ENT_QUOTES, 'UTF-8') . ' ' . $projectNameHtml;
?>
<?php if (!$isEnabled) : ?>
<div class="alert alert-warning mb-3" style="max-width:720px" role="alert">
    <?= htmlspecialchars($enableFirstText, ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php endif; ?>

<?php if ($isLocalhost && $isConnected) : ?>
<div class="alert alert-warning d-flex align-items-start gap-3 mb-3" style="max-width:720px;border:1.5px solid #f59e0b;background:#fffbeb;border-radius:10px" role="alert">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;width:20px;height:20px;color:#b45309;margin-top:2px"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    <div>
        <strong style="color:#92400e">Webhook delivery unavailable</strong>
        <p class="mb-1" style="font-size:13px;color:#78350f;margin-top:4px">
            Your Joomla site is running on <strong>localhost</strong>. PaymentHood webhook notifications cannot reach a local/private network address, so its events address cannot be registered and the checkout does not offer PaymentHood.
        </p>
        <p class="mb-0" style="font-size:13px;color:#78350f">
            To receive webhooks, deploy your site to a public URL or use a tunnel such as Cloudflare Tunnel or ngrok.
        </p>
        <a href="https://www.paymenthood.com/docs/test-your-checkout/#local-store" target="_blank" rel="noopener noreferrer" style="font-size:13px;font-weight:600;color:#b45309;text-decoration:underline;margin-top:6px;display:inline-block">
            Learn how to set up a Cloudflare Tunnel &rarr;
        </a>
    </div>
</div>
<?php endif; ?>

<?php if (!$isConnected) : ?>
<div class="card mb-3 ph-card-disconnected">
    <div class="card-header ph-card-disconnected-header d-flex align-items-center gap-3 fw-semibold">
        <div class="ph-logo-wrap">
                <img
                    src="<?= $logoLightEscaped; ?>"
                    class="ph-logo ph-logo--on-light ph-lazy-image"
                    alt="PaymentHood"
                    loading="eager"
                    decoding="async"
                >
                <img
                    src="<?= $logoDarkEscaped; ?>"
                    class="ph-logo ph-logo--on-dark ph-lazy-image"
                    alt=""
                    loading="eager"
                    decoding="async"
                >
            </div>
        <span class="ph-card-disconnected-title"><?= htmlspecialchars($needsReconnect ? $reconnectText : $setupRequiredText, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <div class="card-body ph-card-disconnected-body">
        <?php if ($needsReconnect) : ?>
        <p class="ph-reconnect-notice"><?= htmlspecialchars($reconnectNoticeText, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
        <button type="button" class="btn btn-primary ph-connect-action"<?= $connectAttributes; ?>>
            &#128279;&nbsp;<?= htmlspecialchars($needsReconnect ? $reconnectText : $connectText, ENT_QUOTES, 'UTF-8'); ?>
        </button>
    </div>
</div>
<?php else : ?>
<?php
$isProjectExpired = !empty($displayData['isProjectExpired']);
$renewUrl         = htmlspecialchars((string) ($displayData['renewUrl'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<?php if ($isProjectExpired && $renewUrl !== '') : ?>
<div class="alert alert-danger ph-project-expired d-flex align-items-start gap-3 mb-3" style="max-width:720px;border:1.5px solid #fca5a5;background:#fef2f2;border-radius:10px" role="alert">
    <style>.ph-project-expired.alert::before{display:none!important;content:none!important}</style>
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;width:20px;height:20px;color:#dc2626;margin-top:2px"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    <div>
        <strong style="color:#991b1b">PaymentHood Project Expired</strong>
        <p class="mb-2" style="font-size:13px;color:#7f1d1d;margin-top:4px;line-height:1.5">
            Your PaymentHood app is inactive. Renew the project to restore checkout and admin actions.
        </p>
        <a href="<?= $renewUrl; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-danger" style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:600;border-radius:8px">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
            Renew PaymentHood Project
        </a>
    </div>
</div>
<?php endif; ?>
<div class="card mb-3 ph-card-connected ph-connected-hub">
    <div class="card-header ph-card-connected-header d-flex align-items-center gap-3 fw-semibold">
        <div class="ph-logo-wrap">
            <img
                src="<?= $logoLightEscaped; ?>"
                class="ph-logo ph-logo--on-light ph-lazy-image"
                alt="PaymentHood"
                loading="eager"
                decoding="async"
            >
            <img
                src="<?= $logoDarkEscaped; ?>"
                class="ph-logo ph-logo--on-dark ph-lazy-image"
                alt=""
                loading="eager"
                decoding="async"
            >
        </div>
        <span class="ph-card-connected-title"><?= $connectedToHtml; ?></span>
    </div>
    <div class="card-body ph-card-connected-body">
<dl class="ph-project-details">
    <dt><?= htmlspecialchars($projectIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($projectId, ENT_QUOTES, 'UTF-8'); ?></dd>
    <dt><?= htmlspecialchars($liveAppIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($projectLiveAppId, ENT_QUOTES, 'UTF-8'); ?></dd>
    <dt><?= htmlspecialchars($sandboxAppIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($projectSandboxAppId, ENT_QUOTES, 'UTF-8'); ?></dd>
</dl>
<div class="ph-gateway-apps">
<?php foreach ($apps as $app) : ?>
    <?php if (!is_array($app)) { continue; } ?>
    <?php
    $mode       = (string) ($app['mode'] ?? '');
    $modeLabel  = $mode === 'sandbox' ? $sandboxText : $liveText;
    $modeSubtitle = $mode === 'sandbox'
        ? 'Test environment for trial transactions'
        : 'Production environment for real payments';
    $appConnected      = !empty($app['isConnected']);
    $appSetupCompleted = !empty($app['isSetupCompleted']);
    $appUnreachable    = !empty($app['isUnreachable']);
    $appInactive       = !empty($app['isInactive']);
    // the shop's currency, where no gateway of the app takes it: the card names it
    $appCurrency       = preg_match('/^[A-Z]{3}$/D', (string) ($app['currency'] ?? '')) === 1 ? (string) $app['currency'] : '';
    $appEventsMissing  = $appConnected && empty($app['eventsRegistered']);
    $url        = htmlspecialchars((string) ($app['url'] ?? ''), ENT_QUOTES, 'UTF-8');

    // An app whose events were not registered at the connect takes no payment until a reconnect: that comes first.
    if ($appEventsMissing) {
        $statusText  = '';
        $statusLabel = htmlspecialchars($eventsMissingText, ENT_QUOTES, 'UTF-8');
        $statusState = 'incomplete';
        $btnClass    = '';
    } elseif ($appUnreachable) {
        $statusText  = '';
        $statusLabel = htmlspecialchars($unreachableText, ENT_QUOTES, 'UTF-8');
        $statusState = 'incomplete';
        $btnClass    = '';
    } elseif ($appConnected && $appInactive) {
        // its project unpaid or closed: it takes no payment, whatever its gateways
        $statusText  = $manageText;
        $statusLabel = htmlspecialchars($inactiveText, ENT_QUOTES, 'UTF-8');
        $statusState = 'incomplete';
        $btnClass    = 'btn-warning';
    } elseif ($appConnected && $appSetupCompleted) {
        $statusText  = $manageText;
        $statusLabel = htmlspecialchars($setupCompleteText, ENT_QUOTES, 'UTF-8');
        $statusState = 'ready';
        $btnClass    = 'btn-primary';
    } elseif ($appConnected) {
        $statusText  = $setupText;
        $statusLabel = htmlspecialchars($appCurrency !== '' ? sprintf($noGatewayForText, $appCurrency) : $setupIncompleteText, ENT_QUOTES, 'UTF-8');
        $statusState = 'incomplete';
        $btnClass    = 'btn-warning';
    } else {
        $statusText  = $connectText;
        $statusLabel = htmlspecialchars($notConnectedText, ENT_QUOTES, 'UTF-8');
        $statusState = 'disconnected';
        $btnClass    = 'btn-outline-dark';
    }

    $modeIcon = $mode === 'sandbox'
        ? '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2v6.5L4.5 18a2 2 0 0 0 1.7 3h11.6a2 2 0 0 0 1.7-3L14 8.5V2"/><path d="M9 2h6"/><path d="M7 14h10"/></svg>'
        : '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/></svg>';
    ?>
    <div class="ph-gateway-card ph-gateway-card--<?= htmlspecialchars($mode, ENT_QUOTES, 'UTF-8'); ?> ph-gateway-card--<?= $statusState; ?>">
        <div class="ph-gateway-card__accent"></div>
        <div class="ph-gateway-card__body">
            <div class="ph-gateway-card__head">
                <span class="ph-gateway-card__icon"><?= $modeIcon; ?></span>
                <div class="ph-gateway-card__title-wrap">
                    <div class="ph-gateway-card__title"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="ph-gateway-card__subtitle"><?= htmlspecialchars($modeSubtitle, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>
            <div class="ph-gateway-card__status">
                <span class="ph-gateway-card__dot"></span>
                <span class="ph-gateway-card__status-text"><?= $statusLabel; ?></span>
            </div>
            <?php if ($appEventsMissing) : ?>
            <p class="ph-gateway-card__action ph-events-missing mb-0" style="font-size:12px;color:#b45309;margin-top:2px">
                <?= htmlspecialchars($eventsMissingHelpText, ENT_QUOTES, 'UTF-8'); ?>
            </p>
            <?php elseif ($appUnreachable) : ?>
            <p class="ph-gateway-card__action mb-0" style="font-size:12px;color:#b45309;margin-top:2px">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="1" y1="1" x2="23" y2="23"/><path d="M16.72 11.06A10.94 10.94 0 0 1 19 12.55"/><path d="M5 12.55a10.94 10.94 0 0 1 5.17-2.39"/><path d="M10.71 5.05A16 16 0 0 1 22.56 9"/><path d="M1.42 9a15.91 15.91 0 0 1 4.7-2.88"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                PaymentHood could not be reached, or refused the shop's key: see the log
            </p>
            <?php elseif ($appConnected && $url !== '') : ?>
            <a class="btn <?= $btnClass; ?> ph-gateway-card__action" href="<?= $url; ?>" target="_blank" rel="noopener noreferrer">
                <?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8'); ?>
            </a>
            <?php elseif (!$appConnected) : ?>
            <button type="button" class="btn <?= $btnClass; ?> ph-gateway-card__action ph-connect-action"<?= $connectAttributes; ?>>
                <?= htmlspecialchars($connectText, ENT_QUOTES, 'UTF-8'); ?>
            </button>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
</div>
<div class="ph-connect-actions">
    <button type="button" class="btn btn-outline-primary ph-connect-action"<?= $connectAttributes; ?>>
        <?= htmlspecialchars($connectAnotherText, ENT_QUOTES, 'UTF-8'); ?>
    </button>
    <button type="button" class="btn btn-outline-danger ph-connect-action"<?= $disconnectAttributes; ?>>
        <?= htmlspecialchars($disconnectText, ENT_QUOTES, 'UTF-8'); ?>
    </button>
</div>
    </div>
</div>
<?php endif; ?>