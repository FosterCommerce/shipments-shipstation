# Shipments ShipStation Provider

ShipStation Custom Store provider for the Foster Commerce Shipments plugin.

This package does not add its own Control Panel settings page. Install it, then create or edit a Shipments integration and choose `ShipStation` as the provider.

## Configuration

In Craft CP, go to `Shipments -> Settings -> Integrations`, create a ShipStation integration, and configure the provider settings there.

The provider settings screen shows:

- ShipStation endpoint URL for exports and ship notifications.
- Basic-auth username/password for ShipStation Custom Store access.
- Shipment export page size.
- Optional shipment ID prefix.
- Optional product image and address phone field handles.
- Optional v2 API key. For what it adds, see [parcel data](#parcel-data).
- The hardcoded Shipments fulfillment/shipping statuses used for ShipStation status setup.

## ShipStation URLs

Use the Shipments integration handle in the endpoint URL:

```text
https://my-store.com/actions/shipments/gateway/handle?integration={integrationHandle}
```

## Statuses

The provider exports the shipment fulfillment status as ShipStation’s `OrderStatus` by default. Configure ShipStation Custom Store buckets with the values shown in the provider settings screen.

If ShipStation needs different external values, use the Shipments integration status mappings page. Outbound fulfillment mappings control exported `OrderStatus` values. Inbound mappings can translate ShipStation notification status codes back to Shipments fulfillment and shipping statuses.

## Shipment data

Each ShipStation XML `Order` represents one Shipments shipment, not one Commerce order.

- `OrderID` and `OrderNumber` use the shipment reference, plus the optional configured prefix.
- Item rows come from the shipment’s allocated line items. Each carries its Commerce line item ID as `LineItemID`.
- Each ship notice is logged at the info level under `shipments-shipstation`, without the recipient or notes.
- Customer/address data still comes from the related Commerce order.
- ShipStation ship notifications update the shipment’s carrier, service, tracking number, fulfillment status, and shipping status.

## Split orders

When an order is split in ShipStation, each part sends its own ship notice under the same order number. A notice that lists only some of the shipment's items moves those items to a new shipment and records the notice's tracking on it. The original shipment keeps the remaining items until their notice arrives.

- A repeated notice, or a notice with a new label for a part, updates the shipment that part split off to.
- A notice listing items missing from the order's shipments updates no shipment and logs a warning.
- Items added to an order in ShipStation are left out of its notices. A notice for a part holding only added items updates no shipment.
- The export leaves out split-off shipments, since ShipStation already has them as parts of the original order.
- Notices for shipments exported before `LineItemID` was added update the whole shipment.
- With a v2 API key, each shipment records only the label whose tracking number matches its notice. A notice without a tracking number records no label.

## Parcel data

Ship notices record a shipment's carrier, service and tracking. A ShipStation v2 API key adds the label's purchase time, cost, parcel weight and PDF to the shipment page.

To turn it on, set **Parcel data -> v2 API key** in the ShipStation integration's settings to an environment variable, for example `$SHIPSTATION_V2_API_KEY`. Only the ShipStation account owner can create a v2 key, under **Settings -> Account -> API Settings**.

- The job records each completed label and skips failed and voided labels. The shipment page shows the newest label as the package and lists earlier ones under “earlier carrier requests”. A repeated ship notice skips labels whose PDF is already saved.
- Carrier and service names come from the ship notice.
- The label PDF saves only when Shipments has a document volume.
- A label voided after its ship notice stays on the shipment.
- A queue job reads the labels after the plugin answers the notice, and makes up to five attempts.
