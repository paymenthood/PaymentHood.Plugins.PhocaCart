<?php
/**
 * Setup button field layout — renders Sandbox and Live gateway cards.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

$activationError = (string) ($displayData['activationError'] ?? '');
$isConnected     = !empty($displayData['isConnected']);
$setupUrl        = (string) ($displayData['setupUrl'] ?? '');
$logoLight       = (string) ($displayData['logoLight'] ?? '');
$logoDark        = (string) ($displayData['logoDark'] ?? '');
$apps            = is_array($displayData['apps'] ?? null) ? $displayData['apps'] : [];
$text            = $displayData['text'] ?? [];

$connectText       = (string) ($text['connect'] ?? 'Connect');
$manageText        = (string) ($text['manage'] ?? 'Manage Gateways');
$setupText         = (string) ($text['setup'] ?? 'Complete Setup');
$connectedText     = (string) ($text['connected'] ?? 'Connected');
$notConnectedText  = (string) ($text['notConnected'] ?? 'Not connected');
$setupRequiredText = (string) ($text['setupRequired'] ?? 'Setup required');
$sandboxText       = (string) ($text['sandbox'] ?? 'Sandbox');
$liveText          = (string) ($text['live'] ?? 'Live');

$setupUrlEscaped  = htmlspecialchars($setupUrl, ENT_QUOTES, 'UTF-8');
$logoLightEscaped = htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8');
$logoDarkEscaped  = htmlspecialchars($logoDark, ENT_QUOTES, 'UTF-8');
?>
<?php if ($activationError !== '') : ?>
<div class="alert alert-danger alert-dismissible fade show mb-3" role="alert">
    <?= htmlspecialchars($activationError, ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
</div>
<?php endif; ?>

<?php if (!$isConnected) : ?>
<div class="card mb-3 ph-card-disconnected" style="max-width:720px; border:1px solid #000; box-shadow:none">
    <div class="card-header ph-card-disconnected-header d-flex align-items-center gap-3 fw-semibold">
        <div class="ph-logo-wrap">
            <img src="<?= $logoLightEscaped; ?>" class="ph-logo ph-logo-light" alt="Paymenthood">
            <img src="<?= $logoDarkEscaped; ?>" class="ph-logo ph-logo-dark" alt="Paymenthood">
        </div>
        <span class="ph-card-disconnected-title"><?= htmlspecialchars($setupRequiredText, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <div class="card-body ph-card-disconnected-body">
        <a href="<?= $setupUrlEscaped; ?>" class="btn btn-primary">
            &#128279;&nbsp;<?= htmlspecialchars($connectText, ENT_QUOTES, 'UTF-8'); ?>
        </a>
    </div>
</div>
<?php else : ?>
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
    $url        = htmlspecialchars((string) ($app['url'] ?? ''), ENT_QUOTES, 'UTF-8');

    if ($appConnected && $appSetupCompleted) {
        $statusText  = $manageText;
        $statusLabel = htmlspecialchars($modeLabel . ' account has been completed', ENT_QUOTES, 'UTF-8');
        $statusState = 'ready';
        $btnClass    = 'btn-primary';
    } elseif ($appConnected) {
        $statusText  = $setupText;
        $statusLabel = htmlspecialchars($notConnectedText, ENT_QUOTES, 'UTF-8');
        $statusState = 'incomplete';
        $btnClass    = 'btn-warning';
    } else {
        $statusText  = $connectText;
        $statusLabel = htmlspecialchars($notConnectedText, ENT_QUOTES, 'UTF-8');
        $statusState = 'disconnected';
        $btnClass    = 'btn-outline-dark';
    }

    $modeIcon = $mode === 'sandbox'
        ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2v6.5L4.5 18a2 2 0 0 0 1.7 3h11.6a2 2 0 0 0 1.7-3L14 8.5V2"/><path d="M9 2h6"/><path d="M7 14h10"/></svg>'
        : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/></svg>';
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
            <?php if ($appConnected && $url !== '') : ?>
            <a class="btn <?= $btnClass; ?> ph-gateway-card__action" href="<?= $url; ?>" target="_blank" rel="noopener noreferrer">
                <?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8'); ?>
            </a>
            <?php elseif (!$appConnected) : ?>
            <a class="btn <?= $btnClass; ?> ph-gateway-card__action" href="<?= $setupUrlEscaped; ?>">
                <?= htmlspecialchars($connectText, ENT_QUOTES, 'UTF-8'); ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
</div>
<?php endif; ?>