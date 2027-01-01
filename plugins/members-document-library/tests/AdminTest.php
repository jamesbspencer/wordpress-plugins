<?php
require_once __DIR__ . '/helpers.php';

class AdminTest extends WP_UnitTestCase {
    use Members_Document_Library_Helpers {
        set_up as helpers_set_up;
    }

    public function set_up() {
        $this->helpers_set_up();
        add_filter( 'members_document_library_is_upload', '__return_true' );
    }

    public function tear_down() {
        $_POST  = array();
        $_FILES = array();
        parent::tear_down();
    }

    private function upload( $name, $contents = "%PDF-1.4\n%%EOF\n" ) {
        $tmp = wp_tempnam( 'mdl' );
        file_put_contents( $tmp, $contents );
        return array( 'name' => $name, 'tmp_name' => $tmp, 'size' => strlen( $contents ), 'error' => UPLOAD_ERR_OK, 'type' => '' );
    }

    public function test_folder_roles_save() {
        $folder = $this->make_folder( 'Staff', array( 'author' ) );

        $save = function ( $nonce ) use ( $folder ) {
            $_POST = array( 'members_document_library_roles_nonce' => $nonce, 'mdl_roles' => array( 'editor', 'made_up', 'subscriber' ) );
            wp_update_term( $folder, 'mdl_folder', array( 'description' => wp_generate_password() ) );
            return get_term_meta( $folder, '_mdl_roles', true );
        };

        $this->log_in( 'administrator' );
        $this->assertSame( array( 'author' ), $save( 'wrong' ) );
        $this->log_in( 'editor' );
        $this->assertSame( array( 'author' ), $save( wp_create_nonce( 'members_document_library_roles' ) ) );
        $this->log_in( 'administrator' );
        $this->assertSame( array( 'editor', 'subscriber' ), $save( wp_create_nonce( 'members_document_library_roles' ) ) );

        // Unticking every box makes the folder follow its parent again.
        $_POST = array( 'members_document_library_roles_nonce' => wp_create_nonce( 'members_document_library_roles' ) );
        wp_update_term( $folder, 'mdl_folder', array( 'description' => 'x' ) );
        $this->assertSame( array(), members_document_library_folder_roles( $folder ) );

        // A change made by other code, without the form, keeps the roles.
        update_term_meta( $folder, '_mdl_roles', array( 'editor' ) );
        $_POST = array();
        wp_update_term( $folder, 'mdl_folder', array( 'description' => 'y' ) );
        $this->assertSame( array( 'editor' ), members_document_library_folder_roles( $folder ) );
    }

    public function test_deleted_role_stays_when_a_folder_is_saved() {
        $folder = $this->make_folder( 'Staff', array( 'gone' ) );
        $this->log_in( 'administrator' );
        $_POST = array(
            'members_document_library_roles_nonce' => wp_create_nonce( 'members_document_library_roles' ),
            'mdl_roles'                            => array( 'gone' ),
        );
        wp_update_term( $folder, 'mdl_folder', array( 'description' => 'x' ) );
        $this->assertSame( array( 'gone' ), members_document_library_folder_roles( $folder ) );
    }

    public function test_document_is_in_one_folder() {
        $a = $this->make_folder( 'A' );
        $b = $this->make_folder( 'B' );
        $document_id = $this->make_document( array( 'folder' => $a ) );
        $folders     = fn() => wp_get_object_terms( $document_id, 'mdl_folder', array( 'fields' => 'ids' ) );
        $save        = function ( $folder, $nonce ) use ( $document_id ) {
            $_POST = array( 'members_document_library_document_nonce' => $nonce, 'mdl_folder' => (string) $folder );
            wp_update_post( array( 'ID' => $document_id, 'post_title' => 'Changed' ) );
        };

        $this->log_in( 'administrator' );
        $save( $b, 'wrong' );
        $this->assertSame( array( $a ), $folders() );
        $save( $b, wp_create_nonce( 'members_document_library_document_' . $document_id ) );
        $this->assertSame( array( $b ), $folders() );
        $save( 0, wp_create_nonce( 'members_document_library_document_' . $document_id ) );
        $this->assertSame( array(), $folders() );
    }

