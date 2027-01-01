<?php
/**
 * Keeps document files under random names in a folder that visitors cannot open directly.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The folder that holds the files. Set MEMBERS_DOCUMENT_LIBRARY_DIR in wp-config.php to move it
 * out of the public web folder.
 */
function members_document_library_dir( ?string $configured = null ): string {
    if ( null === $configured && defined( 'MEMBERS_DOCUMENT_LIBRARY_DIR' ) ) {
        $configured = (string) MEMBERS_DOCUMENT_LIBRARY_DIR;
    }
    if ( $configured ) {
        return untrailingslashit( $configured ) . ( is_multisite() ? '/site-' . get_current_blog_id() : '' );
    }
    return wp_upload_dir( null, false )['basedir'] . '/members-document-library';
}

/**
 * Create the folder, with rules that block it on Apache.
 *
 * @return true|WP_Error
 */
function members_document_library_prepare_dir() {
    $dir   = members_document_library_dir();
    $error = new WP_Error( 'members_document_library_dir', __( 'The document folder could not be created, or the web server may not write to it.', 'members-document-library' ) );
    if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
        return $error;
    }

    $files = array(
        'index.php' => "<?php\n// Nothing to see here.\n",
        '.htaccess' => "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n",
    );
    foreach ( $files as $name => $contents ) {
        if ( ! file_exists( "$dir/$name" ) && false === file_put_contents( "$dir/$name", $contents ) ) {
            return $error;
        }
    }
    return true;
}

/**
 * Save an uploaded file as a document's file, replacing any earlier one. If anything fails, the
 * earlier file stays.
 *
 * @param array $file One entry of $_FILES.
 * @return true|WP_Error
 */
function members_document_library_store_file( int $document_id, array $file ) {
    $upload_error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
    if ( in_array( $upload_error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
        return new WP_Error( 'members_document_library_size', members_document_library_too_large_text() );
    }

    $tmp = (string) ( $file['tmp_name'] ?? '' );
    // The filter lets tests supply a file that PHP did not receive as an upload.
    $is_upload = is_uploaded_file( $tmp ) || apply_filters( 'members_document_library_is_upload', false, $tmp );
    if ( UPLOAD_ERR_OK !== $upload_error || ! $is_upload ) {
        return new WP_Error( 'members_document_library_upload', __( 'The file did not arrive in full. Please try again.', 'members-document-library' ) );
    }
    $size = (int) filesize( $tmp );
    if ( ! $size ) {
        return new WP_Error( 'members_document_library_empty', __( 'The file is empty.', 'members-document-library' ) );
    }

    $name  = members_document_library_clean_name( (string) $file['name'] );
    $check = wp_check_filetype_and_ext( $tmp, $name );
    if ( ! $check['type'] || ! $check['ext'] ) {
        return new WP_Error( 'members_document_library_type', __( 'This type of file is not allowed, or its contents do not match its name.', 'members-document-library' ) );
    }
    if ( $check['proper_filename'] ) {
        $name = $check['proper_filename'];
    }

    $ready = members_document_library_prepare_dir();
    if ( is_wp_error( $ready ) ) {
        return $ready;
    }

    $stored = bin2hex( random_bytes( 16 ) );
    $path   = members_document_library_dir() . '/' . $stored;
    $moved  = is_uploaded_file( $tmp ) ? move_uploaded_file( $tmp, $path ) : rename( $tmp, $path );
    if ( ! $moved ) {
        return new WP_Error( 'members_document_library_move', __( 'The file could not be saved.', 'members-document-library' ) );
    }
    chmod( $path, 0640 );

    $old = (string) get_post_meta( $document_id, '_mdl_file', true );
    if ( ! update_post_meta( $document_id, '_mdl_file', $stored ) ) {
        wp_delete_file( $path );
        return new WP_Error( 'members_document_library_save', __( 'The file could not be saved.', 'members-document-library' ) );
    }
    update_post_meta( $document_id, '_mdl_name', wp_slash( $name ) );
    update_post_meta( $document_id, '_mdl_type', $check['type'] );
    update_post_meta( $document_id, '_mdl_size', $size );
    members_document_library_remove_stored( $old );
    return true;
}

/**
 * The largest file that fits, in bytes, or 0 for no limit. PHP has one limit for a file and one for
 * the whole request, which must leave room for the other fields. The values are for tests.
 */
function members_document_library_max_size( ?string $file = null, ?string $request = null ): int {
    // The site or its host may set a lower limit than PHP.
    $site    = null === $file ? wp_max_upload_size() : 0;
    $file    = wp_convert_hr_to_bytes( $file ?? ini_get( 'upload_max_filesize' ) );
    $request = wp_convert_hr_to_bytes( $request ?? ini_get( 'post_max_size' ) );
    $limits  = array_filter( array( $site, $file, $request > 0 ? max( 1, $request - 100 * KB_IN_BYTES ) : 0 ), static fn( $limit ) => $limit > 0 );
    return $limits ? (int) min( $limits ) : 0;
}

function members_document_library_too_large_text(): string {
    $limit = members_document_library_max_size();
    return __( 'The file is too large.', 'members-document-library' )
        /* translators: %s: the largest allowed file size, such as 8.0 MB. */
        . ( $limit ? ' ' . sprintf( __( 'This site accepts files up to %s.', 'members-document-library' ), size_format( $limit, 1 ) ) : '' );
}

/** An uploaded file's own name, without a path, line breaks or "<" and ">". Keeps "%", unlike WordPress's function. */
function members_document_library_clean_name( string $name ): string {
    $name = preg_replace( '/[\x00-\x1f\x7f]+/', ' ', wp_check_invalid_utf8( wp_basename( $name ), true ) );
    return trim( strtr( $name, '<>', '__' ) );
}

/** Where a document's file is, or null if it has none. */
function members_document_library_file_path( int $document_id ): ?string {
    return members_document_library_stored_path( get_post_meta( $document_id, '_mdl_file', true ) );
}

/** Where the file with a stored name is, or null. */
function members_document_library_stored_path( $stored ): ?string {
    if ( ! is_string( $stored ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $stored ) ) {
        return null;
    }
    $path = members_document_library_dir() . '/' . $stored;
    return is_file( $path ) ? $path : null;
}

/** Runs only for permanent deletion. Documents in the Trash keep their files. */
add_action( 'before_delete_post', 'members_document_library_delete_file' );
function members_document_library_delete_file( $post_id ): void {
    if ( 'mdl_document' === get_post_type( $post_id ) ) {
        members_document_library_remove_stored( (string) get_post_meta( $post_id, '_mdl_file', true ), (int) $post_id );
    }
}

/** Delete a stored file, unless another document uses it. Plugins that copy posts copy its name too. */
function members_document_library_remove_stored( string $stored, int $deleting = 0 ): void {
    global $wpdb;
    $path = members_document_library_stored_path( $stored );
    if ( $path && ! $wpdb->get_var( $wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_mdl_file' AND meta_value = %s AND post_id != %d LIMIT 1",
        $stored,
        $deleting
    ) ) ) {
        wp_delete_file( $path );
    }
}

