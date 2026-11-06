<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Utility;

use TYPO3\CMS\Backend\Utility\BackendUtility;

/**
 * Resolves the raw pid TYPO3 puts into databaseRow['pid'] to a real page id.
 *
 * When a new record is created relative to an existing one ("insert after this record"),
 * TYPO3 does not hand over the page id but the negative uid of that neighbour record
 * (see \TYPO3\CMS\Backend\Form\FormDataProvider\DatabaseRowInitializeNew::setPid():
 * "Set pid to vanillaUid. This can be a negative value if the record is added relative
 * to another record.").
 *
 * Example: creating a content element below an existing one results in uid_pid=-817,
 * which means "after tt_content record 817" and not "on page 817".
 *
 * Everything that derives a site from the page id has to resolve that value first,
 * otherwise neither the site settings nor the site identifier can be determined.
 */
class PageIdUtility
{
    /**
     * @param int $pageId Raw pid; may be negative (= -uid of the neighbour record)
     * @param string $tableName Table the pid belongs to
     * @return int Real page id, 0 if it cannot be resolved
     */
    public static function resolvePageId(int $pageId, string $tableName): int
    {
        if ($pageId >= 0) {
            return $pageId;
        }

        if ($tableName === '' || !isset($GLOBALS['TCA'][$tableName])) {
            return 0;
        }

        return static::fetchPageIdOfNeighbourRecord($tableName, abs($pageId));
    }

    /**
     * @param array<string, mixed> $databaseRow
     * @return array<string, mixed> Same row with a resolved, non-negative pid
     */
    public static function resolveDatabaseRowPageId(array $databaseRow, string $tableName): array
    {
        $databaseRow['pid'] = static::resolvePageId((int)($databaseRow['pid'] ?? 0), $tableName);

        return $databaseRow;
    }

    protected static function fetchPageIdOfNeighbourRecord(string $tableName, int $uid): int
    {
        $neighbourRecord = BackendUtility::getRecord($tableName, $uid, 'pid');

        return is_array($neighbourRecord) ? (int)($neighbourRecord['pid'] ?? 0) : 0;
    }
}
