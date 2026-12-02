<?php
/**
 * File: SignedFrontendLoadingTrait.php
 */
namespace MLMSoft\traits;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\lib\helpers\SignHelper;

trait SignedFrontendLoadingTrait
{
    use FrontendLoadingTrait;

    /**
     * @since 3.52.2 Also the WordPress nonce `_n` (sent as `_ajax_nonce`).
     */
    public function addSignKey()
    {
        $this->addScriptParams('$s', SignHelper::getFrontendParams());
    }

    public function enqueue()
    {
        $this->addSignKey();
        $this->registerAssets();
        $this->processEnqueue();
    }
}