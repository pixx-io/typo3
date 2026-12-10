<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\ViewHelpers;

use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Returns the additional pixx.io metadata fields (`additional_metadata_fields`) of a file as an array.
 *
 * Usage:
 *
 *   <f:variable name="customMeta" value="{pixxio:customMetadata(file: file)}" />
 *   {customMeta.ProjectName}
 *
 *   {pixxio:customMetadata(file: file, field: 'ProjectName')}
 *
 *   {file.properties.pixxio_custom_metadata -> pixxio:customMetadata()}
 */
final class CustomMetadataViewHelper extends AbstractViewHelper
{
    /**
     * String results (single fields) are HTML-escaped; arrays are passed through untouched by Fluid.
     */
    protected $escapeOutput = true;

    /**
     * The JSON input must not be HTML-escaped, otherwise it can't be decoded.
     */
    protected $escapeChildren = false;

    public function initializeArguments(): void
    {
        $this->registerArgument('file', FileInterface::class, 'File or file reference imported from pixx.io');
        $this->registerArgument('value', 'string', 'Raw JSON value of pixxio_custom_metadata (alternative to "file")');
        $this->registerArgument('field', 'string', 'Return only the value of this metadata field');
    }

    public function getContentArgumentName(): string
    {
        return 'value';
    }

    public function render(): mixed
    {
        $file = $this->arguments['file'] ?? null;
        if ($file instanceof FileInterface) {
            $json = $file->hasProperty('pixxio_custom_metadata') ? $file->getProperty('pixxio_custom_metadata') : '';
        } else {
            $json = $this->renderChildren();
        }

        $metadata = self::decode(is_string($json) ? $json : '');

        $field = $this->arguments['field'] ?? null;
        if (is_string($field) && $field !== '') {
            return $metadata[$field] ?? null;
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
