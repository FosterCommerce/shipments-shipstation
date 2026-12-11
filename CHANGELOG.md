# Changelog

## Unreleased

### Added
- Added a “v2 API key” setting, which records each shipment's ShipStation labels with their purchase time, cost, parcel weight and label PDF.
- Added `LineItemID`, the Commerce line item ID, to each exported item.
- Added an info-level log of each ship notice, without the recipient or notes.

### Fixed
- Fixed exported order dates being sent in the site's time zone, which ShipStation read as UTC, so new orders showed as hours old.
