# Changelog

## NEXT

- Fix: Importing the same pixx.io file in the same format again now reuses the file that already exists in TYPO3 instead of creating a copy (`image_1.jpg`, `image_2.jpg`, ...). New versions, other formats and custom download formats are still imported as separate files. Duplicates that already exist are not removed

## 2.4.5

- Fix: `pixxio:sync` failed on MySQL/MariaDB in strict mode for license releases without a warning message ("Incorrect integer value: ''" for `show_warning_message`, #114)

## 2.4.4

- Fix: Use `directLink` only when `use_cdn_links` is enabled.
- Fix: Keep 250px preview downsizing only for direct links.
- Fix: Use `downloadURL` import path when CDN direct links are disabled.

## 2.4.3

- Fix: Normalize auto_login config to boolean to fix login problems
- Fix: Sync v11 JavaScript ImagePicker logic with v12 logic
- Chore: Remove unused data-attributes from import button

## 2.4.2

- Fix: "Select from pixx.io" button for dynamically loaded IRRE elements

## 2.4.1

- Fix: Metadate import when metadata value is not a string

## 2.4.0

- Feature: Add support for CDN links
- Feature: Add sync for license releases
- Feature: Update Plugin SDK to latest version
- Feature: Improve logging
- Feature: New setting to sync only metadata (`update_metadata`)
- Feature: Modernize download handling
- Feature: Set metadata when importing images without the need of the scheduler
- Fix: Sync command now exits successfully when no pixx.io files in the system
- Fix: Use configured limit for sync action
- Fix: Missing files are deleted if activated in the settings
- Docs: Add documentation for sync command

## 2.3.0

- Fix file name collision. When a file was added with the same file name, the import was skipped.
- Add a strict isMainVersion check when synching files
- Add configurable allowedDownloadFormats parameter

## 2.2.0

- Add setting to enable auto-login with the sync access data in the image picker.

## 2.1.2

- Improve sync and sync logs
- Update documentation for synced metdata
- Update internal plugin identifier

## 2.1.1

- Fix fatal error in SyncCommand

## 2.1.0

- Add custom user setting to hide the upload button: `setup.override.show_pixxioUpload=0`

## 2.0.4

- Fix "Select from pixx.io" button in inline relation content elements
- Fix deleting files in scheduler command
- Alt text is now correctly transferred from the metadata

## 2.0.3

- Fix bugs to support multiple image fields

## 2.0.2

- Bugfix for TYPO3 >= 12.4.3 in Controller/FilesControlContainer.php (FileExtensionFilter)
