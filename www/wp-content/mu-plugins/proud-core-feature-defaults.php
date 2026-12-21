<?php
/**
 * Plugin Name: ProudCity Core Feature Defaults
 * Description: Turns off WordPress 7.2 features our stack hasn't been tested with.
 *              Both filters are new in 7.2, so on 7.1.x this file does nothing.
 *
 *              Client-side media processing (wp-proudcity#3056): in Chromium the
 *              browser resizes uploads and sends each sub-size through the REST
 *              /sideload and /finalize routes instead of async-upload.php. WP-Stateless
 *              (GCS sync) and WP Media Folder (folder assignment, renames) are untested
 *              on that path, so it is off unless the deployment sets
 *              PC_CLIENT_SIDE_MEDIA=1 (same per-deployment env pattern as
 *              PC_ALLOW_ANON_POST). With it off, core never registers those routes.
 *
 *              /random/ redirects (wp-proudcity#3055): 7.2 adds /random/ and
 *              /random/<post-type>/ URLs that redirect to a random post and skip the
 *              page cache. Not something a city site needs, and another uncached
 *              endpoint for bots, so they are off everywhere.
 * Author:      ProudCity
 * Version:     1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Off fleet-wide; PC_CLIENT_SIDE_MEDIA=1 on a deployment turns it back on there (wp-proudcity#3056).
if ( '1' !== getenv( 'PC_CLIENT_SIDE_MEDIA' ) ) {
	add_filter( 'wp_client_side_media_processing_enabled', '__return_false' );
}

add_filter( 'wp_enable_random_content_redirect', '__return_false' );
