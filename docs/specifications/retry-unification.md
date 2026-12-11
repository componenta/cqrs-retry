# Retry consolidation

Status: shared executor migration passed functional/static matrix; follow-up budget and classifier checks pending. No release authorized.

The shared RetryExecutor owns the attempt lifecycle, time budgets, outcome retention, and sleep. Backoff owns delay and jitter strategies. CQRS middleware owns metadata, the original operation, and its command-specific predicate adaptation. No second retry loop, float scaling fallback, native sleep implementation, or jitter arithmetic remains in the adapter.

The CQRS metadata will use maxAttempts, a BackoffInterface instance, an optional elapsed millisecond budget, and the existing operation-aware condition. Default delay remains a fixed 100 ms with 25% symmetric jitter. The new API uses Backoff's ordinal strategy semantics, not legacy per-step truncation. For example, initial 5, factor 1.5 yields 5,7,11 rather than 5,7,10. Exact integer arithmetic replaces legacy float rounding. Explicit jitter decorators configure the strategy; sleep and monotonic time belong to the injected RetryExecutor. No legacy signatures or compatibility aliases are intended.

Retain exact handler results and failures, original operation identity, native attribute callback scope, explicit predicate replacement, no application predicate on success or final failure, and reentrant/Fiber isolation. Preserve condition failures and their primary cause. The core classifier sees every outcome; the CQRS adapter short-circuits success and the final attempt before calling application predicates.

Public seams: middleware execute with real core executor, controlled sleeper and clock, real backoff strategies, and existing metadata/provider and handler boundaries. This proves CQRS composition, not the independent arithmetic or native sleep implementation of dependencies. No duplicate test suite for third-party or shared core behavior.

The middleware accepts a RetryExecutor and a RetryConditionInterface. The default condition uses RetryOnException with the CQRS marker (which extends Throwable). A configured core classifier is used only if the attribute supplies no command-aware condition. The attribute's attempt and elapsed limits are validated on materialization; the executor also enforces its own public policy invariants. Legacy callback error projection remains CQRS-specific.

### Coordinated branch reconciliation

Merged the main-branch metadata-only cleanup `7629261b9e5ef12eb8334aad4956cb4424f02539` without restoring retired implementations or changing the public retry contract. CI now pins the current Retry `f28f16402d003ef0efcd0286984f36a5b1d7be5a` and consolidated Clock `3b63b6d42a45aa52a04fff03489eccb28fbdbea8` source revisions in both verification and quality jobs. The earlier baseline/benchmark pins and quality gates are retained. Results for this exact merged graph are pending; no release is authorized.
