<?php
/**
 * File: MLMSoftApi3.php
 */

namespace MLMSoft\core\api\api3;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use HttpException;
use MLMSoft\core\api\RemoteRequest;
use MLMSoft\core\MLMSoftOptions;
use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\core\api\MLMSoftApiErrorHandler;
use MLMSoft\core\models\user\MLMSoftLocalUser;

class MLMSoftApi3
{
    public const API3_URL_PREFIX = '/api3';
    /**
     * @var string
     */
    private $url;

    /**
     * @var string
     */
    private $login;

    /**
     * @var string
     */
    private $password;

    /**
     * @var string
     */
    private $accessToken;

    /**
     * @var string
     */
    private $refreshToken;

    /**
     * @var MLMSoftOptions
     */
    private $options;

    /**
     * MLMSoftApi3 constructor.
     * @param $options MLMSoftOptions
     */
    public function __construct($options)
    {
        $this->options = $options;
        $this->login = $options->api3Login;
        $this->password = $options->api3Password;
        $this->accessToken = $options->_api3AccessToken;
        $this->refreshToken = $options->_api3RefreshToken;

        $url = $options->projectUrl;
        $url = trim($url, '/');
        $this->url = $url . self::API3_URL_PREFIX;
    }

    /**
     * @param $url
     * @param array $params
     * @param string $customToken
     * @return array|bool|object
     * @throws HttpException
     * @throws Exception
     */
    public function get($url, $params = [], $customToken = '')
    {
        return $this->send('get', $url, $params, $customToken);
    }

    /**
     * @param $url
     * @param $data
     * @param array $params
     * @param string $customToken
     * @return array|bool|object
     * @throws HttpException
     * @throws Exception
     */
    public function post($url, $data, $params = [], $customToken = '')
    {
        $resultUrl = add_query_arg($params, $url);
        return $this->send('post', $resultUrl, $data, $customToken);
    }

    /**
     * @param $url
     * @param $data
     * @param array $params
     * @param string $customToken
     * @return array|bool|object
     * @throws HttpException
     * @throws Exception
     */
    public function put($url, $data, $params = [], $customToken = '')
    {
        $resultUrl = add_query_arg($params, $url);
        return $this->send('put', $resultUrl, $data, $customToken);
    }

    /**
     * @param $url
     * @param array $params
     * @param string $customToken
     * @return array|bool|object
     * @throws HttpException
     * @throws Exception
     */
    public function delete($url, $params = [], $customToken = '')
    {
        return $this->send('delete', $url, $params, $customToken);
    }

