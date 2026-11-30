# G-2 (HubSpot goals import): open items before it ships

This branch keeps the HubSpot goals import that was split out of 0.17.0 (Q-G-19 (b)). Before it is rebased onto the
release that ships it, these items from the 0.17.0 pre-tag audit (appendix ZFE in `BUNDLES_SECURITY_ANALYSIS.md`)
must be done. They are not fixed on this branch yet.

## ZFE-L4 (Low): a re-import retargets frozen goals and overwrites manual edits silently

Where: `src/Application/HubSpot/HubSpotForecastWriter.php`, `settleGoals()` (the closed-period check) and `upsert()`
(the `retarget()` of an existing goal).

1. **Refuse a finalised goal or a closed period.** The closed-period check only looks at the period derived from
   HubSpot's current dates. If the HubSpot goal moved from a closed quarter to an open one, the existing goal (still in
   the closed quarter, `final_attained` set) gets a new `target_value`, so the closed period's attainment changes.
   - Before `retarget()`, refuse the row (`period_closed`, counted as skipped) when `$current->getFinalAttained() !==
     null` or when the **current goal's** period is closed.
   - Lock that period too: add the current goal's period key to the keys the page share-locks, in key order, before
     any goal is locked (the 0.17.0 lock order, ZFE-L1: periods before goals).
   - Decide on the status from the locking read (`ForecastStoreInterface::periods($keys, 'share')` now returns the
     locked rows, ZFE-M1); never from a plain read made earlier in the unit (`refs()` and the other plain reads fix the
     REPEATABLE READ snapshot on MySQL / MariaDB).
   - Test: a goal imported into a closed quarter, its HubSpot dates moved to an open quarter, re-import ⇒ the closed
     goal keeps its target and `final_attained`; a close committing while the page waits ⇒ the row is refused (race
     probe as in `ForecastRaceTest`, MySQL 8.4 and MariaDB 11.4).
2. **Manual edits.** Every re-import replaces a goals manager's change to an imported goal's target or name. Choose one
   (owner decision, recommended: the hash):
   - **Last-imported hash (recommended; CHANGELOG "Not in this release" already promises it).** Store a hash of the
     last imported target and name on the goal (or on its `ExternalRef`); on a re-import, when the stored values no
     longer match that hash, the goal was edited by hand: skip it with a row (`goal_edited_locally`) and leave it;
     otherwise retarget and store the new hash. Needs a column (UPGRADING DDL for the 4 engines).
   - **Or document the overwrite** in USAGE ("HubSpot goals") and UPGRADING: a re-import overwrites target and name of
     imported goals; edit them in HubSpot, not in the kit.

Also on rebase: the HubSpot writer is `HubSpotTeamsWriter` on main (the goals part moved here); keep the goals scope
`crm.objects.goals.read` optional and probed.

## ZFE-v-I4: `GoalSource::HubSpot` removed from 0.17.0

0.17.0 ships `GoalSource` with `Manual` only, and the OpenAPI goal `source` enum lists only `manual` (the kit never
wrote `hubspot`). When G-2 is rebased onto the release:

- add `case HubSpot = 'hubspot';` back to `src/Domain/Enum/GoalSource.php`;
- add `hubspot` back to the goal `source` enum in `tests/Support/CrmApiOpenApi.php` and regenerate
  `docs/openapi/crm-v1.yaml`;
- note it in CHANGELOG "Added" and UPGRADING (a new enum case: breaking for an exhaustive `match` in host code only).

## ZFE-v-L1: read the override row with a locking read

On main, `ForecastStoreInterface::dealForecast($lock = true)` is always a locking read by the exact key again (a
plain probe missed an override committed while the unit waited). Any G-2 code that decides on a row's existence
inside a unit that waited for a lock must use a locking read too, never a plain probe.
