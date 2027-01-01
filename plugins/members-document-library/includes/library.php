<?php
/**
 * The library that visitors see: its query, markup, shortcode, block and REST endpoint, and the
 * file details on a document's own page.
 *
 * @package Members_Document_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ---------- Finding documents ---------- */

/**
 * Published documents with a file that the current person may see.
 *
 * @param array $args search, folder, tag, orderby (title, date, size), order (asc, desc), page,
 *                    per_page (-1 for all) and fields ("ids" for only IDs).
 */
function members_document_library_query( array $args ): WP_Query {
    $args += array(
        'search'   => '',
        'folder'   => 0,
        'tag'      => 0,
        'orderby'  => 'title',
        'order'    => 'asc',
        'page'     => 1,
        'per_page' => 20,
        'fields'   => '',
    );

    $tax_query = array();
    foreach ( array( 'mdl_folder' => $args['folder'], 'mdl_tag' => $args['tag'] ) as $taxonomy => $term_id ) {
        if ( $term_id ) {
            $tax_query[] = array( 'taxonomy' => $taxonomy, 'terms' => (int) $term_id );
        }
    }

    // The ID comes last, so that documents with the same title never move between pages.
    $order   = 'desc' === strtolower( $args['order'] ) ? 'DESC' : 'ASC';
    $orderby = in_array( $args['orderby'], array( 'title', 'date', 'size' ), true ) ? $args['orderby'] : 'title';

    return new WP_Query( array(
        'post_type'           => 'mdl_document',
        'post_status'         => 'publish',
        'posts_per_page'      => (int) $args['per_page'],
        'paged'               => max( 1, (int) $args['page'] ),
        'orderby'             => array( $orderby => $order, 'ID' => $order ),
        'meta_query'          => array(
            // Saved with every file, so this also leaves out documents without one.
            'size' => array( 'key' => '_mdl_size', 'compare' => 'EXISTS', 'type' => 'UNSIGNED' ),
        ),
        'tax_query'           => $tax_query,
        'post__not_in'        => members_document_library_hidden_ids(),
        'ignore_sticky_posts' => true,
        'fields'              => $args['fields'],
        'mdl_search'          => (string) $args['search'],
    ) );
}

/**
 * Find each word in the title, description or file name. WordPress's search skips file names.
 * Descriptions behind a password are skipped, as they could be guessed word by word.
 */
add_filter( 'posts_where', 'members_document_library_search_where', 10, 2 );
function members_document_library_search_where( $where, $query ) {
    global $wpdb;
    $words = preg_split( '/\s+/u', trim( (string) $query->get( 'mdl_search' ) ), -1, PREG_SPLIT_NO_EMPTY );
    foreach ( array_slice( $words ? $words : array(), 0, 10 ) as $word ) {
        $like   = '%' . $wpdb->esc_like( $word ) . '%';
        $where .= $wpdb->prepare(
            " AND ( {$wpdb->posts}.post_title LIKE %s OR ( {$wpdb->posts}.post_password = '' AND {$wpdb->posts}.post_content LIKE %s ) OR EXISTS (
                SELECT 1 FROM {$wpdb->postmeta} AS mdl_name
                WHERE mdl_name.post_id = {$wpdb->posts}.ID AND mdl_name.meta_key = '_mdl_name' AND mdl_name.meta_value LIKE %s
            ) )",
            $like,
            $like,
            $like
        );
    }
    return $where;
}

/**
 * The folders and tags of some documents, with how many of the documents are in each. Folders
 * count what is in their subfolders. Only what the documents are in is included, so a person
 * never sees a folder or tag that has nothing in it for them.
 *
 * @param int[] $ids
 * @param int   $root Leave out this folder and everything outside it. 0 for all folders.
 * @return array{folders: array<int, int>, tags: array<int, int>, direct: array<int, int[]>}
 */
