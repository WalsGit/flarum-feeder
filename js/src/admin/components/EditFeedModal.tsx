import app from 'flarum/admin/app';
import isExtensionEnabled from 'flarum/admin/utils/isExtensionEnabled';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Select from 'flarum/common/components/Select';
import Switch from 'flarum/common/components/Switch';
import type User from 'flarum/common/models/User';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';

export interface IEditFeedModalAttrs extends IFormModalAttrs {
  feed?: Feed;
  /** Called after a successful save. */
  onsave?: () => void;
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.edit_feed.${key}`, params);

/**
 * Creates or edits a feed. Other extensions add fields by extending `fields()`, keep
 * their per-feed options in `settings(namespace)`, and add attributes through `data()`.
 */
export default class EditFeedModal<CustomAttrs extends IEditFeedModalAttrs = IEditFeedModalAttrs> extends FormModal<CustomAttrs> {
  feed!: Feed;
  url!: Stream<string>;
  feedTitle!: Stream<string>;
  author!: Stream<string>;
  tagIds!: Stream<number[]>;
  publisher!: Stream<string>;
  intervalMinutes!: Stream<string>;
  fullContent!: Stream<boolean>;
  isEnabled!: Stream<boolean>;

  /** Per-namespace settings, sent back as `settings[namespace]` (only the namespaces used). */
  protected settingsState: Record<string, Record<string, unknown>> = {};

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.feed = this.attrs.feed || app.store.createRecord<Feed>('walsgit-feeder-feeds');

    this.url = Stream(this.feed.url() || '');
    this.feedTitle = Stream(this.feed.title() || '');
    this.author = Stream((this.feed.user() || undefined)?.username() || app.session.user?.username() || '');
    this.tagIds = Stream((this.feed.tagIds() || []).map(Number));
    this.publisher = Stream(this.feed.publisher() || 'discussion');
    this.intervalMinutes = Stream(this.feed.intervalMinutes() ? String(this.feed.intervalMinutes()) : '');
    this.fullContent = Stream(!!this.feed.fullContent());
    this.isEnabled = Stream(this.feed.exists ? !!this.feed.isEnabled() : true);

    if (this.tagsEnabled()) {
      app.store.find('tags').then(() => m.redraw());
    }
  }

  className() {
    return 'EditFeedModal Modal--medium';
  }

  title() {
    return this.feed.exists ? t('edit_title') : t('create_title');
  }

  content() {
    return (
      <div className="Modal-body">
        <Form>{this.fields().toArray()}</Form>
      </div>
    );
  }

  /**
   * A reactive object for one namespace of the feed's `settings` column.
   */
  settings(namespace: string): Record<string, unknown> {
    if (!this.settingsState[namespace]) {
      this.settingsState[namespace] = { ...(this.feed.settings()?.[namespace] || {}) };
    }

    return this.settingsState[namespace];
  }

  tagsEnabled(): boolean {
    return isExtensionEnabled('flarum-tags');
  }

  fields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'url',
      <div className="Form-group">
        <label>{t('url_label')}</label>
        <input className="FormControl" type="url" required placeholder="https://example.com/feed.xml" bidi={this.url} />
      </div>,
      100
    );

    items.add(
      'title',
      <div className="Form-group">
        <label>{t('title_label')}</label>
        <div className="helpText">{t('title_help')}</div>
        <input className="FormControl" maxlength={255} bidi={this.feedTitle} />
      </div>,
      90
    );

    items.add(
      'author',
      <div className="Form-group">
        <label>{t('author_label')}</label>
        <div className="helpText">{t('author_help')}</div>
        <input className="FormControl" required bidi={this.author} />
      </div>,
      80
    );

    if (this.tagsEnabled()) {
      items.add('tags', this.tagsField(), 70);
    }

    const publishers = app.forum.attribute<string[]>('walsgitFeederPublishers') || ['discussion'];

    if (publishers.length > 1) {
      items.add(
        'publisher',
        <div className="Form-group">
          <label>{t('publisher_label')}</label>
          <Select
            value={this.publisher()}
            onchange={this.publisher}
            options={Object.fromEntries(
              publishers.map((key) => {
                // Labels come from `<extension-id>.admin.publishers.<key>`, ours is the default.
                const label = Object.keys(app.translator.translations).find((k) => k.endsWith(`.admin.publishers.${key}`));
                return [key, label ? app.translator.trans(label, {}, true) : key];
              })
            )}
          />
        </div>,
        60
      );
    }

    items.add(
      'interval',
      <div className="Form-group">
        <label>{t('interval_label')}</label>
        <div className="helpText">{t('interval_help')}</div>
        <input className="FormControl" type="number" min={5} max={10080} bidi={this.intervalMinutes} />
      </div>,
      50
    );

    items.add(
      'fullContent',
      <div className="Form-group">
        <Switch state={this.fullContent()} onchange={this.fullContent}>
          {t('full_content_label')}
        </Switch>
        <div className="helpText">{t('full_content_help')}</div>
        {this.fullContent() && (
          <Alert type="warning" dismissible={false}>
            {t('full_content_warning')}
          </Alert>
        )}
      </div>,
      40
    );

    items.add(
      'enabled',
      <div className="Form-group">
        <Switch state={this.isEnabled()} onchange={this.isEnabled}>
          {t('enabled_label')}
        </Switch>
      </div>,
      10
    );

    items.add(
      'submit',
      <div className="Form-group Form-controls">
        <Button type="submit" className="Button Button--primary" loading={this.loading}>
          {t('submit_button')}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  tagsField(): Mithril.Children {
    const tags = app.store.all<any>('tags').sort((a, b) => (a.position() ?? 999) - (b.position() ?? 999));
    const selected: number[] = this.tagIds();

    const toggle = (id: number) => this.tagIds(selected.includes(id) ? selected.filter((i) => i !== id) : [...selected, id]);

    return (
      <div className="Form-group">
        <label>{t('tags_label')}</label>
        <div className="helpText">{t('tags_help')}</div>
        <div className="EditFeedModal-tags">
          {tags.map((tag) => (
            <label className="checkbox">
              <input type="checkbox" checked={selected.includes(Number(tag.id()))} onchange={() => toggle(Number(tag.id()))} />
              {tag.name()}
            </label>
          ))}
        </div>
        {selected.length === 0 && (
          <Alert type="warning" dismissible={false}>
            {t('no_tags_warning')}
          </Alert>
        )}
      </div>
    );
  }

  /**
   * Attributes sent on save. Extend it to add your own.
   */
  data(): Record<string, unknown> {
    const data: Record<string, unknown> = {
      url: this.url().trim(),
      title: this.feedTitle().trim() || null,
      publisher: this.publisher(),
      intervalMinutes: this.intervalMinutes() ? parseInt(this.intervalMinutes(), 10) : null,
      fullContent: this.fullContent(),
      isEnabled: this.isEnabled(),
    };

    if (this.tagsEnabled()) {
      data.tagIds = this.tagIds();
    }

    if (Object.keys(this.settingsState).length) {
      data.settings = this.settingsState;
    }

    return data;
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.loading = true;

    this.findAuthor()
      .then((user) => this.feed.save({ ...this.data(), relationships: { user } }, { errorHandler: this.onerror.bind(this) }))
      .then(() => {
        this.attrs.onsave?.();
        this.hide();
      })
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }

  findAuthor(): Promise<User> {
    const username = this.author().trim();

    return app.store.find<User>('users', username, { bySlug: true }, { errorHandler: () => {} }).catch((error) => {
      this.alertAttrs = { type: 'error', content: extractText(t('author_not_found', { username })) };
      throw error;
    });
  }
}
