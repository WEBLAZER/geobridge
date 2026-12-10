(function($) {
    'use strict';

    $(document).ready(function() {
        var $btnSync     = $('#btn-start-sync');
        var $syncSpinner = $('#sync-spinner');
        var $progressBox = $('#sync-progress-container');
        var $progressFill= $('#sync-progress-fill');
        var $progressTxt = $('#sync-progress-text');
        var $progressPct = $('#sync-progress-percent');
        var $console     = $('#sync-console');

        function logConsole(msg) {
            $console.show();
            var line = $('<div>').text('[' + new Date().toLocaleTimeString() + '] ' + msg);
            $console.append(line);
            $console.scrollTop($console[0].scrollHeight);
        }

        /* 1. Synchronisation par lots AJAX */
        function runBatch(offset) {
            $.ajax({
                url: geoLlmsData.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'geo_llms_batch_sync',
                    nonce: geoLlmsData.nonce,
                    offset: offset
                },
                success: function(res) {
                    if (!res.success) {
                        logConsole((geoLlmsData.i18n.errorPrefix || 'ERROR: ') + (res.data ? res.data.message : (geoLlmsData.i18n.unknownError || 'Unknown error.')));
                        $btnSync.prop('disabled', false);
                        $syncSpinner.removeClass('is-active');
                        return;
                    }

                    var data = res.data;
                    $progressFill.css('width', data.percent + '%');
                    $progressPct.text(data.percent + '%');
                    $progressTxt.text(data.message);
                    logConsole(data.message);

                    if (!data.completed) {
                        runBatch(data.offset);
                    } else {
                        $btnSync.prop('disabled', false).text(geoLlmsData.i18n.syncDone || 'Synchronization complete!');
                        $syncSpinner.removeClass('is-active');
                        setTimeout(function() {
                            location.reload();
                        }, 1200);
                    }
                },
                error: function(xhr, status, error) {
                    logConsole((geoLlmsData.i18n.networkError || 'NETWORK ERROR: ') + error);
                    $btnSync.prop('disabled', false);
                    $syncSpinner.removeClass('is-active');
                }
            });
        }

        $btnSync.on('click', function(e) {
            e.preventDefault();
            if ($btnSync.is(':disabled')) return;

            $btnSync.prop('disabled', true);
            $syncSpinner.addClass('is-active');
            $progressBox.show();
            $progressFill.css('width', '0%');
            $progressPct.text('0%');
            $progressTxt.text(geoLlmsData.i18n.initializing || 'Initializing...');
            $console.empty();

            logConsole(geoLlmsData.i18n.startingBatch || 'Starting batch synchronization...');
            runBatch(0);
        });

        /* 2. Déverrouillage dynamique des CPT marqués Yoast noindex */
        $(document).on('change', '#geo-ignore-yoast-noindex', function() {
            var ignoreYoast = $(this).is(':checked');
            $('label.geo-post-type-option[data-yoast-noindex="1"]').each(function() {
                var $label = $(this);
                var $input = $label.find('input[type="checkbox"]');
                if (ignoreYoast) {
                    $label.removeClass('is-yoast-noindex');
                    $input.prop('disabled', false).removeAttr('disabled');
                } else {
                    $label.addClass('is-yoast-noindex');
                    $input.prop('checked', false).prop('disabled', true);
                }
            });
        });
    });
})(jQuery);
