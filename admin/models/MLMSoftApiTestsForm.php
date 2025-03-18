<?php
/**
 * File: MLMSoftApiTestsForm.php
 *
 * Class MLMSoftApiTestsForm
 *
 * @since 3.9.0
 */

namespace MLMSoft\admin\models;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\MLMSoftOptions;

class MLMSoftApiTestsForm
{
    /**
     * Constructor.
     */
    public function __construct(){}
    
    public function getParams(): array
    {
        $opts = MLMSoftOptions::getInstance();
        return [
            'projectUrl'      => $opts->projectUrl,
            'onlineOfficeUrl' => $opts->onlineOfficeUrl,
            'api3Login'       => $opts->api3Login,
            'api3Password'    => str_repeat('*', strlen($opts->api3Password)),
        ];
    }

    /**
     *
     */
    public function ping($endpoint) {
        
        static $plugin = null;
        
        if ( is_null($plugin) ) {
            $plugin = MLMSoftPlugin::getInstance();
        }

        try {
            $response = $plugin->api3->get($endpoint);
        } catch (\Exception $e) {
            $message = $e->getMessage();
            $response = false;
        }
        
        if ( false === $response ) {
            $response = 'Error: '.$message;
        }
        
        return $response;
    }

    /**
     *
     */
    public function connectionCheck()
    {
        $response = $this->ping('app/connection-check');
        if ( $response === true ) {
            $response = 'true';
        }
        return 'connection-check: '.$response;
    }

    /**
     *
     */
    public function healthCheck()
    {
        $response = $this->ping('app/health-check');
        if ( is_array($response) && $response['status'] == 'ok' ) {
            $response = 'health-check: '.implode(', ', $response);
        } else {
            $response = 'health-check: '.$response;
        }
        return $response;
    }

    /**
     *
     */
    public function getAccountProperty($id = 1)
    {
        $response = $this->ping("account/$id/property");
        return $response;
    }    
}

# --- EOF