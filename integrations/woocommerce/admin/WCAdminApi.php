<?php
/**
 * File: WCAdminApi.php
 */
namespace MLMSoft\integrations\woocommerce\admin;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MLMSoft\core\MLMSoftPlugin;
use MLMSoft\traits\SignedAjaxApiTrait;
use MLMSoft\traits\SingletonTrait;

class WCAdminApi
{
    use SignedAjaxApiTrait;
    use SingletonTrait;

    public const WC_ADMIN_API_ENDPOINT = MLMSoftPlugin::PLUGIN_PREFIX . 'wc_admin_api_endpoint';

    public function __construct()
    {
        /**
         * @since 3.52.2 Used on the MSI admin pages: manage_options, only `wp_ajax_`.
         */
        $this->addHandler('get-available-order-statuses', [$this, 'getAvailableOrderStatuses'], 'manage_options');
        $this->addHandler('get-wallet-operation-types', [$this, 'getWalletOperationTypes'], 'manage_options');
        $this->addHandler('get-document-types', [$this, 'getDocumentTypes'], 'manage_options');

        $this->initAdminOnly(self::WC_ADMIN_API_ENDPOINT);
    }

    public function getAvailableOrderStatuses()
    {
        return wc_get_order_statuses();
    }

    /**
     * Get wallet operation types with information about wallets
     * Loads all pages from API to get all operations
     * 
     * @return array Array of wallet operation types with 'type' field (IN/OUT)
     * 
     * @since 3.17.0 Added pagination support to load all wallet operation types from API
     */
    public function getWalletOperationTypes()
    {
        /** @var MLMSoftPlugin $plugin */
        $plugin = MLMSoftPlugin::getInstance();
        
        try {
            // Get wallet operation types
            // API uses page numbering starting from 0 (page=0 for first page)
            $allOperationTypes = [];
            $page = 0;
            $limit = 100;
            $total = null;
            
            do {
                /** @var array|object $operationTypesResponse */
                $operationTypesResponse = $plugin->api3->get('wallet-operation-type', [
                    'page' => $page,
                    'limit' => $limit
                ]);
                
                // Extract operations array from response
                // API returns {total: 13, list: [...]}
                $operationTypes = [];
                $currentTotal = null;
                
                if (is_array($operationTypesResponse)) {
                    if (isset($operationTypesResponse['list'])) {
                        $operationTypes = $operationTypesResponse['list'];
                        $currentTotal = isset($operationTypesResponse['total']) ? (int)$operationTypesResponse['total'] : null;
                    } elseif (isset($operationTypesResponse[0])) {
                        $operationTypes = $operationTypesResponse;
                    }
                } elseif (is_object($operationTypesResponse)) {
                    if (isset($operationTypesResponse->list)) {
                        $operationTypes = is_array($operationTypesResponse->list) 
                            ? $operationTypesResponse->list 
                            : (array)$operationTypesResponse->list;
                        $currentTotal = isset($operationTypesResponse->total) ? (int)$operationTypesResponse->total : null;
                    }
                }
                
                // Save total on first iteration
                if ($total === null && $currentTotal !== null) {
                    $total = $currentTotal;
                }
                
                // Add operations to the general list
                if (!empty($operationTypes)) {
                    $allOperationTypes = array_merge($allOperationTypes, $operationTypes);
                }
                
                // Exit if all loaded or no data
                if (empty($operationTypes) 
                    || ($total !== null && count($allOperationTypes) >= $total)
                    || count($operationTypes) < $limit
                ) {
                    break;
                }
                
                $page++;
            } while (true);
            
            $operationTypes = $allOperationTypes;
            
            // Format result
            $result = [];
            if (is_array($operationTypes)) {
                foreach ($operationTypes as $operationType) {
                    // Process as array or object
                    $operationId = isset($operationType['id']) ? $operationType['id'] : (isset($operationType->id) ? $operationType->id : null);
                    $operationTitle = isset($operationType['title']) ? $operationType['title'] : (isset($operationType->title) ? $operationType->title : '');
                    $operationAlias = isset($operationType['alias']) ? $operationType['alias'] : (isset($operationType->alias) ? $operationType->alias : '');
                    $operationType_type = isset($operationType['type']) ? $operationType['type'] : (isset($operationType->type) ? $operationType->type : '');
                    
                    // If type is not provided by API, parse it from title (format: "in: ..." or "out: ...")
                    if (empty($operationType_type) && !empty($operationTitle)) {
                        if (stripos($operationTitle, 'in:') === 0) {
                            $operationType_type = 'IN';
                        } elseif (stripos($operationTitle, 'out:') === 0) {
                            $operationType_type = 'OUT';
                        }
                    }
                    
                    // Format readable name: "out: Purchase order (ID: 13)"
                    $displayName = $operationTitle;
                    if ($operationId !== null) {
                        $displayName .= ' (ID: ' . $operationId . ')';
                    }
                    
                    $result[] = [
                        'id' => $operationId,
                        'name' => $operationTitle,
                        'alias' => $operationAlias,
                        'type' => $operationType_type,
                        'displayName' => $displayName
                    ];
                }
            }
            
            return $result;
        } catch (\Exception $e) {
            // Log error only when WP_DEBUG is enabled
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('MLM Soft: Error getting wallet operation types: ' . $e->getMessage());
            }
            return [];
        }
    }

    /**
     * Get NRM document types for the document options (Documents tab).
     * `GET document-registry/document-type` returns every type at once, without pagination:
     * [{name, description, isAdmin, isBatch, parameters}].
     * `name` is what `document/create` expects as `documentType`.
     *
     * Batch document types are skipped: the plugin creates documents with `document/create` only.
     *
     * @return array
     *
     * @since 3.48.0 @see MLM-3869
     */
    public function getDocumentTypes()
    {
        /** @var MLMSoftPlugin $plugin */
        $plugin = MLMSoftPlugin::getInstance();

        try {
            $documentTypes = json_decode(json_encode($plugin->api3->get('document-registry/document-type')), true);

            $result = [];
            if (is_array($documentTypes)) {
                foreach ($documentTypes as $documentType) {
                    if (empty($documentType['name']) || ! empty($documentType['isBatch'])) {
                        continue;
                    }

                    $name        = (string) $documentType['name'];
                    $description = isset($documentType['description']) ? (string) $documentType['description'] : '';

                    $result[] = [
                        'name'        => $name,
                        'description' => $description,
                        'displayName' => ($description !== '' && $description !== $name) ? $description . ' (' . $name . ')' : $name,
                    ];
                }
            }

            return $result;
        } catch (\Exception $e) {
            // Log error only when WP_DEBUG is enabled
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('MLM Soft: Error getting document types: ' . $e->getMessage());
            }
            return [];
        }
    }
}
