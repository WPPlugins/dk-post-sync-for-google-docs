<?php
/**
 * Plugin Name:       DK Post Sync for Google Docs
 * Description:       Syncs each published post to a Google Doc so Gemini or an MCP integration can use your content as a knowledge base, without access to the site. Uses your own Google Cloud OAuth client.
 * Version:           1.0.1
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * Author:            DK New Media
 * Author URI:        https://dknewmedia.com/?utm_source=wordpress.org&utm_medium=plugin&utm_campaign=dk-post-sync-for-google-docs&utm_content=author
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dk-post-sync-for-google-docs
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

define( 'DKNM_GDOCS_VERSION', '1.0.1' );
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
