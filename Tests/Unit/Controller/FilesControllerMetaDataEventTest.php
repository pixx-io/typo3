<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Controller;

use Pixxio\PixxioExtension\Controller\FilesController;
use Pixxio\PixxioExtension\Domain\Repository\LicenseReleaseRepository;
use Pixxio\PixxioExtension\Event\BeforeMetaDataPersistEvent;
use Pixxio\PixxioExtension\Event\MetaDataPersistContext;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Tests that FilesController dispatches BeforeMetaDataPersistEvent and
 * persists what the listeners return, except for protected fields.
 */
class FilesControllerMetaDataEventTest extends UnitTestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    /**
     * @param callable(BeforeMetaDataPersistEvent): void $listener
     */
    private function createSubject(callable $listener): FilesController
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(BeforeMetaDataPersistEvent::class))
            ->willReturnCallback(static function (BeforeMetaDataPersistEvent $event) use ($listener) {
                $listener($event);
                return $event;
            });

        return new FilesController(
            $this->createMock(LicenseReleaseRepository::class),
            $this->createMock(PersistenceManagerInterface::class),
            $this->createMock(RequestFactory::class),
            $eventDispatcher,
        );
    }

    /**
     * @param array<string, mixed> $additionalFields
     * @return array<string, mixed>
     */
    private function dispatch(
        FilesController $subject,
        array $additionalFields,
        \stdClass $pixxioFile,
        int $fileUid,
        MetaDataPersistContext $context
    ): array {
        $method = new \ReflectionMethod($subject, 'dispatchBeforeMetaDataPersistEvent');
        return $method->invoke($subject, $additionalFields, $pixxioFile, $fileUid, $context);
    }

    #[Test]
    public function eventReceivesFieldsFileUidPixxioFileAndContext(): void
    {
        $pixxioFile = (object)['id' => 42];
        $fields = ['title' => 'Title', 'pixxio_custom_metadata' => '{"ProjectName":"X"}'];
        $received = null;

        $subject = $this->createSubject(static function (BeforeMetaDataPersistEvent $event) use (&$received) {
            $received = $event;
        });

        $this->dispatch($subject, $fields, $pixxioFile, 7, MetaDataPersistContext::Sync);

        self::assertInstanceOf(BeforeMetaDataPersistEvent::class, $received);
        self::assertSame($fields, $received->getAdditionalFields());
        self::assertSame($pixxioFile, $received->getPixxioFile());
        self::assertSame(7, $received->getFileUid());
        self::assertSame(MetaDataPersistContext::Sync, $received->getContext());
    }

    #[Test]
    public function changesOfListenerAreReturned(): void
    {
        $subject = $this->createSubject(static function (BeforeMetaDataPersistEvent $event) {
            $fields = $event->getAdditionalFields();
            $fields['title'] = 'Changed';
            $fields['my_field'] = $event->getPixxioFile()->id;
            unset($fields['description']);
            $event->setAdditionalFields($fields);
        });

        $result = $this->dispatch(
            $subject,
            ['title' => 'Original', 'description' => 'Description'],
            (object)['id' => 42],
            3,
            MetaDataPersistContext::Import
        );

        self::assertSame(['title' => 'Changed', 'my_field' => 42], $result);
    }

    #[Test]
    public function protectedFieldsCannotBeChangedRemovedOrAdded(): void
    {
        $subject = $this->createSubject(static function (BeforeMetaDataPersistEvent $event) {
            $event->setAdditionalFields([
                'title' => 'Changed',
                'pixxio_file_id' => 999,
                'pixxio_direct_link' => 'https://example.org/other.jpg',
            ]);
        });

        $result = $this->dispatch(
            $subject,
            [
                'title' => 'Original',
                'pixxio_file_id' => 42,
                'pixxio_site_identifier' => 'main',
            ],
            (object)['id' => 42],
            3,
            MetaDataPersistContext::Sync
        );

        self::assertSame(
            [
                'title' => 'Changed',
                'pixxio_file_id' => 42,
                'pixxio_site_identifier' => 'main',
            ],
            $result
        );
    }
}
