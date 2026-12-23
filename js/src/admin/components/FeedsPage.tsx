import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Switch from 'flarum/common/components/Switch';
import isExtensionEnabled from 'flarum/admin/utils/isExtensionEnabled';
import extractText from 'flarum/common/utils/extractText';
import ItemList from 'flarum/common/utils/ItemList';
import humanTime from 'flarum/common/utils/humanTime';
import type Mithril from 'mithril';
import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import type Feed from '../../common/models/Feed';
import DeleteFeedModal from './DeleteFeedModal';
import EditFeedPage from './EditFeedPage';
import FeedItemsPage from './FeedItemsPage';

// A new vnode per render: Mithril warns when an attrs object is reused.
const schedulerDocsLink = () => <a href="https://docs.flarum.org/scheduler/#ok-lets-get-this-setup" target="_blank" rel="noopener noreferrer" />;

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.feeds.${key}`, params);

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
  loadingFeeds = true;
  /** The edit/items view whose feed was loaded last (`tab:feedId`). */
  loadedView = '';
  /** IDs of the feeds being fetched now. */
  fetching = new Set<string>();
  /** IDs of the feeds being enabled or disabled now. */
  toggling = new Set<string>();

  oninit(vnode: Mithril.Vnode<any, this>) {
    super.oninit(vnode);
    this.loadFeeds();
  }

  loadFeeds() {
    this.loadingFeeds = true;

    Promise.all([
      app.store.find<Feed[]>('walsgit-feeder-feeds', { include: 'user' }),
      // The tags column needs the tags (with their parent, to sort them like the forum does).
      this.tagsEnabled() ? (app as any).tagList?.load(['parent']) : null,
    ])
      .catch(() => {})
      .then(() => {
        this.loadingFeeds = false;
        m.redraw();
      });
  }

  tagsEnabled(): boolean {
    return isExtensionEnabled('flarum-tags');
  }

  /**
   * Opens a tab (or one of the feeds tab's views: `edit`, `items`), with extra URL parameters.
   */
  go(tab: string, params: Record<string, string> = {}) {
    this.loadedView = '';
    m.route.set(app.route('extension', { ...params, id: this.extension.id, tab }));
  }

  /**
   * The menu's tabs, keyed by the value of `?tab=`.
   */
  tabs(): ItemList<FeederTab> {
    const items = new ItemList<FeederTab>();

    items.add('feeds', { label: t('feeds_tab'), icon: 'fas fa-rss', content: () => this.feedsTabContent() }, 100);
    items.add('settings', { label: t('settings_tab'), icon: 'fas fa-cog', content: () => this.settingsContent() }, -10);

    return items;
  }

  /**
   * The key of the selected tab: the feeds tab for its own views (`edit`, `items`) and for unknown tabs.
   */
  activeTab(tabs: ItemList<FeederTab> = this.tabs()): string {
    const tab = m.route.param('tab');

    return tab && tab !== 'edit' && tab !== 'items' && tabs.has(tab) ? tab : 'feeds';
  }

  /**
   * Without Flarum's "Permissions" block when no permission is registered for Feeder: it would be empty.
   */
  sections(vnode: Mithril.VnodeDOM<any, this>) {
    const items = super.sections(vnode);

    if (!app.registry.extensionHasPermissions(this.extension.id)) items.remove('permissions');

    return items;
  }

  content() {
    const tabs = this.tabs();
    const active = this.activeTab(tabs);

    return (
      <div className="ExtensionPage-settings Feeder">
        <div className="Feeder-menu">
          <div className="container">
            {tabs.toArray().map((tab) => (
              <Button
                key={tab.itemName}
                className={`Button ${tab.itemName === active ? 'item-selected' : ''}`}
                icon={tab.icon}
                onclick={() => this.go(tab.itemName)}
              >
                {tab.label}
              </Button>
            ))}
          </div>
        </div>
        <div className="container Feeder-container">{tabs.get(active).content()}</div>
      </div>
    );
  }

  /**
   * The feeds tab: the list, or one feed's form (`?tab=edit`) or items (`?tab=items`).
   */
  feedsTabContent(): Mithril.Children {
    const tab = m.route.param('tab');
    const feedId = m.route.param('feed');

    if (tab === 'edit' && !feedId) {
      return <EditFeedPage key="new" onsave={(feed: Feed, close: boolean) => this.saved(feed, close)} oncancel={() => this.go('feeds')} />;
    }

    if ((tab === 'edit' || tab === 'items') && feedId) {
      const feed = app.store.getById<Feed>('walsgit-feeder-feeds', feedId);

      // Loads the feed with its latest items once each time this view is opened.
      if (this.loadedView !== `${tab}:${feedId}` && !this.loadingFeeds) {
        this.loadedView = `${tab}:${feedId}`;
        this.loadingFeeds = true;
        app.store
          .find<Feed>('walsgit-feeder-feeds', feedId, { include: 'user,latestItems.discussion' })
          .catch(() => {})
          .then(() => {
            this.loadingFeeds = false;
            m.redraw();
          });
      }

      if (!feed || this.loadingFeeds) return <LoadingIndicator />;

      return tab === 'edit' ? (
        <EditFeedPage key={feedId} feed={feed} onsave={(feed: Feed, close: boolean) => this.saved(feed, close)} oncancel={() => this.go('feeds')} />
      ) : (
        <FeedItemsPage
          feed={feed}
          onback={() => this.go('feeds')}
          onfetch={() =>
            this.run(feed, 'fetch').then(() => app.store.find('walsgit-feeder-feeds', feedId, { include: 'user,latestItems.discussion' }))
          }
        />
      );
    }

    return this.feedsContent();
  }

  saved(feed: Feed, close: boolean): Promise<void> | void {
    // A new feed is fetched right away, then its items are shown; the fetch reports instead of "saved".
    if (!m.route.param('feed') && feed.isEnabled()) {
      return this.run(feed, 'fetch').finally(() => this.go('items', { feed: feed.id()! }));
    }

    app.alerts.show({ type: 'success' }, t('saved'));

    // A new disabled feed cannot be fetched: back to the list.
    if (close || !m.route.param('feed')) this.go('feeds');
  }

  settingsContent(): Mithril.Children {
    const settings = app.registry.getSettings(this.extension.id) || [];

    return (
      <Form>
        {settings.map(this.buildSettingComponent.bind(this))}
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </Form>
    );
  }

  feedsContent(): Mithril.Children {
    return (
      <div className="Feeder-feeds">
        <Button className="Button Button--primary wfd-add" icon="fas fa-plus" onclick={() => this.go('edit')}>
          {t('add_button')}
        </Button>
        <p className="helpText">{t('cron_help', { a: schedulerDocsLink() })}</p>
        {!app.forum.attribute<boolean>('walsgitFeederSchedulerActive') && (
          <Alert type="warning" dismissible={false}>
            {t('scheduler_inactive', { a: schedulerDocsLink() })}
          </Alert>
        )}
        {this.feedList()}
      </div>
    );
  }

  feedList(): Mithril.Children {
    if (this.loadingFeeds) return <LoadingIndicator />;

    const feeds = app.store.all<Feed>('walsgit-feeder-feeds').filter((feed) => feed.exists);

    if (!feeds.length) return <p>{t('empty')}</p>;

    return (
      <table className="wfd-table">
        <thead>
          <tr>
            <th>{t('feed_column')}</th>
            {this.tagsEnabled() && <th>{t('tags_column')}</th>}
            <th>{t('status_column')}</th>
            <th>{t('items_column')}</th>
            <th />
          </tr>
        </thead>
        <tbody>{feeds.map((feed) => this.feedRow(feed))}</tbody>
      </table>
    );
  }

  feedRow(feed: Feed): Mithril.Children {
    const error = feed.lastError();
    const lastFetched = feed.lastFetchedAt();

    return (
      <tr className={feed.isEnabled() ? '' : 'wfd-disabled'}>
        <td>
          <div className="wfd-feed-name">
            {this.favicon(feed)}
            <div>
              <strong>{feed.title() || feed.url()}</strong>
              <div className="helpText wfd-feed-url">{feed.url()}</div>
            </div>
          </div>
        </td>
        {this.tagsEnabled() && <td>{this.tags(feed)}</td>}
        <td>
          {/* The switch's label is the feed's state. */}
          <Switch state={!!feed.isEnabled()} loading={this.toggling.has(feed.id()!)} onchange={(enabled: boolean) => this.toggleFeed(feed, enabled)}>
            {!feed.isEnabled() ? t('disabled') : error ? <span className="wfd-error">{t('error', { count: feed.errorCount() })}</span> : t('ok')}
          </Switch>
          <div className="helpText">{lastFetched ? t('last_fetched', { time: humanTime(lastFetched) }) : t('never_fetched')}</div>
          {error && <div className="helpText wfd-error">{error}</div>}
        </td>
        <td>
          <div className="wfd-items">
            <Button className="Button Button--link" onclick={() => this.go('items', { feed: feed.id()! })}>
              {t('items_link', { count: feed.itemCount() })}
            </Button>
            {feed.pendingItemCount() > 0 && (
              <Button className="Button Button--link" icon="fas fa-hourglass-half" onclick={() => this.go('items', { feed: feed.id()! })}>
                {t('pending_items', { count: feed.pendingItemCount() })}
              </Button>
            )}
            {feed.failedItemCount() > 0 && [
              <span className="wfd-error">
                <i className="fas fa-exclamation-triangle" aria-hidden="true" /> {t('failed_items', { count: feed.failedItemCount() })}
              </span>,
              <Button
                className="Button Button--link"
                icon="fas fa-redo"
                loading={this.fetching.has(feed.id()!)}
                disabled={!feed.isEnabled()}
                onclick={() => this.run(feed, 'retry-failed')}
              >
                {t('retry_button')}
              </Button>,
            ]}
          </div>
        </td>
        <td className="wfd-actions">
          <Button
            className="Button Button--icon"
            icon="fas fa-list"
            aria-label={extractText(t('items_button'))}
            title={extractText(t('items_button'))}
            onclick={() => this.go('items', { feed: feed.id()! })}
          />
          <Button
            className="Button Button--icon"
            icon="fas fa-sync"
            aria-label={extractText(t('fetch_button'))}
            title={extractText(t('fetch_button'))}
            loading={this.fetching.has(feed.id()!)}
            disabled={!feed.isEnabled()}
            onclick={() => this.run(feed, 'fetch')}
          />
          <Button
            className="Button Button--icon"
            icon="fas fa-pencil-alt"
            aria-label={extractText(t('edit_button'))}
            title={extractText(t('edit_button'))}
            onclick={() => this.go('edit', { feed: feed.id()! })}
          />
          <Button
            className="Button Button--icon Button--danger"
            icon="fas fa-trash-alt"
            aria-label={extractText(t('delete_button'))}
            title={extractText(t('delete_button'))}
            onclick={() => this.remove(feed)}
          />
        </td>
      </tr>
    );
  }

  /**
   * The feed's tags, sorted and colored like on the forum; a dash when it has none.
   */
  tags(feed: Feed): Mithril.Children {
    const tags = (feed.tagIds() || []).map((id) => app.store.getById('tags', String(id))).filter(Boolean);

    return tags.length ? tagsLabel(tags) : '–';
  }

  /**
   * Enables or disables the feed. Enabling it again resets its errors (see the API).
   */
  toggleFeed(feed: Feed, enabled: boolean) {
    this.toggling.add(feed.id()!);

    feed
      .save({ isEnabled: enabled })
      .catch(() => {})
      .finally(() => {
        this.toggling.delete(feed.id()!);
        m.redraw();
      });
  }

  /**
   * The site's /favicon.ico, loaded by the admin's browser; the RSS icon when there is none.
   */
  favicon(feed: Feed): Mithril.Children {
    let origin = '';

    try {
      origin = new URL(feed.url()).origin;
    } catch {
      // Invalid URL: the fallback icon is shown.
    }

    return (
      <span className="wfd-favicon">
        <i className="fas fa-rss" aria-hidden="true" />
        {origin && (
          <img
            src={`${origin}/favicon.ico`}
            alt=""
            loading="lazy"
            referrerpolicy="no-referrer"
            onload={(e: Event) => ((e.target as HTMLElement).previousElementSibling as HTMLElement | null)?.remove()}
            onerror={(e: Event) => (e.target as HTMLElement).remove()}
          />
        )}
      </span>
    );
  }

  /**
   * Runs the feed now (`fetch`), or retries its failed items (`retry-failed`), then reports what changed.
   */
  run(feed: Feed, action: 'fetch' | 'retry-failed') {
    this.fetching.add(feed.id()!);

    return app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/${action}` })
      .then((payload) => {
        app.store.pushPayload(payload);
        const error = feed.lastError();
        const { published, failed, pending, deferred } = payload.data.attributes.run;

        app.alerts.show(
          { type: error || failed > 0 ? 'error' : 'success' },
          error
            ? t('fetch_failed', { error })
            : feed.autoPublish()
            ? t('fetch_done', { published, deferred, failed })
            : t('fetch_done_manual', { pending, failed })
        );
      })
      .finally(() => {
        this.fetching.delete(feed.id()!);
        m.redraw();
      });
  }

  remove(feed: Feed) {
    app.modal.show(DeleteFeedModal, { feed, ondelete: () => m.redraw() });
  }
}
