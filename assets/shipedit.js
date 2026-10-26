(function () {
  var Busy =
    typeof ShipEditBusy !== "undefined"
      ? ShipEditBusy
      : {
          beginBusy: function (state) {
            if (!state || state.inFlight) return false;
            state.inFlight = true;
            return true;
          },
          endBusy: function (state) {
            if (state) state.inFlight = false;
          },
          shouldApplyErrorMessage: function (opts) {
            var o = opts || {};
            if (
              o.successVisible &&
              o.status === 409 &&
              o.errorCode === "order_busy"
            ) {
              return false;
            }
            return true;
          },
        };

  function parseConfig(el) {
    try {
      return JSON.parse(el.getAttribute("data-shipedit") || "{}");
    } catch (e) {
      return null;
    }
  }

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        if (k === "className") node.className = attrs[k];
        else if (k === "text") node.textContent = attrs[k];
        else if (k.slice(0, 2) === "on")
          node.addEventListener(k.slice(2).toLowerCase(), attrs[k]);
        else node.setAttribute(k, attrs[k]);
      });
    }
    (children || []).forEach(function (c) {
      if (c == null) return;
      node.appendChild(typeof c === "string" ? document.createTextNode(c) : c);
    });
    return node;
  }

  function showRoot(root) {
    root.classList.add("is-visible");
  }

  function field(labelText, name, value) {
    return el("label", { className: "shipedit-field" }, [
      el("span", { className: "shipedit-field-label", text: labelText }),
      el("input", { name: name, value: value || "", type: "text" }),
    ]);
  }

  function readForm(form) {
    var data = {};
    Array.prototype.forEach.call(form.querySelectorAll("input"), function (input) {
      data[input.name] = input.value;
    });
    return data;
  }

  function setPanelBusy(panelRoot, disabled) {
    Array.prototype.forEach.call(
      panelRoot.querySelectorAll("button"),
      function (btn) {
        btn.disabled = !!disabled;
      },
    );
  }

  async function api(config, path, opts) {
    var url =
      config.apiBaseUrl.replace(/\/$/, "") +
      path +
      (path.indexOf("?") >= 0 ? "&" : "?") +
      "integrationKey=" +
      encodeURIComponent(config.integrationKey);
    var headers = { "Content-Type": "application/json" };
    headers["X-ShipEdit-Integration-Key"] = config.integrationKey;
    if (config.orderKey) {
      headers["X-ShipEdit-Order-Key"] = String(config.orderKey);
    }
    var body = opts && opts.body ? Object.assign({}, opts.body) : undefined;
    if (body && body.orderKey != null) {
      delete body.orderKey;
    }
    var res = await fetch(url, {
      method: (opts && opts.method) || "GET",
      headers: headers,
      body: body ? JSON.stringify(body) : undefined,
    });
    var json = await res.json().catch(function () {
      return {};
    });
    if (!res.ok) {
      // Always prefer the customer sentence; never show a raw error code.
      var customerMsg =
        typeof json.message === "string" && json.message.trim()
          ? json.message.trim()
          : "Something went wrong. Please try again.";
      var err = new Error(customerMsg);
      err.status = res.status;
      err.data = json;
      throw err;
    }
    return json;
  }

  function render(root, config) {
    // Stay display:none until we have real content (avoids loading flicker).
    api(
      config,
      "/api/woo/order?orderId=" + encodeURIComponent(config.orderId),
    )
      .then(function (data) {
        root.textContent = "";
        root.appendChild(el("h3", { text: "Need to change this order?" }));
        var addressOk =
          data.eligibility &&
          data.eligibility.address &&
          data.eligibility.address.ok;
        var cancelOk =
          data.eligibility &&
          data.eligibility.cancel &&
          data.eligibility.cancel.ok;
        if (!addressOk && !cancelOk) {
          var reason =
            (data.eligibility &&
              data.eligibility.address &&
              data.eligibility.address.reason) ||
            (data.eligibility &&
              data.eligibility.cancel &&
              data.eligibility.cancel.reason) ||
            "Changes are no longer available for this order.";
          root.appendChild(el("p", { text: reason }));
          showRoot(root);
          return;
        }

        var rawMins = data.settings && data.settings.editWindowMinutes;
        var minsNum =
          rawMins === "" || rawMins == null ? NaN : Number(rawMins);
        var windowPhrase;
        if (!isNaN(minsNum) && minsNum === 0) {
          windowPhrase = "for a short time after placing the order";
        } else if (!isNaN(minsNum) && minsNum === 1) {
          windowPhrase = "within 1 minute of placing the order";
        } else if (!isNaN(minsNum) && minsNum > 1) {
          windowPhrase =
            "within " + minsNum + " minutes of placing the order";
        } else {
          windowPhrase = "for a short time after placing the order";
        }
        root.appendChild(
          el("p", {
            text:
              "You can update the shipping address or cancel " +
              windowPhrase +
              ", while it is still unfulfilled.",
          }),
        );

        var actions = el("div", { className: "shipedit-actions" });
        var msg = el("p", { className: "shipedit-msg" });
        var formWrap = el("div", { className: "shipedit-form" });
        var busy = { inFlight: false };
        var successVisible = false;

        function runMutation(pendingLabel, requestFn, onSuccess) {
          if (!Busy.beginBusy(busy)) return;
          setPanelBusy(root, true);
          msg.textContent = pendingLabel;
          msg.className = "shipedit-msg";
          Promise.resolve()
            .then(requestFn)
            .then(function (res) {
              successVisible = true;
              onSuccess(res);
            })
            .catch(function (err) {
              var code =
                err && err.data && typeof err.data.error === "string"
                  ? err.data.error
                  : undefined;
              if (
                !Busy.shouldApplyErrorMessage({
                  successVisible: successVisible,
                  status: err && err.status,
                  errorCode: code,
                })
              ) {
                return;
              }
              successVisible = false;
              msg.textContent = err.message;
              msg.className = "shipedit-msg shipedit-error";
            })
            .then(function () {
              Busy.endBusy(busy);
              setPanelBusy(root, false);
            });
        }

        if (addressOk) {
          var changeBtn = el("button", {
            type: "button",
            className: "shipedit-primary",
            text: "Change address",
            onClick: function () {
              if (busy.inFlight) return;
              actions.hidden = true;
              formWrap.hidden = false;
            },
          });
          actions.appendChild(changeBtn);
          var addr = (data.order && data.order.shippingAddress) || {};
          var form = el("form", null, [
            field("First name", "firstName", addr.firstName),
            field("Last name", "lastName", addr.lastName),
            field("Address", "address1", addr.address1),
            field("Address line 2", "address2", addr.address2),
            field("City", "city", addr.city),
            field("State / province", "province", addr.province),
            field("Postal code", "zip", addr.zip),
            field("Country (code)", "country", addr.country),
            field("Phone", "phone", addr.phone),
            el("div", { className: "shipedit-actions" }, [
              el("button", {
                type: "submit",
                className: "shipedit-primary",
                text: "Save address",
              }),
              el("button", {
                type: "button",
                className: "shipedit-ghost",
                text: "Cancel",
                onClick: function () {
                  if (busy.inFlight) return;
                  formWrap.hidden = true;
                  actions.hidden = false;
                },
              }),
            ]),
          ]);
          form.addEventListener("submit", function (ev) {
            ev.preventDefault();
            var fields = readForm(form);
            runMutation(
              "Saving...",
              function () {
                return api(config, "/api/woo/order/address", {
                  method: "POST",
                  body: {
                    orderId: config.orderId,
                    orderKey: config.orderKey,
                    address: fields,
                  },
                });
              },
              function () {
                msg.textContent =
                  "Address updated. Refresh to see it everywhere.";
                msg.className = "shipedit-msg shipedit-ok";
                formWrap.hidden = true;
                actions.hidden = false;
              },
            );
          });
          formWrap.appendChild(form);
          formWrap.hidden = true;
        }

        if (cancelOk) {
          actions.appendChild(
            el("button", {
              type: "button",
              className: "shipedit-danger",
              text: "Cancel order",
              onClick: function () {
                if (busy.inFlight) return;
                if (!window.confirm("Cancel this order?")) return;
                runMutation(
                  "Cancelling...",
                  function () {
                    return api(config, "/api/woo/order/cancel", {
                      method: "POST",
                      body: {
                        orderId: config.orderId,
                        orderKey: config.orderKey,
                      },
                    });
                  },
                  function (res) {
                    var outcome = res && res.refundOutcome;
                    if (outcome === "refunded") {
                      msg.textContent =
                        "Order cancelled. Your refund has been issued.";
                    } else if (outcome === "manual_refund_needed") {
                      msg.textContent =
                        "Order cancelled. The store will process your refund.";
                    } else {
                      msg.textContent = "Order cancelled.";
                    }
                    msg.className = "shipedit-msg shipedit-ok";
                    actions.hidden = true;
                    formWrap.hidden = true;
                  },
                );
              },
            }),
          );
        }

        root.appendChild(actions);
        root.appendChild(formWrap);
        root.appendChild(msg);
        showRoot(root);
      })
      .catch(function () {
        // Stay hidden when billing has lapsed (planRequired) or on
        // network/CORS/auth failures (no flicker / no inactive copy).
        root.textContent = "";
      });
  }

  function boot() {
    var root = document.getElementById("shipedit-root");
    if (!root) return;
    var config = parseConfig(root);
    if (!config || !config.apiBaseUrl || !config.integrationKey) return;
    render(root, config);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
