(function () {
  function setMsg(root, text, isError) {
    var msg = root.querySelector(".shipedit-msg");
    if (!msg) return;
    msg.hidden = !text;
    msg.textContent = text || "";
    msg.classList.toggle("shipedit-error", !!isError);
    msg.classList.toggle("shipedit-ok", !!text && !isError);
  }

  function onReady(fn) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", fn);
    } else {
      fn();
    }
  }

  onReady(function () {
    var cfg = window.shipeditClaimsStorefront || {};
    document.querySelectorAll(".shipedit-report-damage").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var root = btn.closest(".shipedit-claims-report") || btn.parentElement;
        var orderId = btn.getAttribute("data-order-id") || "";
        if (!orderId || !cfg.ajaxUrl) return;
        btn.disabled = true;
        setMsg(root, (cfg.i18n && cfg.i18n.working) || "Opening claim...", false);
        var body = new FormData();
        body.append("action", "shipedit_customer_claim_link");
        body.append("nonce", cfg.nonce || "");
        body.append("order_id", orderId);
        fetch(cfg.ajaxUrl, {
          method: "POST",
          credentials: "same-origin",
          body: body,
        })
          .then(function (res) {
            return res.json().then(function (data) {
              return { ok: res.ok, data: data };
            });
          })
          .then(function (result) {
            var payload = result.data || {};
            var success = payload.success && payload.data && payload.data.portalUrl;
            if (!success) {
              var err =
                (payload.data && payload.data.message) ||
                (cfg.i18n && cfg.i18n.error) ||
                "Could not start a claim.";
              setMsg(root, err, true);
              btn.disabled = false;
              return;
            }
            window.location.href = payload.data.portalUrl;
          })
          .catch(function () {
            setMsg(
              root,
              (cfg.i18n && cfg.i18n.error) || "Could not start a claim.",
              true
            );
            btn.disabled = false;
          });
      });
    });
  });
})();
