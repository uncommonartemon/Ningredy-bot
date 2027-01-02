---
paths:
  - "tests/**"
---

# Tests

- Run the whole suite (`php artisan test`) before pushing. A filtered run misses older tests that expect the previous behaviour, and CI then goes red on the pull request. Fix such a test on the lowest branch of a stack and merge upward.
- A test's name reads as a sentence about behaviour. Its comments say why the behaviour exists, in neutral words.
- `TestCase` forbids stray HTTP requests, so no test can make a paid call. Models are faked; that proves wiring, not understanding (see `real-model-check`).
- One container serves a whole test. After `actingAs()` for another guard, call `forgetScopedInstances()` and fetch the user again; scoped services and loaded relations otherwise carry over between requests.
- A model object returned by `create()` keeps what it knew. Refresh it after something else changed its row, or assert on `fresh()`.
- Filament pages are tested through `Livewire::test()` on the page class. Repeater rows get keys of their own: find a row by the record it carries.
- A `Select` only accepts a value from its options: put the value in the list first.
- The real-curl tests in `SafeProductHttpTest` can time out on a machine that is busy with a running bot. Rerun them alone before treating that as a regression.
- `RepositoryHygieneTest` guards the public repository: no quoted correspondence, no machine paths, keys or chat ids, and well-formed skills.
- GitHub runs the PHP suite and the Node tests on Linux and on Windows for every pull request and every push to main (decision of 2027-01-02). The updaters are tested on their own system only, so the run on the other system is the one that tries the updater of the system the author does not have.
- A Node test that needs a browser says so itself: `browserTest()` of `tests/Node/browser.mjs` hands it one, `browserProgramTest()` is for a script that opens its own, in a file with no other kind of test. GitHub's jobs have no browser (`NINGREDY_TESTS_WITHOUT_BROWSER=1`): these tests are skipped there by name and counted at the end of the run, and run with `npm test` on a developer's machine. `browser-way.test.mjs` refuses any other way to a browser.
- A Node test runs on a stranger's machine too: make what it needs in a folder of its own, wait for an event and not for a time, and print no path, key or address of the machine.
- `advisories.yml` asks both lock files for known holes on every pull request and once a week on main (decision of 2026-12-30). When it goes red, update the named package inside its major version; `KnownAdvisoriesTest` keeps the question asked. An advisory that must wait goes into `config.audit.ignore` of `composer.json` with `apply: block` and its reason, and stays in the report.