function members_document_library_contents( array $ids, int $root ): array {
    update_object_term_cache( $ids, 'mdl_document' );
    $folders = array();
    $tags    = array();
    $direct  = array();

    foreach ( $ids as $id ) {
        foreach ( members_document_library_terms( $id, 'mdl_tag' ) as $tag ) {
            $tags[ $tag->term_id ] = ( $tags[ $tag->term_id ] ?? 0 ) + 1;
        }

        $inside = array();
        $filed  = false;
        foreach ( members_document_library_terms( $id, 'mdl_folder' ) as $folder ) {
            $path = array_merge( array( $folder->term_id ), get_ancestors( $folder->term_id, 'mdl_folder', 'taxonomy' ) );
            if ( $root ) {
                $end = array_search( $root, $path, true );
                if ( false === $end ) {
                    continue;
                }
                $path = array_slice( $path, 0, $end );
            }
            $direct[ $path[0] ?? 0 ][] = $id;
            $inside                    = array_merge( $inside, $path );
            $filed                     = true;
        }
        if ( ! $filed ) {
            $direct[0][] = $id;
        }
        foreach ( array_unique( $inside ) as $folder_id ) {
            $folders[ $folder_id ] = ( $folders[ $folder_id ] ?? 0 ) + 1;
        }
    }
    return compact( 'folders', 'tags', 'direct' );
}

/** The folders directly inside a folder, sorted by name, out of the given ones. */
function members_document_library_subfolders( array $folder_ids, int $parent, int $root ): array {
    $found = array();
    foreach ( $folder_ids as $id ) {
        $folder = get_term( $id, 'mdl_folder' );
        if ( $folder instanceof WP_Term && ( $parent ? $parent : $root ) === $folder->parent ) {
            $found[] = $folder;
        }
    }
    usort( $found, static fn( $a, $b ) => strnatcasecmp( $a->name, $b->name ) );
    return $found;
}

/* ---------- Options and requests ---------- */

/** Clean the options of a shortcode or block. The key tells libraries on the same page apart. */
function members_document_library_options( array $atts ): array {
    $folder = is_scalar( $atts['folder'] ?? '' ) ? trim( (string) ( $atts['folder'] ?? '' ) ) : '';
    $root   = 0;
    if ( '' !== $folder && '0' !== $folder ) {
        // A number is an ID first. Otherwise it can be a slug, such as a year.
        $term = ctype_digit( $folder ) ? get_term( (int) $folder, 'mdl_folder' ) : null;
        $term = $term instanceof WP_Term ? $term
            : get_term_by( 'slug', $folder, 'mdl_folder' );
        // A folder that does not exist shows nothing. Showing every document instead could surprise.
        $root = $term instanceof WP_Term ? $term->term_id : -1;
    }

    $per_page = $atts['per_page'] ?? 20;
    $options  = array(
        'layout'   => in_array( $atts['layout'] ?? '', array( 'table', 'grid', 'folders' ), true ) ? $atts['layout'] : 'table',
        'root'     => $root,
        'per_page' => is_numeric( $per_page ) ? min( 100, max( 1, (int) $per_page ) ) : 20,
    );
    return $options + array( 'key' => substr( md5( wp_json_encode( $options ) ), 0, 8 ) );
}

/** Clean what a person searched for. The values come from the page's address or a REST request. */
function members_document_library_clean_request( array $raw ): array {
    $text = static function ( $name ) use ( $raw ) {
        return isset( $raw[ $name ] ) && is_scalar( $raw[ $name ] ) ? sanitize_text_field( (string) $raw[ $name ] ) : '';
    };
    $sort = $text( 'mdl_sort' );
    return array(
        'search' => mb_substr( $text( 'mdl_s' ), 0, 200 ),
        'folder' => absint( $text( 'mdl_folder' ) ),
        'tag'    => absint( $text( 'mdl_tag' ) ),
        'sort'   => isset( members_document_library_sorts()[ $sort ] ) ? $sort : 'title-asc',
        'page'   => max( 1, absint( $text( 'mdl_page' ) ) ),
    );
}

