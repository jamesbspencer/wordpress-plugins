<?php
/**
 * What editor.js needs. WordPress reads this file when it registers the block.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return array(
    'dependencies' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ),
    'version'      => MEMBERS_DOCUMENT_LIBRARY_VERSION,
);
