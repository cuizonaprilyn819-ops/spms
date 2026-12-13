# IPCR school PDF layout

IPCR PDF downloads use the same legal-landscape layout for preview and approved exports, based on the supplied `IPCR(format).pdf`. The template uses installed Arial on Windows and Helvetica when Arial is unavailable.

IPCR Word downloads use editable legal-landscape tables and Arial, using the same reference layout and report data. Longer entries can expand rows or continue to additional pages.

The template follows the reference's commitment statement, signature blocks, rating scale, target columns, empty target slots, rating summary, development comments, legend and blank page before the MOV inventory. Longer data and additional target rows can extend the tables to more pages.

- Employee identity and position come from the report employee, including when another person prepared it.
- Reviewer identity uses the office's configured planning reviewer, falling back to the Planning Officer account. Names identify designated people; blank signature dates do not imply completed review.
- Approver identity uses the recorded approver, falling back to the parent office's designated head. Approval date uses the report's saved approval timestamp only.
- Section labels use saved target category/weight-budget metadata. Unclassified targets remain visibly unclassified. Section percentages sum recorded target weights; missing weights are not estimated.
- Budget, aggregate totals and adjectival rating remain blank when the report has no corresponding saved value. Final average uses the saved report average; this export does not calculate a new rating.
- The MOV page lists recorded employee-owned evidence filenames and descriptions. It does not merge original PDF attachments or embed their pages. Access to originals continues through the authenticated MOV workflow.

Verify with the focused `IpcrSchoolPdfTest`, existing `ReportGenerationTest` and `ReportTargetWordingTest` against the disposable test database. Optional `SPMS_PDF_QA_OUTPUT` saves the synthetic test PDF to a chosen local QA path for rendering and visual inspection.
