<?php
/**
 * Stage the development store for the listing's screenshots, and put it back.
 *
 *     bin/wp eval-file wp-content/plugins/send4-for-woocommerce/dev/listing/stage.php seed
 *     bin/wp eval-file wp-content/plugins/send4-for-woocommerce/dev/listing/stage.php restore
 *
 * Seeding gives the store a name, a connected account of the same name, a flow
 * that starts on Processing, and a day of made-up order events. Everything it
 * changes is kept in one option first, and restore writes it back. The cached
 * handshake it plants lasts five minutes: take the screenshots within that.
 *
 * A development store only. It never runs on a site whose environment type is
 * production.
 *
 * @package Send4WC
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Not on a production site.' );
}

$send4wc_keys = array( 'blogname', 'send4wc_connection', 'send4wc_store_topics', 'send4wc_delivery_status', 'send4wc_store_sync', 'send4wc_log', 'woocommerce_checkout_phone_field', 'woocommerce_coming_soon' );
$send4wc_mode = isset( $args[0] ) ? $args[0] : '';

if ( 'restore' === $send4wc_mode ) {
	$send4wc_backup = get_option( 'send4wc_listing_backup' );

	if ( ! is_array( $send4wc_backup ) ) {
		WP_CLI::error( 'Nothing to restore.' );
	}

	foreach ( $send4wc_keys as $send4wc_key ) {
		if ( null === $send4wc_backup[ $send4wc_key ] ) {
			delete_option( $send4wc_key );
		} else {
			update_option( $send4wc_key, $send4wc_backup[ $send4wc_key ] );
		}
	}

	delete_transient( 'send4wc_handshake' );
	delete_option( 'send4wc_listing_backup' );
	WP_CLI::success( 'Restored.' );

	return;
}

if ( 'seed' !== $send4wc_mode ) {
	WP_CLI::error( 'Say seed or restore.' );
}

if ( false === get_option( 'send4wc_listing_backup' ) ) {
	$send4wc_backup = array();

	foreach ( $send4wc_keys as $send4wc_key ) {
		$send4wc_backup[ $send4wc_key ] = get_option( $send4wc_key, null );
	}

	add_option( 'send4wc_listing_backup', $send4wc_backup, '', false );
}

$send4wc_name = 'Nordhaus Furniture';
$send4wc_now  = time();
$send4wc_utc  = function ( $ago ) use ( $send4wc_now ) {
	return gmdate( 'Y-m-d H:i:s', $send4wc_now - $ago );
};

update_option( 'blogname', $send4wc_name );
update_option( 'woocommerce_checkout_phone_field', 'required' );
update_option( 'woocommerce_coming_soon', 'no' );

$send4wc_connection                 = (array) get_option( 'send4wc_connection', array() );
$send4wc_connection['client_name']  = $send4wc_name;
$send4wc_connection['connected_at'] = $send4wc_utc( 19 * DAY_IN_SECONDS + 4000 );
update_option( 'send4wc_connection', $send4wc_connection );

$send4wc_start     = array( 'order.status.processing' );
$send4wc_lifecycle = array( 'order.status.processing', 'order.status.cancelled', 'order.status.refunded' );

update_option(
	'send4wc_store_topics',
	array(
		'start_topics'     => $send4wc_start,
		'lifecycle_topics' => $send4wc_lifecycle,
		'refreshed_at'     => $send4wc_utc( 240 ),
	)
);
update_option(
	'send4wc_store_sync',
	array(
		'at'    => $send4wc_utc( 1900 ),
		'error' => '',
	)
);
update_option(
	'send4wc_delivery_status',
	array(
		'status' => 'delivered',
		'at'     => $send4wc_utc( 95 ),
		'error'  => '',
	)
);
set_transient(
	'send4wc_handshake',
	array(
		'client' => array( 'name' => $send4wc_name ),
		'store'  => array(
			'start_topics'     => $send4wc_start,
			'lifecycle_topics' => $send4wc_lifecycle,
		),
		'plugin' => array(
			'minimum_version' => '0.0.0',
			'message'         => '',
		),
	),
	300
);

// When each order event was delivered, in seconds ago; it was queued a little before.
$send4wc_events = array(
	array( 95, 1048, 'processing' ),
	array( 1260, 1047, 'processing' ),
	array( 3900, 1046, 'processing' ),
	array( 7400, 1041, 'refunded' ),
	array( 9800, 1045, 'processing' ),
	array( 16200, 1044, 'processing' ),
);
$send4wc_log    = array();

foreach ( $send4wc_events as $send4wc_event ) {
	$send4wc_context = array(
		'topic'    => 'order.status.' . $send4wc_event[2],
		'event_id' => 'woo:' . $send4wc_event[1] . ':order.status.' . $send4wc_event[2],
	);

	$send4wc_log[] = array(
		'at'      => $send4wc_utc( $send4wc_event[0] ),
		'level'   => 'info',
		'message' => 'Order event delivered to Send4.',
		'context' => $send4wc_context + array(
			'attempt' => '1',
			'code'    => '202',
			'status'  => 'delivered',
		),
	);
	$send4wc_log[] = array(
		'at'      => $send4wc_utc( $send4wc_event[0] + 38 ),
		'level'   => 'info',
		'message' => 'Order event queued for Send4.',
		'context' => $send4wc_context,
	);
}

update_option( 'send4wc_log', $send4wc_log );
WP_CLI::success( 'Seeded. The cached handshake lasts five minutes.' );
