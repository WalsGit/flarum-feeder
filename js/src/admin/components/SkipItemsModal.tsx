import app from 'flarum/admin/app';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import type RequestError from 'flarum/common/utils/RequestError';
import type Feed from '../../common/models/Feed';

export interface ISkipItemsModalAttrs extends IFormModalAttrs {
  feed: Feed;
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.skip_items.${key}`, params);

/**
 * Confirms skipping all the pending items of a feed, then reloads its items.
 */
export default class SkipItemsModal extends FormModal<ISkipItemsModalAttrs> {
  className() {
    return 'Modal--small';
  }

  title() {
    return t('title');
  }

  content() {
    return (
      <div className="Modal-body">
        <div className="Form">
          <p>{t('confirmation', { count: this.attrs.feed.pendingItemCount() })}</p>
          <div className="Form-group">
            <Button className="Button Button--primary Button--block" type="submit" loading={this.loading}>
              {t('submit_button')}
            </Button>
          </div>
        </div>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    const feed = this.attrs.feed;
    this.loading = true;

    app
      .request<any>({ method: 'POST', url: `${app.forum.attribute('apiUrl')}/walsgit-feeder-feeds/${feed.id()}/skip-pending` })
      .then(() => app.store.find('walsgit-feeder-feeds', feed.id()!, { include: 'user,latestItems.discussion' }))
      .then(() => this.hide())
      .catch((error: RequestError) => {
        this.loading = false;
        this.onerror(error);
      });
  }
}
