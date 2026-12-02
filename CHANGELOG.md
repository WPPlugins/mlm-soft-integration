# MLM Soft Integration #

## Changelog ##

## 2026-12-02 - version 3.52.2
* [MLM-4889] Security: admin-ajax endpoints of MSI checked only the MSI request signature, and the sign key is given to every logged-in user, so a customer could call admin handlers (change plugin options, return bonuses by coupons, set an NRM account ID to any user).
  * User capabilities: `AjaxApiTrait::addHandler()` takes a capability per handler, checked (`is_user_logged_in()`, `current_user_can()`) before the body and the signature; a refusal answers 403. `sendError()` takes an HTTP status. `$_REQUEST['handler']` is read with `isset()` and `sanitize_key()`. [AjaxApiTrait.php]
  * New `AjaxApiTrait::initAdminOnly()` for admin endpoints: only `wp_ajax_` (never `wp_ajax_nopriv_`, in debug too); a handler without a capability is refused.
    * `mlmsoft_v3_admin_ajax` (`get-options`, `update-options`, `get-admin-users`, `get-domain-signature`) — `manage_options`. [MLMSoftAdminApi.php]
    * `mlmsoft_v3_wc_admin_api_endpoint` (`get-available-order-statuses`, `get-wallet-operation-types`, `get-document-types`) — `manage_options`. [WCAdminApi.php]
    * `mlmsoft_v3_e_wallet_coupon_admin` (`return-bonuses`, `get-wallet-types`, `get-currencies`) — `manage_woocommerce`. [EWalletCouponAdminApi.php]
    * `mlmsoft_v3_user_profile_api` (`set-account-id`, `set-wp-user-info`) — `edit_users` and `edit_user` of the edited user; a change of the internal user status (option `allowedUsers` and the user meta) needs `manage_options` too. The account-info form on the user profile is shown only to a user who may edit that user. [MLMSoftAccountInfoBlock.php]
  * WordPress nonce (CSRF): every MSI admin-ajax request must have `_ajax_nonce` of the action `mlmsoft_v3_ajax` (`SignHelper::NONCE_ACTION`), checked first by `check_ajax_referer()`; a missing or expired nonce answers 403 "The page is out of date. Please refresh the page." The page params `$s` get the nonce `_n` next to the sign key `_k` (new `SignHelper::getFrontendParams()`, used by `SignedFrontendLoadingTrait::addSignKey()` and the E-Wallet block gateway). [AjaxApiTrait.php, SignHelper.php, SignedFrontendLoadingTrait.php, MLMSoftEWalletBlockGateway.php]
  * Frontend: `WPSignedEndpointBase` sends `$s._n` as `_ajax_nonce` (part of the signed query, so `SignHelper::validate()` is unchanged) and rejects a 403 answer with the message of the server. Rebuilt: admin, admin components, public components. [frontend/common]
  * Debug mode (`MLMSOFT_DEBUG`):
    * the request signature is skipped only with the new constant `MLMSOFT_DEBUG_SKIP_SIGN` as well (`MLMSoftDebug::skipSign()`); the nonce and the capabilities are checked anyway. [MLMSoftDebug.php, SignHelper.php]
    * the debug account of E-Wallet (`MLMSOFT_DEBUG_ACCOUNT`) is used only for a logged-in administrator, not for a guest or a customer. [EWalletApi.php]

## 2026-12-01 - version 3.52.1
* [MLM-4889] Fixed `PHP Warning: session_start(): Session cannot be started after headers have already been sent` for an unregistered user when Woocommerce checkout block support is enabled. [MLMSoftEWalletBlockGateway.php, SignHelper.php]

## 2026-12-01 - version 3.52.0
* [MLM-4889] Added module ewallet-blocks v.2

## 2026-11-27 - version 3.51.0
* [MLM-4610] Load fixes for newave.kz (05.10.2026: CPU at 100%, PHP-FPM out of workers).
  * API cache: the answers of `account/{id}/info`, `profile` and `position` are kept in a transient keyed by the request (URL and query params), with the "Cache expiration time" as a real TTL (in the object cache when the site has one). Before, they went to the usermeta of the current user and were never removed: 101 thousand rows / 1.9 GB on newave.kz, loaded by WordPress on every request. New `MLMSoftLocalUser::getApiCacheExpiry()`, `getApiCacheKey()`, `flushApiCache()`; `setApiCache()` and `getApiCache()` take optional `$params`; `isValidCacheUrl()` is public. `API_CACHE_META_KEY` is deprecated. [MLMSoftLocalUser.php]
  * Fixed: only GET requests with the integration token are cached. A PUT to `account/{id}/profile` matched the cached URL too and returned the cached GET answer without reaching NRM. A write now drops the cached answers of the account it changed. [MLMSoftApi3.php]
  * New database upgrade procedure `MLMSoftUpgrader` (option `mlmsoft_v3_db_version`, runs on `init` of an admin, cron or WP-CLI request). Step 1:
    * adds the index `mlm_meta_key_value (meta_key(191), meta_value(32))` to `wp_usermeta` unless it is there (online `ALGORITHM=INPLACE, LOCK=NONE` first): the user lookup by account ID (`MLMSoftLocalUser::loadByAccountId()`) took 126 ms (1 s under load) on newave.kz, 0.5 ms with the index. Same name as the index added by hand on newave.kz. [UsermetaAccountIndex.php]
    * removes the old `mlmsoft_v3_api_cache_*` rows from `wp_usermeta` in batches of 500 from Action Scheduler (hook `mlmsoft_v3_api_cache_usermeta_cleanup`, group `msi-api-cache-cleanup`), 20 s per run, and drops the object cache of the users it touches. [ApiCacheUsermetaCleanup.php]
  * Login (`MLMSoftAuthModule::checkUserAuth()`):
    * the password is saved (`wp_set_password()`, bcrypt + DB write) only when it differs from the local one. The check reuses the one done for the internal user test, so a login with an unchanged password runs bcrypt once;
    * the sync with NRM (`syncWithRemote()`) runs at most once per N minutes per user: new setting "Sync the user with NRM on login no more than once per, min" (Extra options → API caching, option `mlmsoft_v3_remote_sync_interval`, 30 by default, 0 = every login). The time of the last sync is in the usermeta `mlmsoft_v3_remote_sync_time`. A new user or a user without the account ID is synced at once. [MLMSoftOptions.php, MLMSoftApiCachingForm.php]
    * the filter `mlmsoft_auth_success` gets the loaded `MLMSoftRemoteUser` as the 4th argument, so handlers (the newave theme) do not load it from NRM again;
    * fixed: `MLMSoftLocalUser::setPassword()` updates the hash of the object too. The login link compared the password with the old hash right after saving the new one, so after a password change in NRM the first click did not log in.
  * Login link from the online office (`checkRemoteUserAuth()`): a repeat of the same link (username + token) does not log in again. The state is a transient by the hash of the link: while the first request runs (up to 60 s), a repeat waits for it up to 5 s; for 10 s after it, a repeat of a successful link sets the auth cookie of that user and redirects, a repeat of a failed one goes to the error. On 05.10 there were up to 233 attempts from one IP.
  * E-wallet: `get-payment-info` caches the wallets of the account (`account/{id}/wallet`) for 45 s in the transient `mlmsoft_v3_ewallet_wallets_{account id}`; the limits are computed on every call. The cache is dropped by `pay-with-bonuses`, by every wallet operation of a coupon (`EWalletCoupon::createWalletOperation()`) and when an order is created (`woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed`). [EWalletApi.php, EWalletCoupon.php]
  * Test: `bin/tests/mlm-4610-login-cache-test.php` (runs in WordPress via `wp eval-file`, NRM replaced by `bin/tests/harness/mlm-4610-nrm-mock.php`).
  * Extra options v.25. [frontend/extra-options]

