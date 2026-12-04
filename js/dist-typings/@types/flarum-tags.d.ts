// flarum/tags is optional: its modules are undefined when it is disabled.
declare module 'ext:flarum/tags/common/helpers/tagsLabel' {
  const tagsLabel: (tags: unknown[], attrs?: Record<string, unknown>) => any;
  export default tagsLabel;
}
