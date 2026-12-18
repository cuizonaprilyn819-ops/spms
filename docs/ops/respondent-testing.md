# Respondent system testing

The six respondent roles are HR, Campus Director, Employee, Planning Officer, Unit Head and Division Head. Administrator access is used to configure the system before testing.

Run `php artisan spms:create-respondent-testing --administrator=EXISTING_ADMIN_EMAIL` once on a local or testing installation. The command creates an unused January–June 2027 period, six respondent accounts, five verified sample offices and three draft Campus OPCR targets. Use `--year=YYYY` for another unused first semester. It refuses duplicate sample identifiers and preserves existing records.

The private login handout is `tmp/respondent-testing-accounts.json`, excluded from Git. Each generated password uses lowercase letters and digits. The existing local sample accounts have the easy password requested by the operator, recorded in that handout. Credentials created in the local project database require separate provisioning in the Railway survey database before they work on the online site.

The sample Campus Office contains the Division Office. The division contains Unit, HR and Planning offices. Campus Director, Division Head, Unit Head, HR and Planning Officer head their respective offices. Employee belongs to Unit. The Planning Officer has a grant for the sample campus.

The Campus OPCR reviewer is Planning Officer. The Division reviewer is Campus Director. The Unit, HR and Planning reviewers are Division Head. These are synthetic testing relationships. Setup verifies each hierarchy, head, separate reviewer and mandate before enabling planning for the new period.

## Testing sequence

Sign out between accounts or use separate browser profiles. Select January–June 2027 on relevant pages.

1. Campus Director opens the sample Campus OPCR in Commitment Planning, checks the three targets and selects **Submit commitments for review**.
2. Planning Officer reviews the OPCR. Test return and resubmission if desired. For approval, enter clearly labeled simulated PMT and university review details and attach a test approval PDF or image. Select **Approve commitments**.
3. Division Head creates a DPCR under the approved OPCR and adds its three linked targets with quantities 4 sessions, 12 requests and 2 reports. Submit it. Campus Director reviews and approves it.
4. Division Head confirms Unit Office relevance for each DPCR target. Unit Head creates a UPCR under the DPCR, adds the three linked targets with the same quantities and submits it. Division Head reviews and approves it.
5. Unit Head confirms Employee relevance for each UPCR target. Employee creates an IPCR under that UPCR, adds the three targets, records agreement and submits it. Division Head reviews and approves it as the unit's assigned commitment reviewer.
6. Employee opens **Record supporting output** on an approved IPCR target. Select **New output only**, enter a unique reference such as `TEST-SESSION-001`, quantity 1 and details, then attach a clearly labeled sample JPEG, PNG or WebP. Select **Submit reported output**.
7. Division Head opens the IPCR, checks **Supporting evidence** and selects **Validate this output**. Pending and validated outputs should have distinct status labels.
8. Refresh the IPCR, UPCR, DPCR and Campus OPCR. The training target should show one validated session toward four at each level, counting the output once. Submit and validate another distinct one-session output to check progress reaches two toward four. Automatic browser refresh has not been verified.
9. Complete the sample evidence for the three targets. Employee selects **Submit for review** under **Final performance review**. Division Head reviews the evidence, records target ratings and performs final approval. Exercise return, correction and resubmission before final approval when testing those actions.
10. HR, Campus Director and Planning Officer check their available dashboards, reports and monitoring views. Record role, action, expected result, actual result and any error for each respondent.

The planning-period MOV flow uses **Record supporting output**. AI analysis depends on the configured service and worker. Allow processing to finish and resolve any evidence feedback before final submission. Planning approval, evidence validation and final performance approval are separate actions.

Setup creates draft targets. Respondents supply simulated approval evidence, reported outputs, MOV and ratings during testing. The new open period appears in shared period selectors, so participants should deliberately select their testing period.
