<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\Test;
use Pixxio\PixxioExtension\Utility\PageIdUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test double that replaces the database lookup of the neighbour record.
 */
class TestablePageIdUtility extends PageIdUtility
{
    /**
     * @var array<string, int> "<table>:<uid>" => pid
     */
    public static array $records = [];

    /**
     * @var array<int, string> "<table>:<uid>" of every lookup that was performed
     */
    public static array $lookups = [];

    protected static function fetchPageIdOfNeighbourRecord(string $tableName, int $uid): int
    {
        $key = $tableName . ':' . $uid;
        static::$lookups[] = $key;

        return static::$records[$key] ?? 0;
    }
}

/**
 * Test case for PageIdUtility
 */
class PageIdUtilityTest extends UnitTestCase
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $tcaBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tcaBackup = $GLOBALS['TCA'] ?? null;
        $GLOBALS['TCA'] = [
            'tt_content' => ['ctrl' => []],
            'pages' => ['ctrl' => []],
        ];

        TestablePageIdUtility::$records = [];
        TestablePageIdUtility::$lookups = [];
    }

    protected function tearDown(): void
    {
        if ($this->tcaBackup === null) {
            unset($GLOBALS['TCA']);
        } else {
            $GLOBALS['TCA'] = $this->tcaBackup;
        }

        TestablePageIdUtility::$records = [];
        TestablePageIdUtility::$lookups = [];

        parent::tearDown();
    }

    #[Test]
    public function positivePageIdIsReturnedUnchanged(): void
    {
        self::assertSame(1, TestablePageIdUtility::resolvePageId(1, 'tt_content'));
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup needed');
    }

    #[Test]
    public function zeroPageIdIsReturnedUnchanged(): void
    {
        self::assertSame(0, TestablePageIdUtility::resolvePageId(0, 'tt_content'));
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup needed');
    }

    #[Test]
    public function negativePageIdIsResolvedToPageIdOfNeighbourRecord(): void
    {
        TestablePageIdUtility::$records['tt_content:817'] = 1;

        self::assertSame(1, TestablePageIdUtility::resolvePageId(-817, 'tt_content'));
        self::assertSame(['tt_content:817'], TestablePageIdUtility::$lookups);
    }

    #[Test]
    public function negativePageIdOfPagesTableIsResolvedToParentPage(): void
    {
        TestablePageIdUtility::$records['pages:42'] = 7;

        self::assertSame(7, TestablePageIdUtility::resolvePageId(-42, 'pages'));
    }

    #[Test]
    public function negativePageIdReturnsZeroWhenNeighbourRecordDoesNotExist(): void
    {
        self::assertSame(0, TestablePageIdUtility::resolvePageId(-817, 'tt_content'));
    }

    #[Test]
    public function negativePageIdReturnsZeroForEmptyTableName(): void
    {
        self::assertSame(0, TestablePageIdUtility::resolvePageId(-817, ''));
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup without a table');
    }

    #[Test]
    public function negativePageIdReturnsZeroForUnknownTable(): void
    {
        self::assertSame(0, TestablePageIdUtility::resolvePageId(-817, 'not_a_tca_table'));
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup for unknown tables');
    }

    #[Test]
    public function smallestPossibleIntReturnsZeroWithoutTypeError(): void
    {
        self::assertSame(0, TestablePageIdUtility::resolvePageId(PHP_INT_MIN, 'tt_content'));
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup for PHP_INT_MIN');
    }

    #[Test]
    public function resolveDatabaseRowPageIdReplacesNegativePid(): void
    {
        TestablePageIdUtility::$records['tt_content:817'] = 1;

        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(
            ['uid' => 'NEW123', 'pid' => -817],
            'tt_content'
        );

        self::assertSame(1, $databaseRow['pid']);
        self::assertSame('NEW123', $databaseRow['uid'], 'Other fields stay untouched');
    }

    #[Test]
    public function resolveDatabaseRowPageIdKeepsPositivePid(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['pid' => 5], 'tt_content');

        self::assertSame(5, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdDefaultsToZeroForMissingPid(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId([], 'tt_content');

        self::assertSame(0, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdUsesOwnUidForExistingRootPage(): void
    {
        // Root page of a site: pid 0 would fall back to the global configuration
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => 1, 'pid' => 0], 'pages');

        self::assertSame(1, $databaseRow['pid']);
        self::assertSame([], TestablePageIdUtility::$lookups, 'No database lookup needed');
    }

    #[Test]
    public function resolveDatabaseRowPageIdUsesOwnUidForExistingSubpage(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => 12, 'pid' => 1], 'pages');

        self::assertSame(12, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdAcceptsNumericStringUidForPages(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => '12', 'pid' => 1], 'pages');

        self::assertSame(12, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdUsesDefaultLanguagePageForTranslatedPage(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(
            ['uid' => 20, 'pid' => 0, 'l10n_parent' => [1]],
            'pages'
        );

        self::assertSame(1, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdUsesLivePageForWorkspaceVersion(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(
            ['uid' => 30, 'pid' => 0, 'l10n_parent' => [0], 't3ver_oid' => 1],
            'pages'
        );

        self::assertSame(1, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdResolvesPidForNewPage(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => 'NEW123', 'pid' => 5], 'pages');

        self::assertSame(5, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdResolvesNegativePidForNewPage(): void
    {
        TestablePageIdUtility::$records['pages:42'] = 7;

        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => 'NEW123', 'pid' => -42], 'pages');

        self::assertSame(7, $databaseRow['pid']);
    }

    #[Test]
    public function resolveDatabaseRowPageIdKeepsPidForContentElements(): void
    {
        $databaseRow = TestablePageIdUtility::resolveDatabaseRowPageId(['uid' => 817, 'pid' => 1], 'tt_content');

        self::assertSame(1, $databaseRow['pid']);
    }
}
