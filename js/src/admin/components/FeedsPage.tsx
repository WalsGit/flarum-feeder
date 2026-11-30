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
        <div className="FeederFeeds wfd-feeds">
          <div className="container">
            <h3 className="ExtensionPage-subHeader">{t('heading')}</h3>
            <p className="helpText">{t('cron_help', { code: <code /> })}</p>
            {this.feedList()}
            <Button className="Button Button--primary" icon="fas fa-plus" onclick={() => this.edit()}>
              {t('add_button')}
            </Button>
          </div>
        </div>
        {super.content(vnode)}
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
        <td>
          <strong>{feed.title() || feed.url()}</strong>
          <div className="helpText wfd-feed-url">{feed.url()}</div>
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
        </td>
        <td className="wfd-feed-actions">
          <Button
            className="Button Button--icon"
            icon="fas fa-sync"
            aria-label={extractText(t('fetch_button'))}
            title={extractText(t('fetch_button'))}
            loading={this.fetching.has(feed.id()!)}
            onclick={() => this.fetchNow(feed)}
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

  fetchNow(feed: Feed) {
    this.fetching.add(feed.id()!);

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/fetch` })
      .then((payload) => {
        app.store.pushPayload(payload);
        const updated = app.store.getById<Feed>('walsgit-feeder-feeds', feed.id()!);
        app.alerts.show(
          { type: updated?.lastError() ? 'error' : 'success' },
          updated?.lastError() ? t('fetch_failed', { error: updated.lastError() }) : t('fetch_done')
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