## 2026-11-13 - version 3.50.2
* Added new method `MLMSoftPlugin::translateX()` to translate a message with context (`_x()`), accepting `$message`, `$context` and `$params` parameters. [MLMSoftPlugin.php]
* Added new hook `mlmsoft_integration_translatex`. [MLMSoftPlugin.php]
* Added PHPDoc descriptions to `mlmsoft_integration_translate` and `mlmsoft_integration_translatex` filters in `MLMSoftPlugin::translate()`.

## 2026-11-13 - version 3.50.1
* Fixed: Function _load_textdomain_just_in_time was called incorrectly. Translation loading for the mlmsoft-integration domain was triggered too early.
  * `WooBillingPhoneFieldModule` — the constructor no longer reads the field options; new `getOptions()` reads them once on first use. Every user of the options (`shouldEnqueue()`, `getRegisterFieldScope()`, `getAllowedCountryCodes()`) runs on `wp_enqueue_scripts` or later, i.e. after `init`. [WooBillingPhoneFieldModule.php]
  * `WooRegisterFieldsModule` — the constructor builds nothing; new `getCollection()` builds the field collection on first use (`getOptionFields()` uses it). A safeguard: creating the module early no longer translates anything. [WooRegisterFieldsModule.php]

## 2026-11-12 - version 3.50.0
* [MLM-4786] The domainSignature of NRM documents is now the full host of the site, computed on every order and never saved. Before, the plugin sent only the last two levels of the domain (stage.newave.ru → newave.ru) and saved them to the mlmsoft_v3_domain_signature option, so a stand that got a copy of the production database kept sending the production signature.
  * The signature is MLMSoftOptions::getDomainSignature(): the host of home_url() lowercased without a leading www.. MLMSoftWCOrder::getDomainSignature() delegates to it. [MLMSoftOptions.php, MLMSoftWCOrder.php]
  * Removed: the mlmsoft_v3_domain_signature option (MLMSoftOptions::$domainSignature) and the MLMSOFT_OPTION_DOMAIN_SIGNATURE constant are no longer read. A site whose host differs from the old signature (e.g. a subdomain) now sends its full host.
  * Settings → Base: the "Domain signature" field is no longer bound to the option. It shows the signature from the server (new admin handler get-domain-signature) as a disabled field. [MLMSoftAdminApi.php, MDomainSignature.vue]

## 2026-11-02 - version 3.49.4
* [MLM-4753] Fixes:
  * Fixed a TypeError that occurs when the formFields field is missing.
  * Type of $paymentModuleTranslations changed to array. [WCIntegrationOptions.php]

## 2026-11-02 - version 3.49.3
* [MLM-4753] Fixed TypeError in MLMSoftPlugin::translate().

## 2026-11-02 - version 3.49.1
* [NWP-183] Reworked the "EWallet info" tab of an e-wallet coupon attached to an order (the coupon edit page) and added the coupons orphaned before 3.49.0 to it. [EWalletCouponFrontend.php]
  * `showShortInfo()` is replaced by `generateCouponInfo()`: the same fields (EWallet, Account, WP user, Order, Payment) are shown as a card with a definition list and dashicons, in the WP admin colours.
  * The wallet currency, the account ID and the WP user ID are shown as tags. The account and the WP user link open in a new tab, the order status uses the WooCommerce `order-status` badge.
  * Data and markup are split: `getCouponInfoData()` collects the data, `renderCouponInfoAccount()`, `renderCouponInfoWPUser()` and `renderCouponInfoOrder()` build the values, `printCouponInfoStyles()`, `printCouponInfoTable()` and `printCouponInfoCard()` output the card. Styles are scoped by the `msi-coupon-info` class prefix.
  * All output values are escaped (`esc_html()`, `esc_url()`, `esc_attr()`), external links get `rel="noopener"`.
  * An orphaned coupon keeps `mlmsoft_v3_order_id`, but the order does not carry it (compared case-insensitively, as `EWalletOrderModule::releaseDetachedCoupons()` does). Such a coupon gets the "Not in the order" tag next to the order and the "This coupon is orphaned" warning: its bonuses may have been debited twice for one order, check the wallet operations in NRM before returning them.
  * A coupon whose order is not found shows the order ID without a link, the "Order not found" tag and the same warning.
  * A coupon attached to its order lists the orphaned e-wallet coupons of the same order ("The order has orphaned coupons"), with links. They are found by the new `getOrderOrphanedCoupons()` with the same query as `releaseDetachedCoupons()`, but trashed coupons are included too: such a coupon links to the coupon trash filtered by its code (`edit.php?s={code}&post_status=trash&post_type=shop_coupon`).
  * Added the new strings to `mlmsoft-integration.pot`, `mlmsoft-integration-en_US.po` and `mlmsoft-integration-ru_RU.po` (with the Russian translation), rebuilt the `.mo` files.

