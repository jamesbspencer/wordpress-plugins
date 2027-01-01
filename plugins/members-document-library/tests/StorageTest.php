<?php
require_once __DIR__ . '/helpers.php';

class StorageTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers {
        set_up as helpers_set_up;
    }

    private $document_id;

    public function set_up() {
        $this->helpers_set_up();
        add_filter( 'members_document_library_is_upload', '__return_true' );
        $this->document_id = $this->make_document( array( 'file_contents' => false ) );
        $this->empty_dir();
    }

    public function tear_down() {
        $this->empty_dir();
        parent::tear_down();
    }

    private function files() {
        $files = glob( members_document_library_dir() . '/*' );
        return array_values( array_diff( array_map( 'basename', $files ? $files : array() ), array( 'index.php' ) ) );
    }

    private function empty_dir() {
        foreach ( $this->files() as $file ) {
            unlink( members_document_library_dir() . '/' . $file );
        }
    }

    private function upload( $name, $contents, $error = UPLOAD_ERR_OK ) {
        $tmp = wp_tempnam( 'mdl' );
        file_put_contents( $tmp, $contents );
        return array( 'name' => $name, 'tmp_name' => $tmp, 'size' => strlen( $contents ), 'error' => $error, 'type' => 'anything' );
    }

    private function pdf( $extra = '' ) {
        return "%PDF-1.4\n%$extra\n%%EOF\n";
    }

    private function store( $file ) {
        return members_document_library_store_file( $this->document_id, $file );
    }

    public function test_store() {
        $this->assertTrue( $this->store( $this->upload( 'Board minutes.pdf', $this->pdf() ) ) );
        $stored = get_post_meta( $this->document_id, '_mdl_file', true );
        $this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $stored );
        $this->assertSame( array( $stored ), $this->files() );
        $this->assertSame( 'Board minutes.pdf', get_post_meta( $this->document_id, '_mdl_name', true ) );
        $this->assertSame( 'application/pdf', get_post_meta( $this->document_id, '_mdl_type', true ) );
        $this->assertSame( strlen( $this->pdf() ), (int) get_post_meta( $this->document_id, '_mdl_size', true ) );
        $this->assertSame( $this->pdf(), file_get_contents( members_document_library_file_path( $this->document_id ) ) );
    }

    public function test_rejects_disallowed_type() {
        $php = '<?php echo 1; ?>' . str_repeat( ' ', 50 );
        $this->assertWPError( $this->store( $this->upload( 'evil.php', $php ) ) );
        $this->assertWPError( $this->store( $this->upload( 'x.pdf', $php ) ) );
        $this->assertSame( array(), $this->files() );
        $this->assertNull( members_document_library_file_path( $this->document_id ) );
    }

    public function test_rejects_a_file_that_was_not_uploaded() {
        remove_all_filters( 'members_document_library_is_upload' );
        $this->assertWPError( $this->store( $this->upload( 'a.pdf', $this->pdf() ) ) );
        $this->assertSame( array(), $this->files() );
    }

    public function test_failed_replacement_keeps_old_file() {
        $this->store( $this->upload( 'old.pdf', $this->pdf( 'old' ) ) );
        $before = get_post_meta( $this->document_id );

        $error = $this->store( $this->upload( 'new.pdf', '', UPLOAD_ERR_INI_SIZE ) );
        $this->assertWPError( $error );
        $this->assertStringContainsString( size_format( members_document_library_max_size(), 1 ), $error->get_error_message() );
        $this->assertWPError( $this->store( $this->upload( 'new.pdf', '' ) ) );

        $this->assertSame( $before, get_post_meta( $this->document_id ) );
        $this->assertSame( $this->pdf( 'old' ), file_get_contents( members_document_library_file_path( $this->document_id ) ) );
    }

    public function test_replacement_deletes_old_file() {
        $this->store( $this->upload( 'old.pdf', $this->pdf( 'old' ) ) );
        $this->store( $this->upload( 'new.pdf', $this->pdf( 'new' ) ) );
        $this->assertSame( array( get_post_meta( $this->document_id, '_mdl_file', true ) ), $this->files() );
        $this->assertSame( $this->pdf( 'new' ), file_get_contents( members_document_library_file_path( $this->document_id ) ) );
    }

    public function test_trash_keeps_file() {
        $this->store( $this->upload( 'a.pdf', $this->pdf() ) );
        wp_trash_post( $this->document_id );
        $this->assertCount( 1, $this->files() );
    }

    public function test_permanent_delete_removes_file() {
        $this->store( $this->upload( 'a.pdf', $this->pdf() ) );
        wp_delete_post( $this->document_id, true );
        $this->assertSame( array(), $this->files() );
    }

    public function test_path_rejects_traversal() {
        update_post_meta( $this->document_id, '_mdl_file', '../../wp-config.php' );
        $this->assertNull( members_document_library_file_path( $this->document_id ) );
        update_post_meta( $this->document_id, '_mdl_file', str_repeat( 'a', 32 ) );
        $this->assertNull( members_document_library_file_path( $this->document_id ) );
    }

    public function test_dir() {
        $this->assertSame( wp_upload_dir()['basedir'] . '/members-document-library', members_document_library_dir() );
        $expected = '/var/private' . ( is_multisite() ? '/site-1' : '' );
        $this->assertSame( $expected, members_document_library_dir( '/var/private/' ) );
    }

    public function test_dir_is_blocked() {
        $this->assertTrue( members_document_library_prepare_dir() );
        $this->assertStringContainsString( 'Require all denied', file_get_contents( members_document_library_dir() . '/.htaccess' ) );
        $this->assertFileExists( members_document_library_dir() . '/index.php' );
    }

    public function test_public_url() {
        $this->assertNull( members_document_library_public_url( '/var/private' ) );
        $this->assertSame(
            wp_upload_dir()['baseurl'] . '/members-document-library',
            members_document_library_public_url( members_document_library_dir() )
        );
        $this->assertSame( site_url( '/files' ), members_document_library_public_url( ABSPATH . 'files' ) );

        // WordPress can be in a subfolder of the public web folder.
        $_SERVER['DOCUMENT_ROOT'] = dirname( ABSPATH );
        $this->assertSame( 'http://example.org/private', members_document_library_public_url( dirname( ABSPATH ) . '/private' ) );
        unset( $_SERVER['DOCUMENT_ROOT'] );
        $this->assertNull( members_document_library_public_url( dirname( ABSPATH ) . '/private' ) );
    }

    public function test_exposure() {
        $answer  = null;
        $request = null;
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$answer, &$request ) {
            $request = array( $url, $args['redirection'] );
            return $answer( $url );
        }, 10, 3 );
        $respond = function ( $code, $body ) {
            return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
        };

        $answer = function ( $url ) use ( $respond ) {
            return $respond( 200, file_get_contents( members_document_library_dir() . '/' . basename( $url ) ) );
        };
        $this->assertSame( 'exposed', members_document_library_check_exposure() );
        $this->assertStringStartsWith( wp_upload_dir()['baseurl'] . '/members-document-library/', $request[0] );
        $this->assertStringEndsWith( '.pdf', $request[0] );
        $this->assertSame( 0, $request[1] );

        $answer = fn() => $respond( 404, '' );
        $this->assertSame( 'protected', members_document_library_check_exposure() );
        $answer = fn() => $respond( 200, 'A friendly error page' );
        $this->assertSame( 'protected', members_document_library_check_exposure() );
        // A redirect, a login prompt or a broken server says nothing about the file itself.
        foreach ( array( 301, 401, 500 ) as $code ) {
            $answer = fn() => $respond( $code, '' );
            $this->assertSame( 'unknown', members_document_library_check_exposure(), $code );
        }
        $answer = fn() => new WP_Error( 'http', 'No connection' );
        $this->assertSame( 'unknown', members_document_library_check_exposure() );

        $this->assertSame( array(), $this->files() );
    }

    public function test_failed_save_keeps_old_file() {
        $this->store( $this->upload( 'old.pdf', $this->pdf( 'old' ) ) );
        add_filter( 'update_post_metadata', fn( $check, $id, $key ) => '_mdl_file' === $key ? false : $check, 10, 3 );
        $this->assertWPError( $this->store( $this->upload( 'new.pdf', $this->pdf( 'new' ) ) ) );
        $this->assertSame( $this->pdf( 'old' ), file_get_contents( members_document_library_file_path( $this->document_id ) ) );
        $this->assertSame( 'old.pdf', get_post_meta( $this->document_id, '_mdl_name', true ) );
        $this->assertCount( 1, $this->files() );
    }

    public function test_name_is_kept() {
        foreach ( array( '50%de-rabais "x".pdf', "caf\u{e9} \\ a.pdf" ) as $name ) {
            $this->store( $this->upload( $name, $this->pdf() ) );
            $this->assertSame( trim( wp_basename( $name ) ), get_post_meta( $this->document_id, '_mdl_name', true ) );
        }
    }

    public function test_copied_document_does_not_lose_its_file() {
        // Plugins that duplicate posts copy the stored name too.
        $this->store( $this->upload( 'a.pdf', $this->pdf() ) );
        $copy = $this->make_document( array( 'file_contents' => false ) );
        update_post_meta( $copy, '_mdl_file', get_post_meta( $this->document_id, '_mdl_file', true ) );
        wp_delete_post( $copy, true );
        $this->assertNotNull( members_document_library_file_path( $this->document_id ) );
        wp_delete_post( $this->document_id, true );
        $this->assertSame( array(), $this->files() );
    }

    public function test_name_with_angle_brackets_is_accepted() {
        $this->assertTrue( $this->store( $this->upload( 'plan <3.pdf', $this->pdf() ) ) );
        $this->assertSame( 'plan _3.pdf', get_post_meta( $this->document_id, '_mdl_name', true ) );
    }
}
