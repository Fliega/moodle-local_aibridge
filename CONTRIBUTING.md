# Contributing

Bug reports, proposals and pull requests are welcome. Everyone taking part follows the
[code of conduct](CODE_OF_CONDUCT.md).

## Reporting problems and proposing changes

Use the [issue forms](https://github.com/Fliega/moodle-local_aibridge/issues/new/choose). For larger changes, open an issue before writing code, so the approach can be
agreed first. Security problems are reported privately, see [SECURITY.md](SECURITY.md).

## Pull requests

1. Fork the repository and create a branch from `main`, named `fix/<topic>` or `feature/<topic>`.
2. Limit the change to one topic.
3. Follow the [Moodle coding style](https://moodledev.io/general/development/policies/codingstyle). Add language strings to
   `lang/en/local_aibridge.php`, in alphabetical order.
4. Add or update PHPUnit or Behat tests for the changed behaviour.
5. After changes in `amd/src`, rebuild `amd/build` from the Moodle root with
   `npx grunt amd --root=local/aibridge`.
6. Update `CHANGELOG.md`, and `UPGRADING.md` for changes to an API or the database.
7. Open a pull request against `main`. Describe what it changes and how it was tested.

Continuous integration runs [moodle-plugin-ci](https://moodlehq.github.io/moodle-plugin-ci/) on every pull request. All
required checks have to pass before a change is merged. The maintainer merges pull requests as squash commits.

## Running the tests

The JavaScript tests need Node.js 22.15 or later and nothing else. They run in the folder of the plugin:

```bash
node --test 'tests/js/*.test.mjs'
```

The others run from the Moodle root, after setting up
[PHPUnit](https://moodledev.io/general/development/tools/phpunit) and [Behat](https://moodledev.io/general/development/tools/behat):

```bash
vendor/bin/phpunit --testsuite local_aibridge_testsuite
php admin/tool/behat/cli/run.php --tags=@local_aibridge
```

The [test plan](docs/TEST_PLAN.md) has the manual cases and a script for the test data.

## License

Contributions are accepted under the GNU General Public License v3 or later, the license of this project.
