import Component, { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
export interface IDefaultAuthorSettingAttrs extends ComponentAttrs {
    /** The `walsgit-feeder.default_user_id` setting (a user ID, or empty for the main admin). */
    stream: Stream<string>;
}
/** Loads the members not in the store yet, or there without their groups (served with a feed), then redraws. */
export declare function loadUsers(ids: (string | null | undefined)[]): void;
/** The default author: the member chosen in the settings, else the main admin (same rule as FeedAuthor::default()). */
export declare function defaultAuthorId(): string | null;
/**
 * The member who publishes for feeds without their own author.
 */
export default class DefaultAuthorSetting extends Component<IDefaultAuthorSettingAttrs> {
    oninit(vnode: any): void;
    view(): JSX.Element;
}
