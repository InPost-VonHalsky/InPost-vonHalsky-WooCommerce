<?php
/**
 * Order payload normalisation (F13).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an order payload into a canonical shape.
 *
 * The most defensive class in the plugin, and deliberately so. Magento's equivalent is 645 lines of getter →
 * property → array-access fallbacks across camelCase, snake_case and PascalCase; the PrestaShop port has its own
 * `getNestedValue()` doing the same. Two independent teams writing the same scar tissue is evidence, not
 * coincidence: this payload's shape has changed under them repeatedly.
 *
 * So every field is looked up under every name it has been seen as, money is read as a string, and anything not
 * understood is preserved in the raw payload rather than dropped.
 *
 * Pure and static: no WordPress, no database. This is the class the tests hammer, because a silent
 * misinterpretation here becomes a wrong order in a real shop.
 */
final class OrderNormalizer {

	/**
	 * Order statuses InPost reports.
	 */
	public const STATUS_CREATED   = 'CREATED';
	public const STATUS_ACCEPTED  = 'ACCEPTED';
	public const STATUS_PAID      = 'PAID';
	public const STATUS_SENT      = 'SENT';
	public const STATUS_DELIVERED = 'DELIVERED';
	public const STATUS_CANCELLED = 'CANCELLED';
	public const STATUS_REFUSED   = 'REFUSED';
	public const STATUS_REFUNDED  = 'REFUNDED';
	public const STATUS_COMPLETED = 'COMPLETED';
	public const STATUS_REJECTED  = 'REJECTED';
	public const STATUS_CANCELED  = 'CANCELED';

	/**
	 * The statuses the API actually reports (SDK OrderStatus, without UNKNOWN), in lifecycle order.
	 *
	 * This is what the admin list filters by. The other constants above are kept only for older payloads the
	 * normaliser still accepts; offering them as filters hid REJECTED and CANCELED, which stage orders do carry.
	 */
	public const API_STATUSES = array(
		self::STATUS_CREATED,
		self::STATUS_ACCEPTED,
		self::STATUS_REFUSED,
		self::STATUS_REJECTED,
		self::STATUS_CANCELED,
	);

	/**
	 * Normalise one order.
	 *
	 * @param mixed $payload Raw order.
	 *
	 * @return array<string, mixed> Empty array when the payload carries no order id.
	 */
	public static function normalize( mixed $payload ): array {
		$data = self::to_array( $payload );

		if ( array() === $data ) {
			return array();
		}

		// A single order is sometimes wrapped.
		if ( ! isset( $data['id'] ) && ! isset( $data['orderId'] ) && isset( $data['data'] ) && is_array( $data['data'] ) && ! isset( $data['data'][0] ) ) {
			$data = $data['data'];
		}

		$order_id = self::first_string( $data, array( 'id', 'orderId', 'order_id', 'uuid', 'number' ) );

		if ( '' === $order_id ) {
			return array();
		}

		$buyer    = self::buyer( $data );
		$totals   = self::totals( $data );
		$items    = self::items( $data );
		$delivery = self::delivery( $data );

		return array(
			'inpost_order_id' => $order_id,
			'status'          => strtoupper( self::first_string( $data, array( 'status', 'orderStatus', 'order_status', 'state' ) ) ),
			'buyer_email'     => $buyer['email'],
			'buyer_name'      => $buyer['name'],
			'buyer_phone'     => $buyer['phone'],
			'total_amount'    => $totals['amount'],
			'total_currency'  => $totals['currency'],
			'items_count'     => count( $items ),
			'items'           => $items,
			// The API sends `invoice` (company, taxId, address) only when the buyer asked for one; otherwise the
			// buyer's own `customer.address` is the billing address. Shipping goes to the courier `delivery.address`
			// when there is one, and to the parcel locker for an APM order.
			'billing'         => self::billing( $data ),
			'shipping'        => self::shipping( $data, $delivery ),
			'delivery'        => $delivery,
			'created_at'      => self::first_string( $data, array( 'createdAt', 'created_at', 'orderedAt', 'placedAt', 'date' ) ),
			'paid_at'         => self::paid_at( $data ),
			// The buyer's remark for the seller (the API's `comment`); stage sends a courier instruction here.
			'comment'         => self::first_string( $data, array( 'comment' ) ),
			// The whole payload is kept verbatim. It is the only record of anything this normaliser did not
			// understand, and it is what makes a later migration able to backfill fields we do not read yet —
			// including the locker id for the shipping mapping deferred from F14.
			'raw'             => $data,
			'invoice'         => self::invoice( $data ),
		);
	}

