- **Fixed:** `make:screen`, `make:component` and `make:feature` write their
  `.pam` components in the layout `native:format` writes, so
  `native:format --check` (and `pam format --check` / `pam lint`) passes right
  after generating a screen or a component. Before, the screen's `<Text>` and
  the component's `<Button>` needed reformatting.
