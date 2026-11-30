import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import type User from 'flarum/common/models/User';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
export interface IEditFeedModalAttrs extends IFormModalAttrs {
    feed?: Feed;
    /** Called after a successful save. */
    onsave?: () => void;
}
/**
 * Creates or edits a feed. Other extensions add fields by extending `fields()`, keep
 * their per-feed options in `settings(namespace)`, and add attributes through `data()`.
 */
export default class EditFeedModal<CustomAttrs extends IEditFeedModalAttrs = IEditFeedModalAttrs> extends FormModal<CustomAttrs> {
    feed: Feed;
    url: Stream<string>;
    feedTitle: Stream<string>;
    author: Stream<string>;
    tagIds: Stream<number[]>;
    publisher: Stream<string>;
    intervalMinutes: Stream<string>;
    fullContent: Stream<boolean>;
    isEnabled: Stream<boolean>;
    /** Per-namespace settings, sent back as `settings[namespace]` (only the namespaces used). */
    protected settingsState: Record<string, Record<string, unknown>>;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    className(): string;
    title(): any[];
    content(): JSX.Element;
    /**
     * A reactive object for one namespace of the feed's `settings` column.
     */
    settings(namespace: string): Record<string, unknown>;
    tagsEnabled(): boolean;
    fields(): ItemList<Mithril.Children>;
    tagsField(): Mithril.Children;
    /**
     * Attributes sent on save. Extend it to add your own.
     */
    data(): Record<string, unknown>;
    onsubmit(e: SubmitEvent): void;
    findAuthor(): Promise<User>;
}
