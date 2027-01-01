<?php
/**
 * Admin screens: a document's file and folder, folder roles, the document list, adding many files
 * at once, and warnings.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ---------- Editing a document ---------- */

add_action( 'post_edit_form_tag', 'members_document_library_form_tag' );
function members_document_library_form_tag( $post ): void {
    if ( 'mdl_document' === $post->post_type ) {
        echo ' enctype="multipart/form-data"';
    }
}

add_action( 'add_meta_boxes_mdl_document', 'members_document_library_add_boxes' );
function members_document_library_add_boxes(): void {
    add_meta_box( 'mdl-file', __( 'File', 'members-document-library' ), 'members_document_library_file_box', null, 'normal', 'high' );
    add_meta_box( 'mdl-folder', __( 'Folder and Access', 'members-document-library' ), 'members_document_library_folder_box', null, 'side' );
}

function members_document_library_file_box( $post ): void {
    wp_nonce_field( 'members_document_library_document_' . $post->ID, 'members_document_library_document_nonce' );

    if ( members_document_library_file_path( $post->ID ) ) {
        printf(
            '<p><a href="%s">%s</a> (%s)</p>',
            esc_url( members_document_library_file_url( $post->ID ) ),
            esc_html( get_post_meta( $post->ID, '_mdl_name', true ) ),
            esc_html( size_format( (int) get_post_meta( $post->ID, '_mdl_size', true ) ) )
        );
        $label = __( 'Replace the file (the link stays the same):', 'members-document-library' );
    } else {
        if ( get_post_meta( $post->ID, '_mdl_file', true ) ) {
            echo '<p><strong>' . esc_html__( 'The file is missing from the document folder.', 'members-document-library' ) . '</strong></p>';
        }
        $label = __( 'Choose a file. The document is not listed until it has one:', 'members-document-library' );
    }

    printf(
        '<p><label for="mdl_file">%s</label><br><input type="file" id="mdl_file" name="mdl_file"></p><p class="description">%s</p>',
        esc_html( $label ),
        esc_html( members_document_library_limit_text() )
    );
}

function members_document_library_limit_text(): string {
    /* translators: %s: the largest allowed file size, such as 8 MB. */
    return sprintf( __( 'Largest file: %s.', 'members-document-library' ), size_format( members_document_library_max_size() ) );
}

/** The largest file that fits. A whole request has its own limit, which must leave room for the other fields. */
function members_document_library_max_size(): int {
    $request = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
    return $request ? min( wp_max_upload_size(), max( 1, $request - 100 * KB_IN_BYTES ) ) : wp_max_upload_size();
}

function members_document_library_folder_box( $post ): void {
    $folders = wp_get_object_terms( $post->ID, 'mdl_folder', array( 'fields' => 'ids' ) );
    echo '<p><label for="mdl_folder">' . esc_html__( 'Folder', 'members-document-library' ) . '</label><br>';
    if ( count( $folders ) > 1 ) {
        // Other code put it in several. Saving must not quietly drop one, as that could open it.
        $names = wp_list_pluck( array_map( 'get_term', $folders ), 'name' );
        /* translators: %s: folder names. */
        members_document_library_folder_dropdown( -1, sprintf( __( 'Keep all: %s', 'members-document-library' ), implode( ', ', $names ) ) );
    } else {
        members_document_library_folder_dropdown( $folders ? (int) $folders[0] : 0 );
    }
    echo '</p><p>' . esc_html__( 'Who can see it:', 'members-document-library' ) . ' <strong>'
        . esc_html( members_document_library_access_text( $post->ID ) ) . '</strong></p><p class="description">'
        . esc_html__( 'Roles chosen in the Content Permissions box are used instead of the folder\'s.', 'members-document-library' ) . '</p>';
}

/** @param string $keep Label of an extra choice, with the value -1, that changes nothing. */
function members_document_library_folder_dropdown( int $selected, string $keep = '' ): void {
    wp_dropdown_categories( array(
        'taxonomy'         => 'mdl_folder',
        'name'             => 'mdl_folder',
        'id'               => 'mdl_folder',
        'hierarchical'     => true,
        'hide_empty'       => false,
        'orderby'          => 'name',
        'selected'         => $selected,
        'show_option_all'  => __( 'No folder', 'members-document-library' ),
        'show_option_none' => $keep,
    ) );
}

