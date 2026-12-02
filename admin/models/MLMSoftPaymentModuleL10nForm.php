<?php declare(strict_types=1); 
/**
 * File: MLMSoftPaymentModuleL10nForm.php
 *
 * Class MLMSoftPaymentModuleL10nForm
 *
 * @since 3.16.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use stdClass;
use MLMSoft\integrations\woocommerce\WCIntegrationOptions;
use MLMSoft\core\lib\poparser\MLMSoftParser as Parser;
use MLMSoft\integrations\woocommerce\enums\PaymentModuleL10n;
use MLMSoft\integrations\woocommerce\enums\PaymentBlockModuleL10n;

class MLMSoftPaymentModuleL10nForm
{
    /**
     * @var string
     */
    const L10N_ENABLED = 'l10n_enabled';

    /**
     * @var string
     */    
    const DEFAULT_LOCALE = 'en_US';

    /**
     * @var array
     */    
    const LOCALES = ['en_US', 'ru_RU'];

    /**
     * @var string
     */
    const STANDARD_MODULE = 'Standard';

    /**
     * @var string
     */
    const BLOCK_MODULE = 'Block';

    /**
     * @var array
     */    
    const DEFAULT_MODULE = self::STANDARD_MODULE;

    /**
     * @var array
     */    
    const MODULES = [self::STANDARD_MODULE, self::BLOCK_MODULE];

    /**
     * @since 3.19.8
     * @var array
     */    
    const MODULE_TITLES = [
        self::STANDARD_MODULE => 'Standard checkout',
        self::BLOCK_MODULE    => 'Block checkout'
    ];

    /**
     * @var string
     */ 
    protected $l10nPath; 

    /**
     * Constructor.
     */
    public function __construct()
    {
        if ( is_null($this->l10nPath) ) {
            $this->l10nPath = dirname(MLMSOFT_V3_PLUGIN_FILE) . '/languages/';
        } 
    }
 
    /**
     *
     */
    public function getParams(): array
    {
        $params = [
            'l10nEnabled'          => true, // @todo
            'locales'              => self::LOCALES,
            'defaultLocale'        => self::DEFAULT_LOCALE,
            'paymentModules'       => self::MODULES,
            'paymentModuleTitles'  => self::MODULE_TITLES, //  @since 3.19.8
            'defaultPaymentModule' => self::DEFAULT_MODULE
        ];

        return $params;
    }

    /**
     * 
     */
    public function getItems(array $request = []): array
    {
        if ( empty($request) ) {
            return [];
        }

        $paymentModule = isset($request['paymentModule']) ? $request['paymentModule'] : '';

        if ( empty($paymentModule) || ! in_array($paymentModule, self::MODULES) ) {
            return [];
        }

        if ( self::STANDARD_MODULE === $paymentModule ) {
            $l10nItems = PaymentModuleL10n::getConstants();
        } else {
            $l10nItems = PaymentBlockModuleL10n::getConstants();
        }

        $savedItems = WCIntegrationOptions::getInstance()->paymentModuleTranslations;
        if ( empty($savedItems) ) {
            $savedModuleItems = false;
        } else {
            $savedModuleItems = $savedItems[$paymentModule] ?? false;
        }

        $items = [];

        foreach( self::LOCALES as $locale ) {

            // @todo add textdomain
            $l10nFile = $this->l10nPath . 'mlmsoft-integration-'.$locale.'.po';
            if ( ! file_exists($l10nFile) ) {
                continue;
            }

            $parser = new Parser();
            $parser->read($l10nFile);
            $entries = $parser->getEntriesAsArrays();

            foreach( $l10nItems as $msgId ) {
                if ( array_key_exists($msgId, $entries) ) {

                    $msgStr = $entries[$msgId]['msgstr'][0] ?? '';
                    if ( ! empty($msgStr) ) {

                        $item = $this->generateItem(
                            [
                                'locale'        => $locale,
                                'msgId'         => $msgId,
                                'msgStr'        => $msgStr
                            ], 
                            $savedModuleItems
                        );

                        if ( $item ) {
                            $items[] = $item;
                        }
                    }
                }
            }
        }

        return $items;
    }

    /**
     * @param array $props
     * @param mixed $savedModuleItems
     */
    protected function generateItem( $props, $savedModuleItems ): stdClass | bool
    {
        extract($props);

        $isNewItem = true;

        if ( ! $savedModuleItems ) {
            $isNewItem = true;
        } else {
            foreach( $savedModuleItems as $savedItem ) {
                if ( $savedItem->locale == $locale && $savedItem->msgId == $msgId ) {
                    $isNewItem = false;
                    $item = $savedItem;
                    break;
                }
            }
        }

        if ( $isNewItem ) {
            $item = new stdClass();
            $item->id          = uniqid();
            $item->locale      = $locale;
            $item->msgId       = $msgId;
            $item->msgStr      = $msgStr;
            $item->translation = '';
        }

        if ( is_null($item) ) {
            return false;
        }

        return $item;
    }

    /**
     * 
     */
    public function saveTranslationItem( array $request = [] ): bool
    {
        if ( empty($request) || ! isset($request['item']) ) {
            return false;
        }

        $paymentModule = $request['paymentModule'] ?? false;

        if ( ! $paymentModule || ! in_array($paymentModule, self::MODULES) ) {
            return false;
        }

        $item = json_decode($request['item'] ?? '');
        if ( empty($item) ) {
            return false;
        }

        $savedItems = WCIntegrationOptions::getInstance()->paymentModuleTranslations;

        if ( empty($savedItems) ) {
            $savedItems = [];
        }

        if ( ! isset($savedItems[$paymentModule]) ) {
            $savedItems[$paymentModule] = [];
        }

        $newItem = true;
        if ( ! empty($savedItems[$paymentModule]) ) {
            foreach($savedItems[$paymentModule] as $key=>$savedItem) {
                if ( $item->locale == $savedItem->locale && $item->msgId == $savedItem->msgId ) {
                    if ( $item->translation == '' ) {
                        unset( $savedItems[$paymentModule][$key] );
                        $savedItems[$paymentModule] = array_values($savedItems[$paymentModule]);
                    } else {
                        $savedItems[$paymentModule][$key]->translation = $item->translation;
                    }
                    $newItem = false;
                    break;
                }
            }
        }

        if ( $newItem && $item->translation != '' ) {
            $savedItems[$paymentModule][] = $item;
        }

        WCIntegrationOptions::getInstance()->__set('paymentModuleTranslations', $savedItems);

        return true;
    }

} // end class.

# --- EOF
