<?php

declare(strict_types=1);

namespace Componenta\CQRS\Tests\Fixture {
    use Closure;

    /** Overrides the native randomness boundary only during the default-policy test. */
    final class DefaultRandomProbe
    {
        /** @var (Closure(int, int): int)|null */
        public static ?Closure $draw = null;
    }
}

namespace Componenta\Backoff\Internal {
    use Componenta\CQRS\Tests\Fixture\DefaultRandomProbe;

    function random_int(int $minimum, int $maximum): int
    {
        return DefaultRandomProbe::$draw === null
            ? \random_int($minimum, $maximum)
            : (DefaultRandomProbe::$draw)($minimum, $maximum);
    }
}