## 2026-10-29 - version 3.49.0
* [NWP-183] Fixed the bonuses of an e-wallet coupon staying debited for good when the classic checkout resumes an unpaid order without that coupon. The customer pays part of the order with bonuses (coupon A), places the order with a card / Kaspi gateway and does not finish the payment. `checkoutOrderCreated()` has written `mlmsoft_v3_order_id` to A, and `WC_Checkout::create_order()` has put a WooCommerce hold on A for the order (`_coupon_held_*`, for `woocommerce_hold_stock_minutes`, 60 on newave). Back on the checkout, `WC_Cart::check_cart_coupons()` counts that hold as a use (`WC_Discounts::validate_coupon_usage_limit()` makes no exception for the customer's own order) and removes A from the cart. `EWalletCartModule::couponRemoved()` keeps the bonuses because the order is unpaid (#3172), and `mayBeReapplyOrphanedCoupon()` skips a coupon attached to an order (3.32.3), so the customer sees no bonus discount and pays with bonuses again (coupon B). `create_order()` resumes the same order from `order_awaiting_payment` with B in place of A, and `checkoutOrderCreated()` writes the same order id to B. Once the order is completed, `EWalletCoupon::cancelPayment()` refuses to return A's bonuses ("Order #… has status completed. Payment cancellation has been stopped."), both from the coupon expiration task and from the admin panel: the customer has paid twice with bonuses for one order. [EWalletOrderModule.php]
  * `checkoutOrderCreated()` now first calls the new `releaseDetachedCoupons()`. It finds the published e-wallet coupons whose `mlmsoft_v3_order_id` is this order (one query by the `(meta_key, meta_value)` index) and cancels the payment of each one the order no longer carries (`$order->get_coupon_codes()`, case-insensitive), then logs `coupon_cancelled` ("Order #… resumed without the coupon. Payment cancelled.") and deletes the coupon, as `couponExpired()` does. The order is still unpaid at this point, so the `completed` guard in `cancelPayment()` (3.20.2) does not get in the way, and that guard itself is left unchanged.
  * Coupons still in the order, used coupons (`usage_count > 0`) and coupons without reserved bonuses are left alone. A missing coupon post is skipped without being recreated (MLM-4382).
  * An exception from `cancelPayment()` (e.g. api3 unreachable) does not break the checkout: it is logged as `coupon_cancel` with the error message, and the coupon is left to its expiration task. Other detached coupons of the order are still processed.
  * Coupons orphaned before this version are not touched. Returning their bonuses needs a one-off script, run only after checking the wallet operations in NRM.

## 2026-10-29 - version 3.48.4
* Added `Orders with multiple coupons` report.
  * Added `MLMSoftMultipleCouponOrders` class.
  * Updated extra options assets v.24.

## 2026-10-27 - version 3.48.3
* Fixed: the locale was detected correctly, but the plugin translations (text domain `mlmsoft-integration`) were not loaded on the front end at all.
  * Added `Domain Path: /languages` to the plugin header.
  * Moved `load_plugin_textdomain()` to the top of the `MLMSoftPlugin` constructor, before the integrations are registered.

## 2026-10-26 - version 3.48.2
* [MLM-4680] New statuses `External` and `External & Required` of the Phone (`billing_phone`) field on the Extra options → Register fields page.
  * Since 3.48.0 intl-tel-input is loaded only when the Phone register field is Enabled or Required (`WooBillingPhoneFieldModule::shouldEnqueue()`, the check was not in the 3.48.0 changelog). A phone field rendered by third-party code had to stay Disabled so that MSI does not output a second field, and lost its country flag and E.164 formatting (finwell.biz, mlm-soft-registration-types).
  * With an External status MSI does not output its own phone field, but loads the country-flag scripts for the `billing_phone` field on the page, by the same rules as for Enabled/Required: the Country flag checkbox and the page checks stay. Disabled still loads nothing.
  * Registration with an external phone (the field is not among the MSI fields):
    * `External` — the phone is optional: its uniqueness is checked only when it is filled in;
    * `External & Required` — the uniqueness is always checked, and an empty phone gives "Missing required profile field". A form that does not submit the field at all is not checked;
    * any other status keeps the previous default (Required);
    * `mlmsoft_integration_billing_phone_field_status` still overrides the status, now in both checks. The status is computed in the new `WCAccountModule::getExternalBillingPhoneFieldStatus()`. [WCAccountModule.php]
  * The statuses are offered and saved for the Phone field only; on any other field they are saved as Disabled. Until the setting is changed nothing changes. [RegisterFieldStatus.php, MLMSoftWooRegisterField.php, WooRegisterFieldsModule.php, WooBillingPhoneFieldModule.php, MLMSoftRegisterFieldsForm.php]
  * In a registration form (`form.woocommerce-form-register`) the country-flag script enhances only the phone fields of the selected status: the MSI register field (`data-msi-field-kind`) for Enabled / Enabled & Required, the fields of third-party code for External / External & Required. Before, it enhanced every `billing_phone` of the form, e.g. both the MSI field and the mlm-soft-registration-types one. Checkout and edit-address are not affected. The scope is passed as `MSIBillingPhoneField.registerFieldScope` (`msi` / `external`). [WooBillingPhoneFieldModule.php, mlmsoft-billing-phone-field.js]
  * Admin: `External` and `External & Required` items in the "Field status" select of the Phone field, the field header shows "(external)" (with "*" for External & Required); the label and Country codes inputs of an external field are highlighted like those of an enabled one. [FieldStatusSelect.tsx, BillingPhoneFieldSet.tsx, FieldItem.tsx, FieldLabel.tsx, SortableItem.tsx]
  * The value of the $country variable is added to the helper text of the settings page, Resgister Form tab. [WooRegisterFieldsModule.php][WooBillingPhoneFieldModule.php]
  * Reset tokens after saving options from the $trackingOptions array. [MLMSoftOptions.php][MLMSoftAdminApi.php]
  * Updated extra options assets v.23;
  * Regression test `bin/tests/mlm-4680-external-phone-field-test.php`.

## 2026-10-19 - version 3.48.1
* Fixed uncaught TypeError: abs(). Using automatic typecoercion. [EWalletCoupon.php]

## 2026-10-18 - version 3.48.0
* Prevented multiple email notification.
  * One notification per address per coupon. `cancelPayment()` is reached once per `woocommerce_cart_item_removed`, and a single request can fire that hook several times — e.g. WPC Product Bundles removing a bundle and then each of its child items on `woocommerce_cart_loaded_from_session`.
* [MLM-3869] 
  * Sponsor field settings on the Extra options → Register fields page:
    * the readonly attribute stays a checkbox (review: a "Read only / Read + write" select was confusing).
    * new select "Sponsor info under the field": Disabled / Full name / ID + Full name (`sponsor_display`, default Disabled). When the sponsor came from the referral link and the sponsor field is readonly, the registration form shows "Sponsor: …" under the sponsor field. An editable field gets no line (review): a sponsor typed by hand would not match it. The checkout gets no line either, its sponsor field is always editable. The select has a hint explaining this and that it is unrelated to the field label. There is no "ID" item (review): the field itself already shows the ID. Until the setting is saved the form is unchanged. [SponsorDisplaySelect.tsx, SponsorDisplay.php, MLMSoftWooRegisterField.php, WooRegisterFieldsModule.php, WCAccountModule.php, languages]
    * updated extra options assets v.22;
  * "Volume change document" on the Documents tab is now a dropdown of the document types of the NRM project (`GET document-registry/document-type`) instead of a free text field. The saved value is stored as before (the document type `name`) and is passed to `sendVolumes()` unchanged, so no migration is needed.
    * Batch document types are not offered: the plugin creates documents with `document/create` only.
    * A saved value that NRM does not return, or every saved value while NRM is unavailable, stays in the list marked "not found in NRM", so saving the page never replaces it. Unlike !180 (reverted in 3.42.0-Beta2), nothing falls back to a hardcoded type.
    * New admin AJAX handler `get-document-types` in `WCAdminApi`, new `MDocumentTypeOption.vue`. [WCAdminApi.php, MDocumentTypeOption.vue, DocumentSettings.vue]

## 2026-10-16 - version 3.47.0
* [MLM-4483] Finds the already paid order the current checkout submission repeats.
  * `order_awaiting_payment` alone is not enough {@see v.3.44.0}: `WC_Order::payment_complete()` resets it to `false` in the same request the payment succeeds in, and the Stripe deferred intent flow does not empty the cart (it is emptied on the "order received" page only). So after a synchronous card payment whose response never reached the client the session holds the full cart and no order. Only a payment completed outside of the session (e.g. by a webhook) leaves `order_awaiting_payment` pointing to the paid order. Hence the fallback: the latest paid checkout order of the current customer, created within {@see WCCheckoutModule::REPEATED_CHECKOUT_WINDOW}, with the same cart hash. Guests are not looked up: matching by billing email would redirect anyone who types that email to the "order received" page of somebody else's order.

## 2026-10-14 - version 3.46.1
* [MLM-4630] Updating the Extra Options module building.
  * updated extra options assets v.21;

## 2026-10-13 - version 3.46.0
* [MLM-3911] The payment waiting time has been set in the settings:
  * The time to pay for an order paid partly with bonuses is now a setting: `Payment gateway` tab of the WooCommerce integration → `Payment waiting time, min` (`e_wallet_payment_timeout`, 5…10080, default 120). When it runs out, an unpaid order is cancelled and the bonuses are returned to the wallet. It used to be hardcoded to 2 hours (`E_WALLET_EXPIRATION_TIME`). Until the option is saved nothing changes. The new value applies to bonuses debited after saving; tasks already in the scheduler keep their time. Also available as the `mlmsoft_v3_e_wallet_expiration_time` filter (seconds). [EWalletCouponModule.php, EWalletCartHelper.php, EWalletApi.php, WCIntegrationOptions.php]
  * WooCommerce no longer cancels such an order by its own "Hold stock (minutes)" (60 by default) while the coupon expiration task is pending — otherwise a timeout longer than that never took effect. Orders without a pending task are cancelled by WooCommerce as before. [EWalletOrderModule.php]
  * Admin: 
    * new `Payment waiting time, min` field (`WCOptions.EWalletPaymentTimeout`) on the `Payment gateway` tab. [EWalletGateway.vue, WCOptions.ts, ru-RU.json, en-US.json]
    * the `Currency and wallet match` table on the `Payment gateway` tab got a grey background (`#f4f3f3`), a top margin and padding; its toolbar no longer has the white light-theme background. [EWalletGateway.vue]

## 2026-10-12 - version 3.45.0
* [MLM-4441] Added support for country codes with flags for the `billing_phone` field:
  * support can be enabled/disabled in the settings;
  * you can specify a list of countries;
  * it works for phone field on the Checkout, My account and Change address pages;
  * updated extra options assets v.20;

## 2026-10-08 - version 3.44.0
* [MLM-4483] Prevents a duplicate order when the checkout form is submitted again after the previous submission has already been paid. 
  * The payment of the first submission can complete on the server while the client never receives the response (e.g. proxy timeout, mobile connection drop). The cart is still in the session, so WooCommerce would create a new order, because `WC_Checkout::create_order()` resumes `order_awaiting_payment` only in `pending`/`failed` status. If `order_awaiting_payment` is already paid and has the same cart hash, the cart is emptied and the customer is redirected to the "order received" page of that order.

## 2026-10-07 - version 3.43.0
* [MLM-4483] Saves volume product fields for line items created outside of checkout (e.g. Subscriptions For WooCommerce renewal orders, admin, REST).

## 2026-10-06 - version 3.42.0
* Fixed the e-wallet coupon (and its reserved bonuses) silently disappearing from nothing more than loading a page, with no cart-changing action by the customer. `CartController::normalize_cart()` (WooCommerce Store API) silently clamps a cart item's quantity to its current stock/quantity limits, and `AbstractCartRoute::get_response()` runs it unconditionally on *every* request to `/wc/store/v1/cart` — including a plain read: WooCommerce core's own MiniCart block ships a JS module that GETs that exact endpoint on every page it renders on (confirmed live on `/shop`, nothing cart/checkout-specific about it), and this plugin's host themes have been seen doing the same server-side for unrelated hydration purposes (confirmed live on a theme's own `/cart`/`/checkout` hydration call). When a clamp happens, `set_cart_item_quantity()` calls `WC_Cart::set_quantity()`, which unconditionally fires `woocommerce_cart_item_set_quantity` — the same hook `cartUpdated()` listens on to treat "the cart changed" as a reason to drop the coupon. Reproduced live: an applied coupon's own `cancelPayment()` backtrace (`mlmsoft_v3_backtrace_cancel_pay_bonuses`) showed it was removed via exactly this chain, from a plain checkout page reload. A before/after quantity comparison would not have fixed this — `normalize_cart()` only calls `set_cart_item_quantity()` when the clamped quantity genuinely differs from the current one, so old and new are always different in the trigger case too. Every legitimate customer-initiated quantity change (the classic cart page's "Update cart" form, a Store API PUT/PATCH from the Blocks cart's quantity stepper, a Store API add-to-cart POST) is a write request; a plain GET is never how a customer changes their cart quantity, and by HTTP convention is specifically supposed to carry no customer-visible side effects — a reliable, generic signal regardless of which caller ends up invoking `normalize_cart()`. `woocommerce_cart_item_set_quantity` is now routed through a new `maybeCartUpdatedOnQuantitySet()`, which skips the coupon removal when the current request's HTTP method is GET or HEAD; the other three actions `cartUpdated()` is hooked on (`woocommerce_add_to_cart`, `woocommerce_cart_item_removed`, `woocommerce_cart_item_restored`) are unambiguous, always-real cart-content changes regardless of method, and are left pointed at `cartUpdated()` directly. Verified live: a genuine `add_to_cart` (POST, real quantity change) still correctly removes the coupon. [EWalletCartModule.php]
* Fixed `mayBeReapplyOrphanedCoupon()` racing `cartUpdated()` within a single request and leaking a raw, internal coupon code to the customer as `Код купона «e-wallet-pay_…» уже использован!`. `cartUpdated()` (hooked on `woocommerce_add_to_cart` and friends) intentionally removes the e-wallet coupon whenever the cart changes, since its fixed amount was computed against the old total — but `mayBeReapplyOrphanedCoupon()` (hooked on `woocommerce_before_calculate_totals`, which WooCommerce fires several times per request) cannot tell that apart from a coupon lost by accident (a session reset, a payment-provider redirect), and tries to silently restore it, colliding with WooCommerce's own duplicate-application guard. The Russian `.po` translation of core's `"Coupon code \"%s\" already applied!"` reads as "already used" (usage-limit/expired), which made the actual mechanism — a redundant same-request re-apply, not an expired or over-used coupon — hard to read from the symptom alone. Reproduced live: applied a wallet coupon, then added a product via `wc-ajax=add_to_cart`, and captured request-scoped debug logging of `EWalletCartHelper::isCouponAppliedToCart()` and both hooks around it, which also ruled out an initial "stale cached cart" theory (`WC()->cart` was confirmed identical and current on every check). Added `EWalletCartModule::$couponIntentionallyRemoved`, set by `cartUpdated()` right after it removes the coupon and checked as the first guard in `mayBeReapplyOrphanedCoupon()`; this is a separate, request-scoped flag from the existing `static $alreadyAttempted` guard added in 3.32.2, which solves an unrelated problem (repeat re-attach attempts across multiple recalculations, not this specific intentional-removal race). [EWalletCartModule.php]

