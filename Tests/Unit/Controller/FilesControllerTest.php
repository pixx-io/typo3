<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Controller;

use Pixxio\PixxioExtension\Controller\FilesController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\TestingFramework\Core\AccessibleObjectInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * FilesControllerTest
 *
 * Test for files controller
 */
class FilesControllerTest extends UnitTestCase
{
    /** @var FilesController|MockObject|AccessibleObjectInterface */
    protected $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->getMock();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    #[Test]
    public function generateUniqueFilenameReturnsOriginalWhenNoConflict(): void
    {
        // Setup - Mock Folder object that reports no file exists
        $folderMock = $this->createMock(Folder::class);
        $folderMock->expects(self::once())
            ->method('hasFile')
            ->with('test-image.jpg')
            ->willReturn(false);

        // Inject the folder mock by overriding the protected uploadFolder method result
        $this->subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->onlyMethods(['uploadFolder'])
            ->getMock();
        
        $this->subject->expects(self::any())
            ->method('uploadFolder')
            ->willReturn($folderMock);

        $filename = 'test-image.jpg';

        // Execute
        $result = $this->subject->_call('generateUniqueFilename', $filename);

        // Assert
        self::assertEquals($filename, $result);
    }

    #[Test]
    public function generateUniqueFilenameAppendsNumberWhenFileExists(): void
    {
        // Setup - Mock Folder object that reports first file exists, second doesn't
        $folderMock = $this->createMock(Folder::class);
        $folderMock->expects(self::exactly(2))
            ->method('hasFile')
            ->willReturnCallback(function ($filename) {
                // Original file exists, numbered version doesn't
                return $filename === 'test-image.jpg';
            });

        // Create a new subject with uploadFolder mocked
        $this->subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->onlyMethods(['uploadFolder'])
            ->getMock();
        
        $this->subject->expects(self::any())
            ->method('uploadFolder')
            ->willReturn($folderMock);

        $filename = 'test-image.jpg';

        // Execute
        $result = $this->subject->_call('generateUniqueFilename', $filename);

        // Assert
        self::assertEquals('test-image_1.jpg', $result);
    }

    #[Test]
    public function generateUniqueFilenameHandlesMultipleConflicts(): void
    {
        // Setup - Mock Folder object that reports multiple files exist
        $folderMock = $this->createMock(Folder::class);
        $folderMock->expects(self::exactly(4))
            ->method('hasFile')
            ->willReturnCallback(function ($filename) {
                // Original and numbered versions _1, _2 exist; _3 doesn't
                $existingFiles = ['test-image.jpg', 'test-image_1.jpg', 'test-image_2.jpg'];
                return in_array($filename, $existingFiles, true);
            });

        // Create a new subject with uploadFolder mocked
        $this->subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->onlyMethods(['uploadFolder'])
            ->getMock();
        
        $this->subject->expects(self::any())
            ->method('uploadFolder')
            ->willReturn($folderMock);

        $filename = 'test-image.jpg';

        // Execute
        $result = $this->subject->_call('generateUniqueFilename', $filename);

        // Assert
        self::assertEquals('test-image_3.jpg', $result);
    }

    #[Test]
    public function generateUniqueFilenameHandlesFileWithoutExtension(): void
    {
        // Setup - Mock Folder object that reports file exists
        $folderMock = $this->createMock(Folder::class);
        $folderMock->expects(self::exactly(2))
            ->method('hasFile')
            ->willReturnCallback(function ($filename) {
                // Original file exists, numbered version doesn't
                return $filename === 'testfile';
            });

        // Create a new subject with uploadFolder mocked
        $this->subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->onlyMethods(['uploadFolder'])
            ->getMock();
        
        $this->subject->expects(self::any())
            ->method('uploadFolder')
            ->willReturn($folderMock);

        $filename = 'testfile';

        // Execute
        $result = $this->subject->_call('generateUniqueFilename', $filename);

        // Assert
        self::assertEquals('testfile_1', $result);
    }

