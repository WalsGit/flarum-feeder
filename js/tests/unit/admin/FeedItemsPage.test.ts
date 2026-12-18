import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import mq from 'mithril-query';
import Feed from '../../../src/common/models/Feed';
import FeedItem from '../../../src/common/models/FeedItem';
import FeedItemsPage from '../../../src/admin/components/FeedItemsPage';

beforeAll(() => {
  bootstrapAdmin();
  app.store.models['walsgit-feeder-feeds'] = Feed;
  app.store.models['walsgit-feeder-items'] = FeedItem;
  app.forum = app.store.pushPayload({ data: { type: 'forums', id: '1', attributes: { baseUrl: 'http://localhost', apiUrl: 'http://localhost/api' } } } as any) as any;
});

const render = (autoPublish: boolean) => {
  app.store.pushPayload({
    data: {
      type: 'walsgit-feeder-feeds',
      id: autoPublish ? '1' : '2',
      attributes: { url: 'https://example.com/feed', autoPublish, isEnabled: true, pendingItemCount: 2 },
      relationships: {
        latestItems: {
          data: [
            { type: 'walsgit-feeder-items', id: '1' },
            { type: 'walsgit-feeder-items', id: '2' },
          ],
        },
      },
    },
    included: [
      { type: 'walsgit-feeder-items', id: '1', attributes: { title: 'Deferred', status: 'pending', publishAfter: '2026-12-18T12:30:00+00:00' } },
      { type: 'walsgit-feeder-items', id: '2', attributes: { title: 'Waiting', status: 'pending', publishAfter: null } },
    ],
  } as any);

  return mq(FeedItemsPage, { feed: app.store.getById('walsgit-feeder-feeds', autoPublish ? '1' : '2'), onfetch: () => Promise.resolve() });
};

describe('FeedItemsPage', () => {
  it('shows when a deferred item of an automatic feed will be published', () => {
    const page = render(true);

    expect(page.find('.wfd-status--pending .helpText')).toHaveLength(1);
    page.should.contain('walsgit-feeder.admin.items.scheduled');
  });

  it('shows no date for a manual feed', () => {
    render(false).should.not.have('.wfd-status--pending .helpText');
  });
});
