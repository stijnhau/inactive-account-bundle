<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle;

final readonly class CleanUpResult
{
    public function __construct(
        public int $warned,
        public int $closed,
        public int $failed,
    ) {
    }
}
