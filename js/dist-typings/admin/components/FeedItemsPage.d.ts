import Component, { ComponentAttrs } from 'flarum/common/Component';
import type Feed from '../../common/models/Feed';
export interface IFeedItemsPageAttrs extends ComponentAttrs {
    feed: Feed;
    onback?: () => void;
}
/**
 * The last items imported from one feed, with the discussion each one became.
 */
export default class FeedItemsPage extends Component<IFeedItemsPageAttrs> {
    view(): JSX.Element;
}
