/* Keep unread styling while the inbox is open. Acknowledge its snapshot on departure. */
(function () {
    'use strict';
    var form = document.querySelector('form[data-notification-read-on-exit="1"]');
    if (!form) return;
    var viewed = false, submitted = false, navigating = false, reloading = false;
    function noteVisible() {
        if (!document.prerendering && document.visibilityState !== 'hidden') viewed = true;
    }
    function payload() {
        var data = new FormData(form);
        data.set('auto_read', '1');
        return data;
    }
    function fallback() {
        if (!viewed || submitted || reloading) return;
        if (navigator.sendBeacon && navigator.sendBeacon(form.action, payload())) {
            submitted = true;
            return;
        }
        fetch(form.action, {method:'POST',body:payload(),credentials:'same-origin',keepalive:true}).catch(function(){});
    }
    document.addEventListener('visibilitychange', noteVisible);
    document.addEventListener('prerenderingchange', noteVisible);
    noteVisible();
    // A normal same-tab link waits for the SQL update before loading the next page.
    document.addEventListener('click', function (event) {
        if (!viewed || submitted || event.defaultPrevented || event.button !== 0 ||
            event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest && event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        var destination = new URL(link.href, location.href);
        if (destination.origin !== location.origin || destination.pathname.replace(/\/$/,'') === '/thong-bao' ||
            destination.pathname.replace(/\/$/,'') === '/notifications.php') return;
        event.preventDefault();
        if (navigating) return;
        navigating = true;
        fetch(form.action, {method:'POST',body:payload(),credentials:'same-origin',keepalive:true})
            .then(function(response){if(response.ok) submitted=true;})
            .catch(function(){})
            .finally(function(){location.assign(destination.href);});
    });
    form.addEventListener('submit',function(){submitted=true;});
    // Where supported, distinguish reload from departure without marking read.
    if (window.navigation && window.navigation.addEventListener) {
        window.navigation.addEventListener('navigate',function(event){
            reloading = event.navigationType === 'reload';
        });
    }
    // Back, close and other full-page exits: best effort, not on mere tab switching.
    window.addEventListener('pagehide',fallback);
    window.addEventListener('pageshow',function(event){if(event.persisted && submitted) location.reload();});
})();
