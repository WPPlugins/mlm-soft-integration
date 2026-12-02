<?php
/**
 * File: MLMSoftMailer.php
 *
 * Class MLMSoftMailer
 *
 * @since 3.21.0
 */

namespace MLMSoft\core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MLMSoftMailer
{
    /**
     * Constructor.
     */
    public function __construct(){}

    /**
     *
     */
    public function sendMessage( string $to, string $subject, string $message ): bool
    {
        /**
         * Set HTML format.
         */
        add_filter('wp_mail_content_type', [$this, 'set_html_content_type']);

        /**
         * Use wp_mail.
         */
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        $mailSent = wp_mail( $to, $subject, $message, $headers );

        remove_filter('wp_mail_content_type', array( $this, 'set_html_content_type' ));

        return $mailSent;
    }

    /**
     *
     */
    public function set_html_content_type()
    {
        return 'text/html';
    }   

}   // end class.

# --- EOF
