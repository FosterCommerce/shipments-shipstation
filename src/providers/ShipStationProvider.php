<?php

namespace fostercommerce\shipments\shipstation\providers;

use Craft;
use craft\commerce\elements\Order;
use craft\helpers\App;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use DateTime;
use DateTimeZone;
use DOMDocument;
use DOMElement;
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
use Throwable;

class ShipStationProvider extends Provider
{
	public const DEFAULT_PAGE_SIZE = 25;

	private const SPLIT_REFERENCE_PREFIX = 'split:';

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
		$exportQuery->startDate = $this->utcDateParam($request, 'start_date') ?? $exportQuery->startDate;
		$exportQuery->endDate = $this->utcDateParam($request, 'end_date') ?? $exportQuery->endDate;
		$exportQuery->pageSize = $this->normalizePageSize();

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		$result = $shipmentsPlugin->shipmentExports->findForExport($exportQuery);

		/** @var Plugin $plugin */
		$plugin = Plugin::getInstance();
		$xml = $plugin->xml->generateXml($this->withoutSplitShipments($result->shipments), $result->pageCount, $this);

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
		$shipNotice = $this->loadShipNotice($request);
		$noticeQtys = $this->lineItemQtysFromShipNotice($shipNotice);
		$this->logShipNotice($request, $shipNotice);

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		try {
			// Lock the order so the notices for each part of a split apply one at a time
			/** @var Shipment|null $shipment */
			$shipment = $shipmentsPlugin->shipments->withOrderLock(
				(int) $this->shipmentFromRequest($request)->orderId,
				fn (): mixed => Craft::$app->getDb()->transaction(function () use ($request, $noticeQtys): ?Shipment {
					$shipment = $this->shipmentForShipNotice($this->shipmentFromRequest($request), $request, $noticeQtys);
					return $shipment instanceof Shipment ? $this->applyShipmentUpdate($shipment, $request) : null;
				}),
			);
		} catch (IntegrationException $integrationException) {
			throw $integrationException;
		} catch (Throwable $throwable) {
			throw new IntegrationException('Unable to apply ShipStation shipment update: ' . $throwable->getMessage(), 0, $throwable);
		}

		if ($shipment instanceof Shipment) {
			$this->queueParcelRecording($shipment, $request);
		}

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
	private function logShipNotice(Request $request, ?DOMDocument $shipNotice): void
	{
		if (! $shipNotice instanceof DOMDocument) {
			Craft::info('ShipStation ship notice without a readable body: ' . $this->loggableQuery($request), 'shipments-shipstation');
			return;
		}

		foreach (['Recipient', 'InternalNotes', 'NotesToCustomer', 'NotesFromCustomer'] as $privateTagName) {
			foreach (iterator_to_array($shipNotice->getElementsByTagName($privateTagName)) as $privateElement) {
				$privateElement->parentNode?->removeChild($privateElement);
			}
		}

		Craft::info('ShipStation ship notice: ' . $this->loggableQuery($request) . ' ' . $shipNotice->saveXML($shipNotice->documentElement), 'shipments-shipstation');
	}

	private function loadShipNotice(Request $request): ?DOMDocument
	{
		$shipNotice = new DOMDocument();
		$rawBody = $request->getRawBody();
		$previousUseInternalErrors = libxml_use_internal_errors(true);
		$isLoaded = $rawBody !== '' && $shipNotice->loadXML($rawBody);
		libxml_use_internal_errors($previousUseInternalErrors);

		return $isLoaded ? $shipNotice : null;
	}

	/**
	 * Splits the shipment when the notice lists only part of it, since ShipStation can split an order into parts
	 * that ship separately under the same order number. Returns null when the notice matches no shipment.
	 *
	 * @param array<int, int>|null $noticeQtys
	 * @throws Throwable
	 */
	private function shipmentForShipNotice(Shipment $shipment, Request $request, ?array $noticeQtys): ?Shipment
	{
		// Notices for shipments exported before LineItemID cover the whole shipment
		if ($noticeQtys === null) {
			return $shipment;
		}

		// A part holding only items added in ShipStation, which the notice leaves out
		if ($noticeQtys === []) {
			Craft::warning("ShipStation ship notice for {$shipment->reference} lists none of the order's items, so no shipment is updated.", 'shipments-shipstation');
			return null;
		}

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		$trackingNumber = $this->stringParam($request, 'tracking_number');
		if ($trackingNumber !== null) {
			/** @var ShipmentQuery $repeatQuery */
			$repeatQuery = Shipment::find();
			/** @var Shipment|null $repeatedShipment */
			$repeatedShipment = $repeatQuery->orderId($shipment->orderId)->trackingNumber(Db::escapeParam($trackingNumber))->status(null)->one();
			if ($repeatedShipment instanceof Shipment) {
				return $repeatedShipment;
			}
		}

		$remainingQtys = [];
		foreach ($shipment->getLineItems() as $shipmentLineItem) {
			$remainingQtys[$shipmentLineItem->lineItemId] = $shipmentLineItem->qty;
		}

		$splitReference = self::SPLIT_REFERENCE_PREFIX . $this->stringParam($request, 'order_number') . ':' . $this->lineItemQtysKey($noticeQtys);
		foreach ($noticeQtys as $lineItemId => $qty) {
			if (($remainingQtys[$lineItemId] ?? 0) < $qty) {
				// A new label for a part split off earlier
				$splitShipment = $shipmentsPlugin->integrationReferences->findByIntegrationReference((string) $this->handle, $splitReference);
				if ($splitShipment instanceof Shipment && ! $splitShipment->trashed) {
					return $splitShipment;
				}

				Craft::warning("ShipStation ship notice for {$shipment->reference} lists items missing from its shipments, so no shipment is updated.", 'shipments-shipstation');
				return null;
			}

			$remainingQtys[$lineItemId] -= $qty;
		}

		if (array_sum($remainingQtys) === 0) {
			return $shipment;
		}

		$order = $shipment->getOrder() ?? throw new IntegrationException("Order for shipment {$shipment->reference} not found.");
		$shipmentsPlugin->shipments->saveLineItems($shipment, $remainingQtys);
		$splitShipment = $shipmentsPlugin->shipments->createFromAllocations($order, [$noticeQtys], pushToIntegrations: false)[0]
			?? throw new IntegrationException("Unable to split shipment {$shipment->reference}.");
		$shipmentsPlugin->integrationReferences->setIntegrationReference($splitShipment, (string) $this->handle, $splitReference);

		return $splitShipment;
	}

