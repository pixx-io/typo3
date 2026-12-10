<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Tests\Unit\Event;

use Pixxio\PixxioExtension\Event\BeforeMetaDataPersistEvent;
use Pixxio\PixxioExtension\Event\MetaDataPersistContext;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

class BeforeMetaDataPersistEventTest extends UnitTestCase
{
    #[Test]
    public function gettersReturnValuesPassedToConstructor(): void
    {
        $additionalFields = [
            'title' => 'A pixx.io file',
            'description' => 'Some description',
        ];
        $pixxioFile = (object)['id' => 42];

        $event = new BeforeMetaDataPersistEvent($additionalFields, $pixxioFile, 7, MetaDataPersistContext::Sync);

        self::assertSame($additionalFields, $event->getAdditionalFields());
        self::assertSame($pixxioFile, $event->getPixxioFile());
        self::assertSame(7, $event->getFileUid());
        self::assertSame(MetaDataPersistContext::Sync, $event->getContext());
    }

    #[Test]
    public function setAdditionalFieldsReplacesFields(): void
    {
        $event = new BeforeMetaDataPersistEvent(
            ['title' => 'Original title'],
            (object)['id' => 42],
            7,
            MetaDataPersistContext::Import
        );

        $modifiedFields = [
            'title' => 'Title changed by an event listener',
            'custom_field' => 'Added by an event listener',
        ];
        $event->setAdditionalFields($modifiedFields);

        self::assertSame($modifiedFields, $event->getAdditionalFields());
    }
}