## 2026-09-30 - version 3.38.0
* Fixed boolean props always rendering as "on" regardless of the value passed in, e.g. `simple-number-input` in `MLMSoftEWalletGateway::payment_fields()`. `ComponentLoaderBase::getComponentHtml()` built each attribute with a plain string cast (`$key.'="'.$value.'"'`), and `(string) false` is an empty string — so a `false` prop still rendered as `key=""`, an attribute that IS present in the markup, just with an empty value. Any custom element that reads the attribute by presence (the same convention native boolean attributes like `disabled`/`checked` use) treats that as true regardless of the empty value, so a caller passing `false` had no way to actually turn the prop off. Reproduced live via `<e-wallet-payment>`: the rendered tag carried `simple-number-input=""` despite `payment_fields()` passing `false`, and the component's simplified number input showed unconditionally instead of only when explicitly requested. `getComponentHtml()` now applies real HTML boolean-attribute semantics: `false`/`null` are omitted from the tag entirely, `true` renders as the bare attribute name, and every other value keeps the existing `key="value"` behavior unchanged. [ComponentLoaderBase.php]

## 2026-09-19 - version 3.37.0
* [MLM-4178] HPOS compatibility for order meta. The plugin wrote its order meta with `update_post_meta()`, which on a site running HPOS as the authoritative store lands next to a `shop_order_placehold` row that WooCommerce neither shows nor reads. Measured on top-lak.shop (HPOS on, sync off): `mlmsoft_v3_volumes_sent` had 42 617 rows in `wp_postmeta` and 0 in `wp_wc_orders_meta`, while a sibling plugin writing through the CRUD layer had it the other way round. `setReferral()`, `getReferralId()`, `sendVolumes()` and `isVolumesSent()` now go through `update_meta_data()` / `get_meta()` / `save()`, so the value follows whichever store WooCommerce treats as authoritative. [MLMSoftWCOrder.php]
  * `isVolumesSent()` is deliberately looser than the `=== '1'` it replaces: within the request that just wrote the flag `get_meta()` returns the PHP `true` still held in memory, and answering "not sent" there would send the volumes to NRM a second time.
  * Both writers now refuse an order with no id. `update_post_meta(0, ...)` was a harmless no-op; the CRUD layer would have created a row keyed to order 0.
  * Behaviour note: `setReferral()` now performs a full `$order->save()`, so it fires `woocommerce_update_order`. In compatibility mode that is what makes WooCommerce backfill the HPOS tables for the order immediately.
* [MLM-4178] Declared compatibility with `custom_order_tables`. Registered from the main plugin file, where `MLMSOFT_V3_PLUGIN_FILE` identifies this plugin to `FeaturesUtil`. [mlm-soft-integration.php]
* [MLM-4178] Fixed the order link in the used e-wallet coupon panel: `post.php?post={orderId}` is "Post not found" on an HPOS site, so it now points at `admin.php?page=wc-orders&action=edit&id={orderId}`, the shape `WCAdmin::getOrderLink()` already used. [EWalletCouponFrontend.php]
* [MLM-4178] Added a one-off migration that moves the order meta the old writes left in `wp_postmeta` into `wp_wc_orders_meta`. The plugin ships to tenants nobody watches after an update, so the migration is built to be inert everywhere it is not needed: without the HPOS tables, or with nothing to move, it issues no write at all, and the automatic run additionally requires HPOS to be the authoritative store — a tenant in compatibility mode is already consistent, because WooCommerce backfills the HPOS tables itself. It is idempotent (`wp_wc_orders_meta` carries no unique key on `(order_id, meta_key)`, so `ON DUPLICATE KEY UPDATE` would never fire and a second run would duplicate every row — an anti-join is used instead), additive (nothing is deleted from `wp_postmeta`, which stays as the way back), batched and resumable through Action Scheduler, and prefix- and collation-safe. [HposOrderMetaMigrator.php]
  * Runs are mutually exclusive, through a MySQL advisory lock: the automatic Action Scheduler run and a manual one can otherwise overlap, and the anti-join is no defence against that — both runners read the same range, both find the row missing and both insert it. A de-duplication pass (own keys only, keeps the earliest row) runs at the end, and `--apply` performs it even when there is nothing left to move. That pass earns its keep on real data: on dev.top-lak.shop `wp_postmeta` itself held 42 871 rows for 42 870 orders, so the migration faithfully carried a pre-existing duplicate across and then cleaned it up.
  * Manual entry point, needed on a site still in compatibility mode where the automatic start holds off: `wp mlmsoft hpos-migrate` for the status and `wp mlmsoft hpos-migrate --apply` to run it to the end. It lives inside the plugin because the release package drops `bin/`; the same thing is available from a checkout as `wp eval-file .../bin/tools/mlm-4178-migrate-order-meta.php [apply]`. Safe to re-run either way.
  * Added a regression test with its own stub harness that keeps the two meta stores apart, so it can tell "the value was saved" from "the value was saved where HPOS will never look". `php bin/tests/mlm-4178-hpos-order-meta-test.php`; pointed at 3.35.4 it fails seven checks. [mlm-4178-hpos-order-meta-test.php, wc-order-stubs.php]

