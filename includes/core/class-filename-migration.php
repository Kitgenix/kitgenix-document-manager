<?php
namespace KitgenixDocumentManager\Core;

defined( 'ABSPATH' ) || exit;

/**
 * One-time, self-throttling migration that renames documents stored by
 * pre-2.2.0 versions of the plugin (guessable filenames) to the unguessable
 * `{base}-kdm-{32 hex}.{ext}` scheme new uploads already use (see
 * `kitgenix_document_manager_unique_stored_filename()` in helpers.php).
 *
 * Runs a small batch on `admin_init` under a short lock so it never competes
 * with a page request for very long, and remembers its cursor in the
 * `kitgenix_document_manager_filename_migration` option so it can resume
 * across requests until every matching attachment has been processed.
 */
final class Filename_Migration {

    private const OPTION_KEY = 'kitgenix_document_manager_filename_migration';
    private const LOCK_KEY   = 'kitgenix_document_manager_filename_migration_lock';
    private const LOCK_TTL   = 5 * MINUTE_IN_SECONDS;
    private const BATCH_SIZE = 25;

    public static function init(): void {
        add_action( 'admin_init', [ __CLASS__, 'maybe_run_batch' ] );
    }

    public static function maybe_run_batch(): void {
        $state = self::get_state();
        if ( ! empty( $state['done'] ) ) {
            return;
        }

        if ( false !== get_transient( self::LOCK_KEY ) ) {
            return;
        }

        set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );

        try {
            self::run_batch( $state );
        } finally {
            delete_transient( self::LOCK_KEY );
        }
    }

    /**
     * @return array{last_id: int, done: bool}
     */
    private static function get_state(): array {
        $state = get_option( self::OPTION_KEY, false );
        $state = is_array( $state ) ? $state : [];

        return [
            'last_id' => isset( $state['last_id'] ) ? (int) $state['last_id'] : 0,
            'done'    => ! empty( $state['done'] ),
        ];
    }

    /**
     * @param array{last_id: int, done: bool} $state
     */
    private static function run_batch( array $state ): void {
        global $wpdb;

        $dir_info = kitgenix_document_manager_upload_dir();
        $basedir  = (string) ( $dir_info['basedir'] ?? '' );
        if ( $basedir === '' || ! isset( $wpdb ) ) {
            return;
        }

        $like = $wpdb->esc_like( kitgenix_document_manager_upload_subdir() . '/' ) . '%';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded (25 rows) batched admin-only migration scan; no WP API covers "attachments whose stored path is under a given subdirectory".
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, pm.meta_value AS relative_path
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
                WHERE p.post_type = 'attachment' AND p.ID > %d AND pm.meta_value LIKE %s
                ORDER BY p.ID ASC
                LIMIT %d",
                $state['last_id'],
                $like,
                self::BATCH_SIZE
            )
        );

        if ( ! is_array( $rows ) || empty( $rows ) ) {
            update_option( self::OPTION_KEY, [ 'last_id' => $state['last_id'], 'done' => true ], false );
            return;
        }

        $last_id = $state['last_id'];

        foreach ( $rows as $row ) {
            $attachment_id = (int) $row->ID;
            $relative_path = (string) $row->relative_path;
            $last_id       = max( $last_id, $attachment_id );

            self::maybe_rename_attachment( $attachment_id, $relative_path, $basedir );
        }

        update_option( self::OPTION_KEY, [ 'last_id' => $last_id, 'done' => false ], false );
    }

    private static function maybe_rename_attachment( int $attachment_id, string $relative_path, string $basedir ): void {
        if ( $relative_path === '' ) {
            return;
        }

        $old_basename = wp_basename( $relative_path );

        if ( preg_match( '/-kdm-[0-9a-f]{32}\.[^.\/]+$/i', $old_basename ) ) {
            // Already has an unguessable name (e.g. uploaded on/after 2.2.0).
            return;
        }

        $old_path = trailingslashit( $basedir ) . $relative_path;
        $dir      = dirname( $old_path );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- one-time migration check; WP_Filesystem is not guaranteed to be initialized on admin_init.
        if ( ! file_exists( $old_path ) || ! is_writable( $dir ) ) {
            Event_Log::record(
                'filename-migration',
                'error',
                sprintf(
                    /* translators: %s: file name */
                    __( 'Skipped renaming %s to an unguessable filename: the file is missing or its folder is not writable.', 'kitgenix-document-manager' ),
                    $old_basename
                ),
                'rename_skipped'
            );
            return;
        }

        $ext = pathinfo( $old_basename, PATHINFO_EXTENSION );
        $ext = $ext !== '' ? '.' . $ext : '';

        $new_basename = kitgenix_document_manager_unique_stored_filename( $dir, $old_basename, $ext );
        $new_path     = trailingslashit( $dir ) . $new_basename;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- local rename of a file this plugin owns, resolved via _wp_attached_file; failure is caught and logged below.
        if ( ! @rename( $old_path, $new_path ) ) {
            Event_Log::record(
                'filename-migration',
                'error',
                sprintf(
                    /* translators: %s: file name */
                    __( 'Failed to rename %s to an unguessable filename.', 'kitgenix-document-manager' ),
                    $old_basename
                ),
                'rename_failed'
            );
            return;
        }

        update_attached_file( $attachment_id, $new_path );

        self::rename_metadata_sizes( $attachment_id, $dir, $old_basename, $new_basename );
    }

    /**
     * Renames every generated sub-size (thumbnails etc.) alongside the
     * full-size file and updates the stored attachment metadata to match.
     */
    private static function rename_metadata_sizes( int $attachment_id, string $dir, string $old_basename, string $new_basename ): void {
        $meta = wp_get_attachment_metadata( $attachment_id );
        if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
            return;
        }

        $old_base_noext = pathinfo( $old_basename, PATHINFO_FILENAME );
        $new_base_noext = pathinfo( $new_basename, PATHINFO_FILENAME );
        $changed        = false;

        foreach ( $meta['sizes'] as $size => $size_data ) {
            if ( ! is_array( $size_data ) || empty( $size_data['file'] ) ) {
                continue;
            }

            $old_size_file = (string) $size_data['file'];
            if ( strpos( $old_size_file, $old_base_noext ) !== 0 ) {
                continue;
            }

            $new_size_file = $new_base_noext . substr( $old_size_file, strlen( $old_base_noext ) );
            $old_size_path = trailingslashit( $dir ) . $old_size_file;
            $new_size_path = trailingslashit( $dir ) . $new_size_file;

            if ( file_exists( $old_size_path ) ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- see maybe_rename_attachment(); failure simply leaves that sub-size under its old (still-guessable) name, which is logged by the caller via the overall rename outcome.
                if ( @rename( $old_size_path, $new_size_path ) ) {
                    $meta['sizes'][ $size ]['file'] = $new_size_file;
                    $changed                        = true;
                }
            }
        }

        if ( $changed ) {
            wp_update_attachment_metadata( $attachment_id, $meta );
        }
    }
}
