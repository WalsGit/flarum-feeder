import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import mq from 'mithril-query';
import { extend } from 'flarum/common/extend';
import Extend from 'flarum/common/extenders';
import FeedsPage from '../../../src/admin/components/FeedsPage';
import '../../../src/admin/index';

beforeAll(() => bootstrapAdmin());

// The page is not mounted: only its tab logic is under test.
const page = (): FeedsPage => Object.assign(Object.create(FeedsPage.prototype), { extension: { id: 'walsgit-feeder' } });
const onTab = (tab?: string, params: Record<string, string> = {}) =>
  jest.spyOn(m.route, 'param').mockImplementation(((key?: string) => (key === 'tab' ? tab : params[key!])) as any);

afterEach(() => jest.restoreAllMocks());

describe('FeedsPage tabs', () => {
  it('lists the feeds and settings tabs in order', () => {
    const tabs = page().tabs();

    expect(tabs.toArray().map((tab) => tab.itemName)).toEqual(['feeds', 'settings']);
    expect(tabs.getPriority('feeds')).toBe(100);
    expect(tabs.getPriority('settings')).toBe(-10);
  });

  it('selects the tab in the URL, and the feeds tab by default', () => {
    onTab('settings');
    expect(page().activeTab()).toBe('settings');

    onTab(undefined);
    expect(page().activeTab()).toBe('feeds');
  });

  it('keeps the feeds tab selected in its own views', () => {
    onTab('edit', { feed: '1' });
    expect(page().activeTab()).toBe('feeds');

    onTab('items', { feed: '1' });
    expect(page().activeTab()).toBe('feeds');
  });

  it('falls back to the feeds tab for an unknown tab', () => {
    onTab('templates');
    expect(page().activeTab()).toBe('feeds');
  });

  it('lets an extension add a tab between feeds and settings', () => {
    const content = () => 'templates';
    extend(FeedsPage.prototype, 'tabs', (items) => {
      items.add('templates', { label: 'Templates', icon: 'fas fa-file-alt', content });
    });

    onTab('templates');
    const tabs = page().tabs();

    expect(tabs.toArray().map((tab) => tab.itemName)).toEqual(['feeds', 'templates', 'settings']);
    expect(page().activeTab()).toBe('templates');
    expect(tabs.get('templates').content()).toBe('templates');
  });

  it('opens a tab with extra URL parameters', () => {
    const set = jest.spyOn(m.route, 'set').mockImplementation(() => {});
    jest.spyOn(app, 'route').mockImplementation(((name: string, params: Record<string, string>) => `${name}?${new URLSearchParams(params)}`) as any);

    page().go('templates', { template: '3' });

    expect(set).toHaveBeenCalledWith('extension?template=3&id=walsgit-feeder&tab=templates');
  });
});

describe('FeedsPage settings', () => {
  it('shows and tracks a setting registered by another extension', () => {
    jest.spyOn(app, 'beforeMount').mockImplementation((callback) => callback());

    // Another extension may boot before this one.
    new Extend.Admin('walsgit-feeder')
      .setting(() => ({ setting: 'acme-templates.enabled', type: 'text', label: 'Acme' }), -10)
      .extend(app, { name: 'acme-templates', exports: {} } as any);
    new Extend.Admin()
      .setting(() => ({ setting: 'walsgit-feeder.excerpt_length', type: 'number', label: 'Excerpt' }))
      .extend(app, { name: 'walsgit-feeder', exports: {} } as any);

    app.data.settings = {} as any;
    const feeds = Object.assign(page(), { settings: {}, settingLabels: {}, refreshAfterSaving: [] }) as any;
    mq({ view: () => feeds.settingsContent() });

    expect(Object.keys(feeds.settings)).toEqual(['walsgit-feeder.excerpt_length', 'acme-templates.enabled']);

    feeds.settings['acme-templates.enabled']('1');
    expect(feeds.dirty()['acme-templates.enabled']).toBe('1');
  });
});

describe('FeedsPage permissions', () => {
  it("shows Flarum's permissions block only when a permission is registered", () => {
    jest.spyOn(FeedsPage.prototype, 'content').mockReturnValue(null as any);
    const has = jest.spyOn(app.registry, 'extensionHasPermissions').mockReturnValue(false);
    expect(page().sections({} as any).has('permissions')).toBe(false);

    has.mockReturnValue(true);
    expect(page().sections({} as any).has('permissions')).toBe(true);
  });
});

describe('Admin search', () => {
  it('opens the settings tab for a setting of Feeder', () => {
    app.data.extensions = { 'walsgit-feeder': { id: 'walsgit-feeder', icon: { name: 'fas fa-rss' }, extra: { 'flarum-extension': { title: 'Feeder' } } } } as any;
    app.initializers.get('walsgit-feeder')(app);

    expect(app.generalIndex.getGroup('walsgit-feeder')).toEqual({
      label: 'Feeder',
      icon: { name: 'fas fa-rss' },
      link: '/extension/walsgit-feeder?tab=settings',
    });
  });
});
