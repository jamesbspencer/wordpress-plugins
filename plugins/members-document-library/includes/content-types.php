<?php
/**
 * Documents, folders and tags.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'init', 'members_document_library_register' );
function members_document_library_register(): void {
    $manage = 'manage_document_library';

    // Public, because Members shows its Content Permissions box only on public types.
    register_post_type( 'mdl_document', array(
        'labels'        => array(
            'name'               => __( 'Documents', 'members-document-library' ),
            'singular_name'      => __( 'Document', 'members-document-library' ),
            'add_new'            => __( 'Add Document', 'members-document-library' ),
            'add_new_item'       => __( 'Add Document', 'members-document-library' ),
            'edit_item'          => __( 'Edit Document', 'members-document-library' ),
            'new_item'           => __( 'New Document', 'members-document-library' ),
            'view_item'          => __( 'View Document', 'members-document-library' ),
            'search_items'       => __( 'Search Documents', 'members-document-library' ),
            'not_found'          => __( 'No documents found.', 'members-document-library' ),
            'not_found_in_trash' => __( 'No documents found in Trash.', 'members-document-library' ),
            'all_items'          => __( 'All Documents', 'members-document-library' ),
        ),
        'public'        => true,
        'has_archive'   => false,
        'show_in_rest'  => false,
        'menu_icon'     => 'dashicons-media-document',
        'menu_position' => 11,
        'supports'      => array( 'title', 'editor', 'thumbnail', 'author' ),
        'rewrite'       => array( 'slug' => 'document', 'with_front' => false ),
        'map_meta_cap'  => true,
        'capabilities'  => array_fill_keys( array(
            'create_posts',
            'edit_posts',
            'edit_others_posts',
            'edit_private_posts',
            'edit_published_posts',
            'publish_posts',
            'read_private_posts',
            'delete_posts',
            'delete_others_posts',
            'delete_private_posts',
            'delete_published_posts',
        ), $manage ),
    ) );

    $taxonomy = array(
        'public'             => false,
        'publicly_queryable' => false,
        'show_ui'            => true,
        'show_in_rest'       => false,
        'show_in_quick_edit' => false,
        'query_var'          => false,
        'rewrite'            => false,
        'capabilities'       => array_fill_keys( array( 'manage_terms', 'edit_terms', 'delete_terms', 'assign_terms' ), $manage ),
    );

    register_taxonomy( 'mdl_folder', 'mdl_document', array(
        'labels'       => array(
            'name'                   => __( 'Folders', 'members-document-library' ),
            'singular_name'          => __( 'Folder', 'members-document-library' ),
            'add_new_item'           => __( 'Add Folder', 'members-document-library' ),
            'edit_item'              => __( 'Edit Folder', 'members-document-library' ),
            'update_item'            => __( 'Update Folder', 'members-document-library' ),
            'search_items'           => __( 'Search Folders', 'members-document-library' ),
            'parent_item'            => __( 'Parent Folder', 'members-document-library' ),
            'not_found'              => __( 'No folders found.', 'members-document-library' ),
            'back_to_items'          => __( 'Back to Folders', 'members-document-library' ),
            'desc_field_description' => __( 'The folders layout shows this under the name, to people who may see the folder.', 'members-document-library' ),
        ),
        'hierarchical' => true,
        // A document is in one folder, so includes/admin.php adds a dropdown instead of checkboxes.
        'meta_box_cb'  => false,
    ) + $taxonomy );

    register_taxonomy( 'mdl_tag', 'mdl_document', array(
        'labels'       => array(
            'name'          => __( 'Document Tags', 'members-document-library' ),
            'singular_name' => __( 'Document Tag', 'members-document-library' ),
            'menu_name'     => __( 'Tags', 'members-document-library' ),
        ),
        'hierarchical' => false,
    ) + $taxonomy );
}
