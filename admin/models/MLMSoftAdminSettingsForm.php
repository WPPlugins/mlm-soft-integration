<?php declare(strict_types=1); 
/**
 * File: MLMSoftAdminSettingsForm.php
 *
 * Class MLMSoftAdminSettingsForm
 *
 * @since 3.21.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use stdClass;
use MLMSoft\core\MLMSoftMailer;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\core\MLMSoftPlugin;

class  MLMSoftAdminSettingsForm
{
    /**
     * @var string
     */
    const BACKTRACE_ENABLED_ID = 'backtrace_cancel_pay_enabled';

    /**
     * @var string
     */
    const BACKTRACE_EMAIL_ENABLED_ID = 'backtrace_email_enabled';

    /**
     * @var string
     */    
    const BACKTRACE_EMAIL_LIST_ID = 'backtrace_email_list';

    /**
     * Constructor.
     */
    public function __construct(){}

    /**
     *
     */    
    public function sendEmail(string $email = ''): bool
    {
        if ( empty($email) ) {
            return false;
        }

        $current_user = wp_get_current_user();

        $mailer = new MLMSoftMailer();
        $subject = str_replace(
            ['https://', 'http://'],
            '', 
            home_url()
        ).' — test message';

        return $mailer->sendMessage(
            $email, 
            $subject, 
            'This is a test message sent by the admin <strong>'.$current_user->user_email.'</strong>'
        );
    }
    
    /**
     *
     */    
    public function getL10n(): array
    {
        // $locale = get_locale();
        $l10n['en_US'] = [
            'Enable_saving_backtrace_to_logs' => 'Enable saving backtrace to logs',
            'Enable_send_email'               => 'Send email when trying to delete coupon if the order has status `Completed`',
        ];

        $l10n['ru_RU'] = [
            'Enable_saving_backtrace_to_logs' => 'Включить логирование backtrace',
            'Enable_send_email'               => 'Send email when trying to delete coupon if the order has status `Completed`',
        ];
        
        // if ( $locale === 'ru_RU' ) {
        //     return $l10n['ru_RU'];
        // }

        return $l10n['en_US'];
    }

    /**
     *
     */    
    public function getOptions(): stdClass
    {
        $opts = WCIntegrationOptions::getInstance();
        
        /**
         * 
         */
        $options = new stdClass();
        $options->backtrace_cancel_pay_enabled = $opts->backtraceCancelPayEnabled ?? false;
        $options->backtrace_email_enabled = $opts->backtraceEmailEnabled ?? false;
        $options->backtrace_email_list = $opts->backtraceEmailList ?? [];

        /**
         * @since 3.48.4
         */
        $options->report_multiple_coupon_orders_url = add_query_arg(
            [
                'page' => MLMSoftPlugin::PLUGIN_PREFIX.'report_multiple_coupon_orders',
            ],
            admin_url('admin.php')
        );

        return $options;
    }

    /**
     * 
     */
    public function saveFields(array $request): bool
    {
        /**
         * @since 3.49.4 Fix for missing `formFields`.
         */
        $fields = json_decode($request['formFields'] ?? '');

        if ( ! $fields instanceof stdClass ) {
            return false;
        }

        $fieldsArray = get_object_vars($fields);

        $enabledFormFields = [
            self::BACKTRACE_ENABLED_ID        => 'bool',
            self::BACKTRACE_EMAIL_ENABLED_ID  => 'bool',
            self::BACKTRACE_EMAIL_LIST_ID     => 'array'
        ];
        
        foreach( $enabledFormFields as $enabledFormField => $type ) {
            foreach( $fieldsArray as $name=>$value ) {
                if ( $name === $enabledFormField ) {
                    if ( $type === 'array') {
                        $enabledFormFields[$enabledFormField] = $value;
                    } else {
                        $enabledFormFields[$enabledFormField] = sanitize_text_field($value);
                    }
                }
            }
        }

        if ( isset($enabledFormFields[self::BACKTRACE_ENABLED_ID]) ) {
            $enabled = false;
            if ( 1 == $enabledFormFields[self::BACKTRACE_ENABLED_ID] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('backtraceCancelPayEnabled', $enabled);
        }

        if ( isset($enabledFormFields[self::BACKTRACE_EMAIL_ENABLED_ID]) ) {
            $enabled = false;
            if ( 1 == $enabledFormFields[self::BACKTRACE_EMAIL_ENABLED_ID] ) {
                $enabled = true;
            }
            WCIntegrationOptions::getInstance()->__set('backtraceEmailEnabled', $enabled);
        }

        if ( isset($enabledFormFields[self::BACKTRACE_EMAIL_LIST_ID]) ) {
            if ( is_array($enabledFormFields[self::BACKTRACE_EMAIL_LIST_ID]) ) {
                WCIntegrationOptions::getInstance()->__set( 
                    'backtraceEmailList', 
                    $enabledFormFields[self::BACKTRACE_EMAIL_LIST_ID] 
                );
            }
        }

        return true;        
    }

}   // end class.

# --- EOF
