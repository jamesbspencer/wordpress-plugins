<?php
/**
 * Keeps documents the current person may not see out of WordPress's own output: lists, search,
 * feeds, sitemaps, document pages, previous/next links, embeds, redirects, images uploaded to a
 * document, lists of folders and tags, and blocks that show the details of one.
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

/** On the page of an image, the previous link goes to the document it was uploaded to. */
add_filter( 'previous_post_link', 'members_document_library_filter_parent_link' );
add_filter( 'previous_post_rel_link', 'members_document_library_filter_parent_link' );
function members_document_library_filter_parent_link( $link ) {
    $post = get_post();
    return $post && 'attachment' === $post->post_type && in_array( $post->post_parent, members_document_library_hidden_ids(), true ) ? '' : $link;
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
 * WordPress also uses lists to work: to find the terms of a post, to check whether a name is taken,
 * and to save the folder tree for everyone. Those are left alone. Otherwise an import run by
 * someone without access could make a second, public folder with a restricted folder's name.
 */
add_filter( 'get_terms', 'members_document_library_filter_terms', 10, 3 );
function members_document_library_filter_terms( $terms, $taxonomies, $args ) {
    $ours   = array( 'mdl_folder', 'mdl_tag' );
    $fields = $args['fields'] ?? 'all';
    if ( ! is_array( $terms )
        || ( $taxonomies && ! array_intersect( $ours, (array) $taxonomies ) )
        || ! empty( $args['object_ids'] )
        || ! empty( $args['name'] )
        || 'all' === ( $args['get'] ?? '' )
        || 'id=>parent' === $fields
        || members_document_library_acts_for_site()
        || members_document_library_sees_everything( get_current_user_id() ) ) {
        return $terms;
    }

    // A list of names does not say which folder each one belongs to, so make these from whole terms.
    $columns = array( 'ids' => 'term_id', 'tt_ids' => 'term_taxonomy_id', 'names' => 'name', 'slugs' => 'slug', 'id=>name' => 'name', 'id=>slug' => 'slug' );
    if ( isset( $columns[ $fields ] ) ) {
        $terms = get_terms( array( 'fields' => 'all' ) + $args );
        return wp_list_pluck( $terms, $columns[ $fields ], str_starts_with( $fields, 'id=>' ) ? 'term_id' : null );
    }

    $visible = members_document_library_visible_contents();
    foreach ( $terms as $index => $term ) {
        if ( ! $term instanceof WP_Term || ! in_array( $term->taxonomy, $ours, true ) ) {
            continue;
        }
        $is_tag = 'mdl_tag' === $term->taxonomy;
        $count  = $visible[ $is_tag ? 'tags' : 'folders' ][ $term->term_id ] ?? 0;
        if ( ! $count ) {
            unset( $terms[ $index ] );
        } else {
            $term->count = $is_tag || ! empty( $args['pad_counts'] ) ? $count : count( $visible['direct'][ $term->term_id ] ?? array() );
        }
    }
    return array_values( $terms );
}

/** Folders and tags have no pages, and a link to one would contain its name. */
add_filter( 'term_link', 'members_document_library_filter_term_link', 10, 3 );
function members_document_library_filter_term_link( $link, $term, $taxonomy ) {
    return in_array( $taxonomy, array( 'mdl_folder', 'mdl_tag' ), true ) ? home_url( '/' ) : $link;
}

/** From WordPress 6.9, block bindings can also show a term's details, such as its name or description, without checking its roles. */
add_filter( 'block_bindings_source_value', 'members_document_library_filter_binding', 10, 4 );
function members_document_library_filter_binding( $value, $source, $args, $block ) {
    // Navigation blocks name the taxonomy in an attribute, and the others get it from a block around them.
    $taxonomies = array( $block->attributes['type'] ?? '', $block->context['taxonomy'] ?? '' );
    return 'core/term-data' === $source && array_intersect( $taxonomies, array( 'mdl_folder', 'mdl_tag' ) ) ? null : $value;
}

/** The Term Description block shows any term's description, without checking who is looking. */
add_filter( 'render_block_core/term-description', 'members_document_library_filter_description_block', 10, 3 );
function members_document_library_filter_description_block( $html, $parsed, $block ) {
    return 'mdl_folder' === ( $block->context['taxonomy'] ?? '' )
        && ! members_document_library_user_can_view_folder( get_current_user_id(), (int) ( $block->context['termId'] ?? 0 ) ) ? '' : $html;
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
        // The address must end there or go on with "/", "?", "&" or "#". Another document's may only look alike.
        $link = untrailingslashit( get_permalink( $document_id ) );
        if ( str_starts_with( $url, $link ) && in_array( substr( $url, strlen( $link ), 1 ), array( '', '/', '?', '#', '&' ), true ) ) {
            return false;
        }
    }
    return $url;
}
