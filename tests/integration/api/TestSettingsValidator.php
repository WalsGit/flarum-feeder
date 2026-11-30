<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration\api;

use Flarum\Foundation\ValidationException;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\Settings\SettingsValidator;

/**
 * A validator like another extension would register: whitelists its keys.
 */
class TestSettingsValidator implements SettingsValidator
{
    public function validate(array $settings, Feed $feed): array
    {
        $unknown = array_diff(array_keys($settings), ['mode']);

        if ($unknown !== [] || ! in_array($settings['mode'] ?? null, ['posts', 'discussions'], true)) {
            throw new ValidationException(['settings' => 'Invalid test settings.']);
        }

        return ['mode' => $settings['mode']];
    }
}
