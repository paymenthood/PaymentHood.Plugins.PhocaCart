<?php
/**
 * Supported gateways field layout.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

use function htmlspecialchars;
use function is_array;

$providers = $displayData['providers'] ?? [];
?>
<div class="ph-providers-card">
    <div class="ph-providers-card-body">
        <div class="ph-providers-grid">
        <?php foreach ($providers as $provider) : ?>
            <?php if (!is_array($provider)) {
                continue;
            } ?>
            <?php
            $name = htmlspecialchars((string) ($provider['provider'] ?? ''), ENT_QUOTES, 'UTF-8');
            $iconLight = htmlspecialchars((string) ($provider['iconUri1'] ?? ''), ENT_QUOTES, 'UTF-8');
            $iconDark = htmlspecialchars((string) ($provider['iconUri2'] ?? ''), ENT_QUOTES, 'UTF-8');

            if ($iconLight === '' && $iconDark === '') {
                continue;
            }
            ?>
        <div class="ph-provider-item" title="<?= $name; ?>">
            <img
                src="<?= $iconLight !== '' ? $iconLight : $iconDark; ?>"
                data-light-src="<?= $iconLight; ?>"
                data-dark-src="<?= $iconDark; ?>"
                data-fallback-src=""
                class="ph-provider-art"
                alt="<?= $name; ?>"
                onerror="if (this.dataset.fallbackSrc && this.dataset.fallbackSrc !== this.src) { this.src = this.dataset.fallbackSrc; this.dataset.fallbackSrc = ''; } else { this.style.display = 'none'; }"
            >
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>