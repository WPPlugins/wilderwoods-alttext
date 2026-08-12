/**
 * Handles the Freemius Checkout flow securely.
 * Location: /admin/js/checkout.js
 */
jQuery(document).ready(function ($) {
    // Safety check: ensure the localized data exists
    if (typeof altcraftCheckoutData === 'undefined') {
        return;
    }

    // Initialize the Freemius Checkout handler
    var handler = (typeof FS !== 'undefined' && FS.Checkout)
        ? new FS.Checkout({ product_id: altcraftCheckoutData.productId, public_key: altcraftCheckoutData.publicKey })
        : null;

    function claimPurchase(licenseId) {
        var formData = new FormData();
        formData.append('action', 'altcraft_claim_purchase');
        formData.append('nonce', altcraftCheckoutData.claimNonce);
        formData.append('license_id', licenseId);
        
        var sent = navigator.sendBeacon(altcraftCheckoutData.ajaxUrl, formData);
        
        if (!sent) {
            console.warn('WilderWoods AltText: sendBeacon failed, falling back to sync XHR');
            // Fallback for very old browsers
            var xhr = new XMLHttpRequest();
            xhr.open('POST', altcraftCheckoutData.ajaxUrl, false);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.send(
                'action=altcraft_claim_purchase' +
                '&nonce=' + encodeURIComponent(altcraftCheckoutData.claimNonce) +
                '&license_id=' + encodeURIComponent(licenseId)
            );
        }
    }

    document.querySelectorAll('.altcraft-buy-credits-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var planId = btn.getAttribute('data-plan-id');
            var pricingId = btn.getAttribute('data-pricing-id');

            if (!handler) {
                console.error('WilderWoods AltText ERROR: Freemius Checkout SDK failed to load.');
                var errorEl = document.getElementById('altcraft-buy-credits-error');
                if (errorEl) errorEl.style.display = 'block';
                return;
            }

            var errorEl = document.getElementById('altcraft-buy-credits-error');
            if (errorEl) errorEl.style.display = 'none';

            handler.open({
                plan_id: planId,
                pricing_id: pricingId,
                purchaseCompleted: function (response) {
                    // Check for subscription (response.license.id) or one-time purchase (response.purchase.license_id)
                    var licenseId = (response && response.license && response.license.id) || 
                                    (response && response.purchase && response.purchase.license_id);
                    
                    if (licenseId) {
                        claimPurchase(licenseId);
                    }
                }
                // 'success' callback intentionally omitted since we do not auto-reload
            });
        });
    });
});