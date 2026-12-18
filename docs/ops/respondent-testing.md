# SPMS respondent testing guide

SAMPLE - FOR SYSTEM TESTING ONLY

Testing site: https://spms-survey-survey.up.railway.app/login

## Overview

Ang SPMS nagkonektar sa institutional targets, personal commitments, MOV ug performance review. Sa prepared scenario, naa nay sample planning document, organizational commitments ug personal IPCR drafts. Ang respondents maoy mo-record sa agreement, mo-submit sa IPCR ug MOV, mo-review ug mo-monitor sa progress.

Pilia ang **2027 - January-June** nga testing period. Ang system mahimong mogamit sa label nga **1st Quarter (January-June)**. Sign out sa dili pa magbalhin og account. Ang password naa sa private testing account handout.

Ang organizational commitments adunay klarong simulated testing approval evidence. Ang personal IPCRs magsugod sa **Draft**. Wala gi-seed nga accomplishment, validated output, AI result o performance rating.

## Giandam nga targets ug ilang koneksyon

Ang Campus OPCR adunay 4 sessions, 12 requests ug 2 reports. Ang Division DPCR adunay 4 sessions, 10 requests ug 2 reports. Ang Campus Director adunay personal allocation nga 2 requests direkta gikan sa Campus OPCR.

Ang Unit UPCR adunay 3 sessions ug 1 report. Ang HR UPCR adunay 1 session ug 8 requests. Ang Planning UPCR adunay 1 report. Ang Division Head adunay personal allocation nga 2 requests gikan sa Division DPCR.

Ang personal commitments mao kini. Employee adunay 2 sessions. Unit Head adunay 1 separate session ug 1 unit report. HR adunay 1 orientation session ug 8 personnel requests. Planning Officer adunay 1 consolidated monitoring report. Division Head adunay 2 separate division requests. Campus Director adunay 2 separate campus requests.

Ang kada service request o session kinahanglan lahi nga output o non-overlapping batch. Ayaw i-count pag-usab ang parehas nga activity sa lain nga role. Mao kini ang basihan sa husto nga rollup ngadto sa organizational reports.

## Testing order

1. Administrator checks the open period, accounts, offices and reviewer assignments.
2. Each personnel role opens their prepared IPCR, records agreement and submits commitments.
3. Administrator approves the Campus Director IPCR. Campus Director approves the Division Head IPCR. Division Head approves the Employee, Unit Head, HR and Planning Officer IPCRs.
4. Each personnel role records sample supporting outputs and uploads MOV images.
5. The assigned reviewer checks and validates each output.
6. Each role checks personal and organizational progress.
7. The preparer submits the final performance report. The authorized performance reviewer checks evidence, records ratings, returns corrections when needed and completes final approval.

## Administrator

Login email **admin@respondents.spms.test**.

Benefit nga obserbahan: usa ka lugar para sa evaluation-period setup, accounts, office hierarchy ug access control.

1. Open evaluation-period management. Confirm nga **2027 January-June** kay Open ug enabled ang Commitment Planning.
2. Check ang seven testing roles ug five sample offices. Confirm nga ang Employee naa sa SAMPLE Unit Office.
3. Open Commitment Planning. Check ang Campus OPCR, Division DPCR, three UPCRs ug six personal IPCR drafts.
4. Inspect a sample approval record. Klaro dapat nga simulated system-testing fixture kini.
5. Review the Campus Director personal IPCR as its assigned Administrator reviewer. Approve commitments after agreement, validate the submitted sample outputs after inspecting the evidence, and perform final review when the director submits the final report.
6. Test an invalid input, then check nga klaro ang validation message ug walay nawala nga existing data.

Expected result: users can start with their assigned drafts, and access follows each role and office. Record any page that exposes another user's unauthorized editing controls.

## Planning Officer

Login email **planner@respondents.spms.test**.

Benefit nga obserbahan: makita ang source planning document, linked targets, commitment review ug consolidated progress.

1. Open Commitment Planning and its target-document area. Open **SAMPLE Respondent Planning Targets.pdf**. Check the source totals of 4 sessions, 12 requests and 2 reports. Its three prepared document drafts are linked to the OPCR source targets. These entries were preloaded by the testing setup.
2. Open your personal IPCR under the **SAMPLE Planning Office UPCR**. Your commitment is **1 sample campus monitoring report**.
3. Check the target, quantity, weight, source lineage and assigned reviewer. Select the agreement checkbox, click **Record my agreement**, then **Submit commitments for review**.
4. Ask the Division Head respondent to approve your personal commitments.
5. Inspect the source document and OPCR review history. Planning Officer remains the Campus OPCR commitment reviewer. The Administrator reviews the Director personal IPCR so the same independent reviewer can complete its final performance review.
6. Return to your own approved IPCR. Open **Record supporting output**, use **New output only**, enter a unique reference such as **PLAN-REPORT-001**, quantity **1**, clear details and a JPEG, PNG or WebP sample report image. Click **Submit reported output**.
7. Ask the Division Head to inspect and validate your output. Reopen the plan to check the reported and validated quantities.
8. Check Planning UPCR, Division DPCR and Campus OPCR progress through the views available to your account. For final performance approval, follow the reviewer controls shown by the application. Planning approval access and final rating access are separate.

