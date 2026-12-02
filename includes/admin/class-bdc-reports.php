<?php
defined( 'ABSPATH' ) || exit;

/**
 * BD Courier → Reports: how each courier performed in a period.
 *
 * Everything is counted by the date the parcel was sent, and Pathao and
 * Steadfast are always shown side by side, never mixed.
 */
class BDC_Reports {

	const SLUG = 'bd-courier-reports';

	public static $hook = '';

	public static function init() {
		add_action( 'admin_post_bdc_report_csv', array( __CLASS__, 'csv' ) );
	}

	public static function is_current_screen() {
		$screen = get_current_screen();
		return $screen && self::$hook === $screen->id;
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/* ---- Courier tab ---- */

	/** Couriers with a report tab, Steadfast first. */
	private static function tabs() {
		return self::ordered( BDC_Couriers::shown() );
	}

	/** The courier whose report is open: the chosen tab, or the first one. */
	private static function current() {
		$tabs   = self::tabs();
		$chosen = isset( $_GET['courier'] ) ? sanitize_key( wp_unslash( $_GET['courier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( $tabs[ $chosen ] ) ? $chosen : (string) key( $tabs );
	}

	/** Only the open courier: one report at a time. */
	private static function couriers() {
		$tabs    = self::tabs();
		$current = self::current();
		return isset( $tabs[ $current ] ) ? array( $current => $tabs[ $current ] ) : array();
	}

	/* ---- Period ---- */

	public static function presets() {
		return array(
			'today'      => __( 'Today', 'bd-courier' ),
			'7'          => __( 'Last 7 days', 'bd-courier' ),
			'30'         => __( 'Last 30 days', 'bd-courier' ),
			'month'      => __( 'This month', 'bd-courier' ),
			'last_month' => __( 'Last month', 'bd-courier' ),
		);
	}

	/** Days start and end in Bangladesh, as they do for the couriers, whatever the site's own timezone. */
	public static function zone() {
		return new DateTimeZone( 'Asia/Dhaka' );
	}

	/**
	 * The chosen period.
	 *
	 * @return array range, from, to (Y-m-d), start, end (timestamps)
	 */
	private static function period() {
		// phpcs:disable WordPress.Security.NonceVerification
		$zone  = self::zone();
		$today = new DateTimeImmutable( 'today', $zone );
		$range = isset( $_GET['range'] ) ? sanitize_key( $_GET['range'] ) : '30';
		$valid = function ( $key ) {
			$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		};
		// phpcs:enable

		$from = $today;
		$to   = $today;

		if ( 'custom' === $range && $valid( 'from' ) && $valid( 'to' ) ) {
			$from = new DateTimeImmutable( $valid( 'from' ), $zone );
			$to   = new DateTimeImmutable( $valid( 'to' ), $zone );
			if ( $from > $to ) {
				list( $from, $to ) = array( $to, $from );
			}
		} elseif ( 'today' === $range ) {
			$from = $today;
		} elseif ( '7' === $range ) {
			$from = $today->modify( '-6 days' );
		} elseif ( 'month' === $range ) {
			$from = $today->modify( 'first day of this month' );
		} elseif ( 'last_month' === $range ) {
			$from = $today->modify( 'first day of last month' );
			$to   = $today->modify( 'last day of last month' );
		} else {
			$range = '30';
			$from  = $today->modify( '-29 days' );
		}

		return array(
			'range' => $range,
			'from'  => $from->format( 'Y-m-d' ),
			'to'    => $to->format( 'Y-m-d' ),
			'start' => $from->getTimestamp(),
			'end'   => $to->modify( '+1 day' )->getTimestamp() - 1,
		);
	}

	/* ---- Numbers ---- */

	private static function blank() {
		return array(
			'sent'          => 0,
			'delivered'     => 0,
			'partial'       => 0,
			'returned'      => 0,
			'hold'          => 0,
			'on_the_way'    => 0,
			'cod_all'       => 0.0,
			'cod_collected' => 0.0,
			'cod_out'       => 0.0,
			'fees'          => 0.0,
			'fees_known'    => 0,
			'estimated'     => 0,
		);
	}

	/**
	 * Every parcel sent in the period, as plain rows.
	 *
	 * @return array[]
	 */
	private static function parcels( array $period ) {
		$rows = array();
		$page = 1;

		do {
			$orders = BDC_Shipment::query_orders(
				array(
					array(
						'key'     => '_bdc_sent_at',
						'value'   => array( $period['start'], $period['end'] ),
						'compare' => 'BETWEEN',
						'type'    => 'NUMERIC',
					),
				),
				array(
					'limit'   => 200,
					'page'    => $page,
					'orderby' => 'date',
					'order'   => 'ASC',
				)
			);

			$shown = self::couriers();
			foreach ( $orders as $order ) {
				$shipment = BDC_Shipment::get( $order );
				if ( ! $shipment || ! isset( $shown[ $shipment['courier'] ] ) ) {
					continue;
				}

				$rows[] = array(
					'order'       => $order->get_order_number(),
					'courier'     => $shipment['courier'],
					'consignment' => $shipment['consignment_id'],
					'status'      => $shipment['status'] ? $shipment['status'] : 'sent',
					'raw_status'  => $shipment['courier_status'],
					'cod'         => (float) $shipment['cod'],
					'estimated'   => ! empty( $shipment['cod_estimated'] ),
					'collected'   => '' === (string) $shipment['collected'] ? null : (float) $shipment['collected'],
					'manual'      => false,
					'fee'         => '' === (string) $shipment['delivery_fee'] ? null : (float) $shipment['delivery_fee'],
					'sent_at'     => (int) $shipment['sent_at'],
					'name'        => (string) ( $shipment['details']['recipient_name'] ?? $order->get_formatted_billing_full_name() ),
					'phone'       => (string) ( $shipment['details']['recipient_phone'] ?? $order->get_billing_phone() ),
				);
			}

			++$page;
		} while ( 200 === count( $orders ) && $page <= 100 );

		return $rows;
	}

	/**
	 * Totals per courier, overall, and per day.
	 *
	 * @return array couriers => [id => totals], total => totals, days => [Y-m-d => [id => count]]
	 */
	private static function summarise( array $rows, array $period ) {
		$report = array(
			'couriers' => array(),
			'total'    => self::blank(),
			'days'     => array(),
		);
		foreach ( array_keys( self::couriers() ) as $id ) {
			$report['couriers'][ $id ] = self::blank();
		}

		$zone = self::zone();
		$day  = new DateTimeImmutable( $period['from'], $zone );
		$last = new DateTimeImmutable( $period['to'], $zone );
		while ( $day <= $last && count( $report['days'] ) < 366 ) {
			$report['days'][ $day->format( 'Y-m-d' ) ] = array_fill_keys( array_keys( self::couriers() ), 0 );
			$day                                      = $day->modify( '+1 day' );
		}

		foreach ( $rows as $row ) {
			foreach ( array( &$report['couriers'][ $row['courier'] ], &$report['total'] ) as &$sum ) {
				++$sum['sent'];
				$sum['cod_all']   += $row['cod'];
				$sum['estimated'] += $row['estimated'] ? 1 : 0;

				if ( 'delivered' === $row['status'] ) {
					++$sum['delivered'];
					$sum['cod_collected'] += null === $row['collected'] ? $row['cod'] : $row['collected'];
				} elseif ( 'partial' === $row['status'] ) {
					++$sum['partial'];
					$sum['cod_collected'] += (float) $row['collected'];
				} elseif ( in_array( $row['status'], array( 'returned', 'cancelled' ), true ) ) {
					++$sum['returned'];
					$sum['cod_collected'] += (float) $row['collected']; // A paid return.
				} else {
					if ( 'hold' === $row['status'] ) {
						++$sum['hold'];
					} else {
						++$sum['on_the_way'];
					}
					$sum['cod_out'] += $row['cod'];
				}

				if ( null !== $row['fee'] ) {
					$sum['fees'] += $row['fee'];
					++$sum['fees_known'];
				}
			}
			unset( $sum );

			$date = wp_date( 'Y-m-d', $row['sent_at'], self::zone() );
			if ( isset( $report['days'][ $date ][ $row['courier'] ] ) ) {
				++$report['days'][ $date ][ $row['courier'] ];
			}
		}

		return $report;
	}

	/**
	 * Inside of the Steadfast account card: live balance from Steadfast, and its
	 * recent payments to the shop when Steadfast shares them.
	 */
	public static function steadfast_account_html( array $account ) {
		// Steadfast's times are Bangladesh times already: shown as they are.
		$when = function ( $date, $time = true ) {
			$stamp = '' !== $date ? strtotime( $date . ' UTC' ) : false;
			return $stamp ? wp_date( $time && strlen( $date ) > 10 ? 'j M Y, h:i A' : 'j M Y', $stamp, new DateTimeZone( 'UTC' ) ) : $date;
		};

		// The latest one really paid; a statement may still be waiting.
		$last = null;
		foreach ( $account['payments'] as $payment ) {
			if ( '' !== $payment['paid_at'] || 'paid' === strtolower( $payment['status'] ) ) {
				$last = $payment;
				break;
			}
		}
		if ( ! $last && $account['payments'] ) {
			$last = $account['payments'][0];
		}

		ob_start();
		?>
		<div class="bdc-sf-account__stats">
			<?php
			self::stat( 'money-alt', __( 'Current balance', 'bd-courier' ), BDC_View::money( (float) $account['balance'] ), __( 'held by Steadfast for your shop', 'bd-courier' ), 'good' );
			if ( $last ) {
				$hint = '' !== $last['paid_at'] ? $when( $last['paid_at'], false ) : $when( $last['date'], false );
				/* translators: %s: amount */
				$hint .= null === $last['total'] ? '' : ' · ' . sprintf( __( 'from %s collected', 'bd-courier' ), BDC_View::money( $last['amount'] ) );
				self::stat( 'yes-alt', null === $last['total'] ? __( 'Last payment, before charges', 'bd-courier' ) : __( 'Last payment', 'bd-courier' ), BDC_View::money( null === $last['total'] ? $last['amount'] : $last['total'] ), $hint );
			}
			?>
		</div>

		<?php if ( $account['payments'] ) : ?>
			<div class="bdc-table-scroll">
				<table class="bdc-reports__table bdc-sf-account__payments">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Statement', 'bd-courier' ); ?></th>
							<th><?php esc_html_e( 'Date', 'bd-courier' ); ?></th>
							<th class="bdc-col-money"><?php esc_html_e( 'Collected', 'bd-courier' ); ?></th>
							<th class="bdc-col-money"><?php esc_html_e( 'Delivery bill', 'bd-courier' ); ?></th>
							<th class="bdc-col-money"><?php esc_html_e( 'COD charge', 'bd-courier' ); ?></th>
							<th class="bdc-col-money"><?php esc_html_e( 'You receive', 'bd-courier' ); ?></th>
							<th><?php esc_html_e( 'Status', 'bd-courier' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $account['payments'] as $payment ) :
							$known = null !== $payment['total'] && null !== $payment['charges'];
							?>
							<tr>
								<td><?php echo esc_html( '' === $payment['id'] ? '—' : ( ctype_digit( $payment['id'] ) ? '#' : '' ) . $payment['id'] ); ?></td>
								<td><?php echo esc_html( '' !== $payment['date'] ? $when( $payment['date'] ) : '—' ); ?></td>
								<td class="bdc-col-money"><?php echo esc_html( BDC_View::money( $payment['amount'] ) ); ?></td>
								<td class="bdc-col-money"><?php echo esc_html( $known ? BDC_View::money( $payment['amount'] - $payment['charges'] - $payment['total'] ) : '—' ); ?></td>
								<td class="bdc-col-money"><?php echo esc_html( null !== $payment['charges'] ? BDC_View::money( $payment['charges'] ) : '—' ); ?></td>
								<td class="bdc-col-money"><strong><?php echo esc_html( null !== $payment['total'] ? BDC_View::money( $payment['total'] ) : '—' ); ?></strong></td>
								<td>
									<?php
									echo esc_html( '' !== $payment['status'] ? ucwords( str_replace( '_', ' ', $payment['status'] ) ) : '—' );
									echo esc_html( '' !== $payment['paid_at'] ? ' · ' . $when( $payment['paid_at'], false ) : '' );
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

		<p class="bdc-sf-account__note">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: time ago */
					__( 'Live from Steadfast, checked %s ago.', 'bd-courier' ),
					human_time_diff( (int) $account['checked_at'] )
				)
			);
			if ( $account['count'] > count( $account['payments'] ) ) {
				/* translators: 1: rows shown, 2: all statements */
				echo ' ' . esc_html( sprintf( __( 'Showing the newest %1$s of %2$s statements.', 'bd-courier' ), number_format_i18n( count( $account['payments'] ) ), number_format_i18n( $account['count'] ) ) );
			}
			if ( $account['problem'] ) {
				echo ' ' . esc_html__( 'The payment history could not be read just now. Please refresh in a minute.', 'bd-courier' );
			} elseif ( ! $account['payments'] ) {
				echo ' ' . esc_html__( 'Steadfast does not share the payment history for this account through its API; see it in the Steadfast merchant panel.', 'bd-courier' );
			}
			?>
		</p>
		<?php
		return ob_get_clean();
	}

	/**
	 * Every Pathao parcel of the period, the shop's own and the ones entered in
	 * Pathao, grouped the way Pathao's dashboard does.
	 */
	private static function pathao_groups( array $rows ) {
		$groups = array_fill_keys(
			array( 'all', 'delivered', 'active', 'hold', 'return', 'paid_return', 'partial', 'exchange', 'other' ),
			array(
				'count'  => 0,
				'amount' => 0.0,
			)
		);
		$totals = array(
			'manual'    => 0,
			'collected' => 0.0,
			'out'       => 0.0,
			'fees'      => 0.0,
			'estimated' => 0,
		);

		foreach ( $rows as $row ) {
			$raw = strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '_', $row['raw_status'] ), '_' ) );
			if ( in_array( $raw, array( 'paid_return', 'exchange' ), true ) ) {
				$group = $raw;
			} elseif ( 'returned' === $row['status'] ) {
				$group = 'return';
			} elseif ( 'cancelled' === $row['status'] ) {
				$group = 'other';
			} elseif ( in_array( $row['status'], array( 'delivered', 'partial', 'hold' ), true ) ) {
				$group = $row['status'];
			} else {
				$group = 'active';
			}

			// Cash really collected where Pathao has told it; otherwise what was to be collected.
			$cod = (float) $row['cod'];
			if ( in_array( $group, array( 'delivered', 'exchange' ), true ) ) {
				$amount               = null === $row['collected'] ? $cod : $row['collected'];
				$totals['collected'] += $amount;
			} elseif ( in_array( $group, array( 'partial', 'paid_return' ), true ) ) {
				$amount               = (float) $row['collected'];
				$totals['collected'] += $amount;
			} else {
				$amount = $cod;
				if ( in_array( $group, array( 'active', 'hold' ), true ) ) {
					$totals['out'] += $cod;
				}
			}

			// Like Pathao's dashboard, the total leaves cancelled parcels out.
			foreach ( 'other' === $group ? array( $group ) : array( 'all', $group ) as $key ) {
				++$groups[ $key ]['count'];
				$groups[ $key ]['amount'] += $amount;
			}
			$totals['manual']    += $row['manual'] && 'other' !== $group ? 1 : 0;
			$totals['fees']      += (float) $row['fee'];
			$totals['estimated'] += $row['estimated'] ? 1 : 0;
		}