## 2026-09-18 - version 3.35.5
* Fixed a fatal error that lost the order when a new customer registered through WooCommerce checkout. `WCAccountModule::createdCustomer()` signs in to api3 as the buyer purely to obtain the account to link the WordPress user to, and passed the result straight to `MLMSoftLocalUser::loadFromRemote()`, which calls `getAccountField()` on it. `loadByLoginAndPass()` returns a `WP_Error` on any failed sign-in — an expired token, api3 unreachable, a login the platform does not accept — so any of those raised `Call to undefined method WP_Error::getAccountField()` inside `wc_create_new_customer()`: the shopper saw the critical-error page, the NRM account had already been created, and the order was never placed. The failure is now logged and the request continues, leaving the account unlinked instead of dropping the sale. `loadFromRemote()` returning `false` — which it does for a user created moments earlier, since it carries no account id yet — is handled the same way, falling back to the user id the hook was given. Reproduced on a live stand before and after. [WCAccountModule.php]

## 2026-08-31 - version 3.35.4
* [MLM-4372] Fixed the access token never getting refreshed once expired: api3 answers an expired token with 403 Forbidden, not 401, but `send()` only retried via `refreshToken()` on 401. Every request kept failing with the same stale token until an admin manually re-saved the integration settings (which only bought another access-token TTL before the same failure returned). `send()` now retries on both 401 and 403. Verified live: token expired, next request got 403, refreshed via the still-valid refresh token, retry succeeded. [MLMSoftApi3.php]

## 2026-08-31 - version 3.35.3
* [MLM-4382] Fixed coupon with no wallet id and a zero amount cannot be cancelled through the API: `createWalletOperation()` throws `The coupon was not created correctly` before it reaches the wallet, so the reserved flag was never cleared and every later attempt threw again — the coupon became impossible to remove from the cart. Nothing was ever debited for it (@see self::hasNothingToReturn()), so release it locally and report the cancellation as done, letting the caller drop and delete it.

## 2026-08-26 - version 3.35.2
* [NWP-169] Fixed a fatal error that crashed cart-item removal (and add-to-cart / quantity-change) whenever the cart held a stale e-wallet coupon whose account/wallet postmeta was missing: `createWalletOperation()` throws `Exception("Купон не был создан корректно")`, and `cartUpdated()` — unlike the identical `removeEWalletCoupon()` call in `couponRemoved()` — had no exception handler, so the exception propagated uncaught through `WC_Form_Handler::update_cart_action()` / `WC_Cart::remove_cart_item()`, killing the whole request before the item was ever removed. `cartUpdated()` now catches the exception and surfaces it as a WooCommerce notice instead, same as `couponRemoved()` already does. [EWalletCartModule.php]

## 2026-08-24 - version 3.35.1
* [MLM-4328] Fixes:
  * Fixed false `Request validation error (internal digest)` on signed WooCommerce e-wallet AJAX requests by validating the exact raw query string and deterministic RFC3986/RFC1738 fallbacks. Signature comparison now uses `hash_equals()`. [SignHelper.php]
  * Typed params. [SignHelper.php]
* [MLM-4332] New feature:
  * SSO LK->Shop: If the user is logged in under the specified name, the site will open; otherwise, log out and log in with the new credentials. [MLMSoftAuthModule.php]
* [MLM-4332] Fixes: 
  * Frontend component entry scripts now use const MLMSOFT_INTEGRATION_VERSION as an asset version to prevent stale JavaScript after plugin updates. [FrontendLoadingTrait.php]
  * Typed params. [FrontendLoadingTrait.php]

## 2026-08-21 - version 3.34.0
* [MLM-4262, MLM-4364] An e-wallet coupon could pay for 100% of an order despite a lower "maximum percent to pay with bonuses" setting. Root cause: the percentage was validated once, when the coupon was created, against the cart total at that moment, and the coupon itself was an ordinary `fixed_cart` WooCommerce coupon with no tie to the customer it was created for. Its code — displayed in the cart — could therefore be pasted into the promo code field of any other customer's checkout, where the frozen amount covered a smaller cart in full.
  * An e-wallet coupon is now refused for anyone but the account its bonuses were debited from (`woocommerce_coupon_is_valid`). Coupons still carrying no account id, and coupon validation against a `WC_Order` — the order edit screen, REST, WP-CLI — are left alone, so orders already placed keep their coupons. [EWalletCouponModule.php]
  * The amount is re-checked against the maximum payable percentage right before the order is created, where the shipping method, fees and taxes are final: on `woocommerce_checkout_process` for the classic checkout and on `woocommerce_store_api_checkout_update_order_from_request` for the checkout block, which fires after the draft order is built and before the payment is processed (a `RouteException` there is returned to the shopper, unlike a notice). Over the limit, the payment is cancelled — bonuses go back to the wallet — and checkout stops with a message asking the customer to pay with bonuses again. This also covers lowering the total after paying, e.g. by switching to free shipping. [EWalletCouponModule.php]
  * The server-side amount limit now also honours `mlmsoft_v3_gateway_e_wallets` subscribers, so per-product and per-category wallet restrictions built on that filter are no longer merely cosmetic and cannot be bypassed by calling the endpoint directly. Added `EWalletCouponModule::getWalletMaxAmount()` as the single source of truth for the limit, used by `EWalletApi::getMAxAmountForWallet()`. [EWalletCouponModule.php, EWalletApi.php]
  * Added the `coupon_rejected` action to the coupon log. [MLMSoftCouponLogger.php]
  * Added new translations.
  
## 2026-08-18 - version 3.33.0
* [NWP-100] A helper class `EWalletCouponMonitor` has been added for coupons, which prevents tasks from being lost, leading to bonuses not being returned on time.
  * Usage `EWalletCouponMonitor` class. Typed params. [WCPaymentModule.php]
  * Remove depreacated code. Usage `EWalletCouponMonitor` class. Typed params. [WCPaymentBlockModule.php]
  * Typed params. [EWalletCouponModule.php]
  
## 2026-08-13 - version 3.32.4
* [MLM-4333] Changed filter name to prevent conflict with filter in MLMSoftPlugin::translate function. [EWalletCartModule.php]

## 2026-08-04 - version 3.32.3
* [MLM-4262] Fixed the automatic re-attach of an orphaned e-wallet coupon (3.31.0) showing the customer WooCommerce's "coupon usage limit has been reached" error — twice — on the cart page after they placed an order and came back from the payment provider. `WC_Checkout::create_order()` holds a limited coupon via `hold_applied_coupons()`, and a held coupon counts towards its usage limit until the payment goes through, so re-applying it fails; the message reached the customer because `WC_Cart::apply_coupon()` surfaces the refusal as a notice, once per `calculate_totals()` call. [EWalletCartModule.php]
  * A coupon that is already attached to an order (`mlmsoft_v3_order_id`) is no longer a re-attach candidate — the order carries it, the cart should not.
  * The remaining candidate is checked with `WC_Discounts::is_coupon_valid()` before applying, so any other refusal (expiry, holds) stays silent instead of pushing core's coupon errors at the customer.
  * The re-attach runs at most once per request; totals are recalculated several times per cart page render, which is what made the message appear twice.
