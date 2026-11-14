# Order timing

Rumble records elapsed calendar seconds in UTC through WooCommerce CRUD, supporting both HPOS and post-based storage. No scheduled timer or additional staff action is needed: a current interval is evaluated at read time and accumulated when the status changes.

| Clock | Status slugs |
| --- | --- |
| Production | `on-hold` (Order Goods), `on-order`, `processing`; legacy `ecom` is treated as Order Goods |
| Preproduction | `rumble-draft`, `checkout-draft`, `draft`, `art-approval`, `quote` |
| Fulfillment | `ready-pickup`, `ready-delivery`, `ready-ship` |
| All paused | `investigating`, `pending` (Needs Invoicing), `waiting-payment`, completed/cancelled/refunded/failed, unknown statuses |

Investigating is between Waiting for payment and Order Goods in the conveyor definitions and status selector. The conveyor's existing empty-stage filtering remains in place.

## Stored data

- `rumble_order_clock_started_at` (site option): fixed rollout timestamp. Existing untracked orders use this boundary, or their later creation timestamp. There is no bulk rewrite of orders and no guess at pre-rollout history.
- `_rumble_order_clock` (order metadata): version 1, `tracked_from`, `partial_history`, current `status`, `entered_at`, `entered_by`, and accumulated `status_seconds` for closed intervals. New orders initialize at actual first save even when intake backdates the order date. The first subsequent status change persists existing orders' initial boundary and interval.
- `_rumble_status_history` retains its existing `from`, `to`, local `at`, and `user_id` fields for compatibility with work-order paperwork. New transitions also record `at_utc`, `from_entered_at_utc`, `from_exited_at_utc`, and `from_entered_by`. `at_utc` is the entry time for `to` and the exit time for `from`. Initial entry is held in the clock state until the first exit. History is no longer truncated to 100 entries; already-discarded history cannot be restored.

`rumble_order_clock_snapshot()` returns separate totals, per-status totals (including investigation duration for future reporting), coverage information, and whether production is running. Investigation duration is historical data, never added to any of the three clocks. Terminal statuses stop them too. Reopening or revisiting a status resumes accumulated totals without resetting them.

## Current presentation

The layout and existing save/loading workflow are preserved. Production age and 7/14-day report warnings use accumulated production time, and warnings are suppressed while production is paused. The conveyor's due-date warning uses a timeline with recorded nonproduction intervals removed; the order's stored/displayed needed-by date remains unchanged. The aging chart identifies paused production orders separately.

The report identifies the rollout boundary so partial historical timing is not mistaken for full-lifetime data. Reporting now graphs preproduction, production and fulfillment totals for fully tracked completed jobs. Status-pressure averages show actual elapsed time in the current status, including payment and investigation waits; those waits remain excluded from all three shop clocks. Calendar cycle time remains available in the reporting dataset for existing consumers.

## Verification

Run `php tests/order-clocks.php` for standalone deterministic regression checks of the clock lifecycle, UTC/DST behavior, history retention, coverage boundary, relationship preservation, status registration/position, dashboard warnings, and reporting aging. These tests use in-memory WooCommerce/WordPress doubles; they do not create or change customer orders or exercise a browser/live database.

## Performance reporting

Reporting defaults to the last 90 days and retains the editable date range. Seven-day buckets start at the selected range's first local date. Completed jobs with persisted, full clock history contribute to stage averages and the production median. Open/reopened jobs and partial/unrecorded histories do not contribute to speed averages; excluded counts and half-range comparison sample sizes are displayed. Zero-hour stages are valid; empty cohorts are gaps. Repeated status visits remain accumulated.

Needs Invoicing (`pending`), Waiting for Payment (`waiting-payment`) and Investigating are separate delay graphs sourced from existing per-status seconds. They never contribute to the three shop clocks. Current status pressure uses actual elapsed status duration even for paused statuses. Backlog growth shows cumulative arrivals minus completions during the selected range, not reconstructed historical queue size. Weekly completed job value uses order totals, including tax and shipping, separated by currency; it is neither collected cash nor profit.

Run `php tests/reporting-performance.php` for cohort, comparison, exclusions, pause separation, currencies, zero/missing data and chart rendering checks.

## Recovered daily queue history (2026-10-14)

The daily three-line queue chart now reads pre-rollout `_rumble_status_history`
records as well as precise UTC clocks. Legacy `at` values are local wall-time
values; reporting converts them using the site's timezone and the offset at the
recorded date. Ambiguous or nonexistent DST wall times are excluded.

Matching adjacent `to` / `from` status changes establish observed intervals.
Recovery starts at the first recorded entry, never at a potentially backdated
order creation date. Broken chains omit the unknown interval. The final
interval runs to now only when its status matches the actual current status.
Recovered histories remain partial: daily averages use recorded queue time,
which may be a lower bound, with partial sample counts in point tooltips. Empty
queues, future dates and missing intervals are gaps. Investigating, payment,
invoicing and terminal intervals contribute no queue time. Completed and
cancelled jobs contribute to earlier snapshots only while they were in a queue.

Recovery happens when reporting reads records; it does not rewrite original
history, change live clocks, change statuses, or send notifications. Weekly
completed-job timing still requires full precise clock coverage. The reporting
cache version was bumped so prior bundles are not reused.

`php tests/reporting-queues.php` covers legacy conversion, summer/winter offsets,
DST folds/gaps, mixed old/new events, broken chains, partial sample labels, and
daily queue departures. A read-only SHORTINIT live verification found 1,814
pre-September-17 queue intervals and daily samples beginning June 3, 2026.

## Daily queue totals (2026-10-26)

“Daily average TOTAL time in each queue” sums accumulated queue hours across
jobs present at each end-of-day snapshot (today uses now), without dividing by
job count. Departing jobs remove their entire accumulated contribution. Empty
queues plot zero so clear-outs remain visible; future dates remain gaps. Pauses,
revisits and partial-history handling are unchanged. The separate queue
performance chart still averages departing jobs. Reporting cache version 10
invalidates prior averages.

## Production status lines (2026-10-26)

Both daily queue charts retain the three aggregate lines and add Order Goods,
On Order and Processing, each with its own checkbox and color. Status totals
include accumulated time only in that status for jobs currently there; status
performance averages use departures from that status, including moves within
Production. Legacy `ecom` and `on-hold` both count as Order Goods. Investigation
pauses do not add time or create departures when returning to the same status.
Comparisons include all six series. Values display in days; checkbox changes
rescale the visible lines immediately. Cache version 11 includes the new series.