		return array( $groups, $totals );
	}

	/** Inside of the Pathao account card: Pathao's own invoice totals, or the ones typed in. Nothing from shop orders. */
	public static function pathao_account_html( $from, $to, $fresh = false ) {
		$courier = BDC_Couriers::get( 'pathao' );
		$totals  = $courier->invoice_totals( $from, $to, $fresh );
		$ever    = is_wp_error( $totals ) ? null : $courier->invoice_totals( '', '', $fresh );
		$typed   = get_option( 'bdc_pathao_typed' );
		$live    = ! is_wp_error( $totals );
		$shown   = $live ? $totals : ( is_array( $typed ) ? $typed : null );
		$money   = function ( $amount ) {
			return html_entity_decode( get_woocommerce_currency_symbol( 'BDT' ), ENT_QUOTES, 'UTF-8' ) . ' ' . number_format_i18n( $amount, floor( $amount ) === (float) $amount ? 0 : 2 );
		};
		$labels  = array(
			'collected'  => array( __( 'Total collected', 'bd-courier' ), 'money-alt', 'good' ),
			'receivable' => array( __( 'Total receivable', 'bd-courier' ), 'clock', 'warn' ),
			'received'   => array( __( 'Total received', 'bd-courier' ), 'yes-alt', 'good' ),
			'fee'        => array( __( 'Total fee', 'bd-courier' ), 'tag', '' ),
		);

		ob_start();
		self::pathao_orders_html( $courier->order_stats( $from, $to, $fresh ), $from, $to, $money );
		echo '<h3 class="bdc-pathao-heading">' . esc_html(
			$live
				/* translators: 1: first date, 2: last date */
				? sprintf( __( 'Invoices from %1$s to %2$s', 'bd-courier' ), self::day( $from ), self::day( $to ) )
				: __( 'All invoices, all time', 'bd-courier' )
		) . '</h3>';
		if ( $shown ) {
			echo '<div class="bdc-pathao-grid">';
			foreach ( $labels as $key => $label ) {
				self::stat( $label[1], $label[0], $money( (float) $shown[ $key ] ), '', $label[2] );
			}
			echo '</div><p class="bdc-sf-account__note">';
			if ( $live ) {
				/* translators: %s: time ago */
				echo esc_html( sprintf( __( 'From Pathao\'s Invoice page, by invoice date, checked %s ago.', 'bd-courier' ), human_time_diff( $totals['checked_at'] ) ) );
				if ( $ever && ! is_wp_error( $ever ) ) {
					/* translators: 1: collected, 2: receivable, 3: received, 4: fee */
					echo '<br><strong>' . esc_html( sprintf( __( 'All time: collected %1$s, receivable %2$s, received %3$s, fee %4$s.', 'bd-courier' ), $money( $ever['collected'] ), $money( $ever['receivable'] ), $money( $ever['received'] ), $money( $ever['fee'] ) ) ) . '</strong>';
				}
			} else {
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Typed in from Pathao\'s Invoice page on %s. They do not update by themselves.', 'bd-courier' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $typed['at'], self::zone() ) ) );
			}
			echo '</p>';
		}
		if ( ! $live ) {
			?>
			<p class="bdc-pathao-connect"><?php echo esc_html( $totals->get_error_message() ); ?></p>
			<details class="bdc-pathao-manual" <?php echo $shown ? '' : 'open'; ?>>
				<summary><?php esc_html_e( 'Type in the totals from Pathao\'s Invoice page', 'bd-courier' ); ?></summary>
				<form class="bdc-pathao-typed">
					<?php foreach ( $labels as $key => $label ) : ?>
						<label><span><?php echo esc_html( $label[0] ); ?></span><input type="text" inputmode="decimal" required name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( is_array( $typed ) ? $typed[ $key ] : '' ); ?>"></label>
					<?php endforeach; ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save totals', 'bd-courier' ); ?></button>
				</form>
			</details>
			<?php
		}
		?>
		<p class="bdc-sf-account__note"><a href="https://merchant.pathao.com/courier/invoices/list" target="_blank" rel="noopener"><?php esc_html_e( 'Open Pathao invoices', 'bd-courier' ); ?></a></p>
		<?php
		return ob_get_clean();
	}

	/** A date (Y-m-d) as people read it. */
	private static function day( $date ) {
		return wp_date( get_option( 'date_format' ), ( new DateTimeImmutable( $date, self::zone() ) )->getTimestamp(), self::zone() );
	}

	/** Pathao's own parcel counts between two dates. */
	private static function pathao_orders_html( $stats, $from, $to, $money ) {
		/* translators: 1: first date, 2: last date */
		echo '<h3 class="bdc-pathao-heading">' . esc_html( sprintf( __( 'Parcels from %1$s to %2$s', 'bd-courier' ), self::day( $from ), self::day( $to ) ) ) . '</h3>';
		if ( is_wp_error( $stats ) ) {
			echo '<p class="bdc-pathao-connect">' . esc_html( $stats->get_error_message() ) . '</p>';
			return;
		}
		echo '<div class="bdc-pathao-grid">';
		foreach ( array(
			'all'         => array( __( 'Total orders', 'bd-courier' ), 'archive', '' ),
			'delivered'   => array( __( 'Delivered', 'bd-courier' ), 'yes-alt', 'good' ),
			'active'      => array( __( 'Active deliveries', 'bd-courier' ), 'car', '' ),
			'hold'        => array( __( 'On hold', 'bd-courier' ), 'clock', 'warn' ),
			'return'      => array( __( 'Regular return', 'bd-courier' ), 'undo', '' ),
			'paid_return' => array( __( 'Paid return', 'bd-courier' ), 'undo', '' ),
			'partial'     => array( __( 'Partial return', 'bd-courier' ), 'undo', '' ),
			'exchange'    => array( __( 'Exchange', 'bd-courier' ), 'randomize', '' ),
		) as $key => $label ) {
			self::stat( $label[1], $label[0], number_format_i18n( $stats[ $key ]['count'] ), $money( $stats[ $key ]['amount'] ), $label[2] );
		}
		echo '</div><p class="bdc-sf-account__note">';
		/* translators: 1: pending parcels, 2: other parcels, 3: time ago */
		echo esc_html( sprintf( __( 'Pending: %1$s. Others (lost, damaged): %2$s. From Pathao\'s dashboard, checked %3$s ago.', 'bd-courier' ), number_format_i18n( $stats['pending']['count'] ), number_format_i18n( $stats['other']['count'] ), human_time_diff( $stats['checked_at'] ) ) );
		echo '</p>';
	}

	/** Parcels entered in Pathao, as its webhook reports them. */
	private static function pathao_manual_html( array $manual ) {
		$since   = BDC_Pathao_Parcels::since();
		$courier = BDC_Couriers::get( 'pathao' );
		?>
		<h2><?php esc_html_e( 'Parcels entered in Pathao', 'bd-courier' ); ?></h2>
		<?php if ( ! $since ) : ?>
			<p class="bdc-pathao-connect">
				<?php esc_html_e( 'Connect Pathao\'s webhook to see the parcels you enter in Pathao.', 'bd-courier' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=bd-courier-settings&tab=pathao' ) ); ?>"><?php esc_html_e( 'Connect it', 'bd-courier' ); ?></a>
			</p>
			<?php
			return;
		endif;
		if ( $manual ) :
			list( $groups, $totals ) = self::pathao_groups( $manual );
			?>
			<div class="bdc-pathao-grid">
				<?php
				self::stat( 'archive', __( 'Parcels', 'bd-courier' ), number_format_i18n( $groups['all']['count'] ) );
				self::stat( 'yes-alt', __( 'Delivered', 'bd-courier' ), number_format_i18n( $groups['delivered']['count'] ), '', 'good' );
				self::stat( 'money-alt', __( 'Cash collected', 'bd-courier' ), BDC_View::money( $totals['collected'] ), __( 'as reported by Pathao', 'bd-courier' ), 'good' );
				self::stat( 'car', __( 'On the way', 'bd-courier' ), number_format_i18n( $groups['active']['count'] + $groups['hold']['count'] ) );
				?>
			</div>
			<details class="bdc-pathao-manual">
				<summary><?php esc_html_e( 'Show the parcels', 'bd-courier' ); ?></summary>
				<div class="bdc-table-scroll">
					<table class="bdc-reports__table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Consignment ID', 'bd-courier' ); ?></th>
								<th><?php esc_html_e( 'Sent', 'bd-courier' ); ?></th>
								<th><?php esc_html_e( 'Status', 'bd-courier' ); ?></th>
								<th class="bdc-col-money"><?php esc_html_e( 'Collected', 'bd-courier' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $manual as $row ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $courier->panel_url( array( 'consignment_id' => $row['consignment'] ) ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row['consignment'] ); ?></a></td>
									<td><?php echo esc_html( wp_date( get_option( 'date_format' ), $row['sent_at'], self::zone() ) ); ?></td>
									<td><?php echo esc_html( '' !== $row['raw_status'] ? $courier->status_label( $row['raw_status'] ) : BDC_Statuses::label( $row['status'] ) ); ?></td>
									<td class="bdc-col-money"><?php echo null === $row['collected'] ? '&mdash;' : esc_html( BDC_View::money( $row['collected'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</details>
		<?php endif; ?>
		<p class="bdc-sf-account__note">
			<?php
			/* translators: %s: date */
			echo esc_html( sprintf( __( 'Counted from %s, when Pathao\'s webhook was connected. Older ones are only in the account totals above.', 'bd-courier' ), wp_date( get_option( 'date_format' ), $since, self::zone() ) ) );
			?>
		</p>
		<?php
	}

	/**
	 * Ask Pathao for the latest status of parcels on the way. A limited number at a time, so the page answers quickly.
	 *
	 * @return string What happened, as HTML.
	 */
	public static function pathao_update() {
		$courier = BDC_Couriers::get( 'pathao' );
		$started = time();
		$done    = 0;
		$failed  = 0;
		$error   = '';
		$jobs    = array();

		$orders = BDC_Shipment::query_orders(
			array(
				'relation' => 'AND',
				array(
					'key'   => '_bdc_courier',
					'value' => 'pathao',
				),
				array(
					'key'     => '_bdc_status',
					'value'   => array( 'delivered', 'partial', 'returned', 'cancelled' ),
					'compare' => 'NOT IN',
				),
			),
			array(
				'limit'   => 25,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		foreach ( $orders as $order ) {
			$shipment = BDC_Shipment::get( $order );
			if ( $shipment && 'pathao' === $shipment['courier'] && '' !== $shipment['consignment_id'] ) {
				$jobs[] = array( $shipment['consignment_id'], $order );
			}
		}
		foreach ( BDC_Pathao_Parcels::open( 25 - count( $jobs ) ) as $id ) {
			$jobs[] = array( $id, null );
		}

		foreach ( $jobs as $job ) {
			if ( '' !== $error || time() - $started >= 20 ) {
				break;
			}
			$result = $courier->fetch_status( array( 'consignment_id' => $job[0] ) );
			if ( is_wp_error( $result ) ) {
				++$failed;
				if ( in_array( $result->get_error_code(), array( 'bdc_auth', 'bdc_not_connected', 'bdc_network' ), true ) ) {
					$error = $result->get_error_message();
				}
				continue;
			}
			++$done;
			if ( $job[1] ) {
				BDC_Shipment::update_status( $job[1], $result['courier_status'], $result );
			} else {
				BDC_Pathao_Parcels::record( $job[0], $result['courier_status'], array( 'fee' => $result['delivery_fee'] ) );
			}
		}

		if ( '' !== $error ) {
			return '<p class="bdc-score__error">' . esc_html( $error ) . '</p>';
		}
		/* translators: %d: number of parcels */
		$text = sprintf( _n( 'Updated %d parcel on the way from Pathao.', 'Updated %d parcels on the way from Pathao.', $done, 'bd-courier' ), $done );
		if ( $failed ) {
			/* translators: %d: number of parcels */
			$text .= ' ' . sprintf( _n( '%d could not be checked.', '%d could not be checked.', $failed, 'bd-courier' ), $failed );
		}
		return '<p class="bdc-sf-account__note">' . esc_html( $text ) . '</p>';
	}

	/** Says how many cash amounts come from the order instead of from what was sent to the courier. */
	private static function estimated_note( $count ) {
		return $count ? sprintf(
			/* translators: %d: number of parcels */
			_n( 'The cash of %d parcel sent with another plugin is taken from its order total.', 'The cash of %d parcels sent with another plugin is taken from their order totals.', $count, 'bd-courier' ),
			$count
		) : '';
	}

	/** Steadfast first, then Pathao, as on the comparison table. */
	private static function ordered( array $couriers ) {
		$sorted = array();
		foreach ( array( 'steadfast', 'pathao' ) as $id ) {
			if ( isset( $couriers[ $id ] ) ) {
				$sorted[ $id ] = $couriers[ $id ];
			}
		}
		return $sorted + $couriers;
	}

	/** Share of finished parcels that were delivered, or null when none has finished. */
	private static function success_rate( array $sum ) {
		$finished = $sum['delivered'] + $sum['partial'] + $sum['returned'];
		return $finished ? (int) round( ( $sum['delivered'] + $sum['partial'] ) / $finished * 100 ) : null;
	}

	/* ---- Page ---- */

	public static function render() {
		$period   = self::period();
		$rows     = self::parcels( $period );
		$report   = self::summarise( $rows, $period );
		$couriers = self::couriers();
		$current  = self::current();
		$tabs     = self::tabs();
		$total    = $report['total'];
		$rate     = self::success_rate( $total );
		$format   = get_option( 'date_format' );
		$query    = array(
			'range' => $period['range'],
			'from'  => $period['from'],
			'to'    => $period['to'],
		);
		if ( count( $tabs ) > 1 ) {
			$query['courier'] = $current;
		}
		?>
		<div class="wrap bdc-page bdc-reports">
			<?php echo BDC_View::header( 'reports' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<div class="bdc-titlebar">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Courier reports', 'bd-courier' ); ?></h1>
				<div class="bdc-reports__tools">
					<a class="button bdc-reports__csv" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'bdc_report_csv' ), $query ), admin_url( 'admin-post.php' ) ), 'bdc_report_csv' ) ); ?>">
						<span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e( 'Download CSV', 'bd-courier' ); ?>
					</a>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( count( $tabs ) > 1 ) : ?>
				<nav class="bdc-tabs" aria-label="<?php esc_attr_e( 'Courier report', 'bd-courier' ); ?>">
					<?php foreach ( $tabs as $id => $tab ) : ?>
						<a class="<?php echo $id === $current ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( array_merge( $query, array( 'courier' => $id ) ) ) ); ?>" <?php echo $id === $current ? 'aria-current="page"' : ''; ?>>
							<?php
							/* translators: %s: courier name */
							echo esc_html( sprintf( __( '%s report', 'bd-courier' ), $tab->label() ) );
							?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<form method="get" class="bdc-reports__filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php if ( isset( $query['courier'] ) ) : ?>
					<input type="hidden" name="courier" value="<?php echo esc_attr( $current ); ?>">
				<?php endif; ?>
				<input type="hidden" name="range" value="custom">
				<span class="bdc-segment" role="group" aria-label="<?php esc_attr_e( 'Period', 'bd-courier' ); ?>">
					<?php foreach ( self::presets() as $key => $label ) : ?>
						<a class="<?php echo (string) $key === $period['range'] ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( array_merge( array_diff_key( $query, array_flip( array( 'from', 'to' ) ) ), array( 'range' => $key ) ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</span>
				<span class="bdc-reports__dates">
					<fieldset class="bdc-daterange">
						<legend class="screen-reader-text"><?php esc_html_e( 'Period', 'bd-courier' ); ?></legend>
						<span class="bdc-daterange__icon dashicons dashicons-calendar-alt" aria-hidden="true"></span>
						<span class="bdc-daterange__caption" aria-hidden="true"><?php esc_html_e( 'Sent', 'bd-courier' ); ?></span>
						<input type="date" name="from" value="<?php echo esc_attr( $period['from'] ); ?>" aria-label="<?php esc_attr_e( 'Sent from', 'bd-courier' ); ?>">
						<span class="bdc-daterange__arrow" aria-hidden="true">&rarr;</span>
						<input type="date" name="to" value="<?php echo esc_attr( $period['to'] ); ?>" aria-label="<?php esc_attr_e( 'Sent until', 'bd-courier' ); ?>">
					</fieldset>
					<button type="submit" class="button button-primary bdc-reports__apply"><?php esc_html_e( 'Apply', 'bd-courier' ); ?></button>
				</span>
			</form>

			<p class="bdc-reports__period">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: start date, 2: end date */
						__( 'Parcels sent from %1$s to %2$s.', 'bd-courier' ),
						wp_date( $format, $period['start'], self::zone() ),
						wp_date( $format, $period['end'], self::zone() )
					)
				);
				?>
			</p>

			<?php
			$steadfast = BDC_Couriers::get( 'steadfast' );
			if ( 'steadfast' === $current && $steadfast && $steadfast->is_active() ) :
				?>
				<section class="bdc-sf-account" aria-live="polite">
					<header class="bdc-sf-account__head">
						<span class="bdc-sf-account__title">
							<?php echo BDC_View::badge( $steadfast ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							<?php esc_html_e( 'Your Steadfast account', 'bd-courier' ); ?>
						</span>
						<button type="button" class="button bdc-sf-account__refresh"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Refresh', 'bd-courier' ); ?></button>
					</header>
					<div class="bdc-sf-account__body">
						<div class="bdc-score-skeleton" aria-busy="true">
							<span class="bdc-skeleton__field bdc-score-skeleton__bar"></span>
							<span class="bdc-skeleton__field bdc-score-skeleton__bar bdc-score-skeleton__bar--short"></span>
						</div>
					</div>
				</section>
			<?php endif; ?>

			<?php
			$pathao = BDC_Couriers::get( 'pathao' );
			if ( 'pathao' === $current && $pathao && $pathao->is_active() ) :
				?>
				<section class="bdc-sf-account bdc-pathao-account" data-courier="pathao" data-from="<?php echo esc_attr( $period['from'] ); ?>" data-to="<?php echo esc_attr( $period['to'] ); ?>" aria-live="polite">
					<header class="bdc-sf-account__head">
						<span class="bdc-sf-account__title">
							<?php echo BDC_View::badge( $pathao ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							<?php esc_html_e( 'Your Pathao account', 'bd-courier' ); ?>
						</span>
						<button type="button" class="button bdc-sf-account__refresh" title="<?php esc_attr_e( 'Ask Pathao for the latest totals, and the status of parcels still on the way', 'bd-courier' ); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Update from Pathao', 'bd-courier' ); ?></button>
					</header>
					<div class="bdc-sf-account__body">
						<div class="bdc-score-skeleton" aria-busy="true">
							<span class="bdc-skeleton__field bdc-score-skeleton__bar"></span>
							<span class="bdc-skeleton__field bdc-score-skeleton__bar bdc-score-skeleton__bar--short"></span>
						</div>
					</div>
				</section>
			<?php endif; ?>

			<?php if ( 'pathao' === $current ) : ?>
				<?php self::pathao_manual_html( BDC_Pathao_Parcels::between( $period['start'], $period['end'] ) ); ?>
				<h2><?php esc_html_e( 'Website parcels only', 'bd-courier' ); ?></h2>
			<?php endif; ?>

			<?php if ( ! $total['sent'] ) : ?>
				<div class="bdc-reports__empty">
					<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
					<p><strong><?php esc_html_e( 'No parcels in this period', 'bd-courier' ); ?></strong></p>
					<p>
						<?php
						/* translators: %s: courier names, e.g. "Steadfast" or "Steadfast or Pathao" */
						echo esc_html( sprintf( __( 'Try a longer period, or send an order with %s from the Orders screen.', 'bd-courier' ), isset( $tabs[ $current ] ) ? $tabs[ $current ]->label() : BDC_Couriers::names() ) );
						?>
					</p>
				</div>
			<?php else : ?>

				<div class="bdc-stats">
					<?php
					self::stat( 'archive', __( 'Parcels sent', 'bd-courier' ), number_format_i18n( $total['sent'] ), sprintf( /* translators: %d: parcels still on the way */ __( '%d still on the way', 'bd-courier' ), $total['on_the_way'] + $total['hold'] ) );
					self::stat( 'yes-alt', __( 'Delivery success', 'bd-courier' ), null === $rate ? '—' : $rate . '%', __( 'of parcels that have finished', 'bd-courier' ), 'good' );
					self::stat( 'money-alt', __( 'Cash collected', 'bd-courier' ), BDC_View::money( $total['cod_collected'] ), __( 'from delivered parcels', 'bd-courier' ), 'good' );
					self::stat( 'clock', __( 'Cash still out', 'bd-courier' ), BDC_View::money( $total['cod_out'] ), __( 'parcels on the way or on hold', 'bd-courier' ), 'warn' );
					self::stat( 'tag', __( 'Delivery fees', 'bd-courier' ), BDC_View::money( $total['fees'] ), __( 'as reported by the couriers', 'bd-courier' ) );
					?>
				</div>

				<h2><?php echo esc_html( count( $couriers ) > 1 ? __( 'Side by side', 'bd-courier' ) : __( 'In detail', 'bd-courier' ) ); ?></h2>
				<?php
				$sides = array_values( $couriers );
				$pair  = 2 === count( $sides );
				$cell  = function ( array $sum, $key, $type ) {
					if ( 'rate' === $type ) {
						$value = self::success_rate( $sum );
						return null === $value ? '—' : $value . '%';
					}
					if ( 'money' === $type ) {
						return BDC_View::money( $sum[ $key ] );
					}
					return number_format_i18n( $sum[ $key ] );
				};
				$lines = array(
					'sent'          => array( __( 'Parcels sent', 'bd-courier' ), 'count' ),
					'delivered'     => array( __( 'Delivered', 'bd-courier' ), 'count' ),
					'partial'       => array( __( 'Partial delivery', 'bd-courier' ), 'count' ),
					'returned'      => array( __( 'Returned or cancelled', 'bd-courier' ), 'count' ),
					'hold'          => array( __( 'On hold at courier', 'bd-courier' ), 'count' ),
					'on_the_way'    => array( __( 'On the way', 'bd-courier' ), 'count' ),
					'rate'          => array( __( 'Delivery success', 'bd-courier' ), 'rate' ),
					'cod_all'       => array( __( 'Cash to collect (all parcels)', 'bd-courier' ), 'money' ),
					'cod_collected' => array( __( 'Cash collected (delivered)', 'bd-courier' ), 'money' ),
					'cod_out'       => array( __( 'Cash still out', 'bd-courier' ), 'money' ),
					'fees'          => array( __( 'Delivery fees', 'bd-courier' ), 'money' ),
				);
				?>
				<div class="bdc-table-scroll bdc-versus-wrap">
					<table class="bdc-reports__table bdc-versus <?php echo count( $sides ) > 1 ? "" : "bdc-versus--single"; ?>">
						<thead>
							<tr>
								<th class="bdc-versus__metric"><?php echo esc_html( count( $sides ) > 1 ? __( 'Compared', 'bd-courier' ) : __( 'Details', 'bd-courier' ) ); ?></th>
									<?php foreach ( $sides as $side ) : ?>
										<th class="bdc-versus__side"><?php echo BDC_View::badge( $side ); // phpcs:ignore WordPress.Security.EscapeOutput ?></th>
									<?php endforeach; ?>
									<?php if ( count( $sides ) > 1 ) : ?>
										<th class="bdc-versus__total"><?php esc_html_e( 'Total', 'bd-courier' ); ?></th>
									<?php endif; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $lines as $key => $line ) : ?>
								<?php
									$values = array();
									foreach ( $sides as $side ) {
										$sum      = $report['couriers'][ $side->id() ];
										$values[] = 'rate' === $line[1] ? self::success_rate( $sum ) : $sum[ $key ];
									}
									// With two couriers, highlight the one ahead on this line (more is better, except returns and money still out).
									$lead = -1;
									if ( $pair && null !== $values[0] && null !== $values[1] && $values[0] != $values[1] && in_array( $key, array( 'delivered', 'rate', 'cod_collected', 'returned', 'cod_out' ), true ) ) { // phpcs:ignore
										$lower_better = in_array( $key, array( 'returned', 'cod_out' ), true );
										$lead         = ( $values[0] > $values[1] ) !== $lower_better ? 0 : 1;
									}
									?>
									<tr class="<?php echo in_array( $key, array( 'rate', 'cod_all' ), true ) ? 'bdc-reports__divider' : ''; ?>">
										<th scope="row" class="bdc-versus__metric"><?php echo esc_html( $line[0] ); ?></th>
										<?php foreach ( $sides as $index => $side ) : ?>
											<td class="bdc-versus__side <?php echo $index === $lead ? 'is-ahead' : ''; ?>"><?php echo esc_html( $cell( $report['couriers'][ $side->id() ], $key, $line[1] ) ); ?></td>
										<?php endforeach; ?>
										<?php if ( count( $sides ) > 1 ) : ?>
											<td class="bdc-versus__total"><?php echo esc_html( $cell( $total, $key, $line[1] ) ); ?></td>
										<?php endif; ?>
									</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php self::chart( $report['days'], $couriers ); ?>

				<p class="bdc-reports__notes">
					<?php esc_html_e( 'How these are counted: delivery success looks only at parcels that have finished (delivered, partly delivered, returned or cancelled). Partial deliveries are left out of the cash figures, unless the courier has told how much was collected. Delivery fees are included only where the courier has reported the fee.', 'bd-courier' ); ?>
					<?php esc_html_e( 'The period goes by the day a parcel was sent, so it will not match a courier invoice for the same dates.', 'bd-courier' ); ?>
					<?php echo esc_html( self::estimated_note( $total['estimated'] ) ); ?>
				</p>

			<?php endif; ?>
		</div>
		<?php
	}

	private static function stat( $icon, $label, $value, $hint = '', $tone = '' ) {
		printf(
			'<div class="bdc-stat %s"><span class="bdc-stat__icon dashicons dashicons-%s" aria-hidden="true"></span><span class="bdc-stat__label">%s</span><strong class="bdc-stat__value">%s</strong>%s</div>',
			$tone ? 'bdc-stat--' . esc_attr( $tone ) : '',
			esc_attr( $icon ),
			esc_html( $label ),
			esc_html( $value ),
			$hint ? '<span class="bdc-stat__hint">' . esc_html( $hint ) . '</span>' : ''
		);
	}

	/** Parcels sent per day, one bar per courier. */
	private static function chart( array $days, array $couriers ) {
		if ( count( $days ) < 2 || count( $days ) > 62 ) {
			return;
		}

		$max = 1;
		foreach ( $days as $counts ) {
			$max = max( $max, max( $counts ) );
		}
		// A round top line a little above the tallest bar.
		$top  = (int) ( ceil( $max / 4 ) * 4 );
		$step = max( 1, (int) ceil( count( $days ) / 16 ) );
		$i    = 0;
		?>
		<h2><?php esc_html_e( 'Parcels sent per day', 'bd-courier' ); ?></h2>
		<div class="bdc-chart" role="img" aria-label="<?php esc_attr_e( 'Bar chart of parcels sent per day by courier. The same numbers are in the CSV download.', 'bd-courier' ); ?>">
			<div class="bdc-chart__legend">
				<?php foreach ( $couriers as $courier ) : ?>
					<span><i class="bdc-chart__key bdc-chart__bar--<?php echo esc_attr( $courier->id() ); ?>"></i><?php echo esc_html( $courier->label() ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="bdc-chart__frame">
				<div class="bdc-chart__axis" aria-hidden="true">
					<span><?php echo esc_html( $top ); ?></span>
					<span><?php echo esc_html( $top / 2 ); ?></span>
					<span>0</span>
				</div>
				<div class="bdc-chart__plot" style="--bdc-days: <?php echo esc_attr( count( $days ) ); ?>;">
					<?php foreach ( $days as $date => $counts ) : ?>
						<?php
						$parts = array();
						foreach ( $counts as $id => $count ) {
							$parts[] = $couriers[ $id ]->label() . ' ' . $count;
						}
						$stamp = strtotime( $date . ' 12:00:00' );
						?>
						<div class="bdc-chart__day" title="<?php echo esc_attr( wp_date( 'j M', $stamp, self::zone() ) . ' — ' . implode( ', ', $parts ) ); ?>">
							<div class="bdc-chart__bars">
								<?php foreach ( $counts as $id => $count ) : ?>
									<i class="bdc-chart__bar bdc-chart__bar--<?php echo esc_attr( $id ); ?>" style="height: <?php echo esc_attr( round( $count / $top * 100, 1 ) ); ?>%;"></i>
								<?php endforeach; ?>
							</div>
							<span class="bdc-chart__date"><?php echo 0 === $i % $step ? esc_html( wp_date( 'j M', $stamp, self::zone() ) ) : '&nbsp;'; ?></span>
						</div>
						<?php ++$i; ?>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/* ---- CSV ---- */

	public static function csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to download reports.', 'bd-courier' ) );
		}
		check_admin_referer( 'bdc_report_csv' );

		$period = self::period();
		$rows   = self::parcels( $period );
		if ( 'pathao' === self::current() ) {
			$rows = array_merge( $rows, BDC_Pathao_Parcels::between( $period['start'], $period['end'] ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bd-courier-' . self::current() . '-' . $period['from'] . '-to-' . $period['to'] . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // So Excel reads Bangla and the ৳ sign correctly.

		fputcsv(
			$out,
			array(
				__( 'Order', 'bd-courier' ),
				__( 'Courier', 'bd-courier' ),
				__( 'Consignment ID', 'bd-courier' ),
				__( 'Parcel status', 'bd-courier' ),
				__( 'Courier status', 'bd-courier' ),
				__( 'Cash to collect', 'bd-courier' ),
				__( 'Cash taken from order total', 'bd-courier' ),
				__( 'Cash collected', 'bd-courier' ),
				__( 'Entered in Pathao', 'bd-courier' ),
				__( 'Delivery fee', 'bd-courier' ),
				__( 'Sent', 'bd-courier' ),
				__( 'Customer', 'bd-courier' ),
				__( 'Phone', 'bd-courier' ),
			)
		);

		foreach ( $rows as $row ) {
			$courier = BDC_Couriers::get( $row['courier'] );
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_safe' ),
					array(
						$row['order'],
						$courier->label(),
						$row['consignment'],
						BDC_Statuses::label( $row['status'] ),
						$courier->status_label( $row['raw_status'] ),
						$row['cod'],
						$row['estimated'] ? __( 'Yes', 'bd-courier' ) : '',
						null === $row['collected'] ? '' : $row['collected'],
						$row['manual'] ? __( 'Yes', 'bd-courier' ) : '',
						null === $row['fee'] ? '' : $row['fee'],
						wp_date( 'Y-m-d H:i', $row['sent_at'], self::zone() ),
						$row['name'],
						$row['phone'],
					)
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Stops a cell that starts with = + - @ being run as a formula by a spreadsheet. Phone numbers stay text. */
	private static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
