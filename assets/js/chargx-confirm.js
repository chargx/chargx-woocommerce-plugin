(function() {
    "use strict";

    if (typeof chargx_confirm_params === 'undefined') {
        return;
    }

    var statusUrl = chargx_confirm_params.status_url;
    var pollInterval = 2000;
    // Stop before the server-side poll window (5 minutes) closes.
    var pollTimeout = 4 * 60 * 1000;
    var pollTimer = null;
    var pollStartedAt = 0;
    var countdownTotal = 5;
    var countdownSeconds = countdownTotal;
    var confirmed = false;
    var countdownTimer = null;

    var overlay = document.getElementById('chargx-confirm-overlay');
    var confirmSection = document.getElementById('chargx-confirm');
    var finalizingSection = document.getElementById('chargx-finalizing');
    var confirmBtn = document.getElementById('chargx-confirm-btn');
    var countdownEl = document.getElementById('chargx-countdown');
    var countdownBar = document.getElementById('chargx-countdown-bar');
    var timeoutSection = document.getElementById('chargx-timeout');
    var timeoutCloseBtn = document.getElementById('chargx-timeout-close');

    document.body.classList.add('chargx-confirm-open');

    function updateCountdown(seconds) {
        countdownEl.textContent = chargx_confirm_params.countdown_label + ' ' + seconds;
        countdownBar.style.width = ((seconds / countdownTotal) * 100) + '%';
    }

    function refreshThankYouPage() {
        var url = new URL(window.location.href);
        url.searchParams.delete('chargx_confirm');
        window.location.replace(url.toString());
    }

    function closeOverlay() {
        overlay.parentNode.removeChild(overlay);
        document.body.classList.remove('chargx-confirm-open');
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function showTimeout() {
        stopPolling();
        finalizingSection.classList.remove('is-active');
        timeoutSection.classList.add('is-active');
    }

    function checkStatus() {
        if (Date.now() - pollStartedAt > pollTimeout) {
            showTimeout();
            return;
        }
        // POST + no-store: page caches (e.g. Cloudflare "Cache Everything") must not answer for the order.
        fetch(statusUrl, { method: 'POST', cache: 'no-store', credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.completed || data.failed) {
                    stopPolling();
                    refreshThankYouPage();
                }
            })
            .catch(function(err) {
                console.error('checkStatus. error', err);
            });
    }

    function startPolling() {
        pollStartedAt = Date.now();
        checkStatus();
        pollTimer = setInterval(checkStatus, pollInterval);
    }

    function confirmTransaction() {
        if (confirmed) {
            return;
        }
        confirmed = true;

        if (countdownTimer) {
            clearInterval(countdownTimer);
            countdownTimer = null;
        }

        confirmBtn.disabled = true;
        confirmSection.classList.add('is-hidden');
        finalizingSection.classList.add('is-active');
        startPolling();
    }

    updateCountdown(countdownSeconds);
    countdownTimer = setInterval(function() {
        countdownSeconds -= 1;
        if (countdownSeconds <= 0) {
            confirmTransaction();
            return;
        }
        updateCountdown(countdownSeconds);
    }, 1000);

    confirmBtn.addEventListener('click', confirmTransaction);
    timeoutCloseBtn.addEventListener('click', closeOverlay);
})();