    public function test_file_saves_with_the_document() {
        $document_id = $this->make_document( array( 'name' => 'old.pdf' ) );
        $this->log_in( 'administrator' );
        $save = function ( $file ) use ( $document_id ) {
            $_POST  = array( 'members_document_library_document_nonce' => wp_create_nonce( 'members_document_library_document_' . $document_id ) );
            $_FILES = array( 'mdl_file' => $file );
            wp_update_post( array( 'ID' => $document_id, 'post_title' => 'Changed' ) );
            return get_post_meta( $document_id, '_mdl_name', true );
        };
        $none = array( 'name' => '', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE, 'type' => '' );

        $this->assertSame( 'old.pdf', $save( $none ) );
        $this->assertStringNotContainsString( 'notice-error', get_echo( 'members_document_library_notices' ) );

        $this->assertSame( 'old.pdf', $save( array( 'error' => UPLOAD_ERR_INI_SIZE, 'name' => 'big.pdf' ) + $none ) );
        $notice = get_echo( 'members_document_library_notices' );
        $this->assertStringContainsString( 'notice-error', $notice );
        $this->assertStringContainsString( 'too large', $notice );
        $this->assertStringNotContainsString( 'too large', get_echo( 'members_document_library_notices' ) );

        $this->assertSame( 'new.pdf', $save( $this->upload( 'new.pdf' ) ) );
    }

    public function test_create_from_upload() {
        $this->log_in( 'administrator' );
        $folder      = $this->make_folder( 'Board' );
        $document_id = members_document_library_create_from_upload( $this->upload( 'board-minutes_march.pdf' ), $folder );
        $this->assertIsInt( $document_id );
        $this->assertSame( 'board minutes march', get_the_title( $document_id ) );
        $this->assertSame( 'publish', get_post_status( $document_id ) );
        $this->assertSame( array( $folder ), wp_get_object_terms( $document_id, 'mdl_folder', array( 'fields' => 'ids' ) ) );
        $this->assertNotNull( members_document_library_file_path( $document_id ) );

        $before = array_sum( (array) wp_count_posts( 'mdl_document' ) );
        $this->assertWPError( members_document_library_create_from_upload( $this->upload( 'evil.php', '<?php' ), $folder ) );
        $this->assertWPError( members_document_library_create_from_upload( $this->upload( 'a.pdf' ), 999999 ) );
        $this->assertSame( $before, array_sum( (array) wp_count_posts( 'mdl_document' ) ) );
    }

    public function test_new_document_is_never_public_before_it_is_in_its_folder() {
        $this->log_in( 'administrator' );
        $folder = $this->make_folder( 'Staff', array( 'editor' ) );
        $seen   = array();
        add_action( 'transition_post_status', function ( $new, $old, $post ) use ( &$seen ) {
            if ( 'publish' === $new && 'mdl_document' === $post->post_type ) {
                $seen[] = members_document_library_user_can_view( 0, $post->ID );
            }
        }, 10, 3 );
        members_document_library_create_from_upload( $this->upload( 'a.pdf' ), $folder );
        $this->assertSame( array( false ), $seen );
    }

    public function test_site_health() {
        $expected = array( 'protected' => 'good', 'exposed' => 'critical', 'unknown' => 'recommended' );
        foreach ( $expected as $exposure => $status ) {
            $result = members_document_library_site_health_result( $exposure );
            $this->assertSame( $status, $result['status'] );
        }
        $text = members_document_library_site_health_result( 'exposed' )['description'];
        $this->assertStringContainsString( 'location ^~ /wp-content/uploads/members-document-library/', $text );
        $this->assertStringContainsString( 'MEMBERS_DOCUMENT_LIBRARY_DIR', $text );

        $this->assertArrayHasKey( 'members_document_library', apply_filters( 'site_status_tests', array( 'direct' => array(), 'async' => array() ) )['direct'] );
    }

