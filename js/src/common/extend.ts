import Extend from 'flarum/common/extenders';
import Feed from './models/Feed';
import FeedItem from './models/FeedItem';

export default [new Extend.Store().add('walsgit-feeder-feeds', Feed).add('walsgit-feeder-items', FeedItem)];
