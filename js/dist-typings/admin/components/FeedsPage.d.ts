import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
/** A tab of the extension page's menu (see `FeedsPage.tabs()`). */
export interface FeederTab {
    label: Mithril.Children;
    /** Font Awesome classes, such as `fas fa-rss`. */
    icon: string;
    /** The tab's content, called on every render of the active tab only. */
    content: () => Mithril.Children;
}
/**
 * The extension page, with a menu like walsgit/recycle-bin: the feeds (with one feed's form
 * or items), the settings, and the tabs added by other extensions. The view is kept in the URL (?tab=…&feed=…).
 */
export default class FeedsPage extends ExtensionPage {
    loadingFeeds: boolean;
    /** The edit/items view whose feed was loaded last (`tab:feedId`). */
    loadedView: string;
    /** IDs of the feeds being fetched now. */
    fetching: Set<string>;
    /** IDs of the feeds being enabled or disabled now. */
    toggling: Set<string>;
    oninit(vnode: Mithril.Vnode<any, this>): void;
    loadFeeds(): void;
    tagsEnabled(): boolean;
    /**
     * Opens a tab (or one of the feeds tab's views: `edit`, `items`), with extra URL parameters.
     */
    go(tab: string, params?: Record<string, string>): void;
    /**
     * The menu's tabs, keyed by the value of `?tab=`.
     */
    tabs(): ItemList<FeederTab>;
    /**
     * The key of the selected tab: the feeds tab for its own views (`edit`, `items`) and for unknown tabs.
     */
    activeTab(tabs?: ItemList<FeederTab>): string;
    /**
     * Without Flarum's "Permissions" block when no permission is registered for Feeder: it would be empty.
     */
    sections(vnode: Mithril.VnodeDOM<any, this>): ItemList<Mithril.Children>;
    content(): JSX.Element;
    /**
     * The feeds tab: the list, or one feed's form (`?tab=edit`) or items (`?tab=items`).
     */
    feedsTabContent(): Mithril.Children;
    saved(feed: Feed, close: boolean): Promise<void> | void;
    settingsContent(): Mithril.Children;
    feedsContent(): Mithril.Children;
    feedList(): Mithril.Children;
    feedRow(feed: Feed): Mithril.Children;
    /**
     * The feed's tags, sorted and colored like on the forum; a dash when it has none.
     */
    tags(feed: Feed): Mithril.Children;
    /**
     * Enables or disables the feed. Enabling it again resets its errors (see the API).
     */
    toggleFeed(feed: Feed, enabled: boolean): void;
    /**
     * The site's /favicon.ico, loaded by the admin's browser; the RSS icon when there is none.
     */
    favicon(feed: Feed): Mithril.Children;
    /**
     * Runs the feed now (`fetch`), or retries its failed items (`retry-failed`), then reports what changed.
     */
    run(feed: Feed, action: 'fetch' | 'retry-failed'): Promise<void>;
    remove(feed: Feed): void;
}