Expected result: the planning report contributes once to the two-report campus commitment. Review and monitoring actions show a traceable history.

## Campus Director

Login email **director@respondents.spms.test**.

Benefit nga obserbahan: makita ang campus commitments, department alignment, personal deliverables ug overall progress.

1. Open the approved **SAMPLE Campus Office OPCR**. Check the three source targets and simulated planning approval record.
2. Open your prepared personal IPCR. Your allocation is **2 separate campus service requests**. Its parent is the Campus OPCR because this is the director's actual organizational level.
3. Record agreement and select **Submit commitments for review**. Ask the Administrator to approve your commitments.
4. Review the submitted Division Head IPCR. Check its 2-request allocation, agreement and target lineage. Click **Approve commitments** when correct, or return it with a specific correction.
5. In your own approved IPCR, select **Cumulative total for this assignment**. Submit **CAMPUS-REQ-001**, cumulative quantity **1**, with the first request image. For **CAMPUS-REQ-002**, enter cumulative quantity **2** and attach one consolidated image showing both distinct requests. The latest total replaces the earlier running total.
6. Ask the Administrator to inspect and validate your personal outputs.
7. Refresh the Campus OPCR and inspect its reported and validated totals. Check that the Director's 2 requests and Division's 10 requests fit the campus total of 12.
8. Use the final performance review controls available to your role when submitted child reports are ready. Evidence validation and performance ratings are separate decisions.

Expected result: the director can follow each campus target to its linked commitments and supporting work without counting the same output twice.

## Division Head

Login email **division-head@respondents.spms.test**.

Benefit nga obserbahan: klaro ang pagbahin sa division targets ug ang review sa subordinate commitments ug MOV.

1. Open **SAMPLE Division Office DPCR**. Check 4 sessions, 10 requests and 2 reports.
2. Inspect the Unit, HR and Planning UPCRs. Their allocations plus your personal share must fit the DPCR totals.
3. Open your prepared IPCR for **2 separate division service requests**. Record agreement and submit commitments. Ask the Campus Director to approve them.
4. Open each submitted IPCR for Employee, Unit Head, HR and Planning Officer. Confirm the named person's targets and agreement. Use **Approve commitments**, or return a draft with a clear correction.
5. When a subordinate reports an output, open the person's IPCR. Inspect **Supporting evidence**, reference, quantity and analysis feedback. Click **Validate this output** only after checking the sample evidence.
6. For your own requests, select **Cumulative total for this assignment**. Submit **DIV-REQ-001** with cumulative quantity **1**. Then submit **DIV-REQ-002** with cumulative quantity **2** and a consolidated image showing both distinct requests. Ask the Campus Director to validate the records.
7. Refresh the DPCR. Check how validated employee and unit outputs roll up to division progress.
8. For a submitted final personal report, review the MOV and use **Record reviewer ratings** and **Save reviewer ratings** as applicable. Exercise correction and resubmission, then use the available final approval action.

Expected result: pending work is distinguishable from validated accomplishment, and the division can trace each reported quantity to supporting evidence.

## Unit Head

Login email **unit-head@respondents.spms.test**.

Benefit nga obserbahan: ma-track ang unit commitments, employee contribution ug kaugalingong personal targets.

1. Open **SAMPLE Unit Office UPCR**. Check 3 sessions and 1 report.
2. Open your personal IPCR. Check **1 separate training session** and **1 unit monitoring report**. The Employee's separate 2 sessions complete the unit's session allocation.
3. Record agreement and submit your commitments. Ask the Division Head to approve them.
4. Open the Employee commitment and supporting-work views available to your account. Check the target lineage and personal allocation.
5. In your own approved IPCR, submit **UNIT-SESSION-001**, quantity **1**, with a sample session image. Submit **UNIT-REPORT-001**, quantity **1**, against the report target with a sample report image.
6. Ask the Division Head to review and validate your outputs. In this scenario, the configured Unit planning reviewer is Division Head, including Employee IPCR commitment approval and output validation.
7. Refresh the UPCR after Employee work is validated. Check that your 1 session plus the Employee's 2 sessions total 3.
8. Once evidence analysis is satisfactory, submit your final performance report and respond to any requested corrections.

