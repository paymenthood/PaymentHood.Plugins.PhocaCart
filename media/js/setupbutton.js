document.addEventListener('DOMContentLoaded', function () {
    var licenseInput = document.querySelector('input[name="jform[params][license_id]"]');
    var sandboxInput = document.querySelector('input[name="jform[params][sandbox]"]');

    var isDarkTheme = function () {
        var root = document.documentElement;

        if (root.getAttribute('data-bs-theme') === 'dark' || document.body.classList.contains('joomla-color-scheme-dark')) {
            return true;
        }

        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    };

    var initProviderImages = function () {
        var useDark = isDarkTheme();

        document.querySelectorAll('.ph-provider-art').forEach(function (image) {
            var lightSrc = image.dataset.lightSrc || '';
            var darkSrc = image.dataset.darkSrc || '';
            var preferredSrc = useDark ? (darkSrc || lightSrc) : (lightSrc || darkSrc);
            var fallbackSrc = useDark ? (lightSrc || '') : (darkSrc || '');

            if (preferredSrc) {
                image.style.display = '';
                var item = image.closest('.ph-provider-item');

                if (item) {
                    item.style.display = '';
                }

                image.dataset.fallbackSrc = fallbackSrc;

                if (image.getAttribute('src') !== preferredSrc) {
                    image.setAttribute('src', preferredSrc);
                }
            }
        });
    };

    var initCardRows = function () {
        var label = document.querySelector('input[name="jform[params][sandbox]"]');
        var labelRow = label ? label.closest('.control-group') : null;
        var labelColumn = labelRow ? labelRow.querySelector('.control-label') : null;

        if (labelColumn) {
            document.documentElement.style.setProperty('--ph-paymenthood-label-offset', labelColumn.offsetWidth + 'px');
        }

        document.querySelectorAll('.ph-card-connected, .ph-card-disconnected, .ph-providers-card, .ph-log-card').forEach(function (card) {
            var row = card.closest('.control-group');

            if (row) {
                row.classList.add('ph-paymenthood-control-group');

                if (!row.querySelector('.control-label label') && !card.classList.contains('ph-providers-card') && !card.classList.contains('ph-log-card') && (card.classList.contains('ph-card-connected') || card.classList.contains('ph-card-disconnected'))) {
                    row.classList.add('ph-paymenthood-setup-control-group');
                }
            }
        });

        [
            'sandbox',
            'setup_button',
            'providers_overview',
            'order_status_success',
            'order_status_pending',
            'order_status_failed',
            'order_status_cancelled',
            'log_viewer'
        ].forEach(function (fieldName) {
            var field = document.querySelector('[name="jform[params][' + fieldName + ']"]');
            var row = field ? field.closest('.control-group') : null;

            if (row) {
                row.classList.add('ph-paymenthood-control-group');
            }
        });
    };

    initCardRows();
    initProviderImages();

    if (!licenseInput) {
        return;
    }

    var connectedRows = [];

    document.querySelectorAll('.ph-connected-only').forEach(function (element) {
        var row = element.closest('.control-group, .control-wrapper, .mb-3, .field-spacer, .form-group');

        if (!row) {
            row = element.closest('fieldset, .controls, .control-field');
        }

        if (row) {
            connectedRows.push(row);
        }
    });

    var syncVisibility = function () {
        var isConnected = licenseInput.value.trim() !== '';
        connectedRows.forEach(function (row) {
            row.style.display = isConnected ? '' : 'none';
        });
    };

    syncVisibility();

    var observer = new MutationObserver(syncVisibility);
    observer.observe(licenseInput, {
        attributes: true,
        attributeFilter: ['value']
    });

    licenseInput.addEventListener('change', syncVisibility);
});
