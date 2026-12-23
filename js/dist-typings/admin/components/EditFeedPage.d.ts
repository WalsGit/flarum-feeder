import Component, { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
export interface IEditFeedPageAttrs extends ComponentAttrs {
    /** The feed to edit; a new one is created when missing. */
    feed?: Feed;
    /** Called with the saved feed; `close` when the admin chose "Save & close". */
    /** May return a promise: the save button keeps loading until it settles. */
    onsave?: (feed: Feed, close: boolean) => unknown;
    oncancel?: () => void;
}
/**
 * Creates or edits a feed. Other extensions add fields by extending `fields()`, keep
 * their per-feed options in `settings(namespace)`, and add attributes through `data()`.
 */
export default class EditFeedPage<CustomAttrs extends IEditFeedPageAttrs = IEditFeedPageAttrs> extends Component<CustomAttrs> {
    feed: Feed;
    url: Stream<string>;
    feedTitle: Stream<string>;
    author: Stream<User | null>;
    /** Tag IDs as a JSON string, the value flarum/tags' tag setting field works with. */
    tagIds: Stream<string>;
    publisher: Stream<string>;
    intervalMinutes: Stream<string>;
    fullContent: Stream<boolean>;
    useItemDate: Stream<boolean>;
    futureItemsOnly: Stream<boolean>;
    autoPublish: Stream<boolean>;
    initialItems: Stream<string>;
    isEnabled: Stream<boolean>;
    saving: boolean;
    /** Per-namespace settings, sent back as `settings[namespace]` (only the namespaces used). */
    protected settingsState: Record<string, Record<string, unknown>>;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    view(): JSX.Element;
    /**
     * A reactive object for one namespace of the feed's `settings` column. Replaced after
     * a successful save: call this on every render, do not keep the reference.
     */
    settings(namespace: string): Record<string, unknown>;
    /**
     * The member who will publish with the form's current values: the chosen author, else the
     * default author, else the main admin. Null until this member and their groups are loaded.
     */
    effectiveAuthor(): User | null;
    protected defaultAuthor(): User | null;
    tagsEnabled(): boolean;
    fields(): ItemList<Mithril.Children>;
    /**
     * The forum's own tag rules (Tags settings), applied by Flarum's tag selector.
     */
    tagLimits(): {
        min: {
            primary: number;
            secondary: number;
        };
        max: {
            primary: number;
            secondary: number;
        };
    };
    selectedTagIds(): number[];
    /**
     * The tag field of flarum/tags (the one used in extension settings), with the forum's tag rules.
     */
    tagsField(): Mithril.Children;
    /**
     * Attributes sent on save. Extend it to add your own.
     */
    data(): Record<string, unknown>;
    /** Enter in a field saves and stays. */
    onsubmit(e: SubmitEvent): void;
    /** The buttons save explicitly, after the browser checked the required fields. */
    submit(e: MouseEvent, close: boolean): void;
    save(close: boolean): void;
}
