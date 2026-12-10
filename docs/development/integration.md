# Retry-condition integration verification

> Historical v4 verification follows; new integration evidence is recorded at the end of this file.

## Verify the stable dependency graph

Use 64-bit PHP 8.5.13 or any later 8.5 patch and Composer 2. Install with `composer update --prefer-dist`, then run `composer test` and `composer analyse`. The package uses the published CQRS 5, Config 4, and Backoff 1 dependency graph. To check the minimum supported Backoff version, run `composer update --with componenta/backoff:1.0.0 --prefer-dist` before repeating both checks.

CI checks the latest stable dependency graph and the specified minimum dependency version on PHP 8.5.13 and the current 8.5 patch. Release commits on `main` use the same test and static analysis matrix.

## Original verification record, 2026-11-26

### Contract evidence

- Before the feature, the existing package tests passed on the migrated dependency graph: 30 tests, 95 assertions. The 20 new condition cases failed because `Retry` did not accept the `when` argument.
- After implementing conditions, the complete public suite verifies replacement classification, attempt bounds, exact failure/operation identity, condition failures, strict boolean results, unchanged default scheduling, native trait scope, repeated metadata lookup, real Config4/DI6 wiring, and independent interleaved Fibers.
- A condition can suspend in one Fiber while another operation completes its own attempt sequence. By-reference argument reassignment cannot replace the middleware's original operation/failure/counter.
- `composer analyse` checks production code at maximum level. No suppression baseline is used.
- On the original verified graph: **51 tests / 210 assertions passed**; maximum-level PHPStan passed, Composer strict validation passed, and all production platform requirements passed.
- The CI workflow YAML/PHP matrix was parsed, and the actual dependency-install recipe was executed locally. Remote Actions execution is separate from these local results.

### Lock/retry composition

