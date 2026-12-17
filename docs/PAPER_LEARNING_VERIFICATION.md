# SMART TRADER AI · Paper learning release checklist

17 December 2026 · Working tree based on 893f3c7 · Local verification only

## Release decision

Hold production rollout until the staging checks below pass. No live orders, deployment, remote migration, credential refresh or outbound Telegram test was part of this run.

## What is automatic

- The daily review is scheduled at 16:15 Asia/Kolkata. PAPER_LEARNING_ENABLED defaults to true in this revision. Set it to false in the target environment to disable automatic review and learned entry selection. Refresh cached configuration and restart long-lived workers when changing the flag.
- An existing enabled scanner and active LIVE_MARKET_PAPER portfolio are required. A user-level parameter override takes precedence. No strategy or portfolio is automatically enabled.
- New repeated loss reports on the same stock, strategy and portfolio can propose an entry filter. Risk-only proposals remain manual. Existing manual experiments are not retroactively enrolled. A pending proposal for the strategy can prevent another proposal from being generated.
- Only completed non-demo Upstox history is accepted for automatic review. At least 120 bars are required. The last 30% must start after the learning window. Mixed sources, duplicates or future timestamps block review. A proposed experiment may legitimately wait for new data.
- The existing out-of-sample comparison and walk-forward checks must both pass. The validated entry filter is limited to the exact user, portfolio, strategy, instrument and timeframe. Global promotion remains manual. Risk limits and existing positions are unchanged.
- Use Self-Learning & Alerts to see the review state. Look in Agent Logs for paper-exp-<id> to distinguish actual scanner use from approval. A learned rule can still return HOLD. A signal is not an order fill.

## Local evidence

The method ledger in app-methods.csv records PHP method entries for one isolated test run. A PHP parser located concrete method bodies in app/. Counters were inserted in temporary copies before first statements and loaded via a test-only Composer class map. File fingerprints refer to the source without counters. Counts vary with test timing.

- Instrumented run passed 215 tests and 6,516 assertions. All 648 concrete app methods were entered at least once. This includes guard returns, model relationships, framework hooks and mocked integrations. No assertion of full branch coverage is made.
- The dashboard rendering and Node syntax test ran separately with 17 assertions. Run node tests/dashboard.test.mjs for the two offline dashboard tests.
- PaperLearningTest feeds two loss records through the investigator and checks the waiting and rejection paths. A second fixture supplies a validated model and controlled BUY signal, verifies stale price rejection, a fresh virtual fill, version logging, isolation and unchanged risk parameters. It does not establish an organically successful experiment or profitability.
- The annual scenario checks the configured 2026 session calendar and synthetic monitoring cycles. It is not a replay of historical Upstox ticks or an independent holiday calendar check.
- The offline migration command only reports local checksums. It cannot certify MySQL connectivity.

## Gates before rollout

1. Use an isolated disposable MySQL test database. Run the five mysql-concurrency tests for constraints, candle uniqueness, precision, reservations, simultaneous workers and deadlock recovery. Do not point testing at production.
2. On staging confirm effective config, migrations, real trading disabled, queue heartbeat, daily review scheduling, candle coverage, provider rate limits and clock consistency. Check stop-loss eligibility on each open paper position.
3. Follow one genuine candidate from loss records through validation and the next matching scan. Match the experiment ID to the logged decision. Check both stale and fresh conditions and do not force a trade.
4. Verify recipient-side Telegram delivery separately with permission. Verify outage deduplication, dashboard-only recoveries and no repeated recovery notifications.
5. Check real browser rendering, external widget availability and the deployment package. Include app/Services/Learning/PaperLearningService.php. No new database migration is required for the learning changes.

## Rollback

Disable PAPER_LEARNING_ENABLED and refresh the configuration and workers. Confirm queued learned entries are rejected if the rule is no longer eligible. Preserve orders, alerts, model history and positions. Revert the release as a unit if necessary, after reviewing pending scheduled signals. Keep real-money execution disabled.
