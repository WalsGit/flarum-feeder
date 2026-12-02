<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Log;

use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Throwable;
use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Feed;

/**
 * Optional error log of the feed runs (setting `walsgit-feeder.error_log`, off by default).
 *
 * One line per failed run or failed item in `storage/logs/walsgit-feeder/feeder-errors-YYYY-MM-DD.log`.
 * Only the MAX_FILES most recent files are kept; older ones are removed when a new one starts,
 * so no cron is needed. Writing the log never stops a run: failures go to the Flarum log.
 */
class FeedLogger
{
    public const SETTING = 'walsgit-feeder.error_log';

    private const MAX_FILES = 15;

    private ?Logger $logger = null;

    public function __construct(
        private readonly Paths $paths,
        private readonly SettingsRepositoryInterface $settings,
        private readonly LoggerInterface $fallbackLogger,
    ) {
    }

    public function runFailed(Feed $feed, string $error): void
    {
        $this->write('run failed', [
            'feed_id' => $feed->id,
            'url' => $feed->url,
            'error_count' => $feed->error_count,
            'disabled' => ! $feed->is_enabled,
            'error' => $error,
        ]);
    }

    public function itemFailed(Feed $feed, FeedItemData $item, string $error): void
    {
        $this->write('item failed', [
            'feed_id' => $feed->id,
            'item_url' => $item->url,
            'item_title' => $item->title,
            'error' => $error,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $message, array $context): void
    {
        if (! $this->settings->get(self::SETTING)) {
            return;
        }

        try {
            $this->logger()->error($message, $context);
        } catch (Throwable $e) {
            $this->fallbackLogger->warning('Feeder: could not write the error log: '.$e->getMessage());
        }
    }

    private function logger(): Logger
    {
        if ($this->logger === null) {
            $handler = new RotatingFileHandler($this->paths->storage.'/logs/walsgit-feeder/feeder-errors.log', self::MAX_FILES, Level::Error);
            // [2026-12-02 10:15:00] walsgit-feeder.ERROR: run failed {"feed_id":1,...}
            $handler->setFormatter(new LineFormatter("[%datetime%] %channel%.%level_name%: %message% %context%\n", 'Y-m-d H:i:s', false, true));

            $this->logger = new Logger('walsgit-feeder', [$handler]);
        }

        return $this->logger;
    }
}
