<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

enum MediaKind: string
{
    case Image = 'image';
    case Video = 'video';
}
