# Ka Extensions tests

Tests of the Ka Extensions library for OpenCart 3 (tested on OpenCart 3.0.5.1, PHP 8.4).

| Folder | What |
| --- | --- |
| `unit/` | PHPUnit tests of library classes loaded from this working copy, with small OpenCart stubs (`unit/stubs/opencart.php`) and a recording database adaptor. No store, no database, about a second |
| `integration/` | PHPUnit tests on a test store: OpenCart 3.0.5.1 with the Ka Extensions package built from the committed `HEAD` of this working copy, real MySQL |
| `fixtures/store/` | test modules copied into the test store before the integration tests: `ka_lib_test` (settings page, installer with an `upgradeExtension()` migration, list, form, recordset) and `ka_lib_kamod` (kamod child class and kapatches), `ka_lib_lite` (a Lite module, `isLite()` true), `ka_lib_vendor/vtest` (settings page of a vendor other than `ka_extensions`), storefront mail templates `extension/ka_lib_test/mail/ka_mail_test*` (html and text of the mail tests) |
| `helpers/` | `MimeMessage.php`: a small MIME parser used by the unit and integration mail tests (headers, decoded body, parts, `getStructure()` like `multipart/mixed(multipart/related(...))`) |
| `e2e/` | `package.json`: Playwright used by the platform to install the package in the store admin; `common_js_post_links.js`: a check of the admin `kaextensions.js` link handler (`data-ka-post` links and legacy `a.btn-danger` delete links are posted, other links stay GET), run `node tests/e2e/common_js_post_links.js` (`KA_TEST_JQUERY` - jquery file of an OpenCart 3 store); `form_validation.js`: `ka_extensions.initFormValidation()` of the admin and storefront `kaextensions.js` (the browser validation first, `novalidate` forms, a jQuery submit, field names, translated label, one handler for two calls), run `node tests/e2e/form_validation.js` |

The shared platform https://github.com/karapuzec/ka_oc3_testing (GPL-3.0) gives PHPUnit, the store setup and
the integration base classes. `run.sh` clones it into `tests/platform` on the first run (pinned tag,
`KA_TEST_PLATFORM_REF`, default `v1.0.1`; `KA_TEST_PLATFORM_GIT` for another url); `KA_TEST_PLATFORM_DIR`
points to another copy.
The `tests/` folder is not packed (`exclude_files[] = 'tests/**'` in `manifest.ini`) and is closed for web
access by `tests/.htaccess`.

## Run

```sh
cp tests/config.local.sh.dist tests/config.local.sh   # database access and other settings
tests/run.sh                                  # unit + setup + integration
tests/run.sh unit                             # unit tests only (no store needed)
tests/run.sh integration --group=orm          # one group on the already prepared store
tests/run.sh unit --group=known-bug           # tests reproducing known bugs (they fail until fixed),
tests/run.sh integration --group=known-bug    # one step per call: a failing step stops run.sh
# deprecated Ka API (KA_DEBUG_DEPRECATED): PHP assertions must be active, zend.assertions = 1 in an extra ini
mkdir -p /tmp/ka_assert && echo 'zend.assertions = 1' > /tmp/ka_assert/assert.ini
PHP_INI_SCAN_DIR=":/tmp/ka_assert" tests/run.sh integration --group=deprecated
```

- `setup` builds the package of the committed `HEAD` (`ka_build.php` in a temporary git worktree, cached per
  commit) and installs a fresh store: `/tmp/ka_extensions_lib_store`, `http://localhost:8177/`, database
  `kat_ka_extensions_lib`. Commit before the setup step: uncommitted changes are not packed.
  The store and the url are separate from the stores of other modules.
- `integration` copies `fixtures/store` into the store, the platform restores the database snapshot once
  per run. Every test runs in its own PHP process; tests remove the tables, settings and permissions they create.

## Groups

