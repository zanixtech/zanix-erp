# Releases and updates

For the Zanix team (spec §4.8, §8.5).

## How a release reaches customers

1. **Make a GitHub release** (for example tag `v1.4.0`) with notes written for the people who use Zanix.
2. GitHub runs all the tests. If any fail, nothing ships.
3. It deploys to **staging**, where the sample customers move to the new version at once.
4. It deploys to **production** next to the current version. No customer moves yet. The "production" environment on GitHub can ask for an approval first.
5. The release appears in **Owner → Releases**, not published. Open it to edit the notes, and to mark it **mandatory** with a **deadline** if needed. Then press **Publish**.

After that, each customer's administrators see a popup with the notes after their next page load. They can press **Update now** or **Later**; "Later" asks again at the next sign-in. A mandatory update shows its deadline. Customers who haven't updated by then are updated automatically, one at a time, within the hour.

**Unpublish** stops offering a release. Customers who already moved stay on it.

## What an update does

For one customer only; the others are not affected.

1. A **full backup** of that customer (in **Owner → Backups** as "Before an update", kept 90 days).
2. The customer is **paused**: everyone in that company sees "Zanix is being updated" for a minute or two, and the page reopens by itself.
3. Its database is **migrated** with the new version's code.
4. A **health check** runs: the database answers, and the sign-in page loads.
5. If anything fails, the backup is **put back** and the customer stays on the old version. Their administrators are told that nothing changed, and you get a notification (the bell) with a reference code to find in the log. If even the restore fails, the customer stays paused and the notification says so: restore it by hand from the backup.

**Customers** shows each customer's version and, under it, how many published updates they haven't taken yet (for example *2 updates waiting (to 1.0.2)*) or *Up to date*. The **Not up to date** filter lists only the customers who are behind. **Update now** in a customer's menu moves them at once, with the same steps.

## On the server

- Every deploy has its own folder in `releases/`, and `current` points to the newest. Customers on an older version are listed in `shared/tenant-versions.json`, and `public/index.php` sends their requests to their release's code. A deploy never removes a folder a customer still uses.
- An older release still in use runs its own scheduled tasks and queued jobs (started every minute by the current release). Central tasks, such as billing and mandatory updates, run only in the current release.
- `deploy/deploy.sh <site> <ref>`: a tag like `v1.4.0` is the version; a branch gets `VERSION+commit` (for example `0.1.0+1d56b9c`). `ZANIX_UPDATE_ALL=1` moves every customer at once (staging). Deploying the same commit again gives the same version: its customers simply move to the new folder (same code).
- A deploy ends by refreshing the site's own PHP (other websites are not touched), at a moment when no page is being answered. PHP left running through many releases had become half as fast. The first page after it takes about 3 seconds.
- Migrations must stay additive (expand, then contract in a later release), because older releases keep running against the same central database.

## Setting up the GitHub pipeline (once)

In the repository settings, add the secrets `DEPLOY_SSH_KEY` (a private key the server accepts) and `DEPLOY_SSH_TARGET` (`user@host`). Then add the variables `STAGING_ROOT` and `STAGING_USER`, and, when production is ready, `PRODUCTION_ROOT` and `PRODUCTION_USER`. Until these exist, the release workflow only runs the tests.
