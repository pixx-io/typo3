# Changelog

## NEXT

- Fix: Importing the same pixx.io file in the same format again now reuses the file that already exists in TYPO3 instead of creating a copy (`image_1.jpg`, `image_2.jpg`, ...). New versions, other formats and custom download formats are still imported as separate files. Duplicates that already exist are not removed

## 4.1.0

- Feat: Import and sync additional metadata fields from pixx.io (`additional_metadata_fields`), stored as JSON in `pixxio_custom_metadata` for use in Fluid templates
- Feat: New Fluid ViewHelper `pixxio:customMetadata` to read these fields in templates
- Feat: New PSR-14 event `BeforeMetaDataPersistEvent` to modify the metadata before it is saved, on import and during the sync (thanks to Felix Althaus, #106)
- Fix: Site settings were ignored for records inserted after an existing record (negative pid). The global configuration was used instead and `pixxio_site_identifier` stayed empty on import
- Fix: A failing sync group no longer aborts the whole sync run. The error is logged and the command still reports a failure afterwards
- Fix: Image fields on page records (e.g. `pages.media`) now use the page itself to determine the site, so the site settings also apply on a site's root page

## 4.0.0

 - Initial v14 release