| Group | Unit | Integration |
| --- | --- | --- |
| `forms` | `TraitControllerForm`: values with and without POST, checkbox, checkboxes (all unchecked, 5e83bff), select, defaults, date, price, image; validation messages; language fields; `ControllerForm` saving and redirects | settings page (`ControllerSettings`): defaults, stored values, escaping of values (`ka_escape`), saving, all boxes unchecked, required fields, modify permission; form page |
| `lists` | `ControllerList`: page from the URL, start/limit, sort links, actions, delete / deleteRecord by POST only; `ModelRecordset` sorting whitelist and paging | list page: pages, sorting, wrong pages, injections in parameters, actions, deleting |
| `urlparams` | `UrlParams`: declared parameters, trimming, arrays, encoding, placeholders, sort links | |
| `orm` | `QB` SQL and escaping, `ADBTable`, `ModelRecordset`, `ka_insert` / `ka_update` / `ka_delete`, `TraitDBFilter` filters (`setFilter` ids, nested `removeFilter`) | the same on MySQL with quotes, backslashes and Cyrillic values, injection attempts |
| `installer` | | `addPermission` once (802ae61), install / reinstall / uninstall from Extensions > Ka Extensions, DB patching of a new and an old table, incompatible library version |
| `settings` | `ControllerSettings::getSettingCode()`: install, save and uninstall use one setting code (vendor `ka_extensions`, another vendor, an override) | `ControllerSettings`; `SettingCodeTest`: defaults installed to the group the page saves, reinstall keeps saved values, uninstall keeps them, for vendor `ka_extensions` and another vendor |
| `build` | `ka_build.php` of this repository: header keywords of the package copies | `BuildKeywordsTest` (unit): a small module built from a temporary git / svn repository, bare and stale `$Project$`, `$Author$`, `$Version$`, `$Revision$`, vendor and binary files untouched, source files unchanged, `expand_keywords = "N"` |
| `upgrade` | hidden values of a module (`getConfigHidden` / `setConfigHidden`: missing value, neighbour keys kept, arrays, null), installed version (`0.0.0.0` when not stored), default `upgradeExtension()` runs `install()`, the settings page and uninstall keep the hidden values, version comparison | the 'Refresh' button of Extensions > Ka Extensions: installation stores the version, the button and hint for newer files, nothing for an old installation without a stored version (0.0.0.0), the install button of a not installed module, modules without `$ext_code` and without `parent::onLoad()` store their own versions (`InstallerExtCodeTest`, fixtures `ka_lib_noparent_a` / `_b`), POST upgrade keeps settings, adds defaults and tables, stores the version, invalidates the kamod cache; activates kamod of a module that got kamod.ini in the new version (writes active.kamod), no marker for a module without kamod.ini; GET, no modify permission, a failed upgrade and a not installed module change nothing; ru-ru strings |
| `kamod` | `KaPatch` replace / regexp / errors; module list fields of `kamod.ini` (`depends_on`, `install_before`, `install_after`: string, array, bare codes) and the order of child classes in the kamod chain | kamod cache rebuild, child class of an OpenCart controller, PHP and Twig kapatches, Modifications > Refresh marks the kamod cache invalid (a cache built in the same second as the new modification files is not kept, `KamodRefreshTest`), compiled twig templates removed by the rebuild (a template older than its compiled copy is shown after it), storefront template chain of two modules (`TwigChainTest`: a full-page child over a base with its own block, nested blocks, both orders), templates changed by an OCMOD modification found by the twig loader: an included template and templates rendered with a re-used Twig environment as with ka_speedup (`TwigModificationTest`, the module `ka_lib_speedup` is written by the test) |
| `helpers` | top messages (`addTopMessage` types), `Arrays`, `Pagination` | |
| `notifications` | `Notifications`: SQL of add / addForAll / remove / get, user_id 0 without an administrator, no table | the table on the Ka Extensions page, add / addForAll / remove / get of two administrators, lifetime and cleanup, the header bell (escaping, access to Ka Extensions, no table), the cross (POST, modify permission, another administrator) |
| `license` | | the license column of Extensions > Ka Extensions (server not reachable, `kareg` records written by the test): a Lite module (`ka_lib_lite`) reads its `<code>_lite` record only, a full module is unchanged |
| `ka-common` | | storefront `@ka_common` templates (fixture template `extension/ka_lib_test/ka_common`, test themes `ka_lib_theme` without the common folder and `ka_lib_theme2` overriding one template): the default theme, the fallback to the default theme folder, a partial override, a missing theme folder, kapatches of common templates (module `ka_lib_kamod`) with the default and another theme, a theme template winning over a patched default one |
| `theme-files` | | the setting 'Modify Theme Files': an OCMOD modification (written by the test) of the fixture templates `extension/ka_lib_test/theme_file*` changed in the theme editor, option on and off, the default theme, a theme without its own template (`ka_lib_theme`, the default one is used), a theme with its own template (`ka_lib_theme2`), together with a kapatch (`ka_lib_kamod`), templates not changed in the theme editor, saving in the theme editor after the refresh; a theme editor change of a template inherited from the default theme (shown for that theme only, with the OCMOD modification and the kapatch of the default template); the rules of template layering (`TemplateLayeringTest`: the default theme, a theme with and a theme without its own templates x theme editor copies of none, the default theme, the other themes, all themes x the option on and off x an OCMOD modification or none x no kamod changes, a kapatch of the default template, kapatches in the theme folders, child templates x before and after Modifications > Refresh x ka_speedup on and off, and the same with three stores of different themes and theme editor copies of their own, OCMOD applied to the copies of every store; more than 10 theme editor changes in three stores, the oldest one gets OCMOD, of duplicate rows the newest wins); the warning on the Theme Editor page in English and Russian, without the old 'default store only' paragraph (`ThemeEditorWarningTest`) |
| `deprecated` | | `KA_DEBUG_DEPRECATED` with active PHP assertions (skipped without `zend.assertions = 1`): admin and storefront pages (header, footer, product form, contact form, theme editor) use no deprecated Ka API; one copy of `kaextensions.js` and of the stylesheet, no object created by the templates, `initFormValidation()` called once, `Document::addKaMeta()` meta tags, footer labels and form validation, the theme editor warning; the registry shorthand `kamodel_` is reported, without the constant it still gives the model |
| `mail` | `MailInline`: image sources of an html part, the file of an image url (`image/` segment, other hosts, relative urls, `..` and links out of the image folder), `encloseImages()` (the same file once, mime and 5 MB limits, only `img src` is replaced), structure of the email with inline images (`embedImagesToMultiparts()`, CRLF and LF) | sending through the real OpenCart mail adaptors `mail` and `smtp` with the patches of Ka Extensions and a mail sink instead of a server: the library `Mail` with the logo, stock `Mail` with store image urls (absolute, relative, other host; every file once), `addInlineImage()` with and without a name, `addAttachment()` / `addNamedAttachment()` together with inline images, the setting 'Enclose images to emails' on and off, an email without html, the deprecated `Mail::$images` (`MailSendTest`; needs `zend.assertions = 1`, see below) |
| `smoke` | | the store runs this library and the test module |
| `known-bug` | reproduces a found bug that is not fixed yet; excluded by default (no such tests at the moment: the bugs found by the first version of the tests are fixed in 4.1.1.29 and their tests are normal tests now) | |

## Mail tests

`MailSendTest` sends emails through the real OpenCart mail adaptors (with the patches of Ka Extensions) and checks
the received emails, parsed by `helpers/MimeMessage.php`. Nothing leaves the machine:

- adaptor `mail`: the adaptor class is in the namespace `Mail`, `integration/tools/mail_function.php` defines `Mail\mail()`
  that keeps the arguments of `mail()` (what sendmail would get) in `MailSink`;
- adaptor `smtp`: a local SMTP server `integration/tools/smtp_sink.php` (plain PHP, a free port of 127.0.0.1, started and
  stopped by every test, no Java and no other tools needed) saves the messages it receives.

The tests are skipped without active PHP assertions: they run with `KA_DEBUG_DEPRECATED`, so a deprecated call of the library fails a test.

```sh
mkdir -p /tmp/ka_assert && echo 'zend.assertions = 1' > /tmp/ka_assert/assert.ini
PHP_INI_SCAN_DIR=":/tmp/ka_assert" tests/run.sh unit --group=mail          # MailInline, no store
PHP_INI_SCAN_DIR=":/tmp/ka_assert" tests/run.sh integration --group=mail   # sending, on the prepared store
```
