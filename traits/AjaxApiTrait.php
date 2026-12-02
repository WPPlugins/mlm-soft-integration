<?php
/**
 * File: AjaxApiTrait.php
 */
namespace MLMSoft\traits;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use MLMSoft\core\MLMSoftDebug;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\models\api\MLMSoftApiResponse;
use MLMSoft\lib\helpers\SignHelper;

trait AjaxApiTrait
{
    protected $handlers = [];

    /**
     * Capability of each handler, @see addHandler().
     *
     * @since 3.52.2
     *
     * @var array<string, string|null>
     */
    protected $handlerCapabilities = [];

    /**
     * True for an endpoint registered by initAdminOnly(): a handler without a capability is refused.
     *
     * @since 3.52.2
     *
     * @var bool
     */
    protected $adminOnly = false;

    /**
     * @since 3.52.2 $capability: the user must be logged in and have it
     *               (`current_user_can`), checked before the body and the signature.
     *
     * @param string      $name
     * @param callable    $method
     * @param string|null $capability
     */
    protected function addHandler($name, $method, ?string $capability = null)
    {
        $this->handlers[$name] = $method;
        $this->handlerCapabilities[$name] = $capability;
    }

    /**
     * @param string $endpoint
     */
    protected function initPublic($endpoint)
    {
        add_action('wp_ajax_nopriv_' . $endpoint, [$this, 'apiEndpoint'], 10, 1);
    }

    /**
     * @param string $endpoint 
     * @param bool   $initPublicIfDebug
     */
    protected function initAdmin($endpoint, $initPublicIfDebug = false)
    {
        add_action('wp_ajax_' . $endpoint, [$this, 'apiEndpoint'], 10, 1);
        if ($initPublicIfDebug && MLMSoftDebug::isDebug()) {
            $this->initPublic($endpoint);
        }
    }

    /**
     * Endpoint of the admin: only `wp_ajax_` (never `wp_ajax_nopriv_`, in debug too), and every handler needs a
     * capability — a handler added without one is refused.
     *
     * @since 3.52.2
     *
     * @param string $endpoint
     */
    protected function initAdminOnly($endpoint)
    {
        $this->adminOnly = true;
        add_action('wp_ajax_' . $endpoint, [$this, 'apiEndpoint'], 10, 1);
    }

    /**
     * @since 3.52.2 The order: WordPress nonce (CSRF), the handler, the user capability, then the
     *               body and the MSI signature. The nonce and the capability do not depend on
     *               MLMSOFT_DEBUG. `handler` is read with isset() and sanitize_key().
     */
    public function apiEndpoint()
    {
        if (false === check_ajax_referer(SignHelper::NONCE_ACTION, '_ajax_nonce', false)) {
            $this->sendError(MLMSoftPlugin::translate('The page is out of date. Please refresh the page.'), 403);
        }

        $handlerName = isset($_REQUEST['handler']) ? sanitize_key(wp_unslash($_REQUEST['handler'])) : '';
        if (!isset($this->handlers[$handlerName])) {
            $this->sendError('Handler not found');
        }
        $handler = $this->handlers[$handlerName];
        if (!method_exists($handler[0], $handler[1])) {
            $this->sendError('Method not exists');
        }

        $capability = $this->handlerCapabilities[$handlerName] ?? null;
        if ($this->adminOnly && empty($capability)) {
            $this->sendError(MLMSoftPlugin::translate('You are not allowed to do this.'), 403);
        }
        if (!empty($capability) && (!is_user_logged_in() || !current_user_can($capability))) {
            $this->sendError(MLMSoftPlugin::translate('You are not allowed to do this.'), 403);
        }

        $data = file_get_contents('php://input');
        $data = json_decode($data, true);

        $validationResult = $this->validate($data);

        if ($validationResult) {
            $this->sendError($validationResult);
        }

        try {
            $response = call_user_func($handler, $data);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(MLMSoftApiResponse::getError($e->getMessage()));
            wp_die();
        }

        header('Content-Type: application/json');
        echo json_encode(MLMSoftApiResponse::getSuccess($response));
        wp_die();
    }

    /**
     * @param $body
     * @return string | null
     */
    protected function validate($body)
    {
        return '';
    }

    /**
     * @since 3.52.2 $status (403 for the nonce and the capability).
     *
     * @param string $error
     * @param int    $status
     */
    protected function sendError($error, $status = 400)
    {
        header('Content-Type: application/json');
        http_response_code($status);
        echo json_encode(MLMSoftApiResponse::getError($error));
        wp_die();
    }
}
