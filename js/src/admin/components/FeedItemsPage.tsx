import app from 'flarum/admin/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import humanTime from 'flarum/common/utils/humanTime';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';

export interface IFeedItemsPageAttrs extends ComponentAttrs {
  feed: Feed;
  onback?: () => void;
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
        <p className="helpText">{t('help')}</p>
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
                    <td className={`wfd-status wfd-status--${item.status()}`}>{t(`status_${item.status()}`)}</td>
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
}