function members_document_library_sorts(): array {
    return array(
        'title-asc'  => __( 'Title, A to Z', 'members-document-library' ),
        'title-desc' => __( 'Title, Z to A', 'members-document-library' ),
        'date-desc'  => __( 'Newest first', 'members-document-library' ),
        'date-asc'   => __( 'Oldest first', 'members-document-library' ),
        'size-desc'  => __( 'Largest first', 'members-document-library' ),
        'size-asc'   => __( 'Smallest first', 'members-document-library' ),
    );
}

/* ---------- Markup ---------- */

/** The results for a request, without the search form around them. */
function members_document_library_results( array $options, array $request ): array {
    list( $orderby, $order ) = explode( '-', $request['sort'] );

    $root   = $options['root'];
    $folder = $request['folder'];
    $inside = ! $root || $folder === $root || ( $folder && term_is_ancestor_of( $root, $folder, 'mdl_folder' ) );
    if ( $folder && ! $inside ) {
        $folder = -1;
    }
    $args = array(
        'search'   => $request['search'],
        'folder'   => $folder ? $folder : $root,
        'tag'      => $request['tag'],
        'orderby'  => $orderby,
        'order'    => $order,
        'page'     => $request['page'],
        'per_page' => $options['per_page'],
    );

    // Folders are for browsing. Once someone searches or opens a folder, a plain list is clearer.
    if ( 'folders' === $options['layout'] && '' === $request['search'] && ! $request['folder'] && ! $request['tag'] && 1 === $request['page'] ) {
        $ids   = members_document_library_query( array( 'per_page' => -1, 'page' => 1, 'fields' => 'ids' ) + $args )->posts;
        $html  = $ids ? members_document_library_folders_html( $ids, $options ) : '';
        $total = count( $ids );
    } else {
        $query = members_document_library_query( $args );
        if ( ! $query->posts && $args['page'] > 1 ) {
            // Documents were removed, or the link was shared by someone who can see more.
            $args['page'] = 1;
            $query        = members_document_library_query( $args );
        }
        $html  = $query->posts ? members_document_library_list_html( $query->posts, $options['layout'] ) : '';
        $total = (int) $query->found_posts;
        $pages = max( 1, (int) $query->max_num_pages );
        $html .= members_document_library_paging_html( $args['page'], $pages );
    }

    return array(
        'html'   => $html,
        'total'  => $total,
        'status' => $total
            /* translators: %s: number of documents. */
            ? sprintf( _n( '%s document', '%s documents', $total, 'members-document-library' ), number_format_i18n( $total ) )
            : __( 'No documents found.', 'members-document-library' ),
    );
}

/** @param WP_Post[] $documents */
function members_document_library_list_html( array $documents, string $layout ): string {
    $html = '';

    if ( 'grid' === $layout ) {
        update_post_thumbnail_cache( (object) array( 'posts' => $documents, 'thumbnails_cached' => false ) );
        foreach ( $documents as $document ) {
            $image = get_the_post_thumbnail( $document, 'medium', array( 'alt' => '' ) );
            $html .= '<li class="mdl-card"><div class="mdl-card-image" aria-hidden="true">'
                . ( $image ? $image : '<span>' . esc_html( members_document_library_type_name( $document->ID ) ) . '</span>' )
                . '</div>' . members_document_library_title_html( $document )
                . '<p class="mdl-details">' . esc_html( members_document_library_details( $document ) ) . '</p>'
                . members_document_library_buttons_html( $document ) . '</li>';
        }
        return '<ul class="mdl-grid">' . $html . '</ul>';
    }

    $columns = array(
        'title'   => __( 'Title', 'members-document-library' ),
        'folder'  => __( 'Folder', 'members-document-library' ),
        'type'    => __( 'Type', 'members-document-library' ),
        'size'    => __( 'Size', 'members-document-library' ),
        'date'    => __( 'Date', 'members-document-library' ),
        'buttons' => __( 'Open', 'members-document-library' ),
    );
    if ( 'folders' === $layout ) {
        unset( $columns['folder'] );
    }
    foreach ( $documents as $document ) {
        $folders = members_document_library_terms( $document->ID, 'mdl_folder' );
        $cells   = array(
            'title'   => members_document_library_title_html( $document ),
            'folder'  => esc_html( implode( ', ', wp_list_pluck( $folders, 'name' ) ) ),
            'type'    => esc_html( members_document_library_type_name( $document->ID ) ),
            'size'    => esc_html( size_format( (int) get_post_meta( $document->ID, '_mdl_size', true ) ) ),
            'date'    => esc_html( get_the_date( '', $document ) ),
            'buttons' => members_document_library_buttons_html( $document ),
        );
        $html .= '<tr>';
        foreach ( $columns as $name => $label ) {
            $html .= '<td class="mdl-col-' . $name . '" data-label="' . esc_attr( $label ) . '">' . $cells[ $name ] . '</td>';
        }
        $html .= '</tr>';
    }
    $head = '';
    foreach ( $columns as $name => $label ) {
        $head .= '<th scope="col" class="mdl-col-' . $name . '">' . esc_html( $label ) . '</th>';
    }
    return '<table class="mdl-table"><thead><tr>' . $head . '</tr></thead><tbody>' . $html . '</tbody></table>';
}

