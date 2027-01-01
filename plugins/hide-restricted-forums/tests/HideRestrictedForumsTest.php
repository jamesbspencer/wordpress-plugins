<?php
/**
 * Runs with bbPress and Members active. Members' "Content Permissions" box stores each
 * allowed role in the _members_access_role post meta.
 *
 * The plugin remembers its answer for each person until the request ends, and all tests
 * share one request. So the forums are created once, by someone no test checks.
 */
class HideRestrictedForumsTest extends WP_UnitTestCase {
    private static $forums  = array();
    private static $topics  = array();
    private static $replies = array();

    public static function wpSetUpBeforeClass( $factory ) {
        wp_set_current_user( $factory->user->create( array( 'role' => 'administrator' ) ) );

        self::$forums['open']     = bbp_insert_forum( array( 'post_title' => 'Findme open' ) );
        self::$forums['staff']    = bbp_insert_forum( array( 'post_title' => 'Findme staff' ) );
        self::$forums['nested']   = bbp_insert_forum( array( 'post_title' => 'Findme nested', 'post_parent' => self::$forums['staff'] ) );
        self::$forums['own_role'] = bbp_insert_forum( array( 'post_title' => 'Findme own role', 'post_parent' => self::$forums['staff'] ) );

        // Hidden by bbPress itself, not by Members.
        self::$forums['bbp_hidden'] = bbp_insert_forum( array( 'post_title' => 'Findme hidden', 'post_status' => 'hidden' ) );
        self::$forums['bbp_nested'] = bbp_insert_forum( array( 'post_title' => 'Findme hidden nested', 'post_parent' => self::$forums['bbp_hidden'] ) );

        add_post_meta( self::$forums['staff'], '_members_access_role', 'editor' );
        add_post_meta( self::$forums['own_role'], '_members_access_role', 'subscriber' );
        add_post_meta( self::$forums['bbp_nested'], '_members_access_role', 'subscriber' );

        foreach ( self::$forums as $name => $forum_id ) {
            self::$topics[ $name ]  = bbp_insert_topic(
                array( 'post_parent' => $forum_id, 'post_title' => 'Findme topic' ),
                array( 'forum_id' => $forum_id )
            );
            self::$replies[ $name ] = bbp_insert_reply(
                array( 'post_parent' => self::$topics[ $name ], 'post_content' => 'Findme reply' ),
                array( 'forum_id' => $forum_id, 'topic_id' => self::$topics[ $name ] )
            );
        }

        wp_set_current_user( 0 );
    }

    private function log_in( $role, $forum_role = 'bbp_participant' ) {
        $user_id = self::factory()->user->create( array( 'role' => $role ) );
        bbp_set_user_role( $user_id, $forum_role );
        wp_set_current_user( $user_id );
    }

    /** Assert which of the forums, or of their topics or replies, a query returns. */
    private function assertVisible( $names, $ids, $query ) {
        $query = new WP_Query( $query + array( 'fields' => 'ids', 'posts_per_page' => -1 ) );
        $this->assertSameSets( $names, array_keys( array_intersect( $ids, $query->posts ) ) );
    }

    public function test_visitor_sees_only_the_open_forum() {
        $this->assertVisible( array( 'open' ), self::$forums, array( 'post_type' => 'forum' ) );
        $this->assertVisible( array( 'open' ), self::$topics, array( 'post_type' => 'topic' ) );
        $this->assertVisible( array( 'open' ), self::$replies, array( 'post_type' => 'reply' ) );
    }

    public function test_search_hides_restricted_topics_and_replies() {
        $search = array( 'post_type' => array( 'forum', 'topic', 'reply' ), 's' => 'Findme' );
        $this->assertVisible( array( 'open' ), self::$topics, $search );
        $this->assertVisible( array( 'open' ), self::$replies, $search );
    }

    public function test_restricted_forum_link_is_not_found() {
        $this->go_to( get_permalink( self::$forums['open'] ) );
        $this->assertFalse( is_404() );
        $this->go_to( get_permalink( self::$forums['staff'] ) );
        $this->assertTrue( is_404() );

        $this->log_in( 'editor' );
        $this->go_to( get_permalink( self::$forums['staff'] ) );
        $this->assertFalse( is_404() );
    }

    public function test_allowed_role_sees_restricted_and_nested_forums() {
        $this->log_in( 'editor' );
        $this->assertNotContains( self::$forums['staff'], bbp_get_excluded_forum_ids() );
        $this->assertNotContains( self::$forums['nested'], bbp_get_excluded_forum_ids() );

        $query = new WP_Query( array( 'post_type' => 'topic', 'fields' => 'ids', 'posts_per_page' => -1 ) );
        $this->assertContains( self::$topics['staff'], $query->posts );
        $this->assertContains( self::$topics['nested'], $query->posts );
    }

    public function test_nested_forum_with_its_own_role_follows_that_role() {
        $this->log_in( 'subscriber' );
        $this->assertSameSets(
            array( self::$forums['staff'], self::$forums['nested'], self::$forums['bbp_hidden'], self::$forums['bbp_nested'] ),
            array_intersect( bbp_get_excluded_forum_ids(), self::$forums )
        );
        $this->assertVisible( array( 'open', 'own_role' ), self::$topics, array( 'post_type' => 'topic' ) );
    }

    public function test_nested_forum_with_its_own_role_is_listed() {
        $this->log_in( 'subscriber' );
        $this->assertVisible( array( 'open', 'own_role' ), self::$forums, array( 'post_type' => 'forum' ) );
    }

    public function test_nested_forum_with_its_own_role_opens_from_its_link() {
        $this->log_in( 'subscriber' );
        $this->go_to( get_permalink( self::$forums['own_role'] ) );
        $this->assertFalse( is_404() );
    }

    public function test_nested_forum_with_its_own_role_is_found_by_search() {
        $this->log_in( 'subscriber' );
        $search = array( 'post_type' => array( 'forum', 'topic', 'reply' ), 's' => 'Findme' );
        $this->assertVisible( array( 'open', 'own_role' ), self::$forums, $search );
        $this->assertVisible( array( 'open', 'own_role' ), self::$topics, $search );
        $this->assertVisible( array( 'open', 'own_role' ), self::$replies, $search );
    }

    public function test_forum_inside_one_excluded_by_another_plugin_stays_hidden() {
        $this->log_in( 'subscriber' );
        add_filter(
            'bbp_get_excluded_forum_ids',
            function ( $forum_ids ) {
                return array_merge( $forum_ids, array( self::$forums['staff'] ) );
            }
        );
        $this->assertVisible( array( 'open' ), self::$forums, array( 'post_type' => 'forum' ) );
    }

    public function test_mixed_query_keeps_restricted_topics_hidden() {
        $this->log_in( 'subscriber' );
        foreach ( array( false, true ) as $suppress_filters ) {
            $mixed = array( 'post_type' => array( 'forum', 'topic' ), 'suppress_filters' => $suppress_filters );
            $this->assertVisible( array( 'open', 'own_role' ), self::$topics, $mixed );
        }
    }

    public function test_keymaster_sees_every_forum() {
        $this->log_in( 'subscriber', 'bbp_keymaster' );
        $all = array_keys( self::$forums );
        $this->assertVisible( $all, self::$forums, array( 'post_type' => 'forum' ) );
        $this->assertVisible( $all, self::$topics, array( 'post_type' => 'topic' ) );
    }
}
