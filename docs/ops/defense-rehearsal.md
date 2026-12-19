# Hinunangan SPMS demo and release checks

## Rehearse the workflow

Use a separate rehearsal database with synthetic users and files. Keep copies of the expected draft and final reports available in case the network fails. Use separate browser profiles for the presenter and reviewer.

1. **Administrator** — Check the open period, planning access, campus, parent office, designated heads, reviewers and duties. Follow the verified campus → division → unit chain. A person reporting directly to a division can have an IPCR under that division.
2. **Planning Officer** — Open Commitment Planning, upload the plan and run the analysis. Review the goal, indicator, measure, weight and deadline. Correct the suggested office or individual. For dual appointments, choose the entry for the intended office. Counts must add up to the total. Each recipient of a rate must meet the stated percentage. Check the review box and choose **Assign and next target**. Finish the assignments before asking people to accept.
3. **Recipient** — Open the notification and check the period, role and office. Switch offices in the account menu when necessary. The employee accepts the IPCR, the Unit Head accepts the UPCR, the Division Head accepts the DPCR and the Campus Director accepts the OPCR. A head with personal work accepts the separate IPCR too.
4. **Draft** — Review the list, check the agreement and select **Accept assigned targets**. Open **Generate … draft**. Demonstrate that commitments can be printed before uploading evidence. A draft does not certify completion or imply a score.
5. **Accomplishment** — On the responsible target, record the actual cumulative quantity and upload the supporting MOV. Select up to 11 JPEG, PNG or WebP images per accomplishment, with a maximum of 10 MB each and 32 MB combined. For example, if two sessions were assigned and three were conducted, supply evidence for all three. Check the analysis and correct the claim or supplement the evidence if needed. Avoid repeating the same output at each parent level.
6. **Reviewer** — Check the submission against the files, validate the work, and record quality, efficiency and timeliness ratings. Use the assigned reviewer account. The author cannot approve their own performance. If corrections are needed, return the report with a reason.
7. **Final reports** — Submit for performance review when the evidence is ready. Final approval is separate from target acceptance. Open the approved report and download it from My Reports. Compare the approved IPCR with its draft. Show the parent plan totals and the relevant notifications.
8. **HR** — Select the same evaluation period in Ratings. Verify the overall IPCR separately from individual target scores. Pending does not mean zero. Check approval, rating coverage and the selected period before diagnosing a missing score.

## Check page speed on the temporary host

Use a separate test database with synthetic personnel, documents and MOV. Run
`php scripts/warm-views.php` in the release directory after installing dependencies,
building assets and configuring writable storage. This compiles Blade templates
without rendering anyone's pages. Enable PHP OPcache on the web runtime if available.

Check the first visit and three repeat visits to the employee IPCR and each role's
dashboard using the browser Network panel. Record server waiting time separately
from visual loading time. If the deployed app has a long wait on every click,
check the connection time between the app and PostgreSQL and keep them in the
same region when possible. Keep authenticated pages private and uncached.

## Before a public release

- Verify the release commit and restore a database and private-storage backup on staging. Install locked dependencies with a maintained Composer and PHP 8.4 with PostgreSQL, GD, XML, mbstring and ZIP. Run the package audits, build frontend assets and test the exact release on staging.
- Set the web root to `public/`. Configure HTTPS, a persistent secret application key, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, a trusted application URL and restricted database credentials. Keep environment files, backups and sensitive MOV outside public access. Disable demo access and rotate any previously shared sample credentials.
- Inspect pending migrations on staging before applying them to a backed-up deployment. Never reset or seed the institutional database. Keep the prior release and a tested recovery procedure available.
- Configure the scheduler, default queue and supervised workers. Check [MOV processing](mov-processing.md) and [target assistance](target-assistance.md). Verify the OCR tools and permission to send uploaded content to the configured AI provider. Rehearse an upload with non-sensitive files and verify actual queue completion.
- Verify sign-in, sign-out, expired sessions, isolated offices, notification links, draft downloads, final approval, HR visibility and backups on the intended host. Check an unrelated account cannot open another person's restricted records. If any gate fails, keep public access disabled.
- See the [Laravel deployment guide](https://laravel.com/docs/12.x/deployment) and [OWASP authorization guidance](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html).
