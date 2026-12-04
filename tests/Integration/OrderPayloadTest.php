<?php
/**
 * What an order event says.
 *
 * @package Send4WC
 */

/**
 * Send4WC_Order_Payload against a real WooCommerce order.
 *
 * The limits asserted here are Send4's own, from the store-events endpoint's
 * validation: a value over one would refuse the whole event.
 */
class Send4WC_Order_Payload_Test extends Send4WC_Test_Case {

	/**
	 * The event a flow starts on carries what the flow needs to text the
	 * buyer and book the slot.
	 *
	 * @return void
	 */
	public function test_a_start_event_carries_the_order_the_buyer_and_the_address() {
		$order = $this->makeOrder();
		$order->set_customer_note( 'Please call before you come.' );
		$order->save();

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertIsArray( $event );
		$this->assertSame( untrailingslashit( home_url() ), $event['site_url'] );
		$this->assertSame( 'order.status.processing', $event['event']['topic'] );
		$this->assertSame( 'woo:' . $order->get_id() . ':order.status.processing', $event['event']['id'] );
		$this->assertSame( (string) $order->get_id(), $event['order']['id'] );
		$this->assertSame( (string) $order->get_order_number(), $event['order']['number'] );
		$this->assertSame( 'processing', $event['order']['status'] );
		$this->assertSame( 'Please call before you come.', $event['order']['customer_note'] );
		$this->assertSame( $order->get_edit_order_url(), $event['order']['admin_url'] );
		$this->assertSame( 'Jonas', $event['customer']['first_name'] );
		$this->assertSame( 'Jonaitis', $event['customer']['last_name'] );
		$this->assertSame( 'jonas@example.test', $event['customer']['email'] );
		$this->assertSame( 'LT', $event['customer']['country'] );
		$this->assertSame( 'Vilnius', $event['shipping']['city'] );
		$this->assertSame( 'LT', $event['shipping']['country'] );
		$this->assertStringContainsString( 'Gedimino pr. 1', (string) $event['shipping']['formatted'] );
		$this->assertStringNotContainsString( '<br', (string) $event['shipping']['formatted'] );
		$this->assertSame( 'Sofa Oslo', $event['items'][0]['name'] );
		$this->assertSame( '1 × Sofa Oslo', $event['items_summary'] );
	}

	/**
	 * The phone goes as the buyer typed it. Send4 reads it in the billing
	 * country: `861234567` with LT is +37061234567 there, and only there.
	 *
	 * @return void
	 */
	public function test_the_phone_is_sent_as_typed() {
		$order = $this->makeOrder( array( 'phone' => '8 612 34567' ) );

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertSame( '8 612 34567', $event['customer']['phone_raw'] );
	}

	/**
	 * The status is the one the event is about, not wherever the order has
	 * moved on to since it was queued.
	 *
	 * @return void
	 */
	public function test_the_status_is_the_events_not_the_orders_current_one() {
		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$order->update_status( 'completed' );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertSame( 'processing', $event['order']['status'] );
	}

	/**
	 * A start event can be overtaken by the cancellation queued after it: it
	 * waits out a retry while the cancellation goes at once. Sent then, the
	 * flow would start with nothing left to end it, so it is not built at all.
	 *
	 * @dataProvider endingStatuses
	 *
	 * @param string $status A status that ends an order's conversation.
	 * @return void
	 */
	public function test_a_start_event_is_not_built_once_the_order_is_off( $status ) {
		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$order->update_status( $status );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertWPError( $event );
		$this->assertSame( Send4WC_Order_Payload::SUPERSEDED, $event->get_error_code() );
	}

	/**
	 * The statuses Send4 lists as ending runs in this suite.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function endingStatuses() {
		return array(
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	/**
	 * An order in the bin is off too, whatever status it had.
	 *
	 * @return void
	 */
	public function test_a_start_event_is_not_built_for_an_order_in_the_bin() {
		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$order->delete( false );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertWPError( $event );
		$this->assertSame( Send4WC_Order_Payload::SUPERSEDED, $event->get_error_code() );
	}

