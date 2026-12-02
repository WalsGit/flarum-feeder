import app from 'flarum/admin/app';
import isExtensionEnabled from 'flarum/admin/utils/isExtensionEnabled';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Select from 'flarum/common/components/Select';
import Switch from 'flarum/common/components/Switch';
import type User from 'flarum/common/models/User';
import humanTime from 'flarum/common/utils/humanTime';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import TagSelectionModal from 'ext:flarum/tags/common/components/TagSelectionModal';
import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';
import type FeedItem from '../../common/models/FeedItem';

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

  loadingItems = false;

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

    if (this.feed.exists) {
      this.loadingItems = true;
      app.store
        .find<Feed>('walsgit-feeder-feeds', this.feed.id()!, { include: 'latestItems.discussion' })
        .catch(() => {})
        .then(() => {
          this.loadingItems = false;
          m.redraw();
        });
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

    if (this.feed.exists) {
      items.add('items', this.itemsField(), 5);
    }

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

  /**
   * The forum's own tag rules (Tags settings), applied by Flarum's tag selector.
   */
  tagLimits() {
    const setting = (key: string) => parseInt(String(app.data.settings[`flarum-tags.${key}`] ?? '0'), 10) || 0;

    return {
      min: { primary: setting('min_primary_tags'), secondary: setting('min_secondary_tags') },
      max: { primary: setting('max_primary_tags'), secondary: setting('max_secondary_tags') },
    };
  }

  tagsField(): Mithril.Children {
    const selected = this.tagIds()
      .map((id: number) => app.store.getById<any>('tags', String(id)))
      .filter(Boolean);

    return (
      <div className="Form-group">
        <label>{t('tags_label')}</label>
        <div className="helpText">{t('tags_help')}</div>
        <Button className="Button EditFeedModal-tags" onclick={() => this.chooseTags(selected)}>
          {selected.length ? tagsLabel(selected) : t('choose_tags')}
        </Button>
        {selected.length === 0 && this.tagLimits().min.primary > 0 && (
          <Alert type="warning" dismissible={false}>
            {t('no_tags_warning')}
          </Alert>
        )}
      </div>
    );
  }

  chooseTags(selected: any[]) {
    app.modal.show(
      TagSelectionModal,
      {
        selectedTags: selected,
        limits: this.tagLimits(),
        requireParentTag: true,
        onsubmit: (tags: any[]) => {
          this.tagIds(tags.map((tag) => Number(tag.id())));
          m.redraw();
        },
      },
      true
    );
  }

  /**
   * The last imported items, with their discussion.
   */
  itemsField(): Mithril.Children {
    const items = (this.feed.latestItems() || []).filter(Boolean) as FeedItem[];
    const baseUrl = app.forum.attribute<string>('baseUrl');

    return (
      <div className="Form-group">
        <label>{t('latest_items_label')}</label>
        {this.loadingItems ? (
          <LoadingIndicator size="small" display="inline" />
        ) : !items.length ? (
          <div className="helpText">{t('no_items')}</div>
        ) : (
          <ul className="EditFeedModal-items">
            {items.map((item) => {
              const discussion = item.discussion();

              return (
                <li>
                  <div>
                    <span className={`EditFeedModal-itemStatus EditFeedModal-itemStatus--${item.status()}`}>{t(`status_${item.status()}`)}</span>{' '}
                    {item.url() ? (
                      <a href={item.url()!} target="_blank" rel="noopener noreferrer nofollow">
                        {item.title() || item.url()}
                      </a>
                    ) : (
                      item.title()
                    )}
                  </div>
                  <div className="helpText">
                    {item.sourcePublishedAt() && t('item_published', { time: humanTime(item.sourcePublishedAt()!) })}
                    {item.createdAt() && <> · {t('item_fetched', { time: humanTime(item.createdAt()!) })}</>}
                    {discussion && (
                      <>
                        {' · '}
                        <a href={`${baseUrl}/d/${discussion.id()}`} target="_blank" rel="noopener">
                          {t('item_discussion', { time: humanTime(discussion.createdAt()!) })}
                        </a>
                      </>
                    )}
                  </div>
                  {item.error() && <div className="helpText wfd-feed-error">{item.error()}</div>}
                </li>
              );
            })}
          </ul>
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