	/**
	 * Billing address, keeping the invoice's company and tax id even when the invoice block has no address.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array<string, string>
	 */
	private static function billing( array $data ): array {
		$billing = self::address( $data, array( 'billingAddress', 'billing_address', 'billing', 'invoiceAddress', 'invoice', 'customer' ) );
		$invoice = self::address_fields( self::to_array( $data['invoice'] ?? array() ) );

		foreach ( array( 'company', 'tax_id' ) as $key ) {
			if ( isset( $invoice[ $key ] ) && ! isset( $billing[ $key ] ) ) {
				$billing[ $key ] = $invoice[ $key ];
			}
		}

		return $billing;
	}

	/**
	 * Shipping address: where the parcel goes, with the delivery recipient's name and phone on top.
	 *
	 * A courier delivery carries its own address, which can be another city than the buyer's (stage order
	 * E9HAWV2); taking `customer.address` first sent the parcel to the buyer. An APM order goes to the parcel
	 * locker in `delivery.deliveryPoint`, so its shipping address is the locker (`locker`), never the buyer's
	 * home: the API sends no address for an APM delivery, and importing the buyer's one made the order read
	 * as a home delivery. The recipient can differ from the buyer (a gift), and for a parcel locker the phone
	 * is where InPost sends the pick-up code.
	 *
	 * @param array<string, mixed>  $data     Order data.
	 * @param array<string, string> $delivery Normalised delivery.
	 *
	 * @return array<string, string>
	 */
	private static function shipping( array $data, array $delivery ): array {
		$block     = self::to_array( $data['delivery'] ?? array() );
		$recipient = self::address_fields( $block );
		$locker    = 'APM' === ( $delivery['type'] ?? '' ) ? ( $delivery['point'] ?? '' ) : '';

		if ( '' !== $locker ) {
			$buyer = self::address( $data, array( 'customer', 'buyer' ) );
			$place = self::address( $data, array( 'shippingAddress', 'shipping_address', 'deliveryAddress', 'shipping', 'delivery' ) );
			// The buyer's name and country, plus the locker's own address only if the payload carries one.
			$shipping = array_merge(
				array_intersect_key( $buyer, array_flip( array( 'name', 'first_name', 'last_name', 'country' ) ) ),
				array_intersect_key( $place, array_flip( array( 'street', 'building', 'apartment', 'city', 'postal_code', 'country' ) ) )
			);

			$shipping['locker'] = $locker;
		} else {
			$courier    = 'COURIER' === strtoupper( self::first_string( $block, array( 'deliveryType', 'delivery_type' ) ) );
			$candidates = $courier
				? array( 'shippingAddress', 'shipping_address', 'deliveryAddress', 'shipping', 'delivery', 'customer' )
				: array( 'shippingAddress', 'shipping_address', 'deliveryAddress', 'shipping', 'customer', 'delivery' );
			$shipping   = self::address( $data, $candidates );
		}

		if ( isset( $recipient['name'] ) && ( $shipping['name'] ?? '' ) !== $recipient['name'] ) {
			unset( $shipping['first_name'], $shipping['last_name'] );
			$shipping['name'] = $recipient['name'];
		}

		if ( isset( $recipient['phone'] ) ) {
			$shipping['phone'] = $recipient['phone'];
		}

		return $shipping;
	}

