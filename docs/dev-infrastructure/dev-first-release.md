# DEV-first release procedure

1. Finish and test changes on VDS DEV; preserve local changes and backups.
2. Before pushing DEV, set ENABLE_DEV_DEPLOY=false in repository Actions variables; check other push-triggered workflows and active runs.
3. Commit reviewed source changes only, push dev, and wait for CI. Verify the deployed checkout and remote SHA. Restore the previous DEV variable only after the run finishes.
4. Merge the verified release into main with ENABLE_PROD_DEPLOY=false. Wait for checks. Do not copy DEV environment or database into production.
5. After explicit release approval, manually run Deploy to production on main. Existing deployment steps, migrations, checks and production concurrency remain unchanged.
6. Verify deployed SHA and smoke checks. Keep ENABLE_PROD_DEPLOY=false for controlled releases; true opts back into automatic production deployment.

The production gate must be present in the workflow revision on main before relying on the variable. Existing running workflows are not cancelled by changing variables.

## Agreed CI policy (2026-12-18)

- DEV-first synchronization commits use the explicit `[dev-sync]` marker. Only push events on `refs/heads/dev` may select the lightweight CI path.
- Lightweight CI: syntax/configuration checks, secret detection, dependency consistency and basic migration validation. Do not repeat full test suites or Vite builds already completed on DEV.
- PRs and main releases retain full CI regardless of the marker. Manual production deployment retains existing release checks.
- Do not use `[skip ci]` or globally disable CI. The lightweight path must not deploy DEV, even if ENABLE_DEV_DEPLOY is true.
- Keep both automatic deployment variables false by default under the controlled release procedure; manual deployment remains available.
- Implementation pending: audit existing ci.yml gates, other push workflows and required checks; implement and test the lightweight path before relying on the marker.
