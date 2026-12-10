<?php

namespace fostercommerce\shipments\shipstation\providers;

use Craft;
use craft\commerce\elements\Order;
use craft\helpers\App;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use fostercommerce\shipments\base\Provider;
use fostercommerce\shipments\elements\db\ShipmentQuery;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\errors\IntegrationException;
use fostercommerce\shipments\models\Integration;
use fostercommerce\shipments\models\ShipmentExportQuery;
use fostercommerce\shipments\models\ShipmentUpdatePayload;
use fostercommerce\shipments\Plugin as ShipmentsPlugin;
use fostercommerce\shipments\shipstation\Plugin;
use fostercommerce\shipments\shipstation\queue\jobs\RecordParcelsJob;

class ShipStationProvider extends Provider
{
	public const DEFAULT_PAGE_SIZE = 25;

	public string $shipstationUsername = '';

	public string $shipstationPassword = '';

	public int $pageSize = self::DEFAULT_PAGE_SIZE;

	public string $shipmentIdPrefix = '';

	public bool $failOnValidation = false;

	public ?string $productImagesHandle = null;

	public bool $billingSameAsShipping = false;

	public string $phoneNumberFieldHandle = '';

	public string $v2ApiKey = '';

	public static function displayName(): string
	{
		return 'ShipStation';
	}

	public function sendShipment(Shipment $shipment, Order $order): void
	{
		// ShipStation Custom Store pulls shipments from export(); there is no push API call here.
	}

	/**
	 * Copied from the original ShipStation Connect plugin. Used by the provider settings template.
	 *
	 * @param class-string $className
	 */
	public function isA(string $className, mixed $target): bool
	{
		return $target instanceof $className;
	}

	/**
	 * ShipStation Custom Store pulls shipments and may POST shipnotify to the same endpoint.
	 *
	 * @throws IntegrationException
	 */
	public function handleGatewayRequest(Request $request): Response
	{
		$this->authenticate($request);

		$action = $this->stringParam($request, 'action') ?? 'export';
		return match ($action) {
			'export' => $this->getOrders($request),
			'shipnotify' => $this->postShipment($request),
			default => throw new IntegrationException('Invalid ShipStation action.'),
		};
	}

	public function getSettingsHtml(): ?string
	{
		return Craft::$app->getView()->renderTemplate(
			'shipments-shipstation/provider-settings',
			[
				'provider' => $this,
				'integration' => $this->getIntegration(),
				'statuses' => Status::labelMap(),
			],
			View::TEMPLATE_MODE_CP,
		);
	}

	public function getSettingsUtilityHtml(): ?string
	{
		return Craft::$app->getView()->renderTemplate(
			'shipments-shipstation/provider-settings-utility',
			[
				'provider' => $this,
				'integration' => $this->getIntegration(),
				'statuses' => Status::labelMap(),
			],
			View::TEMPLATE_MODE_CP,
		);
	}

