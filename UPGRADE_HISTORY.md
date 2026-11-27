# EXT:academy — Upgrade History

Chronological log of upgrade steps carried out on this extension. Newest entries at the bottom.

EXT:academy is used by more than one application, so every entry has to state what consuming projects must change on their side. Entries that require action carry a **Required changes in consuming projects** section.

Write each paragraph and each list item as a single line. Do not hard-wrap prose — let the editor soft-wrap it. Line breaks are for separating paragraphs and list items, nothing else.

Earlier TYPO3 13.4 changes to this extension (the `AcademyTcaInline` XCLASS replaced by a `FormDataProvider`, the `DataHandler` hook registered as a public service, and smaller fixes) are recorded only in the history of the application they were made in; this file starts on 2026-10-09.

---

## 2026-10-09 — Localizing a record with inline children: warning, and children skipped after an existing localization

Localizing a record with inline children — reported for a product whose relations had not been translated yet — raised `PHP Warning: Undefined array key 0 in …/Classes/Xclass/Core/DataHandling/AcademyDataHandler.php line 62`. Where warnings are turned into exceptions (TYPO3's `exceptionalErrors` including `E_WARNING`), this aborts the localization command; otherwise the warning is ignored and the localization completes.

### Cause

`AcademyDataHandler::copyRecord_processRelation()` reuses an existing localization of an inline child instead of localizing it again (the 2023-01-01 patch, because core's `localize()` refuses a second localization). It tested the result of `BackendUtility::getRecordLocalization()` with `is_array()` and then read `[0]['l10n_parent']`. That method returns `[]` when no localization exists — in 12.4 as in 13.4 — so every child without a localization, which is every child the first time its parent is localized, read index `0` of an empty array.

The same block had a second, older defect: when a localization did exist, it `return`ed its uid from inside the loop over the children. The remaining children were neither localized nor mapped, `registerDBList` was not written, and the single uid became the value of the whole relation field.

### Changes made

- An existing localization is detected with `!empty($possibleExistingLocalization[0]['uid'])`, which handles `false`, `[]` and a found row without warnings. The comparison with a hard-coded `l10n_parent` was dropped: `getRecordLocalization()` already matches the child's own translation pointer field.
- An existing localization is assigned to `$newId` for that child instead of being returned, so the loop goes on with the remaining children and the method finishes the way core's does.

### Required changes in consuming projects

None. Behaviour changes only where a child of a record being localized already had a localization: all children are now processed and the relation field receives all of them, where previously only the first such child was kept.

### Verification

`php -l` clean; PHPStan level 5 reports no error in the file and 41 for `Classes/`, unchanged. The real method was run old against new with stubs for `BackendUtility`, `RelationHandler` and `localize()`. One untranslated child (the reported case) and three untranslated children: the old code raised the warning twice per child, the new none, both produce the same result. Three children with the first already translated: old returned `501`, did not write `registerDBList` and localized nothing else; new returns and registers `501,9002,9003` and localizes children 2 and 3. All three already translated: old `501`, new `501,502,503`, no localization in either.

## 2026-10-09 — `EntityController`: detail pages keep the requested record; missing records answer 404

Found by the NFDI4Culture frontend sweep, on pages whose plugin is called without arguments.

### Causes

- `routeAction()` read `$this->settings['entityType']` unguarded (`Undefined array key "entityType"`) for a plugin whose FlexForm holds no fields. The deliberate exception right below it ("You need to set an entity type in the plugin configuration", `1735538304`) was never reached.
- For a show plugin, `routeAction()` took the record from `settings.filters.selectedEntities` whenever that setting was not `null`. A detail page leaves it empty (`''`), meaning "take the record from the request"; `sanitizeFilterData()` turns `''` into `[]`, and reading `[0]` raised `Undefined array key 0`. Without the warning, the branch would have overwritten the request's `uid` with `null`.
- `showAction(int $uid)` required a uid, so a detail page without one failed with Extbase's missing argument exception, and a uid of a missing, deleted or hidden record failed with a `TypeError` in `get_class(null)`.

### Changes made

- `entityType` is read guarded, so a misconfigured plugin reports the intended exception.
- The record selected in the plugin configuration is used only if there is one; otherwise the request's `uid` is kept.
- `showAction(?int $uid = null)` answers a request without uid, or with a uid that does not resolve, with the site's 404 page (`ErrorController::pageNotFoundAction()`, thrown as `PropagateResponseException`, code `1760004701`). The `ErrorController` is fetched with `GeneralUtility::makeInstance()` where it is needed, as Extbase's own `ActionController` does, so neither the subclasses' constructors nor the compiled DI container change. (A first version injected it with an `inject*()` method; the 404 path then failed with "Typed property … $errorController must not be accessed before initialization".)

### Required changes in consuming projects

- Detail pages without a (resolvable) record now answer 404 instead of throwing. Subclasses overriding `showAction()` must accept `?int $uid = null` (none in this extension does).

### Verification

`php -l` clean; PHPStan level 5: 9 errors in the file before and after, 41 for `Classes/`, unchanged. In the NFDI4Culture portal, the plugins without configuration now report exception `1735538304`; the detail pages without record (`/services/details.html`, `/about-us/partners/details.html` and their German pages) answer 404 with the site's 404 page, and detail pages with a record (e.g. `/services/details/barcamps.html`) still show it.

## 2026-10-26 — Date ranges stored in EXT:academy instead of EXT:chf_time

EXT:academy no longer depends on EXT:chf_time (and through it on EXT:chf_geo). Date ranges of academy records are stored in the new table `tx_academy_domain_model_dateranges` and mapped to the new model `Digicademy\Academy\Domain\Model\DateRanges`.

### Cause

The `date_range` fields of eight academy tables (persons, projects, units, services, products, publications, relations, media) were inline relations to `tx_chftime_domain_model_dateranges`, and `DateRangeTrait` typed `$dateRange` with `Digicademy\ChfTime\Domain\Model\DateRanges`. EXT:chf_time and EXT:chf_geo have no TYPO3 13 release; their `typo3/cms-core` constraint (`>=12.4.0 || <=12.4.99`) only lets Composer install them because it matches every version. Without EXT:chf_time, Extbase fails with `UnknownClassException` as soon as it maps an academy model.

Checked in the three applications using EXT:academy (ADW Mainz website, NFDI4Culture portal, WissKomm): only label, start and end date of the date ranges hold data. Precision, dating point, method, certainty, duration, calendar and temporal entity are empty and disabled in every application's TSconfig; the calendar and temporal entity tables and all EXT:chf_geo tables are empty. All date ranges belong to academy tables.

### Changes made

- New table `tx_academy_domain_model_dateranges` (`ext_tables.sql`) with `label`, `dating_from`, `dating_to` (`varchar(50)` as before, so partial or historical dates stay possible), the generic parent relation `parent`/`tablename`, and the usual hidden, deleted, workspace and language fields.
- New TCA `Configuration/TCA/tx_academy_domain_model_dateranges.php`: label, start and end date, translatable, workspace-aware, hidden from the list module (`hideTable`), core icon `actions-calendar`. Labels in `locallang_db.xlf` / `de.locallang_db.xlf` with the wording EXT:chf_time used.
- New model `Digicademy\Academy\Domain\Model\DateRanges` (an `AbstractValueObject`, as in EXT:chf_time) with `label`, `datingFrom`, `datingTo` and the same getters and setters, now typed `string`.
- `DateRangeTrait` uses the new model. The `date_range` field of all eight TCA tables points to the new table; the inline configuration is otherwise unchanged.
- `chf_time` removed from the dependencies in `ext_emconf.php`.
- New upgrade wizard `academyDateRangesMigration` (`Classes/Updates/DateRangesMigration.php`). It copies every row of `tx_chftime_domain_model_dateranges` whose `tablename` is an academy table into the new table, keeping the uid. Parent records' `date_range` values, translations (`l10n_parent`) and workspace versions therefore stay valid without further changes. Deleted rows are copied too, so restoring a parent from the recycler restores its date range. Only columns both tables have are copied. The source table is only read. Rows already copied (same uid, parent and table) are skipped, so the wizard can be run again; if a uid it needs is already taken by a different record in the new table, it reports the uids and copies nothing.

### Required changes in consuming projects

- Run the database analyzer (create `tx_academy_domain_model_dateranges`), flush all caches (the wizard is registered through the DI container), then run `vendor/bin/typo3 upgrade:run academyDateRangesMigration`. Run the wizard before editors create date ranges in the new table, otherwise new records can take uids the wizard needs.
- Templates reading `{….dateRange.label}`, `.datingFrom` and `.datingTo` keep working unchanged. Code referring to `Digicademy\ChfTime\Domain\Model\DateRanges` by class name, and templates using any other date range property (precision, method, calendar, temporal entity …), must be adapted.
- SQL that joins `tx_chftime_domain_model_dateranges` directly (e.g. Manticore search sources) must use `tx_academy_domain_model_dateranges`.
- TSconfig and TCA overrides for `tx_chftime_domain_model_dateranges` (`TCEFORM`, `TCAdefaults`, `Configuration/TCA/Overrides/…`) must be moved to `tx_academy_domain_model_dateranges`. Fields that existed only in EXT:chf_time no longer need disabling.
- Extbase persistence mappings and TypoScript imports of EXT:chf_time / EXT:chf_geo can be removed once nothing else uses them; EXT:chf_time and EXT:chf_geo can then be removed from `composer.json`. The table `tx_chftime_domain_model_dateranges` can be dropped after the wizard has run.

### Verification

`php -l` clean for all changed PHP files; PHPStan level 5 (no extension config, run with an empty config) reports no error in the new model, the wizard and `DateRangeTrait`. The wizard was run against a scratch copy of the NFDI4Culture database (2,203 date ranges, 300 deleted, 770 with `l10n_parent`), with the new table created from `ext_tables.sql`: all 2,203 rows copied, source and target identical across all copied columns (same MD5 over all rows), `AUTO_INCREMENT` continues at 2204, all 770 `l10n_parent` links resolve in the new table. A second run reports nothing to do; after deleting three copied rows exactly those three are copied again; with a uid taken by a different record the wizard copies nothing and returns `false`. An exception during the copy rolls back all inserts.

## 2026-11-13 — Unused EXT:news templates removed

`Resources/Private/HTML/Templates/News/` (6 templates), `Resources/Private/HTML/Partials/News/` and `Partials/Events/` (2 partials each) and `Resources/Private/RSS/Templates/News/List.xml` were left over from before the move to GitHub in 2017 and were never rendered. Most declared ViewHelper namespaces in the old class-prefix form (`{namespace n=Tx_News_ViewHelpers}`, `{namespace e=Tx_RoqNewsevent_ViewHelpers}`), which Fluid 4 cannot resolve, so any of them that used `n:` or `e:` would have failed if rendered.

### Why they were never rendered

- The HTML templates and partials are only on the view paths of `plugin.tx_academy`, and EXT:academy has no `News` controller. EXT:news renders the templates of the site package.
- The RSS feed (typeNum 9818) set the singular `templateRootPath`, `layoutRootPath` and `partialRootPath`. The plural paths inherited from `plugin.tx_news` take precedence, so the feed already used EXT:news's own `List.xml`. The `view` block in `Configuration/TypoScript/RSS/setup.typoscript` was removed along with the template.

### Required changes in consuming projects

None. A project that points `plugin.tx_news` view paths at `EXT:academy/Resources/Private/HTML/` or `RSS/` would need its own templates, but none of the projects using EXT:academy does: on TYPO3 13.4 those templates would already have failed.

## 2026-11-13 — JSON API: excluded PIDs read from the site settings, including `settings.yaml`

`ApiMiddleware::getExcludedPids()` read `academy.json.exclude` through `$site->getConfiguration()['settings']`. That array only contains the `settings` block of the site's `config.yaml`. Since TYPO3 13, a site's settings are taken from `config/sites/<site>/settings.yaml` as soon as that file exists, and the `settings` block of `config.yaml` is ignored. The TYPO3 backend creates `settings.yaml` when site settings are saved there. A project whose exclusions were in `settings.yaml` only, or whose `config.yaml` block differed from it, got the wrong list.

### Changes made

- The exclusions are read with `$site->getSettings()->getAll()['academy']['json']['exclude']`. `getSettings()` uses `settings.yaml` if it exists and the `settings` block of `config.yaml` otherwise, the same way the rest of TYPO3 does. The settings tree (`getAll()`) is used rather than `get('academy.json.exclude')` so that a list value stays a list.
- README: the recommended place is now `settings.yaml`, with a note on the `config.yaml` block.

### Required changes in consuming projects

None. Projects that keep the exclusions in the `settings` block of `config.yaml` and have no `settings.yaml` behave as before. Projects that have a `settings.yaml` must have the exclusions there; TYPO3 already ignored the `config.yaml` block for everything else.

## 2026-11-27 — Date range wizard: also copies date ranges of other extensions' tables

Found while upgrading the PKF portal (kleinefaecher.de), where about 19,800 of the 21,100 date ranges in `tx_chftime_domain_model_dateranges` belong to the tables `tx_dmdb_domain_model_position` and `tx_dmdb_domain_model_professorship` of a site extension. The wizard `academyDateRangesMigration` only copied rows whose `tablename` starts with `tx_academy_domain_model_`, so these would have stayed behind once the site extension pointed its TCA to the new table.

### Changes made

- The wizard copies the rows of every parent table of `tx_academy_domain_model_dateranges`: a table with an inline TCA column whose `foreign_table` is the new table. These are the eight academy tables as before, and the tables of other extensions once their TCA points to the new table. Other relations to the new table, such as its own `l10n_parent`, don't make a table a parent. Rows of all other tables are still left in the source table.
- Everything else is unchanged: uids are kept, deleted rows are copied, only common columns are copied, rows already copied are skipped, and a uid taken by a different record stops the wizard without copying anything.

### Required changes in consuming projects

- None for projects whose date ranges all belong to academy tables (ADW Mainz website, NFDI4Culture portal, WissKomm): the wizard copies the same rows as before.
- Projects with date ranges of their own tables must point those tables' inline columns to `tx_academy_domain_model_dateranges` before running the wizard, otherwise their rows are not copied. If the wizard has already run, it can be run again after the change and copies only the missing rows.

### Verification

`php -l` clean; PHPStan level 5 reports no error in the wizard, before and after. Against the PKF development database (fresh import from 12.4 production), the parent tables found from the TCA are the eight academy tables plus the two dmdb tables. The rows they cover are 21,122 of 21,126: 3 persons, 1,312 projects, 7,084 positions, 12,723 professorships, deleted rows included. The other 4 have no `tablename`. The wizard itself has not been run yet.

## 2026-11-27 — `MergeVariableViewHelper`: merged variable no longer replaced with `null`

Found by PHPStan while upgrading the PKF portal. `MergeVariableViewHelper` (used three times in `Partials/Persons/DisplayUnitsAndProjects.html`, rendered by the default `Persons/List.html`) assigned the result of `ArrayUtility::mergeRecursiveWithOverrule()` to the merged variable. That method merges into its first argument by reference and returns nothing, so the variable was replaced with `null` whenever the ViewHelper merged anything. With `removeEmptyElements`, the following `array_filter()` or `array_diff()` threw a `TypeError` on PHP 8. The code has been like this since 2021.

### Changes made

- The first array is copied into the merged variable, and `mergeRecursiveWithOverrule()` merges the second array into it by reference.

### Required changes in consuming projects

None. Projects that render the default persons list now get the merged arguments (e.g. `multipleRelations = 1`) the partial intends, instead of an empty variable or an exception.

### Verification

`php -l` clean; PHPStan level 0 no longer reports the file. The old and the new code were run against TYPO3 13.4's `ArrayUtility` with the partial's arguments: the old code returned `null` without `removeEmptyElements` and threw a `TypeError` with it, the new code returns the merged array in all three combinations of `removeEmptyElements` and `keepZeros`.

## 2026-11-27 — PHPStan configuration and type annotations

EXT:academy now has its own `phpstan.neon` (level 5, `Classes`), as the other CRIS extensions do, and analyses without errors except for one real issue listed below.

### Changes made

- Type annotations: generics for the repositories (`Repository<…>`), corrected `@return`/`@var`/`@throws` docblocks, and `@phpstan-var` where PHPStan needs a wider type than the `@var` Extbase maps (`Relations::$medium`). No `@var` of a mapped property changed.
- `EntityController::getRepository()` is documented as returning `CommonRepository`; the method stays empty, because every concrete controller overrides it. The resulting "return statement is missing" is the only `ignoreErrors` entry, with a comment.
- No behaviour changes, only removals of code that could not run or had no effect: `...array_values($x)` became `...$x` for constraint lists that are only appended to; the always-true `if` around the result loop in `CategoriesRepository::findAllChildren()`; `?? ''` after `getTitle()` (native `string`); the extra argument to `FacetService::sortIntoFacetTree()`; a `break` after `throw`. `FacetService` casts the selected flag to `bool` explicitly, as PHP did implicitly. Both `match` expressions in `ApiMiddleware` got a `default` arm that throws; it cannot be reached, because the URL pattern only lets the listed entity types through.

### Required changes in consuming projects

None.

### Known issue, not changed

`CategoriesRepository::findAllChildren()` returns `$this->childCategoryUids[$level]`, which does not exist when there are no child categories on that level. PHP then returns `null` despite the native `array` return type, which ends in a `TypeError`. A fix (`?? []`) changes the behaviour from an exception to an empty array, so it is left for a separate decision.

### Verification

PHPStan level 5: 37 errors before, 1 after (the known issue). `php -l` clean, extension scanner unchanged. In the PKF portal, 59 frontend pages and 6 GraphQL queries render identically before and after.

## 2026-11-27 — `CategoriesRepository::findAllChildren()`: empty level returns an empty array

The known issue from the previous entry. `findAllChildren()` with `getChildrenOnLevel` returned `$this->childCategoryUids[$level]`, which only exists if categories were found on that level. For a level without categories, PHP warned about the undefined key and returned `null`, which the native `array` return type turned into a `TypeError`. It is reachable with the extension's own TypoScript defaults (`getChildrenOnLevel = 2` in `academy.typoscript` and `academy_list.typoscript`) whenever a facet parent category has no grandchildren.

### Changes made

- A level without categories now returns `[]` (`?? []`), as AGATE's `CategoryTreeService`, written to give the same results, already does.
- `$childCategoryUids` is documented as `array<int, list<int>>` and `collectChildren()` as `@phpstan-impure`, so PHPStan knows the property is filled by that method.

### Required changes in consuming projects

None. Facet groups whose configured level has no categories are now empty instead of failing the request.

### Verification

`php -l` clean; PHPStan level 5 reports no errors. The old and the new method were run on the same category tree with `collectChildren()` replaced by a walk over a fixture array: identical results for all levels that have categories, the same results as AGATE's `CategoryTreeServiceTest` expects for that tree, and `[]` instead of a `TypeError` for the two empty levels.
