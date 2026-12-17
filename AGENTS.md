# Agent guide: Automattic/ElasticPress (VIP fork)

This is WordPress VIP's fork of [10up/ElasticPress](https://github.com/10up/ElasticPress). VIP mu-plugins loads it as the
`search/elasticpress` submodule, pinned to a commit of this repo's `develop`. Most of this guide is about syncing the fork
with upstream releases.

## Rules

- **Forward-only, one copy.** Upgrade by merging upstream release tags into `develop`. Never ship two ElasticPress
  versions side by side, and never switch back to an older base.
- **No own fixes.** Only backport commits that exist in 10up/ElasticPress (`git cherry-pick -x <sha>`). A bug without
  an upstream fix gets reported upstream, not patched here.
- **Mark every VIP change** with a `// VIP:` comment (or `VIP:` inside a docblock): changed code, dropped upstream code,
  merge resolutions that keep VIP behaviour, and tests stubbed or adapted for VIP. Upstream code and backports need no
  marker. `git grep -n "VIP:"` is the list of VIP changes.
- **A sync changes nothing customers can see**, unless the change is listed and accepted in the PR. Mappings stay
  byte-identical, and no feature or indexable turns itself on.
- **Shims belong in mu-plugins**, not here: customer compatibility, feature switches, upgrade-routine control
  (`search/includes/classes/class-search.php` and friends).
- Work in dedicated git worktrees. Other sessions may be using a shared checkout, so never switch branches in one.
- Open PRs as drafts.

## VIP changes to keep

`git grep -n "VIP:" -- includes elasticpress.php tests` is the full list. The big ones:

- **Removed features**: Autosuggest, Documents and Instant Results (plus their registrations and the `thumbnail` field),
  the Status Report screen with its `StatusReport/` classes and failed-queries log (`QueryLogger`), and the Site Health
  info (`Screen/HealthInfo.php`, upstream 4.3.0). The PHP and tests go; the JS/CSS sources, `dist/` builds and
  `package.json` entries stay, so upstream build changes merge cleanly. Delete/modify conflicts stay
  deleted; new upstream files under those features get removed.
- **Per-site options**: `Utils\get_option()`, `update_option()` and `delete_option()` use the site's option, also in
  network mode (`EP_IS_NETWORK`). Upstream uses network options there.
- **Mappings** (`includes/mappings/`) are VIP's. For example, there is no `ep_stop` filter (added upstream in 4.3.0).
  On a conflict, keep the fork's files.
- The **User indexable** (network-wide users index) and its hooks.
- **Admin screens**: "Enterprise Search" naming, Sync and Status Report menu items removed, and only the `no_sync` admin
  notice.
- `SearchAlgorithm/Version_400.php` applies `ep_fuzziness_arg` instead of `ep_match_fuzziness`.
- `Utils\is_epio()` returns false; `EP_ES_VERSION_MAX` is `8.99`.
- `Elasticsearch::add_query_log()` keeps the backtrace that Search Dev Tools shows.
- Post query cross-site cache guard (`Indexable/Post/QueryIntegration.php`): disables `cache_results` when the
  queried indices include another site's.

Some fork commits are backports of upstream 5.x fixes (sync counting and empty-batch handling in `IndexHelper`,
Custom Results and pointer capabilities, health check AJAX checks, etc.). Once a merged tag contains the same fix,
take upstream's version.

## Syncing to a new upstream tag

### 0. Set up

- Remotes: one for 10up/ElasticPress (for its tags), one for this repo.
- Three worktrees:
  - **sync**: a branch off `develop`, where the merges happen.
  - **base**: detached at the same `develop` commit, to compare test results.
  - **target**: detached at the upstream tag, to tell environment test failures from fork ones.
- `composer install` with dev dependencies in each worktree (PHPUnit needs them). Strauss writes `vendor-prefixed/`.
  Docker can't follow symlinks out of the mounted folder, so copy `vendor/` and `vendor-prefixed/`.

### 1. Sort the fork

Diff the upstream tag the fork is based on against `develop`, and sort every hunk into:

- **(a)** backports of later upstream code;
- **(b)** VIP-only changes, which you keep;
- **(c)** fork backports that the tags you're merging already contain, where you take upstream.

Check that no code from the base tag is missing from the fork. List anything you knowingly don't carry in the first
merge commit's message.

### 2. Merge, one tag at a time

