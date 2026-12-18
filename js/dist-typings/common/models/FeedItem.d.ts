import Model from 'flarum/common/Model';
import type Discussion from 'flarum/common/models/Discussion';
/**
 * An imported feed item, loaded as a feed's `latestItems` (admin only).
 */
export default class FeedItem extends Model {
    title(): string | null;
    url(): string | null;
    status(): "pending" | "published" | "filtered" | "failed";
    error(): string | null;
    sourcePublishedAt(): Date | null | undefined;
    /** Set when an extension deferred the item's publication. */
    publishAfter(): Date | null | undefined;
    createdAt(): Date | null | undefined;
    discussion(): false | Discussion;
}
