<?php

/**
 * Netgíró WooCommerce Payment Gateway
 *
 * @package Netgiro\Payments
 * @version 5.1.4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Netgiro_Gateway Class
 *
 * Handles the integration between WooCommerce and Netgíró payment services.
 * This class extends WC_Payment_Gateway to implement the Netgíró payment gateway
 * functionality in WooCommerce checkout.
 *
 * @property string $application_id
 * @property string $secretkey
 * @property string $cancel_page_id
 * @property string $payment_gateway_url
 * @property Netgiro_API $api
 */
class Netgiro_Gateway extends WC_Payment_Gateway {




	const META_KEY_NETGIRO_STATUS     = '_netgiro_payment_status';
	const META_KEY_CALLBACK_VALIDATED = '_netgiro_callback_validated';
	const META_KEY_PAYMENT_REFERENCE  = '_netgiro_payment_reference';

	const FLAG_AUTHORIZED = 'NETGIRO_AUTHORIZED';
	const FLAG_CONFIRMED  = 'NETGIRO_CONFIRMED';
	const FLAG_REFUNDED   = 'NETGIRO_REFUNDED';
	const FLAG_CANCELLED  = 'NETGIRO_CANCELLED';


	/** @var Netgiro_API */
	public $api;

	/** @var string */
	public $application_id;

	/** @var string */
	public $secretkey;

	/** @var string */
	public $cancel_page_id;