	/**
	 * @param array<int, int> $lineItemQtys
	 */
	private function lineItemQtysKey(array $lineItemQtys): string
	{
		ksort($lineItemQtys);

		return implode(',', array_map(static fn (int $lineItemId, int $qty): string => "{$lineItemId}x{$qty}", array_keys($lineItemQtys), $lineItemQtys));
	}

	/**
	 * Reads ShipStation's export window as UTC, since ShipStation sends Pacific time without a zone and
	 * UTC starts each window earlier, so consecutive pulls overlap.
	 */
	private function utcDateParam(Request $request, string $name): ?DateTime
	{
		$rawDate = $this->stringParam($request, $name);
		if ($rawDate === null) {
			return null;
		}

		return DateTime::createFromFormat('m/d/Y H:i', $rawDate, new DateTimeZone('UTC')) ?: null;
	}

	/**
	 * @return array<int, int>|null lineItemId => qty, null when the body is unreadable or an item lacks the line item ID the export sends
	 */
	private function lineItemQtysFromShipNotice(?DOMDocument $shipNotice): ?array
	{
		if (! $shipNotice instanceof DOMDocument) {
			return null;
		}

		$lineItemQtys = [];
		$itemElements = $shipNotice->getElementsByTagName('Item');
		foreach ($itemElements as $itemElement) {
			$lineItemId = (int) $this->childText($itemElement, 'LineItemID');
			$qty = (int) $this->childText($itemElement, 'Quantity');
			if ($lineItemId <= 0 || $qty <= 0) {
				return null;
			}

			$lineItemQtys[$lineItemId] = ($lineItemQtys[$lineItemId] ?? 0) + $qty;
		}

		return $lineItemQtys;
	}

	private function childText(DOMElement $element, string $tagName): string
	{
		return trim((string) $element->getElementsByTagName($tagName)->item(0)?->textContent);
	}

	/**
	 * Leaves out shipments split off from a ShipStation order, since ShipStation already has them as part of that order.
	 *
	 * @param list<Shipment> $shipments
	 * @return list<Shipment>
	 */
	private function withoutSplitShipments(array $shipments): array
	{
		$integration = $this->getIntegration();
		if (! $integration instanceof Integration) {
			return $shipments;
		}

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		$shipmentIds = array_map(static fn (Shipment $shipment): int => (int) $shipment->id, $shipments);
		$splitShipmentIds = [];
		foreach ($shipmentsPlugin->integrationReferences->getReferencesForShipmentIds($shipmentIds) as $shipmentId => $references) {
			foreach ($references as $reference) {
				if ($reference->integrationId === $integration->id && str_starts_with($reference->externalId, self::SPLIT_REFERENCE_PREFIX)) {
					$splitShipmentIds[$shipmentId] = true;
				}
			}
		}

		return array_values(array_filter($shipments, static fn (Shipment $shipment): bool => ! isset($splitShipmentIds[(int) $shipment->id])));
	}

	/**
	 * Leaves out the credentials ShipStation sends in the query string.
	 */
	private function loggableQuery(Request $request): string
	{
		$queryParams = $request->getQueryParams();
		unset($queryParams['SS-UserName'], $queryParams['SS-Password']);

		return http_build_query($queryParams);
	}

	private function queueParcelRecording(Shipment $shipment, Request $request): void
	{
		$integration = $this->getIntegration();
		$trackingNumber = $this->stringParam($request, 'tracking_number');
		// Without a tracking number, labels for the order's other split parts can't be told apart
		if (App::parseEnv($this->v2ApiKey) === '' || ! $integration instanceof Integration || $trackingNumber === null) {
			return;
		}

		Craft::$app->getQueue()->push(new RecordParcelsJob([
			'shipmentId' => $shipment->id,
			'integrationId' => $integration->id,
			// shipmentFromRequest() has already rejected a notice without one
			'orderNumber' => (string) $this->stringParam($request, 'order_number'),
			'trackingNumber' => $trackingNumber,
		]));
	}

	/**
	 * @throws Throwable
	 */
	private function applyShipmentUpdate(Shipment $shipment, Request $request): Shipment
	{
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

		/** @var ShipmentsPlugin $shipmentsPlugin */
		$shipmentsPlugin = ShipmentsPlugin::getInstance();
		return $shipmentsPlugin->shipments->applyUpdate($shipment, $payload, null, $integration, $externalCode);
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