- Make one `--no-ff` merge commit per upstream tag, in order (e.g. `5.0.0`, `5.0.1`, …). Merge tags, not upstream
  `develop`.
- Conflict policy:
  - **Fork-deleted file that upstream modified**: keep it deleted.
  - **`includes/mappings/`**: keep the fork's (`git checkout HEAD -- includes/mappings`).
  - **A fork backport and upstream's version of the same code**: take upstream's.
  - **A VIP change in a region upstream rewrote**: re-apply the VIP change on upstream's code, with its `// VIP:`
    comment.
  - **Tooling** (`composer.*`, `package*.json`, `phpcs.xml`, `.github/`, PHPUnit config): keep the fork's, unless the
    merged code needs upstream's. Files upstream adds under `.github/` merge in without a conflict, so after the merges
    restore it with `git checkout <fork base> -- .github` and remove the files the fork doesn't have.
  - **Tests**: keep the fork's file, then port the missing upstream tests (see Tests).
  - **`dist/`**: take upstream's during the merges, then rebuild once at the end.
- Release tags sit on release commits, and those can track build output:
  - The 4.7.0 tag tracks `vendor/`, so it had to be untracked again afterwards.
  - 4.7.1+ tags track `vendor-prefixed/` and `dist/`. `.gitignore` ignores both, so use `git add -f` for them.
  - After the last tag, check `git ls-files` for anything that is in neither upstream nor the fork.
- Rebuild the JS bundles the fork changes (`npm ci && npm run build`) and commit only those `dist/` entries.
  - If webpack throws a ProgressPlugin schema error (webpackbar vs webpack versions), temporarily drop
    `WebpackBarPlugin` from the webpack config. Don't commit that change.
- **Recheck VIP code in files upstream restructured.** A clean merge can still break it. Example: 4.4.0 moved
  post-query site lists from `$scope` to `$site__in`/`$site__not_in`. The VIP cross-site cache guard kept reading
  `$scope` and silently stopped working.
- **Lint like CI.** Run `vendor/bin/phpcs . --ignore='tests/*' --runtime-set testVersion 7.4-`, then
  `vendor/bin/phpcs tests/. --runtime-set testVersion 8.2-`, then `npm run lint-js` and `npm run lint-style`. The
  fork's tooling is newer than upstream's, so merged code can fail. Exclude a rule in `phpcs.xml` rather than
  reformat a lot of upstream code. Whitespace fixes are fine where upstream later formats the line the same way.
- **Audit the merge for unmarked VIP changes.** For each hunk of `git diff <tag>`, flag lines that appear in neither the
  pre-sync fork file nor the tag. Those are new; each needs a `// VIP:` comment, or is a mistake.

### 3. Check behaviour (with mu-plugins)

Run the same corpus against the old pin and the new branch, each in its own PHP process, and diff the output:

- ES query JSON for `WP_Query`, plus term, user and comment queries. For `WP_Query`, cover search,
  tax/meta/date queries, orderby, `post_type => any` and facets on/off.
- The output of `prepare_document()` for fixture posts, terms and users.
- The generated mapping of each indexable.
- On multisite: which sites count as indexable, the index names, and the indices a cross-site query uses.

The 4.2.2 → 4.7.2 sync used a throwaway PHPUnit test in mu-plugins (`@group ep-sync-diff`) that wrote one JSON file
per ElasticPress version. Give every difference a verdict: **accept** (list it in the PR) or **neutralise** (shim in
mu-plugins).

Also check:

