<?php
require_once __DIR__ . '/helpers.php';

class VisibilityTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers {
        set_up as helpers_set_up;
    }

    private $open;
    private $hidden;

    public function set_up() {
        $this->helpers_set_up();
        $this->set_permalink_structure( '/%postname%/' );
        members_document_library_register();
        flush_rewrite_rules();
        $this->open   = $this->make_document( array( 'title' => 'Findme open', 'date' => '2026-01-01 00:00:00' ) );
        $this->hidden = $this->make_document( array( 'title' => 'Findme secretslug', 'roles' => array( 'editor' ), 'date' => '2026-01-02 00:00:00' ) );
    }

    public function test_queries() {
        $any = array( 'post_type' => 'mdl_document', 'fields' => 'ids', 'posts_per_page' => -1 );
        $this->assertSame( array( $this->open ), ( new WP_Query( $any ) )->posts );
        $this->assertSame( array( $this->open ), get_posts( $any ) );
        $this->assertSame( array( $this->open ), get_posts( array( 'post_type' => 'any' ) + $any ) );
        $this->assertSame( array( $this->open ), get_posts( $any + array( 'post__in' => array( $this->open, $this->hidden ) ) ) );
        $this->assertSame( array(), get_posts( $any + array( 'post__in' => array( $this->hidden ) ) ) );

        $this->log_in( 'editor' );
        $this->assertSameSets( array( $this->open, $this->hidden ), get_posts( $any ) );
        $this->assertSame( array( $this->hidden ), get_posts( $any + array( 'post__in' => array( $this->hidden ) ) ) );
    }

    public function test_search_and_feed() {
        foreach ( array( '/?s=Findme', '/?s=Findme&feed=rss2' ) as $url ) {
            wp_set_current_user( 0 );
            $this->go_to( $url );
            $this->assertSame( array( $this->open ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), $url );
            $this->log_in( 'editor' );
            $this->go_to( $url );
            $this->assertCount( 2, $GLOBALS['wp_query']->posts, $url );
        }
    }

    public function test_page_is_404() {
        $urls = array( get_permalink( $this->hidden ), "/?post_type=mdl_document&p={$this->hidden}" );
        foreach ( $urls as $url ) {
            wp_set_current_user( 0 );
            $this->go_to( $url );
            $this->assertTrue( is_404(), $url );
            $this->log_in( 'editor' );
            $this->go_to( $url );
            $this->assertFalse( is_404(), $url );
        }
        wp_set_current_user( 0 );
        $this->go_to( get_permalink( $this->open ) );
        $this->assertFalse( is_404() );
    }

    public function test_sitemap() {
        $urls = wp_list_pluck( ( new WP_Sitemaps_Posts() )->get_url_list( 1, 'mdl_document' ), 'loc' );
        $this->assertSame( array( get_permalink( $this->open ) ), $urls );
    }

    public function test_adjacent_links() {
        $last = $this->make_document( array( 'title' => 'Findme last', 'date' => '2026-01-03 00:00:00' ) );
        $this->go_to( get_permalink( $this->open ) );
        $this->assertSame( $last, get_next_post()->ID );
        $this->go_to( get_permalink( $last ) );
        $this->assertSame( $this->open, get_previous_post()->ID );
    }

    public function test_oembed() {
        foreach ( array( $this->hidden => 404, $this->open => 200 ) as $id => $status ) {
            $request = new WP_REST_Request( 'GET', '/oembed/1.0/embed' );
            $request->set_param( 'url', home_url( "/?post_type=mdl_document&p=$id" ) );
            $this->assertSame( $status, rest_do_request( $request )->get_status() );
        }
    }

    public function test_redirects_do_not_reveal_slug() {
        foreach ( array( "/?p={$this->hidden}", "/?post_type=mdl_document&p={$this->hidden}", '/document/findme-secret/', '/findme-secret/' ) as $path ) {
            $this->go_to( $path );
            $this->assertStringNotContainsString( 'secretslug', (string) redirect_canonical( home_url( $path ), false ), $path );
        }
        // People who may see it are still redirected to its page.
        $this->log_in( 'editor' );
        $this->go_to( "/?p={$this->hidden}" );
        $this->assertStringContainsString( 'secretslug', redirect_canonical( home_url( "/?p={$this->hidden}" ), false ) );

        wp_set_current_user( 0 );
        $this->assertSame( 0, apply_filters( 'old_slug_redirect_post_id', $this->hidden ) );
        $this->assertSame( $this->open, apply_filters( 'old_slug_redirect_post_id', $this->open ) );
    }

    public function test_no_address_opens_a_restricted_document() {
        foreach ( array( 'page_id', 'attachment_id', 'subpost_id', 'p' ) as $var ) {
            foreach ( array( '', '&feed=rss2', '&embed=true' ) as $extra ) {
                $url = "/?$var={$this->hidden}&post_type=mdl_document$extra";
                $this->go_to( $url );
                $this->assertSame( array(), $GLOBALS['wp_query']->posts, $url );
            }
            foreach ( array( true, false ) as $suppress_filters ) {
                $query = new WP_Query( array( $var => $this->hidden, 'post_type' => 'mdl_document', 'suppress_filters' => $suppress_filters ) );
                $this->assertSame( array(), $query->posts, $var );
            }
        }
    }

    public function test_unpublished_documents_are_hidden() {
        $any    = array( 'post_type' => 'mdl_document', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 );
        $drafts = array( $this->make_document( array( 'status' => 'draft' ) ), $this->make_document( array( 'status' => 'private' ) ) );
        $this->log_in( 'author' );
        $this->assertSame( array( $this->open ), get_posts( $any ) );
        $this->log_in( 'administrator' );
        $this->assertSameSets( array_merge( array( $this->open, $this->hidden ), $drafts ), get_posts( $any ) );
    }

    public function test_embeds_are_only_made_for_public_documents() {
        // WordPress saves an embed made by one person and shows it to everyone.
        $this->log_in( 'administrator' );
        $this->assertSame( 0, apply_filters( 'oembed_request_post_id', $this->hidden ) );
        $this->assertSame( $this->open, apply_filters( 'oembed_request_post_id', $this->open ) );
    }

    public function test_term_lists_leave_out_restricted_folders_and_tags() {
        $open   = $this->make_folder( 'Openfolder' );
        $secret = $this->make_folder( 'Secretfolder', array( 'editor' ) );
        $tag    = self::factory()->term->create( array( 'taxonomy' => 'mdl_tag', 'name' => 'Secrettag' ) );
        wp_set_object_terms( $this->open, array( $open ), 'mdl_folder' );
        wp_set_object_terms( $this->hidden, array( $open ), 'mdl_folder' );
        wp_set_object_terms( $this->hidden, array( $tag ), 'mdl_tag' );
        $this->make_document( array( 'folder' => $secret ) );
        $both  = array( 'taxonomy' => array( 'mdl_folder', 'mdl_tag' ), 'hide_empty' => false );
        $other = self::factory()->category->create( array( 'name' => 'Ordinary' ) );

        $this->log_in( 'contributor' );
        $terms = get_terms( $both );
        $this->assertSame( array( 'Openfolder' ), wp_list_pluck( $terms, 'name' ) );
        $this->assertSame( 1, $terms[0]->count );
        $this->assertSame( array( $open ), get_terms( array( 'include' => array( $open, $secret, $tag ), 'fields' => 'ids' ) + $both ) );
        $this->assertSame( array( 'Openfolder' ), get_terms( array( 'fields' => 'names' ) + $both ) );
        $this->assertSame( array( $open => 'Openfolder' ), get_terms( array( 'fields' => 'id=>name' ) + $both ) );
        $this->assertSame( array( $other ), get_terms( array( 'taxonomy' => array( 'category', 'mdl_folder' ), 'include' => array( $other, $secret ), 'hide_empty' => false, 'fields' => 'ids' ) ) );
        $cloud = render_block( array( 'blockName' => 'core/tag-cloud', 'attrs' => array( 'taxonomy' => 'mdl_folder', 'showTagCounts' => true ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
        $this->assertStringNotContainsString( 'Secret', $cloud );

        $this->log_in( 'editor' );
        $this->assertCount( 3, get_terms( $both ) );
    }

    public function test_image_of_a_restricted_document_does_not_name_it() {
        $image = self::factory()->attachment->create_object( 'pic.png', $this->hidden, array( 'post_mime_type' => 'image/png', 'post_title' => 'pic', 'post_name' => 'pic' ) );
        $this->log_in( 'author' );
        $this->assertFalse( current_user_can( 'read_post', $this->hidden ) );
        $this->assertTrue( current_user_can( 'read_post', $this->open ) );
        $this->assertStringNotContainsString( 'secretslug', wp_json_encode( wp_prepare_attachment_for_js( $image ) ) );
        $this->log_in( 'editor' );
        $this->assertTrue( current_user_can( 'read_post', $this->hidden ) );
        $this->assertStringContainsString( 'secretslug', wp_json_encode( wp_prepare_attachment_for_js( $image ) ) );
    }

    public function test_similar_address_still_redirects() {
        // The hidden document's address is the start of the visible one's.
        $visible = $this->make_document( array( 'title' => 'Findme secretslug two' ) );
        $url     = get_permalink( $visible );
        $this->assertSame( $url, apply_filters( 'redirect_canonical', $url, '/' ) );
        $this->assertFalse( apply_filters( 'redirect_canonical', get_permalink( $this->hidden ), '/' ) );
        $this->assertFalse( apply_filters( 'redirect_canonical', get_permalink( $this->hidden ) . 'feed/', '/' ) );
    }

    public function test_other_code_can_still_file_documents_in_restricted_folders() {
        $parent = $this->make_folder( 'Parent', array( 'editor' ) );
        $child  = $this->make_folder( 'Child', array(), $parent );
        $moved  = $this->make_document();
        // As a visitor, like an import started by another service.
        delete_option( 'mdl_folder_children' );
        wp_set_object_terms( $moved, array( $child ), 'mdl_folder' );
        $this->assertFalse( members_document_library_user_can_view( 0, $moved ) );
        $this->assertSame( array( $child ), get_term_children( $parent, 'mdl_folder' ) );
    }

    public function test_existing_restricted_folder_is_not_created_again() {
        // A second folder with the same name would have no roles, so its documents would be public.
        $secret = $this->make_folder( 'Secretfolder', array( 'editor' ) );
        $result = wp_insert_term( 'Secretfolder', 'mdl_folder' );
        $this->assertWPError( $result );
        $this->assertSame( 'term_exists', $result->get_error_code() );
        $this->assertSame( $secret, (int) $result->get_error_data() );
    }

    public function test_lists_keep_visible_terms_named_like_hidden_ones() {
        $this->make_document( array( 'folder' => $this->make_folder( 'Finance', array( 'editor' ) ) ) );
        $tag = self::factory()->term->create( array( 'taxonomy' => 'mdl_tag', 'name' => 'Finance' ) );
        wp_set_object_terms( $this->open, array( $tag ), 'mdl_tag' );
        foreach ( array( 'names' => 'Finance', 'slugs' => get_term( $tag )->slug, 'ids' => $tag ) as $fields => $expected ) {
            $args = array( 'taxonomy' => array( 'mdl_folder', 'mdl_tag' ), 'hide_empty' => false, 'fields' => $fields );
            $this->assertSame( array( $expected ), get_terms( $args ), $fields );
        }
    }

    public function test_image_page_does_not_link_to_a_restricted_document() {
        $image = self::factory()->attachment->create_object( 'pic.png', $this->hidden, array( 'post_mime_type' => 'image/png', 'post_title' => 'pic' ) );
        foreach ( array( '' => false, 'editor' => true ) as $role => $expected ) {
            $role ? $this->log_in( $role ) : wp_set_current_user( 0 );
            $GLOBALS['post'] = get_post( $image );
            $this->go_to( "/?attachment_id=$image" );
            $GLOBALS['post'] = get_post( $image );
            $links = get_previous_post_link() . get_adjacent_post_rel_link();
            $this->assertSame( $expected, str_contains( $links, 'secretslug' ) );
        }
    }

    public function test_folder_links_do_not_reveal_slugs() {
        $secret = $this->make_folder( 'Secretfolder', array( 'editor' ) );
        $this->assertSame( home_url( '/' ), get_term_link( $secret, 'mdl_folder' ) );
    }

    public function test_folder_tree_list_keeps_its_ids() {
        $parent = $this->make_folder( 'Parent' );
        $child  = $this->make_folder( 'Child', array(), $parent );
        $tree   = get_terms( array( 'taxonomy' => 'mdl_folder', 'hide_empty' => false, 'fields' => 'id=>parent' ) );
        ksort( $tree );
        $this->assertSame( array( $parent => 0, $child => $parent ), $tree );
    }

    public function test_blocks_cannot_read_folder_details_by_id() {
        $read = fn( $type ) => apply_filters( 'block_bindings_source_value', 'Secret', 'core/term-data', array( 'field' => 'name' ), (object) array( 'attributes' => array( 'type' => $type ) ), 'url' );
        $this->assertNull( $read( 'mdl_folder' ) );
        $this->assertNull( $read( 'mdl_tag' ) );
        $this->assertSame( 'Secret', $read( 'category' ) );

        // Blocks other than navigation links get the taxonomy from a block around them.
        $read = fn( $taxonomy ) => apply_filters( 'block_bindings_source_value', 'Secret', 'core/term-data', array( 'field' => 'description' ), (object) array( 'attributes' => array(), 'context' => array( 'termId' => 1, 'taxonomy' => $taxonomy ) ), 'content' );
        $this->assertNull( $read( 'mdl_folder' ) );
        $this->assertNull( $read( 'mdl_tag' ) );
        $this->assertSame( 'Secret', $read( 'category' ) );
    }

    public function test_description_block_needs_access_to_the_folder() {
        $type = WP_Block_Type_Registry::get_instance()->get_registered( 'core/term-description' );
        if ( ! in_array( 'termId', (array) $type->uses_context, true ) ) {
            $this->markTestSkipped( 'In this version of WordPress, the block shows only the term of the current page.' );
        }

        $folder = $this->make_folder( 'Board', array( 'editor' ) );
        wp_update_term( $folder, 'mdl_folder', array( 'description' => 'Secrettext' ) );
        $this->make_document( array( 'folder' => $folder, 'roles' => array( 'contributor' ) ) );
        $render = static function () use ( $folder ) {
            $parsed = parse_blocks( '<!-- wp:term-description /-->' )[0];
            return ( new WP_Block( $parsed, array( 'termId' => $folder, 'taxonomy' => 'mdl_folder' ) ) )->render();
        };

        $this->assertSame( '', $render() );
        $this->log_in( 'contributor' );
        $this->assertSame( '', $render() );
        $this->log_in( 'editor' );
        $this->assertStringContainsString( 'Secrettext', $render() );
    }

    public function test_image_page_keeps_its_next_link() {
        // Only the previous link names the document. The next one goes to another image.
        $image           = self::factory()->attachment->create_object( 'pic.png', $this->hidden, array( 'post_mime_type' => 'image/png', 'post_title' => 'pic' ) );
        $GLOBALS['post'] = get_post( $image );
        $this->assertSame( '', apply_filters( 'previous_post_link', 'link' ) );
        $this->assertSame( 'link', apply_filters( 'next_post_link', 'link' ) );
    }
}
