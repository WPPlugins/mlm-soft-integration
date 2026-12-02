/**
 * MLM Soft Integration — billing_phone intl-tel-input enhancement.
 *
 * Supports two entirely different checkout renderers:
 *
 * 1. Classic checkout / my-account / edit-address — a normal server-rendered
 *    <input>, nobody else owns its DOM. Safe to let intl-tel-input wrap it
 *    directly (its own `.iti` container included).
 *
 * 2. WooCommerce Blocks checkout — the phone <input> (id `phone`,
 *    `billing-phone` or `shipping-phone` depending on which address section
 *    renders it) is a React-controlled node with no `name` attribute at all
 *    (state lives in the Blocks/Store API checkout store, not a native
 *    form submit). Confirmed live (WooCommerce 11.0.1, dev.newave.kg,
 *    2026-09-24): letting intl-tel-input wrap this input directly — which
 *    reparents it into a new `.iti` div it creates — breaks the *next*
 *    time React reconciles that subtree (e.g. inserting a validation
 *    message next to the field): `NotFoundError: Failed to execute
 *    'insertBefore' on 'Node': the node before which the new node is to be
 *    inserted is not a child of this node`, because the input is no longer
 *    a direct child of the parent React still thinks it owns.
 *
 *    So the real input's structure/parentage is never touched — only
 *    hidden visually, via an external stylesheet rule (never its own
 *    style/class attributes, which React may reset on a later render). A
 *    separate "shadow" input, carrying the actual intl-tel-input UI, is
 *    appended (never inserted between existing children, only ever added
 *    after them) so it can't shift anything React still tracks. Typing in
 *    the shadow input writes the canonical value into the real input via
 *    the native value setter + a dispatched `input`/`change` event — the
 *    same mechanism the Blocks checkout store already uses to notice
 *    programmatic value changes (e.g. autofill). A light poll mirrors the
 *    real input's value back into the shadow field to catch updates that
 *    didn't originate from the shadow field itself (e.g. the store
 *    restoring a previously entered value after a page reload).
 *
 * @see WooBillingPhoneFieldModule.php::enqueueAssets()
 * @since 3.45.0 Added classic checkout & Woocommerce blocks checkout support.
 */
