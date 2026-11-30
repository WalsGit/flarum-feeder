<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Settings;

use Walsgit\Feeder\Feed;

/**
 * Validates one namespace of a feed's `settings` column. Register it with the Feeder extender.
 */
interface SettingsValidator
{
    /**
     * @param array<string, mixed> $settings the namespace's values, as sent by the admin
     *
     * @return array<string, mixed> the cleaned values (reject unknown keys)
     *
     * @throws \Flarum\Foundation\ValidationException
     */
    public function validate(array $settings, Feed $feed): array;
}