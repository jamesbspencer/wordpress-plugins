<?php
/**
 * Shared by this plugin's tests. Runs with Members active.
 */
trait Members_Document_Library_Helpers {
    public function set_up() {
        parent::set_up();
        // The test harness loads the plugin without activating it.
        members_document_library_activate();
        wp_set_current_user( 0 );
    }

    protected function make_folder( $name, $roles = array(), $parent = 0 ) {
        $folder_id = self::factory()->term->create( array( 'taxonomy' => 'mdl_folder', 'name' => $name, 'parent' => $parent ) );
        if ( $roles ) {
            update_term_meta( $folder_id, '_mdl_roles', $roles );
        }
        return $folder_id;
    }

    /** Keys: title, content, folder (ID or IDs), roles, file_contents (false for no file), name, type, status, date. */
    protected function make_document( $args = array() ) {
        $args += array(
            'title'         => 'Document',
            'content'       => '',
            'folder'        => 0,
            'roles'         => array(),
            'file_contents' => 'contents',
            'name'          => 'file.pdf',
            'type'          => 'application/pdf',
            'status'        => 'publish',
            'date'          => '2026-01-01 00:00:00',
        );

        $document_id = self::factory()->post->create( array(
            'post_type'    => 'mdl_document',
            'post_title'   => $args['title'],
            'post_content' => $args['content'],
            'post_status'  => $args['status'],
            'post_date'    => $args['date'],
            'post_author'  => 0,
        ) );

        if ( $args['folder'] ) {
            wp_set_object_terms( $document_id, array_map( 'intval', (array) $args['folder'] ), 'mdl_folder' );
        }
        foreach ( $args['roles'] as $role ) {
            add_post_meta( $document_id, '_members_access_role', $role );
        }
        if ( false !== $args['file_contents'] ) {
            $stored = bin2hex( random_bytes( 16 ) );
            $dir    = wp_upload_dir()['basedir'] . '/members-document-library';
            wp_mkdir_p( $dir );
            file_put_contents( "$dir/$stored", $args['file_contents'] );
            update_post_meta( $document_id, '_mdl_file', $stored );
            update_post_meta( $document_id, '_mdl_name', $args['name'] );
            update_post_meta( $document_id, '_mdl_type', $args['type'] );
            update_post_meta( $document_id, '_mdl_size', strlen( $args['file_contents'] ) );
        }
        return $document_id;
    }

    protected function log_in( $role ) {
        $user_id = self::factory()->user->create( array( 'role' => $role ) );
        wp_set_current_user( $user_id );
        return $user_id;
    }
}
