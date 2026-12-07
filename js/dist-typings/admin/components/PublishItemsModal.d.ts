import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';
export interface IPublishItemsModalAttrs extends IFormModalAttrs {
    feed: Feed;
    /** One item (pending or skipped); all pending items when left out. */
    item?: FeedItem;
}
/**
 * Manual publishing: confirms which date the discussions get, publishes (the feed is read again), then reports.
 */
export default class PublishItemsModal extends FormModal<IPublishItemsModalAttrs> {
    useItemDate: boolean;
    className(): string;
    title(): any[];
    content(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
}
