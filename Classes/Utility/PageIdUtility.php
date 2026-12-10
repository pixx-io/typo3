<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Utility;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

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

        // PHP_INT_MIN has no positive int counterpart; no real record uid is that large anyway
        if ($pageId === PHP_INT_MIN || $tableName === '' || !isset($GLOBALS['TCA'][$tableName])) {
            return 0;
        }

        return static::fetchPageIdOfNeighbourRecord($tableName, -$pageId);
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

        if (!is_array($neighbourRecord)) {
            // E.g. the neighbour was deleted after the form was opened. The global configuration
            // is used then, which is easy to miss - so leave a trace in the log.
            GeneralUtility::makeInstance(LogManager::class)->getLogger(static::class)->warning(
                'pixx.io: could not resolve the page id of a new record, the global configuration is used',
                ['table' => $tableName, 'neighbourUid' => $uid]
            );
            return 0;
        }

        return (int)($neighbourRecord['pid'] ?? 0);
    }
}
