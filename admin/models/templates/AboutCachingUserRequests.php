<?php
/**
 * File: AboutCachingUserRequests.php
 *
 * @since 3.20.0
 * @since 3.51.0 MLM-4610 Where the cache is kept and the sync interval.
 * 
 * @package MLM Soft Integration
 * @subpackage Admin/Templates
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$locale = get_locale();
$_template_response = '';
if ( $locale === 'ru_RU' ) {
    $_template_response .= 'Кеширование запросов пользователей может потребоваться для ускорения загрузки страниц. ';
    $_template_response .= 'В текущей версии кэшируются запросы: ';
    $_template_response .= '<ul class="request-list">';
    $_template_response .=      '<li>account/{{id}}/info</li>';
    $_template_response .=      '<li>account/{{id}}/profile</li>';
    $_template_response .=      '<li>account/{{id}}/position</li>';
    $_template_response .= '</ul>';
    $_template_response .= 'Ответы хранятся в transient (в object cache, если он есть на сайте) и удаляются по истечении срока. ';
    $_template_response .= 'Синхронизация пользователя с NRM при входе выполняется не чаще указанного ниже интервала (0 — при каждом входе).';
} else {
    $_template_response .= 'Caching user requests may be necessary to speed up page loading. ';
    $_template_response .= 'The current version caches requests: ';
    $_template_response .= '<ul class="request-list">';
    $_template_response .=      '<li>account/{{id}}/info</li>';
    $_template_response .=      '<li>account/{{id}}/profile</li>';
    $_template_response .=      '<li>account/{{id}}/position</li>';
    $_template_response .= '</ul>';
    $_template_response .= 'The answers are kept in transients (in the object cache when the site has one) and expire. ';
    $_template_response .= 'The sync of a user with NRM on login runs no more often than the interval below (0: on every login).';
}
return $_template_response;

# --- EOF