    public function test_exposure_result_is_remembered() {
        $calls = 0;
        add_filter( 'pre_http_request', function () use ( &$calls ) {
            ++$calls;
            return new WP_Error( 'http', 'No connection' );
        } );
        $this->assertSame( 'unknown', members_document_library_exposure() );
        $this->assertSame( 'unknown', members_document_library_exposure() );
        $this->assertSame( 1, $calls );
        $this->assertSame( 'unknown', members_document_library_exposure( true ) );
        $this->assertSame( 2, $calls );
    }

    public function test_access_text() {
        $folder = $this->make_folder( 'Staff', array( 'editor' ) );
        $this->assertSame( 'Public', members_document_library_access_text( $this->make_document() ) );
        $this->assertSame( 'Editor (from Staff)', members_document_library_access_text( $this->make_document( array( 'folder' => $folder ) ) ) );
        $this->assertSame( 'Subscriber', members_document_library_access_text( $this->make_document( array( 'folder' => $folder, 'roles' => array( 'subscriber' ) ) ) ) );
    }

    public function test_editing_keeps_a_document_in_all_its_folders() {
        $folders     = array( $this->make_folder( 'AAA open' ), $this->make_folder( 'Staff', array( 'editor' ) ) );
        $document_id = $this->make_document( array( 'folder' => $folders ) );
        $this->log_in( 'administrator' );
        ob_start();
        members_document_library_folder_box( get_post( $document_id ) );
        $box = ob_get_clean();
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]-1[\'"][^>]*selected/', $box );
        $this->assertStringContainsString( 'AAA open, Staff', $box );

        $_POST = array( 'members_document_library_document_nonce' => wp_create_nonce( 'members_document_library_document_' . $document_id ), 'mdl_folder' => '-1' );
        wp_update_post( array( 'ID' => $document_id, 'post_title' => 'Changed' ) );
        $this->assertSameSets( $folders, wp_get_object_terms( $document_id, 'mdl_folder', array( 'fields' => 'ids' ) ) );
    }

    public function test_help_never_blocks_the_whole_site() {
        // This is what a private folder that PHP may not write to looks like.
        $this->assertSame( '', members_document_library_exposure_help( null ) );
        $this->assertStringContainsString( 'location ^~ /x/ {', members_document_library_exposure_help( 'http://example.org/x' ) );
    }

    public function test_title_from_file_name_has_no_html() {
        $this->log_in( 'administrator' );
        $document_id = members_document_library_create_from_upload( $this->upload( '100%ab <img src=x onerror=alert(1)>.pdf' ), 0 );
        $this->assertSame( '100%ab img src=x onerror=alert(1)', get_post( $document_id )->post_title );
    }

    public function test_version_matches_header() {
        $file = dirname( __DIR__ ) . '/members-document-library.php';
        $this->assertSame( get_file_data( $file, array( 'v' => 'Version' ) )['v'], MEMBERS_DOCUMENT_LIBRARY_VERSION );
        $this->assertSame( MEMBERS_DOCUMENT_LIBRARY_VERSION, ( require dirname( __DIR__ ) . '/blocks/library/editor.asset.php' )['version'] );
        $this->assertStringNotContainsString( "'" . MEMBERS_DOCUMENT_LIBRARY_VERSION . "'", file_get_contents( $file ) . file_get_contents( dirname( __DIR__ ) . '/blocks/library/editor.asset.php' ) );
    }

    public function test_folder_dropdown_works_before_there_are_folders() {
        $this->assertStringContainsString( 'No folder', get_echo( 'members_document_library_folder_dropdown', array( 0 ) ) );
    }

    public function test_largest_file() {
        $mb = MB_IN_BYTES;
        $this->assertSame( 2 * $mb, members_document_library_max_size( '2M', '8M' ) );
        $this->assertSame( 8 * $mb - 100 * KB_IN_BYTES, members_document_library_max_size( '8M', '8M' ) );
        // PHP reads 0 as no limit.
        $this->assertSame( 8 * $mb, members_document_library_max_size( '8M', '0' ) );
        $this->assertSame( 8 * $mb, members_document_library_max_size( '8M', '-1' ) );
        $this->assertSame( 0, members_document_library_max_size( '0', '0' ) );
    }
}
