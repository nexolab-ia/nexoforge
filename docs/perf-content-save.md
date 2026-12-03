# Content save cost: measurement and optimisation (S12)

Cost of `create-content` / `update-content` per step, for small, medium and large Divi trees, and what was
changed because of it. **Numbers are relative**: they come from a laptop running Docker (OrbStack) on macOS,
so use them to compare steps and before/after, not as a production promise.

## Environment

| | |
|---|---|
| Host | macOS, Docker via OrbStack (10 CPUs), bind-mounted plugin dir |
| PHP | 8.3.37 CLI (`wordpress:cli-php8.3`), no opcache, `memory_limit` 1024M for the run |
| WordPress | 7.1.5 (MariaDB 11) |
| Divi | 5.19.1 |
| User | the NexoForge AI user (role `nexoforge_ai`, no `unfiltered_html`, so kses and the URL scan run) |

## Method (repeatable)

```
bin/bench-content.sh [RUNS=7]
```

* Trees are built from the skill's verified `json tree` examples (`plugin/skill/patterns.md`, `modules.md`):
  whole sections of rows/columns with heading, text, image and button modules, repeated until the node count
  gets close to the target: **small 10, medium 198, large 1898** nodes (the limit is 2000).
* Operations: `create` (new page), `update` (changed tree: a heading differs, so the markup is new) and
  `update-identical` (the same tree again: markup byte-identical to what is stored; title still changes).
* Every measured run is **its own PHP process** (WP-CLI `eval-file`), like one MCP request. Divi keeps every
  render in memory, so repeating large renders in one process grows past 1 GB and is not what a request does.
  Inside a process an untimed small create runs first (autoloading, Divi registry warm-up), and for updates
  the stored page is created untimed. `RUNS` runs per cell; the table
  shows **median / p90** in milliseconds.
* Steps are timed with `hrtime()` through `NexoForge\Content\StepTimer`, a seam that does nothing unless
  enabled (the benchmark enables it; nothing is logged or stored in production). `setup` = Divi module
  registry read plus validator construction; `validate`; `unsafe_urls` (URL-protocol scan); `sanitize`
  (global colors + kses/URL filter on attrs); `serialize`; `trial_render`; `snapshot` (update only);
  `save` (`wp_insert_post`/`wp_update_post` plus the three Divi meta writes); `other` = total minus the steps.
* The benchmark calls the ability callbacks directly (no HTTP/MCP framing, no input-schema validation).
* It removes every page and snapshot it creates, restores the AI-access/draft-only options and deletes the AI
  user if it had to create it (`bin/bench/content-bench.php cleanup`, also run on exit). The scripts live in
  `bin/`, which `bin/build.sh` never packages (it zips `plugin/` only).

## Before (trial render always runs)

