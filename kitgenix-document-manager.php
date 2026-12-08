<?php
/**
 * Plugin Name:       Kitgenix Document Manager
 * Plugin URI:        https://wordpress.org/plugins/kitgenix-document-manager/
 * Author Plugin URI: https://kitgenix.com/plugins/kitgenix-document-manager
 * Documentation URI: https://kitgenix.com/plugins/kitgenix-document-manager/documentation
 * Support URI:       https://wordpress.org/support/plugin/kitgenix-document-manager/
 * Author Support URI: https://kitgenix.com/plugins/kitgenix-document-manager/support
 * Feature Request URI: https://kitgenix.com/plugins/kitgenix-document-manager/feature-request
 * Description:       Manage document downloads with stable links, granular access, lifecycle scheduling, and usage analytics.
 * Version:           2.3.0
 * Requires at least: 6.0
 * Requires PHP:      8.2
 * Author:            Kitgenix
 * Author URI:        https://kitgenix.com/
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       kitgenix-document-manager
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

// Shared Kitgenix admin: the Kitgenix menu, the hub page and the shared admin UI
// strings. The newest copy among active Kitgenix plugins is the one that loads.
require_once __DIR__ . '/includes/kitgenix-hub.php';

if ( ! function_exists( 'kitgenix_document_manager_register_admin_ui_style' ) ) {
    function kitgenix_document_manager_register_admin_ui_style(): void {
        if ( ! is_admin() ) {
            return;
        }

        if ( function_exists( 'wp_style_is' ) && wp_style_is( 'kitgenix-document-manager-admin-ui', 'registered' ) ) {
            return;
        }

        $ver      = defined( 'KITGENIX_DOCUMENT_MANAGER_VERSION' ) ? (string) KITGENIX_DOCUMENT_MANAGER_VERSION : '2.3.0';
        $css_file = plugin_dir_path( __FILE__ ) . 'assets/css/kitgenix-admin-ui.css';
        $css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : $ver;

        wp_register_style( 'kitgenix-document-manager-admin-ui', plugins_url( 'assets/css/kitgenix-admin-ui.css', __FILE__ ), [], $css_ver );
    }
}
add_action( 'admin_enqueue_scripts', 'kitgenix_document_manager_register_admin_ui_style', 5 );

// -----------------------------------------------------------------------------
// Constants (guarded)
// -----------------------------------------------------------------------------
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_VERSION' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_VERSION', '2.3.0' );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_FILE' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_FILE', __FILE__ );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_DIR' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_URL' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR', KITGENIX_DOCUMENT_MANAGER_DIR . 'includes/' );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_ASSETS_URL' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_ASSETS_URL', KITGENIX_DOCUMENT_MANAGER_URL . 'assets/' ); // trailing slash
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_TEXT_DOMAIN' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_TEXT_DOMAIN', 'kitgenix-document-manager' );
}
if ( ! defined( 'KITGENIX_DOCUMENT_MANAGER_OPTION_NAME' ) ) {
    define( 'KITGENIX_DOCUMENT_MANAGER_OPTION_NAME', 'kitgenix_document_manager_settings' );
}

// -----------------------------------------------------------------------------
// Requires
// -----------------------------------------------------------------------------
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/helpers.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-event-log.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-capabilities.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-cpt.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-uploader.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-endpoint.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-attachment-guard.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-lifecycle.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-script-handler.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-shortcode.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-library.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-rest.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'core/class-filename-migration.php';

require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-admin-menu.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-admin-options.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-admin-columns.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-document-metabox.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-settings-ui.php';
require_once KITGENIX_DOCUMENT_MANAGER_INCLUDES_DIR . 'admin/class-site-health.php';

// -----------------------------------------------------------------------------
// Bootstrap
// -----------------------------------------------------------------------------
add_action( 'plugins_loaded', static function (): void {
    // Translations are loaded automatically for plugins hosted on WordPress.org;
    // explicit load_plugin_textdomain() is discouraged and not required.

    \KitgenixDocumentManager\Core\Capabilities::init();
    \KitgenixDocumentManager\Core\CPT::init();
    \KitgenixDocumentManager\Core\Endpoint::init();
    \KitgenixDocumentManager\Core\Attachment_Guard::init();
    \KitgenixDocumentManager\Core\Lifecycle::init();
    \KitgenixDocumentManager\Core\Event_Log::init();
    \KitgenixDocumentManager\Core\Script_Handler::init();
    \KitgenixDocumentManager\Core\Shortcode::init();
    \KitgenixDocumentManager\Core\Library::init();
    \KitgenixDocumentManager\Core\Rest::init();

    kitgenix_document_manager_maybe_upgrade();

    if ( is_admin() ) {
        // Ensure caps exist even after plugin updates.
        \KitgenixDocumentManager\Core\Capabilities::add_caps();
        \KitgenixDocumentManager\Admin\Admin_Options::init();
        \KitgenixDocumentManager\Admin\Settings_UI::init();
        \KitgenixDocumentManager\Admin\Site_Health::init();
        \KitgenixDocumentManager\Core\Filename_Migration::init();
    }
} );

// -----------------------------------------------------------------------------
// Idempotent upgrade routine (1.x -> 2.0.0 and beyond)
// -----------------------------------------------------------------------------
if ( ! function_exists( 'kitgenix_document_manager_maybe_upgrade' ) ) {
    /**
     * Runs on every request (cheap: a single option read) and only performs
     * work when the stored data-shape version is behind the code's version.
     * Safe to run repeatedly; never deletes documents, versions, or files.
     */
    function kitgenix_document_manager_maybe_upgrade(): void {
        $option_key = 'kitgenix_document_manager_db_version';
        $current    = (string) get_option( $option_key, '' );
        $target     = \KitgenixDocumentManager\Core\kitgenix_document_manager_db_version();

        if ( $current === $target ) {
            return;
        }

        // 1.x installs never wrote this option – treat empty as "pre-2.0.0".
        \KitgenixDocumentManager\Core\CPT::migrate_legacy_posts();
        \KitgenixDocumentManager\Core\kitgenix_document_manager_ensure_upload_dir();
        \KitgenixDocumentManager\Core\Lifecycle::schedule();
        \KitgenixDocumentManager\Core\Event_Log::schedule();

        update_option( $option_key, $target, false );
    }
}

// -----------------------------------------------------------------------------
// Activation / Deactivation
// -----------------------------------------------------------------------------
register_activation_hook( __FILE__, static function (): void {
    \KitgenixDocumentManager\Core\CPT::register_post_type();
    \KitgenixDocumentManager\Core\CPT::migrate_legacy_posts();
    \KitgenixDocumentManager\Core\Endpoint::add_rewrite_rules();
    \KitgenixDocumentManager\Core\Capabilities::add_caps();
    \KitgenixDocumentManager\Core\kitgenix_document_manager_ensure_upload_dir();
    \KitgenixDocumentManager\Core\Lifecycle::schedule();
    \KitgenixDocumentManager\Core\Event_Log::schedule();

    update_option( 'kitgenix_document_manager_db_version', \KitgenixDocumentManager\Core\kitgenix_document_manager_db_version(), false );

    flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, static function (): void {
    \KitgenixDocumentManager\Core\Lifecycle::unschedule();
    \KitgenixDocumentManager\Core\Event_Log::unschedule();
    flush_rewrite_rules( false );
} );
