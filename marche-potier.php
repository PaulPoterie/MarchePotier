<?php
/**
 * Plugin Name: Poterie Navarraise Pottery Market Manager
 * Plugin URI: https://gestion-marche-potier.poterie-navarraise.info/
 * Description: Organize pottery markets with applications, supporting documents, jury ratings, exhibitor selection and an optional public map.
 * Version: 0.19.10
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * Text Domain: poterie-navarraise-market-manager
 * License: GPL-2.0-or-later
 */

namespace MarchePotier;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-request.php';
require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-external-services.php';
require_once __DIR__ . '/includes/class-blocks.php';
require_once __DIR__ . '/includes/class-editions.php';
require_once __DIR__ . '/includes/class-jury.php';
require_once __DIR__ . '/includes/class-votes.php';
require_once __DIR__ . '/includes/class-vote-tracking.php';
require_once __DIR__ . '/includes/class-fields.php';
require_once __DIR__ . '/includes/class-records.php';
require_once __DIR__ . '/includes/class-review.php';
require_once __DIR__ . '/includes/class-csv-export.php';
require_once __DIR__ . '/includes/class-image-export.php';
require_once __DIR__ . '/includes/class-gallery.php';
require_once __DIR__ . '/includes/class-gallery-map.php';
require_once __DIR__ . '/includes/class-identity-migration.php';
require_once __DIR__ . '/includes/class-submission-lock.php';
require_once __DIR__ . '/includes/class-media-library.php';
require_once __DIR__ . '/includes/class-private-files.php';
require_once __DIR__ . '/includes/class-social-images.php';
require_once __DIR__ . '/includes/class-upload-drafts.php';
require_once __DIR__ . '/includes/class-notifications.php';
require_once __DIR__ . '/includes/class-public-form.php';

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
