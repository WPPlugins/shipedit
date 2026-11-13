(function () {
  function onReady(fn) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", fn);
    } else {
      fn();
    }
  }

  function syncStatusSaveEnabled() {
    var select = document.getElementById("shipedit-claim-status");
    var btn = document.getElementById("shipedit-claim-status-save");
    if (!select || !btn) return;
    var current = select.getAttribute("data-current-status") || "";
    btn.disabled = select.value === current;
  }

  onReady(function () {
    document.querySelectorAll(".shipedit-copy-portal").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var url = btn.getAttribute("data-url") || "";
        if (!url) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(url).then(
            function () {
              btn.textContent = "Copied";
            },
            function () {
              window.prompt("Copy portal link", url);
            }
          );
        } else {
          window.prompt("Copy portal link", url);
        }
      });
    });

    var statusSelect = document.getElementById("shipedit-claim-status");
    if (statusSelect) {
      syncStatusSaveEnabled();
      statusSelect.addEventListener("change", syncStatusSaveEnabled);
    }
  });
})();
