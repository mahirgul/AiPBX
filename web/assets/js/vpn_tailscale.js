(function () {
    var installing = document.getElementById('tsInstalling');
    if (!installing) return;
    // A plain GET: reloading would send the form again.
    setTimeout(function () {
        if (document.body.contains(installing)) window.location.assign('/vpn-client?tab=tailscale');
    }, 5000);
})();