	/**
	 * Normalise a list of orders.
	 *
	 * @param mixed $payload Response payload.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_list( mixed $payload ): array {
		$data = self::to_array( $payload );

		if ( array() === $data ) {
			return array();
		}

		$entries = array();

		if ( isset( $data[0] ) ) {
			$entries = array_values( $data );
		} else {
			foreach ( array( 'data', 'orders', 'items', 'content', 'results' ) as $key ) {
				if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
					$entries = isset( $data[ $key ][0] ) ? array_values( $data[ $key ] ) : array( $data[ $key ] );
					break;
				}
			}

			if ( array() === $entries ) {
				$entries = array( $data );
			}
		}

		$orders = array();
		$seen   = array();

		foreach ( $entries as $entry ) {
			$order = self::normalize( $entry );

			if ( array() === $order || isset( $seen[ $order['inpost_order_id'] ] ) ) {
				continue;
			}

			$seen[ $order['inpost_order_id'] ] = true;
			$orders[]                          = $order;
		}

		return $orders;
	}

	/**
	 * Whether a status means the order is ours to fulfil.
	 *
	 * InPost accepts an order itself once it is paid, so ACCEPTED (and the statuses beyond it) are the ones that
	 * should become WooCommerce orders. CREATED is still awaiting payment.
	 *
	 * @param string $status Status.
	 */
	public static function is_importable( string $status ): bool {
		return in_array(
			strtoupper( trim( $status ) ),
			array( self::STATUS_ACCEPTED, self::STATUS_PAID, self::STATUS_SENT, self::STATUS_DELIVERED, self::STATUS_COMPLETED ),
			true
		);
	}

	/**
	 * Whether a status means the order will never be fulfilled.
	 *
	 * @param string $status Status.
	 */
	public static function is_terminal_negative( string $status ): bool {
		return in_array(
			strtoupper( trim( $status ) ),
			// REJECTED and CANCELED are the API's own values (SDK OrderStatus); CANCELLED is kept for older payloads.
			array( self::STATUS_CANCELLED, self::STATUS_REFUSED, self::STATUS_CANCELED, self::STATUS_REJECTED ),
			true
		);
	}

	/**
	 * Map an InPost status to a WooCommerce order status.
	 *
	 * Comparison is on an upper-cased value throughout. The PrestaShop port lower-cases when extracting and then
	 * matches an UPPERCASE map, so almost every status falls through to its default — a real bug, and the reason
	 * this is one function with one convention rather than two places that must agree.
	 *
	 * @param string $status InPost status.
	 *
	 * @return string A WooCommerce status slug, without the wc- prefix.
	 */
	public static function to_wc_status( string $status ): string {
		return match ( strtoupper( trim( $status ) ) ) {
			self::STATUS_SENT                    => 'completed',
			self::STATUS_DELIVERED,
			self::STATUS_COMPLETED               => 'completed',
			self::STATUS_CANCELLED,
			self::STATUS_CANCELED,
			self::STATUS_REFUSED,
			self::STATUS_REJECTED                => 'cancelled',
			self::STATUS_REFUNDED                => 'refunded',
			// ACCEPTED and PAID both mean "paid, awaiting dispatch".
			default                              => 'processing',
		};
	}

	/**
	 * Buyer details.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array{email:string, name:string, phone:string}
	 */
	private static function buyer( array $data ): array {
		$sources = array( $data );

		foreach ( array( 'buyer', 'customer', 'client', 'recipient' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$nested = self::to_array( $data[ $key ] );

				if ( array() !== $nested ) {
					// Nested first: a top-level `email` is often the seller's contact, not the buyer's.
					array_unshift( $sources, $nested );
				}
			}
		}

		$email = '';
		$name  = '';
		$phone = '';

		foreach ( $sources as $source ) {
			if ( '' === $email ) {
				$email = self::first_string( $source, array( 'email', 'emailAddress', 'email_address', 'buyerEmail' ) );
			}

			if ( '' === $phone ) {
				$phone = self::first_string( $source, array( 'phone', 'phoneNumber', 'phone_number', 'mobile', 'telephone' ) );
			}

			if ( '' === $name ) {
				$name = self::first_string( $source, array( 'name', 'fullName', 'full_name', 'buyerName', 'companyName' ) );

				if ( '' === $name ) {
					$first = self::first_string( $source, array( 'firstName', 'first_name', 'givenName' ) );
					$last  = self::first_string( $source, array( 'lastName', 'last_name', 'familyName', 'surname' ) );

					$name = trim( $first . ' ' . $last );
				}
			}
		}

		return array(
			'email' => $email,
			'name'  => $name,
			'phone' => $phone,
		);
	}

