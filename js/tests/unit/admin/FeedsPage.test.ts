import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';
import FeedsPage from '../../../src/admin/components/FeedsPage';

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
