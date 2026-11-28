<?php
/**
 * Cloudflare Turnstile on the two public forms (the inquiry form and
 * "Tell me when it's announced").
 *
 * Off until both keys are defined in wp-config.php:
 *
 *     define( 'PAMOJA_TURNSTILE_SITE_KEY', '…' );
 *     define( 'PAMOJA_TURNSTILE_SECRET', '…' );
 *
 * With either one missing or empty nothing changes: no widget, no script,
 * no check. The widget is shared with the owner's other domains, so a token
 * only counts when Cloudflare says it was solved on pamoja.cc (or a
 * subdomain). If Cloudflare cannot be reached the submission goes through
 * (the honeypot, timing and rate checks still apply) and the failure is
 * logged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PAMOJA_TURNSTILE_DOMAIN = 'pamoja.cc';

/**
 * The two keys, or '' for each one that is not set.
 *
 * @return array{site:string, secret:string}
 */
function pamoja_turnstile_keys(): array {
	$site   = defined( 'PAMOJA_TURNSTILE_SITE_KEY' ) ? trim( (string) constant( 'PAMOJA_TURNSTILE_SITE_KEY' ) ) : '';
	$secret = defined( 'PAMOJA_TURNSTILE_SECRET' ) ? trim( (string) constant( 'PAMOJA_TURNSTILE_SECRET' ) ) : '';
	return array(
		'site'   => $site,
		'secret' => $secret,
	);
}

function pamoja_turnstile_enabled(): bool {
	$keys = pamoja_turnstile_keys();
	return '' !== $keys['site'] && '' !== $keys['secret'];
}

/**
 * The widget, placed inside a form. Loads Cloudflare's script on this page
 * only (printed in the footer, since the forms render after the head).
 *
 * @param array<string, string> $attrs Extra data-* attributes, e.g. appearance.
 */
function pamoja_turnstile_widget( array $attrs = array() ) {
	if ( ! pamoja_turnstile_enabled() ) {
		return;
	}
	wp_enqueue_script(
		'cf-turnstile',
		'https://challenges.cloudflare.com/turnstile/v0/api.js',
		array(),
		null, // Cloudflare asks for the exact URL: no ?ver=.
		array(
			'in_footer' => true,
			'strategy'  => 'async',
		)
	);
	$keys = pamoja_turnstile_keys();
	$html = '<div class="cf-turnstile" data-sitekey="' . esc_attr( $keys['site'] ) . '"';
	foreach ( $attrs as $name => $value ) {
		$html .= ' data-' . sanitize_key( $name ) . '="' . esc_attr( $value ) . '"';
	}
	echo $html . '></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
}

/**
 * The short message shown when the check fails.
 */
function pamoja_turnstile_message(): string {
	return __( 'We couldn’t confirm you’re a person. Please complete the check and try again.', 'pamoja' );
}

/**
 * Is $host pamoja.cc or one of its subdomains?
 */
function pamoja_turnstile_host_ok( string $host ): bool {
	$host = strtolower( rtrim( trim( $host ), '.' ) );
	return PAMOJA_TURNSTILE_DOMAIN === $host || str_ends_with( $host, '.' . PAMOJA_TURNSTILE_DOMAIN );
}

/**
 * Check the submitted token with Cloudflare.
 *
 * @return bool true to proceed: keys unset, a valid token solved on our
 *              domain, or Cloudflare unreachable (fail open, logged).
 */
function pamoja_turnstile_verify(): bool {
	if ( ! pamoja_turnstile_enabled() ) {
		return true;
	}
	$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( '' === $token || strlen( $token ) > 2048 ) {
		return false;
	}

	// Behind Cloudflare (nginx only accepts its edge ranges), so this header
	// is the visitor's address.
	$ip = '';
	foreach ( array( 'HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR' ) as $header ) {
		$candidate = isset( $_SERVER[ $header ] ) ? trim( (string) wp_unslash( $_SERVER[ $header ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as an IP just below.
		if ( $candidate && filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			$ip = $candidate;
			break;
		}
	}

	$body = array(
		'secret'   => pamoja_turnstile_keys()['secret'],
		'response' => $token,
	);
	if ( $ip ) {
		$body['remoteip'] = $ip;
	}
	$response = wp_remote_post(
		'https://challenges.cloudflare.com/turnstile/v0/siteverify',
		array(
			'timeout' => 5,
			'body'    => $body,
		)
	);

	if ( is_wp_error( $response ) ) {
		error_log( 'pamoja turnstile: siteverify unreachable, letting the submission through: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return true;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code >= 500 ) {
		// Cloudflare's side is down: treat it like unreachable.
		error_log( 'pamoja turnstile: siteverify answered HTTP ' . $code . ', letting the submission through' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return true;
	}

	$result = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $result ) || true !== ( $result['success'] ?? null ) ) {
		return false;
	}
	// The widget is shared with other domains: refuse tokens solved there.
	return pamoja_turnstile_host_ok( (string) ( $result['hostname'] ?? '' ) );
}
