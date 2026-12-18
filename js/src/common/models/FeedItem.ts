import Model from 'flarum/common/Model';
import type Discussion from 'flarum/common/models/Discussion';

/**
 * An imported feed item, loaded as a feed's `latestItems` (admin only).
 */
export default class FeedItem extends Model {
  title() {
    return Model.attribute<string | null>('title').call(this);
  }
  url() {
    return Model.attribute<string | null>('url').call(this);
  }
  status() {
    return Model.attribute<'pending' | 'published' | 'filtered' | 'failed'>('status').call(this);
  }
  error() {
    return Model.attribute<string | null>('error').call(this);
  }
  sourcePublishedAt() {
    return Model.attribute('sourcePublishedAt', Model.transformDate).call(this);
  }
  /** Set when an extension deferred the item's publication. */
  publishAfter() {
    return Model.attribute('publishAfter', Model.transformDate).call(this);
  }
  createdAt() {
    return Model.attribute('createdAt', Model.transformDate).call(this);
  }
  discussion() {
    return Model.hasOne<Discussion>('discussion').call(this);
  }
}