	/**
	 * Order totals.
	 *
	 * Money is carried as a string. A JSON float cannot represent every decimal exactly, and rounding an order
	 * total is not a rounding error — it is a discrepancy between the marketplace and the shop.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array{amount:string, currency:string}
	 */
	private static function totals( array $data ): array {
		$candidates = array( $data );

		foreach ( array( 'finalPrice', 'final_price', 'total', 'totals', 'totalPrice', 'total_price', 'price', 'pricing', 'summary', 'amount' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$nested = self::to_array( $data[ $key ] );

				if ( array() !== $nested ) {
					$candidates[] = $nested;

					// One more level down: the gross price can itself be an amount/currency object.
					foreach ( array( 'grossPrice', 'gross_price', 'gross', 'value' ) as $inner ) {
						if ( isset( $nested[ $inner ] ) ) {
							$deeper = self::to_array( $nested[ $inner ] );

							if ( array() !== $deeper ) {
								$candidates[] = $deeper;
							}
						}
					}
				}
			}
		}

		$amount   = '';
		$currency = '';

		foreach ( $candidates as $candidate ) {
			if ( '' === $amount ) {
				$amount = self::first_numeric_string(
					$candidate,
					array( 'amount', 'gross', 'grossAmount', 'gross_amount', 'total', 'value', 'totalGross' )
				);
			}

			if ( '' === $currency ) {
				$currency = strtoupper( self::first_string( $candidate, array( 'currency', 'currencyCode', 'currency_code' ) ) );
			}
		}

		return array(
			'amount'   => '' !== $amount ? $amount : '0',
			'currency' => $currency,
		);
	}

	/**
	 * Order lines.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array<int, array{offer_id:string, sku:string, name:string, ean:string, quantity:int, unit_price:string, currency:string}>
	 */
	private static function items( array $data ): array {
		$raw = array();

		foreach ( array( 'items', 'lines', 'orderItems', 'order_items', 'orderLines', 'products' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && array() !== $data[ $key ] ) {
				$raw = array_values( $data[ $key ] );
				break;
			}
		}

		$items = array();

		foreach ( $raw as $entry ) {
			$line = self::to_array( $entry );

			if ( array() === $line ) {
				continue;
			}

			// The offer owns the product and charged price in the real Orders response.
			$offer    = isset( $line['offer'] ) ? self::to_array( $line['offer'] ) : array();
			$offer_id = self::first_string( $line, array( 'offerId', 'offer_id', 'offerUuid' ) );

			if ( '' === $offer_id ) {
				$offer_id = self::first_string( $offer, array( 'id', 'offerId', 'uuid' ) );
			}

			$product = isset( $line['product'] ) ? self::to_array( $line['product'] ) : array();
			if ( array() === $product && isset( $offer['product'] ) ) {
				$product = self::to_array( $offer['product'] );
			}

			$quantity = self::first_numeric_string( $line, array( 'quantity', 'qty', 'count', 'amount' ) );
			$sku      = self::first_string( $line, array( 'sku', 'externalId', 'external_id' ) );
			$name     = self::first_string( $line, array( 'name', 'title', 'productName' ) );
			$ean      = self::first_string( $line, array( 'ean', 'gtin' ) );
			$currency = self::first_string( $line, array( 'currency', 'currencyCode', 'currency_code' ) );

			if ( '' === $currency ) {
				foreach ( array( 'finalPrice', 'price' ) as $price_key ) {
					if ( isset( $offer[ $price_key ] ) ) {
						$price_currency = self::first_string( self::to_array( $offer[ $price_key ] ), array( 'currency', 'currencyCode', 'currency_code' ) );
						if ( '' !== $price_currency ) {
							$currency = $price_currency;
							break;
						}
					}
				}
			}

			$items[] = array(
				'offer_id'   => $offer_id,
				'sku'        => '' !== $sku ? $sku : self::first_string( $product, array( 'sku', 'externalId' ) ),
				'name'       => '' !== $name ? $name : self::first_string( $product, array( 'name', 'title' ) ),
				'ean'        => '' !== $ean ? $ean : self::first_string( $product, array( 'ean', 'gtin' ) ),
				'quantity'   => '' !== $quantity ? max( 1, (int) $quantity ) : 1,
				'unit_price' => self::line_price( $line, $offer ),
				'currency'   => strtoupper( $currency ),
			);
		}

		return $items;
	}

