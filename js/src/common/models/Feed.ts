import Model from 'flarum/common/Model';
import type User from 'flarum/common/models/User';
import type FeedItem from './FeedItem';

/**
 * A feed, as served by the admin-only `walsgit-feeder-feeds` API resource.
 */
export default class Feed extends Model {
  url() {
    return Model.attribute<string>('url').call(this);
  }
  title() {
    return Model.attribute<string | null>('title').call(this);
  }
  tagIds() {
    return Model.attribute<number[] | null>('tagIds').call(this);
  }
  publisher() {
    return Model.attribute<string>('publisher').call(this);
  }
  isEnabled() {
    return Model.attribute<boolean>('isEnabled').call(this);
  }
  useItemDate() {
    return Model.attribute<boolean>('useItemDate').call(this);
  }
  autoPublish() {
    return Model.attribute<boolean>('autoPublish').call(this);
  }

  futureItemsOnly() {
    return Model.attribute<boolean>('futureItemsOnly').call(this);
  }
  initialItems() {
    return Model.attribute<number>('initialItems').call(this);
  }
  fullContent() {
    return Model.attribute<boolean>('fullContent').call(this);
  }
  intervalMinutes() {
    return Model.attribute<number | null>('intervalMinutes').call(this);
  }
  settings() {
    return Model.attribute<Record<string, Record<string, unknown>>>('settings').call(this);
  }
  lastFetchedAt() {
    return Model.attribute('lastFetchedAt', Model.transformDate).call(this);
  }
  nextFetchAt() {
    return Model.attribute('nextFetchAt', Model.transformDate).call(this);
  }
  lastError() {
    return Model.attribute<string | null>('lastError').call(this);
  }
  errorCount() {
    return Model.attribute<number>('errorCount').call(this);
  }
  itemCount() {
    return Model.attribute<number>('itemCount').call(this);
  }
  failedItemCount() {
    return Model.attribute<number>('failedItemCount').call(this);
  }
  publishedItemCount() {
    return Model.attribute<number>('publishedItemCount').call(this);
  }
  pendingItemCount() {
    return Model.attribute<number>('pendingItemCount').call(this);
  }

  discussionCount() {
    return Model.attribute<number>('discussionCount').call(this);
  }
  latestItems() {
    return Model.hasMany<FeedItem>('latestItems').call(this);
  }
  user() {
    return Model.hasOne<User>('user').call(this);
  }
}
