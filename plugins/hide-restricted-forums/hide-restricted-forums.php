<?php
/**
 * Plugin Name: Hide Restricted Forums for bbPress
 * Description: Hides bbPress forums restricted with the Members plugin, and their topics and replies, from forum lists, widgets and search for people who may not open them.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: bbpress, members
 * License: GPL-2.0-or-later
 *
 * There are no settings. Restrict a forum with the Members "Content Permissions" box and it is
 * hidden from everyone without one of the chosen roles. Forums inside it are hidden too, unless
 * they have roles of their own.
 *
 * @package Hide_Restricted_Forums
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Add the forums the current person may not open to bbPress's own list of excluded forums.
 *
 * @param int[] $forum_ids Forums bbPress already excludes.
 * @return int[]
 */
add_filter( 'bbp_get_excluded_forum_ids', 'hide_restricted_forums_exclude', 20 );
function hide_restricted_forums_exclude( $forum_ids ) {
    if ( ! function_exists( 'members_can_current_user_view_post' ) ) {
        return $forum_ids;
    }

    // bbPress asks several times per page, so remember the answer for each site and person.
    static $restricted = array();
    $key = get_current_blog_id() . ':' . get_current_user_id();

    if ( ! isset( $restricted[ $key ] ) ) {
        // Read the IDs directly, because a normal forum query would call this filter again.
        global $wpdb;
        $all = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
            bbp_get_forum_post_type()
        ) ) );
        _prime_post_caches( $all, false, true );

        $restricted[ $key ] = array_filter( $all, function ( $forum_id ) {
            return ! members_can_current_user_view_post( $forum_id );
        } );
    }

    return array_values( array_unique( array_merge( $forum_ids, $restricted[ $key ] ) ) );
}


/**
 * Show a forum that has roles of its own, even when the forum it is inside is hidden.
 *
 * bbPress also drops everything whose stored forum ID is an excluded forum. For a topic or reply
 * that is its forum, but for a forum it is the parent. Excluded forums are already left out by
 * their own IDs, so a forum query does not need the forums this plugin adds to that rule.
 *
 * Runs just after bbPress adds the rule, at priority 4.
 *
 * @param WP_Query $query The query about to run.
 */
add_action( 'pre_get_posts', 'hide_restricted_forums_allow_nested', 5 );
function hide_restricted_forums_allow_nested( $query ) {
    if ( ! function_exists( 'bbp_exclude_forum_ids' ) ) {
        return;
    }

    $post_types = array_values( (array) $query->get( 'post_type' ) );
    if ( ! in_array( bbp_get_forum_post_type(), $post_types, true ) ) {
        return;
    }

    // Topics and replies still need the rule, unless bbPress also checks them separately, as it
    // does in searches. That check does not run when a query suppresses filters.
    $checked_separately = $query->get( '_bbp_forum_visibility_forum_ids' ) && ! $query->get( 'suppress_filters' );
    if ( array( bbp_get_forum_post_type() ) !== $post_types && ! $checked_separately ) {
        return;
    }

    $rule       = bbp_exclude_forum_ids( 'meta_query' );
    $meta_query = $query->get( 'meta_query' );
    $position   = $rule && is_array( $meta_query ) ? array_search( $rule, $meta_query, true ) : false;
    if ( false === $position ) {
        return;
    }

    // Keep the forums that bbPress or another plugin excludes.
    remove_filter( 'bbp_get_excluded_forum_ids', 'hide_restricted_forums_exclude', 20 );
    $others = bbp_get_excluded_forum_ids();
    add_filter( 'bbp_get_excluded_forum_ids', 'hide_restricted_forums_exclude', 20 );

    if ( $others ) {
        $meta_query[ $position ]['value'] = $others;
    } else {
        unset( $meta_query[ $position ] );
    }
    $query->set( 'meta_query', $meta_query );
}
