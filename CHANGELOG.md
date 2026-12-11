# Changelog

## Unreleased

### Added
- Added a “v2 API key” setting, which records each shipment's ShipStation labels with their purchase time, cost, parcel weight and label PDF.
- Added `LineItemID`, the Commerce line item ID, to each exported item.
- Added an info-level log of each ship notice, without the recipient or notes.
- Added splitting a shipment when a ShipStation ship notice lists only some of its items, so each part of a split order gets its own shipment and tracking.

### Fixed
- Fixed the export window being read in the site's time zone. ShipStation sends Pacific time, so sites west of Pacific missed changes; the window is now read as UTC, which overlaps consecutive pulls.
- Fixed the ship notice log including ShipStation's username and password from the query string.
- Fixed exported order dates being sent in the site's time zone, which ShipStation read as UTC, so new orders showed as hours old.
