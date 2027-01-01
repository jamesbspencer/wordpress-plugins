<?php
/**
 * Every plugin must activate and deactivate without errors or output.
 */
class ActivationTest extends WP_UnitTestCase {
    public function test_plugin_activates_and_deactivates() {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $name   = getenv( 'PLUGIN_UNDER_TEST' );
        $plugin = "$name/$name.php";

        // The test library sets active plugins with a filter, which would hide the change.
        $active = get_option( 'active_plugins' );
        remove_all_filters( 'pre_option_active_plugins' );
        update_option( 'active_plugins', $active );

        if ( class_exists( 'WP_Plugin_Dependencies' ) ) {
            WP_Plugin_Dependencies::initialize();
        }
        $this->assertFalse( is_plugin_active( $plugin ) );

        $result = activate_plugin( $plugin );
        $this->assertNull( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
        $this->assertTrue( is_plugin_active( $plugin ) );

        deactivate_plugins( $plugin );
        $this->assertFalse( is_plugin_active( $plugin ) );
    }
}
