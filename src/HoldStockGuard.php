<?php
/**
 * HoldStockGuard class file
 *
 * @package payuni
 */

namespace WPBrewer\Payuni\Payment;

use WPBrewer\Payuni\Payment\Api\PaymentRequest;
use WPBrewer\Payuni\Payment\Utils\OrderMeta;
use WPBrewer\Payuni\Payment\Utils\StaffNotifier;
use WPBrewer\Payuni\Payment\Utils\TradeStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Query PAYUNi before WooCommerce cancels an unpaid order when the hold stock time is up.
 *
 * Only cancels when PAYUNi confirms the order was not paid. When it was paid, the result is not
 * final yet, or the query fails, the order is kept and the staff is notified. This class never
 * completes an order: only Notify changes the order status automatically.
 */
class HoldStockGuard {

	/**
	 * Gateway id prefix of this plugin's payment methods.
	 *
	 * @var string
	 */
	const GATEWAY_PREFIX = 'payuni-upp-';

	/**
	 * Max payment attempts (MerTradeNo serials) to query per order.
	 *
	 * @var int
	 */
	const MAX_SERIALS = 10;

	/**
	 * Staff notification reason: PAYUNi shows the order was paid.
	 *
	 * @var string
	 */
	const REASON_PAID = 'hold_stock_paid';

	/**
	 * Staff notification reason: PAYUNi result is not final (TradeStatus 0 or 8).
	 *
	 * @var string
	 */
	const REASON_UNCERTAIN = 'hold_stock_uncertain';

