import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import humanTime from 'flarum/common/utils/humanTime';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
import EditFeedPage from './EditFeedPage';
import FeedItemsPage from './FeedItemsPage';

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.feeds.${key}`, params);

type Tab = 'feeds' | 'settings' | 'edit' | 'items';

/**
 * The extension page, with a menu like walsgit/recycle-bin: the feeds, one feed's form,
 * one feed's items, and the settings. The view is kept in the URL (?tab=…&feed=…).
 */
export default class FeedsPage extends ExtensionPage {
  loadingFeeds = true;
  /** The edit/items view whose feed was loaded last (`tab:feedId`). */
  loadedView = '';
  /** IDs of the feeds being fetched now. */
  fetching = new Set<string>();

  oninit(vnode: Mithril.Vnode<any, this>) {
    super.oninit(vnode);
    this.loadFeeds();
  }

  loadFeeds() {
    this.loadingFeeds = true;

    app.store
      .find<Feed[]>('walsgit-feeder-feeds', { include: 'user' })
      .catch(() => {})
      .then(() => {
        this.loadingFeeds = false;
        m.redraw();
      });
  }

  go(tab: Tab, feed?: Feed) {
    this.loadedView = '';
    m.route.set(app.route('extension', { id: this.extension.id, tab, ...(feed ? { feed: feed.id() } : {}) }));
  }

  content(vnode: Mithril.VnodeDOM<any, this>) {
    const tab = (m.route.param('tab') as Tab) || 'feeds';

    return (
      <div className="ExtensionPage-settings Feeder">
        <div className="Feeder-menu">
          <div className="container">
            <Button className={`Button ${tab !== 'settings' ? 'item-selected' : ''}`} icon="fas fa-rss" onclick={() => this.go('feeds')}>
              {t('feeds_tab')}
            </Button>
            <Button className={`Button ${tab === 'settings' ? 'item-selected' : ''}`} icon="fas fa-cog" onclick={() => this.go('settings')}>
              {t('settings_tab')}
            </Button>
          </div>
        </div>
        <div className="container Feeder-container">{this.tabContent(tab, vnode)}</div>
      </div>
    );
  }

  tabContent(tab: Tab, vnode: Mithril.VnodeDOM<any, this>): Mithril.Children {
    if (tab === 'settings') return this.settingsContent();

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
        <FeedItemsPage feed={feed} onback={() => this.go('feeds')} />
      );
    }

    return this.feedsContent();
  }

  saved(feed: Feed, close: boolean) {
    app.alerts.show({ type: 'success' }, t('saved'));

    if (close) {
      this.go('feeds');
    } else if (!m.route.param('feed')) {
      // A new feed now has an ID: stay on its edit page.
      this.go('edit', feed);
    }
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
        <p className="helpText">{t('cron_help', { code: <code /> })}</p>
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
        <td>
          <div>
            {!feed.isEnabled() ? t('disabled') : error ? <span className="wfd-error">{t('error', { count: feed.errorCount() })}</span> : t('ok')}
          </div>
          <div className="helpText">{lastFetched ? t('last_fetched', { time: humanTime(lastFetched) }) : t('never_fetched')}</div>
          {error && <div className="helpText wfd-error">{error}</div>}
        </td>
        <td>
          <div className="wfd-items">
            <Button className="Button Button--link" onclick={() => this.go('items', feed)}>
              {t('items_link', { count: feed.itemCount() })}
            </Button>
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
            onclick={() => this.go('items', feed)}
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
            onclick={() => this.go('edit', feed)}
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
    const before = { items: feed.itemCount() - feed.failedItemCount(), failed: feed.failedItemCount() };
    this.fetching.add(feed.id()!);

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/${action}` })
      .then((payload) => {
        app.store.pushPayload(payload);
        const error = feed.lastError();
        const published = feed.itemCount() - feed.failedItemCount() - before.items;
        const failed = action === 'retry-failed' ? feed.failedItemCount() : feed.failedItemCount() - before.failed;

        app.alerts.show(
          { type: error || failed > 0 ? 'error' : 'success' },
          error ? t('fetch_failed', { error }) : t('fetch_done', { published, failed })
        );
      })
      .finally(() => {
        this.fetching.delete(feed.id()!);
        m.redraw();
      });
  }

  remove(feed: Feed) {
    if (!confirm(extractText(t('delete_confirmation', { title: feed.title() || feed.url() })))) return;

    feed.delete().then(() => m.redraw());
  }
}
