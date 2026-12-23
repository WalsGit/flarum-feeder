import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import mq from 'mithril-query';
import Feed from '../../../src/common/models/Feed';
import EditFeedPage from '../../../src/admin/components/EditFeedPage';

const user = (id: string, groups?: string[]) => ({
  type: 'users',
  id,
  attributes: { username: `user${id}`, displayName: `user${id}` },
  ...(groups && { relationships: { groups: { data: groups.map((group) => ({ type: 'groups', id: group })) } } }),
});

/** The members the fake API knows; the others are a 404. */
let members: Record<string, any>;
let find: any;

const flush = () => new Promise((resolve) => setTimeout(resolve));

beforeAll(() => {
  bootstrapAdmin();
  app.store.models['walsgit-feeder-feeds'] = Feed;
});

beforeEach(() => {
  app.store.data = {} as any;
  app.forum = app.store.pushPayload({
    data: { type: 'forums', id: '1', attributes: { apiUrl: 'http://localhost/api', walsgitFeederMainAdminId: '1' } },
  } as any) as any;
  app.store.pushPayload({ data: ['1', '4'].map((id) => ({ type: 'groups', id, attributes: { nameSingular: id } })) } as any);
  app.data.settings = { extensions_enabled: '[]' } as any;
  members = { '1': user('1', ['1']), '2': user('2', ['4']), '3': user('3', []) };
  find = jest.spyOn(app.store, 'find').mockImplementation((async (type: string, id: string, query: any, options: any) => {
    await null;
    if (!members[id]) {
      const error = { status: 404 };
      options.errorHandler(error);
      throw error;
    }

    return app.store.pushPayload({ data: members[id] } as any);
  }) as any);
});

afterEach(() => jest.restoreAllMocks());

/** Mounts the form for a feed with this author, served without its groups like the feeds API does. */
const open = (authorId?: string): EditFeedPage => {
  app.store.pushPayload({
    data: {
      type: 'walsgit-feeder-feeds',
      id: '1',
      attributes: { url: 'https://example.com/feed' },
      relationships: { user: { data: authorId ? { type: 'users', id: authorId } : null } },
    },
    included: authorId ? [user(authorId)] : [],
  } as any);

  let page!: EditFeedPage;
  const feed = app.store.getById<Feed>('walsgit-feeder-feeds', '1');
  mq({ view: () => m(EditFeedPage, { feed, oninit: (vnode: any) => (page = vnode.state) }) });

  return page;
};

describe('EditFeedPage.effectiveAuthor', () => {
  it("is the feed's author, once their groups are loaded", async () => {
    const page = open('2');
    expect(page.effectiveAuthor()).toBeNull();

    await flush();
    expect(page.effectiveAuthor()?.id()).toBe('2');
    expect((page.effectiveAuthor()!.groups() as any[]).map((group) => group.id())).toEqual(['4']);
  });

  it('follows the member chosen in the form', async () => {
    const page = open('2');
    await flush();

    page.author(app.store.pushPayload({ data: members['3'] } as any) as any);
    expect(page.effectiveAuthor()?.id()).toBe('3');
    expect(page.effectiveAuthor()!.groups()).toEqual([]);

    page.author(null);
    expect(page.effectiveAuthor()?.id()).toBe('1');
  });

  it('is the default author when the feed has none', async () => {
    app.data.settings['walsgit-feeder.default_user_id'] = '2';
    const page = open();
    expect(page.effectiveAuthor()).toBeNull();

    await flush();
    expect(page.effectiveAuthor()?.id()).toBe('2');
  });

  it('is the main admin when there is no default author', async () => {
    const page = open();
    await flush();

    expect(page.effectiveAuthor()?.id()).toBe('1');
  });

  it('is the main admin when the default author was deleted', async () => {
    app.data.settings['walsgit-feeder.default_user_id'] = '9';
    const page = open();
    await flush();

    expect(page.effectiveAuthor()?.id()).toBe('1');
  });

  it('stays null when the default author cannot be loaded for another reason', async () => {
    app.data.settings['walsgit-feeder.default_user_id'] = '2';
    find.mockImplementation(async (type: string, id: string, query: any, options: any) => {
      if (id === '2') {
        const error = { status: 500 };
        // false = Flarum shows its error alert.
        expect(options.errorHandler(error)).toBe(false);
        throw error;
      }

      return app.store.pushPayload({ data: members[id] } as any);
    });
    const page = open();
    await flush();

    expect(page.effectiveAuthor()).toBeNull();
  });

  it('does not load again a member whose groups are known', async () => {
    app.store.pushPayload({ data: members['1'] } as any);
    app.store.pushPayload({ data: members['2'] } as any);
    const page = open('2');

    expect(page.effectiveAuthor()?.id()).toBe('2');
    expect(find).not.toHaveBeenCalled();
  });
});