    /**
     * @param string $method
     * @param string $url
     * @param array $params
     * @param string $customToken
     * @return array | object | boolean
     * @throws HttpException
     * @throws Exception
     */
    public function send($method, $url, $params = [], $customToken = '')
    {
        $method = mb_strtolower($method);

        $request = $this->prepareRequest($url, $customToken);
        
        if (!method_exists($request, $method)) {
            throw new Exception(MLMSoftPlugin::translate('Method not exists'));
        }

        /**
         * @since 3.20.0
         * @since 3.51.0 MLM-4610 Only GET requests with the integration token are cached. Before,
         *               a PUT to account/{id}/profile matched the cached URL too and returned the
         *               cached GET answer without reaching NRM.
         */
        $localUserCacheEnabled = $this->options->localUserCacheEnabled ?? false;
        if ( $localUserCacheEnabled ) {
            if ( 'get' === $method && ! $customToken && get_current_user_id() > 0 ) {
                $cachedResponse = MLMSoftLocalUser::getApiCache($url, $params);
                if ( false !== $cachedResponse ) {
                    return $cachedResponse['payload'] ?? true;
                }
            } else {
                $localUserCacheEnabled = false;
            }
        }

        /**
         * @since 3.19.11
         */
        $start = microtime(true);

        $response = $request->$method($params);

        /**
         * @since 3.35.4 api3 answers an expired access token with 403
         * Forbidden, not 401 — this used to only retry on 401, so an
         * expired token (refreshed here via the still-valid refresh
         * token, see refreshToken() below) never got refreshed and every
         * request kept failing with the same stale token until an admin
         * manually re-saved the integration settings.
         */
        if ($response && isset($response['error']['code']) && in_array($response['error']['code'], [401, 403], true) && !$customToken) {
            $this->refreshToken();
            $request = $this->prepareRequest($url, $customToken);
            $response = $request->$method($params);
        }

        /**
         * @since 3.19.11
         */
        $end = microtime(true);

        /**
		 * Fires after an HTTP API response is received and before the response is returned.
         *
         * @since 3.19.11
         *
         * @param array (
         *     Keys and values for param.
         *
         *     @type string         $method          The request method.
         *     @type string         $url             The request url.
         *     @type int            $time            Request execution time.
         *     @type array          $request_params  The request params.
         *     @type RemoteRequest  $request         The request object.
         *     @type array          $response        The response array.
         *     @type string         $debug_backtrace The backtrace.
         * )
         */        
        do_action(
            'mlmsoft_integration_api_request_profiling', 
            [
                'method'         => $method,
                'url'            => $url,
                'time'           => $end-$start,
                'request_params' => $params,
                'request'        => $request,
                'response'       => $response,
                'debug_backtrace' => wp_debug_backtrace_summary(),
            ] 
        );

        if (!$response) {
            error_log('API error: Response is empty');
            throw new Exception(MLMSoftPlugin::translate('Response is empty'));
        }

        if ( is_string($response) ) {
            /**
             * @since 3.19.6
             */
            $errorHandlingEnabled = $this->options->errorHandlingEnabled ?? true;
            if ( $errorHandlingEnabled ) {
                $handler = new MLMSoftApiErrorHandler(['url'=>$url, 'params'=>$params, 'response'=>$response]);
                if ( $handler->isHandlingAction() ) {
                    $handler->runActionCallback();
                    $expirationTime = $handler->getExpirationTime();
                    if ( ! is_null($expirationTime) ) {
                        /**
                         * Ex: you can use hook with name `mlmsoft_integration_api_error_handler_document/create`.
                         */
                        as_schedule_single_action(
                            time() + $expirationTime,
                            'mlmsoft_integration_api_error_handler_'.$handler->getAction(),
                            [
                                [
                                    'method'       => $method,
                                    'url'          => $url,
                                    'params'       => $params,
                                    'action'       => $handler->getAction(),
                                    'errorCode'    => $handler->getErrorCode()
                                ]
                            ],
                            'msi_api_error'
                        );
                    }
                }                
            }
            error_log('API error: Response not recognized: ' . $response);
            throw new Exception(MLMSoftPlugin::translate('Response not recognized: {{response}}', ['response' => $response]));
        }        

        if (!$response['success']) {
            /**
             * Filters the error response.
             *
             * Returning non-null to throw a custom exception.
             *
             * @since 3.10.0
             *
             * @param null Default description value.
             * @param array {
             *     Values and keys for param.
             *
             *     @type array  $response       The response array.
             *     @type string $url            The request url.
             *     @type array  $request_params The request params.
             * }
             */
            $description = apply_filters(
                'mlmsoft_integration_api_response_error', 
                null, 
                [
                    'response'       => $response,
                    'request_url'    => $url,
                    'request_params' => $params
                ]
            );            

            if ( ! is_null($description) ) {
                throw new Exception($description);
            }
            
            if (isset($response['error'], $response['error']['description'])) {
                throw new Exception($response['error']['description']);
            }
            throw new Exception(json_encode($response));
        }

        /**
         * @since 3.20.0
         * @since 3.51.0 MLM-4610 A write drops the cached answers of the account it changed.
         */
        if ( $localUserCacheEnabled ) {        
            MLMSoftLocalUser::setApiCache($url, $response, $params);
        } elseif ( 'get' !== $method && ( $this->options->localUserCacheEnabled ?? false ) ) {
            MLMSoftLocalUser::flushApiCache($url);
        }

        return $response['payload'] ?? true;
    }

    /**
     * @param $type string
     * @param $payload object | array
     * @return array|object|null
     * @throws HttpException
     */
    public function createDocument($type, $payload)
    {
        return $this->send('post', 'document/create', [
            'documentType' => $type,
            'payload' => $payload
        ]);
    }

    /**
     * @throws HttpException
     * @throws Exception
     */
    private function refreshToken()
    {
        if ($this->refreshToken) {
            $request = $this->prepareRequest('auth/refresh-token');
            $response = $request->post([
                'token' => $this->refreshToken
            ]);
            if ($response['success']) {
                $this->setTokens($response['payload']['accessToken'], $response['payload']['refreshToken']);
                return;
            }
        }
        $request = $this->prepareRequest('auth/login');
        $response = $request->post([
            'login' => $this->login,
            'password' => $this->password,
            'networkAccount' => false
        ]);
        if (!$response['success']) {
            throw new Exception(isset($response['error']) ? $response['error']['description'] : json_encode($response));
        }
        $this->setTokens($response['payload']['accessToken'], $response['payload']['refreshToken']);
    }

    /**
     * @param string $uri
     * @param string $customToken
     * @return RemoteRequest
     */
    private function prepareRequest($uri, $customToken = '')
    {
        $request = new RemoteRequest();
        $request->setUrl($this->buildUrl($uri));
        $request->setContentType(RemoteRequest::CONTENT_TYPE_JSON);
        if ($customToken) {
            $request->addHeaders([
                'Authorization' => 'Bearer ' . $customToken
            ]);
        } else if (!empty($this->accessToken)) {
            $request->addHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ]);
        }
        return $request;
    }

    /**
     * @param string $access
     * @param string $refresh
     */
    private function setTokens($access, $refresh)
    {
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $this->options->_api3AccessToken = $access;
        $this->options->_api3RefreshToken = $refresh;
    }

    /**
     * @param string $addr
     * @return string
     */
    private function buildUrl($addr)
    {
        return $this->url . '/' . $addr;
    }
}

# --- EOF
