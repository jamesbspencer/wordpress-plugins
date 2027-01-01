<?php
/**
 * Plugin Name: Members Document Library
 * Description: A searchable document library whose folders and files follow the roles set with the Members plugin.
 * Version: 1.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: members
 * License: GPL-2.0-or-later
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// The header above is the only place that states the version.
define( 'MEMBERS_DOCUMENT_LIBRARY_VERSION', get_file_data( __FILE__, array( 'version' => 'Version' ) )['version'] );

require_once __DIR__ . '/includes/content-types.php';
require_once __DIR__ . '/includes/access.php';
require_once __DIR__ . '/includes/visibility.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/download.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/library.php';

register_activation_hook( __FILE__, 'members_document_library_activate' );
register_deactivation_hook( __FILE__, 'flush_rewrite_rules' );

/** Let administrators manage documents, and make document links work. */
function members_document_library_activate(): void {
    $administrator = get_role( 'administrator' );
    if ( $administrator ) {
        $administrator->add_cap( 'manage_document_library' );
    }

    members_document_library_register();
    flush_rewrite_rules();
    update_option( 'members_document_library_version', MEMBERS_DOCUMENT_LIBRARY_VERSION );
}

// Network activation runs the activation hook for one site only, so the others catch up here.
add_action( 'admin_init', 'members_document_library_maybe_activate' );
function members_document_library_maybe_activate(): void {
    if ( get_option( 'members_document_library_version' ) !== MEMBERS_DOCUMENT_LIBRARY_VERSION ) {
        members_document_library_activate();
    }
}
