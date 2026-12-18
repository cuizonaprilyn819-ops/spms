# Respondent system testing

Run `php artisan spms:create-respondent-testing` once on the local testing installation. The command adds a new January–June 2027 period, nine synthetic accounts, six sample offices and three Campus OPCR draft targets. Use `--year=YYYY` for an unused first semester. Existing periods and accounts are preserved. The command refuses duplicate sample identifiers and runs database writes in one transaction.

The login handout is `tmp/respondent-testing-accounts.json`, excluded from Git. It contains a separate generated password for every account. Share each respondent's assigned login privately. Sample emails end with `@respondents.spms.test` and cannot receive password reset email. Keep the handout secure.

The sample Campus Office contains a Division Office, which contains Unit, HR, Planning and Support offices. The Campus Director heads the campus, Division Head heads the division, Unit Head heads the unit, HR Head heads HR, Planning Officer heads Planning and Supervisor heads Support. HRM Office II belongs to HR. HR is the legacy name for HR Head, so the sample setup creates one HR Head account. Employee belongs to Unit. Administrator belongs to Campus. The Planning Officer has a grant for the sample campus.

The sample campus reviewer is the Planning Officer. The division reviewer is the Campus Director. Unit reviewers are the Division Head. These are synthetic testing relationships, verified during setup. Planning is enabled only for the newly created sample period.

## Test sequence

Use separate browser profiles or sign out between accounts. Select the sample January–June 2027 period in each relevant page. Record the respondent's role, action, expected result, actual result and any issue.

1. Sign in as Campus Director and open Commitment Planning. Open the sample Campus OPCR draft. Review the three targets, then submit the commitments.
2. Sign in as Planning Officer and review the Campus OPCR. Exercise return and resubmission if desired. For approval, enter clearly labeled simulated PMT and university reviewer details and upload a clearly labeled test approval document. Participants must supply this testing evidence. Setup leaves the approval fields empty.
3. Sign in as Division Head. Create a DPCR under the sample Campus OPCR, fetch the three eligible parent targets and allocate 4 sessions, 12 requests and 2 reports to the division. Submit. Sign in as Campus Director to review and approve the DPCR.
4. As Division Head, confirm the Unit Office's relevance to the division targets. Use manual quantities for this scenario. As Unit Head, create a UPCR under the DPCR and fetch all three targets with the same quantities. Submit. As Division Head, review and approve the UPCR.
5. As Unit Head, confirm Employee's relevance to the three UPCR targets. As Employee, create an IPCR under the UPCR, fetch the targets with the same quantities, record agreement and submit. As Division Head, review the IPCR using the unit's configured planning reviewer. Commitment approval creates the normal assigned-target projections.
6. As Employee, open assigned targets and upload clearly labeled sample MOV files. Include dates, activity references and quantities matching the selected target. Try a partial accomplishment first, then additional evidence. Exercise the normal MOV processing and report submission screens, including missing-file validation.
7. As the assigned reviewer, inspect the submitted MOV and performance report. Exercise return for correction, employee resubmission and approval through the review controls available to that role. Planning approval and performance review are separate steps.
8. In Commitment Planning, submit a uniquely referenced output with evidence for the IPCR target. Have the authorized reviewer validate it. Refresh the parent UPCR, DPCR and Campus OPCR monitoring views and confirm the validated quantity rolls up once. Repeat with another reference to test partial progress. Pending outputs should remain distinguishable from validated progress.
9. Check dashboards, notifications, target progress and reports using Planning Officer, Campus Director, Administrator, HR Head and HRM Office II. Check that each role sees its permitted actions. HRM Office II has its existing monitoring/review access, without an invented approval permission.
10. Exercise the Support UPCR with Supervisor and the HR UPCR with HR Head after the Division Head confirms relevance. Divide quantities among units so the total approved shares stay within the DPCR. To allocate all quantities to Unit as in the primary scenario, complete that scenario before trying another allocation scenario through the normal amendment workflow.

For a simple rollup check, validate one training-session output against the four-session IPCR commitment. Each ancestor should show one validated session toward four. This check uses the planning output validation flow. Check MOV/report review separately through the existing evidence screens.

AI questionnaires and file analysis depend on the configured AI service and the MOV worker. Start the existing local server/worker with `scripts/serve-local.ps1` when needed. Allow actual processing to finish before assessing the result. Monitoring refresh behavior follows the existing application implementation.

The setup creates no submitted MOV, validated accomplishment, rating or approval. Respondents create these during the test. The new open period can appear in shared period selectors, so participants should deliberately select their testing period.
