<?php
require_once __DIR__ . '/helpers.php';

class AjaxTest extends WP_Ajax_UnitTestCase {
    use Members_Document_Library_Helpers;

    private function upload( $nonce ) {
        add_filter( 'members_document_library_is_upload', '__return_true' );
        $tmp = wp_tempnam( 'mdl' );
        file_put_contents( $tmp, "%PDF-1.4\n%%EOF\n" );
        $_POST    = array( 'nonce' => $nonce, 'folder' => '0' );
        $_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test sets it.
        $_FILES   = array( 'file' => array( 'name' => 'a.pdf', 'tmp_name' => $tmp, 'size' => 15, 'error' => 0, 'type' => '' ) );

        $this->_last_response = '';
        try {
            $this->_handleAjax( 'members_document_library_upload' );
        } catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
            unset( $e );
        }
        $_FILES = array();
        return array( json_decode( $this->_last_response, true )['success'] ?? null, (int) wp_count_posts( 'mdl_document' )->publish );
    }

    public function test_only_managers_with_a_valid_request_can_upload() {
        $this->log_in( 'editor' );
        $this->assertSame( array( false, 0 ), $this->upload( wp_create_nonce( 'members_document_library_upload' ) ) );
        $this->log_in( 'administrator' );
        $this->assertSame( array( null, 0 ), $this->upload( 'wrong' ) );
        $this->assertSame( array( true, 1 ), $this->upload( wp_create_nonce( 'members_document_library_upload' ) ) );
    }
}
