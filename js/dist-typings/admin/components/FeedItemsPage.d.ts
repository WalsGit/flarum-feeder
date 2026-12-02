import Component, { ComponentAttrs } from 'flarum/common/Component';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';
export interface IFeedItemsPageAttrs extends ComponentAttrs {
    feed: Feed;
    onback?: () => void;
}
/**
 * The last items imported from one feed, with the discussion each one became.
 */
export default class FeedItemsPage extends Component<IFeedItemsPageAttrs> {
    /** ID of the item being retried. */
    retrying: string | null;
    view(): JSX.Element;
    /**
     * Retries one failed item (the feed is run again), then reloads the list.
     */
    retry(item: FeedItem): void;
}
