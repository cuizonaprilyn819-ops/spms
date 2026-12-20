# AI wording and conflict review

Editable target and report forms offer **Rephrase with AI**. Compare the original
and suggested wording, inspect protected details, then choose **Use suggestion**.
This changes the form only. Save normally. Changing the text or structured inputs
after applying a preview treats it as a manual edit; stale saved previews are rejected.
Historical source transcriptions cannot be paraphrased. Their correction requests
and administrative notes can use the wording helper.

Administrators, Planning Officers, Campus Directors, Division Heads, Unit Heads
and legacy Supervisors can open **Target conflicts**. HR and HR Head see this menu
when designated to review an active office or an open-period plan. Employees and
other affected personnel can follow a notification to an authorized record.
The menu does not grant approval rights or access to other offices' records.

**Assign and next target** checks each recipient's share, the office hierarchy,
deadlines and linked commitments before saving. Correct the highlighted issue
on the same target. Counts must add up and each recipient keeps the full rate.
These checks apply to assigned quantities. Actual accomplishments can exceed them.
After saving, SPMS queues one AI review of the OPCR and its linked targets.
The status and visible recommendations appear on the document page without
reloading the next form. Findings are advisory. A failed check leaves the saved
assignment intact. Open **View check** to retry or review the findings.

Draft scans are private. Submission/resubmission and legacy assignment confirmation
publish checks and notify responsible preparers and configured reviewers in the app.
AI suspicions are labeled as unconfirmed. Similar wording in a linked cascade is
expected. A completed check is not a guarantee that every conflict has been found.

Independent assigned reviewers record a correction request, an addressed response,
or dismissal with a reason. Verified numerical and authorization violations cannot
be dismissed. New source changes make earlier results outdated. Approved records
are preserved; corrections still use existing amendments and return workflows.
If AI fails, record a manual conflict review and address any rule findings before
approval. No email delivery is enabled by this feature.

## Background processing

Apply additive migrations normally after backing up the database and private storage.
The feature uses existing AI configuration and can be disabled with
`SPMS_TARGET_ASSISTANCE_ENABLED=false` during maintenance. Do not disable it merely
to bypass an unresolved review.

Run a dedicated worker alongside the web application:

```powershell
php artisan queue:work target-assistance --queue=target-assistance --sleep=2 --tries=2 --timeout=240
```

On this local workstation, add `-d extension=pdo_pgsql` before `artisan` if PHP's
PostgreSQL extension is not enabled globally. The dedicated connection has a
300-second retry interval. It does not process existing mail/reminder queues.
Use **Retry conflict check** for failed/outdated checks. A pending check older than
10 minutes expires on retry, so a stopped worker cannot leave approval blocked
indefinitely; an independent reviewer can then record a manual review.
Restart this worker after
deploying code. Monitor failed jobs and the application log; do not log API keys or
export assistance snapshots to Git.

## Validation boundaries

The focused assistance suite explicitly enables the new review gate. Legacy tests
retain their original scope with the feature disabled through phpunit.xml. Run both
the full suite and focused assistance tests against disposable PostgreSQL, not an
institutional database. Browser QA must use isolated data and label stubbed AI
results separately from actual provider availability.

## Editable document-to-OPCR review

For planning-enabled periods, upload and analyze a source document, then open an extracted target against an editable root OPCR. The review prefills extracted target values, standards from the source indicator, supported department branches and participating campuses. Supported direct department quantity suggestions are editable; lower-office suggestions map to a verified department branch without inventing its quantity. Combined quantity meaning remains visible for review.

Review and edit the fields, check the confirmation box, and choose **Confirm and add to OPCR draft**. The operation saves and confirms atomically, records relevance for the selected immediate branches, and leaves commitment approval separate. **Save private draft and review total** remains available. Confirmed combined department quantities prefill the department draft's linked-target quantity; they are suggestions, not reserved shares. Approval still checks availability and capacity.

Workload/capacity entry is optional for workload-based calculations. Missing workload is never invented or required for manual quantities. Approved OPCRs remain protected: the import page links to an amendment instead of implying that another root can be created. Existing periods, data and approvals are unchanged; this release does not create a new testing period or open an amendment automatically.

## One-page document assignment

In planning-enabled periods the document results page now contains editable target cards, including goal hierarchy, objectives, program/outcome, standards, quantities, weights, deadlines and source passages. Optional AI personnel suggestions are taken from the authorized personnel catalogue with their verified duties; unsupported quantities remain blank. For demo accounts the recipient catalogue is limited to demo Division Head, Unit Head and Employee roles.

The system resolves the applicable plan automatically. Review distinct personnel quantities and click **Assign and next target**. The operation prepares/reuses writable organizational and personal plans along the actual reporting path, records recipient relevance, and adds linked targets atomically. It returns to the same document URL at the next unassigned target. Counts aggregate up each branch once; rate recipients inherit the same percentage. No workload/capacity form is required. Shared/narrative measures retain their existing specialized review.

The original extraction is retained in each newly assigned draft alongside reviewed values and an audit event. Existing assignments are not reassigned and repeated requests are rejected. The authorized Assign action now publishes Planning Officer-approved commitments, with an audit trail; employees accept before reporting actual work. Further source targets can be appended in this approval mode while performance reports remain drafts. Legacy formal approvals, pending amendments and archived reports remain protected. MOV validation, ratings and final performance approval remain separate. Deployment does not bulk-approve old drafts: see [assignment acceptance](assignment-acceptance.md) for their one-time explicit confirmation.

The review now shows one unassigned target at a time, with same-page target navigation. Main fields are target, indicator, quantity/unit, weight and deadline; goals, objectives, measurement settings and source remain editable under **More details**. The applicable draft is resolved server-side from the available authorized plans and configured office context, so the normal form has no OPCR/parent selector. Ambiguous or missing setup produces one administrator-setup message. AI is instructed to supply a complete editable personnel distribution when source responsibilities and recorded duties support one, label recommended shares as recommendations, and never invent workload/capacity. Existing stored analysis is not silently regenerated.
