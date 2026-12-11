<?php

namespace fostercommerce\shipments\shipstation\queue\jobs;

use Craft;
use craft\helpers\App;
use craft\queue\BaseJob;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\models\Integration;
use fostercommerce\shipments\Plugin as ShipmentsPlugin;
use fostercommerce\shipments\shipstation\Plugin;
use fostercommerce\shipments\shipstation\providers\ShipStationProvider;
use yii\queue\RetryableJobInterface;

/**
 * Runs outside the ship notice so ShipStation gets its response at once and a failed v2 call retries,
 * since ShipStation sends one notice per shipment.
 */
class RecordParcelsJob extends BaseJob implements RetryableJobInterface
{
	public int $shipmentId;

	public int $integrationId;

	public string $orderNumber;

	public string $trackingNumber;

	public function execute($queue): void
	{
		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		$shipment = $shipmentsPlugin->shipments->findById($this->shipmentId);
		$integration = $shipmentsPlugin->integrations->getIntegrationById($this->integrationId);
		$provider = $integration?->getProvider();
		if (! $shipment instanceof Shipment || ! $integration instanceof Integration || ! $provider instanceof ShipStationProvider) {
			Craft::warning("RecordParcelsJob: shipment {$this->shipmentId} or ShipStation integration {$this->integrationId} not found.", 'shipments-shipstation');
			return;
		}

		/** @var Plugin $plugin */
		$plugin = Plugin::getInstance();
		$plugin->labels->recordParcels($shipment, $this->orderNumber, $this->trackingNumber, $integration, (string) App::parseEnv($provider->v2ApiKey));
	}

	public function getTtr(): int
	{
		return 120;
	}

	public function canRetry($attempt, $error): bool
	{
		return $attempt < 5;
	}

	protected function defaultDescription(): ?string
	{
		return "Recording ShipStation parcels for shipment {$this->shipmentId}";
	}
}
