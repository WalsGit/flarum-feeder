import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
/**
 * The extension page: the feeds above the usual settings.
 */
export default class FeedsPage extends ExtensionPage {
    loadingFeeds: boolean;
    /** IDs of the feeds being fetched now. */
    fetching: Set<string>;
    oninit(vnode: Mithril.Vnode<any, this>): void;
    loadFeeds(): void;
    content(vnode: Mithril.VnodeDOM<any, this>): JSX.Element;
    feedList(): Mithril.Children;
    feedRow(feed: Feed): Mithril.Children;
    edit(feed?: Feed): void;
    fetchNow(feed: Feed): void;
    remove(feed: Feed): void;
}