| tree | op | nodes | markup KB | runs | total | setup | validate | unsafe_urls | sanitize | serialize | trial_render | snapshot | save | other |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| small | create | 10 | 2 | 7 | 10.9 / 11.7 | 0.0 / 0.0 | 0.0 / 0.1 | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 | 3.7 / 3.7 | 0.0 / 0.0 | 7.0 / 7.8 | 0.0 / 0.0 |
| small | update | 10 | 2 | 7 | 17.2 / 17.9 | 0.0 / 0.0 | 0.1 / 0.1 | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 | 3.4 / 3.5 | 8.2 / 8.4 | 5.4 / 5.7 | 0.0 / 0.1 |
| small | update-identical | 10 | 2 | 7 | 16.6 / 20.6 | 0.0 / 0.1 | 0.1 / 0.1 | 0.0 / 0.1 | 0.0 / 0.0 | 0.0 / 0.1 | 3.8 / 5.4 | 7.8 / 9.0 | 5.1 / 6.4 | 0.1 / 0.1 |
| medium | create | 198 | 48 | 7 | 94.1 / 101.2 | 0.0 / 0.1 | 0.7 / 0.8 | 0.7 / 0.9 | 0.9 / 1.0 | 0.2 / 0.2 | 72.8 / 79.5 | 0.0 / 0.0 | 18.6 / 21.8 | 0.2 / 0.2 |
| medium | update | 198 | 48 | 7 | 118.3 / 123.7 | 0.0 / 0.0 | 1.1 / 1.3 | 0.7 / 0.7 | 0.8 / 0.8 | 0.7 / 0.8 | 74.3 / 75.9 | 11.0 / 12.7 | 28.8 / 33.2 | 0.1 / 0.1 |
| medium | update-identical | 198 | 48 | 7 | 117.9 / 148.4 | 0.0 / 0.0 | 1.2 / 1.2 | 0.7 / 0.7 | 0.8 / 0.8 | 0.7 / 0.7 | 74.7 / 101.7 | 11.2 / 14.3 | 28.8 / 29.6 | 0.1 / 0.1 |
| large | create | 1898 | 462 | 7 | 1,067.6 / 1,182.2 | 0.0 / 0.1 | 6.5 / 6.8 | 6.2 / 6.6 | 12.2 / 14.4 | 2.3 / 2.5 | 933.3 / 1,047.3 | 0.0 / 0.0 | 103.8 / 108.8 | 0.9 / 1.0 |
| large | update | 1898 | 462 | 7 | 1,354.6 / 1,528.7 | 0.1 / 0.1 | 12.2 / 14.6 | 6.4 / 9.0 | 14.2 / 18.3 | 8.8 / 12.8 | 1,045.3 / 1,182.1 | 27.4 / 31.2 | 249.5 / 268.0 | 1.3 / 1.6 |
| large | update-identical | 1898 | 462 | 7 | 1,461.3 / 1,491.0 | 0.1 / 0.1 | 12.5 / 13.2 | 6.6 / 6.9 | 15.0 / 15.9 | 10.0 / 10.5 | 1,132.3 / 1,160.1 | 29.3 / 30.6 | 251.7 / 260.1 | 1.4 / 1.7 |

ms, median / p90 over the runs of each row. Peak memory (MB) of the largest run: 340

## Threshold and findings

Threshold for optimising a step: **more than 25% of the total, or more than 200 ms on the large tree**.
It is applied to medium and large trees, where saving time matters. On the small tree the whole operation
takes 11–18 ms, so no step there is worth optimising whatever its share.

* `trial_render`: 63–88% of the total on medium and large trees (about 1 s of 1.1–1.4 s at 1898 nodes). **Significant.**
* `save`: 104 ms (create) and 250 ms (update) on the large tree, 15–24% of the total, but above 200 ms for update.
  It is WordPress core: `wp_filter_post_kses` (~45 ms of a 117 KB probe save, strips unsafe markup for users
  without `unfiltered_html`) and the revision core stores on update (~30 ms). Both are safety/history features,
  not NexoForge code, so **not touched**.
* `snapshot` (update only): 8 ms of 17 ms (about 48%) on the small tree, but only 9% on medium (11 ms) and 2% on
  large (27–29 ms). Under the threshold where it matters: **unchanged**.
* `validate`, `unsafe_urls`, `sanitize`, `serialize`, `setup`: under 2% of the total on medium and large
  (large: 12, 6, 14, 9 and 0.1 ms). **Not significant: unchanged.** That includes the Gateway/validator
  construction (0.1 ms) and the double kses pass in the URL scan and sanitize (a few ms).
* Small trees are dominated by `save` (fixed WordPress cost, 5–7 ms), the render (4 ms) and, on update, the snapshot (8 ms).

## Change (S12.2)

`Abilities::markup()` skips the trial render only when the serialized markup is **byte-identical to the
post's currently stored `post_content`**. That markup is already what the site renders, so the render could
not tell anything new. Validation, the unsafe-URL scan, sanitizing, serializing, the 2 MB limit, the snapshot
and the save all still run, and every create and every update whose markup differs is rendered as before.
The warnings of an earlier render are cleared on that path so they are not repeated. Nothing was removed or
weakened; a stored page that is already broken stays as broken as it was (the save does not change it).

