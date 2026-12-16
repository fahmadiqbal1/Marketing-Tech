# Deploy safety (v2, 2026-12-17)

Pull-based pipeline, unchanged in shape: push to `main` -> Tests -> `release` branch -> the VPS polls `release` every 2 minutes.
What v2 adds on the server (these files are MIRRORS of what is installed there; copy changes to the server):

| File | Installed at | Purpose |
|---|---|---|
| `deploy.sh` | `/home/marketing.avivahealthcare.org/deploy.sh` (user marke8170) | lock, state + history, conditional pre-migration dump, health check, automatic code rollback, `--rollback`, `--status`, `--deploy-now` |
| `marketing-autodeploy.sh` | `/usr/local/bin/marketing-autodeploy.sh` | timer entry point; just logs and calls `deploy.sh` |
| `marketing-predeploy-dump` | `/usr/local/sbin/marketing-predeploy-dump` (root) | verified Postgres dump, run via one sudoers rule for the site user |

Rules: one deploy at a time; the previous commit is recorded first; a dump is taken before any migration and no dump means no
migration; after the switch `/health` and `/version.txt` must match or the previous code is restored automatically. If a
migration already ran, nothing is restored automatically (the database is never restored automatically) and the dump path is
logged. A failed or rolled-back release is put on hold so the 2-minute poll does not retry it; a newer release lifts the hold.

After a deploy that failed once migrations had run: `previous.sha` is advanced to the release that was running before it, so
`--rollback` targets that release (it still refuses while migrations were added since, unless `--allow-schema-ahead`), and
`--deploy-now` finishes the deploy (caches, workers, health) instead of exiting because the code is already switched. An
unreadable `migrate:status` is treated as a failure, never as "nothing pending". A manual `--rollback` that failed part-way is
finished by running `--rollback` again (its source and target are recorded in `rollback.pending`, and the release being left is put on hold before any code moves, so the poll cannot
redeploy it). A deploy killed mid-way is finished by `--deploy-now`. The deploy stops before
changing anything if the live config (the environment file, OAuth keys) cannot be preserved, and if the migration marker cannot
be written it does not migrate. The dump helper removes a partial file on any
failure and verifies the whole archive, not just its table of contents.

What an operator will see:

- If the live config cannot be preserved, the working tree is untouched, but the run has already gone through the failure
  path: the release is put on hold (the poll will not retry it), the state is `failed`, and the log may also say
  `RESTORE FAILED` because the automatic restore needs the same copy. Fix the cause, then use `--deploy-now`.
- Config files are replaced atomically (temp file, then rename), so a killed run never leaves a truncated env file or key.
- If a deploy is killed part-way and a NEWER release arrives before anyone runs `--deploy-now`, the newer deploy treats the
  schema as unknown: should it fail, it is held for manual action and the interrupted release's code is not put back.
  This is recorded in `deploy-state/schema-unknown`, which survives further failed releases and is cleared only by a
  successful deploy, or by deleting the file yourself once you have checked the database. If that record cannot be written
  the deploy changes nothing and stays in state `deploying`, so the condition is detected again on the next run.
