<?php
require_once __DIR__ . '/helpers.php';

class LibraryTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers;

    public function tear_down() {
        $_GET = array();
        parent::tear_down();
    }

    private function ids( $args = array() ) {
        return wp_list_pluck( members_document_library_query( $args )->posts, 'ID' );
    }

    private function rest( $params = array() ) {
        $request = new WP_REST_Request( 'GET', '/members-document-library/v1/documents' );
        $request->set_query_params( $params );
        return rest_do_request( $request );
    }

    private function make_tag( $name ) {
        return self::factory()->term->create( array( 'taxonomy' => 'mdl_tag', 'name' => $name ) );
    }

    public function test_search() {
        $title = $this->make_document( array( 'title' => 'Annual budget' ) );
        $text  = $this->make_document( array( 'title' => 'Plan', 'content' => 'The annual budget in detail' ) );
        $file  = $this->make_document( array( 'title' => 'Sheet', 'name' => 'budget_2027.xlsx' ) );
        $other = $this->make_document( array( 'title' => '100% done' ) );

        $this->assertSameSets( array( $title, $text, $file ), $this->ids( array( 'search' => 'budget' ) ) );
        $this->assertSameSets( array( $title, $text ), $this->ids( array( 'search' => ' BUDGET  annual ' ) ) );
        $this->assertSame( array( $other ), $this->ids( array( 'search' => '%' ) ) );
        $this->assertSame( array(), $this->ids( array( 'search' => "x' OR 1=1" ) ) );
        $this->assertCount( 4, $this->ids( array( 'search' => '  ' ) ) );
    }

    public function test_folder_includes_subfolders() {
        $parent = $this->make_folder( 'Parent' );
        $child  = $this->make_folder( 'Child', array(), $parent );
        $a      = $this->make_document( array( 'folder' => $parent ) );
        $b      = $this->make_document( array( 'folder' => $child ) );
        $this->make_document();
        $this->assertSameSets( array( $a, $b ), $this->ids( array( 'folder' => $parent ) ) );
        $this->assertSame( array( $b ), $this->ids( array( 'folder' => $child ) ) );
        $this->assertSame( array(), $this->ids( array( 'folder' => 999999 ) ) );
    }

    public function test_tag_filter() {
        $tag = $this->make_tag( 'Finance' );
        $a   = $this->make_document();
        $this->make_document();
        wp_set_object_terms( $a, array( $tag ), 'mdl_tag' );
        $this->assertSame( array( $a ), $this->ids( array( 'tag' => $tag ) ) );
    }

    public function test_sort_by_size_is_numeric() {
        $ten  = $this->make_document( array( 'file_contents' => str_repeat( 'x', 10 ) ) );
        $nine = $this->make_document( array( 'file_contents' => str_repeat( 'x', 9 ) ) );
        $this->assertSame( array( $nine, $ten ), $this->ids( array( 'orderby' => 'size', 'order' => 'asc' ) ) );
        $this->assertSame( array( $ten, $nine ), $this->ids( array( 'orderby' => 'size', 'order' => 'desc' ) ) );
    }

    public function test_pages_are_stable() {
        $all = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $all[] = $this->make_document( array( 'title' => 'Same' ) );
        }
        foreach ( array( 'title', 'date', 'size' ) as $orderby ) {
            $this->assertSame( array_reverse( $all ), $this->ids( array( 'orderby' => $orderby, 'order' => 'desc' ) ) );
            $found = array();
            foreach ( array( 1, 2, 3 ) as $page ) {
                $found = array_merge( $found, $this->ids( array( 'orderby' => $orderby, 'page' => $page, 'per_page' => 2 ) ) );
            }
            $this->assertCount( 5, $found );
            $this->assertSame( $all, $found, $orderby );
        }
    }

    public function test_documents_without_a_file_are_left_out() {
        $this->make_document( array( 'file_contents' => false ) );
        $this->make_document( array( 'status' => 'draft' ) );
        $this->assertSame( array(), $this->ids() );
    }

    public function test_visitor_sees_no_trace() {
        $secret = $this->make_folder( 'Secretfolder', array( 'editor' ) );
        $hidden = $this->make_document( array( 'title' => 'Secretdocument', 'folder' => $secret, 'name' => 'secretfile.pdf' ) );
        wp_set_object_terms( $hidden, array( $this->make_tag( 'Secrettag' ) ), 'mdl_tag' );
        $this->make_document( array( 'title' => 'Opendocument', 'folder' => $this->make_folder( 'Openfolder' ) ) );

        foreach ( array( 'table', 'grid', 'folders' ) as $layout ) {
            wp_set_current_user( 0 );
            $outputs = array(
                members_document_library_render( array( 'layout' => $layout ) ),
                wp_json_encode( $this->rest( array( 'layout' => $layout ) )->get_data() ),
            );
            foreach ( $outputs as $output ) {
                $this->assertStringContainsString( 'Opendocument', $output, $layout );
                $this->assertStringNotContainsStringIgnoringCase( 'secret', $output, $layout );
                $this->assertStringContainsString( '1 document', $output, $layout );
            }
            $this->assertSame( 1, $this->rest( array( 'layout' => $layout ) )->get_data()['total'] );
            $this->assertSame( 0, $this->rest( array( 'layout' => $layout, 'mdl_folder' => $secret ) )->get_data()['total'] );
            $this->assertSame( 0, $this->rest( array( 'layout' => $layout, 'mdl_s' => 'secretfile' ) )->get_data()['total'] );
            $this->assertStringNotContainsStringIgnoringCase( 'secret', members_document_library_render( array( 'layout' => $layout, 'folder' => $secret ) ) );

            $this->log_in( 'editor' );
            $output = members_document_library_render( array( 'layout' => $layout ) );
            foreach ( array( 'Secretdocument', 'Secretfolder', 'Secrettag', '2 documents' ) as $text ) {
                $this->assertStringContainsString( $text, $output, $layout );
            }
        }
    }

    public function test_folders_layout() {
        $parent = $this->make_folder( 'Parentfolder' );
        $child  = $this->make_folder( 'Childfolder', array(), $parent );
        $this->make_folder( 'Emptyfolder' );
        foreach ( array( 'One', 'Two', 'Three' ) as $title ) {
            $this->make_document( array( 'title' => $title, 'folder' => $child ) );
        }
        $this->make_document( array( 'title' => 'Unfiled' ) );

        $html = members_document_library_render( array( 'layout' => 'folders', 'per_page' => 2 ) );
        $this->assertMatchesRegularExpression( '/Parentfolder.*?\(3\).*?Childfolder.*?\(3\)/s', $html );
        $this->assertStringNotContainsString( 'Emptyfolder', $html );
        $this->assertStringContainsString( 'Unfiled', $html );
        // Sorted by title, so Two is the third and is behind the button.
        $this->assertStringContainsString( 'One', $html );
        $this->assertStringNotContainsString( 'Two', $html );
        $this->assertMatchesRegularExpression( '/<button[^>]*name="mdl_folder"[^>]*value="' . $child . '"/', $html );

        $this->assertSame( 3, $this->rest( array( 'layout' => 'folders', 'mdl_folder' => $child ) )->get_data()['total'] );
    }

    public function test_folders_layout_shows_descriptions() {
        $folder = $this->make_folder( 'Minutes' );
        $plain  = $this->make_folder( 'Plain' );
        wp_update_term( $plain, 'mdl_folder', array( 'description' => '' ) );
        wp_update_term( $folder, 'mdl_folder', array( 'description' => "Meeting <strong>minutes</strong> &amp; <a href=\"https://example.com\">notes</a>" ) );
        $this->make_document( array( 'folder' => $folder ) );
        $this->make_document( array( 'folder' => $plain ) );

        $html = members_document_library_render( array( 'layout' => 'folders' ) );
        $this->assertStringContainsString( '<span class="mdl-folder-description">Meeting minutes &amp; notes</span></summary>', $html );
        $this->assertSame( 1, substr_count( $html, 'mdl-folder-description' ) );

        // WordPress cleans descriptions when it saves them, so store this one directly.
        $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, array( 'description' => 'Q & A "x"' ), array( 'term_id' => $folder ) );
        clean_term_cache( $folder, 'mdl_folder' );
        $this->assertStringContainsString( '>Q &amp; A &quot;x&quot;</span>', members_document_library_render( array( 'layout' => 'folders' ) ) );
    }

    public function test_description_needs_access_to_the_folder() {
        $top    = $this->make_folder( 'Topfolder', array( 'editor' ) );
        $folder = $this->make_folder( 'Board', array(), $top );
        wp_update_term( $top, 'mdl_folder', array( 'description' => 'Secrettop' ) );
        wp_update_term( $folder, 'mdl_folder', array( 'description' => 'Secretboard' ) );
        $this->make_document( array( 'title' => 'Shared', 'folder' => $folder, 'roles' => array( 'author' ) ) );
        $this->make_document( array( 'title' => 'Internal', 'folder' => $folder ) );
        $own = $this->make_folder( 'Authors', array( 'author' ), $top );
        wp_update_term( $own, 'mdl_folder', array( 'description' => 'For authors' ) );
        $this->make_document( array( 'title' => 'Draft guide', 'folder' => $own ) );

        // The document's own roles show an author the folder's name, but not what it says.
        $this->log_in( 'author' );
        $html = members_document_library_render( array( 'layout' => 'folders' ) );
        $this->assertStringContainsString( 'Board', $html );
        $this->assertStringContainsString( 'Shared', $html );
        $this->assertStringContainsString( 'For authors', $html );
        $this->assertStringNotContainsString( 'Secret', $html );
        $html = $this->rest( array( 'layout' => 'folders' ) )->get_data()['html'];
        $this->assertStringContainsString( 'For authors', $html );
        $this->assertStringNotContainsString( 'Secret', $html );

        foreach ( array( 'editor', 'administrator' ) as $role ) {
            $this->log_in( $role );
            $html = members_document_library_render( array( 'layout' => 'folders' ) );
            $this->assertStringContainsString( 'Secrettop', $html, $role );
            $this->assertStringContainsString( 'Secretboard', $html, $role );
        }
    }

    public function test_starting_folder_is_a_limit() {
        $root    = $this->make_folder( 'Root' );
        $inside  = $this->make_folder( 'Inside', array(), $root );
        $outside = $this->make_folder( 'Outside' );
        $this->make_document( array( 'title' => 'Indoc', 'folder' => $inside ) );
        $this->make_document( array( 'title' => 'Outdoc', 'folder' => $outside ) );

        $total = fn( $params ) => $this->rest( $params )->get_data()['total'];
        $this->assertSame( 1, $total( array( 'folder' => $root ) ) );
        $this->assertSame( 1, $total( array( 'folder' => 'root' ) ) );
        $this->assertSame( 1, $total( array( 'folder' => $root, 'mdl_folder' => $inside ) ) );
        $this->assertSame( 0, $total( array( 'folder' => $root, 'mdl_folder' => $outside ) ) );
        $this->assertSame( 0, $total( array( 'folder' => 'no-such-folder' ) ) );
        $this->assertStringNotContainsString( 'Outside', members_document_library_render( array( 'folder' => $root ) ) );
    }

    public function test_invalid_values() {
        $options = members_document_library_options( array( 'layout' => 'x', 'per_page' => 5000 ) );
        $this->assertSame( 'table', $options['layout'] );
        $this->assertSame( 100, $options['per_page'] );
        $this->assertSame( 1, members_document_library_options( array( 'per_page' => -4 ) )['per_page'] );

        $b = $this->make_document( array( 'title' => 'B' ) );
        $a = $this->make_document( array( 'title' => 'A' ) );
        $this->assertSame( array( $a, $b ), $this->ids( array( 'orderby' => 'rand' ) ) );
        $response = $this->rest( array( 'mdl_s' => array( 'x' ), 'mdl_page' => 'x', 'mdl_sort' => 'x', 'per_page' => 'x' ) );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 2, $response->get_data()['total'] );
    }

    public function test_page_request_applies_to_its_own_library() {
        $this->make_document( array( 'title' => 'Alpha' ) );
        $this->make_document( array( 'title' => 'Beta' ) );
        $key  = members_document_library_options( array( 'per_page' => 5 ) )['key'];
        $_GET = array( 'mdl_lib' => $key, 'mdl_s' => 'alpha' );
        $this->assertStringNotContainsString( 'Beta', members_document_library_render( array( 'per_page' => 5 ) ) );
        $this->assertStringContainsString( 'Beta', members_document_library_render( array( 'per_page' => 6 ) ) );
    }

    public function test_output_is_escaped() {
        $this->log_in( 'administrator' );
        $folder = $this->make_folder( 'A&B "quoted"' );
        $this->make_document( array( 'title' => 'x', 'folder' => $folder ) );
        $id = $this->make_document( array( 'folder' => $folder, 'name' => '<script>alert(2)</script>.pdf' ) );
        $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => '<script>alert(1)</script>' ), array( 'ID' => $id ) );
        clean_post_cache( $id );
        $_GET = array( 'mdl_lib' => members_document_library_options( array() )['key'], 'mdl_s' => '" onfocus="x' );
        $html = members_document_library_render( array() );
        $this->assertStringContainsString( 'value="&quot; onfocus=&quot;x"', $html );
        $_GET = array();
        foreach ( array( 'table', 'grid', 'folders' ) as $layout ) {
            $html .= members_document_library_render( array( 'layout' => $layout ) );
        }
        $this->assertStringNotContainsString( '<script>alert', $html );
        $this->assertStringContainsString( '&lt;script&gt;alert(1)', $html );
    }

    public function test_shortcode_and_block() {
        $this->make_document( array( 'title' => 'Shown' ) );
        $this->assertStringContainsString( 'Shown', do_shortcode( '[members_document_library layout="grid"]' ) );
        $this->assertStringContainsString( 'mdl-grid', do_shortcode( '[members_document_library layout="grid"]' ) );
        $block = do_blocks( '<!-- wp:members-document-library/library {"layout":"grid","per_page":5} /-->' );
        $this->assertStringContainsString( 'Shown', $block );
        $this->assertStringContainsString( 'mdl-grid', $block );
    }

    public function test_rest_response_is_not_cached() {
        $this->assertStringContainsString( 'no-store', $this->rest()->get_headers()['Cache-Control'] );
    }

    public function test_document_page() {
        $id = $this->make_document( array( 'content' => 'About this file' ) );
        $this->go_to( get_permalink( $id ) );
        the_post();
        $html = apply_filters( 'the_content', get_the_content() );
        $this->assertStringContainsString( 'About this file', $html );
        $this->assertStringContainsString( esc_url( members_document_library_file_url( $id ) ), $html );
        $this->assertStringNotContainsString( 'Download', get_the_excerpt() );

        $this->go_to( '/?feed=rss2&post_type=mdl_document' );
        the_post();
        $this->assertStringNotContainsString( 'document_file', apply_filters( 'the_content', get_the_content() ) );

        wp_update_post( array( 'ID' => $id, 'post_password' => 'secret' ) );
        $this->go_to( get_permalink( $id ) );
        the_post();
        $this->assertStringNotContainsString( 'document_file', apply_filters( 'the_content', get_the_content() ) );
        $this->assertStringNotContainsString( 'document_file', members_document_library_render( array() ) );
    }

    public function test_search_does_not_reveal_password_protected_text() {
        $id = $this->make_document( array( 'title' => 'Locked', 'content' => 'hiddenword' ) );
        wp_update_post( array( 'ID' => $id, 'post_password' => 'secret' ) );
        $this->assertSame( array(), $this->ids( array( 'search' => 'hiddenword' ) ) );
        $this->assertSame( array( $id ), $this->ids( array( 'search' => 'locked' ) ) );
    }

    public function test_folders_layout_pages_inside_its_starting_folder() {
        $root = $this->make_folder( 'Root' );
        foreach ( array( 'Aone', 'Btwo', 'Cthree' ) as $title ) {
            $this->make_document( array( 'title' => $title, 'folder' => $root ) );
        }
        $html = $this->rest( array( 'layout' => 'folders', 'folder' => $root, 'per_page' => 2, 'mdl_page' => 2 ) )->get_data()['html'];
        $this->assertStringContainsString( 'Cthree', $html );
        $this->assertStringNotContainsString( 'Aone', $html );
    }

    public function test_page_past_the_end_shows_the_first() {
        $this->make_document( array( 'title' => 'Only' ) );
        $data = $this->rest( array( 'mdl_page' => 9 ) )->get_data();
        $this->assertSame( 1, $data['total'] );
        $this->assertStringContainsString( 'Only', $data['html'] );
    }

    public function test_folder_slug_can_be_a_number() {
        $folder = self::factory()->term->create( array( 'taxonomy' => 'mdl_folder', 'name' => '20260', 'slug' => '20260' ) );
        $this->make_document( array( 'folder' => $folder ) );
        $this->assertSame( $folder, members_document_library_options( array( 'folder' => '20260' ) )['root'] );
    }

    public function test_block_offers_no_restricted_folder_names() {
        $this->make_document( array( 'folder' => $this->make_folder( 'Secretfolder', array( 'author' ) ) ) );
        $this->make_document( array( 'folder' => $this->make_folder( 'Openfolder' ) ) );
        $handle = generate_block_asset_handle( 'members-document-library/library', 'editorScript' );
        foreach ( array( 'editor' => false, 'administrator' => true ) as $role => $expected ) {
            $this->log_in( $role );
            wp_scripts()->registered[ $handle ]->extra['before'] = array();
            members_document_library_block_folders();
            $script = implode( '', array_filter( wp_scripts()->registered[ $handle ]->extra['before'] ) );
            $this->assertStringContainsString( 'Openfolder', $script );
            $this->assertSame( $expected, str_contains( $script, 'Secretfolder' ), $role );
        }
    }
}