	/**
	 * A flow that starts on a cancellation is owed the cancellation: the
	 * order being cancelled is what the event is about, not what overtook it.
	 *
	 * @return void
	 */
	public function test_a_flow_that_starts_on_a_cancellation_still_gets_it() {
		$this->wantTopics( array( 'order.status.cancelled' ) );

		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.cancelled', true );
		$order->update_status( 'cancelled' );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertIsArray( $event );
		$this->assertSame( 'cancelled', $event['order']['status'] );
		$this->assertSame( '861234567', $event['customer']['phone_raw'] );
	}

	/**
	 * Only the statuses Send4 said end runs count. An order that went on hold
	 * is not off, so its event still goes.
	 *
	 * @return void
	 */
	public function test_a_status_that_ends_nothing_does_not_hold_the_event_back() {
		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$order->update_status( 'on-hold' );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertIsArray( $event );
		$this->assertSame( 'processing', $event['order']['status'] );
	}

	/**
	 * A `send4wc_order_event` callback that forgets its return hands back
	 * null. The event goes as it was built rather than not at all.
	 *
	 * @return void
	 */
	public function test_a_filter_that_returns_nothing_does_not_lose_the_event() {
		$order = $this->makeOrder();

		add_filter( 'send4wc_order_event', '__return_null' );

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		remove_filter( 'send4wc_order_event', '__return_null' );

		$this->assertIsArray( $event );
		$this->assertSame( 'order.status.processing', $event['event']['topic'] );
		$this->assertSame( '861234567', $event['customer']['phone_raw'] );
	}

	/**
	 * Built when it is sent: an address corrected after the status change goes
	 * as corrected.
	 *
	 * @return void
	 */
	public function test_the_event_is_built_from_the_order_as_it_is_now() {
		$order     = $this->makeOrder();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$order->set_shipping_city( 'Kaunas' );
		$order->save();

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertSame( 'Kaunas', $event['shipping']['city'] );
	}

	/**
	 * A cancellation that only ends runs carries the number and the status,
	 * nothing about the buyer.
	 *
	 * @return void
	 */
	public function test_a_lifecycle_event_carries_only_the_number_and_status() {
		$order = $this->makeOrder();
		$order->update_status( 'cancelled' );

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.cancelled', false ) );

		$this->assertSame( array( 'site_url', 'event', 'order' ), array_keys( $event ) );
		$this->assertSame(
			array(
				'id'     => (string) $order->get_id(),
				'number' => (string) $order->get_order_number(),
				'status' => 'cancelled',
			),
			$event['order']
		);
	}

	/**
	 * The other way round. A cancellation whose answer was lost is retried,
	 * and by then the order may have been reopened and paid: sent then, it
	 * would end the conversation that payment started. The order is live, so
	 * the cancellation no longer says what is true and is not built.
	 *
	 * @return void
	 */
	public function test_a_cancellation_is_not_built_once_the_order_is_live_again() {
		$order = $this->makeOrder();
		$order->update_status( 'cancelled' );
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.cancelled', false );
		$order->update_status( 'processing' );

		$event = Send4WC_Order_Payload::build( $reference );

		$this->assertWPError( $event );
		$this->assertSame( Send4WC_Order_Payload::SUPERSEDED, $event->get_error_code() );
	}

	/**
	 * An order that went from one ending to another is still off, so its
	 * cancellation still goes: refunded after it was cancelled, or binned.
	 *
	 * @return void
	 */
	public function test_a_cancellation_still_goes_for_an_order_that_stayed_off() {
		$refunded = $this->makeOrder();
		$refunded->update_status( 'cancelled' );
		$reference = Send4WC_Order_Payload::reference( $refunded, 'order.status.cancelled', false );
		$refunded->update_status( 'refunded' );

		$this->assertSame( 'cancelled', Send4WC_Order_Payload::build( $reference )['order']['status'] );

		$binned = $this->makeOrder();
		$binned->update_status( 'cancelled' );
		$reference = Send4WC_Order_Payload::reference( $binned, 'order.status.cancelled', false );
		$binned->delete( false );

		$this->assertSame( 'cancelled', Send4WC_Order_Payload::build( $reference )['order']['status'] );
	}