/** Who can see a document, in words, such as "Editor, Author (from Board)". */
function members_document_library_access_text( int $document_id ): string {
    $own_roles = members_document_library_own_roles( $document_id );
    if ( $own_roles ) {
        return members_document_library_role_names( $own_roles );
    }

    $rules   = array();
    $folders = get_the_terms( $document_id, 'mdl_folder' );
    foreach ( is_array( $folders ) ? $folders : array() as $folder ) {
        $rule = members_document_library_folder_rule( $folder->term_id );
        if ( $rule ) {
            $rules[] = sprintf(
                /* translators: 1: role names, 2: folder name. */
                __( '%1$s (from %2$s)', 'members-document-library' ),
                members_document_library_role_names( $rule['roles'] ),
                get_term( $rule['folder'] )->name
            );
        }
    }
    return $rules ? implode( __( ' and ', 'members-document-library' ), $rules ) : __( 'Public', 'members-document-library' );
}

function members_document_library_role_names( array $roles ): string {
    $names = wp_roles()->role_names;
    return implode( ', ', array_map( static function ( $role ) use ( $names ) {
        return isset( $names[ $role ] )
            ? translate_user_role( $names[ $role ] )
            /* translators: %s: the name of a role that no longer exists. */
            : sprintf( __( '%s (deleted role)', 'members-document-library' ), $role );
    }, $roles ) );
}

