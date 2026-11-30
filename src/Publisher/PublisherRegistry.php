<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Publisher;

use Illuminate\Contracts\Container\Container;

/**
 * The publishers registered through the Feeder extender, by key.
 */
class PublisherRegistry
{
    /**
     * @param list<class-string<Publisher>> $publishers
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $publishers,
    ) {
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(fn (string $class) => $class::key(), $this->publishers);
    }

    public function get(string $key): ?Publisher
    {
        foreach ($this->publishers as $class) {
            if ($class::key() === $key) {
                return $this->container->make($class);
            }
        }

        return null;
    }
}