Expected result: the unit shows distinct employee and unit-head contributions and a clear reviewer assignment.

## HR

Login email **hr@respondents.spms.test**.

Benefit nga obserbahan: ma-record ang HR deliverables, makita ang personnel progress ug masundan ang supporting records.

1. Open **SAMPLE HR Office UPCR**. Check 1 orientation session and 8 personnel service requests.
2. Open your personal IPCR with the same two allocations. Record agreement and submit it. Ask the Division Head to approve the commitments.
3. Submit **HR-ORIENT-001**, quantity **1**, against the session target. Attach a clearly labeled sample orientation record image.
4. For the requests target, select **Cumulative total for this assignment**. Submit **HR-REQ-STATUS-003**, cumulative quantity **3**, with an image showing the first three unique requests.
5. Ask the Division Head to inspect and validate that batch. Check that progress shows 3 of 8 requests.
6. Complete the remaining five requests. Submit **HR-REQ-STATUS-008**, cumulative quantity **8**, with one consolidated image showing all eight unique request records. Ask for validation and confirm progress becomes 8 of 8. The system uses the latest running total, so 3 and 8 are not added together.
7. Check the personnel, monitoring and report views available to HR. Compare the displayed status with the respondent's actual submission state.
8. When MOV processing has completed and evidence is satisfactory, submit the final personal report and respond to reviewer corrections.

Expected result: HR can trace its deliverables and observe personnel information through its authorized views.

## Employee

Login email **employee@respondents.spms.test**.

Benefit nga obserbahan: klaro ang assigned target, asa mag-upload og MOV, kinsay reviewer ug unsa nay progress.

1. Open Commitment Planning and your prepared personal IPCR. Check **2 sample training sessions**, parent Unit UPCR and reviewer Division Head.
2. Record agreement and select **Submit commitments for review**. Ask the Division Head to approve the commitments.
3. On the approved IPCR target, open **Record supporting output**. Select **Cumulative total for this assignment** and keep this method for both submissions.
4. Enter reference **EMP-SESSION-001**, quantity **1**, details and a JPEG, PNG or WebP sample attendance/activity image. Select **Submit reported output**.
5. Check the label **Reported, pending validation**. If analysis is processing or reports an issue, read the feedback and correct or retry through the available controls.
6. Ask the Division Head to inspect **Supporting evidence** and click **Validate this output**. Refresh your IPCR and check 1 validated session toward 2.
7. Submit **EMP-SESSION-002** with cumulative quantity **2**. Attach one consolidated image showing both distinct sessions, their dates and attendance/activity references. After validation, check 2 of 2. The latest total replaces the earlier total of 1.
8. Under **Final performance review**, use **Submit for review** when evidence requirements are satisfied. Read correction remarks, upload the requested supporting file, and use **Resubmit** if returned. Check the final review status and ratings once the reviewer completes the process.

Expected result: both sessions contribute once to the Unit's 3 sessions, Division's 4 sessions and Campus's 4 sessions.

## MOV, review and monitoring checks

Use **Record supporting output** for MOV in this planning-enabled scenario. The supported upload formats there are JPEG, PNG and WebP. The preloaded planning source and simulated organizational approval are PDFs.

For targets with several outputs, use the cumulative method described above and provide a final consolidated evidence image that demonstrates the full personal allocation. Separate partial images can support progress while still leaving final submission blocked. A completed AI analysis, human output validation and final report approval have different statuses. Read the analysis feedback. The final report can remain blocked until the evidence satisfies its target. Do not record a passing test while analysis is queued or failed.

Refresh or reopen a plan after another role acts. Automatic live browser refresh has not been verified. Check personal IPCR progress first, then the linked UPCR, DPCR and OPCR. Use each unique output reference once.

For a correction test, submit a draft and ask the reviewer to return it with a clear reason. Confirm that the preparer sees the remarks and can resubmit. For validation testing, try a missing file or missing reference and confirm a clear error appears. Do not upload actual respondent personal information into sample evidence.

Record the role, action, expected result, actual result and any error for each test. Ask the respondent whether the target, next action, reviewer, evidence requirement and progress were easy to understand. These observations identify benefits and usability issues.

## Operator setup

The setup commands are `php artisan spms:create-respondent-testing` and `php artisan spms:prepare-respondent-scenario SOURCE.pdf APPROVAL.pdf --sample-approvals`. The optional `--survey` flag permits only the isolated Railway SQLite path `/data/survey.sqlite`. `--reuse-empty-period` can activate a closed period only after checking that it has no related records.

The initial creation command refuses duplicate sample identifiers. Scenario preparation is repeatable after successful completion and preserves respondent work. It refuses to overwrite a changed initial OPCR. Source files and credentials are private runtime data excluded from Git.