* [MLM-4263] The `WC_Cart::remove_coupon` parameter has been fixed. [EWalletCartHelper.php]

## 2026-08-03 - version 3.32.1
* Fixed my-account registration ignoring the entered Sponsor ID and sending `sponsorId = 0` to the API (`sponsorId parameter required`), when Register Form settings were out of sync with legacy WooCommerce Base options. [WCAccountModule.php]
  * `getReferralFromRequest()` now resolves the sponsor field type from `register_fields` (with fallback to legacy options and posted fields). Added `getSponsorProfileFieldType()`.
  * Clearer validation when Sponsor ID is missing or the remote API throws on account create. [WCAccountModule.php]
* Fixed Sponsor ID / invite code field becoming `readonly` after the first failed registration submit even when the admin readonly option was off. Readonly is kept only when the value came from the referral cookie (e.g. arrived via an invite link); the `required`/`readonly` admin defaults themselves are unchanged (still default to enabled). [WCAccountModule.php]
* Fixed Sponsor ID / invite code field permanently losing its `readonly` state after the *first* failed registration submit for any reason (e.g. "Аккаунт с таким номером телефона уже зарегистрирован."), even though the visitor never touched it. A `readonly` HTML input is still submitted with the form, so `$_POST` always contains the cookie-prefilled value on re-render; the previous check (`3.32.1`) only looked at whether `$_POST` had a value, so it always concluded the field was "edited". Now compares the rendered value against what the referral cookie alone would provide (`getCookieFieldValue()`) instead of just checking `$_POST` presence. [WCAccountModule.php]
* Fixed required-field validation on registration using the collection key instead of `field_name` (broke invite-code mode). [WCAccountModule.php]
* Fixed a missing/invalid Sponsor ID surfacing as WordPress's generic "Нельзя создать пользователя с пустым логином." ("Cannot create a user with an empty login name.") instead of the real error. `newCustomerData()` (hooked on `woocommerce_new_customer_data`) returned `WP_Error` on failure, but that filter's result is passed straight into `wp_insert_user()` without an `is_wp_error()` check; `wp_insert_user()` casts a `WP_Error` object to `(array)`, which yields its own `errors`/`error_data` properties instead of `user_login`/`user_email`/`user_pass`, so the real user data was silently lost. Now throws `Exception` instead, which `WC_Form_Handler::process_registration()` catches and displays correctly. Also added an earlier, safe "Sponsor ID is required" check in `checkRegistrationPossibility()` (on `woocommerce_registration_errors`) so registration fails fast before hitting the remote API. Added filter `mlmsoft_integration_sponsor_required`. [WCAccountModule.php]

## 2026-07-30 - version 3.32.0
* Fixed WooCommerce volume product fields (CV/PV/etc) not matching between the order edit screen and NRM:
  * Fixed `status` type product fields (e.g. `ProductType`, `IsCommissionable`) being dropped from the volumes payload when the value was `0`/`'0'`, because `empty()` treated a valid `0` as "not set". [MLMSoftWCOrder.php]
  * The order edit screen now shows a "Total {field name}" row for every configured `volume` type product field (not just a single row hardcoded to the `PV` alias). [WCAdmin.php]
  * Added `MLMSoftWCOrder::getVolumeTotals()` as the single source of truth for volume aggregation, shared by the NRM payload (`sendVolumes()`) and the order edit screen totals. Added filter `mlmsoft_integration_order_volume_totals`. [MLMSoftWCOrder.php]
  * Order volumes are now read only from the order items snapshot (`_msi_*`), never from the current product card: card values change over time and made WooCommerce reports diverge from NRM. `sendVolumes()` now skips orders without a snapshot and adds an order note instead of sending values taken from the current product card. The "has a snapshot" check is done inside `getVolumeTotals()` itself, so any caller safely gets `[]` instead of a misleading map of zeros. [MLMSoftWCOrder.php]
  * Added `MLMSoftWCOrder::getCVSum()`/`getCVTotal()` and fixed `MLMSoftWCOrderItemProduct::getCV()`/`getCVTotal()` to read the `CV` alias directly instead of aliasing to `PV`. [MLMSoftWCOrder.php, MLMSoftWCOrderItemProduct.php]
  * Fixed the checkout volume fields snapshot (`_msi_*`) not resolving the parent product for variations, inconsistent with `getInvoiceData()`/`getVolumeSum()`. [WCOrderModule.php]
* Fixed the text domain used in some translatable strings not matching the plugin's registered text domain `mlmsoft-integration`, which meant those strings could never be translated regardless of the site locale: `woocommerce-mlm` in `WCAdmin.php` (product volume field labels) and `mlmsoft` in `MLMSoftAuthModule.php` (login error). [WCAdmin.php, MLMSoftAuthModule.php]
* Guard EWalletCartModule::mayBeReapplyOrphanedCoupon() against missing account ID. [EWalletCartModule.php]

## 2026-07-22 - version 3.31.0
* Added `CurlHandle` type. [RemoteRequest.php]
* Added PHP version check to prevent warnings `Function has no effect since PHP 8.0`. [MLM-4140][RemoteRequest.php]
* Added a check for the `checkout_pay_page` to prevent the MSI payment module from being displayed. [EWalletCartModule.php]
* Re-apply e-wallet coupon dropped by a session reset mid-checkout. [MLM-4201]

## 2026-07-17 - version 3.30.0
* New feature: Add registration fields without coding. [MLM-3868] 
  * `First name`, `Last name`, `Phone`, `Birth date`, `Sponsor ID` fields for `my-account` page.
  * `Sponsor ID` field for `checkout` page.
  * MLMSoftAdminExtraPanel v.18
  * The `Sponsor ID` field options are hidden on the Woocommerce->Base settings page.
  * Handling the case when the `billing_phone` field is added to the registration page by third-party code.

## 2026-07-09 - version 3.28.7
* Fixed an issue with saving WooCommerce product fields with Cyrillic names on the admin panel settings page. [SignHelper.php]

## 2026-07-01 - version 3.28.6
* Administrators must always be internal users. If they are not, the flag will be forced to true. [MLMSoftLocalUser.php]

## 2026-07-01 - version 3.28.0
* Fixed missing `Stable Tag` field in `readme.txt` and added version substitution in CI pipeline. [MLM-4154]
* Tested up WP to 7.0

## 2026-06-30 - version 3.27.0
* The `forceCreateDocument` boolean parameter has been added to the sendVolumes function. [MLMSoftWCOrder.php]

## 2026-06-16 - version 3.26.0
* Prohibit double use of coupons of the same type. [EWalletCoupon.php]
* Coupon type has been added to the checking function. [EWalletCartHelper.php]
* Added new translations.
* Removed deprecated code.

## 2026-06-11 - version 3.25.0
* Fixed issue with `MeaSoft Delivery Plugin` plugin. [MLMSoftAdminExtraPanel.php]

## 2026-06-09 - version 3.24.1
* Using default parameters in log function. [MLMSoftCouponLogger.php]

## 2026-06-09 - version 3.24.0
* Added logging subsystem.
  * Logging classes have been added to the core.
  * Logging of coupon transactions has been added.

## 2026-06-04 - version 3.23.0
* Plugin options page:
  * Using a unique nonce name to prevent conflicts with third-party plugins. [MLMSoftAdminExtraPanel.php]
  * Added `media-editor` handle to the array of internal scripts to deregister them to avoid conflict. [MLMSoftAdminExtraPanel.php]  

## 2026-05-29 - version 3.22.0
* Added locking of the payment process via EWallet to prevent incorrect transactions.
  * MLMSoftAdminExtraPanel v.17
  * Updated translations.

