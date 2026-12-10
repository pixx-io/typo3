<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Controller;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Pixxio\PixxioExtension\Controller\FilesController;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\TestingFramework\Core\AccessibleObjectInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Tests that a failing sync group does not abort the remaining groups.
 */
class FilesControllerSyncGroupsTest extends UnitTestCase
{
    /** @var FilesController&MockObject&AccessibleObjectInterface */
    private FilesController $subject;

    /** @var SymfonyStyle&MockObject */
    private SymfonyStyle $io;

    protected function setUp(): void
    {
        parent::setUp();

        $this->io = $this->createMock(SymfonyStyle::class);
        $this->subject = $this->getAccessibleMock(FilesController::class, ['syncGroup'], [], '', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function group(string $label, string $siteIdentifier = ''): array
    {
        return [
            'files' => [['pixxio_file_id' => 1]],
            'configuration' => ['url' => 'https://example.pixx.io/'],
            'label' => $label,
            'site_identifier' => $siteIdentifier,
        ];
    }

    #[Test]
    public function allGroupsAreSyncedAndSuccessIsReported(): void
    {
        $this->subject->expects(self::exactly(2))->method('syncGroup');
        $this->io->expects(self::never())->method('error');

        $result = $this->subject->_call(
            'syncConfigurationGroups',
            [$this->group('site_a', 'site_a'), $this->group('global (legacy files)')],
            $this->io
        );

        self::assertTrue($result);
    }

    #[Test]
    public function failingGroupIsSkippedAndFollowingGroupsAreStillSynced(): void
    {
        $syncedLabels = [];
        $this->subject->expects(self::exactly(3))->method('syncGroup')
            ->willReturnCallback(static function (array $files, array $configuration, string $label) use (&$syncedLabels): void {
                $syncedLabels[] = $label;
                if ($label === 'broken_site') {
                    throw new \RuntimeException('Authentication failed');
                }
            });

        $this->io->expects(self::once())->method('error')
            ->with(self::stringContains('Sync group "broken_site" failed and was skipped: Authentication failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(
                self::anything(),
                self::callback(static fn (array $context): bool => $context['group'] === 'broken_site'
                    && $context['site_identifier'] === 'broken_site'
                    && $context['exception'] instanceof \RuntimeException)
            );
        $this->subject->setLogger($logger);

        $result = $this->subject->_call(
            'syncConfigurationGroups',
            [$this->group('broken_site', 'broken_site'), $this->group('site_b', 'site_b'), $this->group('global (legacy files)')],
            $this->io
        );

        self::assertSame(['broken_site', 'site_b', 'global (legacy files)'], $syncedLabels);
        self::assertFalse($result, 'The run must report a failure if a group failed');
    }

    #[Test]
    public function failingGroupWithoutLoggerDoesNotBreak(): void
    {
        $this->subject->method('syncGroup')->willThrowException(new \RuntimeException('boom'));

        $result = $this->subject->_call('syncConfigurationGroups', [$this->group('broken_site')], $this->io);

        self::assertFalse($result);
    }
}
