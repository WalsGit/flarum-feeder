import Model from 'flarum/common/Model';
import type User from 'flarum/common/models/User';
import type FeedItem from './FeedItem';
/**
 * A feed, as served by the admin-only `walsgit-feeder-feeds` API resource.
 */
export default class Feed extends Model {
    url(): string;
    title(): string | null;
    tagIds(): number[] | null;
    publisher(): string;
    isEnabled(): boolean;
    useItemDate(): boolean;
    autoPublish(): boolean;
    futureItemsOnly(): boolean;
    initialItems(): number;
    fullContent(): boolean;
    intervalMinutes(): number | null;
    settings(): Record<string, Record<string, unknown>>;
    lastFetchedAt(): Date | null | undefined;
    nextFetchAt(): Date | null | undefined;
    lastError(): string | null;
    errorCount(): number;
    itemCount(): number;
    failedItemCount(): number;
    publishedItemCount(): number;
    pendingItemCount(): number;
    discussionCount(): number;
    latestItems(): false | (FeedItem | undefined)[];
    user(): false | User;
}
