<?php
require_once __DIR__ . '/helpers.php';

class DownloadTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers;

    private function respond( $document_id, $inline = false ) {
        return members_document_library_file_response( $document_id, $inline );
    }

    public function test_url() {
        $this->assertSame( home_url( '/?document_file=7' ), members_document_library_file_url( 7 ) );
        $this->assertSame( home_url( '/?document_file=7&inline=1' ), members_document_library_file_url( 7, true ) );
    }

    public function test_denied() {
        $password = $this->make_document();
        wp_update_post( array( 'ID' => $password, 'post_password' => 'secret' ) );
        $missing = $this->make_document();
        unlink( members_document_library_file_path( $missing ) );
        $trashed = $this->make_document();
        wp_trash_post( $trashed );
        $other_type = self::factory()->post->create();
        update_post_meta( $other_type, '_mdl_file', get_post_meta( $this->make_document(), '_mdl_file', true ) );

        $denied = array(
            'restricted' => $this->make_document( array( 'roles' => array( 'editor' ) ) ),
            'draft'      => $this->make_document( array( 'status' => 'draft' ) ),
            'private'    => $this->make_document( array( 'status' => 'private' ) ),
            'trashed'    => $trashed,
            'password'   => $password,
            'other type' => $other_type,
            'unknown'    => 999999,
            'missing'    => $missing,
            'no file'    => $this->make_document( array( 'file_contents' => false ) ),
        );
        foreach ( $denied as $reason => $document_id ) {
            $this->assertNull( $this->respond( $document_id ), $reason );
            $this->assertNull( $this->respond( $document_id, true ), $reason );
        }
    }

    public function test_allowed() {
        $document_id = $this->make_document( array( 'roles' => array( 'editor' ), 'name' => 'Minutes.pdf' ) );
        $this->log_in( 'editor' );
        $response = $this->respond( $document_id );
        $this->assertSame( members_document_library_file_path( $document_id ), $response['path'] );
        $headers = $response['headers'];
        $this->assertStringStartsWith( 'attachment; filename="Minutes.pdf"', $headers['Content-Disposition'] );
        $this->assertSame( 'application/pdf', $headers['Content-Type'] );
        $this->assertSame( strlen( 'contents' ), (int) $headers['Content-Length'] );
        $this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
        $this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
        $this->assertStringContainsString( 'private', $headers['Cache-Control'] );
    }

    public function test_managers_can_open_drafts() {
        $document_id = $this->make_document( array( 'status' => 'draft' ) );
        $this->log_in( 'editor' );
        $this->assertNull( $this->respond( $document_id ) );
        $this->log_in( 'administrator' );
        $this->assertNotNull( $this->respond( $document_id ) );
    }

    public function test_inline() {
        $types = array(
            'application/pdf' => 'inline',
            'image/png'       => 'inline',
            'image/svg+xml'   => 'attachment',
            'text/html'       => 'attachment',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'attachment',
        );
        foreach ( $types as $type => $expected ) {
            $document_id = $this->make_document( array( 'type' => $type ) );
            $this->assertSame( 'inline' === $expected, members_document_library_can_preview( $document_id ), $type );
            $this->assertStringStartsWith( $expected, $this->respond( $document_id, true )['headers']['Content-Disposition'], $type );
            $this->assertStringStartsWith( 'attachment', $this->respond( $document_id )['headers']['Content-Disposition'], $type );
        }
    }

    public function test_filename_is_safe() {
        $document_id = $this->make_document( array( 'name' => "caf\u{e9} \"x\"\r\nSet-Cookie: a.pdf" ) );
        $header      = $this->respond( $document_id )['headers']['Content-Disposition'];
        $this->assertDoesNotMatchRegularExpression( '/[\r\n]/', $header );
        $this->assertMatchesRegularExpression( '/\Aattachment; filename="[\x20-\x21\x23-\x7e]+"; filename\*=UTF-8\'\'[A-Za-z0-9%._~-]+\z/', $header );
        $this->assertStringContainsString( 'caf%C3%A9', $header );
    }

    public function test_count() {
        $document_id = $this->make_document();
        members_document_library_count_download( $document_id );
        members_document_library_count_download( $document_id );
        $this->assertSame( 2, (int) get_post_meta( $document_id, '_mdl_downloads', true ) );
    }

    public function test_denied_request_is_a_404() {
        $document_id = $this->make_document( array( 'roles' => array( 'editor' ) ) );
        $this->go_to( members_document_library_file_url( $document_id ) );
        members_document_library_handle_download();
        $this->assertTrue( is_404() );

        $this->go_to( '/' );
        members_document_library_handle_download();
        $this->assertFalse( is_404() );
    }

    public function test_only_full_downloads_count() {
        $document_id = $this->make_document();
        $counts      = fn( $method, $inline ) => members_document_library_is_counted( $method, $this->respond( $document_id, $inline ) );
        $this->assertTrue( $counts( 'GET', false ) );
        $this->assertFalse( $counts( 'GET', true ) );
        $this->assertFalse( $counts( 'HEAD', false ) );
    }
}