Guards (deterministic, no wall-clock): `ContentToolsTest` counts the blocks rendered through `render_block_data`
(0 for identical markup; more than 0 for a changed tree and for every create) and `RealSitesTest` checks no stale
warnings; `StepTimerTest` covers the seam.

## After

| tree | op | nodes | markup KB | runs | total | setup | validate | unsafe_urls | sanitize | serialize | trial_render | snapshot | save | other |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| small | create | 10 | 2 | 7 | 10.8 / 10.9 | 0.0 / 0.1 | 0.0 / 0.1 | 0.0 / 0.1 | 0.0 / 0.0 | 0.0 / 0.0 | 3.7 / 4.0 | 0.0 / 0.0 | 6.7 / 6.9 | 0.0 / 0.0 |
| small | update | 10 | 2 | 7 | 17.8 / 18.8 | 0.0 / 0.1 | 0.1 / 0.1 | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.1 | 3.8 / 4.4 | 8.4 / 9.3 | 5.4 / 5.8 | 0.1 / 0.1 |
| small | update-identical | 10 | 2 | 7 | 14.0 / 15.5 | 0.0 / 0.1 | 0.1 / 0.3 | 0.0 / 0.1 | 0.0 / 0.0 | 0.0 / 0.1 | 0.0 / 0.0 | 8.2 / 9.3 | 5.5 / 5.6 | 0.0 / 0.2 |
| medium | create | 198 | 48 | 7 | 91.7 / 92.6 | 0.0 / 0.1 | 0.7 / 0.8 | 0.7 / 0.8 | 0.9 / 0.9 | 0.2 / 0.2 | 72.1 / 72.5 | 0.0 / 0.0 | 17.1 / 18.0 | 0.1 / 0.1 |
| medium | update | 198 | 48 | 7 | 118.7 / 124.7 | 0.0 / 0.1 | 1.2 / 1.2 | 0.7 / 0.7 | 0.8 / 0.9 | 0.7 / 0.8 | 75.1 / 77.6 | 10.8 / 13.0 | 29.2 / 32.3 | 0.1 / 0.2 |
| medium | update-identical | 198 | 48 | 7 | 36.3 / 39.8 | 0.0 / 0.1 | 1.2 / 1.3 | 0.7 / 0.8 | 0.8 / 0.9 | 0.7 / 0.8 | 0.0 / 0.0 | 8.8 / 9.6 | 23.7 / 26.3 | 0.1 / 0.1 |
| large | create | 1898 | 462 | 7 | 1,092.8 / 1,173.8 | 0.1 / 0.1 | 6.5 / 6.5 | 6.3 / 6.5 | 12.3 / 13.1 | 2.5 / 3.1 | 955.7 / 1,032.6 | 0.0 / 0.0 | 107.6 / 113.7 | 0.9 / 1.0 |
| large | update | 1898 | 462 | 7 | 1,413.6 / 1,561.0 | 0.1 / 0.2 | 12.5 / 14.9 | 6.5 / 7.9 | 14.5 / 34.3 | 8.6 / 21.5 | 1,101.8 / 1,235.6 | 29.1 / 30.3 | 246.7 / 259.6 | 1.5 / 1.8 |
| large | update-identical | 1898 | 462 | 7 | 259.7 / 281.1 | 0.1 / 0.1 | 12.2 / 12.5 | 6.3 / 6.8 | 13.9 / 19.2 | 8.5 / 10.2 | 0.0 / 0.0 | 23.6 / 25.5 | 194.9 / 209.1 | 0.7 / 1.0 |

ms, median / p90 over the runs of each row. Peak memory (MB) of the largest run: 340

Identical-markup updates drop from 118 → 36 ms (medium) and 1,461 → 260 ms (large); every other row is
within run-to-run noise of *before*. The remaining cost of a *changed* large page is the render itself
(~1.1 s, Divi's own rendering of 1900 modules), which stays by design.
