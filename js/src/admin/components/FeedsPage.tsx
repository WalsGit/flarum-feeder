import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import humanTime from 'flarum/common/utils/humanTime';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
import EditFeedModal from './EditFeedModal';

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.feeds.${key}`, params);

/**
 * The extension page: the feeds above the usual settings.
 */
export default class FeedsPage extends ExtensionPage {
  loadingFeeds = true;
  tab: 'feeds' | 'settings' = 'feeds';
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

  content(vnode: Mithril.VnodeDOM<any, this>) {
    return (
      <>
        <div className="container wfd-tabs">
          {(['feeds', 'settings'] as const).map((tab) => (
            <Button className={`Button ${this.tab === tab ? 'Button--primary' : ''}`} onclick={() => (this.tab = tab)}>
              {t(`${tab}_tab`)}
            </Button>
          ))}
        </div>
        {this.tab === 'settings' ? (
          super.content(vnode)
        ) : (
          <div className="wfd-feeds">
            <div className="container">
              <p className="helpText">{t('cron_help', { code: <code /> })}</p>
              {this.feedList()}
              <Button className="Button Button--primary" icon="fas fa-plus" onclick={() => this.edit()}>
                {t('add_button')}
              </Button>
            </div>
          </div>
        )}
      </>
    );
  }

  feedList(): Mithril.Children {
    if (this.loadingFeeds) return <LoadingIndicator />;

    const feeds = app.store.all<Feed>('walsgit-feeder-feeds').filter((feed) => feed.exists);

    if (!feeds.length) return <p className="wfd-feeds-empty">{t('empty')}</p>;

    return (
      <table className="Table wfd-feeds-table">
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
      <tr className={feed.isEnabled() ? '' : 'wfd-feed--disabled'}>
        <td className="wfd-feed-name">
          {this.favicon(feed)}
          <div>
            <strong>{feed.title() || feed.url()}</strong>
            <div className="helpText wfd-feed-url">{feed.url()}</div>
          </div>
        </td>
        <td>
          <div>
            {!feed.isEnabled() ? t('disabled') : error ? <span className="wfd-feed-error">{t('error', { count: feed.errorCount() })}</span> : t('ok')}
          </div>
          <div className="helpText">{lastFetched ? t('last_fetched', { time: humanTime(lastFetched) }) : t('never_fetched')}</div>
          {error && <div className="helpText wfd-feed-error">{error}</div>}
        </td>
        <td>
          {feed.itemCount()}
          {feed.failedItemCount() > 0 && <span className="wfd-feed-error"> ({t('failed_items', { count: feed.failedItemCount() })})</span>}
          {feed.failedItemCount() > 0 && (
            <div>
              <Button
                className="Button Button--link"
                icon="fas fa-redo"
                loading={this.fetching.has(feed.id()!)}
                onclick={() => this.run(feed, 'retry-failed')}
              >
                {t('retry_button')}
              </Button>
            </div>
          )}
        </td>
        <td className="wfd-feed-actions">
          <Button
            className="Button Button--icon"
            icon="fas fa-sync"
            aria-label={extractText(t('fetch_button'))}
            title={extractText(t('fetch_button'))}
            loading={this.fetching.has(feed.id()!)}
            onclick={() => this.run(feed, 'fetch')}
          />
          <Button
            className="Button Button--icon"
            icon="fas fa-pencil-alt"
            aria-label={extractText(t('edit_button'))}
            title={extractText(t('edit_button'))}
            onclick={() => this.edit(feed)}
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

  edit(feed?: Feed) {
    app.modal.show(EditFeedModal, { feed, onsave: () => m.redraw() });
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
            onload={(e: Event) => ((e.target as HTMLElement).previousElementSibling as HTMLElement).remove()}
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
