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
                image.dataset.fallbackSrc = fallbackSrc;

                if (image.getAttribute('src') !== preferredSrc) {
                    image.setAttribute('src', preferredSrc);
                }
            }
        });
    };

    initProviderImages();

    if (!licenseInput) {
        return;
    }

    var connectedRows = [];

    if (sandboxInput) {
        var sandboxRow = sandboxInput.closest('.control-group, .control-wrapper, .mb-3, .field-spacer, .form-group');

        if (!sandboxRow) {
            sandboxRow = sandboxInput.closest('fieldset, .controls, .control-field');
        }

        if (sandboxRow) {
            connectedRows.push(sandboxRow);
        }
    }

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