	/**
	 * An order deleted before its event was sent: a flow cannot start on it,
	 * but a cancellation still has to end the runs it started.
	 *
	 * @return void
	 */
	public function test_a_deleted_order_fails_a_start_event_and_still_sends_a_lifecycle_one() {
		$order    = $this->makeOrder();
		$start    = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );
		$ending   = Send4WC_Order_Payload::reference( $order, 'order.status.cancelled', false );
		$order_id = $order->get_id();
		$order->delete( true );

		$failed = Send4WC_Order_Payload::build( $start );
		$sent   = Send4WC_Order_Payload::build( $ending );

		$this->assertWPError( $failed );
		$this->assertSame( 'send4wc_order_gone', $failed->get_error_code() );
		$this->assertSame( (string) $order_id, $sent['order']['id'] );
		$this->assertNull( $sent['order']['number'] );
		$this->assertSame( 'cancelled', $sent['order']['status'] );
	}

	/**
	 * A reference that is not one is refused rather than guessed at.
	 *
	 * @return void
	 */
	public function test_an_unreadable_reference_is_refused() {
		$this->assertWPError( Send4WC_Order_Payload::build( array() ) );
		$this->assertWPError(
			Send4WC_Order_Payload::build(
				array(
					'event' => array( 'topic' => 'order.created' ),
					'order' => array( 'id' => '5' ),
				)
			)
		);
	}

	/**
	 * Only statuses Send4 can accept become topics.
	 *
	 * @return void
	 */
	public function test_a_topic_is_an_order_status_send4_accepts() {
		$this->assertSame( 'order.status.processing', Send4WC_Order_Payload::topic( 'processing' ) );
		$this->assertSame( 'order.status.on-hold', Send4WC_Order_Payload::topic( 'on-hold' ) );
		$this->assertSame( '', Send4WC_Order_Payload::topic( 'Ready Now' ) );
		$this->assertSame( '', Send4WC_Order_Payload::topic( '' ) );
	}

	/**
	 * Send4 keeps 20 items and refuses more; the summary still names them all.
	 *
	 * @return void
	 */
	public function test_items_stop_at_twenty_and_the_summary_names_every_one() {
		$order = $this->makeOrder();

		for ( $i = 1; $i <= 21; $i++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Chair ' . $i );
			$product->set_regular_price( '10' );
			$product->save();
			$order->add_product( $product, 2 );
		}

		$order->save();

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertCount( 20, $event['items'] );
		$this->assertStringContainsString( '2 × Chair 21', $event['items_summary'] );
	}

	/**
	 * A text over Send4's limit is cut, never sent whole to be refused.
	 *
	 * @return void
	 */
	public function test_a_long_note_is_cut_to_send4s_limit() {
		$order = $this->makeOrder();
		$order->set_customer_note( str_repeat( 'ą', 2100 ) );
		$order->save();

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertSame( 2000, mb_strlen( $event['order']['customer_note'] ) );
	}

	/**
	 * An item carries its product's categories and tags as slugs: that is what
	 * a flow's product filter matches on.
	 *
	 * @return void
	 */
	public function test_an_item_carries_its_categories_and_tags() {
		$category = wp_insert_term( 'Sofos', 'product_cat', array( 'slug' => 'sofos' ) );
		$tag      = wp_insert_term( 'Delivery', 'product_tag', array( 'slug' => 'delivery' ) );

		$product = new WC_Product_Simple();
		$product->set_name( 'Sofa Riga' );
		$product->set_regular_price( '500' );
		$product->set_category_ids( array( $category['term_id'] ) );
		$product->set_tag_ids( array( $tag['term_id'] ) );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->save();

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertSame( array( 'sofos' ), $event['items'][0]['categories'] );
		$this->assertSame( array( 'delivery' ), $event['items'][0]['tags'] );
	}

	/**
	 * A product filed under "Corner sofas" alone is in "Sofas" too, so a flow
	 * that starts for "Sofas" starts for it. Its own category comes first.
	 *
	 * @return void
	 */
	public function test_an_item_carries_the_categories_above_its_own() {
		$parent = wp_insert_term( 'Sofos', 'product_cat', array( 'slug' => 'sofos' ) );
		$middle = wp_insert_term(
			'Kampinės sofos',
			'product_cat',
			array(
				'slug'   => 'kampines-sofos',
				'parent' => $parent['term_id'],
			)
		);
		$child  = wp_insert_term(
			'Odinės kampinės sofos',
			'product_cat',
			array(
				'slug'   => 'odines-kampines-sofos',
				'parent' => $middle['term_id'],
			)
		);

		$product = new WC_Product_Simple();
		$product->set_name( 'Sofa Riga' );
		$product->set_regular_price( '500' );
		$product->set_category_ids( array( $child['term_id'] ) );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->save();

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		$this->assertSame( array( 'odines-kampines-sofos', 'kampines-sofos', 'sofos' ), $event['items'][0]['categories'] );
	}

	/**
	 * A delivery-date plugin's field reaches Send4 only when the store names it.
	 *
	 * @return void
	 */
	public function test_order_meta_is_sent_only_for_the_keys_a_store_names() {
		$order = $this->makeOrder();
		$order->update_meta_data( '_delivery_date', '2026-11-20' );
		$order->update_meta_data( '_internal_margin', '35%' );
		$order->save();
		$reference = Send4WC_Order_Payload::reference( $order, 'order.status.processing', true );

		$before = Send4WC_Order_Payload::build( $reference );

		add_filter(
			'send4wc_order_meta_keys',
			static function () {
				return array( '_delivery_date' );
			}
		);

		$after = Send4WC_Order_Payload::build( $reference );

		$this->assertArrayNotHasKey( 'meta', $before );
		$this->assertSame( array( '_delivery_date' => '2026-11-20' ), $after['meta'] );
	}

	/**
	 * A list of meta keys with something in it that is not a key — an array, a
	 * number, null — sends the keys that are, rather than breaking the event.
	 *
	 * @return void
	 */
	public function test_meta_keys_that_are_not_strings_are_left_out() {
		$order = $this->makeOrder();
		$order->update_meta_data( '_delivery_date', '2026-11-20' );
		$order->save();

		$keys = static function () {
			return array( array( '_delivery_date' ), 7, null, '', '_delivery_date' );
		};

		add_filter( 'send4wc_order_meta_keys', $keys );

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		remove_filter( 'send4wc_order_meta_keys', $keys );

		$this->assertSame( array( '_delivery_date' => '2026-11-20' ), $event['meta'] );
	}

	/**
	 * WooCommerce lets a callback replace an item's product, and types the
	 * answer as "a product or a boolean". Anything that is not a product is
	 * an item without one: its name and quantity still go.
	 *
	 * @return void
	 */
	public function test_an_item_whose_product_is_not_a_product_still_goes() {
		$order = $this->makeOrder();

		add_filter( 'woocommerce_order_item_product', '__return_true' );

		$event = Send4WC_Order_Payload::build( Send4WC_Order_Payload::reference( $order, 'order.status.processing', true ) );

		remove_filter( 'woocommerce_order_item_product', '__return_true' );

		$this->assertCount( 1, $event['items'] );
		$this->assertSame( 'Sofa Oslo', $event['items'][0]['name'] );
		$this->assertNull( $event['items'][0]['sku'] );
		$this->assertSame( array(), $event['items'][0]['categories'] );
	}
}
