<?php
namespace KitgenixDocumentManager\Admin;

defined( 'ABSPATH' ) || exit;

use function KitgenixDocumentManager\Core\kitgenix_document_manager_upload_dir;
use function KitgenixDocumentManager\Core\kitgenix_document_manager_ensure_upload_dir;
use function KitgenixDocumentManager\Core\kitgenix_document_manager_direct_access_status;

final class Site_Health {

    public static function init(): void {
        add_filter( 'site_status_tests', [ __CLASS__, 'register_tests' ] );
    }

    public static function register_tests( array $tests ): array {
        $tests['direct']['kitgenix_document_manager_uploads'] = [
            'label' => __( 'Kitgenix Document Manager uploads directory', 'kitgenix-document-manager' ),
            'test'  => [ __CLASS__, 'test_uploads_dir' ],
        ];

        $tests['direct']['kitgenix_document_manager_direct_access'] = [
            'label' => __( 'Kitgenix Document Manager direct file access', 'kitgenix-document-manager' ),
            'test'  => [ __CLASS__, 'test_direct_access' ],
        ];

        return $tests;
    }

    public static function test_direct_access(): array {
        $status = kitgenix_document_manager_direct_access_status();

        if ( ! $status['checked'] ) {
            return [
                'label'       => __( 'Could not determine whether documents can be downloaded directly', 'kitgenix-document-manager' ),
                'status'      => 'recommended',
                'badge'       => [
                    'label' => __( 'Kitgenix Document Manager', 'kitgenix-document-manager' ),
                    'color' => 'orange',
                ],
                'description' => sprintf(
                    '<p>%s</p>',
                    esc_html__( 'A loopback request to the uploads folder failed, so this could not be tested automatically. This can happen on local or firewalled sites and does not necessarily mean anything is wrong.', 'kitgenix-document-manager' )
                ),
                'actions'     => '',
                'test'        => 'kitgenix_document_manager_direct_access',
            ];
        }

        $exposed = ! empty( $status['exposed'] );

        $nginx_rule = sprintf(
            "location ^~ /wp-content/uploads/%s/ {\n    deny all;\n}",
            'kitgenix-document-manager'
        );

        return [
            'label'       => $exposed
                ? __( 'Documents can be downloaded directly, bypassing access rules', 'kitgenix-document-manager' )
                : __( 'Documents cannot be downloaded directly', 'kitgenix-document-manager' ),
            'status'      => $exposed ? 'critical' : 'good',
            'badge'       => [
                'label' => __( 'Kitgenix Document Manager', 'kitgenix-document-manager' ),
                'color' => $exposed ? 'red' : 'green',
            ],
            'description' => $exposed
                ? sprintf(
                    '<p>%s</p><pre>%s</pre>',
                    esc_html__( 'A file in the documents folder could be downloaded directly, bypassing this plugin\'s visibility, role and share-link checks. This is expected on servers (such as nginx) that do not honor the folder\'s .htaccess/web.config deny rules. Stored filenames are unguessable by default since 2.2.0, which limits the practical impact, but add a server-level rule like the one below for full protection.', 'kitgenix-document-manager' ),
                    esc_html( $nginx_rule )
                )
                : sprintf( '<p>%s</p>', esc_html__( 'A probe file in the documents folder could not be downloaded directly over HTTP.', 'kitgenix-document-manager' ) ),
            'actions'     => '',
            'test'        => 'kitgenix_document_manager_direct_access',
        ];
    }

    public static function test_uploads_dir(): array {
        $info = kitgenix_document_manager_upload_dir();
        $dir = (string) ( $info['dir'] ?? '' );

        // Use WP helper when available; if not, attempt to use WP_Filesystem
        // before falling back to is_writable(). We suppress the phpcs warning
        // for the fallback as it is guarded.
        $ok_writable = false;
        if ( function_exists( 'wp_is_writable' ) ) {
            $ok_writable = wp_is_writable( $dir );
        } else {
            if ( ! function_exists( 'WP_Filesystem' ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            global $wp_filesystem;
            if ( empty( $wp_filesystem ) ) {
                WP_Filesystem();
            }
            if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'is_writable' ) ) {
                $ok_writable = (bool) $wp_filesystem->is_writable( $dir );
            } else {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- guarded fallback.
                $ok_writable = is_writable( $dir );
            }
        }

        $ok = kitgenix_document_manager_ensure_upload_dir() && $dir && is_dir( $dir ) && $ok_writable;

        return [
            'label'       => $ok ? __( 'Uploads directory is writable', 'kitgenix-document-manager' ) : __( 'Uploads directory is not writable', 'kitgenix-document-manager' ),
            'status'      => $ok ? 'good' : 'critical',
            'badge'       => [
                'label' => __( 'Kitgenix Document Manager', 'kitgenix-document-manager' ),
                'color' => $ok ? 'green' : 'red',
            ],
            'description' => $dir
                ? sprintf( '<p>%s</p>', esc_html( $dir ) )
                : sprintf( '<p>%s</p>', esc_html__( 'Could not resolve uploads directory.', 'kitgenix-document-manager' ) ),
            'actions'     => '',
            'test'        => 'kitgenix_document_manager_uploads',
        ];
    }
}
