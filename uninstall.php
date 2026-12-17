<?php
/**
 * Runs when the plugin is deleted.
 *
 * The plugin stores no options, tables or meta of its own: SEO settings
 * belong to Yoast SEO and the request ID meta to jcore-taika, so there is
 * nothing to remove.
 *
 * @package Jcore\TaikaYoast
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
