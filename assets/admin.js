(function($) {
    'use strict';

    $(document).ready(function() {
        var $btnSync     = $('#btn-start-sync');
        var $btnSiteKit  = $('#btn-sync-sitekit');
        var $syncSpinner = $('#sync-spinner');
        var $skSpinner   = $('#sitekit-spinner');
        var $skResult    = $('#sitekit-result-msg');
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

        /* 2. Synchronisation Directe Site Kit */
        $btnSiteKit.on('click', function(e) {
            e.preventDefault();
            if ($btnSiteKit.is(':disabled')) return;

            $btnSiteKit.prop('disabled', true);
            $skSpinner.addClass('is-active');
            $skResult.text(geoLlmsData.i18n.fetchingSk || 'Fetching Search Console and GA4...').css('color', '#2271b1');

            $.ajax({
                url: geoLlmsData.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'geo_llms_sync_sitekit',
                    nonce: geoLlmsData.nonce
                },
                success: function(res) {
                    $skSpinner.removeClass('is-active');
                    $btnSiteKit.prop('disabled', false);

                    if (res.success) {
                        $skResult.text(res.data.message).css('color', '#008a20');
                        setTimeout(function() {
                            location.reload();
                        }, 1500);
                    } else {
                        $skResult.text((res.data ? res.data.message : (geoLlmsData.i18n.unknownError || 'Unknown error.'))).css('color', '#d63638');
                    }
                },
                error: function(xhr, status, error) {
                    $skSpinner.removeClass('is-active');
                    $btnSiteKit.prop('disabled', false);
                    $skResult.text((geoLlmsData.i18n.networkError || 'NETWORK ERROR: ') + error).css('color', '#d63638');
                }
            });
        });

        /* 3. Filtre instantané sur le tableau des contenus */
        var $searchInput = $('#geo-table-search');
        var $rows        = $('#geo-contents-table tbody tr');
        var $countBadge  = $('#visible-count');

        $searchInput.on('input keyup search', function() {
            var q = $.trim($(this).val()).toLowerCase();

            if (!q) {
                $rows.show();
                $countBadge.text($rows.length);
                return;
            }

            var visible = 0;
            $rows.each(function() {
                var searchData = $(this).attr('data-search') || '';
                if (searchData.indexOf(q) !== -1) {
                    $(this).show();
                    visible++;
                } else {
                    $(this).hide();
                }
            });

            $countBadge.text(visible);
        });
    });
})(jQuery);