    /**
     * Subject with real implementations (no mocked methods) and the given extension configuration
     *
     * @param array<string, mixed> $extensionConfiguration
     */
    private function createRealSubject(array $extensionConfiguration = []): MockObject&AccessibleObjectInterface
    {
        $subject = $this->getMockBuilder($this->buildAccessibleProxy(FilesController::class))
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $subject->_set('extensionConfiguration', $extensionConfiguration);
        return $subject;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function createPixxioFile(array $metadata): object
    {
        return (object)[
            'metadataFields' => array_map(
                static fn(string $name, mixed $value): object => (object)['name' => $name, 'value' => $value],
                array_keys($metadata),
                array_values($metadata)
            ),
        ];
    }

    #[Test]
    public function getAdditionalCustomMetadataReturnsEmptyArrayWithoutConfiguration(): void
    {
        $result = $this->createRealSubject()->_call('getAdditionalCustomMetadata', $this->createPixxioFile(['ProjectName' => 'Alpha']));

        self::assertSame([], $result);
    }

    #[Test]
    public function getAdditionalCustomMetadataExtractsConfiguredFieldsOnly(): void
    {
        $subject = $this->createRealSubject([
            'additional_metadata_fields' => ' ProjectName , ,CampaignID,Missing,Empty',
        ]);
        $file = $this->createPixxioFile([
            'ProjectName' => 'Alpha',
            'CampaignID' => 42,
            'Empty' => '',
            'NotConfigured' => 'ignored',
        ]);

        $result = $subject->_call('getAdditionalCustomMetadata', $file);

        self::assertSame(['ProjectName' => 'Alpha', 'CampaignID' => 42], $result);
    }

    #[Test]
    public function getAdditionalCustomMetadataKeepsArrayValues(): void
    {
        $subject = $this->createRealSubject(['additional_metadata_fields' => 'Channels,NoChannels']);
        $file = $this->createPixxioFile(['Channels' => ['Web', 'Print'], 'NoChannels' => []]);

        $result = $subject->_call('getAdditionalCustomMetadata', $file);

        self::assertSame(['Channels' => ['Web', 'Print']], $result);
    }

    #[Test]
    public function getAdditionalCustomMetadataUsesNamesOfSelectionOptions(): void
    {
        $subject = $this->createRealSubject(['additional_metadata_fields' => 'Channels,Region,Empty']);
        $file = $this->createPixxioFile([
            'Channels' => [
                (object)['id' => 1, 'name' => 'Web', 'order' => 'n'],
                (object)['id' => 2, 'name' => 'Print', 'order' => 'u'],
            ],
            'Region' => (object)['id' => 3, 'name' => 'Europe', 'order' => 'a'],
            'Empty' => [],
        ]);

        $result = $subject->_call('getAdditionalCustomMetadata', $file);

        self::assertSame(['Channels' => ['Web', 'Print'], 'Region' => 'Europe'], $result);
    }

    #[Test]
    public function encodeCustomMetadataReturnsEmptyStringForEmptyMetadata(): void
    {
        self::assertSame('', $this->createRealSubject()->_call('encodeCustomMetadata', []));
    }

    #[Test]
    public function encodeCustomMetadataReturnsUnescapedJson(): void
    {
        $result = $this->createRealSubject()->_call('encodeCustomMetadata', [
            'Projekt' => 'Größe/Umfang',
            'Channels' => ['Web', 'Print'],
        ]);

        self::assertSame('{"Projekt":"Größe/Umfang","Channels":["Web","Print"]}', $result);
    }

    #[Test]
    public function encodeCustomMetadataSubstitutesInvalidUtf8(): void
    {
        $result = $this->createRealSubject()->_call('encodeCustomMetadata', ['Broken' => "a\xB1b"]);

        self::assertIsString($result);
        self::assertNotSame('', $result);
        self::assertSame(['Broken' => "a\u{FFFD}b"], json_decode($result, true));
    }
}
