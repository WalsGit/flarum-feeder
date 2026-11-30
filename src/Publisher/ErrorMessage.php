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

use Flarum\Foundation\ValidationException as FlarumValidationException;
use Flarum\User\Exception\PermissionDeniedException;
use Throwable;
use Tobyz\JsonApiServer\Exception\ErrorProvider;

/**
 * A readable message for the admin from an exception thrown by Flarum's API.
 */
final class ErrorMessage
{
    public static function from(Throwable $e): string
    {
        if ($e instanceof PermissionDeniedException) {
            return "The feed's author is not allowed to post here (permission denied).";
        }

        if ($e instanceof FlarumValidationException) {
            return 'Validation failed: '.implode(' ', array_merge(array_values($e->getAttributes()), array_values($e->getRelationships())));
        }

        if ($e instanceof ErrorProvider) {
            $details = [];

            foreach ($e->getJsonApiErrors() as $error) {
                $pointer = $error['source']['pointer'] ?? null;
                $details[] = trim(($pointer ? basename((string) $pointer).': ' : '').($error['detail'] ?? $error['title'] ?? ''));
            }

            $details = array_filter($details);

            if ($details !== []) {
                return 'Validation failed: '.implode(' ', $details);
            }
        }

        return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
    }
}