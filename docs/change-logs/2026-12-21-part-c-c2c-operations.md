# Part C, C2c: operations, failure notifications and deletion guards

Third and last PR for [C2 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c2-fresh-schema-contracts-permissions-and-operations), implementing [section 5 of the C2 design](../plans/2026-12-21-part-c-c2-implementation.md#5-operations-c2c). Branch `part-c/c2c-operations`, stacked on `part-c/c2b-host-api`. C2 is complete with this PR.

## Outcome

| Suite | Before | Now |
| --- | --- | --- |
| Core | 1,031 passed, 143 skipped | 1,208 passed, 143 skipped |
| Filament | 20 passed, 3 skipped | 25 passed, 3 skipped |
| Reference | 127 passed, 11 skipped | 129 passed, 11 skipped |

PHPStan passes in both packages with empty baselines. Pint passes in all three. The core suite gave the same result on five consecutive random orders, and the two-connection race test passed twelve consecutive runs.

## Changes

### Operations

`Operations\Operations` owns every write to `odk_operations`.

- **Start**: authorise through the access gate, insert the row with its lock in one statement inside a transaction, dispatch the job after commit. The unique key on subject and `active_lock` refuses a second start, including while the first is queued.
- **Locks**: template import on the template; deploy and publish share one form build lock; translation import and pull have their own form locks; entity sync on its list; archive on the owner. An owner archive blocks every other start for that owner except its own child runs.
- **Takeover**: a holder past `expires_at` is closed as `failed` / `timed_out` before the new run takes the lock. `odk-link:close-expired-operations`, scheduled every minute, does the same when nobody retries.
- **Dispatch failure** leaves the row `failed` / `dispatch_failed` with the lock released, and a second start succeeds.
- **Worker guard**: `checkpoint()`, `write()` and `complete()` all carry the predicate "this operation id is still active and still on my claim". A superseded worker gets `OperationSuperseded` and its domain write rolls back. Every guarded update increments `lock_version`, because MySQL reports changed rows, not matched rows.
- `OperationJob` is the base for queued work: ids only, one try, asserts host configuration, claims, rechecks subject and owner, and turns any exception into a classified failure.
- Config: `operations.*` (queue, timeouts, schedule switch) and `notifications.repeat_after`.

### Failures and notifications

- `OperationFailed` is the single failure event, dispatched after commit.
- One listener notifies: the requester, or the administrators; template import failures go to both. Once per operation, and once per cause until a success or `repeat_after` passes (P35).
- The user sees a short translated sentence by failure code, never an exception message (U31). Detail is redacted (credentials, tokens, paths, database names, SQL bindings) and stored on the operation.
- `OperationNotification` gains `operationId`, `subjectLabel` and `ownerName`.

### Deletion

- 13 guarded models refuse `delete()` with a `DeletionRefused` naming a blocker code. The hook only refuses: it writes nothing and calls nothing remote.
- `deletionImpact()` reports blockers, what would be removed locally, and (from C6) what happens on Central.
- `DeleteTemplate` (`templates.manage`) and `DeleteForm` (`forms.deploy`) authorise, compute the impact, then delete dependants in order, leaving no orphan text, media or operation rows. Local only until C6.
- `GuardsOwnerDeletion` is an optional trait for the host owner model. The reference `Team` uses it.
- In the Filament package, `ReportsRefusedDeletes` turns a refusal from a stock delete action into a notification instead of a 500.

## Proof

| Item | Test |
| --- | --- |
| Duplicate operation starts (L83) | Core `Unit/Operations/StartTest`, `ConcurrentStartTest` (two real connections) |
| Timeout takeover (L83) | Core `Unit/Operations/TakeoverTest`, `CloseExpiredOperationsTest` |
| Dispatch failure (L83) | Core `Unit/Operations/DispatchTest` |
| Stale workers (L83) | Core `Unit/Operations/StaleWorkerTest`, `OperationJobTest` |
| Events after commit | Core `Unit/Operations/OutcomeEventsTest` |
| Safe notifications (U31, P35) | Core `Unit/Operations/FailureNotificationTest`, `RedactorTest`; reference `Feature/Operations/OperationFailureTest` |
| Deletion guards (U5, U7, P17, F36; L82) | Core `Unit/Deletion/DeletionGuardTest`, `DeletionImpactTest` |
| Stock delete action is safe (U5, U7) | Filament `Feature/Deletion/FilamentDeleteActionTest` |
| Same protections in later features | `expectGuarded()` applied to `Operations::start`, `DeleteTemplate`, `DeleteForm` |

## For a reviewer to check by hand

- **Queue `retry_after`.** The reference app's database queue re-delivers a job after 90 seconds (Laravel's default). The job timeout is 540 and `running_timeout` 600. A re-delivered job hits `tries = 1`, and its `failed()` hook would close a run that is still working. Nothing dispatches a job yet, so nothing breaks today. It must be raised above the job timeout before C3 queues the first import. The app README documents `DB_QUEUE_RETRY_AFTER=660`.
- **`DeleteForm` uses `forms.deploy`.** None of the nine abilities names form deletion.
- **The guard refuses; it does not cascade.** A direct `delete()` of an unblocked template or module that still has plain children hits the foreign key. The delete actions are the supported path.
- **A start racing a delete** can leave a run whose subject is gone. The job then fails as `subject_missing`. The owner-archiving check takes no lock.
- **Trait order.** `GuardsDeletion` must be used before `InteractsWithMedia`, whose own hook deletes files. A test proves the order with a current revision's workbook.
- **The scheduler needs a working cache store**, because the sweeper uses `withoutOverlapping()`.
- **`FilamentOperationNotifier` now escapes plain-string titles and bodies.** A host passing HTML as a plain string sees it escaped; an `HtmlString` passes through.

## Differences from the design, now recorded in it

- An archive run is authorised at platform scope with no subject.
- The lock holder is read with `lockForUpdate()`, because a REPEATABLE READ snapshot can miss a holder committed later.
- A timed-out run also gets a `cause_key` and an error entry, so the repeat rule applies to it.
- `share()` moves the run to running and heartbeats. `checkpoint()` and `complete()` merge counts and context. `increment()` does not extend the deadline.
- `notified_at` is not set when there are no recipients.
- The delete actions return the `DeletionImpact`. `GuardsOwnerDeletion` also refuses a soft delete.

## Clean-up after review of C2

Two approved removals, each its own commit on this branch.

- **Retired tests deleted.** 33 test definitions (49 cases with their datasets) in 17 files tested implementation details or defects of code removed in C2a. No file was left empty, so none was deleted. Skipped counts fall to 99 (core), 1 (Filament) and 8 (reference); passing counts are unchanged.
- **Unused dependencies removed.** Core: `kirschbaum-development/eloquent-power-joins`, `shiftonelabs/laravel-cascade-deletes`, `staudenmeir/belongs-to-through`, `staudenmeir/eloquent-has-many-deep`. Filament: `filament/spatie-laravel-media-library-plugin`, `simplesoftwareio/simple-qrcode`. All four lock files are refreshed for these packages only.

## Left for later milestones

- An archive job (C9) needs a way past the inactive-owner check, since its owner is going inactive on purpose.
- Deleting an owner's replacement variant directly can orphan its texts. C4's actions own that cleanup.
- When C3 adds a child table or morph under a template, add it to `Deletion\TemplateContent` and `OwnerTemplateContent`.
