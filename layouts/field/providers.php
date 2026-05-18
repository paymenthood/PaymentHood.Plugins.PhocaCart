<?php
/**
 * Supported gateways field layout — renders all available provider icons.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

$providers = is_array($displayData['providers'] ?? null) ? $displayData['providers'] : [];
$emptyText = htmlspecialchars((string) ($displayData['emptyText'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<div class="card mb-3 ph-providers-card ph-card-connected">
    <div class="card-body ph-providers-card-body">
        <?php if (!empty($providers)) : ?>
        <div class="ph-providers-grid">
        <?php foreach ($providers as $provider) : ?>
            <?php if (!is_array($provider)) { continue; } ?>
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
                    data-fallback-src="<?= $iconDark !== '' ? $iconDark : $iconLight; ?>"
                    class="ph-provider-art"
                    alt="<?= $name; ?>"
                    loading="eager"
                    decoding="async"
                    onerror="if (this.dataset.fallbackSrc && this.dataset.fallbackSrc !== this.src) { this.src = this.dataset.fallbackSrc; this.dataset.fallbackSrc = ''; }"
                >
            </div>
        <?php endforeach; ?>
        </div>
        <?php else : ?>
        <p class="ph-providers-empty"><?= $emptyText; ?></p>
        <?php endif; ?>
    </div>
</div>