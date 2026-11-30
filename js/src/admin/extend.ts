import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import commonExtend from '../common/extend';
import FeedsPage from './components/FeedsPage';

const t = (key: string) => app.translator.trans(`walsgit-feeder.admin.settings.${key}`);

export default [
  ...commonExtend,

  new Extend.Admin()
    .page(FeedsPage)
    .setting(() => ({
      setting: 'walsgit-feeder.excerpt_length',
      type: 'number',
      min: 50,
      label: t('excerpt_length_label'),
      help: t('excerpt_length_help'),
    }))
    .setting(() => ({
      setting: 'walsgit-feeder.default_interval_minutes',
      type: 'number',
      min: 5,
      label: t('default_interval_label'),
      help: t('default_interval_help'),
    }))
    .setting(() => ({ setting: 'walsgit-feeder.max_items_per_run', type: 'number', min: 1, label: t('max_items_label'), help: t('max_items_help') })),
];
