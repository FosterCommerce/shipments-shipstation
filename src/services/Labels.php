<?php

namespace fostercommerce\shipments\shipstation\services;

use Craft;
use craft\base\Component;
use craft\helpers\Json;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\DeliveryDocumentType;
use fostercommerce\shipments\helpers\MoneyValues;
use fostercommerce\shipments\models\Delivery;
use fostercommerce\shipments\models\DeliveryDocument;
use fostercommerce\shipments\models\DeliveryResult;
use fostercommerce\shipments\models\Integration;
use fostercommerce\shipments\Plugin as ShipmentsPlugin;
use GuzzleHttp\Client;
use RuntimeException;

/**
 * Reads a shipment's labels from the ShipStation v2 API, since ship notices don't include weight, cost or the label file.
 */
class Labels extends Component
{
	private const API_URL = 'https://api.shipstation.com/v2/';

	private const WEIGHT_UNITS = [
		'ounce' => 'oz',
		'pound' => 'lb',
		'gram' => 'g',
		'kilogram' => 'kg',
	];

	/**
	 * Records each completed label as a reported parcel.
	 *
	 * @param string $orderNumber the shipment's order number in ShipStation, which v2 calls its external shipment id
	 */
	public function recordParcels(Shipment $shipment, string $orderNumber, string $trackingNumber, Integration $integration, string $apiKey): void
	{
		$client = Craft::createGuzzleClient([
			'base_uri' => self::API_URL,
			'headers' => [
				'API-Key' => $apiKey,
			],
			'timeout' => 20,
		]);

		$shipStationShipment = $this->getJson($client, 'shipments/external_shipment_id/' . rawurlencode($orderNumber));
		$shipStationShipmentId = $this->stringField($shipStationShipment, 'shipment_id');
		// An empty filter would list every label in the account
		if ($shipStationShipmentId === '') {
			throw new RuntimeException("ShipStation returned no shipment id for {$orderNumber}.");
		}

		$labelsResponse = $this->getJson($client, 'labels', [
			'shipment_id' => $shipStationShipmentId,
		]);

		$deliveries = ShipmentsPlugin::getInstance()->deliveries;
		$labelIdsWithFiles = collect($deliveries->getForShipment((int) $shipment->id))
			->filter(static fn (Delivery $delivery): bool => $delivery->integrationId === $integration->id && $delivery->documents !== [])
			->map(static fn (Delivery $delivery): ?string => $delivery->externalId)
			->all();

		$labels = is_array($labelsResponse['labels'] ?? null) ? $labelsResponse['labels'] : [];
		foreach ($labels as $label) {
			if (! is_array($label)) {
				continue;
			}

			// Failed, processing and voided labels have no parcel
			if ($this->stringField($label, 'status') !== 'completed') {
				continue;
			}

			if (($label['voided'] ?? false) === true) {
				continue;
			}

			// Parts of a split order share the order number, so keep only this notice's label
			if ($this->stringField($label, 'tracking_number') !== $trackingNumber) {
				continue;
			}

			// Skip labels whose PDF is saved; a label without one is fetched again so a retry can save it
			if (in_array($this->stringField($label, 'label_id'), $labelIdsWithFiles, true)) {
				continue;
			}

			$deliveries->recordReported($shipment, $integration, $this->deliveryResult($client, $label, $shipment));
		}
	}

	/**
	 * @param array<array-key, mixed> $label
	 */
	private function deliveryResult(Client $client, array $label, Shipment $shipment): DeliveryResult
	{
		$trackingNumber = $this->stringField($label, 'tracking_number');

		$result = new DeliveryResult();
		$result->externalId = $this->stringField($label, 'label_id');
		// The ship notice's names read better than v2's codes (usps_ground_advantage)
		$result->carrier = $shipment->carrier ?? $this->stringField($label, 'carrier_code');
		$result->service = $shipment->service ?? $this->stringField($label, 'service_code');
		$result->trackingNumber = $trackingNumber !== '' ? $trackingNumber : null;
		$trackingUrl = $this->stringField($label, 'tracking_url');
		$result->trackingUrl = $trackingUrl !== '' ? $trackingUrl : null;

		$result->metadata = [
			'response' => $label,
			// ship_date is a calendar date at a fixed hour; created_at is when the label was bought
			'shippedAt' => $this->stringField($label, 'created_at'),
		];

		$packages = array_values(array_filter(is_array($label['packages'] ?? null) ? $label['packages'] : [], is_array(...)));
		$parcelWeight = 0.0;
		$parcelWeightUnit = null;
		foreach ($packages as $packageIndex => $package) {
			$weight = is_array($package['weight'] ?? null) ? $package['weight'] : [];
			if (is_numeric($weight['value'] ?? null)) {
				$parcelWeight += (float) $weight['value'];
				$unit = is_string($weight['unit'] ?? null) ? $weight['unit'] : '';
				$parcelWeightUnit = self::WEIGHT_UNITS[$unit] ?? $unit;
			}

			// Each box on a multi-box label shows as its own package row
			$packageTrackingNumber = $this->stringField($package, 'tracking_number');
			if (count($packages) > 1 && $packageTrackingNumber !== '') {
				$result->references[] = [
					'type' => 'package',
					'number' => $packageTrackingNumber,
					'sequenceNumber' => $packageIndex + 1,
				];
			}
		}

		if ($parcelWeight > 0) {
			$result->metadata['parcelWeight'] = $parcelWeight;
			$result->metadata['parcelWeightUnit'] = $parcelWeightUnit;
		}

		$shipmentCost = is_array($label['shipment_cost'] ?? null) ? $label['shipment_cost'] : [];
		if (is_numeric($shipmentCost['amount'] ?? null) && is_string($shipmentCost['currency'] ?? null)) {
			$result->cost = MoneyValues::fromDecimal((string) $shipmentCost['amount'], $shipmentCost['currency']);
		}

		$labelDownload = is_array($label['label_download'] ?? null) ? $label['label_download'] : [];
		$pdfUrl = $this->stringField($labelDownload, 'pdf');
		if ($pdfUrl !== '') {
			$document = new DeliveryDocument();
			$document->filename = 'label.pdf';
			$document->mimeType = 'application/pdf';
			$document->contents = (string) $client->get($pdfUrl)->getBody();
			$document->trackingNumber = $result->trackingNumber;
			$document->type = DeliveryDocumentType::LABEL;
			$result->documents = [$document];
		}

		return $result;
	}

	/**
	 * @param array<string, string> $query
	 * @return array<array-key, mixed>
	 */
	private function getJson(Client $client, string $path, array $query = []): array
	{
		$decoded = Json::decode((string) $client->get($path, [
			'query' => $query,
		])->getBody());
		if (! is_array($decoded)) {
			throw new RuntimeException("ShipStation returned an unreadable response for {$path}.");
		}

		return $decoded;
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private function stringField(array $data, string $key): string
	{
		return is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
	}
}