	/** @var string */
	public $payment_gateway_url;
	/**
	 * Netgiro Payment Gateway
	 *
	 * @property string $id
	 * @property string $method_title
	 * @property string $method_description
	 * @property bool $has_fields
	 * @property array $supports
	 * @property string $title
	 * @property string $description
	 * @property string $application_id
	 * @property string $secretkey
	 * @property string $cancel_page_id
	 * @property string $payment_gateway_url
	 * @property Netgiro_API $api
	 */
	public function __construct() {
		$this->id                 = 'netgiro';
		$this->method_title       = __( 'Netgíró', 'netgiro-payment-gateway-for-woocommerce' );
		$this->method_description = __( 'Accept payments via Netgíró.', 'netgiro-payment-gateway-for-woocommerce' );
		$this->has_fields         = false;
		$this->icon               = plugin_dir_url( __FILE__ ) . '../assets/images/logo_x25_netgiro.png';

		$this->supports = array( 'products', 'refunds' );

		// Load settings.
		$this->init_form_fields();
		$this->init_settings();

		$is_test_mode = ( 'yes' === $this->get_option( 'test', 'no' ) );

		$this->title               = $this->get_option( 'title' );
		$this->description         = $this->get_option( 'description' );
		$this->application_id      = $this->get_option( 'application_id' );
		$this->secretkey           = $this->get_option( 'secretkey' );
		$this->cancel_page_id      = $this->get_option( 'cancel_page_id' );
		$this->payment_gateway_url = $is_test_mode
			? 'https://securepay.test.netgiro.is/'
			: 'https://securepay.netgiro.is/v1/';

		$this->api = new Netgiro_API( $is_test_mode, $this->secretkey, $this->application_id );

		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'generate_payment_form' ) );
		add_action( 'woocommerce_api_wc_' . $this->id, array( $this, 'process_netgiro_return' ) );
		add_action( 'woocommerce_api_wc_' . $this->id . '_callback', array( $this, 'process_netgiro_callback' ) );
		add_action( 'woocommerce_order_status_on-hold_to_processing', array( $this, 'maybe_confirm_payment_on_status_change' ), 10, 1 );
		add_action( 'woocommerce_order_status_on-hold_to_completed', array( $this, 'maybe_confirm_payment_on_status_change' ), 10, 1 );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = Netgiro_Settings::get_form_fields();
	}

	/**
	 * Process payment in WooCommerce, returning instructions for redirect.
	 *
	 * @param int $order_id The WooCommerce order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		if ( ! $this->has_valid_credentials() ) {
			wc_add_notice( __( 'Netgíró is temporarily unavailable. Please choose another payment method.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'netgiro' !== $order->get_payment_method() || ! $order->has_status( array( 'pending', 'failed' ) ) || ! $order->needs_payment() ) {
			wc_add_notice( __( 'Invalid order.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$this->begin_new_payment_attempt( $order );
		} catch ( Throwable $error ) {
			wc_add_notice( __( 'Netgíró is temporarily unavailable. Please choose another payment method.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Generate the payment form and redirect to Netgíró.
	 *
	 * @param int $order_id The WooCommerce order ID.
	 */
	public function generate_payment_form( int $order_id ): void {
		if ( ! $this->has_valid_credentials() ) {
			wc_add_notice( __( 'Netgíró is temporarily unavailable. Please choose another payment method.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'netgiro' !== $order->get_payment_method() || ! $order->has_status( array( 'pending', 'failed' ) ) || ! $order->needs_payment() ) {
			wc_add_notice( __( 'Invalid order.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
			return;
		}

		if ( '' === (string) $order->get_meta( self::META_KEY_PAYMENT_REFERENCE, true ) ) {
			if ( '' !== $order->get_transaction_id() || $order->get_meta( self::META_KEY_CALLBACK_VALIDATED, true ) || $order->get_meta( self::META_KEY_NETGIRO_STATUS, true ) ) {
				wc_add_notice( __( 'Invalid order.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
				return;
			}
			try {
				$this->begin_new_payment_attempt( $order );
			} catch ( Throwable $error ) {
				wc_add_notice( __( 'Netgíró is temporarily unavailable. Please choose another payment method.', 'netgiro-payment-gateway-for-woocommerce' ), 'error' );
				return;
			}
		}

		$payment_form = new Netgiro_Payment_Form( $this );
		$payment_form->generate_netgiro_form( $order_id );
	}

	/**
	 * Start a fresh payment attempt before redirecting to Netgíró.
	 *
	 * Bind each attempt to its own signed reference before redirecting.
	 *
	 * @param WC_Order $order Order receiving a new payment attempt.
	 */
	protected function begin_new_payment_attempt( WC_Order $order ): void {
		$reference = $order->get_id() . '-' . bin2hex( random_bytes( 8 ) );
		$order->update_meta_data( self::META_KEY_PAYMENT_REFERENCE, $reference );
		$order->set_transaction_id( '' );
		$order->delete_meta_data( self::META_KEY_CALLBACK_VALIDATED );
		$order->delete_meta_data( self::META_KEY_NETGIRO_STATUS );
		if ( ! $order->save() ) {
			throw new RuntimeException( 'Unable to save payment reference.' );
		}
		$saved_order = wc_get_order( $order->get_id() );
		if ( ! $saved_order instanceof WC_Order || ! hash_equals( $reference, (string) $saved_order->get_meta( self::META_KEY_PAYMENT_REFERENCE, true ) ) || '' !== $saved_order->get_transaction_id() || $saved_order->get_meta( self::META_KEY_CALLBACK_VALIDATED, true ) || $saved_order->get_meta( self::META_KEY_NETGIRO_STATUS, true ) ) {
			throw new RuntimeException( 'Unable to verify saved payment reference.' );
		}
	}

	/**
	 * Resolve an order ID without changing the signed reference.
	 *
	 * @param string $reference Payment reference.
	 * @return int Order ID, or zero for a malformed reference.
	 */
	protected function get_order_id_from_reference( string $reference ): int {
		if ( ! preg_match( '/\A([1-9][0-9]*)(?:-[a-f0-9]{16})?\z/', $reference, $matches ) ) {
			return 0;
		}
		$order_id = absint( $matches[1] );
		return (string) $order_id === $matches[1] ? $order_id : 0;
	}

	/**
	 * Match the current attempt, retaining legacy references for older orders.
	 *
	 * @param WC_Order $order Order being validated.
	 * @param string   $reference Full signed payment reference.
	 * @return bool Whether the reference belongs to the current attempt.
	 */
	protected function is_current_payment_reference( WC_Order $order, string $reference ): bool {
		$current_reference = (string) $order->get_meta( self::META_KEY_PAYMENT_REFERENCE, true );
		if ( '' === $current_reference ) {
			return (string) $order->get_id() === $reference;
		}
		return hash_equals( $current_reference, $reference );
	}

	/**
	 * Do not offer payments with missing credentials.
	 */
	public function has_valid_credentials(): bool {
		return '' !== trim( (string) $this->secretkey ) && '' !== trim( (string) $this->application_id );
	}

	public function is_available() {
		return $this->has_valid_credentials() && parent::is_available();
	}

	/**
	 * Handle Netgíró server callback (PaymentConfirmedURL) for ConfirmationType=1.
	 *
	 * This is called by Netgíró server-to-server BEFORE the customer is redirected back.
	 * Validates the callback parameters and signature, then confirms the payment.
	 * Must respond with "OK" (HTTP 200) for Netgíró to proceed with customer redirect.
	 */
	public function process_netgiro_callback(): void {
		if ( '' === trim( (string) $this->secretkey ) ) {
			status_header( 403 );
			echo 'ERROR: Gateway not configured';
			exit;
		}

		$logger = wc_get_logger();
		$logger->info( 'Netgíró callback process started.', array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );

		// Netgíró can send callback as GET or POST, check both
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Processing callback data from Netgíró payment gateway, validated via cryptographic signature
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];

		// Handle JSON POST body or form-encoded POST
		if ( $is_post && empty( $_POST ) ) {
			$raw_input = file_get_contents( 'php://input' );
			$json_data = json_decode( $raw_input, true );
			$source    = is_array( $json_data ) ? $json_data : $_GET;
			$logger->info( 'Callback: Parsed JSON POST body', array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		} else {
			$source = $is_post ? $_POST : $_GET;
		}

		// Preserve the exact signed reference; its format is strictly validated below.
		$reference_number  = isset( $source['ng_referenceNumber'] ) && is_string( $source['ng_referenceNumber'] ) ? wp_unslash( $source['ng_referenceNumber'] ) : '';
		$transaction_id    = isset( $source['ng_transactionid'] ) ? sanitize_text_field( wp_unslash( $source['ng_transactionid'] ) ) : '';
		$invoice_number    = isset( $source['ng_invoiceNumber'] ) ? sanitize_text_field( wp_unslash( $source['ng_invoiceNumber'] ) ) : '';
		$total_amount      = isset( $source['ng_totalAmount'] ) ? sanitize_text_field( wp_unslash( $source['ng_totalAmount'] ) ) : '';
		$status            = isset( $source['ng_status'] ) ? sanitize_text_field( wp_unslash( $source['ng_status'] ) ) : '';
		$netgiro_signature = isset( $source['ng_netgiroSignature'] ) ? sanitize_text_field( wp_unslash( $source['ng_netgiroSignature'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $this->get_order_id_from_reference( $reference_number ) || empty( $transaction_id ) || empty( $invoice_number ) || ! ctype_digit( $total_amount ) || ! in_array( $status, array( '1', '2', '5' ), true ) || empty( $netgiro_signature ) ) {
			$logger->error( 'Callback: Missing required parameters.', array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			status_header( 400 );
			echo 'ERROR: Missing required parameters';
			exit;
		}

		$order_id = $this->get_order_id_from_reference( $reference_number );
		$order    = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			$logger->error( "Callback: Order with ID {$order_id} not found.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			status_header( 404 );
			echo 'ERROR: Order not found';
			exit;
		}

		// Verify payment method
		if ( $order->get_payment_method() !== $this->id ) {
			$logger->error( "Callback: Order {$order_id} is not a Netgíró payment.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			status_header( 400 );
			echo 'ERROR: Invalid payment method';
			exit;
		}

		// Validate signature using SHA256(SecretKey + ReferenceNumber + TransactionId + InvoiceNumber + TotalAmount + Status)
		$secret_key     = $this->secretkey;
		$signature_data = $secret_key . $reference_number . $transaction_id . $invoice_number . $total_amount . $status;
		$expected_hash  = hash( 'sha256', $signature_data );

		if ( ! hash_equals( $expected_hash, $netgiro_signature ) ) {
			$logger->error(
				'Callback: Signature mismatch.',
				array(
					'source'   => 'netgiro-payment-gateway-for-woocommerce',
					'order_id' => $order_id,
				)
			);
			status_header( 403 );
			echo 'ERROR: Signature mismatch';
			exit;
		}

		// Verify total amount matches order total
		$order_total = (int) round( $order->get_total() );
		if ( (int) $total_amount !== $order_total ) {
			$logger->error(
				"Callback: Amount mismatch. Expected {$order_total}, received {$total_amount}.",
				array(
					'source'   => 'netgiro-payment-gateway-for-woocommerce',
					'order_id' => $order_id,
				)
			);
			status_header( 400 );
			echo 'ERROR: Amount mismatch';
			exit;
		}

		if ( ! $this->is_current_payment_reference( $order, $reference_number ) ) {
			status_header( 409 );
			echo 'ERROR: Payment reference mismatch';
			exit;
		}

		// Reject a different transaction before acknowledging a replay or saving anything.
		$stored_transaction = $order->get_transaction_id();
		if ( '' !== $stored_transaction && $stored_transaction !== $transaction_id ) {
			status_header( 409 );
			echo 'ERROR: Transaction mismatch';
			exit;
		}

		// Never downgrade a paid, cancelled or refunded order.
		if ( ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
			$already_paid = $order->is_paid() && $stored_transaction === $transaction_id && '5' !== $status;
			status_header( $already_paid ? 200 : 409 );
			echo $already_paid ? 'OK' : 'ERROR: Order is no longer payable';
			exit;
		}

		// A validated but unpaid order requires an explicit new payment attempt.
		$callback_validated = $order->get_meta( self::META_KEY_CALLBACK_VALIDATED, true );
		if ( $callback_validated ) {
			status_header( 409 );
			echo 'ERROR: Payment already processed';
			exit;
		}

		$logger->info(
			sprintf(
				'Callback Validated => OrderID: %d, TransactionId: %s, InvoiceNumber: %s, Amount: %s, Status: %s',
				$order_id,
				$transaction_id,
				$invoice_number,
				$total_amount,
				$status
			),
			array( 'source' => 'netgiro-payment-gateway-for-woocommerce' )
		);

		// Check payment status before processing
		// Status: 1 = unconfirmed, 2 = confirmed, 5 = cancelled
		if ( '5' === $status ) {
			$logger->warning( "Callback: Order {$order_id} payment cancelled by customer (status=5).", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			$order->update_status(
				'cancelled',
				sprintf(
					// Translators: %1$s is the transaction ID
					__( 'Netgíró payment cancelled by customer. Transaction ID: %1$s', 'netgiro-payment-gateway-for-woocommerce' ),
					$transaction_id
				)
			);
			$order->set_transaction_id( $transaction_id );
			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_CANCELLED );
			$order->save();

			// Return error so Netgíró knows payment was cancelled
			status_header( 400 );
			echo 'ERROR: Payment cancelled';
			exit;
		}

		// Accept status=1 (unconfirmed/pending) or status=2 (confirmed)
		// According to Netgíró docs, callback is sent with status=1, and responding OK confirms the payment
		if ( '1' === $status ) {
			$logger->info( "Callback: Order {$order_id} payment pending (status=1). Validating to confirm.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		} elseif ( '2' === $status ) {
			$logger->info( "Callback: Order {$order_id} payment already confirmed (status=2).", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		} else {
			$logger->error( "Callback: Order {$order_id} received unknown status: {$status}.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			status_header( 400 );
			echo 'ERROR: Unknown payment status';
			exit;
		}

		// CRITICAL: Send HTTP 200 response IMMEDIATELY to prevent Netgíró timeout.
		// Netgíró has a short timeout (~5-10 seconds) and will cancel the transaction
		// if it doesn't receive "OK" in time. We send the response now, before any
		// heavy database operations (payment_complete, emails, etc.).
		ignore_user_abort( true ); // Continue processing even if connection closes.
		status_header( 200 );
		header( 'Content-Type: text/plain' );
		header( 'Connection: close' );
		header( 'Content-Length: 2' );
		echo 'OK';

		// Flush all output buffers to send response to Netgíró immediately.
		if ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		flush();

		// Close session to prevent blocking other requests.
		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		$logger->info( "Callback: HTTP 200 sent to Netgíró for order {$order_id}. Continuing with order processing.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );

		// Proceed with payment completion (status 1 or 2 are both valid)
		// Set transaction ID
		$order->set_transaction_id( $transaction_id );
		$order->save();

		// Complete payment - this triggers all WooCommerce hooks
		$order->payment_complete( $transaction_id );
		$order->add_order_note(
			sprintf(
				// Translators: %1$s is the transaction ID, %2$s is amount
				__( 'Netgíró payment confirmed via server callback. Transaction ID: %1$s, Amount: %2$s', 'netgiro-payment-gateway-for-woocommerce' ),
				$transaction_id,
				wc_price( floatval( $total_amount ) )
			)
		);

		// Mark callback as validated and set Netgíró status
		$order->update_meta_data( self::META_KEY_CALLBACK_VALIDATED, time() );
		$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_CONFIRMED );
		$order->save();

		$logger->info(
			sprintf( 'Callback: Order %d payment complete, Netgíró status set to %s.', $order_id, self::FLAG_CONFIRMED ),
			array( 'source' => 'netgiro-payment-gateway-for-woocommerce' )
		);

		// HTTP 200 response was already sent earlier (before heavy operations).
		// Exit to prevent any further output.
		exit;
	}

	/**
	 * Handle Netgíró return (PaymentSuccessfulURL).
	 *
	 * Validates ng_ parameters, signature, updates order status, and sets initial Netgíró status flag.
	 */
	public function process_netgiro_return(): void {
		if ( '' === trim( (string) $this->secretkey ) ) {
			status_header( 403 );
			exit;
		}

		$logger = wc_get_logger();

		$logger->info( 'Netgíró return process started.', array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Processing callback data from Netgíró payment gateway
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the signed reference; its exact format is strictly validated below.
		$reference_number  = isset( $_GET['ng_referenceNumber'] ) && is_string( $_GET['ng_referenceNumber'] ) ? wp_unslash( $_GET['ng_referenceNumber'] ) : '';
		$transaction_id    = isset( $_GET['ng_transactionid'] ) ? sanitize_text_field( wp_unslash( $_GET['ng_transactionid'] ) ) : '';
		$invoice_number    = isset( $_GET['ng_invoiceNumber'] ) ? sanitize_text_field( wp_unslash( $_GET['ng_invoiceNumber'] ) ) : '';
		$total_amount      = isset( $_GET['ng_totalAmount'] ) ? sanitize_text_field( wp_unslash( $_GET['ng_totalAmount'] ) ) : '';
		$status            = isset( $_GET['ng_status'] ) ? sanitize_text_field( wp_unslash( $_GET['ng_status'] ) ) : '';
		$netgiro_signature = isset( $_GET['ng_netgiroSignature'] ) ? sanitize_text_field( wp_unslash( $_GET['ng_netgiroSignature'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Processing callback data from Netgíró payment gateway

		if ( ! $this->get_order_id_from_reference( $reference_number ) || empty( $transaction_id ) || empty( $invoice_number ) || ! ctype_digit( $total_amount ) || ! in_array( $status, array( '1', '2', '5' ), true ) || empty( $netgiro_signature ) ) {
			$logger->error( 'Missing required parameters on return. Redirecting to checkout.', array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$order_id = $this->get_order_id_from_reference( $reference_number );
		$order    = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			$logger->error( "Order with ID {$order_id} not found on return. Redirecting.", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$secret_key     = $this->secretkey;
		$signature_data = $secret_key . $reference_number . $transaction_id . $invoice_number . $total_amount . $status;
		$expected_hash  = hash( 'sha256', $signature_data );

		if ( ! hash_equals( $expected_hash, $netgiro_signature ) ) {
			$logger->error(
				'Signature mismatch on return. Ignoring request.',
				array(
					'source'   => 'netgiro-payment-gateway-for-woocommerce',
					'order_id' => $order_id,
				)
			);
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// All validation must precede transaction, status, metadata and note writes.
		$stored_transaction = $order->get_transaction_id();
		if ( ! $this->is_current_payment_reference( $order, $reference_number ) || $order->get_payment_method() !== $this->id || (int) $total_amount !== (int) round( $order->get_total() ) || ( '' !== $stored_transaction && $stored_transaction !== $transaction_id ) ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		if ( ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) || ( '1' === $status && self::FLAG_AUTHORIZED === $order->get_meta( self::META_KEY_NETGIRO_STATUS, true ) ) ) {
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		$confirmation_type = $this->get_option( 'confirmation_type' );
		if ( $order->get_meta( self::META_KEY_CALLBACK_VALIDATED, true ) ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}
		$return_action     = $this->get_return_payment_action( $confirmation_type, $status );
		if ( '5' !== $status && 'invalid' === $return_action ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$order->set_transaction_id( $transaction_id );
		$order->save();

		$logger->info(
			sprintf(
				'Return Validated => OrderID: %d, TransactionId: %s, InvoiceNumber: %s, Amount: %s, Status: %s',
				$order_id,
				$transaction_id,
				$invoice_number,
				$total_amount,
				$status
			),
			array( 'source' => 'netgiro-payment-gateway-for-woocommerce' )
		);

		// Check payment status before processing
		// Status: 1 = unconfirmed, 2 = confirmed, 5 = cancelled
		if ( '5' === $status ) {
			$logger->info(
				sprintf( 'Return: Order %d cancelled by customer (status=5). Redirecting to cancel page.', $order_id ),
				array( 'source' => 'netgiro-payment-gateway-for-woocommerce' )
			);

			$order->update_status(
				'cancelled',
				sprintf(
					// Translators: %1$s is the transaction ID
					__( 'Netgíró payment cancelled by customer. Transaction ID: %1$s', 'netgiro-payment-gateway-for-woocommerce' ),
					$transaction_id
				)
			);
			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_CANCELLED );
			$order->save();

			$cancel_url = $this->cancel_page_id ? get_permalink( (int) $this->cancel_page_id ) : wc_get_checkout_url();

			WC()->cart->empty_cart();
			wp_safe_redirect( $cancel_url );
			exit;
		}

		// Handle Server Callback mode (ConfirmationType=1)
		if ( 'callback' === $return_action ) {
			$order->update_status(
				'pending',
				sprintf(
					// Translators: %1$s is the transaction ID.
					__( 'Payment authorized. Waiting for Netgíró server callback confirmation. Transaction ID: %1$s', 'netgiro-payment-gateway-for-woocommerce' ),
					$transaction_id
				)
			);

			// Show success to customer and let callback complete payment in background
			WC()->cart->empty_cart();
			$redirect_url = $this->get_return_url( $order );
			$logger->info( "Return: Redirecting user to success page: {$redirect_url}", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// Automatic confirmation must only complete a finally confirmed payment.
		if ( 'pending' === $return_action ) {
			$logger->warning(
				sprintf( 'Return: Order %d received unconfirmed automatic payment status (status=1). Leaving order pending.', $order_id ),
				array( 'source' => 'netgiro-payment-gateway-for-woocommerce' )
			);

			if ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
				$order->update_status(
					'pending',
					sprintf(
						// Translators: %1$s is the transaction ID.
						__( 'Netgíró automatic confirmation returned an unconfirmed payment (status=1). Order remains pending until payment is verified. Transaction ID: %1$s', 'netgiro-payment-gateway-for-woocommerce' ),
						$transaction_id
					)
				);
			}

			WC()->cart->empty_cart();
			$redirect_url = $this->get_return_url( $order );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// Handle Manual Confirmation mode (ConfirmationType=2)
		if ( 'manual' === $return_action ) {
			$order->update_status(
				'on-hold',
				sprintf(
					// Translators: %1$s is the transaction ID, %2$s is additional transaction information.
					__( 'Netgíró payment authorized. Please confirm this order by setting its status to Processing or Complete. Transaction ID: %1$s, %2$s', 'netgiro-payment-gateway-for-woocommerce' ),
					$transaction_id,
					wc_price( floatval( $total_amount ) )
				)
			);

			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_AUTHORIZED );
			$order->save();
			$logger->info( sprintf( 'Order %d set to on-hold, Netgíró status set to %s.', $order_id, self::FLAG_AUTHORIZED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		} else {
			$order->payment_complete( $transaction_id );
			$order->add_order_note(
				sprintf(
					// Translators: %1$s is the transaction ID, %2$s is amount
					__( 'Netgíró payment authorized and has been confirmed. Transaction ID: %1$s, Amount: %2$s', 'netgiro-payment-gateway-for-woocommerce' ),
					$transaction_id,
					wc_price( floatval( $total_amount ) )
				)
			);
			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_CONFIRMED );
			$order->save();
			$logger->info( sprintf( 'Order %d payment complete, Netgíró status set to %s.', $order_id, self::FLAG_CONFIRMED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		}

		WC()->cart->empty_cart();

		$redirect_url = $this->get_return_url( $order );
		$logger->info( "Payment update successful. Redirecting user to: {$redirect_url}", array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Decide how a validated Netgíró return should affect the order.
	 *
	 * @param string $confirmation_type Configured confirmation mode.
	 * @param string $status Netgíró payment status.
	 * @return string One of callback, pending, manual, complete, or invalid.
	 */
	protected function get_return_payment_action( string $confirmation_type, string $status ): string {
		if ( ! in_array( $status, array( '1', '2' ), true ) ) {
			return 'invalid';
		}

		if ( ! in_array( $confirmation_type, array( '0', '1', '2' ), true ) ) {
			return 'invalid';
		}

		if ( '1' === $confirmation_type ) {
			return 'callback';
		}

		if ( '0' === $confirmation_type && '1' === $status ) {
			return 'pending';
		}

		if ( '2' === $confirmation_type ) {
			return 'manual';
		}

		return 'complete';
	}

	/**
	 * Check if Netgíró payment needs confirmation when WC order status changes.
	 * This function is triggered when the order status changes from 'on-hold'.
	 * It checks the Netgíró status flag before attempting the API call.
	 *
	 * @param int $order_id
	 */
	public function maybe_confirm_payment_on_status_change( int $order_id ): void {
		$logger = wc_get_logger();
		$order  = wc_get_order( $order_id );

		if ( ! $order ) {
			$logger->warning( sprintf( 'Order %d not found in maybe_confirm_payment_on_status_change.', $order_id ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return;
		}

		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		$netgiro_status = $order->get_meta( self::META_KEY_NETGIRO_STATUS, true );

		$logger->info( sprintf( 'Status change detected for Order %d (on-hold to %s). Current Netgíró status: %s.', $order_id, $order->get_status(), $netgiro_status ? $netgiro_status : 'Not Set' ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );

		if ( self::FLAG_AUTHORIZED === $netgiro_status ) {
			$logger->info( sprintf( 'Attempting Netgíró confirmation for Order %d as status is %s.', $order_id, self::FLAG_AUTHORIZED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			$this->perform_netgiro_confirmation( $order );
		} else {
			$logger->info( sprintf( 'Skipping Netgíró confirmation for Order %d. Status is %s (expected %s).', $order_id, $netgiro_status, self::FLAG_AUTHORIZED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		}
	}

	/**
	 * Internal function to perform the actual Netgíró confirmation API call.
	 * Updates the Netgíró status flag on success.
	 *
	 * @param WC_Order $order
	 * @return bool True on success, false on failure.
	 */
	protected function perform_netgiro_confirmation( WC_Order $order ): bool {
		$order_id       = $order->get_id();
		$logger         = wc_get_logger();
		$transaction_id = $order->get_transaction_id();

		if ( ! $transaction_id ) {
			$note = __( 'Could not attempt Netgíró confirmation: No transaction ID found.', 'netgiro-payment-gateway-for-woocommerce' );
			$order->add_order_note( $note );
			$logger->error( sprintf( 'Order %d: %s', $order_id, $note ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return false;
		}

		$logger->info( sprintf( 'Calling confirm_cart API for Order %d, Transaction ID: %s', $order_id, $transaction_id ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		$response = $this->api->confirm_cart( $transaction_id );

		if ( isset( $response['success'] ) && true === $response['success'] ) {

			$note = sprintf( __( 'Netgíró payment confirmed successfully.', 'netgiro-payment-gateway-for-woocommerce' ), $transaction_id );
			$order->add_order_note( $note );
			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_CONFIRMED );
			$order->save();

			$logger->info( sprintf( 'Order %d: %s. Netgíró status updated to %s.', $order_id, $note, self::FLAG_CONFIRMED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return true;
		} else {
			$error_message = $response['message'] ?? __( 'Unknown error', 'netgiro-payment-gateway-for-woocommerce' );
			// Translators: %s error reason
			$note = sprintf( __( 'Netgíró manual confirmation failed. Reason: %s', 'netgiro-payment-gateway-for-woocommerce' ), $error_message );
			$order->add_order_note( $note );
			$logger->error( sprintf( 'Order %d: %s', $order_id, $note ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return false;
		}
	}

	/**
	 * Process refunds via Netgíró API.
	 * Checks the Netgíró status flag before attempting refund.
	 * Updates the Netgíró status flag on success.
	 *
	 * @param int    $order_id
	 * @param float  $amount
	 * @param string $reason
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order  = wc_get_order( $order_id );
		$logger = wc_get_logger();

		if ( ! $order ) {
			return new WP_Error( 'netgiro_refund_failed', __( 'Order not found.', 'netgiro-payment-gateway-for-woocommerce' ) );
		}

		$transaction_id = $order->get_transaction_id();
		if ( empty( $transaction_id ) ) {
			return new WP_Error( 'netgiro_refund_failed', __( 'Cannot refund: Missing Netgíró transaction ID.', 'netgiro-payment-gateway-for-woocommerce' ) );
		}

		$netgiro_status = $order->get_meta( self::META_KEY_NETGIRO_STATUS, true );

		$logger->info( sprintf( 'Attempting refund for Order %d (Amount: %s). Current Netgíró status: %s.', $order_id, $amount, $netgiro_status ? $netgiro_status : 'Not Set' ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );

		if ( ! in_array( $netgiro_status, array( self::FLAG_AUTHORIZED, self::FLAG_CONFIRMED ), true ) ) {
			// Translators: %s is the current payment state from Netgíró.
			$error_msg = sprintf( __( 'Cannot refund: Payment is not in an authorized or confirmed state (Current state: %s).', 'netgiro-payment-gateway-for-woocommerce' ), $netgiro_status ? $netgiro_status : 'N/A' );
			$logger->warning( sprintf( 'Order %d: %s', $order_id, $error_msg ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return new WP_Error( 'netgiro_refund_invalid_state', $error_msg );
		}

		$logger->info( sprintf( 'Calling refund_payment API for Order %d, Transaction ID: %s, Amount: %s', $order_id, $transaction_id, $amount ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
		$response = $this->api->refund_payment( $transaction_id, $amount, $reason );

		if ( isset( $response['success'] ) && $response['success'] ) {
			$note = sprintf(
				// Translators: %1$s is the refunded amount.
				__( 'Netgíró refund successful. Amount: %1$s', 'netgiro-payment-gateway-for-woocommerce' ),
				wc_price( $amount )
			);
			$order->add_order_note( $note );

			$order->update_meta_data( self::META_KEY_NETGIRO_STATUS, self::FLAG_REFUNDED );
			$order->save();

			$logger->info( sprintf( 'Order %d: %s. Netgíró status updated to %s.', $order_id, $note, self::FLAG_REFUNDED ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			return true;
		} else {
			$error_message = $response['message'] ?? __( 'Unknown error during refund.', 'netgiro-payment-gateway-for-woocommerce' );
			$logger->error( sprintf( 'Order %d: Netgíró refund API call failed. Reason: %s', $order_id, $error_message ), array( 'source' => 'netgiro-payment-gateway-for-woocommerce' ) );
			// Translators: %s is the refunded failure reason.
			$order->add_order_note( sprintf( __( 'Netgíró refund failed. Reason: %s', 'netgiro-payment-gateway-for-woocommerce' ), $error_message ) );
			// Return WP_Error to WooCommerce
			return new WP_Error( 'netgiro_refund_api_failed', $error_message );
		}
	}
}
