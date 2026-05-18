<?php
/**
 * Setup button field layout.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

use function htmlspecialchars;
use function rtrim;

$activationError = (string) ($displayData['activationError'] ?? '');
$isConnected     = !empty($displayData['isConnected']);
$isSandbox       = !empty($displayData['isSandbox']);
$setupUrl        = (string) ($displayData['setupUrl'] ?? '');
$logoLight       = (string) ($displayData['logoLight'] ?? '');
$logoDark        = (string) ($displayData['logoDark'] ?? '');
$text            = $displayData['text'] ?? [];

$connectText       = (string) ($text['connect'] ?? 'Connect');
$connectedText     = (string) ($text['connected'] ?? 'Connected');
$sandboxText       = (string) ($text['sandbox'] ?? 'Sandbox');
$liveText          = (string) ($text['live'] ?? 'Live');
$setupRequiredText = (string) ($text['setupRequired'] ?? 'Setup required');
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

<?php if ($isConnected) : ?>
<div class="card mb-3 ph-card-connected" style="max-width:720px">
    <div class="card-header ph-card-connected-header d-flex align-items-center gap-3">
        <div class="ph-logo-wrap">
            <img src="<?= $logoLightEscaped; ?>" class="ph-logo ph-logo-light" alt="Paymenthood">
            <img src="<?= $logoDarkEscaped; ?>" class="ph-logo ph-logo-dark" alt="Paymenthood">
        </div>
        <span class="ph-card-connected-title fw-semibold">
            &#10003; <?= htmlspecialchars(rtrim($connectedText, '.'), ENT_QUOTES, 'UTF-8'); ?> &mdash;
            <?php if ($isSandbox) : ?>
            <span class="badge bg-warning text-dark"><?= htmlspecialchars($sandboxText, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php else : ?>
            <span class="badge bg-success"><?= htmlspecialchars($liveText, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php endif; ?>
        </span>
    </div>
</div>
<?php else : ?>
<div class="card mb-3 ph-card-disconnected" style="max-width:720px; border-color:#d8dde3; box-shadow:0 8px 24px rgba(15, 23, 42, 0.06)">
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
<?php endif; ?>