# Static state in core

Resetting the services doesn't clear static variables, static properties, global variables or PHP settings. This is the review of what core keeps in them.

## How to repeat it

```
ddev exec php .ddev/frankenphp/statics.php            # core, modules and themes
ddev exec php .ddev/frankenphp/statics.php --vendor   # the packages Drupal needs
ddev exec php .ddev/frankenphp/statics.php --json     # every finding with its place
ddev exec bash .ddev/frankenphp/statics.sh /tmp/out   # the tests, in both modes
```

PHP-Parser finds the statics, and PHP's own tokenizer counts the declarations again. The script fails if the two counts differ. It skips tests, `core/scripts`, `core/assets` and uploaded files.

Before the fixes, core had 50 static variables and 86 static properties. The script also counts one property in `worker_probe`. Nothing writes to 35 of the properties.

Everything on the list was sorted by hand. The code was read where a value could matter to the next request. The rest, such as the parsers and the classes for recipes on the command line, was sorted by name and place.

## Differences from classic mode, now fixed

Each of these failed in the worker on the old code and passed in classic mode.

| What was kept | What the next request got | Fix |
|---|---|---|
| `BatchBuilder::$registeredSetIds` | The second rebuild of the content permissions deleted them, started nothing and reported success. Published pages gave a 403 | Reset by the kernel |
| `InputRequired::exposedFilterApplied()` | Results without a search, or no results after one | No static |
| `RssFields::render()` | A feed with empty items | Uses the row number of the view |
| `TranslateFormBase::$filterValues` | The search of another translator | No static |
| `FieldPluginBase::getElements()` | Labels in another language | No static |
| `ContentTranslationHandler::addTranslatabilityClue()` | Labels in another language | No static |
| `ViewEditForm::getFormBucket()` | The relationship labels of another view | No static |
| `ViewsFormAjaxHelperTrait::$ajaxTriggerButtons` | Buttons with other names than in the form that was sent | Counted for each request |
| `Sql::placeholder()` | The same results, cached again for each request | Counted for each request |
| `FieldStorageConfig::$inDeletion` | After an error, unused field storages were not deleted | Cleared after an error |
| `EntityViewBuilder::$recursionKeys` | After an error, an entity stayed marked as being rendered | Reset by the kernel |
| `ExtensionDiscovery::$files` | New modules were not found | Reset by the kernel |
| `Page::$pageRenderArray` | The page of an earlier view | Belongs to one request |
| `Timer::$timers` | Times added up over requests | Reset by the kernel |
| The time zone of PHP | The zone of the previous user, if the site has no default | Restored by the kernel |
| The time limit of PHP | The limit that cron sets | Restored by the kernel |
| The error mode of libxml | XML errors without a warning | Restored by the kernel |
| `ConfigInstaller::$isSyncing` (a service, not a static) | After an error, installing a module acted as if an import was running | The service resets itself |

## Fixed without a test that failed first

These come from reading the code:

- `DirectWritePreconditionBypass::$isBypassed` switched off two checks of Package Manager until the worker ended.
- `ComposerInspector` kept the message that Composer is missing, even after somebody installed it.
- `RecipeRunner::$isApplying` and the recursion check of `EntityReferenceItem::generateSampleValue()` stayed on after an error.
- `ImageItem::generateSampleValue()` could return an image that had been deleted.
- `Sql::setupTimezone()` set the time zone of the database once per worker, and so not for a new connection.

## Cleared by earlier changes

`batch_get()`, `_batch_queue()`, the shutdown functions, `Database::commitAllOnShutdown()`, `Html::$seenIds`, `Html::$isAjax`, `FormState::$anyErrors`, and the two properties of `Helper` in the default admin theme. `drupal_static()` is cleared by `drupal_static_reset()`. `Renderer::$contextCollection` already belongs to one request.

## Kept on purpose

- **The same for every request:** the field type maps of the database drivers, `Unicode::encodingFromBOM()`, `Environment::getUploadMaxSize()`, `GDToolkit::checkAvifSupport()`, `MenuTreeStorage::preSave()`, the empty `Attribute` objects that are cloned before use, and the parsers of annotations.
- **Keyed by what they depend on:** `FileCache::$cached` (checks the time of the file), `NaturalSort::$collators` (language), `Html::$classes`, `ResourceTypeRepository`, `WorkspaceTracker::getIdField()`.
- **Set again before each use:** `MailFormatHelper::$urls`, `TemporaryQueryGuard`, `CssOptimizer::loadFile()`.
- **Belongs to the process:** `Settings`, `Drupal::$container`, the connection objects of `Database`. We first put its other properties here too. That was wrong: the active connection, ignored targets, logs and added connection details all reached the next visitor. `Database::endRequest()` resets them now, see [DATABASE.md](DATABASE.md).

## Still open

- `NavigationContentLinks` has a weight that only goes up. The order of the links stays the same.
- `MenuLinkContent::$entityIdsToLoad` can load links that an earlier request asked for. The result is the same, with more work.
- `Html::$classes` grows with the number of different class names, without a limit.
- `User::$anonymousUser` is cloned for each use. Nobody tested whether a module can change the original.
- `ContentEntityBase::$fieldsToSkipFromTranslationChangesCheck` keeps field names. A computed field that is added later is missing from it.
- `$GLOBALS['_current_view']` keeps the last view after an error.
- FrankenPHP doesn't undo `ini_set()` between requests. Core restores its own changes, but a contributed module may not.
- `ignore_user_abort()`, which cron calls, was not tested.
- Closures that capture a reference were listed, and only checked by name and place.
- The packages were listed and read quickly, not tested. The one to look at first is the task queue of `guzzlehttp/promises`, which registers its shutdown function once.
- Contributed and custom modules. The script also reads those in `web/modules`.

## Later: services, not only static variables

Running [core's full test suite](SUITE.md) showed that services keep more than this search of static variables could find. Two scripts look for that: `suite/retained.php` compares services between two requests, and `suite/unreset.php` reads the code for properties that nothing empties.