/** All folders, with the first documents of each. @param int[] $ids In display order. */
function members_document_library_folders_html( array $ids, array $options ): string {
    $contents = members_document_library_contents( $ids, $options['root'] );

    // Load every document that will be shown at once.
    $shown = array_map( static fn( $direct ) => array_slice( $direct, 0, $options['per_page'] ), $contents['direct'] );
    _prime_post_caches( array_unique( array_merge( array(), ...array_values( $shown ) ) ) );

    $list = static function ( int $folder_id ) use ( $contents, $shown, $options ) {
        if ( empty( $shown[ $folder_id ] ) ) {
            return '';
        }
        $html = members_document_library_list_html( array_map( 'get_post', $shown[ $folder_id ] ), 'folders' );
        $more = count( $contents['direct'][ $folder_id ] ) - $options['per_page'];
        $open = $folder_id ? $folder_id : $options['root'];
        if ( $more > 0 ) {
            /* translators: %s: number of documents. */
            $text  = esc_html( sprintf( __( '%s more', 'members-document-library' ), number_format_i18n( $more ) ) );
            $html .= $open
                ? '<p><button type="submit" class="mdl-more" name="mdl_folder" value="' . (int) $open . '">' . $text . '</button></p>'
                : '<p>' . $text . '. ' . esc_html__( 'Search to find them.', 'members-document-library' ) . '</p>';
        }
        return $html;
    };

    $folders = static function ( int $parent ) use ( &$folders, $list, $contents, $options ) {
        $html = '';
        foreach ( members_document_library_subfolders( array_keys( $contents['folders'] ), $parent, $options['root'] ) as $folder ) {
            $html .= '<details class="mdl-folder-item"><summary>' . esc_html( $folder->name )
                . ' <span class="mdl-count">(' . esc_html( number_format_i18n( $contents['folders'][ $folder->term_id ] ) ) . ')</span>'
                . members_document_library_folder_description_html( $folder ) . '</summary>'
                . $folders( $folder->term_id ) . $list( $folder->term_id ) . '</details>';
        }
        return $html;
    };
    return $folders( 0 ) . $list( 0 );
}

/** A folder's description as plain text. Someone who may see only something inside it gets just its name. */
function members_document_library_folder_description_html( WP_Term $folder ): string {
    $text = wp_strip_all_tags( $folder->description, true );
    return '' !== $text && members_document_library_user_can_view_folder( get_current_user_id(), $folder->term_id )
        ? ' <span class="mdl-folder-description">' . esc_html( $text ) . '</span>' : '';
}

function members_document_library_title( WP_Post $document ): string {
    return '' === trim( $document->post_title ) ? __( '(no title)', 'members-document-library' ) : $document->post_title;
}

function members_document_library_title_html( WP_Post $document ): string {
    return '<a class="mdl-title-link" href="' . esc_url( get_permalink( $document ) ) . '">'
        . esc_html( members_document_library_title( $document ) ) . '</a>';
}

