import app from 'flarum/admin/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import UserSelectionModal from 'flarum/common/components/UserSelectionModal';
import username from 'flarum/common/helpers/username';
import type User from 'flarum/common/models/User';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';

export interface IAuthorPickerAttrs extends ComponentAttrs {
  user: User | null;
  onchange: (user: User | null) => void;
  /** Who publishes when no member is chosen. */
  fallback?: User | null;
  /** Label of the button that removes the choice; no button when missing. */
  clearLabel?: Mithril.Children;
}

const t = (key: string) => app.translator.trans(`walsgit-feeder.admin.author_picker.${key}`);

/**
 * One member, picked with Flarum's member picker.
 */
export default class AuthorPicker extends Component<IAuthorPickerAttrs> {
  view() {
    const user = this.attrs.user;
    const shown = user || this.attrs.fallback;

    return (
      <div className="wfd-author">
        {shown && [<Avatar user={shown} />, <strong>{username(shown)}</strong>]}
        <Button className="Button" icon="fas fa-user-edit" onclick={() => this.choose()}>
          {t('choose_button')}
        </Button>
        {user && this.attrs.clearLabel && (
          <Button className="Button Button--link" onclick={() => this.attrs.onchange(null)}>
            {this.attrs.clearLabel}
          </Button>
        )}
      </div>
    );
  }

  choose() {
    app.modal.show(UserSelectionModal, {
      title: extractText(t('choose_button')),
      maxItems: 1,
      selected: this.attrs.user ? [this.attrs.user] : [],
      onsubmit: (users: User[]) => {
        this.attrs.onchange(users[0] || null);
        m.redraw();
      },
    });
  }
}
