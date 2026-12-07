<?php
/**
 * Plugin Name: GigTally
 * Description: Open-source time tracking and invoicing for freelancers, gig workers, and independent contractors.
 * Version: 0.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: Revv Sciences LLC
 * Text Domain: gigtally
 * License: GPL-2.0-or-later
 */

/*
 * Copyright (C) 2026 Revv Sciences LLC.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace GigTally;

if (! defined('ABSPATH')) {
    exit;
}

define('GIGTALLY_VERSION', '0.1.0');
define('GIGTALLY_COPYRIGHT', '© 2026 Revv Sciences LLC');
define('GIGTALLY_FILE', __FILE__);
define('GIGTALLY_DIR', plugin_dir_path(__FILE__));
define('GIGTALLY_URL', plugin_dir_url(__FILE__));

require_once GIGTALLY_DIR . 'includes/class-invoice-presenter.php';
require_once GIGTALLY_DIR . 'includes/class-activator.php';
require_once GIGTALLY_DIR . 'includes/class-system-settings.php';
require_once GIGTALLY_DIR . 'includes/class-access.php';
require_once GIGTALLY_DIR . 'includes/class-repository.php';
require_once GIGTALLY_DIR . 'includes/class-pdf.php';
require_once GIGTALLY_DIR . 'includes/class-ai.php';
require_once GIGTALLY_DIR . 'includes/class-google-calendar.php';
require_once GIGTALLY_DIR . 'includes/class-rest-controller.php';
require_once GIGTALLY_DIR . 'includes/class-reminders.php';
require_once GIGTALLY_DIR . 'includes/class-auth.php';
require_once GIGTALLY_DIR . 'includes/class-app-shell.php';
require_once GIGTALLY_DIR . 'includes/class-plugin.php';

register_activation_hook(__FILE__, [Activator::class, 'activate']);
register_deactivation_hook(__FILE__, [Google_Calendar::class, 'deactivate']);
Plugin::boot();
