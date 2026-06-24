<?php

namespace fostercommerce\shipments\shipstation\services;

use Craft;
use craft\base\Component;
use DOMDocument;
use DOMElement;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\shipstation\events\OrderEvent;
use fostercommerce\shipments\shipstation\models\Order;
use fostercommerce\shipments\shipstation\models\Orders;
use fostercommerce\shipments\shipstation\providers\ShipStationProvider;
use Illuminate\Support\Collection;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\SerializerBuilder;
use yii\base\Event;

class Xml extends Component
{
	/**
	 * @var string
	 */
	public const ORDER_EVENT = 'orderEvent';

	/**
	 * @param Shipment[] $shipments
	 */
	public function generateXml(array $shipments, int $pageCount, ShipStationProvider $provider): string
	{
		/** @var Collection<int, Order> $failed */
		[$orders, $failed] = collect($shipments)
			->map(static fn (Shipment $shipment): Order => Order::fromShipment($shipment, $provider))
			->filter(static function (Order $order): bool {
				$items = $order->getItems();
				if ($items === []) {
					Craft::warning(
						"Shipment {$order->getOrderId()} found with no line items. Excluding from ShipStation export.",
						'shipments-shipstation'
					);
					return false;
				}

				return true;
			})
			->map(static function (Order $order): Order {
				$orderEvent = new OrderEvent([
					'order' => $order,
					'shipment' => $order->getShipment(),
				]);
				Event::trigger(static::class, self::ORDER_EVENT, $orderEvent);
				return $orderEvent->order;
			})
			->reduceSpread(static function (Collection $orders, Collection $failed, Order $order): array {
				/** @var Collection<int, Order> $orders */
				/** @var Collection<int, Order> $failed */

				if (! $order->validate()) {
					$failed->add($order);
				} else {
					$orders->add($order);
				}

				return [$orders, $failed];
			}, collect(), collect());

		$orders = Orders::fromCollection($orders, $pageCount);

		if ($failed->isNotEmpty()) {
			/** @var Order $firstFailedOrder */
			$firstFailedOrder = $failed->first();
			$firstErrors = $firstFailedOrder->getFirstErrors();
			$attribute = array_key_first($firstErrors);
			$value = $firstErrors[$attribute] ?? 'Unknown validation error';

			if ($provider->failOnValidation) {
				throw new \RuntimeException("Invalid Shipment ID {$firstFailedOrder->getOrderId()}: {$attribute} - {$value}");
			}

			Craft::error("Invalid Shipment ID {$firstFailedOrder->getOrderId()}: {$attribute} - {$value}", 'shipments-shipstation');
		}

		$serializer = SerializerBuilder::create()->build();
		$serializationContext = SerializationContext::create()->setGroups(['export']);

		$xmlString = $serializer->serialize($orders, 'xml', $serializationContext);

		// There doesn't seem to be a way to set an attribute on the root node
		// This is a work-around.
		$dom = new DOMDocument();
		$dom->loadXML($xmlString);
		/** @var DOMElement $root */
		$root = $dom->documentElement;
		$root->setAttribute('pages', (string) $pageCount);

		$xmlString = $dom->saveXML();
		if ($xmlString === false) {
			throw new \RuntimeException('Failed to export orders as XML');
		}

		return $xmlString;
	}
}