## 2026-05-27 - version 3.21.0
* Added settings to on/off the logging `backtrace` when deleting a coupon.
* Sending email notifications about important events
  * Added `MLMSoftMailer` class.
  * Added a notification for attempting to remove a coupon for an order with the `Completed` status.
	
## 2026-05-22 - version 3.20.3
* Added the ability to view Backtrace for deleted coupons for administrators.
  * Added backtrace info to description column on the shop_coupon page. [WCAdmin.php]

## 2026-05-20 - version 3.20.2
* Prevent e-wallet payment cancellation if order status is "Completed".
* The `cancelPayment` function now returns a boolean result. [EWalletCoupon.php] 

## 2026-05-15 - version 3.20.1
* Added caching for requests from authorized users.
* MLMSoftAdminExtraPanel v.15

## 2026-05-06 - version 3.19.11
* Suppressed undefined constant message in `MLMSoftDebug` class. [MLMSoftDebug.php]
* Added `mlmsoft_integration_api_request_profiling` action. [MLMSoftApi3.php]
* Checking the constants `DOING_AJAX`, `DOING_CRON`, `REST_REQUEST` and `wp-json` string to reduce the number of API requests when checking the referral code. [MLMSoftPlugin.php]

## 2026-04-29 - version 3.19.10
* Prevent duplicate `Online office authorization` request in NRM. [MLMSoftRemoteUser.php][WCOnlineOfficeModule.php]

## 2026-04-22 - version 3.19.9
* Remove unnecessary symbols from the phone number. [WCAccountModule.php]

## 2026-04-13 - version 3.19.8
* Added `mlmsoft_integration_get_invoice_data` filter. [MLMSoftWCOrder.php]
* MLMSoftAdminExtraPanel v.14
  * Added `Get Queue Status` button (API inspect tab).
  * Renamed selection items in the payment module drop-down list (Translations tab).
  * The `axios` module has been removed from the source code.

## 2026-03-15 - version 3.19.7
* Added options to the error handling form.
  * Added `sequence`, `interval` options. [MLMSoftErrorHandlingForm.php]
  * Added `saveFields` method. [MLMSoftErrorHandlingForm.php]
  * Added property `errorHandlingProps`. [MLMSoftOptions.php]
  * MLMSoftAdminExtraPanel v.1.12.0
  
## 2026-03-12 - version 3.19.6
* Added support for handling NRM API errors (500-504).
  * MLMSoftAdminExtraPanel v.1.10.0
  * Added `MLMSoftApiErrorHandler` class. [MLMSoftApiErrorHandler.php]
  * Added `MLMSoftErrorHandlingForm` class. [MLMSoftErrorHandlingForm.php]
  * Added `PLUGIN_NOTE_PREFIX` const. [MLMSoftPlugin.php]
  * Using the scheduler to create requests after API errors occur. [MLMSoftApi3.php]
* Fixed issue with `WPML Multilingual CMS` plugin. [MLMSoftAdminExtraPanel.php]

## 2026-02-12 - version 3.19.5
* Refactoring the code for the `showShortInfo` function. [EWalletCouponFrontend.php]

## 2026-02-12 - version 3.19.4
* Prevent coupon from being permanently deleted from trash for all roles except administrator. [EWalletCouponFrontend.php]

## 2026-02-11 - version 3.19.3
* Updated content `EWallet info` tab on coupon page in the admin area. [EWalletCouponFrontend.php]
  * Added link to parent order.
  * Added warning message.
  * Added translations.

## 2026-02-09 - version 3.19.2
* Added an order ID to coupons for easy searching in the admin area. [WCAdmin.php]
* Refactoring code to handle expired coupons. [EWalletCouponModule.php]

## 2026-02-04 - version 3.19.1
* MLMSoftAdminExtraPanel v.1.9.0

## 2026-02-02 - version 3.19.0
* Removed POS integration completely. [integrations/pos/, MLMSoftPlugin.php, frontend/admin, frontend/public-components, frontend/common, languages/]
	* Deleted `PosIntegration` class and related files. [integrations/pos/]
	* Removed POS from admin panel menu and routes. [frontend/admin/src/]
	* Removed `PosWarehouseSelect` component. [frontend/public-components/src/components/posWarehouseSelect/]
	* Removed `PosWarehouse` model. [frontend/common/src/models/api/PosWarehouse.ts]
	* Removed POS translations. [languages/]

## 2026-02-02 - version 3.18.0
* Removed unused API2 code. [MLMSoftPlugin.php, MLMSoftOptions.php, MLMSoftAdminPanel.php, routes/index.ts, api/index.vue]
	* Deleted `MLMSoftApi2` class and related files. [core/api/api2/]
	* Removed API2 settings section from admin panel. [api/index.vue]
	* Removed `api2token` option. [MLMSoftOptions.php]
	* Removed deprecated-api2 CSS class management. [MLMSoftAdminPanel.php]

## 2026-01-23 - version 3.17.3
* Fixed navigation: clicking on the first menu item "MLM Soft" now opens the "Base" tab by default. [routes/index.ts]

## 2026-01-19 - version 3.17.2
* Added new action. [MLMSoftAdminExtraPanel.php]
* Fixed setting `thirdPartyModules` prop. [MLMSoftAdminExtraPanel.php]
* Assets code refactoring.
* Added `shipping_cost` prop. [MLMSoftWCOrder.php]

## 2026-01-15 - version 3.17.1
* Added 4th parameter string $group to `as_schedule_single_action` function. [EWalletCartHelper.php]
* Using an set of statuses to cancel orders that were not paid on time. [EWalletCouponModule.php]
* Do not cancel the coupon separately from the order to avoid case when the buyer can pay for the order with the canceled coupon. [EWalletCouponModule.php]

## 2026-01-13 - version 3.17.0
* New feature for payment gateway:
	* Replaced hardcoded wallet operation IDs with dynamic dropdowns in WooCommerce Payment Gateway settings. [WCAdminApi.php]
	* The dropdowns now load all wallet operation types from API with pagination support.
	* Added operation type filtering: OUT operations for payment field, IN operations for cancel payment field.
	* Operation types are parsed from API response and filtered on frontend to prevent incorrect selection.
* Removed API2 settings section from API options page. Only API3 settings are now displayed.

## 2026-01-12 - version 3.16.0
* New feature: Added the ability to translate payment module strings.
* Fixed issue with `WPML Multilingual CMS` plugin. [MLMSoftAdminExtraPanel.php]

## 2025-12-24 - version 3.15.14
* Fixed path to MLMSoftProductInterface. [MLMSoftWCProductVariation.php]

## 2025-12-24 - version 3.15.13
* Added tax to cart&order subtotal. [EWalletApi.php]

## 2025-12-22 - version 3.15.12
* Increase axios timeouts.

## 2025-12-17 - version 3.15.11
* Check the result of the `cancelOrder` function before proceeding. [EWalletCouponModule.php]

## 2025-12-15 - version 3.15.10
* New feature: Added the ability to use product variations.
	* Added `ProductTrait` class. [ProductTrait.php]
	* Added `MLMSoftWCProductVariation` class. [MLMSoftWCProductVariation.php]
	* Added `MLMSoftProductInterface` class. [MLMSoftProductInterface.php]
	* Updated `MLMSoftWCProduct` class. [MLMSoftWCProduct.php]
	* Updated `MLMSoftWCOrder` class. [MLMSoftWCOrder.php]

## 2025-12-10 - version 3.15.9
* Added the constant `MLMSOFT_PREVENT_CHECKING_APPLYING_COUPON` to prevent checking for applying coupon. This applies when using coupons other than `fixed_cart`.

## 2025-12-08 - version 3.15.8
* Prevent the use of a second coupon for the same order on the checkout page.

## 2025-12-05 - version 3.15.7
* Fixed the coupon be cancelled if it had already been used in an order.

