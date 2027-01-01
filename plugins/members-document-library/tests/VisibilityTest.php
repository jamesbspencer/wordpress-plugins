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
}
