<?php
/**
 * StaffNotifier class file
 *
 * @package payuni
 */

namespace WPBrewer\Payuni\Payment\Utils;

use WPBrewer\Payuni\Payment\PayuniPayment;

defined( 'ABSPATH' ) || exit;

/**
 * Email the shop staff when a PAYUNi order needs a manual check.
 */
class StaffNotifier {

	/**
	 * Option holding the comma-separated notification recipients.
	 *
	 * @var string
	 */
	const NOTIFY_EMAILS_OPTION = 'payuni_payment_notify_emails';

	/**
	 * Get the notification recipients from the plugin settings.
	 *
	 * Defaults to the site admin email until the setting is saved. An empty setting sends no email.
	 *
	 * @return array Valid, unique email addresses.
	 */
	public static function get_recipients() {
		$recipients = array();
		$setting    = (string) get_option( self::NOTIFY_EMAILS_OPTION, get_option( 'admin_email' ) );

		foreach ( explode( ',', $setting ) as $email ) {
			$email = sanitize_email( trim( $email ) );
			if ( '' !== $email && is_email( $email ) ) {
				$recipients[] = $email;
			}
		}

		return array_values( array_unique( $recipients ) );
	}

	/**
	 * Record that the staff was notified about this order for this reason.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $reason Reason key, e.g. "hold_stock_paid".
	 *
	 * @return bool True the first time for this order and reason, false when already recorded.
	 */
	public static function mark_once( $order, $reason ) {
		$notified = $order->get_meta( OrderMeta::STAFF_NOTIFIED );
		$notified = is_array( $notified ) ? $notified : array();

		if ( in_array( $reason, $notified, true ) ) {
			return false;
		}

		$notified[] = $reason;
		$order->update_meta_data( OrderMeta::STAFF_NOTIFIED, $notified );
		$order->save();

		return true;
	}

	/**
	 * Whether the staff was already notified about this order for this reason.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $reason Reason key.
	 *
	 * @return bool
	 */
	public static function was_notified( $order, $reason ) {
		$notified = $order->get_meta( OrderMeta::STAFF_NOTIFIED );

		return is_array( $notified ) && in_array( $reason, $notified, true );
	}

	/**
	 * Send a plain-text email about an order to the notification recipients.
	 *
	 * @param \WC_Order $order The order.
	 * @param array     $lines Message lines. The order status and edit link are appended.
	 *
	 * @return bool Whether the email was sent.
	 */
	public static function send( $order, $lines ) {
		$recipients = self::get_recipients();

		if ( empty( $recipients ) ) {
			PayuniPayment::log( sprintf( 'No PAYUNi notification recipients set; skipped email for order %s.', $order->get_id() ) );
			return false;
		}

		$subject = sprintf(
			/* translators: 1: Site name 2: Order number */
			__( '[%1$s] PAYUNi order #%2$s needs a manual check', 'wpbr-payuni-payment' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$order->get_order_number()
		);

		$lines[] = '';
		/* translators: %s: Order status */
		$lines[] = sprintf( __( 'Order status: %s', 'wpbr-payuni-payment' ), wc_get_order_status_name( $order->get_status() ) );
		/* translators: %s: Order edit URL */
		$lines[] = sprintf( __( 'Order: %s', 'wpbr-payuni-payment' ), $order->get_edit_order_url() );

		$sent = wp_mail( $recipients, $subject, implode( "\n", $lines ) );

		PayuniPayment::log(
			sprintf(
				'%s PAYUNi staff notification for order %s to %s.',
				$sent ? 'Sent' : 'Failed to send',
				$order->get_id(),
				implode( ', ', $recipients )
			),
			$sent ? 'info' : 'error'
		);

		return $sent;
	}
}