add_action( 'save_post_mdl_document', 'members_document_library_save_document' );
function members_document_library_save_document( $document_id ): void {
    $nonce = isset( $_POST['members_document_library_document_nonce'] )
        ? sanitize_text_field( wp_unslash( $_POST['members_document_library_document_nonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'members_document_library_document_' . $document_id )
        || ! current_user_can( 'edit_post', $document_id ) ) {
        return;
    }

    if ( isset( $_POST['mdl_folder'] ) && '-1' !== $_POST['mdl_folder'] ) {
        $folder_id = absint( $_POST['mdl_folder'] );
        wp_set_object_terms( $document_id, $folder_id ? array( $folder_id ) : array(), 'mdl_folder' );
    }

    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- members_document_library_store_file() checks it.
    $file = isset( $_FILES['mdl_file'] ) ? (array) $_FILES['mdl_file'] : array();
    if ( $file && UPLOAD_ERR_NO_FILE !== (int) $file['error'] ) {
        // The same request can save the document again, but the upload can be used only once.
        unset( $_FILES['mdl_file'] );
        $stored = members_document_library_store_file( $document_id, $file );
        if ( is_wp_error( $stored ) ) {
            set_transient( 'members_document_library_error_' . get_current_user_id(), $stored->get_error_message(), 5 * MINUTE_IN_SECONDS );
        }
    }
}

/* ---------- Folder roles ---------- */

add_action( 'mdl_folder_add_form_fields', 'members_document_library_add_folder_fields' );
function members_document_library_add_folder_fields(): void {
    echo '<div class="form-field">';
    members_document_library_role_fields( array() );
    echo '</div>';
}

add_action( 'mdl_folder_edit_form_fields', 'members_document_library_edit_folder_fields' );
function members_document_library_edit_folder_fields( $folder ): void {
    echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Roles', 'members-document-library' ) . '</th><td>';
    members_document_library_role_fields( members_document_library_clean_roles( get_term_meta( $folder->term_id, '_mdl_roles', true ) ) );
    echo '</td></tr>';
}

function members_document_library_role_fields( array $selected ): void {
    wp_nonce_field( 'members_document_library_roles', 'members_document_library_roles_nonce' );
    echo '<fieldset><legend>' . esc_html__( 'Roles that can see this folder', 'members-document-library' ) . '</legend>';
    // Deleted roles are listed too, so that saving the folder does not quietly open it.
    foreach ( array_unique( array_merge( array_keys( wp_roles()->role_names ), $selected ) ) as $role ) {
        printf(
            '<label style="display:block"><input type="checkbox" name="mdl_roles[]" value="%s" style="width:auto"%s> %s</label>',
            esc_attr( $role ),
            checked( in_array( $role, $selected, true ), true, false ),
            esc_html( members_document_library_role_names( array( $role ) ) )
        );
    }
    echo '</fieldset><p class="description">'
        . esc_html__( 'No roles: uses the parent folder\'s, or public if there are none.', 'members-document-library' ) . '</p>';
}

add_action( 'created_mdl_folder', 'members_document_library_save_folder' );
add_action( 'edited_mdl_folder', 'members_document_library_save_folder' );
function members_document_library_save_folder( $folder_id ): void {
    $nonce = isset( $_POST['members_document_library_roles_nonce'] )
        ? sanitize_text_field( wp_unslash( $_POST['members_document_library_roles_nonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'members_document_library_roles' ) || ! current_user_can( 'manage_document_library' ) ) {
        return;
    }

    $chosen = isset( $_POST['mdl_roles'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['mdl_roles'] ) ) : array();
    $saved  = members_document_library_clean_roles( get_term_meta( $folder_id, '_mdl_roles', true ) );
    $known  = array_merge( array_keys( wp_roles()->role_names ), $saved );
    $roles  = array_values( array_intersect( $chosen, $known ) );
    if ( $roles ) {
        update_term_meta( $folder_id, '_mdl_roles', $roles );
    } else {
        delete_term_meta( $folder_id, '_mdl_roles' );
    }
}

/* ---------- Document list ---------- */

add_filter( 'manage_mdl_document_posts_columns', 'members_document_library_columns' );
function members_document_library_columns( $columns ) {
    $date = $columns['date'] ?? null;
    unset( $columns['author'], $columns['date'] );
    $columns['mdl_folder']    = __( 'Folder', 'members-document-library' );
    $columns['mdl_size']      = __( 'File', 'members-document-library' );
    $columns['mdl_access']    = __( 'Who can see it', 'members-document-library' );
    $columns['mdl_downloads'] = __( 'Downloads', 'members-document-library' );
    return $date ? $columns + array( 'date' => $date ) : $columns;
}

add_action( 'manage_mdl_document_posts_custom_column', 'members_document_library_column', 10, 2 );
function members_document_library_column( $column, $document_id ): void {
    if ( 'mdl_folder' === $column ) {
        $folders = get_the_terms( $document_id, 'mdl_folder' );
        echo esc_html( is_array( $folders ) ? implode( ', ', wp_list_pluck( $folders, 'name' ) ) : '—' );
    } elseif ( 'mdl_size' === $column ) {
        echo esc_html( members_document_library_file_path( $document_id )
            ? get_post_meta( $document_id, '_mdl_name', true ) . ' (' . size_format( (int) get_post_meta( $document_id, '_mdl_size', true ) ) . ')'
            : __( 'No file', 'members-document-library' ) );
    } elseif ( 'mdl_access' === $column ) {
        echo esc_html( members_document_library_access_text( $document_id ) );
    } elseif ( 'mdl_downloads' === $column ) {
        echo esc_html( number_format_i18n( (int) get_post_meta( $document_id, '_mdl_downloads', true ) ) );
    }
}

/** The folder chosen in the list's filter. */
function members_document_library_list_folder(): int {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only filters a list.
    return isset( $_GET['mdl_folder'] ) ? absint( $_GET['mdl_folder'] ) : 0;
}

add_action( 'restrict_manage_posts', 'members_document_library_list_filter' );
function members_document_library_list_filter( $post_type ): void {
    if ( 'mdl_document' === $post_type ) {
        wp_dropdown_categories( array(
            'taxonomy'        => 'mdl_folder',
            'name'            => 'mdl_folder',
            'hierarchical'    => true,
            'hide_empty'      => false,
            'orderby'         => 'name',
            'selected'        => members_document_library_list_folder(),
            'show_option_all' => __( 'All folders', 'members-document-library' ),
        ) );
    }
}

add_action( 'pre_get_posts', 'members_document_library_filter_list' );
function members_document_library_filter_list( $query ): void {
    if ( is_admin() && $query->is_main_query() && 'mdl_document' === $query->get( 'post_type' ) && members_document_library_list_folder() ) {
        $query->set( 'tax_query', array( array( 'taxonomy' => 'mdl_folder', 'terms' => members_document_library_list_folder() ) ) );
    }
}

/* ---------- Adding many files ---------- */

add_action( 'admin_menu', 'members_document_library_menu' );
function members_document_library_menu(): void {
    add_submenu_page(
        'edit.php?post_type=mdl_document',
        __( 'Add Many Documents', 'members-document-library' ),
        __( 'Add Many', 'members-document-library' ),
        'manage_document_library',
        'members-document-library-add-many',
        'members_document_library_add_many_page'
    );
}

function members_document_library_add_many_page(): void {
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Add Many Documents', 'members-document-library' ); ?></h1>
        <p><?php esc_html_e( 'Each file becomes a published document named after the file.', 'members-document-library' ); ?></p>
        <p>
            <label for="mdl_folder"><?php esc_html_e( 'Folder', 'members-document-library' ); ?></label>
            <?php members_document_library_folder_dropdown( 0 ); ?>
        </p>
        <div id="mdl-drop" style="max-width:40em;padding:2em;border:2px dashed #8c8f94;text-align:center;background:#fff">
            <p><label for="mdl-files"><?php esc_html_e( 'Drop files here, or choose them:', 'members-document-library' ); ?></label></p>
            <p><input type="file" id="mdl-files" multiple></p>
            <p class="description"><?php echo esc_html( members_document_library_limit_text() ); ?></p>
        </div>
        <ul id="mdl-results" aria-live="polite"></ul>
    </div>
    <?php
}

add_action( 'admin_enqueue_scripts', 'members_document_library_admin_scripts' );
function members_document_library_admin_scripts(): void {
    $screen = get_current_screen();
    if ( ! $screen || 'mdl_document' !== $screen->post_type || ! current_user_can( 'manage_document_library' ) ) {
        return;
    }
    wp_enqueue_script(
        'members-document-library-upload',
        plugins_url( 'assets/upload.js', __DIR__ ),
        array(),
        MEMBERS_DOCUMENT_LIBRARY_VERSION,
        array( 'in_footer' => true )
    );
    wp_add_inline_script( 'members-document-library-upload', 'const membersDocumentLibrary = ' . wp_json_encode( array(
        'url'     => admin_url( 'admin-ajax.php' ),
        'nonce'   => wp_create_nonce( 'members_document_library_upload' ),
        'maxSize' => members_document_library_max_size(),
        'text'    => array(
            'waiting'  => __( 'Waiting', 'members-document-library' ),
            'sending'  => __( 'Uploading…', 'members-document-library' ),
            'added'    => __( 'Added', 'members-document-library' ),
            'retry'    => __( 'Try again', 'members-document-library' ),
            'failed'   => __( 'The upload failed. Check your connection and that you are still logged in.', 'members-document-library' ),
            'serverLimit' => __( 'The web server refused the file because it is too large. Its own limit is lower than WordPress\'s.', 'members-document-library' ),
            'tooLarge' => sprintf(
                /* translators: %s: the largest allowed file size, such as 8 MB. */
                __( 'The file is too large. This site accepts files up to %s.', 'members-document-library' ),
                size_format( members_document_library_max_size() )
            ),
        ),
    ) ) . ';', 'before' );
}

add_action( 'wp_ajax_members_document_library_upload', 'members_document_library_ajax_upload' );
function members_document_library_ajax_upload(): void {
    check_ajax_referer( 'members_document_library_upload', 'nonce' );
    if ( ! current_user_can( 'manage_document_library' ) ) {
        wp_send_json_error( array( 'message' => __( 'You may not add documents.', 'members-document-library' ) ), 403 );
    }

    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- members_document_library_store_file() checks it.
    $file   = isset( $_FILES['file'] ) ? (array) $_FILES['file'] : array();
    $result = members_document_library_create_from_upload( $file, isset( $_POST['folder'] ) ? absint( $_POST['folder'] ) : 0 );
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
    }
    wp_send_json_success( array( 'edit' => get_edit_post_link( $result, 'raw' ) ) );
}

/**
 * Create a published document from one uploaded file, titled from the file's name.
 *
 * @param array $file      One entry of $_FILES.
 * @param int   $folder_id 0 for no folder.
 * @return int|WP_Error The document's ID.
 */
function members_document_library_create_from_upload( array $file, int $folder_id ) {
    if ( $folder_id && ! term_exists( $folder_id, 'mdl_folder' ) ) {
        return new WP_Error( 'members_document_library_folder', __( 'That folder no longer exists.', 'members-document-library' ) );
    }

    $name  = pathinfo( members_document_library_clean_name( (string) ( $file['name'] ?? '' ) ), PATHINFO_FILENAME );
    $title = trim( preg_replace( '/[\s_-]+/', ' ', $name ) );

    // Publish last, so that the document is never public before it is in its folder.
    $document_id = wp_insert_post( array(
        'post_type'   => 'mdl_document',
        'post_status' => 'draft',
        'post_title'  => wp_slash( '' === $title ? __( 'Document', 'members-document-library' ) : $title ),
    ), true );
    if ( is_wp_error( $document_id ) ) {
        return $document_id;
    }

    $stored = members_document_library_store_file( $document_id, $file );
    if ( ! is_wp_error( $stored ) && $folder_id ) {
        $stored = wp_set_object_terms( $document_id, array( $folder_id ), 'mdl_folder' );
    }
    if ( ! is_wp_error( $stored ) ) {
        $stored = wp_update_post( array( 'ID' => $document_id, 'post_status' => 'publish' ), true );
    }
    if ( is_wp_error( $stored ) ) {
        wp_delete_post( $document_id, true );
        return $stored;
    }
    return $document_id;
}

/* ---------- Warnings ---------- */

/** The last exposure check, run again after 12 hours or when the folder changes. */
function members_document_library_exposure( bool $fresh = false ): string {
    $dir  = members_document_library_dir();
    $last = get_transient( 'members_document_library_exposure' );
    if ( $fresh || ! is_array( $last ) || $last['dir'] !== $dir ) {
        $last = array( 'dir' => $dir, 'result' => members_document_library_check_exposure() );
        set_transient( 'members_document_library_exposure', $last, 12 * HOUR_IN_SECONDS );
    }
    return $last['result'];
}

/** How to block direct access to a folder with this address, as HTML. Nothing if it has none. */
function members_document_library_exposure_help( ?string $url ): string {
    $path = trim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );
    if ( '' === $path ) {
        return '';
    }
    $rule = "location ^~ /$path/ {\n    return 404;\n}";
    return '<p>' . esc_html__( 'Use one of these fixes:', 'members-document-library' ) . '</p><ol><li>'
        . esc_html__( 'Keep the files outside the public web folder. Move the existing files there, and add this line to wp-config.php with your own path:', 'members-document-library' )
        . '<pre>define( \'MEMBERS_DOCUMENT_LIBRARY_DIR\', \'/var/www/private-documents\' );</pre></li><li>'
        . esc_html__( 'On nginx, add this to the site\'s server block and reload nginx:', 'members-document-library' )
        . '<pre>' . esc_html( $rule ) . '</pre></li></ol>';
}

add_action( 'admin_notices', 'members_document_library_notices' );
function members_document_library_notices(): void {
    if ( ! current_user_can( 'manage_document_library' ) ) {
        return;
    }

    $key   = 'members_document_library_error_' . get_current_user_id();
    $error = get_transient( $key );
    if ( $error ) {
        delete_transient( $key );
        echo '<div class="notice notice-error"><p>' . esc_html__( 'The file was not saved.', 'members-document-library' ) . ' ' . esc_html( $error ) . '</p></div>';
    }

    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( $screen && 'mdl_document' === $screen->post_type && 'exposed' === members_document_library_exposure() ) {
        echo '<div class="notice notice-error"><p><strong>' . esc_html( members_document_library_site_health_result( 'exposed' )['label'] )
            . '</strong></p>' . wp_kses_post( members_document_library_exposure_help( members_document_library_public_url( members_document_library_dir() ) ) ) . '<p>'
            . esc_html__( 'An administrator can then check again under Tools > Site Health. Otherwise this is checked every 12 hours.', 'members-document-library' ) . '</p></div>';
    }
}

add_filter( 'site_status_tests', 'members_document_library_site_health' );
function members_document_library_site_health( $tests ) {
    $tests['direct']['members_document_library'] = array(
        'label' => __( 'Document files are private', 'members-document-library' ),
        'test'  => static function () {
            return members_document_library_site_health_result( members_document_library_exposure( true ) );
        },
    );
    return $tests;
}

/** A Site Health result for "protected", "exposed" or "unknown". */
function members_document_library_site_health_result( string $exposure ): array {
    $results = array(
        'protected' => array(
            'good',
            __( 'The document folder is private', 'members-document-library' ),
            '<p>' . esc_html__( 'Every download goes through WordPress, which checks the person\'s role.', 'members-document-library' ) . '</p>',
        ),
        'exposed'   => array(
            'critical',
            __( 'The web server does not block the document folder', 'members-document-library' ),
            '<p>' . esc_html__( 'Anyone who has a file\'s direct address may be able to open it without a role check. The addresses are random and hard to guess, but the web server should block them.', 'members-document-library' ) . '</p>',
        ),
        'unknown'   => array(
            'recommended',
            __( 'Could not check whether document files are private', 'members-document-library' ),
            '<p>' . esc_html__( 'The document folder could not be written to, or the site gave no clear answer when it requested a test file.', 'members-document-library' ) . '</p>',
        ),
    );
    list( $status, $label, $description ) = $results[ $exposure ];

    return array(
        'label'       => $label,
        'status'      => $status,
        'badge'       => array( 'label' => __( 'Security', 'members-document-library' ), 'color' => 'blue' ),
        'description' => $description . ( 'protected' === $exposure ? '' : members_document_library_exposure_help( members_document_library_public_url( members_document_library_dir() ) ) ),
        'actions'     => '',
        'test'        => 'members_document_library',
    );
}
