<?php

namespace fostercommerce\shipments\shipstation\events;

use craft\base\Event;
use fostercommerce\shipments\shipstation\models\Base;

class ModelEvent extends Event
{
	/**
	 * A model instance before it is exported to ShipStation
	 */
	public Base $model;
}