- **Upgrade routines.** `Upgrades` hooks each `upgrade_x_y_z` routine on `init`, so it runs on every site's first
  request after a deploy (4.7.0's loops over every site in a network). mu-plugins removes them in
  `Search::remove_ep_upgrade_routines()`. For each new routine, decide whether VIP needs it and how it should run.
- **New features and indexables.** Features auto-activate on upgrade. A new registration must not turn anything on.
- **Capabilities.** 4.5.0 defaults to `manage_elasticpress`. mu-plugins keeps `manage_options` / `manage_network`
  through `ep_capability` and `ep_network_capability`.
- **Hooks and API.** List the `ep_*` hooks and public functions and classes that were removed, renamed or deprecated, or
  whose arguments changed, between the tags. Check them against mu-plugins `search/includes` and customer code (VIP's
  internal code search). Then shim, or plan customer outreach.
  - A class that became abstract, or moved, is a fatal error for customers who instantiate it (e.g.
    `Feature\Facets\Renderer`, abstract since 4.7.0, and `Feature\Facets\Widget`, moved in 4.3.0).
- **APIs mu-plugins calls directly**:
  - `Indexables::get()` also returns inactive indexables since 4.5.0. mu-plugins uses
    `Search::get_active_indexable()`.
  - Renamed CLI methods: the deprecated aliases print warnings.
  - `get_index_settings()` caches for 24 h since 4.7.0.

## Tests

Run the fork suite single-site and multisite in VIP's `wp-test-runner` image, against an Elasticsearch container:

```bash
docker network create ep-test
docker run -d --name ep-test-db --network ep-test -e MYSQL_ROOT_PASSWORD=wordpress -e MYSQL_USER=wordpress \
  -e MYSQL_PASSWORD=wordpress -e MYSQL_DATABASE=wordpress_test mysql:8
# wait until `docker exec ep-test-db mysqladmin ping -uwordpress -pwordpress` answers, then:
docker run --rm --network ep-test --add-host=host.docker.internal:host-gateway \
  -e WP_VERSION=latest -e WP_MULTISITE=0 -e MYSQL_USER=wordpress -e MYSQL_PASSWORD=wordpress \
  -e MYSQL_DB=wordpress_test -e MYSQL_HOST=ep-test-db -e APP_HOME=/home/debian/project \
  -e EP_HOST=http://host.docker.internal:<es-port> -v "$PWD":/home/debian/project -w /home/debian/project \
  ghcr.io/automattic/vip-container-images/wp-test-runner:latest -c single-site.xml.dist
```

- For multisite, use `-e WP_MULTISITE=1` and drop `-c single-site.xml.dist`. Extra arguments go to PHPUnit, e.g.
  `--filter`.
- Run one suite at a time per Elasticsearch: parallel runs corrupt each other's indices. Before you start, check
  `docker ps` for another `wp-test-runner` container.
- Compare failures with the **base** worktree: some query tests fail at random on base too. Then run the remaining
  failures on the **target** worktree. A test that fails there too is an environment failure.
- Before opening the PR, run the whole suite without `--filter`, single-site and multisite: CI runs it that way.
- A test that fails because of the environment (WordPress, WooCommerce or Elasticsearch versions) usually has an
  upstream fix in a later test change: backport it with `cherry-pick -x` rather than excluding the test. Examples:
  the `wc_orders` bootstrap filter (WooCommerce's HPOS sync query breaks on temporary tables) and `product_brand` in
  `TestFacet::testGetAllowedQueryArgs` (WooCommerce 9.6).
- **A failing test can poison every later test.** Some tests restore state only after their assertions (the HealthCheck
  tests refetch the cached ES version). If one fails, the rest of the run sees a broken ES, so fix the first failure
  first.
- Conventions:
  - A test of a removed feature keeps its method with the body `// VIP: Remove test`. That way a later upstream change
    to it still shows up as a conflict.
  - A test of VIP-changed behaviour gets adapted, with a `// VIP:` comment. Examples: per-site options via
    `pre_option_*` or `Utils\*_option()`, `ep_fuzziness_arg`, the Site Health nonce.
  - Upstream tests of behaviour VIP turns off (e.g. exclude-from-search) aren't ported.
  - The multisite bootstrap gives the sites that tests create the ES host, because options are per site. In
    production, mu-plugins defines `EP_HOST`.
- Port upstream tests missing from test files the fork kept: add each missing method from the tag, with the helpers and
  data providers it uses. Compare method names case-insensitively: PHP does.
- Then run the mu-plugins Search suite with the submodule at the new commit, single-site and multisite
  (`bin/test.sh --filter 'Automattic\\VIP\\Search'`, plus `--multisite 1`).

## Ship

1. Open a draft fork PR with the merges. List the customer-visible changes, and the upstream code not carried.
2. Open a mu-plugins PR that bumps the pin and adds the shims.
3. Roll out: test apps → develop → staging → production.

## Sync history

- 2026-12: 4.2.2 → 4.7.2 (branch `sync/upstream-4.7.2`).
  Open upstream bug found then: since 4.4.0, `site__in` / `site__not_in` / `sites` skip the non-network (`EP_IS_NETWORK`)
  check in the Post, Comment and Term `QueryIntegration`, and `'sites' => 'all'` queries a `-all` alias that only
  network mode creates. Fix upstream, then backport; recheck at each sync until it lands.
- Planned next steps: 5.0.x, then 5.3.7, with the same process each time.
