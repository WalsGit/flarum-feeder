import app from 'flarum/admin/app';
import type Mithril from 'mithril';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import humanTime from 'flarum/common/utils/humanTime';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';
import PublishItemsModal from './PublishItemsModal';
import SkipItemsModal from './SkipItemsModal';

export interface IFeedItemsPageAttrs extends ComponentAttrs {
  feed: Feed;
  onback?: () => void;
  /** Fetches the feed now, reports the result and reloads its items. */
  onfetch: () => Promise<unknown>;
}

/** The URL if it is http(s), else null (the server already keeps only those: defense in depth). */
const safeUrl = (url: string | null): string | null => {
  try {
    return url && ['http:', 'https:'].includes(new URL(url).protocol) ? url : null;
  } catch {
    return null;
  }
};

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.items.${key}`, params);

/**
 * The last items imported from one feed, with the discussion each one became.
 */
export default class FeedItemsPage extends Component<IFeedItemsPageAttrs> {
  /** ID of the item being retried or skipped. */
  retrying: string | null = null;
  fetching = false;

  view() {
    const feed = this.attrs.feed;
    const items = (feed.latestItems() || []).filter(Boolean) as FeedItem[];
    const baseUrl = app.forum.attribute<string>('baseUrl');

    return (
      <div className="FeedItemsPage">
        <Button className="Button Button--link wfd-back" icon="fas fa-arrow-left" onclick={() => this.attrs.onback?.()}>
          {t('back_button')}
        </Button>
        <h3>{t('title', { feed: feed.title() || feed.url() })}</h3>
        <div className="wfd-items-header">
          <p className="helpText">{t('help')}</p>
          <div className="wfd-items-buttons">
            <Button
              className="Button"
              icon="fas fa-sync"
              loading={this.fetching}
              disabled={!feed.isEnabled() || this.busy()}
              onclick={() => this.fetch()}
            >
              {app.translator.trans('walsgit-feeder.admin.feeds.fetch_button')}
            </Button>
            {feed.pendingItemCount() > 0 && [
              <Button className="Button" icon="fas fa-ban" disabled={this.busy()} onclick={() => app.modal.show(SkipItemsModal, { feed })}>
                {t('skip_all_button', { count: feed.pendingItemCount() })}
              </Button>,
              <Button
                className="Button Button--primary"
                icon="fas fa-paper-plane"
                disabled={!feed.isEnabled() || this.busy()}
                onclick={() => app.modal.show(PublishItemsModal, { feed })}
              >
                {t('publish_all_button', { count: feed.pendingItemCount() })}
              </Button>,
            ]}
          </div>
        </div>
        {!items.length ? (
          <p>{t('empty')}</p>
        ) : (
          <table className="wfd-table">
            <thead>
              <tr>
                <th>{t('item_column')}</th>
                <th>{t('status_column')}</th>
                <th>{t('published_column')}</th>
                <th>{t('fetched_column')}</th>
                <th>{t('discussion_column')}</th>
                <th>{t('actions_column')}</th>
              </tr>
            </thead>
            <tbody>
              {items.map((item) => {
                const discussion = item.discussion();

                return (
                  <tr>
                    <td>
                      {safeUrl(item.url()) ? (
                        <a href={safeUrl(item.url())!} target="_blank" rel="noopener noreferrer nofollow">
                          {item.title() || item.url()}
                        </a>
                      ) : (
                        item.title()
                      )}
                      {item.error() && <div className="helpText wfd-error">{item.error()}</div>}
                    </td>
                    <td className={`wfd-status wfd-status--${item.status()}`}>
                      {t(`status_${item.status()}`)}
                      {item.status() === 'pending' && feed.autoPublish() && item.publishAfter() && (
                        <div className="helpText">{t('scheduled', { date: dayjs(item.publishAfter()).format('LLL') })}</div>
                      )}
                    </td>
                    <td>{item.sourcePublishedAt() ? humanTime(item.sourcePublishedAt()!) : '–'}</td>
                    <td>{item.createdAt() ? humanTime(item.createdAt()!) : '–'}</td>
                    <td>
                      {discussion ? (
                        <a href={`${baseUrl}/d/${discussion.id()}`} target="_blank" rel="noopener">
                          {t('discussion_link', { time: humanTime(discussion.createdAt()!) })}
                        </a>
                      ) : (
                        '–'
                      )}
                    </td>
                    <td className="wfd-item-actions">{this.actions(item)}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        )}
        <Button className="Button" icon="fas fa-arrow-left" onclick={() => this.attrs.onback?.()}>
          {t('back_button')}
        </Button>
      </div>
    );
  }

  /**
   * The buttons of one item: publish or skip a pending one, publish a skipped one, retry a failed one.
   */
  actions(item: FeedItem): Mithril.Children {
    const feed = this.attrs.feed;
    const busy = this.busy();
    const status = item.status();

    return [
      ['pending', 'skipped'].includes(status) && (
        <Button
          className="Button Button--link"
          icon="fas fa-paper-plane"
          disabled={!feed.isEnabled() || busy}
          onclick={() => app.modal.show(PublishItemsModal, { feed, item })}
        >
          {t('publish_button')}
        </Button>
      ),
      status === 'pending' && (
        <Button
          className="Button Button--link"
          icon="fas fa-ban"
          loading={this.retrying === item.id()}
          disabled={busy}
          onclick={() => this.skip(item)}
        >
          {t('skip_button')}
        </Button>
      ),
      status === 'failed' && (
        <Button
          className="Button Button--link"
          icon="fas fa-redo"
          loading={this.retrying === item.id()}
          disabled={!feed.isEnabled() || (busy && this.retrying !== item.id())}
          onclick={() => this.retry(item)}
        >
          {t('retry_button')}
        </Button>
      ),
    ];
  }

  /** Whether a request of this page is running: one at a time. */
  busy(): boolean {
    return this.fetching || this.retrying !== null;
  }

  fetch() {
    this.fetching = true;

    this.attrs.onfetch().finally(() => {
      this.fetching = false;
      m.redraw();
    });
  }

  /**
   * Skips one pending item: it is not published (unless published on its own later).
   */
  skip(item: FeedItem) {
    const feed = this.attrs.feed;
    this.retrying = item.id()!;

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/skip-pending?itemId=${item.id()}` })
      .then(() => app.store.find('walsgit-feeder-feeds', feed.id()!, { include: 'user,latestItems.discussion' }))
      .finally(() => {
        this.retrying = null;
        m.redraw();
      });
  }

  /**
   * Retries one failed item (the feed is run again), then reloads the list.
   */
  retry(item: FeedItem) {
    const feed = this.attrs.feed;
    const { url, title } = { url: item.url(), title: item.title() };
    this.retrying = item.id()!;

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/retry-failed?itemId=${item.id()}` })
      .then(() => app.store.find('walsgit-feeder-feeds', feed.id()!, { include: 'user,latestItems.discussion' }))
      .then(() => {
        // The retried item comes back as a new row: find it again by its link and title.
        const error = feed.lastError();
        const again = ((feed.latestItems() || []) as FeedItem[]).find((i) => i && i.url() === url && i.title() === title);
        const message = error
          ? t('retry_failed', { error })
          : !again
          ? t('retry_gone')
          : again.status() === 'published'
          ? t('retry_done')
          : t('retry_still_failed');

        app.alerts.show({ type: again?.status() === 'published' ? 'success' : 'error' }, message);
      })
      .finally(() => {
        this.retrying = null;
        m.redraw();
      });
  }
}
