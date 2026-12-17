<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Controller;

use Pixxio\PixxioExtension\Domain\Model\LicenseRelease;
use Pixxio\PixxioExtension\Domain\Repository\LicenseReleaseRepository;
use Pixxio\PixxioExtension\Event\BeforeMetaDataPersistEvent;
use Pixxio\PixxioExtension\Event\MetaDataPersistContext;
use Pixxio\PixxioExtension\Utility\ConfigurationUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Console\Helper\Table;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\RootLevelRestriction;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

class FilesController implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Base error code for pixx.io extension exceptions
     */
    private const TYPO3_PIXXIO_EXT_NUM = 1600000000;
    /**
     * @var array<string, string>
     */
    private array $metadataMapping = [
        'location_city' => 'City',
        'location_country' => 'Country',
        'location_region' => 'Region',
        'copyright' => 'CopyrightNotice',
        'creator_tool' => 'Model',
        'source' => 'Source',
        'color_space' => 'ColorSpace',
        'publisher' => 'Publisher'
    ];

    /**
     * Metadata fields the extension needs for its own operation. Listeners of
     * BeforeMetaDataPersistEvent cannot change, add or remove them.
     */
    public const PROTECTED_METADATA_FIELDS = [
        'pixxio_file_id',
        'pixxio_mediaspace',
        'pixxio_site_identifier',
        'pixxio_last_sync_stamp',
        'pixxio_downloadformat',
        'pixxio_is_direct_link',
        'pixxio_direct_link',
        'tx_pixxioextension_licensereleases',
    ];

    /**
     * @var array<string, mixed>
     */
    protected array $extensionConfiguration;
    private string $applikationKey = 'ghx8F66X3ix4AJ0VmS0DE8sx7';
    private string $accessToken = '';
    private string $siteIdentifier = '';

    public function __construct(
        private readonly LicenseReleaseRepository $licenseReleaseRepository,
        private readonly PersistenceManagerInterface $persistenceManager,
        private readonly RequestFactory $requestFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
        $this->extensionConfiguration = ConfigurationUtility::getExtensionConfiguration();
    }

    /**
     * Lets listeners adjust the metadata before it is persisted. Protected
     * fields are reset to the values the extension assembled.
     *
     * @param array<string, mixed> $additionalFields
     * @return array<string, mixed>
     */
    protected function dispatchBeforeMetaDataPersistEvent(
        array $additionalFields,
        \stdClass $pixxioFile,
        int $fileUid,
        MetaDataPersistContext $context
    ): array {
        $event = new BeforeMetaDataPersistEvent($additionalFields, $pixxioFile, $fileUid, $context);
        $this->eventDispatcher->dispatch($event);
        $result = $event->getAdditionalFields();

        foreach (self::PROTECTED_METADATA_FIELDS as $field) {
            if (array_key_exists($field, $additionalFields)) {
                $result[$field] = $additionalFields[$field];
            } else {
                unset($result[$field]);
            }
        }

        return $result;
    }

    public function hasExt(string $key): bool
    {
        return ExtensionManagementUtility::isLoaded($key);
    }

    public function getJSONRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!str_contains($request->getHeaderLine('Content-Type'), 'application/json')) {
            return $request;
        }
        // TODO: Implement broken json handling
        return $request->withParsedBody(json_decode($request->getBody()->getContents()));
    }

    public function selectedFilesAction(
        ServerRequestInterface $request,
        ?ResponseInterface $response = null
    ): ResponseInterface {
        $parsedBody = $this->getJSONRequest($request)->getParsedBody();

        if (is_object($parsedBody) && isset($parsedBody->pid)) {
            // FileControlsEventListener already resolves a negative pid ("insert after another
            // record") to the real page id before it is written to data-pid. A negative value
            // can only come from forms rendered before that fix or from manipulated requests;
            // it is not a page id, so fall back to the global configuration.
            $pageId = max(0, (int)$parsedBody->pid);

            $this->extensionConfiguration = ConfigurationUtility::getConfigurationForDatabaseRow([
                'pid' => $pageId,
            ]);

            // Determine site identifier from page ID
            if ($pageId > 0) {
                try {
                    $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($pageId);
                    $this->siteIdentifier = $site->getIdentifier();
                } catch (SiteNotFoundException) {
                    $this->siteIdentifier = '';
                }
            }
        }

        // get files
        $files = (is_object($parsedBody) && isset($parsedBody->files)) ? $parsedBody->files : [];

        // pull files from pixx.io
        if ($files) {
            $importedFiles = $this->pullFiles($files);
            return new JsonResponse(['files' => $importedFiles]);
        }
        return $response;
    }

    private function throwError(string $message, int $num): never
    {
        throw new \RuntimeException(
            $message,
            self::TYPO3_PIXXIO_EXT_NUM + $num
        );
    }

    protected function uploadFolder(): Folder
    {
        try {
            $storage = $this->getStorage();

            // Normalize subfolder: avoid undefined-index warnings and trim slashes
            $subfolder = trim($this->extensionConfiguration['subfolder'] ?? '', '/');

            if ($subfolder !== '') {
                if ($storage->hasFolder($subfolder)) {
                    $folder = $storage->getFolder($subfolder);
                } else {
                    $folder = $storage->createFolder($subfolder);
                }
            } else {
                $folder = $storage->getRootLevelFolder();
            }

            return $folder;
        } catch (\Exception $error) {
            $this->throwError($error->getMessage(), $error->getCode());
        }
    }

    /**
     * @return array<int, string>
     */
    private function getResponseFields(): array
    {
        $responseFields = [
            'metadataFields',
            'id',
            'subject',
            'description',
            'originalFileURL',
            'previewFileURL',
            'licenseReleases',
        ];

        if ($this->hasExt('filemetadata')) {
            $responseFields = array_merge($responseFields, [
                'location',
                'keywords',
                'rating',
                'createDate',
                'modifyDate',
                'colorspace',
                'creator'
            ]);
        }

        return $responseFields;
    }

    /**
     * @param array<string, mixed> $additionalFields
     */
    private function getProxySettings(array &$additionalFields): void
    {
        if ($this->extensionConfiguration['use_proxy'] && filter_var(
            $this->extensionConfiguration['proxy_connection'],
            FILTER_VALIDATE_URL
        )) {
            $proxy = [];
            $proxy[str_starts_with((string) $this->extensionConfiguration['proxy_connection'], 'https') ? 'https' : 'http'] = $this->extensionConfiguration['proxy_connection'];
            $additionalFields['proxy'] = $proxy;
        }
    }

    /**
     * @param array<int, string> $fileIds
     * @return array<int, object>
     */
    private function pixxioFiles(array $fileIds): array
    {
        if (count($fileIds) === 0) {
            return [];
        }

        $additionalOptions = [
            'headers' => [
                'Cache-Control' => 'no-cache',
                'Authorization' => 'Key ' . $this->accessToken
            ],
            'allow_redirects' => false,
            'http_errors' => false,
        ];

        $this->getProxySettings($additionalOptions);

        $maxSyncItems = $this->getMaxSyncItems();

        $requestUrl = $this->extensionConfiguration['url'] . '/gobackend/files?' . http_build_query([
            'pageSize' => $maxSyncItems,
            'page' => 1,
            'responseFields' => json_encode($this->getResponseFields()),
            'licenseReleasesResponseFields' => json_encode(['id', 'name', 'license', 'showWarningMessage', 'warningMessage']),
            'filter' => json_encode([
                'filterType' => 'files',
                'fileIDs' => $fileIds
            ])
        ]);

        try {
            $response = $this->requestFactory->request($requestUrl, 'GET', $additionalOptions);
        } catch (\Exception $e) {
            $this->throwError('pixxio API request failed for files: ' . $e->getMessage() . "\nRequest URL: " . $requestUrl, 1);
        }

        if ($response->getStatusCode() === 200) {
            $data = json_decode($response->getBody()->getContents());
            return $data->success ? $data->files : [];
        }

        $this->throwError(
            'pixxio API error for files (HTTP ' . $response->getStatusCode() . ')' .
                "\nRequest URL: " . $requestUrl .
                "\nResponse: " . $response->getBody()->getContents(),
            1
        );
    }

    private function getMaxSyncItems(): int
    {
        $limit = isset($this->extensionConfiguration['limit'])
            ? (int)$this->extensionConfiguration['limit']
            : 20;

        if ($limit < 1) {
            $limit = 20;
        } elseif ($limit > 500) {
            $limit = 500;
        }

        return $limit;
    }

    /**
     * @return object|false
     */
    private function pixxioFile(string $fileId): object|false
    {
        $additionalOptions = [
            'headers' => [
                'Cache-Control' => 'no-cache',
                'Authorization' => 'Key ' . $this->accessToken
            ],
            'allow_redirects' => false,
            'http_errors' => false,
        ];

        $this->getProxySettings($additionalOptions);

        $requestUrl = $this->extensionConfiguration['url'] . '/gobackend/files/' . $fileId . '?' . http_build_query([
            'responseFields' => json_encode($this->getResponseFields()),
            'licenseReleasesResponseFields' => json_encode(['id', 'name', 'license', 'showWarningMessage', 'warningMessage']),
        ]);

        try {
            $response = $this->requestFactory->request($requestUrl, 'GET', $additionalOptions);
        } catch (\Exception $e) {
            $this->throwError('pixxio API request failed for file ' . $fileId . ': ' . $e->getMessage() . "\nRequest URL: " . $requestUrl, 4);
        }

        if ($response->getStatusCode() === 200) {
            $data = json_decode($response->getBody()->getContents());
            return $data->success ? $data->file : false;
        }

        $this->throwError(
            'pixxio API error for file ' . $fileId . ' (HTTP ' . $response->getStatusCode() . ')' .
                "\nRequest URL: " . $requestUrl .
                "\nResponse: " . $response->getBody()->getContents(),
            4
        );
    }

    /**
     * @return string|false
     */
    private function pixxioAuth(): string|false
    {
        if ($this->extensionConfiguration['url'] === "") {
            $this->throwError('Authentication to pixx.io failed. Please check pixx.io URL in your extension configuration', 9);
        }
        if ($this->extensionConfiguration['token_refresh'] === "") {
            $this->throwError('Authentication to pixx.io failed. Please check pixx.io refresh token in your extension configuration', 10);
        }

        $additionalOptions = [
            'headers' => ['Cache-Control' => 'no-cache'],
            'allow_redirects' => false,
            'form_params' => [
                'applicationKey' => $this->applikationKey,
                'refreshToken' => $this->extensionConfiguration['token_refresh'],
            ]
        ];

        $this->getProxySettings($additionalOptions);

        $response = $this->requestFactory->request($this->extensionConfiguration['url'] . '/gobackend/accessToken', 'POST', $additionalOptions);

        if ($response->getStatusCode() === 200) {
            $data = json_decode($response->getBody()->getContents());
            return $data->success ? $data->accessToken : false;
        }

        $this->throwError('Authentication to pixx.io failed. Please check your configuration and your given refresh token.', 2);
    }

    private function getMetadataField(object $file, string $name): mixed
    {
        $value = '';
        foreach ($file->metadataFields as $metadata) {
            if ($metadata->name === $name) {
                $value = $metadata->value;
                break;
            }
        }
        return $value;
    }

    /**
     * Extract the additional custom metadata fields configured in `additional_metadata_fields`
     * from a pixx.io file. Multi-select fields become a list of option names.
     *
     * @param object $pixxioFile The pixx.io file object (needs a `metadataFields` list)
     * @return array<string, mixed> Field name => value, only for fields with a value
     */
    protected function getAdditionalCustomMetadata(object $pixxioFile): array
    {
        $customMetadata = [];
        $fieldNames = ConfigurationUtility::parseFieldList((string)($this->extensionConfiguration['additional_metadata_fields'] ?? ''));

        foreach ($fieldNames as $fieldName) {
            $value = $this->normalizeCustomMetadataValue($this->getMetadataField($pixxioFile, $fieldName));
            if ($value !== '' && $value !== null && $value !== []) {
                $customMetadata[$fieldName] = $value;
            }
        }

        return $customMetadata;
    }

    /**
     * Selection values come as objects ({id, name, order}); only their name is relevant for templates.
     * Multi-selections become a list of names, all other values are kept as they are.
     */
    protected function normalizeCustomMetadataValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_values(array_map(
                static fn(mixed $item): mixed => ($item instanceof \stdClass && isset($item->name)) ? $item->name : $item,
                $value
            ));
        }

        if ($value instanceof \stdClass && isset($value->name)) {
            return $value->name;
        }

        return $value;
    }

    /**
     * Encode the custom metadata as JSON for `pixxio_custom_metadata`.
     * Returns an empty string if there is nothing to store, so stale values get cleared.
     *
     * @param array<string, mixed> $customMetadata
     */
    protected function encodeCustomMetadata(array $customMetadata): string
    {
        if ($customMetadata === []) {
            return '';
        }

        try {
            return json_encode(
                $customMetadata,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            // Never store `false` in the database; an empty value is the safe fallback
            return '';
        }
    }

    /**
     * @param array<int, string> $fileIds
     * @return array<int, array<string, string|null>>
     */
    private function pixxioCheckExistence(array $fileIds): array
    {
        try {
            $additionalOptions = [
                'headers' => [
                    'Cache-Control' => 'no-cache',
                    'Authorization' => 'Key ' . $this->accessToken
                ],
                'allow_redirects' => false,
                'http_errors' => false,
            ];

            $this->getProxySettings($additionalOptions);

            $requestUrl = $this->extensionConfiguration['url'] . '/gobackend/files/existence?' . http_build_query([
                'ids' => json_encode($fileIds),
                'responseFields' => json_encode([
                    'id',
                    'isMainVersion',
                    'mainVersion'
                ])
            ]);

            $response = $this->requestFactory->request($requestUrl, 'GET', $additionalOptions);

            $temp = [];
            if ($response->getStatusCode() === 200) {
                $data = json_decode($response->getBody()->getContents());
                if ($data->success) {
                    $foundIds = [];
                    foreach ($data->files as $f) {
                        $isMainVersion = isset($f->isMainVersion) ? $f->isMainVersion : null;

                        if ($isMainVersion === true) {
                            $temp[] = [
                                'oldId' => $f->id,
                                'newId' => $f->id
                            ];
                            $foundIds[] = $f->id;
                        } elseif ($isMainVersion === false) {
                            $temp[] = [
                                'oldId' => $f->id,
                                'newId' => $f->mainVersion
                            ];
                            $foundIds[] = $f->id;
                        } else {
                            // The file was found but we cannot determine if it's the main version
                            // We keep the file (don't mark for deletion)
                            $temp[] = [
                                'oldId' => $f->id,
                                'newId' => $f->id
                            ];
                            $foundIds[] = $f->id;
                        }
                    }

                    // Only add IDs that were not present in the response at all (e.g. error case)
                    foreach ($fileIds as $id) {
                        // In case of doubt, keep the file
                        if (!in_array($id, $foundIds, true)) {
                            $temp[] = [
                                'oldId' => $id,
                                'newId' => null
                            ];
                        }
                    }
                }
            } else {
                $this->throwError(
                    'pixxio API error for file existence check (HTTP ' . $response->getStatusCode() . ')' .
                        "\nRequest URL: " . $requestUrl .
                        "\nResponse: " . $response->getBody()->getContents(),
                    3
                );
            }
            return $temp;
        } catch (\Exception $error) {
            $this->throwError($error->getMessage(), 3);
        }
    }

    public function syncAction(mixed $io): bool
    {
        // check if extension configuration is set to update/delete media by sync command
        if (!(
            $this->extensionConfiguration['delete'] ||
            $this->extensionConfiguration['update'] ||
            $this->extensionConfiguration['update_metadata']
        )) {
            $io->writeln('Please update extension configuration to enable update/update_metadata/deletion of media by sync command');
            return true;
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file_metadata');
        $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(RootLevelRestriction::class));

        $maxSyncItems = $this->getMaxSyncItems();

        $files = $queryBuilder
            ->select('*')
            ->from('sys_file_metadata')
            ->where(
                $queryBuilder->expr()->gt('pixxio_file_id', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->orderBy('pixxio_last_sync_stamp', 'ASC')
            ->setMaxResults($maxSyncItems)
            ->leftJoin(
                'sys_file_metadata',
                'sys_file',
                'f',
                $queryBuilder->expr()->eq(
                    'sys_file_metadata.file',
                    $queryBuilder->quoteIdentifier('f.uid')
                )
            );

        $files = $files->executeQuery()->fetchAllAssociative();

        $io->writeln('Got files from database');

        $fileIds = array_map(function ($file) {
            return $file['pixxio_file_id'];
        }, $files);

        $io->writeln('Mapped files from database to pixx.io IDs: ' . join(', ', $fileIds));

        if (empty($fileIds)) {
            $io->writeln('No pixx.io files found');
            return true;
        }

        $configurationGroups = $this->groupFilesBySyncConfiguration($files);
        $io->writeln('Sync groups by site/configuration: ' . count($configurationGroups));

        return $this->syncConfigurationGroups($configurationGroups, $io);
    }

    /**
     * Sync a single file by TYPO3 file UID or pixx.io ID
     *
     * @param mixed $io SymfonyStyle output interface
     * @param string|null $typo3FileId TYPO3 file UID
     * @param string|null $pixxioId pixx.io file ID
     * @return bool
     */
    public function syncSingleFileAction(mixed $io, ?string $typo3FileId = null, ?string $pixxioId = null): bool
    {
        // check if extension configuration is set to update/delete media by sync command
        if (!(
            $this->extensionConfiguration['delete'] ||
            $this->extensionConfiguration['update'] ||
            $this->extensionConfiguration['update_metadata']
        )) {
            $io->writeln('Please update extension configuration to enable update/update_metadata/deletion of media by sync command');
            return true;
        }

        // Validate input IDs before building query
        if ($typo3FileId !== null && ($typo3FileId === '' || !ctype_digit($typo3FileId) || (int)$typo3FileId <= 0)) {
            $io->error('Invalid TYPO3 file UID provided: "' . $typo3FileId . '". Must be a positive integer.');
            return false;
        }

        if ($pixxioId !== null && ($pixxioId === '' || !ctype_digit($pixxioId) || (int)$pixxioId <= 0)) {
            $io->error('Invalid pixx.io ID provided: "' . $pixxioId . '". Must be a positive integer.');
            return false;
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file_metadata');
        $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(RootLevelRestriction::class));

        $query = $queryBuilder
            ->select('*')
            ->from('sys_file_metadata')
            ->leftJoin(
                'sys_file_metadata',
                'sys_file',
                'f',
                $queryBuilder->expr()->eq(
                    'sys_file_metadata.file',
                    $queryBuilder->quoteIdentifier('f.uid')
                )
            );

        if ($typo3FileId !== null) {
            $io->writeln('Searching for file with TYPO3 file UID: ' . $typo3FileId);
            $query->where(
                $queryBuilder->expr()->eq('sys_file_metadata.file', $queryBuilder->createNamedParameter((int)$typo3FileId, Connection::PARAM_INT))
            );
        } elseif ($pixxioId !== null) {
            $io->writeln('Searching for file with pixx.io ID: ' . $pixxioId);
            $query->where(
                $queryBuilder->expr()->eq('sys_file_metadata.pixxio_file_id', $queryBuilder->createNamedParameter((int)$pixxioId, Connection::PARAM_INT))
            );
        } else {
            $io->error('Either TYPO3 file UID or pixx.io ID must be provided');
            return false;
        }

        $files = $query->executeQuery()->fetchAllAssociative();

        if (empty($files)) {
            $io->error('No file found with the provided ID');
            return false;
        }

        if (count($files) > 1) {
            $io->warning('Multiple files found with the provided ID. Syncing all of them.');
        }

        $io->writeln('Found ' . count($files) . ' file(s) in database');

        // Check if files have pixx.io IDs
        $filesWithoutPixxioId = array_filter($files, function ($file) {
            return empty($file['pixxio_file_id']) || $file['pixxio_file_id'] == 0;
        });

        if (!empty($filesWithoutPixxioId)) {
            $io->error('The following files do not have a pixx.io ID and cannot be synced:');
            foreach ($filesWithoutPixxioId as $file) {
                $io->writeln('  - File UID: ' . $file['file'] . ', Identifier: ' . $file['identifier']);
            }
            return false;
        }

        $configurationGroups = $this->groupFilesBySyncConfiguration($files);
        $io->writeln('Sync groups by site/configuration: ' . count($configurationGroups));

        return $this->syncConfigurationGroups($configurationGroups, $io);
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private function groupFilesBySyncConfiguration(array $files): array
    {
        $groups = [];
        foreach ($files as $file) {
            $siteIdentifier = (string)($file['pixxio_site_identifier'] ?? '');

            // Fallback for old files without site_identifier: always use global configuration
            // This ensures backward compatibility - old files imported before the site_identifier
            // feature was added will continue to use the global extension config.
            if ($siteIdentifier === '') {
                $configuration = ConfigurationUtility::getExtensionConfiguration();
                $groupKey = 'legacy_global';
                $label = 'global (legacy files)';
                $actualSiteIdentifier = '';
            } else {
                $configuration = ConfigurationUtility::getConfigurationForSiteIdentifier($siteIdentifier);
                $groupKey = 'site_' . $siteIdentifier;
                $label = $siteIdentifier;
                $actualSiteIdentifier = $siteIdentifier;
            }

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'configuration' => $configuration,
                    'files' => [],
                    'label' => $label,
                    'site_identifier' => $actualSiteIdentifier,
                ];
            }

            $groups[$groupKey]['files'][] = $file;
        }

        return array_values($groups);
    }

    /**
     * Sync every configuration group.
     *
     * A failing group (e.g. a site whose credentials are missing) must not abort the whole
     * run - the remaining groups are still synced and the command reports a failure at the end.
     *
     * @param array<int, array<string, mixed>> $configurationGroups
     * @return bool False if at least one group failed
     */
    protected function syncConfigurationGroups(array $configurationGroups, mixed $io): bool
    {
        $success = true;

        foreach ($configurationGroups as $group) {
            try {
                $this->syncGroup(
                    $group['files'],
                    $group['configuration'],
                    $group['label'],
                    $group['site_identifier'],
                    $io
                );
            } catch (\Throwable $error) {
                $success = false;
                $io->error(
                    'Sync group "' . $group['label'] . '" failed and was skipped: ' . $error->getMessage()
                );
                // The console output is usually lost in scheduler runs, so keep the full exception in the log
                $this->logger?->error('pixx.io sync group failed and was skipped', [
                    'group' => $group['label'],
                    'site_identifier' => $group['site_identifier'],
                    'exception' => $error,
                ]);
            }
        }

        return $success;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<string, mixed> $configuration
     */
    protected function syncGroup(array $files, array $configuration, string $groupLabel, string $siteIdentifier, mixed $io): void
    {
        $this->extensionConfiguration = $configuration;
        $this->siteIdentifier = $siteIdentifier;
        $metadata = GeneralUtility::makeInstance(MetaDataRepository::class);

        $io->writeln('');
        $io->writeln('Sync group: ' . $groupLabel . ' (' . count($files) . ' files)');

        $fileIds = array_map(function ($file) {
            return $file['pixxio_file_id'];
        }, $files);

        if (empty($fileIds)) {
            $io->writeln('No pixx.io files found in group');
            return;
        }

        $io->writeln('Authenticate to pixx.io');
        $this->accessToken = $this->pixxioAuth();
        $io->writeln('Authenticated');

        $io->writeln('Check existence and version of ' . count($fileIds) . ' files on pixx.io');
        $io->writeln('');

        // Display files as table
        $tableRows = [];
        foreach ($files as $file) {
            $tableRows[] = [
                $file['uid'],
                $file['pixxio_file_id'],
                $file['identifier']
            ];
        }

        $table = new Table($io);
        $table
            ->setHeaders(['TYPO3 UID', 'pixx.io ID', 'Identifier'])
            ->setRows($tableRows);
        $table->render();

        $io->writeln('');

        $pixxioDiff = $this->pixxioCheckExistence($fileIds);

        $pixxioIdsToDelete = array_map(function ($ids) {
            return $ids['oldId'];
        }, array_filter($pixxioDiff, function ($diff) {
            return !$diff['newId'];
        }));

        $pixxioIdsToUpdate = array_map(function ($ids) {
            return $ids['oldId'];
        }, array_filter($pixxioDiff, function ($diff) {
            return $diff['newId'] !== null && $diff['newId'] !== $diff['oldId'];
        }));

        // do the sync
        //check if file exists and update their versions
        // delete files that aren't existing in pixx.io
        $io->writeln('Files to delete: ' . count($pixxioIdsToDelete));
        $io->writeln('Files with a new version: ' . count($pixxioIdsToUpdate));

        foreach ($files as $index => $file) {
            // delete files
            if (in_array($file['pixxio_file_id'], $pixxioIdsToDelete, true)) {
                if ($this->extensionConfiguration['delete']) {
                    $io->writeln('File deleted: ' . $file['identifier']);
                    if (!empty($file['tx_pixxioextension_licensereleases'])) {
                        $licenseUids = GeneralUtility::intExplode(',', (string)$file['tx_pixxioextension_licensereleases'], true);
                        $this->licenseReleaseRepository->deleteByUids($licenseUids);
                    }

                    $storage = $this->getStorage();
                    try {
                        $fileObject = $storage->getFileByIdentifier($file['identifier']);
                        $storage->deleteFile($fileObject);
                        $io->writeln('Removed physical file from storage: ' . $file['identifier']);
                    } catch (\Throwable $exception) {
                        $io->writeln(
                            'Physical file missing or not deletable, removing database records only: ' .
                                $file['identifier'] . ' (' . $exception->getMessage() . ')'
                        );
                    }

                    $this->deleteTypo3FileRecords((int)$file['uid']);
                    unset($files[$index]);
                    foreach ($fileIds as $key => $id) {
                        if ($id === $file['pixxio_file_id']) {
                            unset($fileIds[$key]);
                            break;
                        }
                    }
                    $fileIds = array_values($fileIds);
                } else {
                    $io->writeln('File which should be deleted, but extension configuration is set to not delete files: ' . $file['pixxio_file_id']);
                }
            }

            // update to new version
            if (in_array($file['pixxio_file_id'], $pixxioIdsToUpdate, true)) {
                if ($this->extensionConfiguration['update']) {
                    $newId = 0;
                    foreach ($pixxioDiff as $diff) {
                        if ($diff['oldId'] === $file['pixxio_file_id']) {
                            $newId = $diff['newId'];
                            break;
                        }
                    }
                    if ($newId) {
                        $pixxioFile = $this->pixxioFile((string)$newId);
                        if ($pixxioFile === false) {
                            $io->writeln('Failed to fetch pixx.io file data for ID: ' . $newId);
                            continue;
                        }
                        $isDirectLinkSyncFile = filter_var(($this->extensionConfiguration['use_cdn_links'] ?? false), FILTER_VALIDATE_BOOLEAN)
                            && (bool)($file['pixxio_is_direct_link'] ?? 0);
                        $absFileIdentifier = $this->saveFile($file['name'], $pixxioFile->originalFileURL, $isDirectLinkSyncFile);

                        try {
                            $storage = $this->getStorage();
                            $storage->replaceFile($storage->getFileByIdentifier($file['identifier']), $absFileIdentifier);
                        } finally {
                            // Always clean up the temp file after FAL has processed it
                            if ($absFileIdentifier && file_exists($absFileIdentifier)) {
                                @unlink($absFileIdentifier);
                            }
                        }

                        $io->writeln('File updated: ' . $file['identifier']);
                        foreach ($fileIds as $key => $id) {
                            if ($id === $file['pixxio_file_id']) {
                                $fileIds[$key] = $newId;
                                break;
                            }
                        }

                        $files[$index]['pixxio_file_id'] = $newId;
                    }
                } else {
                    $io->writeln('File which should be updated, but extension configuration is set to not update files: ' . $file['pixxio_file_id']);
                }
            }
        }

        if ($this->extensionConfiguration['update_metadata']) {
            $files = array_values($files);

            $fileIdsWithoutDeletedFiles = array_values(array_filter($fileIds, function ($id) use ($pixxioIdsToDelete) {
                return !in_array($id, $pixxioIdsToDelete, true);
            }));

            $io->writeln('Start to sync metadata: ' . join(', ', $fileIdsWithoutDeletedFiles));
            $pixxioFiles = $this->pixxioFiles($fileIdsWithoutDeletedFiles);

            foreach ($files as $file) {
                // set meta data
                $pixxioFile = array_values(array_filter($pixxioFiles, function ($pFile) use ($file) {
                    return $pFile->id === $file['pixxio_file_id'];
                }));

                if (empty($pixxioFile)) {
                    // File no longer exists in pixx.io (should be deleted, but delete=false)
                    // Timestamp will be updated below to prevent sync from getting stuck
                    continue;
                }

                $pixxioFile = $pixxioFile[0];

                $additionalFields = array(
                    'title' => $pixxioFile->subject,
                    'description' => $pixxioFile->description,
                    'alternative' => $this->getMetadataField($pixxioFile, $this->extensionConfiguration['alt_text'] ?: 'Alt Text (Accessibility)'),
                    'pixxio_file_id' => $pixxioFile->id,
                    'pixxio_site_identifier' => $this->siteIdentifier,
                );

                if ($this->hasExt('filemetadata')) {
                    $additionalFields = array_merge($additionalFields, $this->getMetadataWithFilemetadataExt($pixxioFile));
                }

                $additionalFields['tx_pixxioextension_licensereleases'] = $this->licenseReleasesSync($pixxioFile, $file);

                $customMetadata = $this->getAdditionalCustomMetadata($pixxioFile);
                $additionalFields['pixxio_custom_metadata'] = $this->encodeCustomMetadata($customMetadata);
                if ($customMetadata !== []) {
                    $io->writeln('  - Custom metadata fields: ' . implode(', ', array_keys($customMetadata)));
                }

                $additionalFields = $this->dispatchBeforeMetaDataPersistEvent(
                    $additionalFields,
                    $pixxioFile,
                    (int)$file['uid'],
                    MetaDataPersistContext::Sync
                );

                $io->writeln('Update metadata for ' . $pixxioFile->id);
                $metadata->update($file['uid'], $additionalFields);
            }
        }

        // Update timestamps for ALL processed files to enable pagination
        // This must run regardless of update_metadata setting to prevent sync from getting stuck
        // on files that were skipped (delete=false, update=false, or no longer exist in pixx.io)
        $files = array_values($files);
        $currentTimestamp = time();

        foreach ($files as $file) {
            $metadata->update($file['uid'], [
                'pixxio_last_sync_stamp' => $currentTimestamp
            ]);
        }

        if (!empty($files)) {
            $io->writeln('Updated sync timestamps for ' . count($files) . ' processed files');
        }
    }

    private function deleteTypo3FileRecords(int $fileUid): void
    {
        $referenceQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('sys_file_reference');
        $referenceQueryBuilder
            ->delete('sys_file_reference')
            ->where(
                $referenceQueryBuilder->expr()->eq(
                    'uid_local',
                    $referenceQueryBuilder->createNamedParameter($fileUid, Connection::PARAM_INT)
                )
            )
            ->executeStatement();

        $metadataQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('sys_file_metadata');
        $metadataQueryBuilder
            ->delete('sys_file_metadata')
            ->where(
                $metadataQueryBuilder->expr()->eq(
                    'file',
                    $metadataQueryBuilder->createNamedParameter($fileUid, Connection::PARAM_INT)
                )
            )
            ->executeStatement();

        $fileQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('sys_file');
        $fileQueryBuilder
            ->delete('sys_file')
            ->where(
                $fileQueryBuilder->expr()->eq(
                    'uid',
                    $fileQueryBuilder->createNamedParameter($fileUid, Connection::PARAM_INT)
                )
            )
            ->executeStatement();
    }

    /**
     * @param array<string, mixed> $file
     */
    protected function licenseReleasesSync(object $pixxioFile, array $file): string
    {
        $allExistingUids = [];
        $existingByPixxioId = [];
        if (!empty($file['tx_pixxioextension_licensereleases'])) {
            $allExistingUids = GeneralUtility::intExplode(',', (string)$file['tx_pixxioextension_licensereleases'], true);
            if (!empty($allExistingUids)) {
                $existingByPixxioId = $this->licenseReleaseRepository->findByUidsIndexedByPixxioId($allExistingUids);
            }
        }

        if (empty($pixxioFile->licenseReleases)) {
            if (!empty($allExistingUids)) {
                $this->licenseReleaseRepository->deleteByUids($allExistingUids);
            }
            return '';
        }

        $syncedObjects = [];
        foreach ($pixxioFile->licenseReleases as $pixxioRelease) {
            $pixxioId = isset($pixxioRelease->licenseRelease->id) ? (string)$pixxioRelease->licenseRelease->id : '';

            if ($pixxioId !== '' && isset($existingByPixxioId[$pixxioId])) {
                $obj = $this->hydrateFromPixxio($pixxioRelease, $existingByPixxioId[$pixxioId]);
                $this->licenseReleaseRepository->update($obj);
            } else {
                $obj = $this->hydrateFromPixxio($pixxioRelease);
                $this->licenseReleaseRepository->add($obj);
            }
            $syncedObjects[] = $obj;
        }

        $this->persistenceManager->persistAll();

        $licenseReleaseUids = array_map(fn(LicenseRelease $obj) => $obj->getUid(), $syncedObjects);

        $uidsToDelete = array_values(array_diff($allExistingUids, $licenseReleaseUids));
        if (!empty($uidsToDelete)) {
            $this->licenseReleaseRepository->deleteByUids($uidsToDelete);
        }

        return implode(',', $licenseReleaseUids);
    }

    private function hydrateFromPixxio(object $pixxioRelease, ?LicenseRelease $obj = null): LicenseRelease
    {
        $obj ??= new LicenseRelease();

        if (isset($pixxioRelease->licenseRelease)) {
            if (isset($pixxioRelease->licenseRelease->id)) {
                $obj->setPixxioId((string)$pixxioRelease->licenseRelease->id);
            }
            if (isset($pixxioRelease->licenseRelease->license->provider)) {
                $obj->setLicenseProvider($pixxioRelease->licenseRelease->license->provider);
            }
            if (isset($pixxioRelease->licenseRelease->name)) {
                $obj->setName($pixxioRelease->licenseRelease->name);
            }
            if (isset($pixxioRelease->licenseRelease->showWarningMessage)) {
                $obj->setShowWarningMessage((bool)$pixxioRelease->licenseRelease->showWarningMessage);
            }
            if (isset($pixxioRelease->licenseRelease->warningMessage)) {
                $obj->setWarningMessage($pixxioRelease->licenseRelease->warningMessage);
            }
        }

        if (isset($pixxioRelease->expires)) {
            $obj->setExpires($pixxioRelease->expires);
        }

        return $obj;
    }

    /**
     * @return array<string, mixed>
     */
    private function getMetadataWithFilemetadataExt(object $pixxioFile): array
    {
        $temp = [];

        foreach (array_keys($this->metadataMapping) as $key) {
            foreach (array_values((array)$pixxioFile->metadataFields) as $metadataField) {

                if ($metadataField->name === $this->metadataMapping[$key]) {
                    if (is_array($metadataField->value)) {
                        // Normalize array values (objects/scalars) before joining
                        $normalizedValues = array_map(function ($item) {
                            if (is_object($item) && $item instanceof \stdClass && isset($item->name)) {
                                return $item->name;
                            }
                            // Fallback: return the item itself if it's already a scalar value
                            return is_scalar($item) ? (string)$item : '';
                        }, $metadataField->value);
                        $temp[$key] = join(', ', $normalizedValues);
                    } elseif (is_object($metadataField->value) && $metadataField->value instanceof \stdClass) {
                        // Handle single stdClass object (e.g., dropdown values with id and name)
                        $temp[$key] = $metadataField->value->name ?? '';
                    } else {
                        $temp[$key] = $metadataField->value ?: '';
                    }

                    break;
                }
            }
        }

        $temp['unit'] = 'px';

        if (isset($pixxioFile->keywords)) {
            $temp['keywords'] = join(', ', $pixxioFile->keywords);
        }

        if (isset($pixxioFile->location->latitude) && isset($pixxioFile->location->longitude)) {
            $temp['latitude'] = $pixxioFile->location->latitude;
            $temp['longitude'] = $pixxioFile->location->longitude;
        }

        if (isset($pixxioFile->createDate)) {
            $temp['content_creation_date'] = strtotime($pixxioFile->createDate);
        }

        if (isset($pixxioFile->modifyDate)) {
            $temp['content_modification_date'] = strtotime($pixxioFile->modifyDate);
        }

        if (isset($pixxioFile->colorspace)) {
            $temp['color_space'] = $pixxioFile->colorspace;
        }

        if (isset($pixxioFile->creator)) {
            $temp['creator'] = $pixxioFile->creator;
        }

        if (isset($pixxioFile->subject)) {
            $temp['download_name'] = $pixxioFile->subject;
        }

        if (isset($pixxioFile->rating)) {
            $temp['ranking'] = $pixxioFile->rating;
        }

        if (isset($pixxioFile->description)) {
            $temp['caption'] = $pixxioFile->description;
        }

        return $temp;
    }

    private function getStorage(): ResourceStorage
    {
        $storageUid = (int)$this->extensionConfiguration['filestorage_id'];
        if (!($storageUid > 0)) {
            $storageUid = 1;
        }

        $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
        $storage = $storageRepository->findByUid($storageUid);
        if ($storage === null) {
            $this->throwError('Storage with UID ' . $storageUid . ' not found.', 14);
        }
        return $storage;
    }

    private function saveFile(string $filename, string $url, bool $isDirectLink = false): string
    {
        // Use unique temp file to avoid collision with concurrent requests
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $tmpFile = tempnam(sys_get_temp_dir(), 'pixxio_');

        if ($tmpFile === false) {
            $this->throwError(
                'Failed to create temporary file for "' . $filename . '"',
                12
            );
        }

        // Rename temp file to include extension if needed
        $absTmpFileIdentifier = $tmpFile;
        if ($extension) {
            $tmpFileWithExt = $tmpFile . '.' . $extension;
            if (!rename($tmpFile, $tmpFileWithExt)) {
                @unlink($tmpFile); // Clean up original temp file
                $this->throwError(
                    'Failed to rename temporary file for "' . $filename . '"',
                    13
                );
            }
            $absTmpFileIdentifier = $tmpFileWithExt;
        }

        // Check for executable extensions before attempting to save
        if ($this->isExecutableExtension($filename)) {
            @unlink($absTmpFileIdentifier); // Clean up temp file
            $this->throwError(
                'Wrong upload file extension. It is not allowed to use php,js,exe,doc,xls,sh: "' . $filename,
                5
            );
        }

        try {
            $options = [
                'sink' => $absTmpFileIdentifier,
                'timeout' => 300,
                'allow_redirects' => true
            ];

            // Apply proxy settings from extension configuration
            $this->getProxySettings($options);

            $response = $this->requestFactory->request($url, 'GET', $options);

            if ($response->getStatusCode() !== 200) {
                @unlink($absTmpFileIdentifier); // Clean up temp file on failure
                $this->throwError(
                    'Failed to download file from URL: "' . $url . '". HTTP Status: ' . $response->getStatusCode(),
                    8
                );
            }

            // Direct link imports are backend preview assets and should stay lightweight.
            if ($isDirectLink) {
                $this->resizeImageToMaxWidth($absTmpFileIdentifier, 250);
            }

            return $absTmpFileIdentifier;
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            @unlink($absTmpFileIdentifier); // Clean up temp file on failure
            $statusCode = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 'unknown';
            $this->throwError(
                'Failed to download file from "' . $url . '". HTTP Status: ' . $statusCode . '. Error: ' . $e->getMessage(),
                7
            );
        } catch (\Exception $e) {
            @unlink($absTmpFileIdentifier); // Clean up temp file on failure
            $this->throwError(
                'Failed to save file "' . $filename . '". Error: ' . $e->getMessage(),
                11
            );
        }
    }

    private function resizeImageToMaxWidth(string $filePath, int $maxWidth): void
    {
        if (!extension_loaded('gd') || !file_exists($filePath)) {
            return;
        }

        $imageSize = @getimagesize($filePath);
        if (!is_array($imageSize)) {
            return;
        }

        [$width, $height, $type] = $imageSize;
        if (!$width || !$height || $width <= $maxWidth) {
            return;
        }

        $newHeight = (int)round($maxWidth * ($height / $width));

        $src = match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($filePath),
            IMAGETYPE_PNG  => imagecreatefrompng($filePath),
            IMAGETYPE_GIF  => imagecreatefromgif($filePath),
            default        => false,
        };

        if (!$src) {
            return;
        }

        $dst = imagecreatetruecolor($maxWidth, $newHeight);

        if ($dst === false) {
            return;
        }

        if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
            imagecolortransparent($dst, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $maxWidth, $newHeight, $width, $height);

        match ($type) {
            IMAGETYPE_JPEG => imagejpeg($dst, $filePath, 85),
            IMAGETYPE_PNG  => imagepng($dst, $filePath),
            IMAGETYPE_GIF  => imagegif($dst, $filePath),
            default        => null,
        };
    }

    /**
     * Scheme and host of the mediaspace a file comes from. The direct link is not used,
     * because it is a CDN URL and not the mediaspace.
     */
    private function getMediaspaceUrl(object $file): string
    {
        $parsedUrl = parse_url((string)($file->mediaspaceURL ?? $file->downloadURL ?? ''));
        if (is_array($parsedUrl) && isset($parsedUrl['scheme'], $parsedUrl['host'])) {
            return $parsedUrl['scheme'] . '://' . $parsedUrl['host'];
        }

        return '';
    }

    private function getDownloadFormat(object $file, bool $hasUsableDirectLink): string
    {
        if (isset($file->downloadFormat)) {
            return (string)$file->downloadFormat;
        }
        if ($hasUsableDirectLink && isset($file->directLinkFormat)) {
            return (string)$file->directLinkFormat;
        }

        return '';
    }

    /**
     * Find a file in the configured storage that was already imported from the same pixx.io asset
     * in the same format. A new version of an asset has a new pixx.io ID and is therefore imported again.
     *
     * Files without a site identifier (imported before site-specific settings existed) are reused as well.
     */
    protected function findImportedFileUid(
        object $file,
        string $mediaspaceUrl,
        string $downloadFormat,
        string $directLink
    ): ?int {
        $pixxioId = (int)($file->id ?? 0);
        if ($pixxioId <= 0) {
            return null;
        }

        foreach ($this->fetchImportedFiles($pixxioId) as $row) {
            if ((string)$row['pixxio_direct_link'] !== $directLink) {
                continue;
            }
            if (!in_array((string)$row['pixxio_site_identifier'], ['', $this->siteIdentifier], true)) {
                continue;
            }
            // The CDN link already identifies mediaspace, asset and format
            if ($directLink === '' && (
                $mediaspaceUrl === ''
                || (string)$row['pixxio_mediaspace'] !== $mediaspaceUrl
                || !$this->isSameRendition($file, $downloadFormat, $row)
            )) {
                continue;
            }
            if ($this->isFileUsable((int)$row['file'])) {
                return (int)$row['file'];
            }
        }

        return null;
    }

    /**
     * "original" and "preview" are unambiguous. For all other downloads pixx.io only reports the file
     * extension, also for custom download formats with their own size or crop. So custom formats are
     * never reused, and converted files only if they have the expected dimensions.
     *
     * @param array<string, mixed> $row
     */
    private function isSameRendition(object $file, string $downloadFormat, array $row): bool
    {
        if ($downloadFormat === '' || !empty($file->downloadFormatID)) {
            return false;
        }
        if ((string)$row['pixxio_downloadformat'] !== $downloadFormat) {
            return false;
        }
        if (in_array($downloadFormat, ['original', 'preview'], true)) {
            return true;
        }

        $expected = [(int)($file->downloadWidth ?? 0), (int)($file->downloadHeight ?? 0)];
        $actual = [(int)$row['width'], (int)$row['height']];
        // Ignore the orientation, it can differ for photos rotated via EXIF
        sort($expected);
        sort($actual);

        return $expected[0] > 0 && $expected === $actual;
    }

    /**
     * Files in the configured storage with the given pixx.io ID, oldest first
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchImportedFiles(int $pixxioId): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file_metadata');
        $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(RootLevelRestriction::class));

        $query = $queryBuilder
            ->select('m.file', 'm.width', 'm.height', 'm.pixxio_mediaspace', 'm.pixxio_downloadformat', 'm.pixxio_direct_link', 'm.pixxio_site_identifier')
            ->from('sys_file_metadata', 'm')
            ->join('m', 'sys_file', 'f', $queryBuilder->expr()->eq('m.file', $queryBuilder->quoteIdentifier('f.uid')))
            ->where(
                $queryBuilder->expr()->eq('m.pixxio_file_id', $queryBuilder->createNamedParameter($pixxioId, Connection::PARAM_INT)),
                $queryBuilder->expr()->in('m.sys_language_uid', [0, -1]),
                $queryBuilder->expr()->eq('f.missing', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('f.storage', $queryBuilder->createNamedParameter((int)$this->getStorage()->getUid(), Connection::PARAM_INT))
            )
            ->orderBy('f.uid', 'ASC');

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * The file must still exist in the storage and be readable for the current backend user
     */
    protected function isFileUsable(int $fileUid): bool
    {
        try {
            $file = GeneralUtility::makeInstance(ResourceFactory::class)->getFileObject($fileUid);

            return $file->exists() && $file->checkActionPermission('read');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * @param array<int, object> $files
     * @return array<int, int>
     */
    private function pullFiles(array $files): array
    {
        $importedFiles = [];
        $useDirectLinks = filter_var(
            $this->extensionConfiguration['use_cdn_links'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) === true;

        foreach ($files as $key => $file) {
            $hasUsableDirectLink = $useDirectLinks && isset($file->directLink) && $file->directLink !== '';
            $mediaspaceUrl = $this->getMediaspaceUrl($file);
            $downloadFormat = $this->getDownloadFormat($file, $hasUsableDirectLink);

            // Reuse the file if the same asset has already been imported, instead of creating a copy
            $existingFileUid = $this->findImportedFileUid(
                $file,
                $mediaspaceUrl,
                $downloadFormat,
                $hasUsableDirectLink ? (string)$file->directLink : ''
            );
            if ($existingFileUid !== null) {
                $importedFiles[] = $existingFileUid;
                continue;
            }

            // set upload filename and upload folder
            $originalFilename = $this->getNonUtf8Filename($file->fileName ?: '');
            $filename = $this->generateUniqueFilename($originalFilename);
            $targetIdentifier = rtrim((string)($this->extensionConfiguration['subfolder'] ?? ''), '/') . '/' . $filename;

            $absTmpFileIdentifier = null;
            if ($hasUsableDirectLink) {
                try {
                    $absTmpFileIdentifier = $this->saveFile($filename, $file->directLink, true);
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException(
                        'Copying file "' . $filename . '" failed. Target identifier: "' . $targetIdentifier . '". Original error: ' . $e->getMessage(),
                        (int)$e->getCode(),
                        $e
                    );
                }
            } elseif (isset($file->downloadURL)) {
                try {
                    $absTmpFileIdentifier = $this->saveFile($filename, $file->downloadURL);
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException(
                        'Copying file "' . $filename . '" failed. Target identifier: "' . $targetIdentifier . '". Original error: ' . $e->getMessage(),
                        (int)$e->getCode(),
                        $e
                    );
                }
            } else {
                $this->throwError('No usable download URL for file "' . $filename . '". Target identifier: "' . $targetIdentifier . '".', 11);
            }

            // Import file to FAL and ensure temp file cleanup
            try {
                // Use 'rename' instead of 'replace' to avoid overwriting files in concurrent imports
                // If the filename still conflicts (race condition), FAL will automatically add a suffix
                $importedFile = $this->getStorage()->addFile(
                    $absTmpFileIdentifier,
                    $this->uploadFolder(),
                    $filename,
                    DuplicationBehavior::RENAME
                );
            } finally {
                // Always clean up the temp file after FAL has processed it
                if ($absTmpFileIdentifier && file_exists($absTmpFileIdentifier)) {
                    @unlink($absTmpFileIdentifier);
                }
            }

            // import file to FAL
            $importedFileUid = $importedFile->getUid();
            $importedFiles[] = $importedFileUid;

            $licenseReleaseUids = [];
            if (isset($file->licenseReleases)) {
                $newObjects = [];
                foreach ($file->licenseReleases as $pixxioRelease) {
                    $obj = $this->hydrateFromPixxio($pixxioRelease);
                    $this->licenseReleaseRepository->add($obj);
                    $newObjects[] = $obj;
                }
                if (!empty($newObjects)) {
                    $this->persistenceManager->persistAll();
                    $licenseReleaseUids = array_map(fn(LicenseRelease $obj) => $obj->getUid(), $newObjects);
                }
            }

            // set meta data
            $additionalFields = [
                'title' => $file->subject,
                'description' => $file->description,
                'pixxio_file_id' => $file->id,
                'pixxio_mediaspace' => $mediaspaceUrl,
                'pixxio_site_identifier' => $this->siteIdentifier,
                'pixxio_last_sync_stamp' => time(),
                'pixxio_downloadformat' => $downloadFormat,
                'pixxio_is_direct_link' => $hasUsableDirectLink ? 1 : 0,
                'pixxio_direct_link' => $hasUsableDirectLink ? $file->directLink : '',
                'tx_pixxioextension_licensereleases' => implode(',', $licenseReleaseUids),
            ];

            if (isset($this->extensionConfiguration['alt_text']) && isset($file->metadata->{$this->extensionConfiguration['alt_text']})) {
                $additionalFields['alternative'] = $file->metadata->{$this->extensionConfiguration['alt_text']};
            }

            if ($this->hasExt('filemetadata')) {
                $additionalFields = array_merge($additionalFields, $this->getMetadataWithFilemetadataExt($file));
            }

            $additionalFields['pixxio_custom_metadata'] = $this->encodeCustomMetadata($this->getAdditionalCustomMetadata($file));

            $additionalFields = $this->dispatchBeforeMetaDataPersistEvent(
                $additionalFields,
                $file,
                (int)$importedFileUid,
                MetaDataPersistContext::Import
            );

            $metaDataRepository = GeneralUtility::makeInstance(MetaDataRepository::class);
            $metaDataRepository->update($importedFileUid, $additionalFields);
        }
        return $importedFiles;
    }

    protected function isExecutableExtension(string $filename): bool
    {
        $notSupportedImages = [
            'php',
            'js',
            'cgi',
            'exe',
            'doc',
            'xls',
            'sh'
        ];
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        if (in_array($ext, $notSupportedImages)) {
            return true;
        } else {
            return false;
        }
    }

    protected function getNonUtf8Filename(string $filename): string
    {
        $filename = mb_strtolower((string) $filename, 'UTF-8');
        $filename = str_replace(
            ['ä', 'ö', 'ü', 'ß', ' - ', ' + ', '_', ' / ', '/'],
            ['ae', 'oe', 'ue', 'ss', '-', '-', '-', '-', '-'],
            $filename
        );
        $filename = str_replace(' ', '-', $filename);
        $filename = preg_replace('/[^a-z0-9\._-]/isU', '', $filename);
        $filename = trim((string) $filename);
        return $filename;
    }

    /**
     * Generate a unique filename by appending a suffix if the original filename already exists
     */
    protected function generateUniqueFilename(string $filename): string
    {
        $uploadFolder = $this->uploadFolder();
        $originalFilename = $filename;
        $counter = 1;

        // Keep checking and incrementing until we find a unique filename
        while ($uploadFolder->hasFile($filename)) {
            $pathInfo = pathinfo($originalFilename);
            $basename = $pathInfo['filename'];
            $extension = isset($pathInfo['extension']) ? '.' . $pathInfo['extension'] : '';
            $filename = $basename . '_' . $counter . $extension;
            $counter++;
        }

        return $filename;
    }
}
