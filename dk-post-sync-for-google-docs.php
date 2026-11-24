<?php
/**
 * Plugin Name:       DK Post Sync for Google Docs
 * Description:       Keeps a Google Doc copy of every published post (content, categories, tags, SEO fields and images) in a Google Drive folder. Connect your own Google Cloud OAuth client; nothing is sent to Google until you do.
 * Version:           1.0.0
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * Author:            DK New Media
 * Author URI:        https://dknewmedia.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dk-post-sync-for-google-docs
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

define( 'DKNM_GDOCS_VERSION', '1.0.0' );
define( 'DKNM_GDOCS_FILE', __FILE__ );
define( 'DKNM_GDOCS_DIR', plugin_dir_path( __FILE__ ) );
define( 'DKNM_GDOCS_URL', plugin_dir_url( __FILE__ ) );

require_once DKNM_GDOCS_DIR . 'includes/class-dknm-gdocs-settings.php';
require_once DKNM_GDOCS_DIR . 'includes/class-dknm-gdocs-google.php';
require_once DKNM_GDOCS_DIR . 'includes/class-dknm-gdocs-exporter.php';
require_once DKNM_GDOCS_DIR . 'includes/class-dknm-gdocs-queue.php';
require_once DKNM_GDOCS_DIR . 'includes/class-dknm-gdocs-admin.php';

add_action( 'init', array( 'DKNM_GDOCS_Settings', 'maybe_upgrade' ), 5 );

DKNM_GDOCS_Admin::init();
DKNM_GDOCS_Queue::init();

register_deactivation_hook( __FILE__, array( 'DKNM_GDOCS_Queue', 'unschedule' ) );
