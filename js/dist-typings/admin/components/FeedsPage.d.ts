import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
type Tab = 'feeds' | 'settings' | 'edit' | 'items';
/**
 * The extension page, with a menu like walsgit/recycle-bin: the feeds, one feed's form,
 * one feed's items, and the settings. The view is kept in the URL (?tab=…&feed=…).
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
    go(tab: Tab, feed?: Feed): void;
    content(vnode: Mithril.VnodeDOM<any, this>): JSX.Element;
    tabContent(tab: Tab, vnode: Mithril.VnodeDOM<any, this>): Mithril.Children;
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
export {};
