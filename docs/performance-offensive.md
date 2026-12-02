# Performance offensive

PAM Native renders through the platform frame clock. Android batches mutations
on `Choreographer`; iOS uses `CADisplayLink` with the display's adaptive maximum.
The engine classifies 60, 90, 120, and 144 Hz displays and gives every frame a
matching deadline.

Reactive patches are incremental twice: the engine evaluates only worklets
whose signal dependencies changed, then visits only bindings indexed to those
worklets. A reusable numeric stack avoids an allocation per evaluation. Native
hosts coalesce pending batches at the next frame boundary.

## Reproduce the budgets

```bash
scripts/build-performance.sh release --check
```

The command measures the mean, p50, p95 and p99 commit latency of 2,000
commits of a 250-node tree and of a one-property patch. Versioned defaults fail
the process above 1 ms mean or 2 ms p99 for full commits and 0.5 ms mean or
1 ms p99 for patches. Override them only while investigating with
`PAM_PERF_ENGINE_FULL_TREE_NS`, `PAM_PERF_ENGINE_FULL_TREE_P99_NS`,
`PAM_PERF_ENGINE_PATCH_NS` and `PAM_PERF_ENGINE_PATCH_P99_NS`.

For production-equivalent compilation:

```bash
scripts/build-performance.sh release
scripts/build-performance.sh pgo
```

Both build `benchmarks/engine/benchmark.c` against the C engine sources with
the flags the Android and Apple hosts ship (`-std=c11 -O3 -ffp-contract=off
-fno-fast-math`) and run it through the exported ABI. `pgo` instruments the
engine, trains it with the canonical workload, and rebuilds using that
profile (GCC `-fprofile-use`, or clang with `llvm-profdata`). CI runs the same benchmark
contract on every pull request, while Android Macrobenchmark and iOS evidence
suites retain frame-time, startup, memory, and long-run budgets.

## Profiling rule

Profile a release-like binary and optimize only measured hot paths. Compare the
same device, build type, fixture, thermal state, and sample count. A change is
accepted only when functional tests remain green and its p99 does not regress.

## Visual DOM budget

```bash
php packages/native/tests/visual_dom_performance.php
```

CI builds a 5,001-node retained document, executes 4,000 indexed selectors and
applies 5,000 property/class changes through one transaction. Default ceilings
are 500 ms for indexing, 500 ms for queries and 5,000 ms for the mutation batch;
override them with `PAM_DOM_INDEX_MS`, `PAM_DOM_QUERY_MS` and
`PAM_DOM_MUTATION_MS` only during investigation. The benchmark prints measured
latencies and peak memory as JSON so release evidence can retain the exact
machine result.