## 2025-12-04 - version 3.15.6
* Using the `wooCheckoutPreserveShippingMethod` option to preserve the shipping method when applying an EWallet coupon.
* The rule to cancel an unpaid order with an expired coupon has been changed.
* Using the `woocommerce_blocks_loaded` action is deprecated. [WCPaymentBlockModule.php]
* MLMSoftAdminExtraPanel v.1.5.0
* Added new params for `MLMSoftWooCheckoutSupportForm`.
* Updated extra options, eWallet Block assets.

## 2025-12-01 - version 3.15.5
* Added new Checkout options tab.
* Added `woo_checkout_preserve_shipping_method` option.
* Woocommerce block support tab is deprecated.

## 2025-11-28 - version 3.15.4
* Added routing to the extra options page.

## 2025-11-26 - version 3.15.3
* Fixed issue with shipping method reset when applying bonus coupon. The selected shipping method is now preserved after applying eWallet coupon if it's still available. [EWalletCartHelper.php]

## 2025-11-24 - version 3.15.2
* Added routing for extra options page.

## 2025-11-20 - version 3.15.1
* Updated `About form fields` description. [AboutFormFields.php]
* Updated translations for extra options page. [MLMSoftAdminExtraPanel.php]
* Updated CSS rules for extra options page. [mlmsoft-extra-options.min.css]

## 2025-11-17 - version 3.15.0
* The `billing_phone` field can be added to the `my-account` registration form and processed before account creation.

## 2025-10-31 - version 3.14.0
* Storing the volume product fields (@see `volume_product_fields` option) to order meta.

## 2025-10-21 - version 3.13.0
* Using `has_block_in_checkout` function in `shippingMethodsUpdated` method. [EWalletBlockCartModule.php]
* Using `admin_notices` action instead of `wc_add_notice` function. [WCAccountModule.php]
* Added own `userProfileUpdate` callback function to `edit_user_profile_update` action. [WCAccountModule.php]
* Added a second attempt to save account data if an "Error while editing profile field" occurs. [WCAccountModule.php]

## 2025-10-20 - version 3.12.0
* Added `EWalletBlockCartHelper`, `EWalletBlockCartModule` classes.
* Updated `MLMSoftEWalletBlockGateway` class. [MLMSoftEWalletBlockGateway.php]
* Updated assets for `MLMSoftEWalletBlockGateway` class.
* Updated `MLMSoftEWalletGateway` class. [MLMSoftEWalletGateway.php]
* Updated `EWalletCartHelper` class. [EWalletCartHelper.php]

## 2025-10-17 - version 3.11.0
* Before remove the coupon, check the order status. [EWalletCartModule.php]
* Cancel an order containing an expired coupon. [EWalletCouponModule.php]

## 2025-10-15 - version 3.10.0
* If the coupon was created with an amount equal to 0, then you need to give the option to delete it. [EWalletCouponFrontend.php]
* Added filter for API error response. [MLMSoftApi3.php]

## 2025-10-09 - version 3.9.10
* Updated localization. [WCAccountModule.php]
* Updated PO/MO translations files.

## 2025-09-15 - version 3.9.9
* Updated `WCPaymentModule`, `MLMSoftEWalletBlockGateway` classes.
* Updated translations.

## 2025-09-12 - version 3.9.8
* Override payment localizations from WP on the checkout page in the payment module.

## 2025-08-12 - version 3.9.7
* Added automatic order note `[MSI] Order loaded to NRM` when volumes are successfully sent to MLM Soft. [WCOrderModule.php]
* Added translation support for order notes in Russian and English.

## 2025-07-22 - version 3.9.6
* Prevent coupon being removed using ajax action. [MLM-3163] [EWalletCouponModule.php]
* Prevent the removing of the coupon and the return of points to the bonus wallet in case of problems on the payment system payment page. [MLM-3172] [EWalletCartModule.php]

## 2025-07-01 - version 3.9.5
* Updated `EWalletCouponFrontend` class. [EWalletCouponFrontend.php]
* Prevent coupon being removed from URL. See an issue [MLM-3112] [EWalletCouponModule.php]

## 2025-06-08 - version 3.9.4
* Updated `EWalletCouponFrontend` class. See an issue [MLM-3029] [EWalletCouponFrontend.php]
* Block login for user blocked in NRM [MLM-3033]. [MLMSoftRemoteUser.php]
* Updated translations.

## 2025-06-04 - version 3.9.3
* Fixed an issue [MLM-3029] with cancel of coupon for completed orders. [EWalletCouponFrontend.php]
* Added localization for the payment module. [WCPaymentModule.php]

## 2025-03-24 - version 3.9.2
* EWalletApi: Added shipping tax to `shipping_total` property before creating coupon.

## 2025-03-17 - version 3.9.1
* Updated Extra Options admin page.
* Added support for external modules to prevent conflicts.
* Added translations.

## 2025-03-12 - version 3.9.0
* Added Extra Options admin page.
* Added support for Woocommerce blocks on the checkout page.
* New translations added.

## 2025-02-24 - version 3.8.4
* Changed text domain.
* Updated po/mo files.
* Add `mlmsoft_integration_translate` filter [class `MLMSoftPlugin`].

## 2025-02-21 - version 3.8.3
* Added the ability to go from the registration page to the OnlineOffice immediately after registration.

## 2025-02-20 - version 3.8.2
* Added class `deprecated-api2` to properly manage element visibility.

## 2025-02-17 - version 3.8.1
* Update deploy.sh

## 2025-01-31 - version 3.8.0
* Deprecated Api2.

## 2024-12-27 - version 3.7.2
* Added `simple-number-input` prop for EWallet payment component.
* Added filter the properties for EWallet payment component.

## 2024-12-23 - version 3.7.1
* EWalletApi: Added filter before creating a coupon.
* EWalletCartModule: Added filter for customizing translation.
* EWalletOrder: Fixed getting $operationTypeId.
* WCAccountModule: Added checking the payment method.
* WCAccountModule: Added filter for customizing translation.
* MLMSoftEWalletGateway: Added filter for customizing translation.

## 2024-11-27 - version 3.7.0
* Added WCOnlineOfficeModule.
* Tested up WP to: 6.7

## 2024-11-02 - version 3.6.7
* Added `key` prop for `showComponent` function in `MLMSoftEWalletGateway` class.
* Tested up WP to: 6.6

## 2024-09-04 - version 3.6.6
* Possibility of using custom CSS for checkout page.

## 2024-07-08 - version 3.6.5
* Tested up to: 6.5
* Updated translations.

## 2024-07-04 - version 3.6.4
* Added  a `registration_sponsor_field_attribute` option.
* Remove red error (issue MLM-1101).

## 2024-06-05 - version 3.6.3
* Using the walletId in the coupon code and $couponItems.

## 2024-03-04 - version 3.6.2
* Added use of the `sponsorID` field from the plugin on the `my-account` and `checkout` pages.

## 2024-03-01 - version 3.6.1
* A second e-wallet has been added.

## 2024-02-21 - version 3.5.8
* Small css and translation fixes.

## 2024-01-31 - version 3.5.7
* Checking the activity of coupons to prevent incorrect use of the e-wallet.

## 2024-01-23 - version 3.5.5
* Added $domainSignature property to the documentPayload array.

## 2023-12-21 - version 3.5.4
* Замена `add_post_meta` на `update_post_meta` чтобы не добавлять несколько мета.

## 2023-12-27 - version 3.5.4
* Fix the layout in coupon option tab.

## 2023-11-03 - version 3.5.2
* Редирект после аутентификации из внешнего сервиса на заданую в опциях страницу.

## 2023-10-30 - version 3.5.1
* Добавлена аутентификация из внешнего сервиса.

## 2023-07-27 - version 3.4.13
* Class `MLMSoftAccountInfoBlock`: Typecast to prevent `PHP Fatal error: Argument $haystack must be of type array, string given` in in_array function.
* Class `MLMSoftLocalUser`: Using `update_user_meta` function only to prevent adding multiple meta for each update.
  ( @see Description https://developer.wordpress.org/reference/functions/update_user_meta/ )
* Class `MLMSoftAdminPanel`: Revising of the function with the addition of an action.
