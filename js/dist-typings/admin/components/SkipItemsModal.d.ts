import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import type Feed from '../../common/models/Feed';
export interface ISkipItemsModalAttrs extends IFormModalAttrs {
    feed: Feed;
}
/**
 * Confirms skipping all the pending items of a feed, then reloads its items.
 */
export default class SkipItemsModal extends FormModal<ISkipItemsModalAttrs> {
    className(): string;
    title(): any[];
    content(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
}