/** The file's extension, such as PDF. */
function members_document_library_type_name( int $document_id ): string {
    return strtoupper( pathinfo( (string) get_post_meta( $document_id, '_mdl_name', true ), PATHINFO_EXTENSION ) );
}

function members_document_library_details( WP_Post $document ): string {
    return implode( ' · ', array_filter( array(
        members_document_library_type_name( $document->ID ),
        size_format( (int) get_post_meta( $document->ID, '_mdl_size', true ) ),
        get_the_date( '', $document ),
    ) ) );
}

function members_document_library_buttons_html( WP_Post $document ): string {
    if ( post_password_required( $document ) ) {
        return '<p class="mdl-buttons">' . esc_html__( 'Password needed', 'members-document-library' ) . '</p>';
    }
    // Screen readers need to know which document each button is for.
    $about = '<span class="mdl-hidden"> ' . esc_html( members_document_library_title( $document ) ) . '</span>';
    $html  = '';
    if ( members_document_library_can_preview( $document->ID ) ) {
        $html .= sprintf(
            '<a class="mdl-preview" href="%s" target="_blank" rel="noopener" data-type="%s" data-title="%s">%s%s</a> ',
            esc_url( members_document_library_file_url( $document->ID, true ) ),
            'application/pdf' === get_post_meta( $document->ID, '_mdl_type', true ) ? 'pdf' : 'image',
            esc_attr( members_document_library_title( $document ) ),
            esc_html__( 'Preview', 'members-document-library' ),
            $about
        );
    }
    $html .= sprintf(
        '<a class="mdl-download" href="%s" rel="nofollow">%s%s</a>',
        esc_url( members_document_library_file_url( $document->ID ) ),
        esc_html__( 'Download', 'members-document-library' ),
        $about
    );
    return '<p class="mdl-buttons">' . $html . '</p>';
}

