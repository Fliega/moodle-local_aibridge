# Upgrading

Notes for administrators and developers who move between versions of AIBridge.

## General procedure

1. Read the entries in [CHANGELOG.md](CHANGELOG.md) between the installed and the new version.
2. Back up the database and the Moodle data directory.
3. Replace the plugin folder with the new version. Do not copy it over the old folder, because removed files would stay.
4. Run *Site administration > Notifications*, or `php admin/cli/upgrade.php`.

Changes that need action, and changes to an API or the database, are listed here by version from now on. Earlier ones are
described in the changelog.

## 1.0.3

- With every backend except the mock, people are asked to accept the AI usage policy of Moodle before their next AI request.
  They need the capability `moodle/ai:acceptpolicy`, which authenticated users have by default. The text of the policy is
  the string `userpolicy` of the component `core_ai` and can be adapted in the language customisation.
- `router::run()` and `jobs::queue()` throw a `moodle_exception` with the code `errorpolicy` when the acceptance is missing.
