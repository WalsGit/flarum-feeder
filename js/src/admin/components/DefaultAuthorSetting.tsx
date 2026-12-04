import app from 'flarum/admin/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import type Stream from 'flarum/common/utils/Stream';
import AuthorPicker from './AuthorPicker';

export interface IDefaultAuthorSettingAttrs extends ComponentAttrs {
  /** The `walsgit-feeder.default_user_id` setting (a user ID, or empty for the main admin). */
  stream: Stream<string>;
}

/** Loads the members not in the store yet, then redraws. */
export function loadUsers(ids: (string | null | undefined)[]) {
  ids.filter((id): id is string => !!id && !app.store.getById('users', id)).forEach((id) => app.store.find('users', id).then(() => m.redraw()));
}

/** The default author: the member chosen in the settings, else the main admin. */
export function defaultAuthorId(): string | null {
  return (app.data.settings['walsgit-feeder.default_user_id'] as string) || app.forum.attribute<string | null>('walsgitFeederMainAdminId');
}

const t = (key: string, params = {}) => app.translator.trans(`walsgit-feeder.admin.settings.${key}`, params);

/**
 * The member who publishes for feeds without their own author.
 */
export default class DefaultAuthorSetting extends Component<IDefaultAuthorSettingAttrs> {
  oninit(vnode: any) {
    super.oninit(vnode);
    loadUsers([this.attrs.stream(), app.forum.attribute<string | null>('walsgitFeederMainAdminId')]);
  }

  view() {
    const id = this.attrs.stream();
    const user = id ? app.store.getById<User>('users', id) || null : null;
    const fallback = app.store.getById<User>('users', app.forum.attribute<string>('walsgitFeederMainAdminId') || '');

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
