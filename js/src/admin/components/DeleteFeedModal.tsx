import app from 'flarum/admin/app';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import type RequestError from 'flarum/common/utils/RequestError';
import type Feed from '../../common/models/Feed';

export interface IDeleteFeedModalAttrs extends IFormModalAttrs {
  feed: Feed;
  ondelete?: () => void;
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.delete_feed.${key}`, params);

/**
 * Confirms a feed deletion, optionally with the discussions it created.
 */
export default class DeleteFeedModal extends FormModal<IDeleteFeedModalAttrs> {
  deleteDiscussions = false;

  className() {
    return 'Modal--small';
  }

  title() {
    return t('title');
  }

  content() {
    const feed = this.attrs.feed;
    const count = feed.discussionCount() || 0;

    return (
      <div className="Modal-body">
        <div className="Form">
          <p>{t('confirmation', { title: feed.title() || feed.url() })}</p>
          {count > 0 && (
            <div className="Form-group">
              <label className="checkbox">
                <input
                  type="checkbox"
                  checked={this.deleteDiscussions}
                  onchange={(e: Event) => (this.deleteDiscussions = (e.target as HTMLInputElement).checked)}
                />
                {t('delete_discussions_label', { count })}
              </label>
            </div>
          )}
          {this.deleteDiscussions && (
            <Alert type="error" dismissible={false}>
              {t('delete_discussions_warning')}
            </Alert>
          )}
          <div className="Form-group">
            <Button className="Button Button--danger Button--block" type="submit" loading={this.loading}>
              {t('submit_button')}
            </Button>
          </div>
        </div>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.loading = true;

    this.attrs.feed
      .delete({}, this.deleteDiscussions ? { params: { deleteDiscussions: 1 } } : {})
      .then(() => {
        this.hide();
        this.attrs.ondelete?.();
      })
      .catch((error: RequestError) => {
        this.loading = false;
        this.onerror(error);
      });
  }
}
