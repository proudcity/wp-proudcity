<?php
/**
 * Plugin Name: Trust Proxy Client IP
 * Description: Rewrites $_SERVER['REMOTE_ADDR'] from the X-Forwarded-For header set by our
 *              HAProxy ingress controller, so PHP/WordPress see the real visitor IP instead of
 *              the internal k8s pod IP. Required so anything IP-based (Gravity Forms Stripe
 *              rate limiter, audit logs, geo, login throttling, abuse heuristics) works.
 *              Requires the ingress load balancer service to use externalTrafficPolicy: Local so the
 *              GCP NLB preserves the real client IP up to the ingress controller. See wp-proudcity#2829.
 * Author:      ProudCity
 * Version:     1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrite REMOTE_ADDR from the last hop in X-Forwarded-For when the connection
 * comes from inside our cluster.
 *
 * Why "last hop": the ingress controller (HAProxy) sets the header to the connecting
 * client's IP. The RIGHTMOST entry is the one it observed (trusted); leading entries
 * are whatever the client put there and must not be trusted. Taking the last
 * entry prevents spoofing via a forged X-Forwarded-For from the public client.
 *
 * Why the RFC1918 gate: WordPress pods only receive traffic from inside the
 * cluster (via the ingress controller). If REMOTE_ADDR is a public address, something
 * unexpected is talking to us and we should not rewrite anything.
 */
( function () {
	// Keep the connecting peer for audit logs (proud-admin-grant-log.php logs it as `peer`).
	if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
		$_SERVER['PROUD_PEER_ADDR'] = $_SERVER['REMOTE_ADDR'];
	}

	if ( empty( $_SERVER['REMOTE_ADDR'] ) || empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		return;
	}

	$remote = $_SERVER['REMOTE_ADDR'];

	// Only trust X-Forwarded-For when the request reached us from an internal
	// (RFC1918/reserved) address — i.e. an in-cluster proxy hop. filter_var with
	// these flags returns the IP only if it is NOT private/reserved (i.e. public).
	$is_public = filter_var(
		$remote,
		FILTER_VALIDATE_IP,
		FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
	);

	if ( $is_public !== false ) {
		return;
	}

	$parts = array_map( 'trim', explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
	$last  = end( $parts );

	if ( ! $last || ! filter_var( $last, FILTER_VALIDATE_IP ) ) {
		return;
	}

	$_SERVER['REMOTE_ADDR'] = $last;
} )();