	/**
	 * Staff notification reason: the PAYUNi query failed.
	 *
	 * @var string
	 */
	const REASON_QUERY_FAILED = 'hold_stock_query_failed';

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'filter_cancel_unpaid_order' ), 10, 2 );
	}

	/**
	 * Decide whether WooCommerce may cancel an unpaid PAYUNi order at hold stock timeout.
	 *
	 * Hooked to `woocommerce_cancel_unpaid_order`.
	 *
	 * @param bool      $should_cancel Whether WooCommerce would cancel the order.
	 * @param \WC_Order $order         The unpaid order.
	 *
	 * @return bool
	 */
	public static function filter_cancel_unpaid_order( $should_cancel, $order ) {
		if ( ! $should_cancel || ! $order instanceof \WC_Order ) {
			return $should_cancel;
		}

		if ( 0 !== strpos( (string) $order->get_payment_method(), self::GATEWAY_PREFIX ) ) {
			return $should_cancel;
		}

		if ( $order->is_paid() || ! $order->has_status( 'pending' ) ) {
			return $should_cancel;
		}

		$order_id = $order->get_id();

		// Already known as paid: keep it for the staff, do not query again.
		if ( StaffNotifier::was_notified( $order, self::REASON_PAID ) ) {
			PayuniPayment::log( sprintf( 'Hold stock: order %s kept, PAYUNi already showed it as paid.', $order_id ) );
			return false;
		}

		$mer_trade_nos = self::get_mer_trade_nos( $order );
		if ( empty( $mer_trade_nos ) ) {
			PayuniPayment::log( sprintf( 'Hold stock: order %s has no PAYUNi payment attempt, allow cancel.', $order_id ) );
			return true;
		}

		$summary   = array();
		$uncertain = null;

		foreach ( $mer_trade_nos as $mer_trade_no ) {
			$trade = PaymentRequest::query_trade( $mer_trade_no );

			if ( is_wp_error( $trade ) ) {
				if ( 'payuni_query_not_found' === $trade->get_error_code() ) {
					$summary[] = $mer_trade_no . ': ' . __( 'No such trade', 'wpbr-payuni-payment' );
					continue;
				}

				self::keep_and_notify(
					$order,
					self::REASON_QUERY_FAILED,
					sprintf(
						/* translators: 1: MerTradeNo 2: error message */
						__( 'PAYUNi query failed before the hold stock timeout cancellation (MerTradeNo: %1$s, %2$s). The order was not cancelled and will be checked again later. Please verify the payment manually.', 'wpbr-payuni-payment' ),
						$mer_trade_no,
						$trade->get_error_message()
					)
				);
				return false;
			}

			$status = $trade['TradeStatus'];

			if ( TradeStatus::PAID === $status ) {
				self::keep_and_notify(
					$order,
					self::REASON_PAID,
					sprintf(
						/* translators: 1: MerTradeNo 2: PAYUNi TradeNo (UNi number) 3: Trade amount */
						__( 'PAYUNi shows this order was paid (MerTradeNo: %1$s, UNi number: %2$s, amount: %3$s), but Notify has not been received. The order was not cancelled by the hold stock timeout and its status was not changed. Please check the order on this site and the trade on the PAYUNi merchant site, then update the order status manually.', 'wpbr-payuni-payment' ),
						$mer_trade_no,
						$trade['TradeNo'],
						$trade['TradeAmt']
					)
				);
				return false;
			}

			if ( in_array( $status, array( TradeStatus::CREDIT_VALID_OR_GET_NUMBER_SUCCESS, TradeStatus::TBC ), true ) ) {
				// Not final; keep looking in case another attempt was paid.
				if ( null === $uncertain ) {
					$uncertain = $trade;
				}
				continue;
			}

			if ( in_array( $status, array( TradeStatus::FAIL, TradeStatus::CANCEL, TradeStatus::EXPIRED, TradeStatus::UNPAID ), true ) ) {
				$summary[] = sprintf( '%s: %s (%s)', $mer_trade_no, TradeStatus::get_name( $status, $order->get_payment_method() ), $status );
				continue;
			}

			self::keep_and_notify(
				$order,
				self::REASON_QUERY_FAILED,
				sprintf(
					/* translators: 1: MerTradeNo 2: error message */
					__( 'PAYUNi query failed before the hold stock timeout cancellation (MerTradeNo: %1$s, %2$s). The order was not cancelled and will be checked again later. Please verify the payment manually.', 'wpbr-payuni-payment' ),
					$mer_trade_no,
					'Unknown TradeStatus: ' . $status
				)
			);
			return false;
		}

		if ( null !== $uncertain ) {
			self::keep_and_notify(
				$order,
				self::REASON_UNCERTAIN,
				sprintf(
					/* translators: 1: MerTradeNo 2: Trade status name 3: Trade status code */
					__( 'PAYUNi trade result is not final yet (MerTradeNo: %1$s, trade status: %2$s (%3$s)). The order was not cancelled by the hold stock timeout and will be checked again later. Please verify the payment manually.', 'wpbr-payuni-payment' ),
					$uncertain['MerTradeNo'],
					TradeStatus::get_name( $uncertain['TradeStatus'], $order->get_payment_method() ),
					$uncertain['TradeStatus']
				)
			);
			return false;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: Query result of each PAYUNi payment attempt */
				__( 'PAYUNi query before the hold stock timeout cancellation found no paid trade: %s', 'wpbr-payuni-payment' ),
				implode( '; ', $summary )
			)
		);
		PayuniPayment::log( sprintf( 'Hold stock: order %s not paid on PAYUNi (%s), allow cancel.', $order_id, implode( '; ', $summary ) ) );

		return true;
	}

	/**
	 * Get the MerTradeNo of each PAYUNi payment attempt of an order, latest first.
	 *
	 * Built from the payment serial saved before each redirect, so it also works when
	 * neither Return nor Notify has been received.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return array
	 */
	private static function get_mer_trade_nos( $order ) {
		$mer_trade_nos = array();

		$saved = (string) $order->get_meta( PayuniPayment::get_order_meta_key( $order, OrderMeta::PAYUNI_ORDER_NO ) );
		if ( '' !== $saved ) {
			$mer_trade_nos[] = $saved;
		}

		$serial = absint( $order->get_meta( OrderMeta::PAYUNI_ORDER_SERIAL ) );
		$oldest = max( 1, $serial - self::MAX_SERIALS + 1 );

		for ( $i = $serial; $i >= $oldest && $i > 0; $i-- ) {
			$mer_trade_nos[] = $order->get_id() . '-' . $i;
		}

		return array_values( array_unique( $mer_trade_nos ) );
	}

	/**
	 * Keep the order: add a note and email the staff, only once per order and reason.
	 *
	 * @param \WC_Order $order   The order.
	 * @param string    $reason  Staff notification reason key.
	 * @param string    $message Note and email message.
	 *
	 * @return void
	 */
	private static function keep_and_notify( $order, $reason, $message ) {
		PayuniPayment::log( sprintf( 'Hold stock: order %s kept (%s).', $order->get_id(), $reason ) );

		if ( ! StaffNotifier::mark_once( $order, $reason ) ) {
			return;
		}

		$order->add_order_note( $message );
		StaffNotifier::send( $order, array( $message ) );
	}
}
