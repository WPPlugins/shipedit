/**
 * ShipEdit barcode labels: pure helpers shared by the Shopify admin page and
 * the WooCommerce plugin page. Classic script (global ShipEditLabelsCore) and
 * require()-able for Node tests. No DOM access here.
 *
 * Source of truth: public/shared/barcode-labels-core.js. The Woo plugin copy at
 * plugins/shipedit-woocommerce/assets/shipedit-labels-core.js must stay byte
 * identical (scripts/sync-cnr-labels.mjs copies it; a test checks it).
 */
(function (root, factory) {
  if (typeof module === "object" && module.exports) {
    module.exports = factory();
  } else {
    root.ShipEditLabelsCore = factory();
  }
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
  "use strict";

  var CODE128_MAX = 48;
  var MAX_COPIES_PER_ROW = 500;

  /** Label presets offered in the UI (subset of @cnr/labels presets). */
  var PRESETS = [
    { id: "2.25x1.25", label: "2.25 x 1.25 in thermal roll", sheet: false },
    { id: "2x1", label: "2 x 1 in thermal roll", sheet: false },
    { id: "dymo-30334", label: "30334 label (2.25 x 1.25 in)", sheet: false },
    { id: "avery-5160", label: "Avery 5160 sheet (30 per page)", sheet: true, perPage: 30 },
  ];

  function trimStr(v) {
    return typeof v === "string" ? v.trim() : v === null || v === undefined ? "" : String(v).trim();
  }

  function mod10(dataDigits) {
    var sum = 0;
    for (var i = 0; i < dataDigits.length; i++) {
      var d = dataDigits.charCodeAt(dataDigits.length - 1 - i) - 48;
      sum += i % 2 === 0 ? d * 3 : d;
    }
    return (10 - (sum % 10)) % 10;
  }

  /** True for printable ASCII up to 48 chars (what @cnr/labels accepts as Code 128). */
  function isCode128Safe(value) {
    return typeof value === "string" && value.length > 0 && value.length <= CODE128_MAX && /^[\x20-\x7e]+$/.test(value);
  }

  /**
   * Classify a product barcode field (Shopify barcode, Woo GTIN). Spaces and
   * dashes are ignored. Returns { ok, symbology, value } or { ok:false, reason }.
   */
  function classifyGtin(raw) {
    var s = trimStr(raw).replace(/[\s-]/g, "");
    if (!s) return { ok: false, reason: "missing" };
    if (!/^\d+$/.test(s)) return { ok: false, reason: "not_digits", value: s };
    if (s.length === 12) {
      if (mod10(s.slice(0, 11)) !== s.charCodeAt(11) - 48) return { ok: false, reason: "check_digit", value: s };
      return { ok: true, symbology: "upca", value: s };
    }
    if (s.length === 13) {
      if (mod10(s.slice(0, 12)) !== s.charCodeAt(12) - 48) return { ok: false, reason: "check_digit", value: s };
      return { ok: true, symbology: "ean13", value: s };
    }
    if (s.length === 14 && s.charAt(0) === "0") {
      // GTIN-14 with a leading zero is an EAN-13.
      return classifyGtin(s.slice(1));
    }
    return { ok: false, reason: "length", value: s };
  }

  var GTIN_REASON_TEXT = {
    missing: "no UPC/EAN barcode",
    not_digits: "barcode is not digits",
    check_digit: "barcode check digit is wrong",
    length: "barcode is not 12 or 13 digits",
  };

  /**
   * Pick what to encode for one row.
   * source "sku" (default): Code 128 of the SKU.
   * source "gtin": UPC-A / EAN-13 from the barcode field; when it is missing or
   * invalid, fall back to Code 128 of the SKU (or of the raw barcode when there
   * is no SKU) and say why.
   * Returns { ok:true, barcode, symbology, fallback, notice } or { ok:false, notice }.
   */
  function selectBarcode(row, source) {
    var sku = trimStr(row && row.sku);
    var rawBarcode = trimStr(row && row.barcode);
    if (source === "gtin") {
      var g = classifyGtin(rawBarcode);
      if (g.ok) return { ok: true, barcode: g.value, symbology: g.symbology, fallback: false, notice: null };
      var why = GTIN_REASON_TEXT[g.reason] || "barcode is not valid";
      if (isCode128Safe(sku)) {
        return { ok: true, barcode: sku, symbology: "code128", fallback: true, notice: "Used SKU (Code 128): " + why + "." };
      }
      if (g.reason !== "missing" && isCode128Safe(rawBarcode)) {
        return { ok: true, barcode: rawBarcode, symbology: "code128", fallback: true, notice: "Printed the barcode as Code 128: " + why + " and there is no SKU." };
      }
      return { ok: false, notice: "Skipped: " + why + " and no usable SKU." };
    }
    if (!sku) return { ok: false, notice: "Skipped: no SKU. Add a SKU or switch the barcode source to UPC/EAN." };
    if (!isCode128Safe(sku)) {
      return { ok: false, notice: "Skipped: SKU must be plain ASCII and at most " + CODE128_MAX + " characters." };
    }
    return { ok: true, barcode: sku, symbology: "code128", fallback: false, notice: null };
  }

  /**
   * Whether a row can print for the current barcode source, plus a short
   * reason for the search Add button and the selected-items table.
   * source "sku": needs a printable SKU. source "gtin": needs a valid UPC/EAN
   * or a fallback the printer can use (SKU, or the raw barcode as Code 128).
   */
  function rowPrintability(row, source) {
    var src = source === "gtin" ? "gtin" : "sku";
    var pick = selectBarcode(row, src);
    if (pick.ok) return { ok: true, shortReason: null, notice: pick.notice || null };
    var shortReason;
    if (src === "sku") {
      shortReason = trimStr(row && row.sku) ? "SKU not printable" : "No SKU";
    } else {
      shortReason = "No valid UPC/EAN";
    }
    return { ok: false, shortReason: shortReason, notice: pick.notice || null };
  }

  /** Price text for the label. Uses Intl currency formatting when available. */
  function formatPrice(amount, currency, locale) {
    var n = Number(amount);
    if (amount === null || amount === undefined || amount === "" || !isFinite(n)) return "";
    if (currency && typeof Intl !== "undefined" && Intl.NumberFormat) {
      try {
        return new Intl.NumberFormat(locale || "en-US", { style: "currency", currency: String(currency) }).format(n);
      } catch (e) {
        /* unknown currency code: fall through */
      }
    }
    return n.toFixed(2);
  }

  function clampQty(q) {
    var n = Math.floor(Number(q));
    if (!isFinite(n) || n < 0) return 0;
    return Math.min(n, MAX_COPIES_PER_ROW);
  }

  /**
   * Turn UI rows into @cnr/labels items.
   * rows: [{ title, variantTitle, sku, barcode, price, currency, quantity }]
   * Returns { items, notices: [{ row, title, text }], total }.
   */
  function buildLabelItems(rows, opts) {
    var source = opts && opts.source === "gtin" ? "gtin" : "sku";
    var locale = opts && opts.locale;
    var items = [];
    var rowIndexes = [];
    var notices = [];
    var total = 0;
    (rows || []).forEach(function (row, i) {
      var qty = clampQty(row && row.quantity);
      if (qty <= 0) return;
      var title = trimStr(row.title) || "Untitled product";
      var pick = selectBarcode(row, source);
      if (!pick.ok) {
        notices.push({ row: i, title: title, text: pick.notice, skipped: true });
        return;
      }
      if (pick.notice) notices.push({ row: i, title: title, text: pick.notice, skipped: false });
      var item = {
        barcode: pick.barcode,
        symbology: pick.symbology,
        title: title,
        sku: trimStr(row.sku) || pick.barcode,
        copies: qty,
      };
      var variant = trimStr(row.variantTitle);
      if (variant) item.variant = variant;
      var price = formatPrice(row.price, row.currency, locale);
      if (price) item.price = price;
      items.push(item);
      rowIndexes.push(i);
      total += qty;
    });
    return { items: items, notices: notices, total: total, rowIndexes: rowIndexes };
  }

  var EMPTY_QTY_ERROR = "Add at least one product with a label quantity above 0.";
  var ALL_SKIPPED_ERROR =
    "No labels to print: every selected item was skipped (see above). Add a SKU or switch Barcode to UPC/EAN.";

  /** "N label(s) will print." plus a skip count when some selected rows cannot print. */
  function printCountText(built, rowCount) {
    if (!rowCount) return "";
    var skipped = 0;
    (built && built.notices ? built.notices : []).forEach(function (n) {
      if (n && n.skipped) skipped += 1;
    });
    var text = String((built && built.total) || 0) + " label(s) will print.";
    if (skipped) text += " " + skipped + " item(s) skipped.";
    return text;
  }

  /**
   * Error when a print produced no items. Distinguishes "no quantities" from
   * "every selected item was skipped".
   */
  function emptyPrintError(built, rows) {
    var hasQty = false;
    (rows || []).forEach(function (r) {
      if (clampQty(r && r.quantity) > 0) hasQty = true;
    });
    var skipped = 0;
    (built && built.notices ? built.notices : []).forEach(function (n) {
      if (n && n.skipped) skipped += 1;
    });
    if (hasQty && skipped && !(built && built.items && built.items.length)) {
      return ALL_SKIPPED_ERROR;
    }
    return EMPTY_QTY_ERROR;
  }

  function presetById(id) {
    for (var i = 0; i < PRESETS.length; i++) if (PRESETS[i].id === id) return PRESETS[i];
    return null;
  }

  var NUDGE_LIMITS = { mm: 5, scaleMin: 0.9, scaleMax: 1.1 };

  /**
   * Shared print-options layout (Shopify + Woo). Injected once so both pages
   * stay compact: size and barcode on one wrapping row, show-price inline,
   * and position adjustment in a collapsed details block.
   */
  var PRINT_OPTIONS_CSS = [
    ".se-labels-print-fields {",
    "  display: flex;",
    "  flex-wrap: wrap;",
    "  align-items: flex-end;",
    "  gap: 0.75rem 1rem;",
    "  margin: 0 0 0.75rem;",
    "}",
    ".se-labels-print-fields .se-labels-field {",
    "  display: flex;",
    "  flex-direction: column;",
    "  gap: 0.25rem;",
    "  flex: 1 1 14rem;",
    "  max-width: 20rem;",
    "  min-width: 11rem;",
    "  margin: 0;",
    "}",
    ".se-labels-print-fields .se-labels-field select {",
    "  width: 100%;",
    "  max-width: 20rem;",
    "  box-sizing: border-box;",
    "}",
    ".se-labels-print-fields .se-labels-field-start {",
    "  flex: 0 1 8rem;",
    "  max-width: 10rem;",
    "  min-width: 7rem;",
    "}",
    ".se-labels-print-fields .se-labels-field-start input {",
    "  width: 6em;",
    "  max-width: 100%;",
    "  box-sizing: border-box;",
    "}",
    ".se-labels-price {",
    "  display: inline-flex;",
    "  align-items: center;",
    "  gap: 0.35rem;",
    "  margin: 0 0 0.35rem;",
    "  font-weight: 600;",
    "  white-space: nowrap;",
    "}",
    ".se-labels-nudge {",
    "  margin: 0.5rem 0 0.75rem;",
    "  border: 1px solid #c3c4c7;",
    "  border-radius: 6px;",
    "  padding: 0 0.75rem 0.6rem;",
    "}",
    ".se-labels-nudge > summary {",
    "  cursor: pointer;",
    "  font-weight: 600;",
    "  padding: 0.6rem 0;",
    "}",
    ".se-labels-nudge-summary-text {",
    "  font-weight: 400;",
    "  margin-left: 0.4em;",
    "}",
    ".se-labels-nudge-help,",
    ".se-labels-nudge-range,",
    ".se-labels-nudge-status {",
    "  margin: 0.25rem 0 0;",
    "}",
    ".se-labels-nudge-row {",
    "  display: flex;",
    "  flex-wrap: wrap;",
    "  align-items: flex-end;",
    "  gap: 0.5rem 0.75rem;",
    "  margin: 0.25rem 0 0.35rem;",
    "}",
    ".se-labels-nudge-row label {",
    "  display: flex;",
    "  flex-direction: column;",
    "  gap: 0.2rem;",
    "  margin: 0;",
    "  font-weight: 600;",
    "}",
    ".se-labels-nudge-row input[type='number'] {",
    "  width: 7em;",
    "  max-width: 8em;",
    "  box-sizing: border-box;",
    "}",
    ".se-labels-nudge-row .se-labels-nudge-reset {",
    "  align-self: flex-end;",
    "  margin: 0;",
    "  padding: 0.3rem 0.6rem;",
    "  font-size: 0.85em;",
    "}",
    ".se-labels-skip-reason {",
    "  color: #8a2424;",
    "  font-weight: 600;",
    "  font-size: 0.85em;",
    "}",
    ".se-labels-pager {",
    "  display: flex;",
    "  flex-wrap: wrap;",
    "  gap: 0.5rem;",
    "  align-items: center;",
    "  margin: 0.5rem 0 0;",
    "}",
    "tr.se-labels-row-skip {",
    "  background: #fef7f7;",
    "}",
  ].join("\n");

  function ensurePrintOptionsStyles(doc) {
    var d = doc || (typeof document !== "undefined" ? document : null);
    if (!d || !d.head) return;
    if (d.getElementById("se-labels-print-options-css")) return;
    var el = d.createElement("style");
    el.id = "se-labels-print-options-css";
    el.textContent = PRINT_OPTIONS_CSS;
    d.head.appendChild(el);
  }

  function num(v, fallback) {
    var n = typeof v === "string" && v.trim() === "" ? NaN : Number(v);
    return isFinite(n) ? n : fallback;
  }

  function fallbackOffsetRange() {
    var m = NUDGE_LIMITS.mm;
    return { x: { min: -m, max: m }, y: { min: -m, max: m } };
  }

  function inwardMm(v) {
    if (!isFinite(v)) return 0;
    if (v >= 0) return Math.floor(v / 0.1 + 1e-9) * 0.1;
    return Math.ceil(v / 0.1 - 1e-9) * 0.1;
  }

  /**
   * Per-axis offset limits from CnrLabels.maxOffsetMm (v0.2.2), or +/-5 mm when
   * the library is not loaded yet. `preset` is a preset id; `scale` is optional.
   * Bounds are stepped inward to 0.1 mm so they match the input step.
   */
  function offsetRange(lib, preset, scale) {
    var id = (presetById(preset) || PRESETS[0]).id;
    var s = num(scale, 1);
    if (s < NUDGE_LIMITS.scaleMin) s = NUDGE_LIMITS.scaleMin;
    if (s > NUDGE_LIMITS.scaleMax) s = NUDGE_LIMITS.scaleMax;
    s = Math.round(s * 100) / 100;
    if (lib && typeof lib.maxOffsetMm === "function") {
      try {
        var r = lib.maxOffsetMm(id, s);
        if (
          r &&
          r.x &&
          r.y &&
          isFinite(r.x.min) &&
          isFinite(r.x.max) &&
          isFinite(r.y.min) &&
          isFinite(r.y.max)
        ) {
          // Inputs use 0.1 mm steps. Step inward so a typed value stays inside
          // the library range (maxOffsetMm is in 0.05 mm steps).
          return {
            x: { min: inwardMm(r.x.min), max: inwardMm(r.x.max) },
            y: { min: inwardMm(r.y.min), max: inwardMm(r.y.max) },
          };
        }
      } catch (e) {
        /* fall through */
      }
    }
    return fallbackOffsetRange();
  }

  function formatMmBound(n) {
    if (!isFinite(n)) return "0";
    var t = Math.round(n * 100) / 100;
    return String(t);
  }

  /** Short hint of the allowed x/y range for the selected size and scale. */
  function offsetRangeHint(range) {
    var r = range && range.x && range.y ? range : fallbackOffsetRange();
    return (
      "Allowed shift at this size and scale: right " +
      formatMmBound(r.x.min) +
      " to " +
      formatMmBound(r.x.max) +
      " mm, down " +
      formatMmBound(r.y.min) +
      " to " +
      formatMmBound(r.y.max) +
      " mm."
    );
  }

  /**
   * Per-store print nudge. Scale is 0.9..1.1 (0.01 steps). x/y are clamped to
   * `range` from offsetRange() when given, otherwise +/-5 mm.
   */
  function normalizeNudge(raw, range) {
    var r = raw && typeof raw === "object" ? raw : {};
    var lim = range && range.x && range.y ? range : fallbackOffsetRange();
    var scale = Math.round(Math.max(NUDGE_LIMITS.scaleMin, Math.min(NUDGE_LIMITS.scaleMax, num(r.scale, 1))) * 100) / 100;
    var xMm = Math.round(num(r.xMm, 0) * 10) / 10;
    var yMm = Math.round(num(r.yMm, 0) * 10) / 10;
    if (xMm < lim.x.min) xMm = lim.x.min;
    if (xMm > lim.x.max) xMm = lim.x.max;
    if (yMm < lim.y.min) yMm = lim.y.min;
    if (yMm > lim.y.max) yMm = lim.y.max;
    return { xMm: xMm, yMm: yMm, scale: scale };
  }

  function isDefaultNudge(nudge) {
    var n = normalizeNudge(nudge);
    return n.xMm === 0 && n.yMm === 0 && n.scale === 1;
  }

  function formatMm(n) {
    var t = Math.round(Number(n) * 10) / 10;
    if (!isFinite(t)) t = 0;
    return t.toFixed(1);
  }

  function formatScale(n) {
    var t = Math.round(Number(n) * 100) / 100;
    if (!isFinite(t)) t = 1;
    return t.toFixed(2);
  }

  /**
   * Short header text when a non-default nudge is set, e.g.
   * "Shift 1.0 / -0.5 mm, scale 1.02". Empty when the nudge is the default.
   */
  function nudgeSummary(nudge) {
    var n = normalizeNudge(nudge);
    if (isDefaultNudge(n)) return "";
    var parts = [];
    if (n.xMm !== 0 || n.yMm !== 0) {
      parts.push("Shift " + formatMm(n.xMm) + " / " + formatMm(n.yMm) + " mm");
    }
    if (n.scale !== 1) {
      parts.push((parts.length ? "scale " : "Scale ") + formatScale(n.scale));
    }
    return parts.join(", ");
  }

  /**
   * Fill the details summary and open the block when the saved nudge is set.
   * Does not auto-collapse (Reset should leave the section open).
   */
  function applyNudgeDetails(details, summaryEl, nudge) {
    if (summaryEl) summaryEl.textContent = nudgeSummary(nudge);
    if (details && !isDefaultNudge(nudge)) details.open = true;
  }

  /** Render options for CnrLabels.renderLabels from the page form state (state.nudge = saved per-store nudge). */
  function renderOptions(state, items) {
    var preset = presetById(state && state.preset) || PRESETS[0];
    var opts = { preset: preset.id, items: items, showPrice: Boolean(state && state.showPrice) };
    if (preset.sheet) {
      var start = Math.floor(Number(state && state.startPosition));
      opts.startPosition = isFinite(start) && start >= 1 && start <= preset.perPage ? start : 1;
    }
    if (state && state.nudge && !isDefaultNudge(state.nudge)) {
      var n = normalizeNudge(state.nudge);
      opts.offset = { xMm: n.xMm, yMm: n.yMm };
      opts.scale = n.scale;
    }
    return opts;
  }

  /** Options for CnrLabels.renderAlignmentPage: the selected preset and the saved nudge. */
  function alignmentOptions(state) {
    var preset = presetById(state && state.preset) || PRESETS[0];
    var n = normalizeNudge(state && state.nudge);
    return { preset: preset.id, offset: { xMm: n.xMm, yMm: n.yMm }, scale: n.scale };
  }

  /**
   * Brand free copy of CnrLabels.PRINT_TIPS, here so the tips show before the library
   * loads (the library is fetched on the first print). A test keeps the meaning in step.
   */
  var PRINT_TIPS_FALLBACK = [
    "Print at Actual size / 100%, not Fit to page.",
    "Pick the matching paper or label size in the printer driver. Your label printer's software can override the size in the PDF.",
    "Print the alignment page, then use the offset (mm) and scale settings to fix drift.",
  ];

  var BRAND_WORDS = /rollo|zebra|dymo|brother|munbyn|avery/i;

  /**
   * Print tips from the loaded library, else the built in copy. A library tip
   * that names a printer brand is swapped for the built in tip at the same
   * position, so the page never shows a brand name in a tip.
   */
  function printTips(lib) {
    if (!lib || !Array.isArray(lib.PRINT_TIPS) || !lib.PRINT_TIPS.length) return PRINT_TIPS_FALLBACK.slice();
    return lib.PRINT_TIPS.map(function (tip, i) {
      var text = String(tip);
      return BRAND_WORDS.test(text) && PRINT_TIPS_FALLBACK[i] ? PRINT_TIPS_FALLBACK[i] : text;
    });
  }

  /**
   * Merchant-facing text for a CnrLabels LabelError (by err.code), with the item
   * title when err.index points at one. Unknown codes get err.message or a generic line.
   */
  function describeLabelError(err, items) {
    var code = err && err.code;
    var idx = err && typeof err.index === "number" ? err.index : -1;
    var item = idx >= 0 && items && items[idx] ? items[idx] : null;
    var who = item ? trimStr(item.title) + ": " : "";
    switch (code) {
      case "EMPTY_INPUT":
        return EMPTY_QTY_ERROR;
      case "EMPTY_BARCODE":
        return who + "the barcode is empty.";
      case "INVALID_SYMBOLOGY":
        return who + "that barcode type is not supported.";
      case "INVALID_LENGTH":
        return who + "the barcode has the wrong length.";
      case "INVALID_CHARS":
        return who + "the barcode has characters that cannot be printed.";
      case "BAD_CHECK_DIGIT":
        return who + "the UPC/EAN check digit is wrong.";
      case "BARCODE_TOO_WIDE":
        return item
          ? who + "too long to print as a readable barcode at this label size. Use a shorter SKU or a larger label size."
          : "The barcode does not fit this label size. Pick a larger label size.";
      case "INVALID_PRESET":
        return "That label size is not available. Pick another size.";
      case "INVALID_START_POSITION":
        return "The start position must be a whole number on the sheet (1 to 30), and only applies to the Avery sheet.";
      case "INVALID_COPIES":
        return who + "the label quantity must be a whole number of at least 1.";
      case "TOO_MANY_LABELS":
        return "That is too many labels for one PDF. Print fewer at a time.";
      case "OFFSET_OUT_OF_RANGE":
        return "The position adjustment leaves too little room inside the label's safe margin. Reduce the offset or the scale and try again.";
      case "ALL_SKIPPED":
        return "No labels to print: every selected item was skipped (see above).";
      case "INVALID_SCALE":
        return "Scale must be a number from 0.9 to 1.1.";
      case "INTERNAL":
        return "Could not build the PDF. Try again, or pick a different label size.";
      default:
        return (err && err.message) || "Could not build the PDF.";
    }
  }


  /**
   * Render a label PDF, skipping any item that throws BARCODE_TOO_WIDE (for
   * example a long SKU that cannot fit the selected size) and recording a
   * clear per-item notice. Other LabelError codes fail the whole job.
   * lib is the loaded CnrLabels object. built is the result of buildLabelItems
   * (or { items, notices, rowIndexes }). Returns a Promise of
   * { ok, bytes, built, notices, error, skippedWide }.
   */
  function renderLabelPdf(lib, state, built) {
    var items = (built && built.items ? built.items : []).slice();
    var rowIndexes = (built && built.rowIndexes ? built.rowIndexes : items.map(function (_, i) { return i; })).slice();
    var notices = (built && built.notices ? built.notices : []).slice();
    var skipped = 0;

    function totalOf(list) {
      var n = 0;
      list.forEach(function (it) {
        n += clampQty(it && it.copies) || 0;
      });
      return n;
    }

    function finish(bytes, error) {
      var next = { items: items, notices: notices, total: totalOf(items), rowIndexes: rowIndexes };
      return { ok: Boolean(bytes), bytes: bytes || null, error: error || null, built: next, notices: notices, skippedWide: skipped };
    }

    function step() {
      if (!items.length) {
        return Promise.resolve(finish(null, { code: skipped ? "ALL_SKIPPED" : "EMPTY_INPUT" }));
      }
      return Promise.resolve(lib.renderLabels(renderOptions(state, items))).then(
        function (bytes) {
          return finish(bytes, null);
        },
        function (err) {
          var idx = err && typeof err.index === "number" ? err.index : -1;
          if (!err || err.code !== "BARCODE_TOO_WIDE" || idx < 0 || idx >= items.length) {
            return finish(null, err);
          }
          var item = items[idx];
          var title = trimStr(item && item.title) || "Untitled product";
          notices.push({
            row: rowIndexes[idx],
            title: title,
            text: "Skipped: too long to print as a readable barcode at this label size. Use a shorter SKU or a larger label size.",
            skipped: true,
          });
          skipped += 1;
          items.splice(idx, 1);
          rowIndexes.splice(idx, 1);
          return step();
        }
      );
    }

    return step();
  }

  /**
   * Put an order's lines into the list, replacing what that order added before
   * (so loading the same order twice does not double quantities). Rows track
   * orderQty { orderKey: qty }. Returns a new array; input rows are not changed.
   */
  function replaceOrderRows(rows, orderKey, orderRows) {
    var key = String(orderKey);
    var out = [];
    (rows || []).forEach(function (r) {
      var prior = r.orderQty && r.orderQty[key];
      if (!prior) {
        out.push(r);
        return;
      }
      var rest = Object.assign({}, r, { orderQty: Object.assign({}, r.orderQty) });
      delete rest.orderQty[key];
      rest.quantity = Math.max(0, Math.floor(Number(r.quantity) || 0) - prior);
      if (rest.quantity > 0) out.push(rest);
    });
    (orderRows || []).forEach(function (r) {
      var qty = Math.max(1, Math.floor(Number(r.quantity) || 1));
      var k = rowKey(r);
      var hit = null;
      for (var i = 0; i < out.length; i++) if (rowKey(out[i]) === k) hit = i;
      if (hit === null) {
        var fresh = Object.assign({}, r, { quantity: Math.min(MAX_COPIES_PER_ROW, qty) });
        fresh.orderQty = {};
        fresh.orderQty[key] = fresh.quantity;
        out.push(fresh);
      } else {
        var ex = Object.assign({}, out[hit], { orderQty: Object.assign({}, out[hit].orderQty) });
        var added = Math.min(qty, Math.max(0, MAX_COPIES_PER_ROW - ex.quantity));
        ex.quantity += added;
        ex.orderQty[key] = (ex.orderQty[key] || 0) + added;
        if (!ex.orderQty[key]) delete ex.orderQty[key];
        out[hit] = ex;
      }
    });
    return out;
  }

  /** Stable key so the same variant added twice merges into one row. */
  function rowKey(row) {
    return trimStr(row && row.variantId) || trimStr(row && row.sku) + "|" + trimStr(row && row.title) + "|" + trimStr(row && row.variantTitle);
  }

  var MAX_JOB_ITEMS = 200;

  /**
   * Small record of one print job for History (no PDF). built = buildLabelItems()
   * result for the same rows. origin = { orders: [{ name, id }], manual: bool }.
   * Returns null when there is nothing to save or the job has more than MAX_JOB_ITEMS items.
   */
  function jobPayload(state, built, rows, origin) {
    if (!built || !built.items || !built.items.length || built.items.length > MAX_JOB_ITEMS) return null;
    var items = built.items.map(function (it, k) {
      var row = (rows || [])[built.rowIndexes ? built.rowIndexes[k] : -1] || {};
      return {
        variantId: trimStr(row.variantId) || null,
        barcode: it.barcode,
        symbology: it.symbology,
        title: it.title,
        variant: it.variant || null,
        sku: it.sku,
        price: it.price || null,
        qty: it.copies,
      };
    });
    var orders = (origin && origin.orders) || [];
    var manual = !origin || origin.manual === true || orders.length === 0;
    var kind = orders.length === 0 ? "manual" : manual ? "mixed" : "order";
    var names = orders.map(function (o) { return o.name; }).filter(Boolean).join(", ");
    var preset = presetById(state && state.preset) || PRESETS[0];
    var out = {
      sourceKind: kind,
      sourceName: names || null,
      sourceId: orders.length && orders[0].id ? String(orders[0].id) : null,
      preset: preset.id,
      barcodeSource: state && state.source === "gtin" ? "gtin" : "sku",
      showPrice: Boolean(state && state.showPrice),
      items: items,
    };
    if (preset.sheet) out.startPosition = renderOptions(state, built.items).startPosition;
    return out;
  }

  /** Short text for the History list: "Manual", "Order #1030", "Order #1030 + manual". */
  function sourceText(job) {
    var kind = job && job.sourceKind;
    var name = job && job.sourceName ? String(job.sourceName) : "";
    if (kind === "order") return name ? "Order " + name : "Order";
    if (kind === "mixed") return (name ? "Order " + name + " + " : "") + "manual";
    return "Manual";
  }

  function presetLabel(id) {
    var p = presetById(id);
    return p ? p.label : String(id || "");
  }

  /** @cnr/labels items for "Print again": exactly what was saved. */
  function savedJobItems(job) {
    return ((job && job.items) || []).map(function (it) {
      var out = { barcode: it.barcode, symbology: it.symbology, title: it.title, sku: it.sku, copies: it.qty };
      if (it.variant) out.variant = it.variant;
      if (it.price) out.price = it.price;
      return out;
    });
  }

  /**
   * Items for "Reprint with current prices". currentRows aligns with job.items:
   * a fresh row (title, sku, barcode, price, currency) or null when the product
   * is gone, which keeps the saved item. Returns { items, notices, total }.
   */
  function refreshedJobItems(job, currentRows, locale) {
    var saved = (job && job.items) || [];
    var source = job && job.barcodeSource === "gtin" ? "gtin" : "sku";
    var items = [];
    var notices = [];
    var total = 0;
    saved.forEach(function (it, i) {
      var fresh = currentRows && currentRows[i];
      var built = null;
      if (fresh) {
        built = buildLabelItems([Object.assign({}, fresh, { quantity: it.qty })], { source: source, locale: locale });
        if (built.items.length) {
          items.push(built.items[0]);
          total += built.items[0].copies;
          built.notices.forEach(function (n) {
            notices.push({ row: i, title: n.title, text: n.text, skipped: false });
          });
          return;
        }
        notices.push({ row: i, title: it.title, text: "Kept the saved label: " + (built.notices[0] ? built.notices[0].text : "no usable barcode now."), skipped: false });
      } else {
        notices.push({ row: i, title: it.title, text: "Kept the saved label: this product was not found.", skipped: false });
      }
      var kept = savedJobItems({ items: [it] })[0];
      items.push(kept);
      total += kept.copies;
    });
    return { items: items, notices: notices, total: total };
  }

  return {
    PRESETS: PRESETS,
    NUDGE_LIMITS: NUDGE_LIMITS,
    PRINT_OPTIONS_CSS: PRINT_OPTIONS_CSS,
    ensurePrintOptionsStyles: ensurePrintOptionsStyles,
    fallbackOffsetRange: fallbackOffsetRange,
    offsetRange: offsetRange,
    offsetRangeHint: offsetRangeHint,
    normalizeNudge: normalizeNudge,
    isDefaultNudge: isDefaultNudge,
    nudgeSummary: nudgeSummary,
    applyNudgeDetails: applyNudgeDetails,
    alignmentOptions: alignmentOptions,
    PRINT_TIPS_FALLBACK: PRINT_TIPS_FALLBACK,
    printTips: printTips,
    describeLabelError: describeLabelError,
    renderLabelPdf: renderLabelPdf,
    replaceOrderRows: replaceOrderRows,
    MAX_JOB_ITEMS: MAX_JOB_ITEMS,
    jobPayload: jobPayload,
    sourceText: sourceText,
    presetLabel: presetLabel,
    savedJobItems: savedJobItems,
    refreshedJobItems: refreshedJobItems,
    CODE128_MAX: CODE128_MAX,
    MAX_COPIES_PER_ROW: MAX_COPIES_PER_ROW,
    classifyGtin: classifyGtin,
    isCode128Safe: isCode128Safe,
    selectBarcode: selectBarcode,
    rowPrintability: rowPrintability,
    formatPrice: formatPrice,
    buildLabelItems: buildLabelItems,
    printCountText: printCountText,
    emptyPrintError: emptyPrintError,
    EMPTY_QTY_ERROR: EMPTY_QTY_ERROR,
    ALL_SKIPPED_ERROR: ALL_SKIPPED_ERROR,
    renderOptions: renderOptions,
    presetById: presetById,
    rowKey: rowKey,
  };
});
