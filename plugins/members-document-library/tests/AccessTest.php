<?php
require_once __DIR__ . '/helpers.php';

class AccessTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers;

    private function assertAccess( $expected, $document_id ) {
        foreach ( $expected as $role => $can_view ) {
            $user_id = 'visitor' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) );
            $this->assertSame( $can_view, members_document_library_user_can_view( $user_id, $document_id ), $role );
        }
    }

    public function test_public_without_roles() {
        $this->assertAccess( array( 'visitor' => true, 'subscriber' => true ), $this->make_document() );
        $this->assertAccess( array( 'visitor' => true ), $this->make_document( array( 'folder' => $this->make_folder( 'Open' ) ) ) );
    }

    public function test_document_roles_win_over_folder() {
        $folder = $this->make_folder( 'Staff', array( 'editor' ) );
        $this->assertAccess(
            array( 'visitor' => false, 'subscriber' => true, 'editor' => false ),
            $this->make_document( array( 'folder' => $folder, 'roles' => array( 'subscriber' ) ) )
        );
    }

    public function test_nearest_folder_decides() {
        $parent     = $this->make_folder( 'Parent', array( 'editor' ) );
        $child      = $this->make_folder( 'Child', array( 'subscriber' ), $parent );
        $grandchild = $this->make_folder( 'Grandchild', array(), $child );
        $this->assertSame( array( 'subscriber' ), members_document_library_folder_roles( $grandchild ) );
        $this->assertAccess(
            array( 'visitor' => false, 'subscriber' => true, 'editor' => false ),
            $this->make_document( array( 'folder' => $grandchild ) )
        );
    }

    public function test_managers_see_everything() {
        add_role( 'mdl_restrictor', 'Restrictor', array( 'read' => true, 'restrict_content' => true ) );
        $this->assertAccess(
            array( 'administrator' => true, 'mdl_restrictor' => true, 'author' => false ),
            $this->make_document( array( 'roles' => array( 'editor' ) ) )
        );
        remove_role( 'mdl_restrictor' );
    }

    public function test_deleted_role_matches_nobody() {
        $this->assertAccess(
            array( 'visitor' => false, 'subscriber' => false ),
            $this->make_document( array( 'roles' => array( 'gone' ) ) )
        );
    }

    public function test_two_folders_need_both() {
        $document_id = $this->make_document( array(
            'folder' => array( $this->make_folder( 'A', array( 'editor' ) ), $this->make_folder( 'B', array( 'subscriber' ) ) ),
        ) );
        $this->assertAccess( array( 'visitor' => false, 'editor' => false, 'subscriber' => false ), $document_id );

        $user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
        $user->add_role( 'subscriber' );
        $this->assertTrue( members_document_library_user_can_view( $user->ID, $document_id ) );
    }

    public function test_deleting_a_folder_keeps_its_roles() {
        $folder = $this->make_folder( 'Staff', array( 'editor' ) );
        $child  = $this->make_folder( 'Child', array(), $folder );
        $direct = $this->make_document( array( 'folder' => $folder ) );
        $nested = $this->make_document( array( 'folder' => $child ) );
        $own    = $this->make_document( array( 'folder' => $folder, 'roles' => array( 'subscriber' ) ) );

        wp_delete_term( $folder, 'mdl_folder' );

        $this->assertAccess( array( 'visitor' => false, 'subscriber' => false, 'editor' => true ), $direct );
        $this->assertAccess( array( 'visitor' => false, 'subscriber' => false, 'editor' => true ), $nested );
        $this->assertAccess( array( 'visitor' => false, 'subscriber' => true, 'editor' => false ), $own );
    }

    public function test_deleting_one_of_two_folders_does_not_open_the_document() {
        $a           = $this->make_folder( 'A', array( 'editor' ) );
        $b           = $this->make_folder( 'B', array( 'subscriber' ) );
        $document_id = $this->make_document( array( 'folder' => array( $a, $b ) ) );
        wp_delete_term( $a, 'mdl_folder' );
        $this->assertAccess( array( 'visitor' => false, 'editor' => false, 'subscriber' => false ), $document_id );
    }

    public function test_works_when_members_content_permissions_is_off() {
        $settings = get_option( 'members_settings', array() );
        update_option( 'members_settings', array( 'content_permissions' => 0 ) + (array) $settings );
        $this->assertFalse( (bool) members_content_permissions_enabled() );

        $document_id = $this->make_document( array( 'roles' => array( 'editor' ) ) );
        $this->assertAccess( array( 'visitor' => false, 'subscriber' => false, 'editor' => true ), $document_id );
        $this->assertFalse( members_can_user_view_post( 0, $document_id ) );
    }

    public function test_members_agrees() {
        $documents = array(
            $this->make_document( array( 'folder' => $this->make_folder( 'Staff', array( 'editor' ) ) ) ),
            $this->make_document( array( 'roles' => array( 'subscriber' ) ) ),
            $this->make_document(),
        );
        foreach ( array( null, 'subscriber', 'editor', 'administrator' ) as $role ) {
            $user_id = $role ? $this->log_in( $role ) : 0;
            foreach ( $documents as $document_id ) {
                $this->assertSame(
                    members_document_library_user_can_view( $user_id, $document_id ),
                    members_can_user_view_post( $user_id, $document_id ),
                    "$role $document_id"
                );
            }
        }

        // Other content is still up to Members.
        $post_id = self::factory()->post->create();
        add_post_meta( $post_id, '_members_access_role', 'editor' );
        $this->assertFalse( members_can_user_view_post( 0, $post_id ) );
    }

    public function test_hidden_ids_follow_changes() {
        $folder = $this->make_folder( 'Folder' );
        $a      = $this->make_document( array( 'folder' => $folder ) );
        $b      = $this->make_document();
        $this->assertSame( array(), members_document_library_hidden_ids() );

        update_term_meta( $folder, '_mdl_roles', array( 'editor' ) );
        $this->assertSame( array( $a ), members_document_library_hidden_ids() );

        add_post_meta( $b, '_members_access_role', 'editor' );
        $this->assertSameSets( array( $a, $b ), members_document_library_hidden_ids() );

        $this->log_in( 'editor' );
        $this->assertSame( array(), members_document_library_hidden_ids() );

        $this->log_in( 'subscriber' );
        $this->assertSameSets( array( $a, $b ), members_document_library_hidden_ids() );
        wp_remove_object_terms( $a, $folder, 'mdl_folder' );
        $this->assertSame( array( $b ), members_document_library_hidden_ids() );
    }

    public function test_deleting_a_middle_folder_keeps_inheritance() {
        $parent = $this->make_folder( 'Parent', array( 'subscriber', 'editor' ) );
        $middle = $this->make_folder( 'Middle', array(), $parent );
        $child  = $this->make_folder( 'Child', array(), $middle );
        $nested = $this->make_document( array( 'folder' => $child ) );
        $direct = $this->make_document( array( 'folder' => $middle ) );
        wp_delete_term( $middle, 'mdl_folder' );
        $this->assertAccess( array( 'visitor' => false, 'subscriber' => true ), $direct );

        // The child folder follows its new parent, so a later change still reaches it.
        update_term_meta( $parent, '_mdl_roles', array( 'editor' ) );
        $this->assertAccess( array( 'visitor' => false, 'subscriber' => false, 'editor' => true ), $nested );
    }

    public function test_hidden_ids_needs_few_queries() {
        global $wpdb;
        $expected = array();
        for ( $i = 0; $i < 10; $i++ ) {
            $expected[] = $this->make_document( array( 'folder' => $this->make_folder( "Staff $i", array( 'editor' ) ) ) );
            $this->make_document( array( 'folder' => $this->make_folder( "Open $i" ) ) );
        }
        wp_cache_flush();
        $before = $wpdb->num_queries;
        $this->assertSameSets( $expected, members_document_library_hidden_ids() );
        $this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
    }
}
