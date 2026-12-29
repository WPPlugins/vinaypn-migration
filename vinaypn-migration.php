<?php
/**
 * Plugin Name:       VinayPN Migration & Backup
 * Plugin URI:        https://wordpress.org/plugins/vinaypn-migration/
 * Description:       Move, clone and back up WordPress sites of any size: main domain, subdomain or subfolder. Direct site-to-site transfer, resumable uploads with no size limit, safe search & replace and one-click undo.
 * Version:           1.0.4
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Vinay PN
 * Author URI:        https://vinaypn.org/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vinaypn-migration
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

define( 'VPNM_VERSION', '1.0.4' );
define( 'VPNM_FILE', __FILE__ );
define( 'VPNM_DIR', plugin_dir_path( __FILE__ ) );
define( 'VPNM_URL', plugin_dir_url( __FILE__ ) );

require_once VPNM_DIR . 'includes/class-vpnm-job.php';
require_once VPNM_DIR . 'includes/class-vpnm-archive.php';
require_once VPNM_DIR . 'includes/class-vpnm-replace.php';
require_once VPNM_DIR . 'includes/class-vpnm-files.php';
require_once VPNM_DIR . 'includes/class-vpnm-database.php';
require_once VPNM_DIR . 'includes/class-vpnm-exporter.php';
require_once VPNM_DIR . 'includes/class-vpnm-importer.php';
require_once VPNM_DIR . 'includes/class-vpnm-remote.php';
require_once VPNM_DIR . 'includes/class-vpnm-plugin.php';

register_activation_hook( __FILE__, array( 'VPNM_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VPNM_Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'VPNM_Plugin', 'init' ) );
