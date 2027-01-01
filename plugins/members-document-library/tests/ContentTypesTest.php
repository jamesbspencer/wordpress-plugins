<?php
require_once __DIR__ . '/helpers.php';

class ContentTypesTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers;

    public function test_types_are_registered() {
        $type = get_post_type_object( 'mdl_document' );
        $this->assertNotNull( $type );
        $this->assertTrue( $type->public );
        $this->assertFalse( $type->has_archive );
        $this->assertFalse( $type->show_in_rest );

        foreach ( array( 'mdl_folder', 'mdl_tag' ) as $taxonomy ) {
            $this->assertFalse( get_taxonomy( $taxonomy )->publicly_queryable );
        }
        $this->assertTrue( get_taxonomy( 'mdl_folder' )->hierarchical );
        $this->assertFalse( get_taxonomy( 'mdl_tag' )->hierarchical );
    }

    public function test_only_administrators_manage_documents() {
        $type = get_post_type_object( 'mdl_document' );
        $caps = array( $type->cap->edit_posts, $type->cap->publish_posts, $type->cap->delete_posts );
        foreach ( array( 'mdl_folder', 'mdl_tag' ) as $taxonomy ) {
            $caps[] = get_taxonomy( $taxonomy )->cap->manage_terms;
        }
        $document_id = $this->make_document();

        foreach ( array( 'administrator' => true, 'editor' => false ) as $role => $expected ) {
            $this->log_in( $role );
            foreach ( $caps as $cap ) {
                $this->assertSame( $expected, current_user_can( $cap ), "$role $cap" );
            }
            $this->assertSame( $expected, current_user_can( 'edit_post', $document_id ), $role );
            $this->assertSame( $expected, current_user_can( 'delete_post', $document_id ), $role );
        }
    }

    public function test_members_box_is_enabled() {
        $this->assertTrue( members_is_content_permissions_enabled_for_post_type( 'mdl_document' ) );
    }
}
