/**
 * Pure helpers for ShipEdit Woo storefront request busy-state and messages.
 * Loaded before shipedit.js in the browser; also require()-able for Node tests.
 */
(function (root, factory) {
  if (typeof module === "object" && module.exports) {
    module.exports = factory();
  } else {
    root.ShipEditBusy = factory();
  }
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
  /**
   * Start a storefront mutation. Returns false if one is already in flight
   * (caller should ignore the click).
   */
  function beginBusy(state) {
    if (!state || state.inFlight) return false;
    state.inFlight = true;
    return true;
  }

  function endBusy(state) {
    if (!state) return;
    state.inFlight = false;
  }

  /**
   * Whether an error should replace the current message.
   * A 409 order_busy must not replace a success message already shown.
   *
   * @param {{ successVisible?: boolean, status?: number, errorCode?: string }} opts
   */
  function shouldApplyErrorMessage(opts) {
    var o = opts || {};
    if (
      o.successVisible &&
      o.status === 409 &&
      o.errorCode === "order_busy"
    ) {
      return false;
    }
    return true;
  }

  return {
    beginBusy: beginBusy,
    endBusy: endBusy,
    shouldApplyErrorMessage: shouldApplyErrorMessage,
  };
});
