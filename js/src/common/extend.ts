import Extend from 'flarum/common/extenders';
import Feed from './models/Feed';

export default [new Extend.Store().add('walsgit-feeder-feeds', Feed)];
