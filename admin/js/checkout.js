/**
 * Handles the Freemius Checkout flow securely and Sync Key UI controls.
 * Location: /admin/js/checkout.js
 */
jQuery(document).ready(function ($) {
  // Safety check: ensure the localized data exists
  if (typeof altcraftCheckoutData === "undefined") {
    return;
  }

  // Initialize the Freemius Checkout handler
  var handler =
    typeof FS !== "undefined" && FS.Checkout
      ? new FS.Checkout({
          product_id: altcraftCheckoutData.productId,
          public_key: altcraftCheckoutData.publicKey,
        })
      : null;

  function claimPurchase(licenseId) {
    var formData = new FormData();
    formData.append("action", "altcraft_claim_purchase");
    formData.append("nonce", altcraftCheckoutData.claimNonce);
    formData.append("license_id", licenseId);

    var sent = navigator.sendBeacon(altcraftCheckoutData.ajaxUrl, formData);

    if (!sent) {
      console.warn(
        "WilderWoods AltText: sendBeacon failed, falling back to sync XHR",
      );
      // Fallback for very old browsers
      var xhr = new XMLHttpRequest();
      xhr.open("POST", altcraftCheckoutData.ajaxUrl, false);
      xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
      xhr.send(
        "action=altcraft_claim_purchase" +
          "&nonce=" +
          encodeURIComponent(altcraftCheckoutData.claimNonce) +
          "&license_id=" +
          encodeURIComponent(licenseId),
      );
    }
  }

  document
    .querySelectorAll(".altcraft-buy-credits-btn")
    .forEach(function (btn) {
      btn.addEventListener("click", function () {
        var planId = btn.getAttribute("data-plan-id");
        var pricingId = btn.getAttribute("data-pricing-id");

        if (!handler) {
          console.error(
            "WilderWoods AltText ERROR: Freemius Checkout SDK failed to load.",
          );
          var errorEl = document.getElementById("altcraft-buy-credits-error");
          if (errorEl) errorEl.style.display = "block";
          return;
        }

        var errorEl = document.getElementById("altcraft-buy-credits-error");
        if (errorEl) errorEl.style.display = "none";

        handler.open({
          plan_id: planId,
          pricing_id: pricingId,
          purchaseCompleted: function (response) {
            // Check for subscription (response.license.id) or one-time purchase (response.purchase.license_id)
            var licenseId =
              (response && response.license && response.license.id) ||
              (response && response.purchase && response.purchase.license_id);

            if (licenseId) {
              claimPurchase(licenseId);
            }
          },
          // 'success' callback intentionally omitted since we do not auto-reload
        });
      });
    });

  // ------------------------------------------------------------------
  // Sync Key: masked input with Show/Hide + Copy controls
  // ------------------------------------------------------------------
  (function () {
    var input = document.getElementById("altcraft_sync_key");
    var toggle = document.getElementById("altcraft-toggle-key");
    var copy = document.getElementById("altcraft-copy-key");
    if (!input) return;

    function setRevealed(revealed) {
      input.type = revealed ? "text" : "password";
      if (toggle) {
        // Update the Dashicon class
        var icon = toggle.querySelector(".dashicons");
        if (icon) {
          icon.className = revealed
            ? "dashicons dashicons-hidden"
            : "dashicons dashicons-visibility";
        }
        // Update the text label
        var text = toggle.querySelector(".altcraft-toggle-text");
        if (text) {
          text.textContent = revealed ? "Hide" : "Show";
        }
      }
    }

    if (toggle) {
      toggle.addEventListener("click", function () {
        setRevealed(input.type === "password");
      });
    }

  if (copy) {
    copy.addEventListener("click", function () {
      var textSpan = copy.querySelector(".altcraft-copy-text");
      var originalText = textSpan ? textSpan.textContent : "Copy";
      
      function done(ok) {
        if (textSpan) {
          textSpan.textContent = ok ? "Copied!" : "Ctrl+C";
        } else {
          copy.textContent = ok ? "✓ Copied!" : "Select & press Ctrl+C";
        }
        setTimeout(function () { 
          if (textSpan) {
            textSpan.textContent = originalText; 
          } else {
            copy.textContent = originalText;
          }
        }, 2000);
      }
      
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(input.value).then(
          function () { done(true); },
          function () { done(false); }
        );
      } else {
        // Legacy fallback: reveal and select so the user can copy manually
        input.type = "text";
        input.focus();
        input.select();
        done(false);
      }
    });
  }
  })();
});