	/**
	 * A line's unit price.
	 *
	 * @param array<string, mixed> $line Line data.
	 * @param array<string, mixed> $offer Offer data.
	 */
	private static function line_price( array $line, array $offer = array() ): string {
		foreach ( array( $offer, $line ) as $source ) {
			$direct = self::first_numeric_string( $source, array( 'finalPriceAmount', 'final_price_amount', 'unitPrice', 'unit_price', 'priceAmount', 'grossPrice' ) );
			if ( '' !== $direct ) {
				return $direct;
			}

			foreach ( array( 'finalPrice', 'final_price', 'price', 'unitPrice', 'grossPrice', 'gross_price', 'total' ) as $key ) {
				if ( ! isset( $source[ $key ] ) ) {
					continue;
				}

				$nested = self::to_array( $source[ $key ] );

				if ( array() !== $nested ) {
					$amount = self::first_numeric_string( $nested, array( 'amount', 'gross', 'value', 'grossAmount' ) );

					if ( '' !== $amount ) {
						return $amount;
					}

					foreach ( array( 'grossPrice', 'gross_price', 'value' ) as $inner ) {
						if ( isset( $nested[ $inner ] ) ) {
							$deeper = self::to_array( $nested[ $inner ] );
							$amount = self::first_numeric_string( $deeper, array( 'amount', 'gross', 'value' ) );

							if ( '' !== $amount ) {
								return $amount;
							}
						}
					}
				}
			}
		}

		return '';
	}

	/**
	 * An address block.
	 *
	 * The first candidate that carries a location wins. A block with only contact data is used only when no
	 * candidate has one: the API's courier `delivery` holds the recipient's name and phone but no address,
	 * which lives on `customer.address`, and taking the first non-empty block imported courier orders with
	 * no address at all.
	 *
	 * @param array<string, mixed> $data Order data.
	 * @param string[]             $keys Candidate keys.
	 *
	 * @return array<string, string>
	 */
	private static function address( array $data, array $keys ): array {
		$fallback = array();

		foreach ( $keys as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}

			$address = self::address_fields( self::to_array( $data[ $key ] ) );

			if ( isset( $address['street'] ) || isset( $address['city'] ) || isset( $address['postal_code'] ) ) {
				return $address;
			}

			if ( array() === $fallback ) {
				$fallback = $address;
			}
		}

