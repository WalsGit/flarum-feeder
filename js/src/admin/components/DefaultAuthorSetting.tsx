import app from 'flarum/admin/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import type RequestError from 'flarum/common/utils/RequestError';
import type Stream from 'flarum/common/utils/Stream';
import AuthorPicker from './AuthorPicker';

export interface IDefaultAuthorSettingAttrs extends ComponentAttrs {
  /** The `walsgit-feeder.default_user_id` setting (a user ID, or empty for the main admin). */
  stream: Stream<string>;
}

const mainAdminId = () => app.forum.attribute<string | null>('walsgitFeederMainAdminId');

/** IDs of the members the API said do not exist: a deleted default author. */
const missingUsers = new Set<string>();

/** Loads the members not in the store yet, or there without their groups (served with a feed), then redraws. */
export function loadUsers(ids: (string | null | undefined)[]) {
  new Set(ids).forEach((id) => {
    if (!id || missingUsers.has(id) || app.store.getById<User>('users', id)?.groups()) return;

    app.store
      .find<User>(
        'users',
        id,
        {},
        {
          errorHandler: (error: RequestError): void | false => {
            // false = Flarum shows the error.
            if (error.status !== 404) return false;

            missingUsers.add(id);
            loadUsers([mainAdminId()]);
          },
        }
      )
      .catch(() => {})
      .then(() => m.redraw());
  });
}

/** The default author: the member chosen in the settings, else the main admin (same rule as FeedAuthor::default()). */
export function defaultAuthorId(): string | null {
  const id = app.data.settings['walsgit-feeder.default_user_id'] as string;

  return id && !missingUsers.has(id) ? id : mainAdminId();
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.settings.${key}`, params);

/**
 * The member who publishes for feeds without their own author.
 */
export default class DefaultAuthorSetting extends Component<IDefaultAuthorSettingAttrs> {
  oninit(vnode: any) {
    super.oninit(vnode);
    loadUsers([this.attrs.stream(), mainAdminId()]);
  }

  view() {
    const id = this.attrs.stream();
    const user = id ? app.store.getById<User>('users', id) || null : null;
    const fallback = app.store.getById<User>('users', mainAdminId() || '');

    return (
      <div className="Form-group">
        <label>{t('default_author_label')}</label>
        <div className="helpText">{t('default_author_help')}</div>
        <AuthorPicker
          user={user}
          onchange={(user: User | null) => this.attrs.stream(user ? user.id()! : '')}
          fallback={fallback}
          clearLabel={t('default_author_reset')}
        />
      </div>
    );
  }
}
