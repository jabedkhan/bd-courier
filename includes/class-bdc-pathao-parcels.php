<?php
defined( 'ABSPATH' ) || exit;

/**
 * Pathao parcels that do not belong to a shop order: the ones entered by hand
 * in the Pathao merchant panel. Pathao's API cannot list them, but its webhook
 * reports every parcel of the account, so they are remembered from there.
 * No customer details are sent by Pathao and none are kept.
 */
class BDC_Pathao_Parcels {

	const DB_VERSION = 1;

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bdc_pathao_parcels';
	}

	private static function ready() {
		return (int) get_option( 'bdc_parcels_db', 0 ) >= self::DB_VERSION;
	}

	private static function install() {
		global $wpdb;
		if ( self::ready() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			consignment_id varchar(64) NOT NULL,
			merchant_order_id varchar(100) NOT NULL DEFAULT '',
			raw_status varchar(60) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'sent',
			collected decimal(12,2) NULL,
			fee decimal(12,2) NULL,
			invoice_id varchar(64) NOT NULL DEFAULT '',
			sent_at bigint(20) unsigned NOT NULL DEFAULT 0,
			event_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (consignment_id),
			KEY sent_at (sent_at)
			) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( 'bdc_parcels_db', self::DB_VERSION, true );
		add_option( 'bdc_parcels_since', time(), '', false );
	}

	/** Since when parcels entered in Pathao are counted, or 0 when the webhook has not been heard from. */
	public static function since() {
		return self::ready() ? (int) get_option( 'bdc_parcels_since', 0 ) : 0;
	}

	/** Called for every webhook with a valid signature, so counting starts as soon as Pathao is connected. */
	public static function connected() {
		self::install();
	}

	/**
	 * @param string $raw_status Pathao's wording, or '' when the event does not move the parcel.
	 * @param array  $data       merchant_order_id, collected, fee, invoice_id (each optional), event_at.
	 */
	public static function record( $consignment_id, $raw_status, array $data ) {
		global $wpdb;
		$consignment_id = substr( sanitize_text_field( (string) $consignment_id ), 0, 64 );
		if ( '' === $consignment_id ) {
			return;
		}
		self::install();

		$event_at = ! empty( $data['event_at'] ) ? (int) $data['event_at'] : time();
		$sent_at  = BDC_Shipment::date_in_pathao_id( $consignment_id );
		// phpcs:disable WordPress.DB
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (consignment_id, sent_at) VALUES (%s, %d)',
				$consignment_id,
				$sent_at ? $sent_at : $event_at
			)
		);

		$set = array();
		foreach ( array( 'merchant_order_id' => 100, 'invoice_id' => 64 ) as $key => $length ) {
			if ( isset( $data[ $key ] ) && '' !== (string) $data[ $key ] ) {
				$set[ $key ] = substr( sanitize_text_field( (string) $data[ $key ] ), 0, $length );
			}
		}
		foreach ( array( 'collected', 'fee' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
				$set[ $key ] = round( (float) $data[ $key ], 2 );
			}
		}
		if ( $set ) {
			$wpdb->update( self::table(), $set, array( 'consignment_id' => $consignment_id ) );
		}

		$courier = BDC_Couriers::get( 'pathao' );
		$status  = $courier && '' !== $raw_status ? $courier->map_status( $raw_status ) : null;
		if ( $status ) {
			// An older update that arrives late never undoes a newer one.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . self::table() . ' SET raw_status = %s, status = %s, event_at = %d WHERE consignment_id = %s AND event_at <= %d',
					substr( sanitize_text_field( $raw_status ), 0, 60 ),
					$status,
					$event_at,
					$consignment_id,
					$event_at
				)
			);
		}
		// phpcs:enable
	}

	/** The parcel turned out to belong to a shop order (Pathao can be quicker than the order is saved). */
	public static function forget( $consignment_id ) {
		global $wpdb;
		if ( '' !== (string) $consignment_id && self::ready() ) {
			$wpdb->delete( self::table(), array( 'consignment_id' => (string) $consignment_id ) ); // phpcs:ignore WordPress.DB
		}
	}

	/** Parcels sent in a period, in the same form as the shop's own on the Reports page. */
	public static function between( $start, $end ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE sent_at BETWEEN %d AND %d ORDER BY sent_at DESC', $start, $end ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$rows  = array();
		foreach ( (array) $found as $row ) {
			$rows[] = array(
				'order'       => $row['merchant_order_id'],
				'courier'     => 'pathao',
				'consignment' => $row['consignment_id'],
				'status'      => $row['status'],
				'raw_status'  => $row['raw_status'],
				'cod'         => null,
				'collected'   => null === $row['collected'] ? null : (float) $row['collected'],
				'estimated'   => false,
				'fee'         => null === $row['fee'] ? null : (float) $row['fee'],
				'sent_at'     => (int) $row['sent_at'],
				'name'        => '',
				'phone'       => '',
				'manual'      => true,
			);
		}
		return $rows;
	}

	/** Consignment IDs still on their way, newest first. */
	public static function open( $limit ) {
		global $wpdb;
		if ( ! self::ready() || $limit < 1 ) {
			return array();
		}
		return $wpdb->get_col( $wpdb->prepare( 'SELECT consignment_id FROM ' . self::table() . " WHERE status NOT IN ('delivered','partial','returned','cancelled') ORDER BY sent_at DESC LIMIT %d", $limit ) ); // phpcs:ignore WordPress.DB
	}
}
