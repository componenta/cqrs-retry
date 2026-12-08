# Retry-condition integration verification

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
