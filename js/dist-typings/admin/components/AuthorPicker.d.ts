import Component, { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';
export interface IAuthorPickerAttrs extends ComponentAttrs {
    user: User | null;
    onchange: (user: User | null) => void;
    /** Who publishes when no member is chosen. */
    fallback?: User | null;
    /** Label of the button that removes the choice; no button when missing. */
    clearLabel?: Mithril.Children;
}
/**
 * One member, picked with Flarum's member picker.
 */
export default class AuthorPicker extends Component<IAuthorPickerAttrs> {
    view(): JSX.Element;
    choose(): void;
}
