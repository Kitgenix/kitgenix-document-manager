<?php
namespace KitgenixDocumentManager\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Searchable, filterable public document library.
 *
 * Shortcode: [kitgenix_document_manager_library]
 *
 * Lists every live document the *current visitor* passes the access check
 * for. Restricted, private, scheduled, archived and expired documents are
 * never included, and the category/file-type filter options are built only
 * from documents already visible, so the library never discloses that a
 * protected document (or its category) exists.
 *
 * Filtering is a plain GET form so it works without JavaScript; public.js
 * progressively enhances it to update results in place.
 */
final class Library {

    public const SHORTCODE = 'kitgenix_document_manager_library';

    private const SORTS = [ 'title', 'newest', 'updated' ];

    /** Per-request counter so several libraries on one page don't share query params. */
    private static int $instance = 0;

    public static function init(): void {
        add_shortcode( self::SHORTCODE, [ __CLASS__, 'render' ] );
    }

    public static function render( $atts ): string {
        $atts = shortcode_atts(
            [
                'category'             => '',
                'per_page'             => '12',
                'columns'              => '4',
                'orderby'              => 'title',
                'show_search'          => 'yes',
                'show_category_filter' => 'yes',
                'show_type_filter'     => 'yes',
                'show_sort'            => 'yes',
                'empty_message'        => '',

                // Card presentation overrides (same as the document card shortcode).
                'button_label'         => '',
                'button_style'         => '',
                'image_size'           => '',
                'meta_align'           => '',
                'button_align'         => '',
                'new_tab'              => '',
                'show_type'            => '',
                'show_size'            => '',
                'show_description'     => '',
            ],
            (array) $atts,
            self::SHORTCODE
        );

        self::$instance++;
        $instance = self::$instance;
        $prefix   = $instance === 1 ? 'kdm_' : 'kdm' . $instance . '_';

        $per_page = absint( $atts['per_page'] );
        if ( $per_page < 1 || $per_page > 100 ) {
            $per_page = 12;
        }

        $columns = absint( $atts['columns'] );
        if ( $columns < 1 || $columns > 6 ) {
            $columns = 4;
        }

        $default_sort = sanitize_key( (string) $atts['orderby'] );
        if ( ! in_array( $default_sort, self::SORTS, true ) ) {
            $default_sort = 'title';
        }

        $show_search   = self::is_truthy( (string) $atts['show_search'] );
        $show_category = self::is_truthy( (string) $atts['show_category_filter'] );
        $show_type     = self::is_truthy( (string) $atts['show_type_filter'] );
        $show_sort     = self::is_truthy( (string) $atts['show_sort'] );

        // Scope the library to one or more categories (slugs), including children.
        $scope_term_ids = self::resolve_scope_terms( (string) $atts['category'] );
        // A category was requested but none exist – show nothing rather than everything.
        $scope_missing = trim( (string) $atts['category'] ) !== '' && empty( $scope_term_ids );

        // Current request state. Filters are read-only GET params; no nonce is
        // needed (nothing is changed) and every value is validated below.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $search = isset( $_GET[ $prefix . 'q' ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $prefix . 'q' ] ) ) : '';
        $cat    = isset( $_GET[ $prefix . 'cat' ] ) ? sanitize_title( wp_unslash( (string) $_GET[ $prefix . 'cat' ] ) ) : '';
        $type   = isset( $_GET[ $prefix . 'type' ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $prefix . 'type' ] ) ) : '';
        $sort   = isset( $_GET[ $prefix . 'sort' ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $prefix . 'sort' ] ) ) : '';
        $page   = isset( $_GET[ $prefix . 'pg' ] ) ? absint( wp_unslash( (string) $_GET[ $prefix . 'pg' ] ) ) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $search = function_exists( 'mb_substr' ) ? mb_substr( $search, 0, 100 ) : substr( $search, 0, 100 );
        if ( ! $show_search ) {
            $search = '';
        }
        if ( ! $show_category ) {
            $cat = '';
        }
        if ( ! $show_type ) {
            $type = '';
        }
        if ( ! $show_sort || ! in_array( $sort, self::SORTS, true ) ) {
            $sort = $default_sort;
        }
        $page = max( 1, $page );

        $documents = $scope_missing ? [] : self::get_visible_documents( $scope_term_ids );

        // Filter options come only from documents this visitor can already see.
        $type_options = [];
        $used_terms   = [];
        foreach ( $documents as $doc ) {
            if ( $show_type && $doc['ext'] !== '' ) {
                $type_options[ $doc['ext'] ] = strtoupper( $doc['ext'] );
            }
            foreach ( $doc['term_ids'] as $term_id ) {
                $used_terms[ $term_id ] = true;
            }
        }
        ksort( $type_options );
        $category_options = $show_category ? self::build_category_options( array_keys( $used_terms ), $scope_term_ids ) : [];

        // Ignore a category/type that isn't offered (stale or hand-edited URL).
        $cat_term_ids = [];
        if ( $cat !== '' ) {
            $selected = null;
            foreach ( $category_options as $option ) {
                if ( $option['slug'] === $cat ) {
                    $selected = $option;
                    break;
                }
            }
            if ( $selected === null ) {
                $cat = '';
            } else {
                $children     = get_term_children( (int) $selected['id'], CPT::TAXONOMY_CATEGORY );
                $cat_term_ids = array_merge( [ (int) $selected['id'] ], is_array( $children ) ? array_map( 'intval', $children ) : [] );
            }
        }
        if ( $type !== '' && ! isset( $type_options[ $type ] ) ) {
            $type = '';
        }

        $matches = array_values(
            array_filter(
                $documents,
                static function ( array $doc ) use ( $search, $cat_term_ids, $type ): bool {
                    if ( $type !== '' && $doc['ext'] !== $type ) {
                        return false;
                    }
                    if ( ! empty( $cat_term_ids ) && ! array_intersect( $doc['term_ids'], $cat_term_ids ) ) {
                        return false;
                    }
                    if ( $search !== '' ) {
                        $haystack = $doc['title'] . ' ' . $doc['description'];
                        $found    = function_exists( 'mb_stripos' ) ? mb_stripos( $haystack, $search ) : stripos( $haystack, $search );
                        if ( $found === false ) {
                            return false;
                        }
                    }
                    return true;
                }
            )
        );

        usort(
            $matches,
            static function ( array $a, array $b ) use ( $sort ): int {
                if ( $sort === 'newest' ) {
                    return $b['date'] <=> $a['date'];
                }
                if ( $sort === 'updated' ) {
                    return $b['modified'] <=> $a['modified'];
                }
                return strnatcasecmp( $a['title'], $b['title'] );
            }
        );

        $total       = count( $matches );
        $total_pages = max( 1, (int) ceil( $total / $per_page ) );
        $page        = min( $page, $total_pages );
        $page_items  = array_slice( $matches, ( $page - 1 ) * $per_page, $per_page );

        Shortcode::ensure_public_styles();
        self::ensure_public_script();

        $opts = Shortcode::resolve_card_options( (array) $atts );

        $cards = '';
        foreach ( $page_items as $doc ) {
            $cards .= Shortcode::render_card( $doc['post'], $doc['slug'], $opts );
        }

        $is_filtered = $search !== '' || $cat !== '' || $type !== '';
        $base_url    = self::current_url_without( $prefix );

        $id = 'kitgenix-dm-library-' . $instance;

        $html  = '<div class="kitgenix-document-manager-library" id="' . esc_attr( $id ) . '" data-kitgenix-dm-library="' . esc_attr( (string) $instance ) . '" style="' . esc_attr( '--kitgenix-document-manager-columns:' . $columns . ';' ) . '">';
        $html .= self::render_form( $prefix, $id, $base_url, $search, $cat, $type, $sort, $default_sort, $show_search, $show_sort, $category_options, $type_options );

        $html .= '<p class="kitgenix-document-manager-library__status" role="status" aria-live="polite">' . esc_html( self::status_text( $total, $page, $per_page, $is_filtered ) ) . '</p>';

        if ( $cards === '' ) {
            $empty = trim( (string) $atts['empty_message'] );
            if ( $empty === '' ) {
                $empty = $is_filtered
                    ? __( 'No documents match your search. Try different keywords or clear the filters.', 'kitgenix-document-manager' )
                    : __( 'There are no documents available right now.', 'kitgenix-document-manager' );
            }
            $html .= '<p class="kitgenix-document-manager-library__empty">' . esc_html( $empty ) . '</p>';
        } else {
            $html .= '<div class="kitgenix-document-manager-cards kitgenix-document-manager-library__results">' . $cards . '</div>';
        }

        $html .= self::render_pagination( $prefix, $id, $page, $total_pages );
        $html .= '</div>';

        return $html;
    }

    /**
     * Collect every published, live document the current visitor may access.
     *
     * @param int[] $scope_term_ids Restrict to these categories (and children); empty = all.
     * @return array<int,array{post:\WP_Post,slug:string,title:string,description:string,ext:string,term_ids:int[],date:int,modified:int}>
     */
    private static function get_visible_documents( array $scope_term_ids ): array {
        $args = [
            'post_type'              => CPT::POST_TYPE,
            'post_status'            => 'publish',
            /**
             * Filters the maximum number of documents the library considers.
             * Access is evaluated per document in PHP, so this bounds the work done per page view.
             *
             * @param int $limit Default 500.
             */
            'posts_per_page'         => max( 1, (int) apply_filters( 'kitgenix_document_manager_library_query_limit', 500 ) ),
            'orderby'                => 'title',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => true,
            'suppress_filters'       => false,
        ];

        if ( ! empty( $scope_term_ids ) ) {
            $args['tax_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
                [
                    'taxonomy'         => CPT::TAXONOMY_CATEGORY,
                    'field'            => 'term_id',
                    'terms'            => $scope_term_ids,
                    'include_children' => true,
                ],
            ];
        }

        /**
         * Filters the WP_Query arguments used to gather library documents.
         * Every result is still access-checked individually afterwards.
         *
         * @param array $args WP_Query arguments.
         */
        $args = (array) apply_filters( 'kitgenix_document_manager_library_query_args', $args );

        $query = new \WP_Query( $args );
        $docs  = [];

        // A listing must reflect what the visitor can browse, never what a
        // signed share link in the current URL happens to unlock. Hide the
        // share params from the access check for the duration of the loop.
        $share_keys  = [ 'kitgenix_dm_share', 'kitgenix_dm_expires', 'kitgenix_dm_sig' ];
        $share_saved = [];
        foreach ( $share_keys as $key ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( array_key_exists( $key, $_GET ) ) {
                $share_saved[ $key ] = $_GET[ $key ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
                unset( $_GET[ $key ] );
            }
        }

        foreach ( $query->posts as $post ) {
            if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== CPT::POST_TYPE || $post->post_status !== 'publish' ) {
                continue;
            }

            $document_id   = (int) $post->ID;
            $attachment_id = (int) get_post_meta( $document_id, '_kitgenix_document_manager_current_attachment_id', true );
            if ( $attachment_id <= 0 ) {
                continue;
            }

            $access = kitgenix_document_manager_evaluate_document_access(
                $document_id,
                [
                    'surface' => 'listing',
                ]
            );
            if ( empty( $access['allowed'] ) ) {
                continue;
            }

            $file = get_attached_file( $attachment_id );
            $ext  = is_string( $file ) && $file !== '' ? sanitize_key( strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) ) : '';

            $terms    = get_the_terms( $post, CPT::TAXONOMY_CATEGORY );
            $term_ids = is_array( $terms ) ? array_map( static fn( $t ) => (int) $t->term_id, $terms ) : [];

            $docs[] = [
                'post'        => $post,
                'slug'        => (string) $post->post_name,
                'title'       => (string) get_the_title( $post ),
                'description' => (string) get_post_meta( $document_id, '_kitgenix_document_manager_description', true ),
                'ext'         => $ext,
                'term_ids'    => $term_ids,
                'date'        => (int) get_post_time( 'U', true, $post ),
                'modified'    => (int) get_post_modified_time( 'U', true, $post ),
            ];
        }

        foreach ( $share_saved as $key => $value ) {
            $_GET[ $key ] = $value;
        }

        return $docs;
    }

    /**
     * @return int[] Term IDs for the comma-separated category slugs.
     */
    private static function resolve_scope_terms( string $raw ): array {
        $raw = trim( $raw );
        if ( $raw === '' ) {
            return [];
        }

        $ids = [];
        foreach ( preg_split( '/\s*,\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $slug ) {
            $term = get_term_by( 'slug', sanitize_title( (string) $slug ), CPT::TAXONOMY_CATEGORY );
            if ( $term instanceof \WP_Term ) {
                $ids[] = (int) $term->term_id;
            }
        }

        return array_values( array_unique( $ids ) );
    }

    /**
     * Build a hierarchical list of categories that contain at least one
     * visible document (plus their ancestors, so parents stay selectable).
     *
     * @param int[] $used_term_ids
     * @param int[] $scope_term_ids
     * @return array<int,array{id:int,slug:string,name:string,depth:int}>
     */
    private static function build_category_options( array $used_term_ids, array $scope_term_ids ): array {
        if ( empty( $used_term_ids ) ) {
            return [];
        }

        $terms = get_terms(
            [
                'taxonomy'   => CPT::TAXONOMY_CATEGORY,
                'hide_empty' => false,
            ]
        );
        if ( ! is_array( $terms ) || empty( $terms ) ) {
            return [];
        }

        $by_id    = [];
        $children = [];
        foreach ( $terms as $term ) {
            $by_id[ (int) $term->term_id ]       = $term;
            $children[ (int) $term->parent ][] = (int) $term->term_id;
        }

        $include = [];
        foreach ( $used_term_ids as $term_id ) {
            $current = (int) $term_id;
            while ( $current > 0 && isset( $by_id[ $current ] ) && ! isset( $include[ $current ] ) ) {
                $include[ $current ] = true;
                $current             = (int) $by_id[ $current ]->parent;
            }
        }

        // When the library is scoped, only offer the scope terms and their descendants.
        $roots = [ 0 ];
        if ( ! empty( $scope_term_ids ) ) {
            $roots = [];
            foreach ( $scope_term_ids as $scope_id ) {
                if ( isset( $by_id[ $scope_id ] ) ) {
                    $roots[] = (int) $by_id[ $scope_id ]->parent;
                }
            }
            $roots = array_values( array_unique( $roots ) );
        }

        $options = [];
        $walk    = static function ( int $parent, int $depth ) use ( &$walk, &$options, $children, $by_id, $include, $scope_term_ids ): void {
            $ids = $children[ $parent ] ?? [];
            usort( $ids, static fn( int $a, int $b ): int => strnatcasecmp( $by_id[ $a ]->name, $by_id[ $b ]->name ) );
            foreach ( $ids as $id ) {
                if ( ! isset( $include[ $id ] ) ) {
                    continue;
                }
                // At a scoped root level, skip siblings that aren't in scope.
                if ( $depth === 0 && ! empty( $scope_term_ids ) && ! in_array( $id, $scope_term_ids, true ) ) {
                    continue;
                }
                $options[] = [
                    'id'    => $id,
                    'slug'  => (string) $by_id[ $id ]->slug,
                    'name'  => (string) $by_id[ $id ]->name,
                    'depth' => $depth,
                ];
                $walk( $id, $depth + 1 );
            }
        };

        foreach ( $roots as $root ) {
            $walk( $root, 0 );
        }

        return $options;
    }

    private static function render_form( string $prefix, string $id, string $base_url, string $search, string $cat, string $type, string $sort, string $default_sort, bool $show_search, bool $show_sort, array $category_options, array $type_options ): string {
        $has_controls = $show_search || $show_sort || ! empty( $category_options ) || count( $type_options ) > 1;
        if ( ! $has_controls ) {
            return '';
        }

        $html = '<form class="kitgenix-document-manager-library__filters" method="get" action="' . esc_url( $base_url ) . '#' . esc_attr( $id ) . '" role="search" aria-label="' . esc_attr__( 'Filter documents', 'kitgenix-document-manager' ) . '">';

        // Preserve unrelated query args (e.g. ?page_id= on plain permalinks,
        // or another library's filters) because a GET form replaces the query string.
        $html .= self::render_preserved_query_args( $prefix );

        if ( $show_search ) {
            $html .= '<div class="kitgenix-document-manager-library__field kitgenix-document-manager-library__field--search">'
                . '<label for="' . esc_attr( $id . '-q' ) . '">' . esc_html__( 'Search documents', 'kitgenix-document-manager' ) . '</label>'
                . '<input type="search" id="' . esc_attr( $id . '-q' ) . '" name="' . esc_attr( $prefix . 'q' ) . '" value="' . esc_attr( $search ) . '" maxlength="100" autocomplete="off" placeholder="' . esc_attr__( 'Search by title or description…', 'kitgenix-document-manager' ) . '" />'
                . '</div>';
        }

        if ( ! empty( $category_options ) ) {
            $html .= '<div class="kitgenix-document-manager-library__field">'
                . '<label for="' . esc_attr( $id . '-cat' ) . '">' . esc_html__( 'Category', 'kitgenix-document-manager' ) . '</label>'
                . '<select id="' . esc_attr( $id . '-cat' ) . '" name="' . esc_attr( $prefix . 'cat' ) . '">'
                . '<option value="">' . esc_html__( 'All categories', 'kitgenix-document-manager' ) . '</option>';
            foreach ( $category_options as $option ) {
                $html .= '<option value="' . esc_attr( $option['slug'] ) . '"' . selected( $cat, $option['slug'], false ) . '>'
                    . esc_html( str_repeat( '2.2.0 – 30 October 2026 ', (int) $option['depth'] ) . $option['name'] )
                    . '</option>';
            }
            $html .= '</select></div>';
        }

        if ( count( $type_options ) > 1 ) {
            $html .= '<div class="kitgenix-document-manager-library__field">'
                . '<label for="' . esc_attr( $id . '-type' ) . '">' . esc_html__( 'File type', 'kitgenix-document-manager' ) . '</label>'
                . '<select id="' . esc_attr( $id . '-type' ) . '" name="' . esc_attr( $prefix . 'type' ) . '">'
                . '<option value="">' . esc_html__( 'All types', 'kitgenix-document-manager' ) . '</option>';
            foreach ( $type_options as $value => $label ) {
                $html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $type, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
            }
            $html .= '</select></div>';
        }

        if ( $show_sort ) {
            $sort_labels = [
                'title'   => __( 'Title (A–Z)', 'kitgenix-document-manager' ),
                'newest'  => __( 'Newest first', 'kitgenix-document-manager' ),
                'updated' => __( 'Recently updated', 'kitgenix-document-manager' ),
            ];
            $html .= '<div class="kitgenix-document-manager-library__field">'
                . '<label for="' . esc_attr( $id . '-sort' ) . '">' . esc_html__( 'Sort by', 'kitgenix-document-manager' ) . '</label>'
                . '<select id="' . esc_attr( $id . '-sort' ) . '" name="' . esc_attr( $prefix . 'sort' ) . '" data-default="' . esc_attr( $default_sort ) . '">';
            foreach ( $sort_labels as $value => $label ) {
                $html .= '<option value="' . esc_attr( $value ) . '"' . selected( $sort, $value, false ) . '>' . esc_html( $label ) . '</option>';
            }
            $html .= '</select></div>';
        }

        $html .= '<div class="kitgenix-document-manager-library__actions">'
            . '<button type="submit" class="kitgenix-document-manager-library__submit">' . esc_html__( 'Apply', 'kitgenix-document-manager' ) . '</button>';
        if ( $search !== '' || $cat !== '' || $type !== '' ) {
            $html .= '<a class="kitgenix-document-manager-library__reset" href="' . esc_url( $base_url . '#' . $id ) . '">' . esc_html__( 'Clear filters', 'kitgenix-document-manager' ) . '</a>';
        }
        $html .= '</div>';

        $html .= '</form>';

        return $html;
    }

    private static function render_pagination( string $prefix, string $id, int $page, int $total_pages ): string {
        if ( $total_pages <= 1 ) {
            return '';
        }

        $link = static function ( int $target ) use ( $prefix, $id ): string {
            $url = $target > 1
                ? add_query_arg( $prefix . 'pg', $target )
                : remove_query_arg( $prefix . 'pg' );
            return esc_url( $url . '#' . $id );
        };

        $html = '<nav class="kitgenix-document-manager-library__pagination" aria-label="' . esc_attr__( 'Documents pages', 'kitgenix-document-manager' ) . '"><ul>';

        if ( $page > 1 ) {
            $html .= '<li><a href="' . $link( $page - 1 ) . '" rel="prev">' . esc_html__( 'Previous', 'kitgenix-document-manager' ) . '</a></li>';
        }

        // Compact window: first, last, current ± 1, with ellipses between.
        $last_shown = 0;
        for ( $i = 1; $i <= $total_pages; $i++ ) {
            if ( $i !== 1 && $i !== $total_pages && abs( $i - $page ) > 1 ) {
                continue;
            }
            if ( $last_shown && $i - $last_shown > 1 ) {
                $html .= '<li class="kitgenix-document-manager-library__ellipsis" aria-hidden="true">…</li>';
            }
            if ( $i === $page ) {
                $html .= '<li><span aria-current="page">' . esc_html( number_format_i18n( $i ) ) . '</span></li>';
            } else {
                /* translators: %s: page number. */
                $html .= '<li><a href="' . $link( $i ) . '" aria-label="' . esc_attr( sprintf( __( 'Page %s', 'kitgenix-document-manager' ), number_format_i18n( $i ) ) ) . '">' . esc_html( number_format_i18n( $i ) ) . '</a></li>';
            }
            $last_shown = $i;
        }

        if ( $page < $total_pages ) {
            $html .= '<li><a href="' . $link( $page + 1 ) . '" rel="next">' . esc_html__( 'Next', 'kitgenix-document-manager' ) . '</a></li>';
        }

        $html .= '</ul></nav>';

        return $html;
    }

    private static function status_text( int $total, int $page, int $per_page, bool $is_filtered ): string {
        if ( $total === 0 ) {
            return $is_filtered ? __( 'No matching documents.', 'kitgenix-document-manager' ) : __( 'No documents.', 'kitgenix-document-manager' );
        }

        $from = ( $page - 1 ) * $per_page + 1;
        $to   = min( $total, $page * $per_page );

        return sprintf(
            /* translators: 1: first result number, 2: last result number, 3: total number of documents. */
            _n( 'Showing %1$s–%2$s of %3$s document', 'Showing %1$s–%2$s of %3$s documents', $total, 'kitgenix-document-manager' ),
            number_format_i18n( $from ),
            number_format_i18n( $to ),
            number_format_i18n( $total )
        );
    }

    /**
     * Current URL with this instance's params (and the pager) removed.
     */
    private static function current_url_without( string $prefix ): string {
        return remove_query_arg( [ $prefix . 'q', $prefix . 'cat', $prefix . 'type', $prefix . 'sort', $prefix . 'pg' ] );
    }

    private static function render_preserved_query_args( string $prefix ): string {
        $html = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; values are only echoed back escaped.
        foreach ( (array) $_GET as $key => $value ) {
            $key = (string) $key;
            if ( strpos( $key, $prefix ) === 0 || ! is_scalar( $value ) ) {
                continue;
            }
            // Never carry a signed share link onto a listing page.
            if ( strpos( $key, 'kitgenix_dm_' ) === 0 ) {
                continue;
            }
            $html .= '<input type="hidden" name="' . esc_attr( sanitize_text_field( $key ) ) . '" value="' . esc_attr( sanitize_text_field( wp_unslash( (string) $value ) ) ) . '" />';
        }

        return $html;
    }

    private static function is_truthy( string $value ): bool {
        return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'y', 'on' ], true );
    }

    public static function ensure_public_script(): void {
        if ( ! function_exists( 'wp_enqueue_script' ) ) {
            return;
        }

        if ( function_exists( 'wp_script_is' ) && ! wp_script_is( 'kitgenix-document-manager-public', 'registered' ) ) {
            $ver     = defined( 'KITGENIX_DOCUMENT_MANAGER_VERSION' ) ? (string) KITGENIX_DOCUMENT_MANAGER_VERSION : '2.2.0';
            $js_file = defined( 'KITGENIX_DOCUMENT_MANAGER_DIR' ) ? (string) KITGENIX_DOCUMENT_MANAGER_DIR . 'assets/js/public.js' : '';
            $js_ver  = ( $js_file && file_exists( $js_file ) ) ? (string) filemtime( $js_file ) : $ver;

            wp_register_script(
                'kitgenix-document-manager-public',
                defined( 'KITGENIX_DOCUMENT_MANAGER_FILE' ) ? plugins_url( 'assets/js/public.js', KITGENIX_DOCUMENT_MANAGER_FILE ) : '',
                [],
                $js_ver,
                [
                    'in_footer' => true,
                    'strategy'  => 'defer',
                ]
            );
        }

        wp_enqueue_script( 'kitgenix-document-manager-public' );
    }
}
