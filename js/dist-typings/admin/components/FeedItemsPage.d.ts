import type Mithril from 'mithril';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';
export interface IFeedItemsPageAttrs extends ComponentAttrs {
    feed: Feed;
    onback?: () => void;
    /** Fetches the feed now, reports the result and reloads its items. */
    onfetch: () => Promise<unknown>;
}
/**
 * The last items imported from one feed, with the discussion each one became.
 */
export default class FeedItemsPage extends Component<IFeedItemsPageAttrs> {
    /** ID of the item being retried or skipped. */
    retrying: string | null;
    fetching: boolean;
    view(): JSX.Element;
    /**
     * The buttons of one item: publish or skip a pending one, publish a skipped one, retry a failed one.
     */
    actions(item: FeedItem): Mithril.Children;
    /** Whether a request of this page is running: one at a time. */
    busy(): boolean;
    fetch(): void;
    /**
     * Skips one pending item: it is not published (unless published on its own later).
     */
    skip(item: FeedItem): void;
    /**
     * Retries one failed item (the feed is run again), then reloads the list.
     */
    retry(item: FeedItem): void;
}