		return $fallback;
	}

	/**
	 * Normalise one address block.
	 *
	 * @param array<string, mixed> $source Address block.
	 *
	 * @return array<string, string>
	 */
	private static function address_fields( array $source ): array {
		if ( array() === $source ) {
			return array();
		}

		// An address block sometimes wraps the actual address.
		foreach ( array( 'address', 'location' ) as $inner ) {
			if ( isset( $source[ $inner ] ) ) {
				$nested = self::to_array( $source[ $inner ] );

				if ( array() !== $nested ) {
					$source = array_merge( $source, $nested );
				}
			}
		}

		$first = self::first_string( $source, array( 'firstName', 'first_name', 'givenName' ) );
		$last  = self::first_string( $source, array( 'lastName', 'last_name', 'familyName', 'surname' ) );
		$name  = self::first_string( $source, array( 'name', 'fullName', 'full_name' ) );

		if ( '' === $name ) {
			$name = trim( $first . ' ' . $last );
		}

		return array_filter(
			array(
				'name'        => $name,
				'first_name'  => $first,
				'last_name'   => $last,
				'company'     => self::first_string( $source, array( 'company', 'companyName', 'company_name' ) ),
				'tax_id'      => self::tax_id( $source ),
				'street'      => self::first_string( $source, array( 'street', 'streetName', 'addressLine1', 'line1' ) ),
				'building'    => self::first_string( $source, array( 'building', 'buildingNumber', 'building_number', 'houseNumber', 'number' ) ),
				'apartment'   => self::first_string( $source, array( 'flat', 'apartmentNumber', 'apartment_number', 'flatNumber' ) ),
				'city'        => self::first_string( $source, array( 'city', 'town', 'locality' ) ),
				'postal_code' => self::first_string( $source, array( 'postalCode', 'postal_code', 'zipCode', 'zip', 'postCode' ) ),
				'country'     => strtoupper( self::first_string( $source, array( 'countryCode', 'country_code', 'country' ) ) ),
				'phone'       => self::first_string( $source, array( 'phone', 'phoneNumber', 'phone_number' ) ),
				'email'       => self::first_string( $source, array( 'email', 'emailAddress' ) ),
			),
			static fn( string $v ): bool => '' !== $v
		);
	}

	/**
	 * The buyer's tax id, with the country prefix when the API sends one separately (EU VAT numbers).
	 *
	 * @param array<string, mixed> $source Address block.
	 */
	private static function tax_id( array $source ): string {
		$tax_id = self::first_string( $source, array( 'taxId', 'tax_id', 'nip', 'vatId' ) );
		$prefix = self::first_string( $source, array( 'taxIdPrefix', 'tax_id_prefix' ) );

		if ( '' === $tax_id || '' === $prefix || str_starts_with( strtoupper( $tax_id ), strtoupper( $prefix ) ) ) {
			return $tax_id;
		}

		return $prefix . $tax_id;
	}

	/**
	 * When the buyer paid: the latest `paymentDetails.payments[].paymentDate`, or '' when none is reported.
	 *
	 * The latest one, because a failed BLIK attempt followed by a successful card payment is two entries.
	 *
	 * @param array<string, mixed> $data Order data.
	 */
	private static function paid_at( array $data ): string {
		$details  = self::to_array( $data['paymentDetails'] ?? array() );
		$payments = is_array( $details['payments'] ?? null ) ? $details['payments'] : array();
		$latest   = '';
		$latest_t = PHP_INT_MIN;

		foreach ( $payments as $payment ) {
			$date = self::first_string( self::to_array( $payment ), array( 'paymentDate', 'payment_date' ) );
			$time = '' !== $date ? strtotime( $date ) : false;

			if ( false !== $time && $time > $latest_t ) {
				$latest   = $date;
				$latest_t = $time;
			}
		}

		return $latest;
	}

	/**
	 * Delivery details, including the locker code.
	 *
	 * Extracted even though shipping-method mapping is deferred: the locker id is the one piece of the payload a
	 * merchant will need to look up by hand in the meantime, and having it as a named field beats making them
	 * read the raw JSON.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array<string, string>
	 */
	private static function delivery( array $data ): array {
		$source = array();

		foreach ( array( 'delivery', 'shipping', 'shipment', 'deliveryMethod' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$candidate = self::to_array( $data[ $key ] );

				if ( array() !== $candidate ) {
					$source = $candidate;
					break;
				}
			}
		}

		if ( array() === $source ) {
			return array();
		}

		$point = self::first_string( $source, array( 'deliveryPoint', 'delivery_point', 'pointName', 'lockerCode', 'apmId' ) );

		if ( '' === $point && isset( $source['point'] ) ) {
			$nested = self::to_array( $source['point'] );

			if ( array() !== $nested ) {
				$point = self::first_string( $nested, array( 'name', 'id', 'code' ) );
			}
		}

		$method = self::first_string( $source, array( 'deliveryType', 'delivery_type', 'method', 'type', 'deliveryMethod', 'name', 'carrier' ) );

		// Preserve a recognized API delivery enum; otherwise infer from the locker point or supplied method.
		$delivery_type = strtoupper( $method );
		if ( ! in_array( $delivery_type, array( 'APM', 'COURIER' ), true ) ) {
			$delivery_type = '' !== $point ? 'APM' : ( '' !== $method ? 'COURIER' : '' );
		}

		$price    = isset( $source['price'] ) ? self::to_array( $source['price'] ) : array();
		$amount   = self::first_numeric_string( $price, array( 'amount', 'gross', 'value', 'grossAmount' ) );
		$currency = self::first_string( $price, array( 'currency', 'currencyCode', 'currency_code' ) );

		return array_filter(
			array(
				'method'       => strtoupper( $method ),
				'type'         => $delivery_type,
				'point'        => $point,
				'description'  => self::first_string( $source, array( 'description', 'label', 'address' ) ),
				'amount'       => $amount,
				'currency'     => strtoupper( $currency ),
				// API 1.7.1 `delivery.courierNote`; retained by the raw JSON response path.
				'courier_note' => self::first_string( $source, array( 'courierNote' ) ),
			),
			static fn( string $v ): bool => '' !== $v
		);
	}

	/**
	 * Whether the buyer asked for an invoice, and for whom.
	 *
	 * The API has no separate flag: `invoice` (InvoiceDetails) is sent only when the buyer asked for one, and its
	 * required `legalForm` says COMPANY (VAT invoice), PERSON (invoice in the buyer's name) or UNKNOWN.
	 *
	 * @param array<string, mixed> $data Order data.
	 *
	 * @return array{requested:bool, legal_form:string}
	 */
	private static function invoice( array $data ): array {
		$invoice = self::to_array( $data['invoice'] ?? array() );

		return array(
			'requested'  => array() !== $invoice,
			'legal_form' => strtoupper( self::first_string( $invoice, array( 'legalForm', 'legal_form' ) ) ),
		);
	}

	/**
	 * Coerce to an array, including OpenAPI-generated models.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		$data = ModelData::to_array( $value );

		if ( array() !== $data || ! is_object( $value ) ) {
			return $data;
		}

		return self::from_getters( $value );
	}

	/**
	 * Build an array from a model's getters.
	 *
	 * The last resort for a model whose properties are all protected and which exposes no container.
	 *
	 * @param object $model Object.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_getters( object $model ): array {
		$out = array();

		foreach ( get_class_methods( $model ) as $method ) {
			if ( 0 !== strncmp( $method, 'get', 3 ) || 'getModelName' === $method ) {
				continue;
			}

			$property = lcfirst( substr( $method, 3 ) );

			try {
				$value = $model->{$method}();
			} catch ( \Throwable $e ) {
				continue;
			}

			if ( null !== $value ) {
				$out[ $property ] = $value;
			}
		}

		return $out;
	}

	/**
	 * First non-empty string among candidate keys.
	 *
	 * @param array<mixed> $data Data.
	 * @param string[]     $keys Candidate keys.
	 */
	private static function first_string( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = trim( (string) $data[ $key ] );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	/**
	 * First numeric value among candidate keys, as a string.
	 *
	 * @param array<mixed> $data Data.
	 * @param string[]     $keys Candidate keys.
	 */
	private static function first_numeric_string( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
				// Kept as written rather than cast through float, so 19.90 stays 19.90.
				return trim( (string) $data[ $key ] );
			}
		}

		return '';
	}
}
