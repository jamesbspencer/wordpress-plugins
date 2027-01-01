<?php
/**
 * Keeps documents the current person may not see out of WordPress's own output: lists, search,
 * feeds, sitemaps, document pages, previous/next links, embeds and redirects.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Runs late, so that a query changed by another plugin is still covered. */
add_action( 'pre_get_posts', 'members_document_library_filter_query', 999 );
function members_document_library_filter_query( $query ): void {
    // Scheduled tasks and WP-CLI act for the site, not for a person.
    if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
        return;
    }

    $types = array_filter( (array) $query->get( 'post_type' ) );
    if ( $types && ! array_intersect( array( 'mdl_document', 'any' ), $types ) ) {
        return;
    }

    $hidden = members_document_library_hidden_ids();
    if ( ! $hidden ) {
        return;
    }

    // WordPress uses only the first of these that is set, so each one needs the check.
    if ( in_array( (int) $query->get( 'p' ), $hidden, true ) ) {
        $query->set( 'p', -1 );
    }
    $only = array_map( 'intval', (array) $query->get( 'post__in' ) );
    if ( array_filter( $only ) ) {
        $allowed = array_values( array_diff( $only, $hidden ) );
        $query->set( 'post__in', $allowed ? $allowed : array( 0 ) );
    }
    $query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $hidden ) );
}

/** Previous and next links are read straight from the database. */
add_filter( 'get_previous_post_where', 'members_document_library_filter_adjacent', 10, 5 );
add_filter( 'get_next_post_where', 'members_document_library_filter_adjacent', 10, 5 );
function members_document_library_filter_adjacent( $where, $in_same_term, $excluded_terms, $taxonomy, $post ) {
    $hidden = 'mdl_document' === $post->post_type ? members_document_library_hidden_ids() : array();
    return $hidden ? $where . ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $hidden ) ) . ')' : $where;
}

/** WordPress can look up these posts without a query. */
add_filter( 'oembed_request_post_id', 'members_document_library_filter_post_id' );
add_filter( 'old_slug_redirect_post_id', 'members_document_library_filter_post_id' );
function members_document_library_filter_post_id( $post_id ) {
    return in_array( (int) $post_id, members_document_library_hidden_ids(), true ) ? 0 : $post_id;
}

/** On a "page not found", WordPress may redirect to a similar address, which would reveal it. */
add_filter( 'redirect_canonical', 'members_document_library_filter_redirect' );
function members_document_library_filter_redirect( $url ) {
    if ( ! $url ) {
        return $url;
    }
    $hidden = members_document_library_hidden_ids();
    _prime_post_caches( $hidden, false, false );
    foreach ( $hidden as $document_id ) {
        if ( str_starts_with( $url, untrailingslashit( get_permalink( $document_id ) ) ) ) {
            return false;
        }
    }
    return $url;
}
