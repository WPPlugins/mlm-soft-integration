<?php
/**
 * File: AboutDocumentCreateRequest.php
 *
 * @since 3.19.6
 * 
 * @package MLM Soft Integration
 * @subpackage Admin/Templates
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$projectUrl = $opts->projectUrl ?? '';
$locale = get_locale();

if ( $locale === 'ru_RU' ) {
    ob_start();
    ?>
    <p>Запрос <strong>document/create</strong> выполняется после создания заказа для отправки данных в НРМ <?php echo $projectUrl; ?></p>
    <p>В случае, если в момент отправки будет получена ошибка "Сервис недоступен" (коды ошибки 500-504)</p>
    <p>то, при включенной опции <strong>Enable api error handling</strong>, будут производится повторные попытки отправить данные.</p>
    <?php
} else {
    ob_start();
    ?>
    <p>Request <strong>document/create</strong> is executed after an order is created and attempts to send data to NRM <?php echo $projectUrl; ?></p>
    <p>If an error "Service unavailable" (error codes 500-504) is received while sending request then, if the <strong>Enable api error handling</strong> option is enabled, repeated attempts to send data will be made.</p>
    <?php
}
$_template_response = ob_get_clean();
return $_template_response;

# --- EOF