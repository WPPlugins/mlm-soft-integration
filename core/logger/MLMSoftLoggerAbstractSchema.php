<?php
/**
 * File: MLMSoftLoggerAbstractSchema.php
 *
 * Class MLMSoftLoggerAbstractSchema
 *
 * @since 3.24.0
 * 
 * Utility class for creating/updating custom tables.
 */

namespace MLMSoft\core\logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class MLMSoftLoggerAbstractSchema
{
    /**
     * 
     */
    const DEFAULT_DATE  = '0000-00-00 00:00:00';

	/**
	 * Names of tables that will be registered by this class.
	 *
	 * @var array
     */
    protected $tables = [];

    /**
     * Register tables with WordPress, and create them if needed.
     *
     * @param bool $forceUpdate Optional. Default false. Use true to always run the schema update.
     */
    public function registerTables( $forceUpdate = false ): void
    {
        global $wpdb;

        /**
         * Make WP aware of our tables.
         */
        foreach ( $this->tables as $table ) {
            $wpdb->tables[] = $table;
            $name           = $this->getFullTableName( $table );
            $wpdb->$table   = $name;
        }

        /**
         * Create the tables.
         */
        if ( $this->schemaUpdateRequired() || $forceUpdate ) {
            foreach ( $this->tables as $table ) {
                $this->updateTable( $table );
            }
        }
    }    

	/**
	 * 
	 */
	private function schemaUpdateRequired(): bool
    {
        if ( $this->tablesExist() ) {
            return false;
        }

        return true;
    }

	/**
	 * Update the schema for the given table.
	 *
	 * @param string $table The name of the table to update.
	 */
	private function updateTable( $table ): void
    {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$definition = $this->getTableDefinition( $table );
		if ( $definition ) {
			$updated = dbDelta( $definition );
			foreach ( $updated as $updated_table => $update_description ) {
				if ( strpos( $update_description, 'Created table' ) === 0 ) {
					// Table has been created.
				}
			}
		}
	}

	/**
	 * Get table definition.
	 *
	 * @param string $table The name of the table.
	 *
	 * @return string The CREATE TABLE statement, suitable for passing to dbDelta
	 */
	abstract protected function getTableDefinition( $table );

	/**
	 * Get full table name.
	 *
	 * @param string $table Table name.
	 *
	 * @return string The full name of the table, including the
	 *                table prefix for the current blog
	 */
	protected function getFullTableName( $table ): string
    {
		return $GLOBALS['wpdb']->prefix . $table;
	}

    /**
     * Confirms that all of the tables registered by this schema class have been created.
     */
    public function tablesExist(): bool
    {
        global $wpdb;

        $tablesExist = true;

        foreach ( $this->tables as $table_name ) {
            $table_name     = $wpdb->prefix . $table_name;
            $pattern        = str_replace( '_', '\\_', $table_name );
            $existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );

            if ( $existing_table !== $table_name ) {
                $tablesExist = false;
                break;
            }
        }

        return $tablesExist;
    }    

}   // end class.

# --- EOF
