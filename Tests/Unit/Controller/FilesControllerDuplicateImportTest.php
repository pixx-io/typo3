<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Controller;

use Pixxio\PixxioExtension\Controller\FilesController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Tests when an already imported file is reused instead of importing a copy
 */
class FilesControllerDuplicateImportTest extends UnitTestCase
{
    private const MEDIASPACE = 'https://demo.px.media';

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, int> $unusableFiles
     */
    private function find(
        array $rows,
        object $file,
        string $format = 'original',
        string $directLink = '',
        string $mediaspace = self::MEDIASPACE,
        array $unusableFiles = []
    ): ?int {
        $subject = $this->getMockBuilder(FilesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchImportedFiles', 'isFileUsable'])
            ->getMock();
        $subject->method('fetchImportedFiles')->willReturn($rows);
        $subject->method('isFileUsable')->willReturnCallback(
            static fn(int $uid): bool => !in_array($uid, $unusableFiles, true)
        );
        (new \ReflectionProperty(FilesController::class, 'siteIdentifier'))->setValue($subject, 'main');

        return (new \ReflectionMethod(FilesController::class, 'findImportedFileUid'))
            ->invoke($subject, $file, $mediaspace, $format, $directLink);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function row(array $overrides = []): array
    {
        return array_merge([
            'file' => 10,
            'width' => 4000,
            'height' => 3000,
            'pixxio_mediaspace' => self::MEDIASPACE,
            'pixxio_downloadformat' => 'original',
            'pixxio_direct_link' => '',
            'pixxio_site_identifier' => 'main',
        ], $overrides);
    }

    #[Test]
    public function reusesOldestMatchingFile(): void
    {
        self::assertSame(10, $this->find([self::row(), self::row(['file' => 11])], (object)['id' => 42]));
    }

    #[Test]
    public function skipsFilesThatAreNoLongerUsable(): void
    {
        $rows = [self::row(), self::row(['file' => 11])];

        self::assertSame(11, $this->find($rows, (object)['id' => 42], unusableFiles: [10]));
        self::assertNull($this->find($rows, (object)['id' => 42], unusableFiles: [10, 11]));
    }

    #[Test]
    public function reusesFilesImportedBeforeSiteIdentifiersExisted(): void
    {
        self::assertSame(10, $this->find([self::row(['pixxio_site_identifier' => ''])], (object)['id' => 42]));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function differentImports(): array
    {
        return [
            'other format' => [['pixxio_downloadformat' => 'preview']],
            'other mediaspace' => [['pixxio_mediaspace' => 'https://other.px.media']],
            'other site' => [['pixxio_site_identifier' => 'other']],
            'imported as CDN link' => [['pixxio_direct_link' => 'https://cdn.example.org/a.jpg']],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[Test]
    #[DataProvider('differentImports')]
    public function doesNotReuseDifferentImport(array $overrides): void
    {
        self::assertNull($this->find([self::row($overrides)], (object)['id' => 42]));
    }

    #[Test]
    public function doesNotReuseWithoutIdMediaspaceOrFormat(): void
    {
        self::assertNull($this->find([self::row()], (object)[]));
        self::assertNull($this->find([self::row(['pixxio_mediaspace' => ''])], (object)['id' => 42], mediaspace: ''));
        self::assertNull($this->find([self::row(['pixxio_downloadformat' => ''])], (object)['id' => 42], ''));
    }

    #[Test]
    public function reusesConvertedFileOnlyWithExpectedDimensions(): void
    {
        $file = (object)['id' => 42, 'downloadWidth' => 4000, 'downloadHeight' => 3000];
        $jpg = ['pixxio_downloadformat' => 'jpg'];

        self::assertSame(10, $this->find([self::row($jpg)], $file, 'jpg'));
        self::assertSame(10, $this->find([self::row($jpg + ['width' => 3000, 'height' => 4000])], $file, 'jpg'));
        // e.g. a custom download format, for which pixx.io also reports "jpg"
        self::assertNull($this->find([self::row($jpg + ['width' => 800, 'height' => 600])], $file, 'jpg'));
        self::assertNull($this->find([self::row($jpg + ['width' => 0, 'height' => 0])], (object)['id' => 42], 'jpg'));
    }

    #[Test]
    public function neverReusesForCustomDownloadFormats(): void
    {
        $file = (object)['id' => 42, 'downloadFormatID' => 3, 'downloadWidth' => 4000, 'downloadHeight' => 3000];

        self::assertNull($this->find([self::row(['pixxio_downloadformat' => 'jpg'])], $file, 'jpg'));
    }

    #[Test]
    public function reusesCdnFileOnlyWithSameLink(): void
    {
        $link = 'https://cdn.example.org/a.jpg';
        $rows = [self::row(['pixxio_direct_link' => $link, 'pixxio_mediaspace' => '', 'width' => 250, 'height' => 188])];

        self::assertSame(10, $this->find($rows, (object)['id' => 42], 'jpg', $link, ''));
        self::assertNull($this->find($rows, (object)['id' => 42], 'jpg', 'https://cdn.example.org/b.jpg', ''));
    }
}
