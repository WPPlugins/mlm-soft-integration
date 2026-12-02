<?php
declare(strict_types=1);
/**
 * File: MLMSoftWooRegisterFieldCollection.php
 *
 * Class MLMSoftWooRegisterFieldCollection
 *
 * @since 3.30.0
 */

namespace MLMSoft\integrations\woocommerce\models\registerField;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Countable;
use ArrayIterator;
use IteratorAggregate;
use MLMSoft\integrations\woocommerce\models\registerField\MLMSoftWooRegisterField;

final class MLMSoftWooRegisterFieldCollection implements IteratorAggregate, Countable
{
    /**
     * @var MLMSoftWooRegisterField[]
     */
    private array $items = [];

    /**
     * Constructor.
     */
    public function __construct(array $fields = [])
    {
        foreach ($fields as $field) {
            $this->add($field);
        }
    }

    /**
     * 
     */
    public function add(MLMSoftWooRegisterField $field): void
    {
        $this->items[$field->getId()] = $field;
    }

    /**
     * 
     */    
    public function toArray(): array
    {
        return array_map(
            fn(MLMSoftWooRegisterField $item) => $item->toArray(),
            $this->items
        );
    }

    /**
     * 
     */    
    public function getFields(): array
    {
        return $this->items;
    }

    /**
     *
     */    
    public function getFieldsAsArray(array $registerFieldsOpt = []): array
    {
        $items = $this->toArray();

        if ( ! empty($registerFieldsOpt) ) {
            $keys = array_keys($registerFieldsOpt);
            $items = array_replace(
                array_fill_keys($keys, null),
                $items
            );
        }

        /**
         * We need to add `order`, `opened` properties to each field item.
         */
        $i = 0;
        foreach ($items as $key => $item) {

            if ( ! is_array($item) || empty($item) ) {
                /**
                 * Remove invalid item.
                 * 
                 * @since 3.45.0
                 */
                unset( $items[$key] );
                continue;
            }

            $items[$key] = array_merge( 
                [
                    'order'  => $i,
                    'opened' => false
                ],
                $items[$key]
            );
            $i++;
        }

        return $items;
    }

    /**
     * 
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * 
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items);
    }

}   // end class.

# --- EOF
