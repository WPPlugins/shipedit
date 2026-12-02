/**
 * WooCommerce > ShipEdit Labels page. Rows come from admin-ajax JSON; the PDF
 * is built in the browser with the bundled CnrLabels library.
 * Depends on: assets/vendor/cnr-labels.browser.min.js (CnrLabels),
 * assets/shipedit-labels-core.js (ShipEditLabelsCore), ShipEditLabelsConfig.
 */
(function () {
  "use strict";
  var Core = window.ShipEditLabelsCore;
  var cfg = window.ShipEditLabelsConfig || {};
  if (!Core || !document.getElementById("shipedit-labels-rows")) return;
  Core.ensurePrintOptionsStyles();

  var rows = [];
  var nudge = Core.normalizeNudge(cfg.nudge);
  var origin = { orders: [], manual: false };
  var jobs = [];

  function $(id) {
    return document.getElementById(id);
  }

  function esc(v) {
    return String(v === null || v === undefined ? "" : v)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function setStatus(t) {
    $("shipedit-labels-status").textContent = t || "";
  }

  function setError(t) {
    var box = $("shipedit-labels-error");
    box.querySelector("p").textContent = t || "";
    box.hidden = !t;
  }

  function ajax(action, params, post) {
    var q = new URLSearchParams(params || {});
    q.set("action", action);
    q.set("nonce", cfg.nonce || "");
    var req = post
      ? fetch(cfg.ajaxUrl, { method: "POST", credentials: "same-origin", body: q })
      : fetch(cfg.ajaxUrl + "?" + q.toString(), { credentials: "same-origin" });
    return req
      .then(function (r) {
        return r.json().catch(function () {
          return {};
        });
      })
      .then(function (body) {
        if (!body || body.success !== true) {
          var msg = body && body.data && body.data.message ? body.data.message : "Request failed.";
          throw new Error(msg);
        }
        return body.data;
      });
  }

  function rowName(r) {
    return r.variantTitle ? r.title + " - " + r.variantTitle : r.title;
  }

  function renderResults(found) {
    var body = $("shipedit-labels-results");
    body.innerHTML = "";
    if (!found.length) {
      body.innerHTML = '<tr><td class="description">No products matched.</td></tr>';
      return;
    }
    found.forEach(function (r) {
      var tr = document.createElement("tr");
      tr.innerHTML =
        "<td>" + esc(rowName(r)) + "</td><td>" + esc(r.sku || "No SKU") + "</td><td>" + esc(r.barcode || "") +
        '</td><td><button type="button" class="button">Add</button></td>';
      tr.querySelector("button").addEventListener("click", function () {
        origin.manual = true;
        addRows([r]);
      });
      body.appendChild(tr);
    });
  }

  function addRows(list) {
    list.forEach(function (r) {
      var key = Core.rowKey(r);
      var qty = Math.max(1, Number(r.quantity) || 1);
      var existing = null;
      for (var i = 0; i < rows.length; i++) if (Core.rowKey(rows[i]) === key) existing = rows[i];
      if (existing) existing.quantity = Math.min(Core.MAX_COPIES_PER_ROW, existing.quantity + qty);
      else rows.push(Object.assign({}, r, { quantity: Math.min(Core.MAX_COPIES_PER_ROW, qty) }));
    });
    renderRows();
  }

  function renderRows() {
    var body = $("shipedit-labels-rows");
    body.innerHTML = "";
    if (!rows.length) body.innerHTML = '<tr><td colspan="5" class="description">Nothing added yet.</td></tr>';
    rows.forEach(function (r, i) {
      var tr = document.createElement("tr");
      tr.innerHTML =
        "<td>" + esc(rowName(r)) + "</td><td>" + esc(r.sku || "") + "</td><td>" + esc(r.barcode || "") + "</td>" +
        '<td><input type="number" class="shipedit-labels-qty" min="0" max="' + Core.MAX_COPIES_PER_ROW + '" value="' + r.quantity + '" /></td>' +
        '<td><button type="button" class="button-link">Remove</button></td>';
      tr.querySelector("input").addEventListener("change", function (e) {
        r.quantity = Math.max(0, Math.min(Core.MAX_COPIES_PER_ROW, Math.floor(Number(e.target.value) || 0)));
        e.target.value = String(r.quantity);
        summary();
      });
      tr.querySelector("button").addEventListener("click", function () {
        rows.splice(i, 1);
        renderRows();
      });
      body.appendChild(tr);
    });
    summary();
  }

  function state() {
    return {
      preset: $("shipedit-labels-preset").value,
      startPosition: $("shipedit-labels-start").value,
      source: $("shipedit-labels-source").value === "gtin" ? "gtin" : "sku",
      showPrice: $("shipedit-labels-show-price").checked,
      nudge: nudge,
    };
  }

  function showNotices(notices) {
    $("shipedit-labels-notices").innerHTML = (notices || [])
      .map(function (n) {
        return "<li>" + esc(n.title) + ": " + esc(n.text) + "</li>";
      })
      .join("");
  }

  function summary() {
    var s = state();
    var built = Core.buildLabelItems(rows, { source: s.source, locale: document.documentElement.lang || navigator.language });
    $("shipedit-labels-total").textContent = rows.length ? built.total + " label(s) will print. " : "";
    showNotices(built.notices);
    var preset = Core.presetById(s.preset);
    $("shipedit-labels-start-row").hidden = !(preset && preset.sheet);
    return built;
  }

  function makePdf() {
    setError("");
    var built = summary();
    if (!built.items.length) {
      setError("Add at least one product with a label quantity above 0.");
      return Promise.resolve(null);
    }
    if (!window.CnrLabels) {
      setError("The label library did not load. Reload the page.");
      return Promise.resolve(null);
    }
    return Core.renderLabelPdf(window.CnrLabels, state(), built).then(function (result) {
      showNotices(result.notices);
      if (!result.ok) {
        setError(Core.describeLabelError(result.error, result.built.items));
        return null;
      }
      saveJob(result.built);
      return new Blob([result.bytes], { type: "application/pdf" });
    });
  }

  function setHistoryStatus(t) {
    $("shipedit-labels-history-status").textContent = t || "";
  }

  /** Save a small record of this print job (no PDF). Never blocks printing. */
  function saveJob(built) {
    var payload = Core.jobPayload(state(), built, rows, origin);
    if (!payload) {
      setHistoryStatus("Not saved to History: more than " + Core.MAX_JOB_ITEMS + " items in one job.");
      return;
    }
    ajax("shipedit_labels_job_save", { job: JSON.stringify(payload) }, true).then(loadHistory, function () {
      setHistoryStatus("Could not save this print job to History. Your PDF is fine.");
    });
  }

  function jobDate(createdAt) {
    var d = new Date(String(createdAt).replace(" ", "T") + "Z");
    return isNaN(d.getTime()) ? String(createdAt) : d.toLocaleString();
  }

  function renderHistory() {
    var body = $("shipedit-labels-history");
    body.innerHTML = "";
    if (!jobs.length) {
      body.innerHTML = '<tr><td colspan="5" class="description">No print jobs yet.</td></tr>';
      return;
    }
    jobs.forEach(function (job) {
      var tr = document.createElement("tr");
      tr.innerHTML =
        "<td>" + esc(jobDate(job.createdAt)) + "</td><td>" + esc(Core.sourceText(job)) + "</td><td>" +
        esc(Core.presetLabel(job.preset)) + "</td><td>" + esc(job.labelCount) + "</td>" +
        '<td><button type="button" class="button" data-act="again">Print again</button> ' +
        '<button type="button" class="button" data-act="current">Reprint with current prices</button></td>';
      tr.querySelector('[data-act="again"]').addEventListener("click", function () {
        reprint(job.id, false);
      });
      tr.querySelector('[data-act="current"]').addEventListener("click", function () {
        reprint(job.id, true);
      });
      body.appendChild(tr);
    });
  }

  function loadHistory() {
    return ajax("shipedit_labels_jobs").then(
      function (data) {
        jobs = data.jobs || [];
        renderHistory();
        setHistoryStatus("");
      },
      function (err) {
        setHistoryStatus(err.message);
      }
    );
  }

  /** Rebuild the PDF from a saved job; with current = true, refresh from product data first. */
  function reprint(id, current) {
    if (!window.CnrLabels) {
      setHistoryStatus("The label library did not load. Reload the page.");
      return;
    }
    setHistoryStatus(current ? "Refreshing from current product data..." : "Building the PDF...");
    var win = window.open("", "_blank");
    function fail(text) {
      if (win) win.close();
      setHistoryStatus(text);
    }
    var notes = [];
    ajax(current ? "shipedit_labels_job_refresh" : "shipedit_labels_job", { id: id })
      .then(function (data) {
        var job = data.job;
        var items;
        if (current) {
          var result = Core.refreshedJobItems(job, data.rows, document.documentElement.lang || navigator.language);
          items = result.items;
          notes = result.notices.map(function (n) {
            return n.title + ": " + n.text;
          });
        } else {
          items = Core.savedJobItems(job);
        }
        if (!items.length) return fail("This print job has no labels to print.");
        return Core.renderLabelPdf(window.CnrLabels, {
          preset: job.preset,
          showPrice: job.showPrice,
          startPosition: job.startPosition,
          nudge: nudge,
        }, { items: items, notices: notes.map(function (text) { return { title: "", text: text }; }) }).then(function (result) {
          notes = result.notices.map(function (n) { return n.title ? n.title + ": " + n.text : n.text; });
          if (!result.ok) {
            fail(Core.describeLabelError(result.error, result.built.items));
            return;
          }
          var bytes = result.bytes;
          var url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
          if (win) {
            win.location.href = url;
          } else {
            var a = document.createElement("a");
            a.href = url;
            a.download = "labels-" + job.preset + ".pdf";
            document.body.appendChild(a);
            a.click();
            a.remove();
          }
          setTimeout(function () {
            URL.revokeObjectURL(url);
          }, 60000);
          setHistoryStatus(notes.length ? "Done. " + notes.join(" ") : "Done.");
        });
      })
      .catch(function (err) {
        fail((err && err.message) || "Could not rebuild the PDF.");
      });
  }

  function setNudgeStatus(t) {
    $("shipedit-labels-nudge-status").textContent = t || "";
  }

  function writeNudgeInputs() {
    $("shipedit-labels-nudge-x").value = String(nudge.xMm);
    $("shipedit-labels-nudge-y").value = String(nudge.yMm);
    $("shipedit-labels-nudge-scale").value = String(nudge.scale);
  }

  function applyOffsetRange(nextNudge) {
    var scale = Core.normalizeNudge(nextNudge).scale;
    var range = Core.offsetRange(window.CnrLabels, $("shipedit-labels-preset").value, scale);
    var x = $("shipedit-labels-nudge-x");
    var y = $("shipedit-labels-nudge-y");
    if (x) {
      x.min = String(range.x.min);
      x.max = String(range.x.max);
    }
    if (y) {
      y.min = String(range.y.min);
      y.max = String(range.y.max);
    }
    var hint = $("shipedit-labels-nudge-range");
    if (hint) hint.textContent = Core.offsetRangeHint(range);
    return Core.normalizeNudge(nextNudge, range);
  }

  function syncNudgeChrome() {
    Core.applyNudgeDetails($("shipedit-labels-nudge"), $("shipedit-labels-nudge-summary"), nudge);
  }

  function saveNudge() {
    setNudgeStatus("Saving...");
    ajax("shipedit_labels_nudge_save", { nudge: JSON.stringify(nudge) }, true).then(
      function () {
        setNudgeStatus("Saved for this store.");
      },
      function (err) {
        setNudgeStatus(err.message || "Could not save the adjustment. It still applies on this page.");
      }
    );
  }

  /** Clamp what was typed, show it, and save it for the store. Every print and reprint uses it. */
  function changeNudge(next) {
    nudge = applyOffsetRange(next);
    writeNudgeInputs();
    syncNudgeChrome();
    saveNudge();
  }

  /** Re-clamp after a size change. Save only when the allowed range tightened the values. */
  function reclampNudge() {
    var before = nudge;
    nudge = applyOffsetRange(nudge);
    writeNudgeInputs();
    syncNudgeChrome();
    if (before.xMm !== nudge.xMm || before.yMm !== nudge.yMm) saveNudge();
  }

  function nudgeFromInputs() {
    return {
      xMm: $("shipedit-labels-nudge-x").value,
      yMm: $("shipedit-labels-nudge-y").value,
      scale: $("shipedit-labels-nudge-scale").value,
    };
  }

  function renderTips() {
    $("shipedit-labels-tips").innerHTML = Core.printTips(window.CnrLabels)
      .map(function (t) {
        return "<li>" + esc(t) + "</li>";
      })
      .join("");
  }

  /** One page showing where the selected size prints, using the saved nudge. */
  function printTestPage() {
    setError("");
    if (!window.CnrLabels) {
      setError("The label library did not load. Reload the page.");
      return;
    }
    var win = window.open("", "_blank");
    if (!win) {
      setError("Your browser blocked the new tab. Allow pop-ups for this page and try again.");
      return;
    }
    window.CnrLabels.renderAlignmentPage(Core.alignmentOptions(state())).then(
      function (bytes) {
        var url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
        win.location.href = url;
        setTimeout(function () {
          URL.revokeObjectURL(url);
        }, 60000);
      },
      function (err) {
        win.close();
        setError(Core.describeLabelError(err, []));
      }
    );
  }

  function withPdf(fn) {
    makePdf().then(function (blob) {
      if (!blob) return;
      var url = URL.createObjectURL(blob);
      fn(url);
      setTimeout(function () {
        URL.revokeObjectURL(url);
      }, 60000);
    });
  }

  function setMode(mode) {
    $("shipedit-labels-search-form").hidden = mode !== "search";
    $("shipedit-labels-order-form").hidden = mode !== "order";
    $("shipedit-labels-results").innerHTML = "";
    setStatus("");
  }

  $("shipedit-labels-preset").innerHTML = Core.PRESETS.map(function (p) {
    return '<option value="' + esc(p.id) + '">' + esc(p.label) + "</option>";
  }).join("");
  nudge = applyOffsetRange(nudge);
  writeNudgeInputs();
  syncNudgeChrome();

  document.querySelectorAll('input[name="shipedit-labels-mode"]').forEach(function (el) {
    el.addEventListener("change", function () {
      setMode(el.value);
    });
  });

  $("shipedit-labels-search-form").addEventListener("submit", function (e) {
    e.preventDefault();
    setStatus("Searching...");
    ajax("shipedit_labels_search", { q: $("shipedit-labels-q").value.trim() }).then(
      function (data) {
        renderResults(data.rows || []);
        setStatus("");
      },
      function (err) {
        setStatus(err.message);
      }
    );
  });

  $("shipedit-labels-order-form").addEventListener("submit", function (e) {
    e.preventDefault();
    var ref = $("shipedit-labels-order-ref").value.trim();
    if (!ref) return setStatus("Enter an order number.");
    setStatus("Loading order...");
    ajax("shipedit_labels_order", { ref: ref }).then(
      function (data) {
        var order = data.order;
        var seen = origin.orders.some(function (o) {
          return o.id === order.orderId;
        });
        if (!seen) origin.orders.push({ name: order.name, id: order.orderId });
        rows = Core.replaceOrderRows(rows, order.orderId, order.rows || []);
        renderRows();
        var msg = "Loaded " + order.rows.length + " line item(s) from order " + order.name + ". Loading it again replaces them.";
        if (order.removedLines) msg += " " + order.removedLines + " refunded line(s) skipped.";
        setStatus(msg);
      },
      function (err) {
        setStatus(err.message);
      }
    );
  });

  $("shipedit-labels-clear").addEventListener("click", function () {
    rows = [];
    origin = { orders: [], manual: false };
    renderRows();
  });
  ["shipedit-labels-preset", "shipedit-labels-source", "shipedit-labels-show-price", "shipedit-labels-start"].forEach(function (id) {
    $(id).addEventListener("change", summary);
  });
  $("shipedit-labels-preset").addEventListener("change", reclampNudge);
  ["shipedit-labels-nudge-x", "shipedit-labels-nudge-y", "shipedit-labels-nudge-scale"].forEach(function (id) {
    $(id).addEventListener("change", function () {
      changeNudge(nudgeFromInputs());
    });
  });
  $("shipedit-labels-nudge-reset").addEventListener("click", function () {
    changeNudge(null);
  });
  $("shipedit-labels-test-page").addEventListener("click", printTestPage);
  $("shipedit-labels-download").addEventListener("click", function () {
    withPdf(function (url) {
      var a = document.createElement("a");
      a.href = url;
      a.download = "labels-" + state().preset + ".pdf";
      document.body.appendChild(a);
      a.click();
      a.remove();
    });
  });
  $("shipedit-labels-open").addEventListener("click", function () {
    // Open the tab inside the click so popup blockers allow it, then point it at the PDF.
    var win = window.open("", "_blank");
    if (!win) {
      setError("Your browser blocked the new tab. Use Download PDF instead.");
      return;
    }
    makePdf().then(function (blob) {
      if (!blob) {
        win.close();
        return;
      }
      win.location.href = URL.createObjectURL(blob);
    });
  });

  writeNudgeInputs();
  renderTips();
  renderRows();
  loadHistory();
})();