(function () {
    if (typeof window.intlTelInput !== 'function') { return; }
    var config = window.MSIBillingPhoneField || {};
    var isEmpty = (obj) => Object.keys(obj).length === 0;
    if (isEmpty(config)) {
      return;
    }
    var selectors = config.selectors || [];
    var allowedCodes = config.allowedCodes || [];
    var detectedCountry = config.detectedCountry || '';
    var registerFieldScope = config.registerFieldScope || '';

    // A registration form may carry both the MSI register field and a phone field of third-party
    // code (e.g. mlm-soft-registration-types). Only the ones of the Phone register field status are
    // enhanced there: the MSI field (`data-msi-field-kind`) for Enabled/Required, the third-party
    // ones for External. Inputs outside a registration form are always enhanced.
    // @since 3.48.2
    var REGISTER_FORM_SELECTOR = 'form.woocommerce-form-register';

    var BLOCKS_HIDE_STYLE_ID = 'msi-phone-blocks-hide-style';
    var BLOCKS_REAL_CLASS = 'msi-phone-blocks-real';

    function buildOptions() {
        var base = {
            strictMode: true,
            separateDialCode: true
        };

        if (allowedCodes.length === 1) {
            // Single admin-configured country: fixed, no switcher at all.
            base.initialCountry = allowedCodes[0];
            base.countrySelectorMode = 'OFF';
            return base;
        }

        if (allowedCodes.length > 1) {
            // Several admin-configured countries: switch only between these,
            // defaulting to the server-detected country when it's one of them.
            base.onlyCountries = allowedCodes;
            base.initialCountry = allowedCodes.indexOf(detectedCountry) !== -1 ? detectedCountry : allowedCodes[0];
            return base;
        }

        // No restriction configured (default): full country list, server-detected default.
        if (detectedCountry) {
            base.initialCountry = detectedCountry;
        }
        return base;
    }

    // Match the dial-code prefix's font size to the input's own computed
    // size at runtime, instead of a hardcoded pixel value baked into CSS —
    // the theme's own font-size rule targets <input> elements specifically
    // and never reaches the prefix (a <div>), which otherwise falls back to
    // whatever ambient size the page happens to inherit.
    function matchDialCodeFontSize(input) {
        var container = input.closest('.iti');
        var dialCodeEl = container && container.querySelector('.iti__selected-dial-code');
        if (!dialCodeEl) { return; }
        var cs = window.getComputedStyle(input);
        dialCodeEl.style.fontSize = cs.fontSize;
        dialCodeEl.style.lineHeight = cs.lineHeight;
    }

    // Build a best-effort '+<dialcode><digits>' value even when the number
    // isn't (yet) considered valid/complete, or if this browser somehow
    // never got a working iti instance — the dial code must never be
    // silently dropped, which is worse than an imperfectly-formatted number.
    function bestEffortValue(input, iti) {
        try {
            if (typeof iti.isValidNumber === 'function' && iti.isValidNumber()) {
                return iti.getNumber(); // proper E.164 via the bundled utils
            }
        } catch (e) {
            // The docs warn these methods can throw before utils finish
            // loading — fall through to the manual best-effort value below
            // instead of letting this event handler crash.
        }
        var digits = (input.value || '').replace(/\D/g, '');
        // NOT getSelectedCountryData() — that's the pre-v29 method name and
        // no longer exists; v29 renamed it to getSelectedCountry().
        var country = typeof iti.getSelectedCountry === 'function' ? iti.getSelectedCountry() : null;
        if (digits && country && country.dialCode) {
            return '+' + country.dialCode + digits;
        }
        return input.value;
    }

    function nativeValueSetter(el) {
        var proto = (typeof window.HTMLTextAreaElement === 'function' && el instanceof window.HTMLTextAreaElement)
            ? window.HTMLTextAreaElement.prototype
            : window.HTMLInputElement.prototype;
        return Object.getOwnPropertyDescriptor(proto, 'value').set;
    }

    function isBlocksInput(input) {
        return !!input.closest('.wc-block-components-text-input');
    }

    // --- Classic checkout / my-account / edit-address --------------------

    function enhanceClassic(input) {
        input.setAttribute('autocomplete', 'tel');

        var iti = window.intlTelInput(input, buildOptions());
        matchDialCodeFontSize(input);

        // Classic WooCommerce checkout doesn't do a native form submit —
        // checkout.js serializes the form itself ($form.serialize()) inside
        // its own submit handler, registered as soon as jQuery loads in the
        // page head. Our script runs later, in the footer, so a value
        // written only on the 'submit' event arrives too late: the form is
        // already serialized with the un-prefixed national number by then
        // (separateDialCode keeps the dial code in a separate element, out
        // of input.value). The library's own `hiddenInputs` option has the
        // identical ordering problem — it also only populates on 'submit'.
        //
        // Fix: keep a SEPARATE hidden input (same `name`) permanently synced
        // to the canonical value on every change, so by the time anything
        // reads the form — however early, however it's triggered — the
        // right value is already there. The visible input loses its `name`
        // so it's never itself serialized.
        var hiddenInput = document.createElement('input');
        hiddenInput.type = 'hidden';
        hiddenInput.name = input.name;
        // Belt and braces: `type === 'hidden'` in enhance() already excludes
        // it from re-enhancement, but mark it explicitly too so a future
        // selector change (e.g. matching by name only) can't re-wrap this
        // element — it's a hidden input.msiPhoneEnhanced sync target, never
        // itself a field to enhance.
        hiddenInput.dataset.msiPhoneEnhanced = '1';
        if (input.id) { hiddenInput.id = input.id + '_e164'; }
        input.insertAdjacentElement('afterend', hiddenInput);
        input.removeAttribute('name');

        function sync() {
            hiddenInput.value = bestEffortValue(input, iti);
        }
        sync(); // covers a pre-filled value on load (e.g. editing an address)

        ['input', 'change', 'countrychange'].forEach(function (evt) {
            input.addEventListener(evt, sync);
        });

        // Defensive extra sync point: WooCommerce's own "Place order" submit
        // handler fires this jQuery event on the form before it serializes
        // and sends the request.
        var form = input.closest('form');
        if (form && window.jQuery) {
            window.jQuery(form).on('checkout_place_order', sync);
        }
    }

    // --- WooCommerce Blocks checkout --------------------------------------

    function ensureBlocksHideStyle() {
        if (document.getElementById(BLOCKS_HIDE_STYLE_ID)) { return; }
        var style = document.createElement('style');
        style.id = BLOCKS_HIDE_STYLE_ID;
        style.textContent =
            '.' + BLOCKS_REAL_CLASS + '{' +
            'position:absolute!important;width:1px!important;height:1px!important;' +
            'padding:0!important;margin:-1px!important;border:0!important;' +
            'clip:rect(0,0,0,0)!important;overflow:hidden!important;' +
            'opacity:0!important;pointer-events:none!important;}';
        document.head.appendChild(style);
    }

    function enhanceBlocks(input) {
        ensureBlocksHideStyle();
        // A plain, additive class our own stylesheet rule targets — React
        // never sets or reads this class itself, so there's nothing for it
        // to reset on a later render.
        input.classList.add(BLOCKS_REAL_CLASS);

        var wrapper = input.closest('.wc-block-components-text-input') || input.parentElement;

        var shadow = document.createElement('input');
        shadow.type = 'tel';
        shadow.className = 'msi-phone-blocks-shadow';
        shadow.setAttribute('autocomplete', 'tel');
        if (input.id) { shadow.id = input.id + '_msi_shadow'; }
        shadow.value = input.value || '';
        // appendChild, never insertBefore at a specific position: this can
        // only ever add a new LAST child, so it never shifts any existing
        // (React-tracked) sibling's position.
        wrapper.appendChild(shadow);

        var iti = window.intlTelInput(shadow, buildOptions());
        matchDialCodeFontSize(shadow);

        function pushToReal() {
            nativeValueSetter(input).call(input, bestEffortValue(shadow, iti));
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        ['input', 'change', 'countrychange'].forEach(function (evt) {
            shadow.addEventListener(evt, pushToReal);
        });
        if (shadow.value) {
            pushToReal(); // covers a pre-filled value on load
        }

        // Mirrors a real-input value change that didn't originate from the
        // shadow field itself (e.g. the checkout store restoring a
        // previously entered value) back into the shadow field. There's no
        // reliable DOM event for a React-driven `.value` property write, so
        // this polls — cheap, and only while this exact checkout page is open.
        var lastKnownRealValue = input.value;
        setInterval(function () {
            if (document.activeElement === shadow) { return; }
            if (input.value !== lastKnownRealValue) {
                lastKnownRealValue = input.value;
                shadow.value = input.value;
            }
        }, 500);
    }

    // --- Shared scan/enhance ----------------------------------------------

    function isInScope(input) {
        if (!registerFieldScope || !input.closest(REGISTER_FORM_SELECTOR)) { return true; }
        var isMsiField = input.hasAttribute('data-msi-field-kind');
        return registerFieldScope === 'external' ? !isMsiField : isMsiField;
    }

    function enhance(input) {
        if (input.dataset.msiPhoneEnhanced || input.type === 'hidden' || !isInScope(input)) { return; }
        input.dataset.msiPhoneEnhanced = '1';

        if (isBlocksInput(input)) {
            enhanceBlocks(input);
        } else {
            enhanceClassic(input);
        }
    }

    function scan(root) {
        selectors.forEach(function (selector) {
            (root || document).querySelectorAll(selector).forEach(enhance);
        });
    }

    // Some optimization plugins (WP Rocket, Autoptimize, ...) defer or delay
    // scripts, so DOMContentLoaded may already have fired by the time this
    // listener attaches — run immediately in that case instead of waiting
    // for an event that already happened.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { scan(); });
    } else {
        scan();
    }

    // A single MutationObserver, scoped to the checkout container, covers
    // re-scanning for BOTH renderers: classic checkout re-rendering the
    // form via AJAX (e.g. after a shipping country change) and WooCommerce
    // Blocks mounting/remounting parts of its React tree. Blocks doesn't
    // fire the jQuery `updated_checkout` event at all — relying on it (as
    // this script did before 3.38.0) left the Blocks phone field
    // permanently unenhanced after its first render.
    //
    // @since 3.38.0
    var checkoutRoot = document.querySelector('form.checkout, .wc-block-checkout, .wp-block-woocommerce-checkout') || document.body;
    var scanScheduled = false;
    var observer = new MutationObserver(function () {
        if (scanScheduled) { return; }
        scanScheduled = true;
        (window.requestAnimationFrame || window.setTimeout)(function () {
            scanScheduled = false;
            scan();
        });
    });
    observer.observe(checkoutRoot, { childList: true, subtree: true });
})();
