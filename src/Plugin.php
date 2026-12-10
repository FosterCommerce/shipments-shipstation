<?php

namespace fostercommerce\shipments\shipstation;

use fostercommerce\shipments\events\RegisterIntegrationsEvent;
use fostercommerce\shipments\services\Integrations;
use fostercommerce\shipments\shipstation\providers\ShipStationProvider;
use fostercommerce\shipments\shipstation\services\Labels;
use fostercommerce\shipments\shipstation\services\Xml;
use yii\base\Event;

/**
 * @property-read Labels $labels
 * @property-read Xml $xml
 */
class Plugin extends \craft\base\Plugin
{
	public function init(): void
	{
		parent::init();

		$this->setComponents([
			'labels' => Labels::class,
			'xml' => Xml::class,
		]);

		Event::on(
			Integrations::class,
			Integrations::EVENT_REGISTER_INTEGRATIONS,
			static function (RegisterIntegrationsEvent $event): void {
				$event->types[] = ShipStationProvider::class;
			},
		);
	}
}
