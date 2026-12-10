<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Event;

/**
 * Dispatched after the extension has assembled the metadata fields for a
 * pixx.io file (e.g. title, description, alternative text, custom metadata)
 * and before they are written to the sys_file_metadata record.
 *
 * Listeners can adjust, add or remove fields via getAdditionalFields() and
 * setAdditionalFields(). The fields the extension needs for its own operation
 * (see FilesController::PROTECTED_METADATA_FIELDS) are restored after the
 * event, so changes to them have no effect.
 */
final class BeforeMetaDataPersistEvent
{
    /**
     * @param array<string, mixed> $additionalFields
     * @param \stdClass $pixxioFile the file object as returned by the pixx.io API
     * @param int $fileUid uid of the sys_file record the metadata belongs to
     */
    public function __construct(
        private array $additionalFields,
        private readonly \stdClass $pixxioFile,
        private readonly int $fileUid,
        private readonly MetaDataPersistContext $context,
    ) {
    }

    /**
     * The file object as returned by the pixx.io API, including its metadata.
     */
    public function getPixxioFile(): \stdClass
    {
        return $this->pixxioFile;
    }

    /**
     * Uid of the sys_file record the metadata belongs to.
     */
    public function getFileUid(): int
    {
        return $this->fileUid;
    }

    /**
     * Whether the file is imported for the first time or updated by the sync.
     */
    public function getContext(): MetaDataPersistContext
    {
        return $this->context;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdditionalFields(): array
    {
        return $this->additionalFields;
    }

    /**
     * @param array<string, mixed> $additionalFields
     */
    public function setAdditionalFields(array $additionalFields): void
    {
        $this->additionalFields = $additionalFields;
    }
}
