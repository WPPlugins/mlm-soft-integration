<?php
/**
 * File: MLMSoftApiErrorHandler.php
 *
 * @class MLMSoftApiErrorHandler.
 *
 * @since 3.19.6
 */

namespace MLMSoft\core\api;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\MLMSoftOptions;

if ( ! class_exists('MLMSoftApiErrorHandler') ) :

    class MLMSoftApiErrorHandler 
    {
        /**
         * Default expiration time.
         */
        const EXPIRATION_TIME = 60;

        /**
         * @var array
         */
        protected $errorCodes;

        /**
         * @var int
         */
        protected $errorCode;
        
        /**
         * @var array
         */        
        protected $actions;

        /**
         * @var string
         */        
        protected $action;

        /**
         * @var array
         */        
        protected $params;

        /**
         * @var float
         */        
        protected $expirationTime;

        /**
         * Constructor.
         */
        public function __construct(array $props = []) 
        {
            $this->setProps($props);

            if ( is_string($props['response']) ) {
                foreach($this->errorCodes as $code=>$val) {
                    if ( str_contains($props['response'], $code) ) {
                        $this->errorCode = $code;
                        break;
                    }
                }
            }
        }

        /**
         *
         */        
        protected function setProps($props): void 
        {
            if ( is_null($this->errorCodes) ) {

                $this->errorCodes = [
                    500 => 'INTERNAL_SERVER_ERROR',
                    501 => 'NOT_IMPLEMENTED',
                    502 => 'BAD_GATEWAY',
                    503 => 'SERVICE_UNAVAILABLE',
                    504 => 'GATEWAY_TIMEOUT',
                ];

                /**
                 * Ex: Add callback like `mlmsoft_integration_api_error_handler_{action}`.
                 */
                $this->actions = [
                    'document/create'
                ];

                /**
                 * 
                 */
                $this->params = $props['params'] ?? false;

                /**
                 * 
                 */
                $this->action = $props['url'] ?? false;                
            }
        }

        /**
         *
         */
        public function getExpirationTime(): float | null
        {
            return $this->expirationTime;
        }

        /**
         *
         */
        public function runActionCallback()
        {
            if ( ! $this->action ) {
                return null;
            }
            $callback = 'cb_'.str_replace('/', '_', $this->action);
            if ( method_exists($this, $callback) ) {
                return $this->$callback();
            }
            return null;
        }

        /**
         * @since 3.19.7 Usage `lastsequence`, `interval` options.
         */
        public function cb_document_create()
        {
            $opts = MLMSoftOptions::getInstance();

            $lastsequence = isset($opts->errorHandlingProps['sequence']) ? (int) $opts->errorHandlingProps['sequence'] : 10;
            $interval = isset($opts->errorHandlingProps['interval']) ? (int) $opts->errorHandlingProps['interval'] : 5;

            if ( $lastsequence == 0 ) { $lastsequence = 10; }
            if ( $interval == 0 ) { $interval = 5; }

            $metaKey = MLMSoftPlugin::PLUGIN_PREFIX.'api_error_handler_sequence';
            $orderId = 0;
            if ( isset($this->params['payload'], $this->params['payload']['orderId']) ) {
                $orderId = (int) $this->params['payload']['orderId'];
            }
            if ( $orderId > 0 ) {
                $note = ' Request '.$this->action.'. Error '.$this->getErrorCode();
                $order = wc_get_order($orderId);
                $order->add_order_note(MLMSoftPlugin::PLUGIN_NOTE_PREFIX.' ApiErrorHandler: '.$note);

                $sequence = (int) $order->get_meta($metaKey, true) + 1;

                if ( $sequence > $lastsequence ) {
                    $this->expirationTime = null;
                } else {
                    $order->update_meta_data($metaKey, $sequence);
                    $order->save();
                    $this->expirationTime = ($sequence * $interval) * self::EXPIRATION_TIME;
                }
               
                unset($order);
            }
        }

        /**
         *
         */     
        public function isHandlingAction(): bool
        {
            if ( false === $this->action || is_null($this->errorCode) ) {
                return false;
            }

            if ( in_array($this->action, $this->actions) ) {
                return true;
            }

            return false;
        }

        /**
         *
         */     
        public function getAction(): string | bool
        {
            return $this->action;
        }

        /**
         *
         */     
        public function getErrorCode(): int | null
        {
            return $this->errorCode;
        }
        
    } // class MLMSoftApiErrorHandler.

endif;

# --- EOF
