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
