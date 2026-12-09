/* Acknowledge notifications only after the actual inbox becomes visible.
 * No state-changing GET; the normal form remains usable without JavaScript. */
(function () {
    'use strict';
    var form = document.querySelector('form[data-auto-notification-read="1"]');
    if (!form) return;
    var sent = false;
    function acknowledge() {
        if (sent || document.prerendering || document.visibilityState === 'hidden') return;
        sent = true;
        var flag = document.createElement('input');
        flag.type = 'hidden';
        flag.name = 'auto_read';
        flag.value = '1';
        form.appendChild(flag);
        // POST then redirect to the inbox; badges are regenerated from persisted SQL state.
        form.submit();
    }
    document.addEventListener('visibilitychange', acknowledge);
    document.addEventListener('prerenderingchange', acknowledge);
    // Deferred execution also covers opening the inbox from a direct link.
    acknowledge();
})();
