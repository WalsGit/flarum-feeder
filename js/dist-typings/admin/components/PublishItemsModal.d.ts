import type Mithril from 'mithril';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import ItemList from 'flarum/common/utils/ItemList';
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
    /**
     * Other extensions add or remove fields by extending this (see docs/EXTENSION-API.md).
     */
    fields(): ItemList<Mithril.Children>;
    onsubmit(e: SubmitEvent): void;
}