/** The page buttons belong to the search form, so they keep the search without needing its address. */
function members_document_library_paging_html( int $page, int $pages ): string {
    if ( $pages < 2 ) {
        return '';
    }
    $button = static function ( int $target, string $label ) use ( $pages ) {
        return sprintf(
            '<button type="submit" name="mdl_page" value="%d"%s>%s</button>',
            $target,
            disabled( $target < 1 || $target > $pages, true, false ),
            esc_html( $label )
        );
    };
    return '<div class="mdl-paging" role="group" aria-label="' . esc_attr__( 'Pages', 'members-document-library' ) . '">'
        . $button( $page - 1, __( 'Previous', 'members-document-library' ) ) . ' <span>'
        /* translators: 1: page number, 2: number of pages. */
        . esc_html( sprintf( __( 'Page %1$s of %2$s', 'members-document-library' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) )
        . '</span> ' . $button( $page + 1, __( 'Next', 'members-document-library' ) ) . '</div>';
}

/** The whole library, for the shortcode and the block. */
function members_document_library_render( $atts ): string {
    members_document_library_prevent_caching();
    wp_enqueue_style( 'members-document-library' );
    wp_enqueue_script( 'members-document-library' );

    $options = members_document_library_options( is_array( $atts ) ? $atts : array() );
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only reads, and can be shared as a link.
    $mine    = isset( $_GET['mdl_lib'] ) && $options['key'] === $_GET['mdl_lib'];
    $request = members_document_library_clean_request( $mine ? wp_unslash( $_GET ) : array() );

    // A GET form replaces the page's address, so carry over anything that is not about a library.
    $keep = '';
    foreach ( wp_unslash( $_GET ) as $name => $value ) {
        if ( is_scalar( $value ) && ! str_starts_with( (string) $name, 'mdl_' ) ) {
            $keep .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
        }
    }
    // phpcs:enable

    $all      = members_document_library_query( array( 'folder' => $options['root'], 'per_page' => -1, 'fields' => 'ids' ) )->posts;
    $contents = members_document_library_contents( $all, $options['root'] );
    $results  = members_document_library_results( $options, $request );
    $id       = wp_unique_id( 'mdl-' );

    $folder_options = static function ( int $parent, string $indent ) use ( &$folder_options, $contents, $options, $request ) {
        $html = '';
        foreach ( members_document_library_subfolders( array_keys( $contents['folders'] ), $parent, $options['root'] ) as $folder ) {
            $html .= members_document_library_option_html( $folder->term_id, $indent . $folder->name, $contents['folders'][ $folder->term_id ], $request['folder'] )
                . $folder_options( $folder->term_id, $indent . '— ' );
        }
        return $html;
    };
    $tags = '';
    $tag_terms = $contents['tags'] ? get_terms( array( 'taxonomy' => 'mdl_tag', 'include' => array_keys( $contents['tags'] ), 'hide_empty' => false, 'suppress_filter' => true ) ) : array();
    foreach ( $tag_terms as $tag ) {
        $tags .= members_document_library_option_html( $tag->term_id, $tag->name, $contents['tags'][ $tag->term_id ], $request['tag'] );
    }
    $sorts = '';
    foreach ( members_document_library_sorts() as $value => $label ) {
        $sorts .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $request['sort'], false ) . '>' . esc_html( $label ) . '</option>';
    }

    $select = static function ( $name, $label, $inner ) use ( $id ) {
        return sprintf( '<p><label for="%1$s-%2$s">%3$s</label> <select id="%1$s-%2$s" name="mdl_%2$s">%4$s</select></p>', $id, $name, esc_html( $label ), $inner );
    };
    $folders = $folder_options( 0, '' );

    return sprintf(
        '<form class="mdl-library" method="get" data-endpoint="%s" data-nonce="%s" data-options="%s">',
        esc_url( rest_url( 'members-document-library/v1/documents' ) ),
        esc_attr( is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '' ),
        esc_attr( wp_json_encode( array( 'layout' => $options['layout'], 'folder' => (string) $options['root'], 'per_page' => $options['per_page'] ) ) )
    )
        . $keep . '<input type="hidden" name="mdl_lib" value="' . esc_attr( $options['key'] ) . '">'
        . '<div class="mdl-filters"><p class="mdl-search"><label for="' . $id . '-s">' . esc_html__( 'Search documents', 'members-document-library' ) . '</label> '
        . '<input type="search" id="' . $id . '-s" name="mdl_s" maxlength="200" value="' . esc_attr( $request['search'] ) . '"></p>'
        . ( $folders ? $select( 'folder', __( 'Folder', 'members-document-library' ), '<option value="">' . esc_html__( 'All', 'members-document-library' ) . '</option>' . $folders ) : '' )
        . ( $tags ? $select( 'tag', __( 'Tag', 'members-document-library' ), '<option value="">' . esc_html__( 'All', 'members-document-library' ) . '</option>' . $tags ) : '' )
        . $select( 'sort', __( 'Sort by', 'members-document-library' ), $sorts )
        . '<p class="mdl-submit"><button type="submit">' . esc_html__( 'Search', 'members-document-library' ) . '</button></p></div>'
        . '<p class="mdl-status" role="status">' . esc_html( $results['status'] ) . '</p>'
        . '<div class="mdl-results" tabindex="-1">' . $results['html'] . '</div></form>';
}

function members_document_library_option_html( int $value, string $label, int $count, int $selected ): string {
    return sprintf( '<option value="%d"%s>%s (%s)</option>', $value, selected( $value, $selected, false ), esc_html( $label ), esc_html( number_format_i18n( $count ) ) );
}

/** What a logged-in person sees depends on their roles, so it must not be saved for others. */
function members_document_library_prevent_caching(): void {
    if ( ! is_user_logged_in() ) {
        return;
    }
    if ( ! defined( 'DONOTCACHEPAGE' ) ) {
        define( 'DONOTCACHEPAGE', true );
    }
    if ( ! headers_sent() ) {
        nocache_headers();
    }
}

/* ---------- Where it appears ---------- */

add_shortcode( 'members_document_library', 'members_document_library_render' );

