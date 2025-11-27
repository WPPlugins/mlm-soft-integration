<?php
/**
 * File: AboutFormFields.php
 *
 * @since 3.15.0
 * 
 * @package MLM Soft Integration
 * @subpackage Admin/Templates
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// $userRegisterUrl = get_permalink( get_option( 'woocommerce_myaccount_page_id' ) ).'?action=register';
$userRegisterUrl =  home_url('my-account').'?action=register';

$sponsorIdSettingsUrl = add_query_arg(
    [
        'page' => 'mlmsoft_v3_options_page#/integrations/woocommerce',
    ],
    admin_url('admin.php')
);

$locale = get_locale();
if ( $locale === 'ru_RU' ) {
    ob_start();
    ?>
    <h4>О полях формы</h4>
    <p>Текущая версия плагина <strong>MLMSoft Integration</strong> поддерживает обработку двух полей формы, которые находятся на странице регистрации нового аккаунта пользователя Woocommerce (<?php echo $userRegisterUrl; ?>)</p>
    <ul>
    <li> - <strong>ID Спонсора</strong> (wc_integration_sponsor_id)</li>
    <li> - <strong>Телефон</strong> (billing_phone)</li>
    </ul>
    <p>Поле <strong>ID Спонсора</strong> имеет настройки на странице <a href="<?php echo $sponsorIdSettingsUrl; ?>" target="_blank">Woocommerce Базовое</a>.</p>
    <p>Поле <strong>Телефон</strong> настраивается на этой вкладке.</p>
    <p>Опция <strong>Add billing phone field</strong> включает/выключает добавление поля на страницу регистрации.</p>
    <p>Поле имеет два статуса:</p>
    <ul>
    <li><strong>Enabled</strong> - поле выведено, но не обязательно для заполнения</li>
    <li><strong>Enabled & Required</strong> - поле выведено и обязательно для заполнения</li>
    </ul>
    <p>Опция <strong>Support external billing phone field</strong> включает/выключает обработку поля, добавленного на страницу сторонним плагином или кодом. Для корректной обработки оно должно иметь name и id billing_phone</p>
    <p>В обеих опциях введённое значения номера телефона будет валидироваться перед созданием нового аккаунта.</p>
    <?php
    $_template_response = ob_get_clean();
} else {
    ob_start();
    ?>
    <h4>About form fields</h4>
    <p>The current version of the <strong>MLMSoft Integration</strong> plugin supports processing two form fields that are located on the Woocommerce new user account registration page. (<?php echo $userRegisterUrl; ?>)</p>
    <ul>
    <li> - <strong>Sponsor ID</strong> (wc_integration_sponsor_id)</li>
    <li> - <strong>Phone</strong> (billing_phone)</li>
    </ul>
    <p>Field <strong>Sponsor ID</strong> has settings on the page <a href="<?php echo $sponsorIdSettingsUrl; ?>" target="_blank">Woocommerce Base</a>.</p>
    <p>Field <strong>Phone</strong> is configured on this tab.</p>
    <p>Option <strong>Add billing phone field</strong> enables/disables adding a field to the registration page.</p>
    <p>The field has two statuses:</p>
    <ul>
    <li><strong>Enabled</strong> - the field is displayed, but is not required</li>
    <li><strong>Enabled & Required</strong> - the field is displayed and required.</li>
    </ul>
    <p>Option <strong>Support external billing phone field</strong> enables/disables processing of a field added to the page by a third-party plugin or code. For correct processing, it must have the name and id billing_phone.</p>
    <p>In both options, the entered phone number will be validated before creating a new account.</p>
    <?php
    $_template_response = ob_get_clean();
}

return $_template_response;

# --- EOF