/** The web address of a folder, or null if it is outside every public folder. */
function members_document_library_public_url( string $dir ): ?string {
    $uploads = wp_upload_dir( null, false );
    $public  = array(
        $uploads['basedir'] => $uploads['baseurl'],
        WP_CONTENT_DIR      => content_url(),
        ABSPATH             => site_url(),
    );

    // WordPress may be in a subfolder of the public web folder.
    $root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
    if ( $root ) {
        $home            = wp_parse_url( home_url() );
        $public[ $root ] = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
    }

    $resolve = static function ( $path ) {
        $real = realpath( $path );
        return untrailingslashit( wp_normalize_path( $real ? $real : $path ) );
    };
    $dir = $resolve( $dir );
    foreach ( $public as $path => $url ) {
        $path = $resolve( $path );
        if ( $path && ( $dir === $path || str_starts_with( $dir, $path . '/' ) ) ) {
            return untrailingslashit( $url ) . substr( $dir, strlen( $path ) );
        }
    }
    return null;
}

/**
 * Check whether files can be opened without going through WordPress, by requesting a test file.
 *
 * @return string "protected", "exposed", or "unknown" if the site gave no clear answer.
 */
function members_document_library_check_exposure(): string {
    $dir = members_document_library_dir();
    if ( is_wp_error( members_document_library_prepare_dir() ) ) {
        return 'unknown';
    }
    $url = members_document_library_public_url( $dir );
    if ( null === $url ) {
        return 'protected';
    }

    // Servers often have a rule for common extensions, so the test file looks like a document.
    $name     = 'check-' . bin2hex( random_bytes( 16 ) ) . '.pdf';
    $contents = bin2hex( random_bytes( 16 ) );
    if ( false === file_put_contents( "$dir/$name", $contents ) ) {
        return 'unknown';
    }
    $response = wp_remote_get( "$url/$name", array(
        'timeout'     => 5,
        'redirection' => 0,
        /** This filter is documented in wp-includes/class-wp-http-streams.php */
        'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
    ) );
    wp_delete_file( "$dir/$name" );

    if ( is_wp_error( $response ) ) {
        return 'unknown';
    }
    if ( str_contains( wp_remote_retrieve_body( $response ), $contents ) ) {
        return 'exposed';
    }
    // A redirect, a login prompt or a server error says nothing about the file itself.
    return in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 403, 404, 410 ), true ) ? 'protected' : 'unknown';
}
