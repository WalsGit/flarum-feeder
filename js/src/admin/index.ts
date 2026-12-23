import app from 'flarum/admin/app';

export { default as extend } from './extend';

app.initializers.add('walsgit-feeder', () => {
  const extension = app.data.extensions['walsgit-feeder'];

  // The admin search opens the settings tab: without a link, it opens the page's first tab (the feeds).
  app.generalIndex.group('walsgit-feeder', {
    label: extension.extra['flarum-extension'].title,
    icon: extension.icon!,
    link: app.route('extension', { id: 'walsgit-feeder', tab: 'settings' }),
  });
});