add_action( 'init', 'members_document_library_register_block' );
function members_document_library_register_block(): void {
    wp_register_style( 'members-document-library', plugins_url( 'assets/library.css', __DIR__ ), array(), MEMBERS_DOCUMENT_LIBRARY_VERSION );
    wp_register_script( 'members-document-library', plugins_url( 'assets/library.js', __DIR__ ), array(), MEMBERS_DOCUMENT_LIBRARY_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
    wp_localize_script( 'members-document-library', 'membersDocumentLibraryText', array( 'close' => __( 'Close', 'members-document-library' ) ) );
    register_block_type( dirname( __DIR__ ) . '/blocks/library', array( 'render_callback' => 'members_document_library_render_block' ) );
}

function members_document_library_render_block( $attributes ): string {
    return '<div ' . get_block_wrapper_attributes() . '>' . members_document_library_render( $attributes ) . '</div>';
}

/** Give the block a list of folders, without naming any that the author may not see. */
add_action( 'enqueue_block_editor_assets', 'members_document_library_block_folders' );
function members_document_library_block_folders(): void {
    // members_document_library_filter_terms() leaves out the others.
    $folder_ids = get_terms( array( 'taxonomy' => 'mdl_folder', 'hide_empty' => false, 'fields' => 'ids' ) );

    $list = static function ( int $parent, string $indent ) use ( &$list, $folder_ids ) {
        $found = array();
        foreach ( members_document_library_subfolders( $folder_ids, $parent, 0 ) as $folder ) {
            $found[] = array( 'value' => (string) $folder->term_id, 'label' => $indent . $folder->name );
            $found   = array_merge( $found, $list( $folder->term_id, $indent . '— ' ) );
        }
        return $found;
    };
    wp_add_inline_script(
        generate_block_asset_handle( 'members-document-library/library', 'editorScript' ),
        'window.membersDocumentLibraryFolders = ' . wp_json_encode( $list( 0, '' ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
        'before'
    );
}

/** Load the style in the page's head, and stop caching before the page starts, where possible. */
add_action( 'template_redirect', 'members_document_library_prepare_page' );
function members_document_library_prepare_page(): void {
    $post = is_singular() ? get_queried_object() : null;
    if ( ! $post instanceof WP_Post ) {
        return;
    }
    if ( 'mdl_document' === $post->post_type
        || has_shortcode( $post->post_content, 'members_document_library' )
        || has_block( 'members-document-library/library', $post ) ) {
        members_document_library_prevent_caching();
        add_action( 'wp_enqueue_scripts', static fn() => wp_enqueue_style( 'members-document-library' ) );
    }
}

add_action( 'rest_api_init', 'members_document_library_register_route' );
function members_document_library_register_route(): void {
    register_rest_route( 'members-document-library/v1', '/documents', array(
        'methods'             => 'GET',
        // Open to everyone, because the results only include what the person may see.
        'permission_callback' => '__return_true',
        'callback'            => static function ( WP_REST_Request $request ) {
            $params   = $request->get_query_params();
            $response = rest_ensure_response( members_document_library_results(
                members_document_library_options( $params ),
                members_document_library_clean_request( $params )
            ) );
            $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
            return $response;
        },
    ) );
}

/** Show the file on the document's own page, after its description. */
add_filter( 'the_content', 'members_document_library_document_page', 20 );
function members_document_library_document_page( $content ) {
    if ( ! is_singular( 'mdl_document' ) || is_feed() || doing_filter( 'get_the_excerpt' ) || get_the_ID() !== get_queried_object_id() ) {
        return $content;
    }
    $document = get_post();
    if ( post_password_required( $document )
        || ! members_document_library_user_can_view( get_current_user_id(), $document->ID )
        || ! members_document_library_file_path( $document->ID ) ) {
        return $content;
    }
    wp_enqueue_style( 'members-document-library' );
    wp_enqueue_script( 'members-document-library' );
    return $content . '<div class="mdl-document"><p class="mdl-details">' . esc_html( members_document_library_details( $document ) ) . '</p>'
        . members_document_library_buttons_html( $document ) . '</div>';
}
