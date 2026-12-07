import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import commonExtend from '../common/extend';
import FeedsPage from './components/FeedsPage';
import DefaultAuthorSetting from './components/DefaultAuthorSetting';

const t = (key: string) => app.translator.trans(`walsgit-feeder.admin.settings.${key}`);

export default [
  ...commonExtend,

  new Extend.Admin()
    .page(FeedsPage)
    .setting(
      () =>
        function (this: any) {
          return m(DefaultAuthorSetting, { stream: this.setting('walsgit-feeder.default_user_id') });
        },
      100
    )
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
    .setting(() => ({
      setting: 'walsgit-feeder.first_run_max_items',
      type: 'number',
      min: 1,
      label: t('first_run_max_items_label'),
      help: t('first_run_max_items_help'),
    }))
    .setting(() => ({ setting: 'walsgit-feeder.max_items_per_run', type: 'number', min: 1, label: t('max_items_label'), help: t('max_items_help') }))
    .setting(() => ({
      setting: 'walsgit-feeder.backoff_max_hours',
      type: 'number',
      min: 0,
      label: t('backoff_max_hours_label'),
      help: t('backoff_max_hours_help'),
    }))
    .setting(() => ({
      setting: 'walsgit-feeder.disable_after_errors',
      type: 'number',
      min: 0,
      label: t('disable_after_errors_label'),
      help: t('disable_after_errors_help'),
    }))
    .setting(() => ({ setting: 'walsgit-feeder.error_log', type: 'boolean', label: t('error_log_label'), help: t('error_log_help') })),
];