	public function getShipStationOrderStatus(Shipment $shipment): string
	{
		$status = $shipment->getStatusEnum();
		$integration = $this->getIntegration();
		if ($integration instanceof Integration && $integration->id !== null) {
			/** @var ShipmentsPlugin $shipmentsPlugin */
			$shipmentsPlugin = ShipmentsPlugin::getInstance();
			$externalCode = $shipmentsPlugin->integrationStatusMaps->resolveOutbound(
				$integration->id,
				$status,
			);

			if ($externalCode !== null && $externalCode !== '') {
				return $externalCode;
			}
		}

		return $status->value;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	protected function defineRules(): array
	{
		$rules = parent::defineRules();
		$rules[] = [['shipstationUsername', 'shipstationPassword'], 'required'];
		$rules[] = [[
			'shipstationUsername',
			'shipstationPassword',
			'shipmentIdPrefix',
			'productImagesHandle',
			'phoneNumberFieldHandle',
		], 'safe'];
		$rules[] = [['pageSize'],
			'integer',
			'min' => 1,
			'max' => ShipmentExportQuery::MAX_PAGE_SIZE];
		$rules[] = [['failOnValidation', 'billingSameAsShipping'], 'boolean'];
		return $rules;
	}

	private function getOrders(Request $request): Response
	{
		$exportQuery = ShipmentExportQuery::fromRequest($request);
		$exportQuery->pageSize = $this->normalizePageSize();

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		$result = $shipmentsPlugin->shipmentExports->findForExport($exportQuery);

		/** @var Plugin $plugin */
		$plugin = Plugin::getInstance();
		$xml = $plugin->xml->generateXml($result->shipments, $result->pageCount, $this);

		$response = new Response();
		$response->format = Response::FORMAT_RAW;
		$response->getHeaders()->set('Content-Type', 'text/xml; charset=UTF-8');
		$response->data = $xml;
		return $response;
	}

	/**
	 * @throws IntegrationException
	 */
	private function postShipment(Request $request): Response
	{
		$this->logShipNotice($request);
		$shipment = $this->applyShipmentUpdate($request);
		$this->queueParcelRecording($shipment, $request);

		$response = new Response();
		$response->format = Response::FORMAT_JSON;
		$response->data = [
			'success' => true,
		];
		return $response;
	}

	/**
	 * Logs each ship notice without the recipient or notes, since split orders and partial shipments
	 * can only be told apart by what ShipStation sends.
	 */
	private function logShipNotice(Request $request): void
	{
		$shipNotice = new \DOMDocument();
		$rawBody = $request->getRawBody();
		$previousUseInternalErrors = libxml_use_internal_errors(true);
		$isLoaded = $rawBody !== '' && $shipNotice->loadXML($rawBody);
		libxml_use_internal_errors($previousUseInternalErrors);
		if (! $isLoaded) {
			Craft::info('ShipStation ship notice without a readable body: ' . http_build_query($request->getQueryParams()), 'shipments-shipstation');
			return;
		}

		foreach (['Recipient', 'InternalNotes', 'NotesToCustomer', 'NotesFromCustomer'] as $privateTagName) {
			foreach (iterator_to_array($shipNotice->getElementsByTagName($privateTagName)) as $privateElement) {
				$privateElement->parentNode?->removeChild($privateElement);
			}
		}

		Craft::info('ShipStation ship notice: ' . http_build_query($request->getQueryParams()) . ' ' . $shipNotice->saveXML($shipNotice->documentElement), 'shipments-shipstation');
	}

	private function queueParcelRecording(Shipment $shipment, Request $request): void
	{
		$integration = $this->getIntegration();
		if (App::parseEnv($this->v2ApiKey) === '' || ! $integration instanceof Integration) {
			return;
		}

		Craft::$app->getQueue()->push(new RecordParcelsJob([
			'shipmentId' => $shipment->id,
			'integrationId' => $integration->id,
			// shipmentFromRequest() has already rejected a notice without one
			'orderNumber' => (string) $this->stringParam($request, 'order_number'),
		]));
	}

	/**
	 * @throws IntegrationException
	 */
	private function applyShipmentUpdate(Request $request): Shipment
	{
		$shipment = $this->shipmentFromRequest($request);
		$externalCode = $this->externalStatusCodeFromRequest($request) ?? 'shipnotify';

		$payload = new ShipmentUpdatePayload([
			'trackingNumber' => $this->stringParam($request, 'tracking_number'),
			'carrier' => $this->stringParam($request, 'carrier'),
			'service' => $this->stringParam($request, 'service'),
			'targetStatusCode' => Status::Shipped->value,
			'statusMessage' => 'ShipStation shipnotify received.',
		]);

		$integration = $this->getIntegration();
		if ($integration instanceof Integration && $integration->id !== null) {
			/** @var ShipmentsPlugin $shipmentsPlugin */
			$shipmentsPlugin = ShipmentsPlugin::getInstance();

			$status = $shipmentsPlugin->integrationStatusMaps->resolveInbound(
				$integration->id,
				$externalCode,
			);
			if ($status instanceof Status) {
				$payload->targetStatusCode = $status->value;
			}
		}

		if (! $payload->validate()) {
			throw new IntegrationException('Invalid ShipStation update: ' . implode(', ', $payload->getFirstErrors()));
		}

		try {
			/** @var ShipmentsPlugin $shipmentsPlugin */
			$shipmentsPlugin = ShipmentsPlugin::getInstance();
			return $shipmentsPlugin->shipments->applyUpdate($shipment, $payload, null, $integration, $externalCode);
		} catch (\Throwable $throwable) {
			throw new IntegrationException('Unable to apply ShipStation shipment update: ' . $throwable->getMessage(), 0, $throwable);
		}
	}

	private function authenticate(Request $request): void
	{
		$expectedUsername = (string) App::parseEnv($this->shipstationUsername);
		$expectedPassword = (string) App::parseEnv($this->shipstationPassword);

		if ($expectedUsername === '' || $expectedPassword === '') {
			throw new IntegrationException('ShipStation username and password must be configured.');
		}

		[$username, $password] = $request->getAuthCredentials();
		if (! is_string($username) || ! is_string($password)) {
			throw new IntegrationException('Missing ShipStation basic auth credentials.');
		}

		if (! hash_equals($expectedUsername, $username) || ! hash_equals($expectedPassword, $password)) {
			throw new IntegrationException('Invalid ShipStation username or password.');
		}
	}

	/**
	 * @throws IntegrationException
	 */
	private function shipmentFromRequest(Request $request): Shipment
	{
		$orderNumber = $this->stringParam($request, 'order_number');
		if ($orderNumber === null) {
			throw new IntegrationException('ShipStation order_number must be set.');
		}

		$reference = $this->stripShipmentIdPrefix($orderNumber);

		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		/** @var Shipment|null $shipment */
		$shipment = $query->reference($reference)->status(null)->one();
		if (! $shipment instanceof Shipment) {
			throw new IntegrationException("Shipment with reference '{$reference}' not found.");
		}

		return $shipment;
	}

	private function normalizePageSize(): int
	{
		return max(1, min($this->pageSize, ShipmentExportQuery::MAX_PAGE_SIZE));
	}

	private function stripShipmentIdPrefix(string $orderNumber): string
	{
		$prefix = trim($this->shipmentIdPrefix);
		if ($prefix === '' || ! str_starts_with($orderNumber, $prefix)) {
			return $orderNumber;
		}

		return substr($orderNumber, strlen($prefix));
	}

	private function externalStatusCodeFromRequest(Request $request): ?string
	{
		return $this->stringParam($request, 'status')
			?? $this->stringParam($request, 'order_status')
			?? $this->stringParam($request, 'shipment_status');
	}

	private function stringParam(Request $request, string $name): ?string
	{
		$value = $request->getParam($name);
		if (! is_scalar($value)) {
			return null;
		}

		$value = trim((string) $value);
		return $value !== '' ? $value : null;
	}

	private function getIntegration(): ?Integration
	{
		if ($this->handle === null || $this->handle === '') {
			return null;
		}

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		return $shipmentsPlugin->integrations->getIntegrationByHandle($this->handle);
	}
}
