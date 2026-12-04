import app from 'flarum/admin/app';
import isExtensionEnabled from 'flarum/admin/utils/isExtensionEnabled';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Form from 'flarum/common/components/Form';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Select from 'flarum/common/components/Select';
import Switch from 'flarum/common/components/Switch';
import type User from 'flarum/common/models/User';
import Avatar from 'flarum/common/components/Avatar';
import UserSelectionModal from 'flarum/common/components/UserSelectionModal';
import username from 'flarum/common/helpers/username';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import extractText from 'flarum/common/utils/extractText';
import FormGroup from 'flarum/common/components/FormGroup';
import type Mithril from 'mithril';
import type Feed from '../../common/models/Feed';

export interface IEditFeedPageAttrs extends ComponentAttrs {
  /** The feed to edit; a new one is created when missing. */
  feed?: Feed;
  /** Called with the saved feed; `close` when the admin chose "Save & close". */
  onsave?: (feed: Feed, close: boolean) => void;
  oncancel?: () => void;
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.edit_feed.${key}`, params);

/**
 * Creates or edits a feed. Other extensions add fields by extending `fields()`, keep
 * their per-feed options in `settings(namespace)`, and add attributes through `data()`.
 */
export default class EditFeedPage<CustomAttrs extends IEditFeedPageAttrs = IEditFeedPageAttrs> extends Component<CustomAttrs> {
  feed!: Feed;
  url!: Stream<string>;
  feedTitle!: Stream<string>;
  author!: Stream<User | null>;
  /** Tag IDs as a JSON string, the value flarum/tags' tag setting field works with. */
  tagIds!: Stream<string>;
  publisher!: Stream<string>;
  intervalMinutes!: Stream<string>;
  fullContent!: Stream<boolean>;
  useItemDate!: Stream<boolean>;
  isEnabled!: Stream<boolean>;

  saving = false;
  error: Mithril.Children = null;

  /** Per-namespace settings, sent back as `settings[namespace]` (only the namespaces used). */
  protected settingsState: Record<string, Record<string, unknown>> = {};

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.feed = this.attrs.feed || app.store.createRecord<Feed>('walsgit-feeder-feeds');

    this.url = Stream(this.feed.url() || '');
    this.feedTitle = Stream(this.feed.title() || '');
    this.author = Stream<User | null>(this.feed.exists ? this.feed.user() || null : app.session.user || null);
    this.tagIds = Stream(JSON.stringify((this.feed.tagIds() || []).map(String)));
    this.publisher = Stream(this.feed.publisher() || 'discussion');
    this.intervalMinutes = Stream(this.feed.intervalMinutes() ? String(this.feed.intervalMinutes()) : '');
    this.fullContent = Stream(!!this.feed.fullContent());
    this.useItemDate = Stream(!!this.feed.useItemDate());
    this.isEnabled = Stream(this.feed.exists ? !!this.feed.isEnabled() : true);
  }

  view() {
    return (
      <div className="EditFeedPage">
        <Button className="Button Button--link wfd-back" icon="fas fa-arrow-left" onclick={() => this.attrs.oncancel?.()}>
          {app.translator.trans('walsgit-feeder.admin.feeds.back_button')}
        </Button>
        <h3>{this.feed.exists ? t('edit_title') : t('create_title')}</h3>
        {this.error && (
          <Alert type="error" dismissible={false}>
            {this.error}
          </Alert>
        )}
        {/* Flarum's Form is a <div>: the <form> makes the submit button submit. */}
        <form onsubmit={this.onsubmit.bind(this)}>
          <Form>{this.fields().toArray()}</Form>
        </form>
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
        <div className="wfd-author">
          {this.author() ? [<Avatar user={this.author()} />, <strong>{username(this.author())}</strong>] : <em>{t('author_none')}</em>}
          <Button className="Button" icon="fas fa-user-edit" onclick={() => this.chooseAuthor()}>
            {t('author_button')}
          </Button>
        </div>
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
      'useItemDate',
      <div className="Form-group">
        <Switch state={this.useItemDate()} onchange={this.useItemDate}>
          {t('use_item_date_label')}
        </Switch>
        <div className="helpText">{t('use_item_date_help')}</div>
      </div>,
      30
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
        <Button className="Button Button--primary" loading={this.saving} onclick={(e: MouseEvent) => this.submit(e, false)}>
          {t('submit_button')}
        </Button>
        <Button className="Button Button--primary" disabled={this.saving} onclick={(e: MouseEvent) => this.submit(e, true)}>
          {t('submit_close_button')}
        </Button>
        <Button className="Button" onclick={() => this.attrs.oncancel?.()}>
          {t('cancel_button')}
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

  selectedTagIds(): number[] {
    return (JSON.parse(this.tagIds() || '[]') as string[]).map(Number);
  }

  /**
   * The tag field of flarum/tags (the one used in extension settings), with the forum's tag rules.
   */
  tagsField(): Mithril.Children {
    return (
      <div className="EditFeedPage-tags">
        <FormGroup
          type="flarum-tags.select-tags"
          label={t('tags_label')}
          help={t('tags_help')}
          stream={this.tagIds}
          options={{ limits: this.tagLimits(), requireParentTag: true }}
        />
        {this.selectedTagIds().length === 0 && this.tagLimits().min.primary > 0 && (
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
      useItemDate: this.useItemDate(),
      isEnabled: this.isEnabled(),
    };

    if (this.tagsEnabled()) {
      data.tagIds = this.selectedTagIds();
    }

    if (Object.keys(this.settingsState).length) {
      data.settings = this.settingsState;
    }

    return data;
  }

  /** Enter in a field saves and stays. */
  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.save(false);
  }

  /** The buttons save explicitly, after the browser checked the required fields. */
  submit(e: MouseEvent, close: boolean) {
    const form = (e.currentTarget as HTMLElement).closest('form');

    if (form && !form.reportValidity()) return;

    this.save(close);
  }

  /** Flarum's member picker, limited to one member. */
  chooseAuthor() {
    app.modal.show(UserSelectionModal, {
      title: extractText(t('author_label')),
      maxItems: 1,
      selected: this.author() ? [this.author()!] : [],
      onsubmit: (users: User[]) => {
        this.author(users[0] || null);
        m.redraw();
      },
    });
  }

  save(close: boolean) {
    const user = this.author();

    if (!user) {
      this.error = t('author_required');
      return;
    }

    this.saving = true;
    this.error = null;

    this.feed
      .save({ ...this.data(), relationships: { user } }, { errorHandler: this.onerror.bind(this) })
      .then(() => this.attrs.onsave?.(this.feed, close))
      .catch(() => {})
      .finally(() => {
        this.saving = false;
        m.redraw();
      });
  }

  onerror(error: any) {
    const errors = error?.response?.errors || [];
    this.error = errors.map((e: any) => e.detail).join(' ') || extractText(t('save_failed'));
    throw error;
  }
}
