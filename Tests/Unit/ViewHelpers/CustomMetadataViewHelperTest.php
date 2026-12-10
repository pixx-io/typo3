<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\ViewHelpers;

use PHPUnit\Framework\Attributes\Test;
use Pixxio\PixxioExtension\ViewHelpers\CustomMetadataViewHelper;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

class CustomMetadataViewHelperTest extends UnitTestCase
{
    private const JSON = '{"ProjectName":"Alpha","Channels":["Web","Print"]}';

    /**
     * @param array<string, mixed> $arguments
     */
    private function render(array $arguments, ?string $children = null): mixed
    {
        $viewHelper = new CustomMetadataViewHelper();
        $viewHelper->setArguments($arguments + ['file' => null, 'value' => null, 'field' => null]);
        $viewHelper->setRenderChildrenClosure(static fn() => $children);
        return $viewHelper->render();
    }

    private function createFile(?string $json): FileInterface
    {
        $file = $this->createMock(FileInterface::class);
        $file->method('hasProperty')->willReturn($json !== null);
        $file->method('getProperty')->willReturn($json);
        return $file;
    }

    #[Test]
    public function decodeReturnsArrayForValidJson(): void
    {
        self::assertSame(
            ['ProjectName' => 'Alpha', 'Channels' => ['Web', 'Print']],
            CustomMetadataViewHelper::decode(self::JSON)
        );
    }

    #[Test]
    public function decodeReturnsEmptyArrayForEmptyOrInvalidValues(): void
    {
        self::assertSame([], CustomMetadataViewHelper::decode(''));
        self::assertSame([], CustomMetadataViewHelper::decode('not json'));
        self::assertSame([], CustomMetadataViewHelper::decode('"just a string"'));
    }

    #[Test]
    public function renderReadsMetadataFromFile(): void
    {
        self::assertSame(
            ['ProjectName' => 'Alpha', 'Channels' => ['Web', 'Print']],
            $this->render(['file' => $this->createFile(self::JSON)])
        );
    }

    #[Test]
    public function renderReturnsEmptyArrayForFileWithoutCustomMetadata(): void
    {
        self::assertSame([], $this->render(['file' => $this->createFile(null)]));
    }

    #[Test]
    public function renderReturnsSingleFieldWhenRequested(): void
    {
        self::assertSame('Alpha', $this->render(['file' => $this->createFile(self::JSON), 'field' => 'ProjectName']));
        self::assertNull($this->render(['file' => $this->createFile(self::JSON), 'field' => 'Missing']));
    }

    #[Test]
    public function renderDecodesInlineValue(): void
    {
        self::assertSame(['ProjectName' => 'Alpha', 'Channels' => ['Web', 'Print']], $this->render([], self::JSON));
    }

    #[Test]
    public function outputIsEscapedButJsonInputIsNot(): void
    {
        $viewHelper = new CustomMetadataViewHelper();

        // Single field values from pixx.io must be HTML-escaped (XSS)
        self::assertTrue($viewHelper->isOutputEscapingEnabled());
        // Inline JSON input ({... -> pixxio:customMetadata()}) must reach json_decode unescaped
        self::assertFalse($viewHelper->isChildrenEscapingEnabled());
    }
}
