<?php
/**
 * The link to a document's file. Every file is sent from here, after checking access.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** The link to a document's file. Inline opens it in the browser, if its type allows that. */
function members_document_library_file_url( int $document_id, bool $inline = false ): string {
    return home_url( '/?document_file=' . $document_id . ( $inline ? '&inline=1' : '' ) );
}

/** Whether a file may open in the browser. Types that can run scripts, such as SVG, may not. */
function members_document_library_can_preview( int $document_id ): bool {
    return in_array( get_post_meta( $document_id, '_mdl_type', true ), array(
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ), true );
}

/**
 * The file to send to the current person, or null if they may not have it or it does not exist.
 *
 * @return array{path: string, headers: array<string, string>}|null
 */
function members_document_library_file_response( int $document_id, bool $inline ): ?array {
    $document = get_post( $document_id );
    if ( ! $document || 'mdl_document' !== $document->post_type || 'trash' === $document->post_status ) {
        return null;
    }
    if ( ! current_user_can( 'edit_post', $document_id ) ) {
        $allowed = 'publish' === $document->post_status
            && members_document_library_user_can_view( get_current_user_id(), $document_id )
            && ! post_password_required( $document );
        if ( ! $allowed ) {
            return null;
        }
    }
    $path = members_document_library_file_path( $document_id );
    if ( ! $path ) {
        return null;
    }

    // Older browsers read the plain name, and the others read the encoded one.
    $name        = preg_replace( '/[\x00-\x1f\x7f]+/', ' ', (string) get_post_meta( $document_id, '_mdl_name', true ) );
    $plain_name  = preg_replace( '/[^\x20-\x7e]|["\\\\%]/', '_', remove_accents( $name ) );
    $disposition = $inline && members_document_library_can_preview( $document_id ) ? 'inline' : 'attachment';

    return array(
        'path'    => $path,
        'headers' => array(
            'Content-Type'           => (string) get_post_meta( $document_id, '_mdl_type', true ),
            'Content-Length'         => (string) filesize( $path ),
            'Content-Disposition'    => sprintf( '%s; filename="%s"; filename*=UTF-8\'\'%s', $disposition, $plain_name, rawurlencode( $name ) ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store, max-age=0',
        ),
    );
}

/** Previews and requests for only the headers do not count as downloads. */
function members_document_library_is_counted( string $method, array $response ): bool {
    return 'GET' === $method && str_starts_with( $response['headers']['Content-Disposition'], 'attachment' );
}

/** Add one in the database, so that downloads at the same moment are all counted. */
function members_document_library_count_download( int $document_id ): void {
    global $wpdb;
    add_post_meta( $document_id, '_mdl_downloads', 0, true );
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = '_mdl_downloads'",
        $document_id
    ) );
    wp_cache_delete( $document_id, 'post_meta' );
}

add_filter( 'query_vars', 'members_document_library_query_vars' );
function members_document_library_query_vars( $vars ) {
    $vars[] = 'document_file';
    return $vars;
}

/** Runs after Members has sent visitors to a private site to log in, which it does at 0. */
add_action( 'template_redirect', 'members_document_library_handle_download', 5 );
function members_document_library_handle_download(): void {
    $document_id = absint( get_query_var( 'document_file' ) );
    if ( ! $document_id ) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This link only reads, and can be shared.
    $inline   = ! empty( $_GET['inline'] );
    $response = members_document_library_file_response( $document_id, $inline );
    if ( ! $response ) {
        // The same answer whether the document is restricted or does not exist.
        global $wp_query;
        $wp_query->set_404();
        status_header( 404 );
        nocache_headers();
        return;
    }

    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
    if ( members_document_library_is_counted( $method, $response ) ) {
        members_document_library_count_download( $document_id );
    }

    // Anything else printed or compressed along the way would damage the file.
    while ( ob_get_level() && ob_end_clean() ) {
        continue;
    }
    ini_set( 'zlib.output_compression', '0' );
    if ( function_exists( 'set_time_limit' ) ) {
        set_time_limit( 0 );
    }

    status_header( 200 );
    header_remove( 'Expires' );
    header_remove( 'Pragma' );
    foreach ( $response['headers'] as $name => $value ) {
        header( "$name: $value" );
    }
    if ( 'HEAD' !== $method ) {
        readfile( $response['path'] );
    }
    exit;
}
