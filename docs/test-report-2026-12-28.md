# Detailed test, 28 December 2026

Tested on a separate copy: Apache 2.4.67 with PHP-FPM, its own MariaDB, storage and keys, and the least-privilege database
account. The project's own database and files were not used. Code: branch `fix-test-report-bugs`, not committed yet.

## Bugs found and fixed

| # | Bug | Severity | Fix |
|---|---|---|---|
| 1 | Two folders moved into each other at the same moment made a loop; both disappeared from the tree (5 of 6 tries) | High | One change of the folder tree at a time (`dms_tree_lock`) |
| 2 | Many uploads into one department at the same moment: 10 of 12 failed with a server error | High | The department's row is locked before the file is stored |
| 3 | On Apache, a stored file damaged near its end was downloaded short and looked complete | High | Apache keeps the file's length (`.htaccess`), so the browser reports a failed download |
| 4 | Several people setting up 2FA together got no backup codes, without any message (7 of 8) | High | New way of saving the codes, with a retry |
| 5 | While a large download or ZIP ran, the same person's other tabs waited | Medium | The session is released before the work starts |
| 6 | Members added at the same moment: 6 of 40 failed | Medium | One role change at a time |
| 7 | Create and Edit user accepted script, line breaks or a list as a name or employee ID | Medium | Shared rules in `partials/account_rules.php` |
| 8 | The limits on downloads, page views, open uploads and feedback messages could be passed by a burst | Medium | Counted again under a lock |
| 9 | Apache with PHP-FPM: a missing page showed a bare "File not found."; `/db.php/x` got past the hide rule | Low | `.htaccess`, and the Nginx rules in the deployment guide |
| 10 | An admin who opened the user dashboard was sent to sign in | Low | Goes to the admin dashboard |
| 11 | A CSV with old Mac line ends was refused; the calendar file had no full security headers; a description kept text-direction characters | Low | Fixed |

New tests: `dms/tests/run.php` test 52, and more checks in `dms/tests/regress_portal.php`. Test 52 and the new checks for
names, employee IDs and backup codes were also run on the old code, where they fail.

## The 17 blocked tests

All 17 were run and pass after the fixes, with these limits:

- C-11 (virus scan) used a stand-in scanner that knows only the EICAR test file, not a real ClamAV.
- D-17 (phone scan) used page photos in Chrome at phone size (375 px), not a real phone camera.
- D-10 checks that the preview opens with the right page number and word; how the PDF viewer then shows it was not checked.
- D-19: the 61st search in a minute is refused; "works again the next minute" was not checked.

## What else was tested

- Every page as visitor, user and admin, and with broken parameters: no server error, no PHP message.
- 30 pages in Chrome, English and Hindi, 375 and 1280 px: no sideways scroll, no unlabelled field, no script error.
- Sign-in: lockout, replayed codes, idle sign-out, sessions ended on deactivation.
- 500 people imported from one CSV, confirmed three times at once: 500 accounts, no copies.
- 55 DMS actions on another department's files: nothing leaked. The audit log chain stayed unbroken.

## Suites on the final code

| Suite | Result |
|---|---|
| `run.php` | 52 / 52, 1,141 checks |
| `regress_portal.php` | all pass |
| `regress_api.php` | 106 / 106 |
| `regress_bulk.php` | 190 / 190 |
| `regress_repo.php` | all pass |
| `regress_ooxml.php` | 69 / 69 |

## Not tested

- Preview of Office files (LibreOffice is not installed here), a real ClamAV, Nginx, Firefox, Edge and a real phone.
- Long load with hundreds of people at once.
