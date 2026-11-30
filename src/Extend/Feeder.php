<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Walsgit\Feeder\Publisher\Publisher;
use Walsgit\Feeder\Settings\SettingsValidator;

/**
 * Public extender of walsgit/flarum-feeder (see docs/EXTENSION-API.md).
 */
class Feeder implements ExtenderInterface
{
    /** @var list<class-string<Publisher>> */
    private array $publishers = [];

    /** @var array<string, class-string<SettingsValidator>> */
    private array $validators = [];

    /**
     * @param class-string<Publisher> $publisherClass resolved from the container
     */
    public function publisher(string $publisherClass): self
    {
        $this->publishers[] = $publisherClass;

        return $this;
    }

    /**
     * @param class-string<SettingsValidator> $validatorClass validates `settings[$namespace]`
     */
    public function settings(string $namespace, string $validatorClass): self
    {
        $this->validators[$namespace] = $validatorClass;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('walsgit-feeder.publishers', fn (array $publishers) => [...$publishers, ...$this->publishers]);
        $container->extend('walsgit-feeder.settings_validators', fn (array $validators) => [...$validators, ...$this->validators]);
    }
}