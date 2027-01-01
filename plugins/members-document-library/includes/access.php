<?php
/**
 * Who can see a document or folder. Everything else in the plugin asks these functions.
 *
 * The saved roles are read here rather than through Members, so a restricted document stays
 * restricted when Members, or its content permissions feature, is off.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The rule that applies to a folder: its own roles, or those of the nearest folder above it that
 * has any.
 *
 * @return array{folder: int, roles: string[]}|null Null if the folder is public.
 */
function members_document_library_folder_rule( int $folder_id ): ?array {
    foreach ( array_merge( array( $folder_id ), get_ancestors( $folder_id, 'mdl_folder', 'taxonomy' ) ) as $id ) {
        $roles = members_document_library_clean_roles( get_term_meta( $id, '_mdl_roles', true ) );
        if ( $roles ) {
            return array( 'folder' => $id, 'roles' => $roles );
        }
    }
    return null;
}

/** The roles that apply to a folder, or none if it is public. */
function members_document_library_folder_roles( int $folder_id ): array {
    return members_document_library_folder_rule( $folder_id )['roles'] ?? array();
}

/** Whether a person's roles let them see a folder itself, and not just something inside it. */
function members_document_library_user_can_view_folder( int $user_id, int $folder_id ): bool {
    if ( members_document_library_sees_everything( $user_id ) ) {
        return true;
    }
    $roles = members_document_library_folder_roles( $folder_id );
    $user  = $user_id ? get_userdata( $user_id ) : false;
    return ! $roles || array_intersect( $roles, $user ? $user->roles : array() );
}

/** The roles chosen for a document in Members' Content Permissions box. */
function members_document_library_own_roles( int $document_id ): array {
    return members_document_library_clean_roles( get_post_meta( $document_id, '_members_access_role', false ) );
}

/** Drop blank values, which old versions of Members could save and which restrict nothing. */
function members_document_library_clean_roles( $roles ): array {
    return array_values( array_filter( (array) $roles, static function ( $role ) {
        return is_string( $role ) && '' !== trim( $role );
    } ) );
}

/**
 * A document's folders or tags. Unlike get_the_terms(), this does not load the whole document,
 * which matters when checking all of them.
 *
 * @return WP_Term[]
 */
function members_document_library_terms( int $document_id, string $taxonomy ): array {
    $terms = get_object_term_cache( $document_id, $taxonomy );
    $terms = false === $terms ? wp_get_object_terms( $document_id, $taxonomy ) : $terms;
    return is_array( $terms ) ? $terms : array();
}

/** Whether a person may see every document. */
function members_document_library_sees_everything( int $user_id ): bool {
    return $user_id && ( user_can( $user_id, 'manage_document_library' ) || user_can( $user_id, 'restrict_content' ) );
}

/** Whether a person's roles let them see a document. Does not check whether it is published. */
function members_document_library_user_can_view( int $user_id, int $document_id ): bool {
    if ( members_document_library_sees_everything( $user_id ) ) {
        return true;
    }

    $own_roles = members_document_library_own_roles( $document_id );
    if ( $own_roles ) {
        $rules = array( $own_roles );
    } else {
        // A document belongs in one folder. If other code put it in several, all of them must allow it.
        $folders = members_document_library_terms( $document_id, 'mdl_folder' );
        $rules   = array_filter( array_map( 'members_document_library_folder_roles', wp_list_pluck( $folders, 'term_id' ) ) );
    }

    $user       = $user_id ? get_userdata( $user_id ) : false;
    $user_roles = $user ? $user->roles : array();
    foreach ( $rules as $roles ) {
        if ( ! array_intersect( $roles, $user_roles ) ) {
            return false;
        }
    }
    return true;
}

/**
 * Documents that the current person may not see. Unpublished ones are only for people who see all.
 *
 * @return int[]
 */
function members_document_library_hidden_ids(): array {
    $user_id = get_current_user_id();
    if ( members_document_library_sees_everything( $user_id ) ) {
        return array();
    }

    // This is asked several times per page. The key changes whenever a document, folder or role does.
    static $hidden = array();
    $key = implode( ':', array(
        get_current_blog_id(),
        $user_id,
        implode( ',', wp_get_current_user()->roles ),
        wp_cache_get_last_changed( 'posts' ),
        wp_cache_get_last_changed( 'terms' ),
    ) );

    if ( ! isset( $hidden[ $key ] ) ) {
        // Read the IDs directly, because a normal query would call this function again.
        global $wpdb;
        $statuses = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = %s",
            'mdl_document'
        ) );
        $statuses = array_column( $statuses, 'post_status', 'ID' );

        // Load what the checks below need in a few queries, not a few for each document.
        $published = array_keys( $statuses, 'publish', true );
        update_meta_cache( 'post', $published );
        update_object_term_cache( $published, 'mdl_document' );
        get_terms( array( 'taxonomy' => 'mdl_folder', 'hide_empty' => false, 'suppress_filter' => true ) );

        $hidden[ $key ] = array();
        foreach ( $statuses as $id => $status ) {
            if ( 'publish' !== $status || ! members_document_library_user_can_view( $user_id, $id ) ) {
                $hidden[ $key ][] = $id;
            }
        }
    }
    return $hidden[ $key ];
}

/** Give Members the same answer, so that its own checks follow folder roles too. */
add_filter( 'members_can_user_view_post', 'members_document_library_members_can_view', 20, 3 );
function members_document_library_members_can_view( $can_view, $user_id, $post_id ) {
    if ( 'mdl_document' !== get_post_type( $post_id ) ) {
        return $can_view;
    }
    return members_document_library_user_can_view( (int) $user_id, (int) $post_id );
}

/**
 * Before a folder is deleted, copy its roles to whatever inherits them. Otherwise deleting a
 * restricted folder would make its documents public.
 */
add_action( 'pre_delete_term', 'members_document_library_keep_folder_roles', 10, 2 );
function members_document_library_keep_folder_roles( $folder_id, $taxonomy ): void {
    if ( 'mdl_folder' !== $taxonomy ) {
        return;
    }
    $rule = members_document_library_folder_rule( (int) $folder_id );
    if ( ! $rule ) {
        return;
    }
    $roles = $rule['roles'];

    // Child folders move up to the parent, so they need a copy only of the folder's own roles.
    $children = (int) $folder_id !== $rule['folder'] ? array() : get_terms( array(
        'taxonomy'     => 'mdl_folder',
        'parent'       => $folder_id,
        'hide_empty'   => false,
        'fields'       => 'ids',
        'suppress_filter' => true,
    ) );
    foreach ( $children as $child_id ) {
        if ( ! members_document_library_clean_roles( get_term_meta( $child_id, '_mdl_roles', true ) ) ) {
            update_term_meta( $child_id, '_mdl_roles', $roles );
        }
    }

    foreach ( get_objects_in_term( $folder_id, 'mdl_folder' ) as $document_id ) {
        if ( members_document_library_own_roles( (int) $document_id ) ) {
            continue;
        }

        // A document's own roles replace every folder's, so keep only the roles that all its folders
        // allow. If there are none, use a name that is no role: then only managers can see it.
        $keep = $roles;
        foreach ( wp_get_object_terms( $document_id, 'mdl_folder', array( 'fields' => 'ids' ) ) as $other_id ) {
            $other_roles = members_document_library_folder_roles( (int) $other_id );
            $keep        = $other_roles ? array_intersect( $keep, $other_roles ) : $keep;
        }
        foreach ( $keep ? $keep : array( 'mdl_nobody' ) as $role ) {
            add_post_meta( $document_id, '_members_access_role', $role );
        }
    }
}
