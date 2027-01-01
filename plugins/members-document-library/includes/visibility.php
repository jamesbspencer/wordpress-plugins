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

/**
 * The documents to keep out of a query, or none if the query cannot return documents.
 *
 * @return int[]
 */
function members_document_library_hidden_from_query( $query ): array {
    $types = array_filter( (array) $query->get( 'post_type' ) );
    if ( members_document_library_acts_for_site() || ( $types && ! array_intersect( array( 'mdl_document', 'any' ), $types ) ) ) {
        return array();
    }
    return members_document_library_hidden_ids();
}

/** Scheduled tasks and WP-CLI act for the site, not for a person. */
function members_document_library_acts_for_site(): bool {
    return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
}

/** Covers every way to ask for a document, such as ?page_id= and ?attachment_id=. */
add_filter( 'posts_where', 'members_document_library_filter_where', 999, 2 );
function members_document_library_filter_where( $where, $query ) {
    global $wpdb;
    $hidden = members_document_library_hidden_from_query( $query );
    return $hidden ? $where . " AND {$wpdb->posts}.ID NOT IN (" . implode( ',', array_map( 'intval', $hidden ) ) . ')' : $where;
}

/**
 * Some queries, such as get_posts(), skip the filter above. Runs late, so that a query changed by
 * another plugin is still covered.
 */
add_action( 'pre_get_posts', 'members_document_library_filter_query', 999 );
function members_document_library_filter_query( $query ): void {
    $hidden = members_document_library_hidden_from_query( $query );
    if ( ! $hidden ) {
        return;
    }

    // WordPress uses only the first of these that is set, so each one needs the check. It reads
    // the others as positive numbers, so only "p" can hold an ID that does not exist.
    foreach ( array( 'p', 'page_id', 'attachment_id' ) as $name ) {
        if ( in_array( (int) $query->get( $name ), $hidden, true ) ) {
            $query->set( $name, 0 );
            $query->set( 'p', -1 );
        }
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

/** WordPress looks up old addresses without a query. */
add_filter( 'old_slug_redirect_post_id', 'members_document_library_filter_old_slug' );
function members_document_library_filter_old_slug( $post_id ) {
    return in_array( (int) $post_id, members_document_library_hidden_ids(), true ) ? 0 : $post_id;
}

/** WordPress saves an embed and shows it to everyone, so only make them for public documents. */
add_filter( 'oembed_request_post_id', 'members_document_library_filter_embed' );
function members_document_library_filter_embed( $post_id ) {
    return 'mdl_document' === get_post_type( $post_id ) && ! members_document_library_user_can_view( 0, (int) $post_id ) ? 0 : $post_id;
}

/** WordPress asks this before naming a document, such as the one an image was uploaded to. */
add_filter( 'map_meta_cap', 'members_document_library_filter_read', 10, 4 );
function members_document_library_filter_read( $caps, $cap, $user_id, $args ) {
    if ( 'read_post' === $cap && isset( $args[0] ) && 'mdl_document' === get_post_type( $args[0] )
        && ! members_document_library_user_can_view( (int) $user_id, (int) get_post( $args[0] )->ID ) ) {
        $caps[] = 'do_not_allow';
    }
    return $caps;
}

/** The address of an image uploaded to a document starts with the document's own. */
add_filter( 'attachment_link', 'members_document_library_filter_attachment_link', 10, 2 );
function members_document_library_filter_attachment_link( $link, $attachment_id ) {
    $parent_id = (int) wp_get_post_parent_id( $attachment_id );
    return $parent_id && in_array( $parent_id, members_document_library_hidden_ids(), true )
        ? home_url( '/?attachment_id=' . (int) $attachment_id ) : $link;
}

/**
 * Leave folders and tags out of term lists, such as the Tag Cloud block, when the current person
 * may see nothing in them, and correct the counts of the others.
 *
 * WordPress does not use this filter to check that a folder exists, so an import run by someone
 * without access can still put a document in its restricted folder. The lists below that this
 * leaves alone are the terms of given posts, and the folder tree, which is saved for everyone.
 */
add_filter( 'get_terms', 'members_document_library_filter_terms', 10, 3 );
function members_document_library_filter_terms( $terms, $taxonomies, $args ) {
    $ours   = array( 'mdl_folder', 'mdl_tag' );
    $fields = $args['fields'] ?? 'all';
    if ( ! is_array( $terms )
        || ( $taxonomies && ! array_intersect( $ours, (array) $taxonomies ) )
        || ! empty( $args['mdl_internal'] )
        || ! empty( $args['object_ids'] )
        || 'id=>parent' === $fields
        || members_document_library_acts_for_site()
        || members_document_library_sees_everything( get_current_user_id() ) ) {
        return $terms;
    }

    $visible = members_document_library_visible_contents();
    $hidden  = array_filter(
        get_terms( array( 'taxonomy' => $ours, 'hide_empty' => false, 'mdl_internal' => true ) ),
        static fn( $term ) => ! isset( $visible['folders'][ $term->term_id ] ) && ! isset( $visible['tags'][ $term->term_id ] )
    );

    if ( in_array( $fields, array( 'id=>name', 'id=>slug' ), true ) ) {
        return array_diff_key( $terms, array_flip( wp_list_pluck( $hidden, 'term_id' ) ) );
    }
    $columns = array( 'ids' => 'term_id', 'tt_ids' => 'term_taxonomy_id', 'names' => 'name', 'slugs' => 'slug' );
    if ( isset( $columns[ $fields ] ) ) {
        return array_values( array_diff( $terms, wp_list_pluck( $hidden, $columns[ $fields ] ) ) );
    }

    $hidden_ids = wp_list_pluck( $hidden, 'term_id' );
    foreach ( $terms as $index => $term ) {
        if ( ! $term instanceof WP_Term || ! in_array( $term->taxonomy, $ours, true ) ) {
            continue;
        }
        if ( in_array( $term->term_id, $hidden_ids, true ) ) {
            unset( $terms[ $index ] );
        } elseif ( 'mdl_tag' === $term->taxonomy ) {
            $term->count = $visible['tags'][ $term->term_id ];
        } else {
            $term->count = empty( $args['pad_counts'] ) ? count( $visible['direct'][ $term->term_id ] ?? array() ) : $visible['folders'][ $term->term_id ];
        }
    }
    return array_values( $terms );
}

/** The folders and tags of every document the current person may see. */
function members_document_library_visible_contents(): array {
    static $contents = array();
    $key = implode( ',', members_document_library_hidden_ids() ) . ':' . get_current_blog_id()
        . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );
    if ( ! isset( $contents[ $key ] ) ) {
        $contents[ $key ] = members_document_library_contents(
            members_document_library_query( array( 'per_page' => -1, 'fields' => 'ids' ) )->posts,
            0
        );
    }
    return $contents[ $key ];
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
        // The address must end there or go on with "/", "?" or "#". Another document's may only look alike.
        $link = untrailingslashit( get_permalink( $document_id ) );
        if ( str_starts_with( $url, $link ) && in_array( substr( $url, strlen( $link ), 1 ), array( '', '/', '?', '#', '&' ), true ) ) {
            return false;
        }
    }
    return $url;
}
