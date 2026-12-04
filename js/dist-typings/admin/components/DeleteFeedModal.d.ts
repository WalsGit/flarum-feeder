import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import type Feed from '../../common/models/Feed';
export interface IDeleteFeedModalAttrs extends IFormModalAttrs {
    feed: Feed;
    ondelete?: () => void;
}
/**
 * Confirms a feed deletion, optionally with the discussions it created.
 */
export default class DeleteFeedModal extends FormModal<IDeleteFeedModalAttrs> {
    deleteDiscussions: boolean;
    className(): string;
    title(): any[];
    content(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
}
