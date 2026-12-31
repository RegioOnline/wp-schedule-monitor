(function () {
    'use strict';

    function refreshStatus() {
        var grid = document.getElementById('wpsm-status-grid');
        if (!grid || typeof wpsmStatus === 'undefined') {
            return;
        }

        var body = new URLSearchParams();
        body.append('action', 'wpsm_status');
        body.append('nonce', wpsmStatus.nonce);

        fetch(wpsmStatus.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        })
            .then(function (response) { return response.json(); })
            .then(function (response) {
                if (!response.success || !response.data || !response.data.html) {
                    return;
                }
                grid.innerHTML = response.data.html;
                grid.classList.remove('wpsm-refreshed');
                void grid.offsetWidth;
                grid.classList.add('wpsm-refreshed');
            })
            .catch(function () {
                // Keep the last known status visible. A later refresh can retry.
            });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (document.getElementById('wpsm-status-grid')) {
            window.setInterval(refreshStatus, Number(wpsmStatus.interval) || 30000);
        }
    });
}());
