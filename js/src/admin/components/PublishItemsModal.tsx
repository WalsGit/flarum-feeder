import app from 'flarum/admin/app';
import type Mithril from 'mithril';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';

export interface IPublishItemsModalAttrs extends IFormModalAttrs {
  feed: Feed;
  /** One item (pending or skipped); all pending items when left out. */
  item?: FeedItem;
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.publish_items.${key}`, params);

/**
 * Manual publishing: confirms which date the discussions get, publishes (the feed is read again), then reports.
 */
export default class PublishItemsModal extends FormModal<IPublishItemsModalAttrs> {
  useItemDate = false;

  className() {
    return 'Modal--small';
  }

  title() {
    return t('title');
  }

  content() {
    return (
      <div className="Modal-body">
        <div className="Form">{this.fields().toArray()}</div>
      </div>
    );
  }

  /**
   * Other extensions add or remove fields by extending this (see docs/EXTENSION-API.md).
   */
  fields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { feed, item } = this.attrs;
    const radio = (value: boolean, label: Mithril.Children) => (
      <label className="checkbox">
        <input type="radio" name="wfd-date" checked={this.useItemDate === value} onchange={() => (this.useItemDate = value)} />
        {label}
      </label>
    );

    items.add(
      'confirm',
      <p>{item ? t('confirm_one', { title: item.title() || item.url() }) : t('confirm_all', { count: feed.pendingItemCount() })}</p>,
      100
    );

    // Without this field, the items are published with the current date.
    items.add(
      'date',
      <div className="Form-group">
        {radio(false, t('date_now'))}
        {radio(true, t('date_item'))}
        <div className="helpText">{t('date_help')}</div>
      </div>,
      50
    );

    items.add(
      'submit',
      <div className="Form-group">
        <Button className="Button Button--primary Button--block" type="submit" loading={this.loading}>
          {t('submit_button')}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    const { feed, item } = this.attrs;
    const params = new URLSearchParams();
    if (item) params.set('itemId', item.id()!);
    if (this.useItemDate) params.set('useItemDate', '1');

    this.loading = true;

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/publish-pending?${params}` })
      .then((payload) =>
        app.store.find('walsgit-feeder-feeds', feed.id()!, { include: 'user,latestItems.discussion' }).then(() => payload.data.attributes.run)
      )
      .then(({ published, failed, filtered, gone }) => {
        this.hide();

        if (item) {
          // An item not found in the feed keeps its status.
          const status = item.status();
          const message =
            status === 'published'
              ? t('done_one')
              : status === 'failed'
              ? t('failed_one')
              : status === 'filtered'
              ? t('filtered_one', { reason: item.error() })
              : t('gone_one');
          app.alerts.show({ type: status === 'published' ? 'success' : 'error' }, message);

          return;
        }

        app.alerts.show({ type: failed || gone ? 'error' : 'success' }, [
          t('done_all', { published, failed }),
          filtered > 0 ? [' ', t('filtered_all', { count: filtered })] : null,
          gone > 0 ? [' ', t('gone_all', { count: gone })] : null,
        ]);
      })
      .catch((error: RequestError) => {
        this.loading = false;
        this.onerror(error);
      });
  }
}