Follow the [joint installation and composition check](https://github.com/componenta/cqrs-lock/blob/v4.0.0/docs/development/integration.md#lockretry-composition) to exercise both middleware orders with the published packages.


## Shared RetryExecutor verification (2026-12-10)

- RED at `aa38674b92202b1bdcbfc8c43ffa12d4de3815e8`: all four configurations reported 57 passing tests and the expected failure for missing executor injection ([run](https://github.com/componenta/cqrs-retry/actions/runs/48598661231)).
- GREEN at `485d42bc8bce14d2b858a470e0135428bdb6278d`: four verification configurations passed, 48 tests / 210 assertions and PHPStan MAX ([run](https://github.com/componenta/cqrs-retry/actions/runs/48599313441)). The obsolete native sleep probe and constructor validation cases for removed scheduler/exception-list arguments were replaced by shared policy composition. The reduced count is not a skipped test or threshold change. Updated ordinal and exact arithmetic expectations are documented in the new contract.
- Follow-up checks exercise elapsed budget propagation and the injected classifier through the real executor. Minimum dependency verification now pins both Retry and Backoff 1.0.0. No release authorized. Cross-package integration with the unpublished CQRS Lock revision and full mutation audit remain separate acceptance tasks.


## Shared Clock integration

The new core Retry constructor uses Componenta Clock 2.x types. The provisional Retry ^2.0 constraint is tested against exact source commit `608036b30daedcfa3f850687c603f912179f9f90`. Test wait callbacks use the shared manual clock rather than a sleeper that returns without advancing time. Three giant-delay composition vectors (formerly testing Backoff's precise integer calculation via a single synthetic millisecond sleep) are not valid timing fixtures for the new chunked real waiting contract. Their arithmetic is owned and tested by Backoff. A new CQRS integration test confirms that PHP_INT_MAX metadata delay and budget are propagated without narrowing and rejected at the admission boundary, before any wait. The ordinary ordinal and jitter composition scenarios remain. The full-source mutation and coverage job now measures the CQRS adapter; publication remains disabled on the branch.

The first shared-Clock adapter audit ([run](https://github.com/componenta/cqrs-retry/actions/runs/48610511236)) passed 49 tests / 220 assertions, 100% statement coverage and 34/38 full-source mutants (89.47%). Pest reported four default-parameter expression mutations as uncovered. Default strategy materialization now takes place explicitly after validating the attribute's limits; an omitted or null strategy requests the documented default. The integration case controls only the native random source, observes both real middleware wait endpoints (75 and 125 ms), and verifies the returned operation and attempt count. The probe forwards to PHP's native random source outside this case and is reset in finally. It does not duplicate the Backoff arithmetic oracle. The 10,000 ms cap remains unchanged; small changes above the fixed strategy's attainable range may be equivalent and are not credited automatically.

Correction: the native-function probe is not a supported public seam. It worked with Backoff 1.0 but failed on 1.1's direct global random_int call. It has been removed, including the bootstrap hook. The native default integration asserts only valid wait bounds and exact retry count, which hold for every legitimate random result; it makes no statistical assertion about observing endpoints. Deterministic endpoint coverage remains in the explicit JitteredBackoff/SymmetricJitter composition case through its public random-source argument. Mutation results for random-dependent default constants are not considered deterministic evidence of their detection. No Backoff implementation or compatibility matrix has been weakened.

## Paired performance measurement

The branch CI compares three source configurations on the same PHP 8.5 runner and stable dependency graph: original CQRS middleware `3faeeda17609d885f8e8fe505d3dff74e5899fd4`, the unified middleware with the old Retry core `0e63f3d0b678c3750653da88770b22449bc7cc60`, and the unified middleware with the exact current core fixture. Separate fresh worker processes verify actual class source paths, exact original operation and final outcome identity, and invocation counts. Six scenarios distinguish the no-metadata path, default and zero-delay successful calls, one/two failed attempts followed by recovery, and terminal exhaustion. Each worker warms up 1,000 calls, measures 20,000 calls per scenario, and reports seven rotated-order rounds and medians. No native waiting, randomized retries or dependency installation time is included in the CPU measurements. Results are informational paired microbenchmarks, not request-level SLA guarantees. No release authorized.

## Allocation reduction and paired comparison

Previous combined baseline: CQRS `1ad06e147febe0905168cbaf0d12d368ee9115fc` / Retry `40005b33c949eb5ee9ae81e499044455925ebcf2`. The command classifier is now one internal readonly implementation of the existing RetryConditionInterface instead of a capturing closure wrapped in CallbackCondition. It keeps the original operation, native callback isolation, terminal-attempt guard, default classifier and exception projection. No new public contract or caching of mutable strategy objects. The pinned optimized core `56bf8b7486bc51c08a1462ba4a232c9570c4b62d` retains all clock samples, avoids allocating an unobservable RetryReport in execute(), and simplifies redundant budget checks. The expanded same-runner benchmark compares legacy CQRS, the previous unified CQRS with core v1, the exact previous combined implementation, the previous adapter with the optimized core, and both optimized implementations. It isolates the core change and the adapter change rather than comparing absolute times from separate runners. The previous benchmark showed overhead of approximately 1.7–4.3 microseconds per marked operation; no production timing regression is accepted as resolved without measurement.

At `18328e6`, the direct classifier and core allocation reduction passed all five CI jobs, 50 tests / 231 assertions, 100% statement coverage, and 36/40 strict mutations (90.00%, no timeouts) ([run](https://github.com/componenta/cqrs-retry/actions/runs/48623770685)). The paired median results, in ns per marked operation, were previous/core-optimized/both: default success 2174.1/2121.9/2015.4; zero success 2135.9/2096.6/1985.1; one failure 3574.1/3509.6/3386.7; two failures 4988.5/4907.6/4752.8; exhaustion 5108.6/4989.0/4799.3. Combined reduction 4.7–7.3%. Unmarked dispatch stayed near 173 ns. A material overhead relative to the original CQRS-only implementation remains.

The follow-up caches only the built-in immutable default Backoff strategy, which uses native randomness and retains no user state. Explicit strategy objects are neither replaced nor cached. Native metadata still materializes fresh attribute instances; a new stateful-strategy dispatch test protects that ownership boundary. The sixth benchmark mode pins the previous direct-classifier adapter so the default-strategy optimization can be evaluated independently.

## Raw-sample wait correction and sampling benchmark

The previous allocation-optimized CQRS revision `3463c7d2c3f09b9c8db80252c771117a7290ae8d` passed all five CI jobs ([run](https://github.com/componenta/cqrs-retry/actions/runs/48624611435)), 51 tests / 238 assertions, 100% coverage and 36/40 strict mutants. Caching only the immutable default strategy reduced the default-success median from 3883.9 to 3496.1 ns (9.98%) in the same-runner comparison; explicit-strategy paths showed no consistent additional gain. Relative to the pre-allocation combined baseline, marked operations improved approximately 5.1–15.9%; legacy-only overhead remains.

CI now pins the exact audited Retry `27aeb1ab0cac219f75712794cb91d4bf05ceac80` and Clock `636aa2d4273f0a0658f1a0410acaeb2fcc4755a6` sources. Clock's provisional additive 2.1 API corrects mixed-representation wait measurement. Retry's [full verification](https://github.com/componenta/retry/actions/runs/48627415142) passed 71 tests / 31,422 assertions, 100% coverage, 184/197 strict mutants without timeouts and 8,638 independent elapsed vectors. Clock passed all ten [quality jobs](https://github.com/componenta/clock/actions/runs/48627156660). The dependency-lock check permits only these two exact local fixtures; all other Componenta packages remain stable ZIP dependencies. The minimum Backoff matrix still pins 1.0.0. The four-mode paired benchmark holds the CQRS adapter constant for the previous, clock-optimized and current core combinations. It verifies the real source paths, results and attempt counts. The previous Clock is `155f2d68490f7c3c276502dfcebd7a6642541903`, previous Retry `56bf8b7486bc51c08a1462ba4a232c9570c4b62d`. The legacy CQRS implementation remains a separate reference. No new release or main-branch change.
