- **Behaviour change:** without `I18n::use()`, `t()` and `I18n::locale()` now
  follow the device language, resolved against the registered catalogs
  (`pt-BR` uses `pt`, a language without a catalog uses the source locale),
  as the `I18n` documentation always said. Before, they stayed in the source
  locale even when `useLocale()` reported another device language. An app
  with only its source catalog sees no change; an app with a `pt` catalog on
  a device in Portuguese now shows Portuguese. `I18n::use()` still overrides
  the device, and `I18n::use(null)` follows it again. The Android and iOS
  hosts export the language with the boot metrics, so the first frame is
  already in it, and on Android a language change in place renders the copy
  again.
