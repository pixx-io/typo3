<?php

declare(strict_types=1);

namespace Pixxio\PixxioExtension\Event;

/**
 * Tells listeners of BeforeMetaDataPersistEvent why the metadata is written.
 */
enum MetaDataPersistContext: string
{
    /** A file is imported from pixx.io for the first time. */
    case Import = 'import';

    /** The metadata of an existing file is updated by the sync (pixxio:sync). */
    case Sync = 'sync';
}
