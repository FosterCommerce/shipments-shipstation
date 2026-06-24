<?php

namespace fostercommerce\shipments\shipstation\events;

use craft\base\Event;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\shipstation\models\Order;

class OrderEvent extends Event
{
	/**
	 * The ShipStation order-shaped payload transformed from a shipment.
	 */
	public Order $order;

	public Shipment $shipment;
}
